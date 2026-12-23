<?php
/**
 * Class Repair_Amazon_Pay_Zero_Transaction_Fees
 *
 * @package WooCommerce\Payments\Migrations
 */

namespace WCPay\Migrations;

defined( 'ABSPATH' ) || exit;

use DateTimeImmutable;
use Exception;
use Throwable;
use WC_Order;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Order_Service;
use WC_Payments_Utils;
use WCPay\Constants\Order_Mode;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Request\List_Transactions_Without_Order_Info;

/**
 * Restores the transaction fee and net on Amazon Pay orders that store a $0 fee.
 *
 * When the platform refunded its application fee on an Amazon Pay payment, the fee
 * breakdown it forwarded to the store reported a $0 fee and a net equal to the gross.
 * The store saved those values over the correct ones. This migration lists the account's
 * Amazon Pay charges from the platform, reads each one whose order stores a $0 fee again,
 * and stores the fee and net as they stood at capture.
 *
 * @since 11.4.0
 */
class Repair_Amazon_Pay_Zero_Transaction_Fees {

	/**
	 * The release that runs the repair. Stores upgrading from below it schedule the first batch.
	 */
	const VERSION = '11.4.0';

	/**
	 * Action Scheduler hook that processes one batch.
	 */
	const ACTION_HOOK = 'wcpay_repair_amazon_pay_zero_transaction_fees';

	/**
	 * Option counting the listed transactions the run has gone through.
	 */
	const PROCESSED_OPTION = 'wcpay_amazon_pay_fee_repair_processed';

	/**
	 * Option counting hourly retries in a row after a failed connection check or transactions request.
	 */
	const RETRIES_OPTION = 'wcpay_amazon_pay_fee_repair_retries';

	/**
	 * Hourly retries before the repair gives up, so a store whose account lookup always fails stops after a day.
	 */
	const MAX_RETRIES = 24;

	/**
	 * Transactions per batch: one page of the platform's list. Each order still storing a $0 fee costs one charge read.
	 */
	const BATCH_SIZE = 20;

	/**
	 * Seconds between batches.
	 */
	const BATCH_INTERVAL = 60;

	/**
	 * Hour of the night, in the site's timezone, at which the first batch may start.
	 */
	const FIRST_RUN_HOUR = 1;

	/**
	 * Seconds after FIRST_RUN_HOUR within which the first batch starts, at random: four hours.
	 */
	const FIRST_RUN_WINDOW = 14400;

	/**
	 * Seconds a batch spends on orders before it leaves the rest to the next batch.
	 * Each order waits on one platform request, and the batch must end well inside PHP's time limit.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Earliest transaction date to list.
	 *
	 * The platform began refunding the application fee on Amazon Pay payments on
	 * 2026-06-03. A transaction is dated at capture, so this leaves a margin of the
	 * 30 days Amazon Pay keeps an uncaptured charge authorized.
	 */
	const CUTOFF_DATE = '2026-05-04';

	/**
	 * Account capability that Amazon Pay payments need.
	 */
	const AMAZON_PAY_CAPABILITY = Payment_Method::AMAZON_PAY . '_payments';

	/**
	 * Logger source.
	 */
	const LOG_SOURCE = 'wcpay-amazon-pay-fee-repair';

	/**
	 * Result: fee and net were rewritten.
	 */
	const RESULT_REPAIRED = 'repaired';

	/**
	 * Result: the charge really has no fee, so nothing was written.
	 */
	const RESULT_UNCHANGED = 'unchanged';

	/**
	 * Result: the order can't be repaired from this store.
	 */
	const RESULT_SKIPPED = 'skipped';

	/**
	 * Result: the charge read failed.
	 */
	const RESULT_ERROR = 'error';

	/**
	 * When the current batch started, from microtime( true ).
	 *
	 * @var float
	 */
	private $batch_started = 0.0;

	/**
	 * Account service.
	 *
	 * @var WC_Payments_Account
	 */
	private $account;

	/**
	 * Constructor.
	 *
	 * @param WC_Payments_Account $account Account service.
	 */
	public function __construct( WC_Payments_Account $account ) {
		$this->account = $account;
	}

	/**
	 * Register the batch handler. Must run on every request so the scheduled action finds it.
	 */
	public function init(): void {
		add_action( self::ACTION_HOOK, [ $this, 'process_batch' ] );
	}

	/**
	 * Schedule the repair for the coming night when upgrading from a release that predates it.
	 */
	public function maybe_migrate(): void {
		$previous_version = get_option( 'woocommerce_woocommerce_payments_version', '' );
		if ( version_compare( self::VERSION, $previous_version, '>' ) && ! as_has_scheduled_action( self::ACTION_HOOK, [], 'woocommerce-payments' ) ) {
			// Unique, because concurrent requests can run the upgrade together.
			as_schedule_single_action( $this->get_first_run_time(), self::ACTION_HOOK, [], 'woocommerce-payments', true );
		}
	}

