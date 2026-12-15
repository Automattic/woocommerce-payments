<?php
/**
 * Class Repair_Amazon_Pay_Zero_Transaction_Fees
 *
 * @package WooCommerce\Payments\Migrations
 */

namespace WCPay\Migrations;

defined( 'ABSPATH' ) || exit;

use Exception;
use RuntimeException;
use Throwable;
use WC_Order;
use WC_Payment_Gateway_WCPay;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Order_Service;
use WC_Payments_Utils;
use WCPay\Constants\Order_Mode;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Request\List_Transactions;

/**
 * Restores the transaction fee and net on Amazon Pay orders that store a $0 fee.
 *
 * When the platform refunded its application fee on an Amazon Pay payment, the fee
 * breakdown it forwarded to the store reported a $0 fee and a net equal to the gross.
 * The store saved those values over the correct ones. This migration reads each
 * affected charge again and stores the fee and net as they stood at capture.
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
	 * Option holding the highest order ID already processed.
	 */
	const LAST_ORDER_ID_OPTION = 'wcpay_amazon_pay_fee_repair_last_order_id';

	/**
	 * Option counting hourly retries in a row after a failed connection check, transactions request or order query.
	 */
	const RETRIES_OPTION = 'wcpay_amazon_pay_fee_repair_retries';

	/**
	 * Hourly retries before the repair gives up, so a store whose account lookup always fails stops after a day.
	 */
	const MAX_RETRIES = 24;

	/**
	 * Orders per batch. Each order costs one platform request.
	 */
	const BATCH_SIZE = 20;

	/**
	 * Seconds between batches.
	 */
	const BATCH_INTERVAL = 60;

	/**
	 * Seconds a batch spends on orders before it leaves the rest to the next batch.
	 * Each order waits on one platform request, and the batch must end well inside PHP's time limit.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Earliest order creation date to scan.
	 *
	 * The platform began refunding the application fee on Amazon Pay payments on
	 * 2026-06-03. Amazon Pay keeps an uncaptured charge authorized for up to 30 days,
	 * so orders created that long before could still be captured after that date.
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
	 * Schedule the repair when upgrading from a release that predates it.
	 */
	public function maybe_migrate(): void {
		$previous_version = get_option( 'woocommerce_woocommerce_payments_version', '' );
		if ( version_compare( self::VERSION, $previous_version, '>' ) && ! as_has_scheduled_action( self::ACTION_HOOK, [], 'woocommerce-payments' ) ) {
			// Unique, because concurrent requests can run the upgrade together.
			as_schedule_single_action( time() + self::BATCH_INTERVAL, self::ACTION_HOOK, [], 'woocommerce-payments', true );
		}
	}

	/**
	 * Process one batch of candidate orders.
	 *
	 * The account checks come before the order query so that stores that took no Amazon Pay
	 * payments finish without it; on posts storage the query reads every order. The
	 * transactions check runs only until the first batch moves the cursor, since a moved
	 * cursor means the store had orders to repair.
	 * The next batch is scheduled before any order is processed, so a batch that PHP stops
	 * part-way does not end the run; repaired orders no longer match the candidate query.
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

		if ( 0 === (int) get_option( self::LAST_ORDER_ID_OPTION, 0 ) ) {
			try {
				$took_amazon_pay = $this->took_amazon_pay_payments();
			} catch ( Throwable $e ) {
				// Throwable: a response body that isn't the expected JSON raises an Error while parsing.
				$this->retry_later( sprintf( 'Could not list Amazon Pay transactions: %s', $e->getMessage() ) );
				return;
			}

			if ( ! $took_amazon_pay ) {
				$this->log( 'info', sprintf( 'Finished: the account took no Amazon Pay payments in %s mode since the cutoff.', WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION ) );
				$this->end_run();
				return;
			}
		}

		try {
			$order_ids = $this->get_candidate_order_ids( self::BATCH_SIZE );
		} catch ( RuntimeException $e ) {
			$this->retry_later( sprintf( 'Could not query orders to repair: %s', $e->getMessage() ) );
			return;
		}
		delete_option( self::RETRIES_OPTION );

		if ( empty( $order_ids ) ) {
			$this->log( 'info', 'Finished: no orders left to repair.' );
			$this->end_run();
			return;
		}

		$this->schedule( self::BATCH_INTERVAL );

		$this->batch_started = microtime( true );

		$results = [];
		$last_id = 0;
		foreach ( $order_ids as $order_id ) {
			if ( 0 !== $last_id && ! $this->has_time_left() ) {
				break;
			}

			$result             = $this->repair_order_by_id( (int) $order_id );
			$results[ $result ] = ( $results[ $result ] ?? 0 ) + 1;
			$last_id            = (int) $order_id;
		}
		update_option( self::LAST_ORDER_ID_OPTION, $last_id, false );
		$this->log( 'info', sprintf( 'Batch up to order %d: %s', $last_id, wp_json_encode( $results ) ) );
	}

	/**
	 * Whether the account ever requested the Amazon Pay capability.
	 *
	 * A capability never requested is missing from the account data or reported as
	 * `unrequested`. Turning Amazon Pay off in the settings leaves it listed.
	 *
	 * @return bool
	 */
	private function account_requested_amazon_pay(): bool {
		$account = $this->account->get_cached_account_data();
		$status  = is_array( $account ) ? ( $account['capabilities'][ self::AMAZON_PAY_CAPABILITY ] ?? 'unrequested' ) : 'unrequested';

		return 'unrequested' !== $status;
	}

	/**
	 * Whether the account has an Amazon Pay transaction since the cutoff.
	 *
	 * Onboarding requests Amazon Pay by default, so the capability alone says little.
	 * The platform lists transactions for the store's current mode, the only mode whose
	 * orders repair_order() can fix.
	 *
	 * @return bool
	 * @throws Exception When the platform request fails.
	 * @throws \Error When the response body is not the expected JSON.
	 */
	private function took_amazon_pay_payments(): bool {
		$request = List_Transactions::create();
		$request->set_page( 1 );
		$request->set_page_size( 1 );
		$request->set_filters(
			[
				'source_is'  => Payment_Method::AMAZON_PAY,
				'date_after' => self::CUTOFF_DATE . ' 00:00:00',
			]
		);
		$response = $request->send();

		return ! empty( $response['data'] );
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
		delete_option( self::LAST_ORDER_ID_OPTION );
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
	 * Repair one order, logging any failure so the batch can carry on.
	 *
	 * @param int $order_id Order ID.
	 * @return string One of the RESULT_* constants.
	 */
	private function repair_order_by_id( int $order_id ): string {
		try {
			$order = wc_get_order( $order_id );
			return $order instanceof WC_Order ? $this->repair_order( $order ) : self::RESULT_SKIPPED;
		} catch ( Throwable $e ) {
			$this->log( 'error', sprintf( 'Could not repair order %d: %s', $order_id, $e->getMessage() ) );
			return self::RESULT_ERROR;
		}
	}

	/**
	 * Find Amazon Pay orders since the cutoff that store a $0 fee and have a charge ID.
	 *
	 * DISTINCT because an order can hold more than one row for the same meta key.
	 *
	 * @param int $limit Maximum number of IDs to return.
	 * @return int[] Order IDs in ascending order, above the last processed ID.
	 * @throws RuntimeException When the query fails; an empty result would read as "nothing left".
	 */
	public function get_candidate_order_ids( int $limit ): array {
		global $wpdb;

		$params = [ self::get_gateway_id(), self::CUTOFF_DATE . ' 00:00:00', (int) get_option( self::LAST_ORDER_ID_OPTION, 0 ), $limit ];

		if ( WC_Payments_Utils::is_hpos_tables_usage_enabled() ) {
			$orders_table = $wpdb->prefix . 'wc_orders';
			$meta_table   = $wpdb->prefix . 'wc_orders_meta';

			$sql = "SELECT DISTINCT orders.id
				FROM {$orders_table} orders
				INNER JOIN {$meta_table} fee_meta ON fee_meta.order_id = orders.id AND fee_meta.meta_key = '_wcpay_transaction_fee'
				INNER JOIN {$meta_table} charge_meta ON charge_meta.order_id = orders.id AND charge_meta.meta_key = '_charge_id' AND charge_meta.meta_value <> ''
				WHERE orders.type = 'shop_order'
					AND orders.payment_method = %s
					AND orders.date_created_gmt >= %s
					AND orders.id > %d
					AND fee_meta.meta_value = '0'
				ORDER BY orders.id ASC
				LIMIT %d";
		} else {
			$sql = "SELECT DISTINCT orders.ID
				FROM {$wpdb->posts} orders
				INNER JOIN {$wpdb->postmeta} method_meta ON method_meta.post_id = orders.ID AND method_meta.meta_key = '_payment_method'
				INNER JOIN {$wpdb->postmeta} fee_meta ON fee_meta.post_id = orders.ID AND fee_meta.meta_key = '_wcpay_transaction_fee'
				INNER JOIN {$wpdb->postmeta} charge_meta ON charge_meta.post_id = orders.ID AND charge_meta.meta_key = '_charge_id' AND charge_meta.meta_value <> ''
				WHERE orders.post_type = 'shop_order'
					AND method_meta.meta_value = %s
					AND orders.post_date_gmt >= %s
					AND orders.ID > %d
					AND fee_meta.meta_value = '0'
				ORDER BY orders.ID ASC
				LIMIT %d";
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql interpolates only $wpdb-provided table names; all dynamic values are bound via placeholders in $wpdb->prepare().
		$order_ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );
		if ( '' !== $wpdb->last_error ) {
			throw new RuntimeException( esc_html( $wpdb->last_error ) );
		}

		return array_map( 'intval', $order_ids );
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

		// The candidate query can match a stale meta row, or another batch got here first.
		$old_fee = (float) $order->get_meta( WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_META_KEY );
		if ( 0.0 !== $old_fee ) {
			return self::RESULT_UNCHANGED;
		}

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
	 * The Amazon Pay gateway ID stored as the order's payment method.
	 *
	 * @return string
	 */
	private static function get_gateway_id(): string {
		return WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . Payment_Method::AMAZON_PAY;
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