	/**
	 * A random time in the next FIRST_RUN_WINDOW that starts at FIRST_RUN_HOUR, site time.
	 *
	 * Stores take the fewest orders at night, and the random start spreads the platform
	 * requests of stores that update together.
	 *
	 * @return int Unix timestamp.
	 */
	private function get_first_run_time(): int {
		$now   = $this->now();
		$start = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( wp_timezone() )->setTime( self::FIRST_RUN_HOUR, 0 );
		if ( $start->getTimestamp() <= $now ) {
			$start = $start->modify( '+1 day' );
		}

		return $start->getTimestamp() + wp_rand( 0, self::FIRST_RUN_WINDOW - 1 );
	}

	/**
	 * The current Unix time.
	 *
	 * @return int
	 */
	protected function now(): int {
		return time();
	}

	/**
	 * Process one page of the account's Amazon Pay transactions.
	 *
	 * The next batch is scheduled before any order is processed, so a batch that PHP stops
	 * part-way does not end the run. A batch that runs out of time leaves the rest of its
	 * page to the next one, which requests the same page again.
	 */
	public function process_batch(): void {
		try {
			$connected = $this->account->try_is_stripe_connected();
		} catch ( Exception $e ) {
			$this->retry_later( sprintf( 'Could not check the WooPayments connection: %s', $e->getMessage() ) );
			return;
		}

		if ( ! $connected ) {
			$this->log( 'info', 'Stopped: the store is not connected to WooPayments.' );
			delete_option( self::RETRIES_OPTION );
			return;
		}

		if ( ! $this->account_requested_amazon_pay() ) {
			$this->log( 'info', 'Finished: the account never requested Amazon Pay.' );
			$this->end_run();
			return;
		}

		$processed = (int) get_option( self::PROCESSED_OPTION, 0 );
		try {
			$transactions = $this->list_amazon_pay_transactions( intdiv( $processed, self::BATCH_SIZE ) + 1 );
		} catch ( Throwable $e ) {
			// Throwable: a response body that isn't the expected JSON raises an Error while parsing.
			$this->retry_later( sprintf( 'Could not list Amazon Pay transactions: %s', $e->getMessage() ) );
			return;
		}
		delete_option( self::RETRIES_OPTION );

		$transactions = array_slice( $transactions, $processed % self::BATCH_SIZE );
		if ( empty( $transactions ) ) {
			$this->log(
				'info',
				0 === $processed
					? sprintf( 'Finished: the account took no Amazon Pay payments in %s mode since the cutoff.', WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION )
					: sprintf( 'Finished: checked %d Amazon Pay transactions.', $processed )
			);
			$this->end_run();
			return;
		}

		$this->schedule( self::BATCH_INTERVAL );

		$this->batch_started = microtime( true );

		$results = [];
		$done    = 0;
		foreach ( $transactions as $transaction ) {
			if ( 0 !== $done && ! $this->has_time_left() ) {
				break;
			}

			$result             = $this->repair_transaction( $transaction );
			$results[ $result ] = ( $results[ $result ] ?? 0 ) + 1;
			++$done;
		}
		update_option( self::PROCESSED_OPTION, $processed + $done, false );
		$this->log( 'info', sprintf( 'Batch of transactions %d to %d: %s', $processed + 1, $processed + $done, wp_json_encode( $results ) ) );
	}

	/**
	 * Whether the account ever requested the Amazon Pay capability.
	 *
	 * A capability never requested is missing from the account data or reported as
	 * `unrequested`. Turning Amazon Pay off in the settings leaves it listed. Onboarding
	 * requests Amazon Pay by default, so this spares only stores that opted out of it.
	 *
	 * @return bool
	 */
	private function account_requested_amazon_pay(): bool {
		$account = $this->account->get_cached_account_data();
		$status  = is_array( $account ) ? ( $account['capabilities'][ self::AMAZON_PAY_CAPABILITY ] ?? 'unrequested' ) : 'unrequested';

		return 'unrequested' !== $status;
	}

	/**
	 * One page of the account's Amazon Pay charges since the cutoff, oldest first.
	 *
	 * The platform lists transactions for the store's current mode, the only mode whose
	 * orders repair_order() can fix. Charges captured after the run started go to the end
	 * of the list, so earlier pages keep their rows.
	 *
	 * @param int $page Page number, from 1.
	 * @return array[] Transactions, each with `order_id` and `charge_id`; a row that isn't an array becomes an empty one, so the page keeps its count.
	 * @throws Exception When the platform request fails.
	 * @throws \Error When the response body is not the expected JSON.
	 */
	private function list_amazon_pay_transactions( int $page ): array {
		$request = List_Transactions_Without_Order_Info::create();
		$request->set_page( $page );
		$request->set_page_size( self::BATCH_SIZE );
		$request->set_sort_by( 'date' );
		$request->set_sort_direction( 'asc' );
		$request->set_filters(
			[
				'source_is'  => Payment_Method::AMAZON_PAY,
				'type_is_in' => [ 'charge', 'payment' ],
				'date_after' => self::CUTOFF_DATE . ' 00:00:00',
			]
		);
		$response = $request->send();

		$transactions = $response['data'] ?? null;
		if ( ! is_array( $transactions ) ) {
			return [];
		}

		return array_map(
			static function ( $transaction ): array {
				return is_array( $transaction ) ? $transaction : [];
			},
			array_values( $transactions )
		);
	}

	/**
	 * Try the batch again in an hour, or give up after MAX_RETRIES retries in a row.
	 *
	 * The cursor stays, so a retry resumes where the run stopped.
	 *
	 * @param string $reason Why the batch could not run.
	 */
	private function retry_later( string $reason ): void {
		$retries = (int) get_option( self::RETRIES_OPTION, 0 ) + 1;
		if ( $retries > self::MAX_RETRIES ) {
			$this->log( 'error', sprintf( 'Stopped after %d hourly retries: %s', self::MAX_RETRIES, $reason ) );
			$this->end_run();
			return;
		}

		update_option( self::RETRIES_OPTION, $retries, false );
		$this->log( 'warning', sprintf( '%s; retry %d of %d in an hour.', $reason, $retries, self::MAX_RETRIES ) );
		$this->schedule( HOUR_IN_SECONDS );
	}

	/**
	 * Delete the run's options.
	 */
	private function end_run(): void {
		delete_option( self::PROCESSED_OPTION );
		delete_option( self::RETRIES_OPTION );
	}

	/**
	 * Whether the batch may start another order.
	 *
	 * @return bool
	 */
	protected function has_time_left(): bool {
		return microtime( true ) - $this->batch_started < self::TIME_BUDGET;
	}

	/**
	 * Repair the order of one listed transaction, logging any failure so the batch can carry on.
	 *
	 * The order must still hold the transaction's charge, which guards against an order ID
	 * that now names another order, as on a copy of the site.
	 *
	 * @param array $transaction Transaction from the platform.
	 * @return string One of the RESULT_* constants.
	 */
	private function repair_transaction( array $transaction ): string {
		$order_id  = (int) ( $transaction['order_id'] ?? 0 );
		$charge_id = (string) ( $transaction['charge_id'] ?? '' );
		if ( 0 === $order_id || '' === $charge_id ) {
			$this->log( 'info', sprintf( 'Skipped transaction %s: no order ID or charge ID.', $transaction['transaction_id'] ?? '' ) );
			return self::RESULT_SKIPPED;
		}

		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof WC_Order || $order->get_meta( '_charge_id' ) !== $charge_id ) {
				$this->log( 'info', sprintf( 'Skipped charge %s: order %d does not hold it.', $charge_id, $order_id ) );
				return self::RESULT_SKIPPED;
			}

			return $this->repair_order( $order );
		} catch ( Throwable $e ) {
			$this->log( 'error', sprintf( 'Could not repair order %d: %s', $order_id, $e->getMessage() ) );
			return self::RESULT_ERROR;
		}
	}

	/**
	 * Read the order's charge again and store the fee and net as they stood at capture.
	 *
	 * @param WC_Order $order The order.
	 * @return string One of the RESULT_* constants.
	 */
	public function repair_order( WC_Order $order ): string {
		$order_mode = $order->get_meta( WC_Payments_Order_Service::WCPAY_MODE_META_KEY );
		$store_mode = WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION;
		if ( '' !== $order_mode && $order_mode !== $store_mode ) {
			$this->log( 'info', sprintf( 'Skipped order %d: paid in %s mode, the store is in %s mode.', $order->get_id(), $order_mode, $store_mode ) );
			return self::RESULT_SKIPPED;
		}

		// Most listed orders store a correct fee. An order that stores none is left alone too.
		$stored_fee = $order->get_meta( WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_META_KEY );
		if ( '' === $stored_fee || 0.0 !== (float) $stored_fee ) {
			return self::RESULT_UNCHANGED;
		}
		$old_fee = 0.0;

		$charge_id = (string) $order->get_meta( '_charge_id' );
		try {
			$request = Get_Charge::create( $charge_id );
			$request->set_hook_args( $charge_id );
			$charge = $request->send();
		} catch ( Exception $e ) {
			$this->log( 'error', sprintf( 'Could not read charge %s for order %d: %s', $charge_id, $order->get_id(), $e->getMessage() ) );
			return self::RESULT_ERROR;
		}

		$values = self::get_capture_fee_and_net( is_array( $charge ) ? $charge : [] );
		if ( null === $values ) {
			$this->log( 'info', sprintf( 'Skipped order %d: charge %s has no usable fee breakdown.', $order->get_id(), $charge_id ) );
			return self::RESULT_SKIPPED;
		}

		if ( 0 === $values['fee'] ) {
			return self::RESULT_UNCHANGED;
		}

		$currency = $values['currency'];
		$old_net  = (float) $order->get_meta( '_wcpay_net' );
		$new_fee  = WC_Payments_Utils::interpret_stripe_amount( $values['fee'], $currency );
		$new_net  = WC_Payments_Utils::interpret_stripe_amount( $values['net'], $currency );

		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_META_KEY, (string) $new_fee );
		$order->update_meta_data( '_wcpay_net', (string) $new_net );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_CURRENCY_META_KEY, strtoupper( $currency ) );
		$order->save();
		$order->add_order_note(
			sprintf(
				/* translators: %1$s: old fee, %2$s: new fee, %3$s: old net, %4$s: new net. */
				__( 'WooPayments corrected the transaction fee on this order from %1$s to %2$s, and the net from %3$s to %4$s.', 'woocommerce-payments' ),
				WC_Payments_Utils::format_currency( $old_fee, $currency ),
				WC_Payments_Utils::format_currency( $new_fee, $currency ),
				WC_Payments_Utils::format_currency( $old_net, $currency ),
				WC_Payments_Utils::format_currency( $new_net, $currency )
			)
		);

		$this->log( 'info', sprintf( 'Repaired order %d: fee %s -> %s, net %s -> %s %s.', $order->get_id(), $old_fee, $new_fee, $old_net, $new_net, strtoupper( $currency ) ) );

		return self::RESULT_REPAIRED;
	}

	/**
	 * Compute the fee and net at capture from a charge's fee_breakdown_v1 envelope.
	 *
	 * `totals.fee` includes dispute fees added later and `totals.net` falls after refunds,
	 * so neither holds the value at capture. `totals.capture_net` does. The captured gross
	 * is `fx.to_amount` on a cross-currency charge, the captured amount on a partial
	 * capture in the store currency, and `totals.gross` otherwise. The fee is that gross
	 * minus `capture_net` and minus `totals.tax`, which other writers store apart from the fee.
	 *
	 * @param array $charge The charge from the platform.
	 * @return array{fee: int, net: int, currency: string}|null Minor units, or null without a usable envelope.
	 */
	private static function get_capture_fee_and_net( array $charge ): ?array {
		$totals = $charge['fee_breakdown_v1']['totals'] ?? null;
		if ( ! isset( $totals['capture_net']['amount'], $totals['capture_net']['currency'], $totals['gross']['amount'] ) ) {
			return null;
		}

		$capture_net     = (int) $totals['capture_net']['amount'];
		$tax             = (int) ( $totals['tax']['amount'] ?? 0 );
		$currency        = (string) $totals['capture_net']['currency'];
		$fx_to_amount    = $charge['fee_breakdown_v1']['fx']['to_amount'] ?? null;
		$amount          = (int) ( $charge['amount'] ?? 0 );
		$amount_captured = (int) ( $charge['amount_captured'] ?? 0 );
		$same_currency   = strtolower( (string) ( $charge['currency'] ?? '' ) ) === strtolower( $currency );

		if ( null !== $fx_to_amount ) {
			$captured_gross = (int) $fx_to_amount;
		} elseif ( $same_currency && 0 < $amount_captured && $amount_captured < $amount ) {
			$captured_gross = $amount_captured;
		} else {
			$captured_gross = (int) $totals['gross']['amount'];
		}

		return [
			'fee'      => max( 0, $captured_gross - $capture_net - $tax ),
			'net'      => $capture_net,
			'currency' => $currency,
		];
	}

	/**
	 * Schedule the next batch.
	 *
	 * @param int $delay Seconds from now.
	 */
	private function schedule( int $delay ): void {
		as_schedule_single_action( time() + $delay, self::ACTION_HOOK, [], 'woocommerce-payments' );
	}

	/**
	 * Write a log entry.
	 *
	 * @param string $level   Log level.
	 * @param string $message Message.
	 */
	private function log( string $level, string $message ): void {
		wc_get_logger()->log( $level, $message, [ 'source' => self::LOG_SOURCE ] );
	}
}
