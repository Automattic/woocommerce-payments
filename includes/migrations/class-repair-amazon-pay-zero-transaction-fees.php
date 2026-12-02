<?php
/**
 * Class Repair_Amazon_Pay_Zero_Transaction_Fees
 *
 * @package WooCommerce\Payments\Migrations
 */

namespace WCPay\Migrations;

defined( 'ABSPATH' ) || exit;

use Exception;
use WC_Order;
use WC_Payment_Gateway_WCPay;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Order_Service;
use WC_Payments_Utils;
use WCPay\Constants\Order_Mode;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Response;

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
	 * Option holding the run's counters.
	 */
	const STATS_OPTION = 'wcpay_amazon_pay_fee_repair_stats';

	/**
	 * Orders per batch. Each order costs one platform request.
	 */
	const BATCH_SIZE = 20;

	/**
	 * Seconds between batches.
	 */
	const BATCH_INTERVAL = 60;

	/**
	 * Earliest order creation date to scan.
	 *
	 * The platform began refunding the application fee on Amazon Pay payments on
	 * 2026-06-03. An Amazon Pay authorization lasts up to 7 days, so orders created a
	 * week earlier could still be captured after that date.
	 */
	const CUTOFF_DATE = '2026-05-27';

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
	 * Fee meta values that mean $0.
	 */
	const ZERO_FEE_VALUES = [ '0', '0.0', '0.00' ];

	/**
	 * Account service; looked up on first use when not injected.
	 *
	 * @var WC_Payments_Account|null
	 */
	private $account;

	/**
	 * Constructor.
	 *
	 * @param WC_Payments_Account|null $account Account service.
	 */
	public function __construct( ?WC_Payments_Account $account = null ) {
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
		if ( version_compare( self::VERSION, $previous_version, '>' ) ) {
			$this->schedule( time() + self::BATCH_INTERVAL, true );
		}
	}

	/**
	 * Process one batch of candidate orders, then schedule the next.
	 */
	public function process_batch(): void {
		if ( ! $this->get_account()->is_stripe_connected() ) {
			$this->log( 'info', 'Stopped: the store is not connected to WooPayments.' );
			return;
		}

		$order_ids = $this->get_candidate_order_ids( self::BATCH_SIZE );
		if ( empty( $order_ids ) ) {
			$this->log( 'info', sprintf( 'Finished. Stats: %s', wp_json_encode( $this->get_stats() ) ) );
			delete_option( self::LAST_ORDER_ID_OPTION );
			return;
		}

		foreach ( $order_ids as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order ) {
				$this->increment_stat( $this->repair_order( $order ) );
			}
			update_option( self::LAST_ORDER_ID_OPTION, (int) $order_id, false );
		}

		$this->schedule( time() + self::BATCH_INTERVAL, false );
	}

	/**
	 * Find Amazon Pay orders since the cutoff that store a $0 fee and have a charge ID.
	 *
	 * DISTINCT because an order can hold more than one row for the same meta key.
	 *
	 * @param int $limit Maximum number of IDs to return.
	 * @return int[] Order IDs in ascending order, above the last processed ID.
	 */
	public function get_candidate_order_ids( int $limit ): array {
		global $wpdb;

		$params = array_merge(
			[ self::get_gateway_id(), self::CUTOFF_DATE . ' 00:00:00', (int) get_option( self::LAST_ORDER_ID_OPTION, 0 ) ],
			self::ZERO_FEE_VALUES,
			[ $limit ]
		);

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
					AND fee_meta.meta_value IN (%s, %s, %s)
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
					AND fee_meta.meta_value IN (%s, %s, %s)
				ORDER BY orders.ID ASC
				LIMIT %d";
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql interpolates only $wpdb-provided table names; all dynamic values are bound via placeholders in $wpdb->prepare().
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( $sql, $params ) ) );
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

		$charge_id = (string) $order->get_meta( '_charge_id' );
		try {
			$request = Get_Charge::create( $charge_id );
			$request->set_hook_args( $charge_id );
			$charge = $request->send();
		} catch ( Exception $e ) {
			$this->log( 'error', sprintf( 'Could not read charge %s for order %d: %s', $charge_id, $order->get_id(), $e->getMessage() ) );
			return self::RESULT_ERROR;
		}

		if ( $charge instanceof Response ) {
			$charge = $charge->to_array();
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
		$old_fee  = (float) $order->get_meta( WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_META_KEY );
		$old_net  = (float) $order->get_meta( '_wcpay_net' );
		$new_fee  = WC_Payments_Utils::interpret_stripe_amount( $values['fee'], $currency );
		$new_net  = WC_Payments_Utils::interpret_stripe_amount( $values['net'], $currency );

		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_TRANSACTION_FEE_META_KEY, (string) $new_fee );
		$order->update_meta_data( '_wcpay_net', (string) $new_net );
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
		$order->save();

		$this->log( 'info', sprintf( 'Repaired order %d: fee %s -> %s, net %s -> %s %s.', $order->get_id(), $old_fee, $new_fee, $old_net, $new_net, strtoupper( $currency ) ) );

		return self::RESULT_REPAIRED;
	}

	/**
	 * Compute the fee and net at capture from a charge's fee_breakdown_v1 envelope.
	 *
	 * `totals.fee` includes dispute fees added later and `totals.net` falls after refunds,
	 * so neither holds the value at capture. `totals.capture_net` does. The captured gross
	 * is `fx.to_amount` on a cross-currency charge, the captured amount on a partial
	 * capture, and `totals.gross` otherwise; the fee is that gross minus `capture_net`.
	 *
	 * @param array $charge The charge from the platform.
	 * @return array{fee: int, net: int, currency: string}|null Minor units, or null without a usable envelope.
	 */
	public static function get_capture_fee_and_net( array $charge ): ?array {
		$totals = $charge['fee_breakdown_v1']['totals'] ?? null;
		if ( ! isset( $totals['capture_net']['amount'], $totals['capture_net']['currency'], $totals['gross']['amount'] ) ) {
			return null;
		}

		$capture_net     = (int) $totals['capture_net']['amount'];
		$fx_to_amount    = $charge['fee_breakdown_v1']['fx']['to_amount'] ?? null;
		$amount          = (int) ( $charge['amount'] ?? 0 );
		$amount_captured = (int) ( $charge['amount_captured'] ?? 0 );

		if ( null !== $fx_to_amount ) {
			$captured_gross = (int) $fx_to_amount;
		} elseif ( 0 < $amount_captured && $amount_captured < $amount ) {
			$captured_gross = $amount_captured;
		} else {
			$captured_gross = (int) $totals['gross']['amount'];
		}

		return [
			'fee'      => max( 0, $captured_gross - $capture_net ),
			'net'      => $capture_net,
			'currency' => (string) $totals['capture_net']['currency'],
		];
	}

	/**
	 * Get the run's counters.
	 *
	 * @return array<string, int>
	 */
	public function get_stats(): array {
		$stats = get_option( self::STATS_OPTION, [] );
		return is_array( $stats ) ? $stats : [];
	}

	/**
	 * Schedule a batch.
	 *
	 * @param int  $timestamp     When to run it.
	 * @param bool $unless_queued Skip when a batch is pending or running. The batch itself passes false,
	 *                            since Action Scheduler counts the running action as queued.
	 */
	private function schedule( int $timestamp, bool $unless_queued ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			$this->log( 'warning', 'Action Scheduler is not available; the repair was not scheduled.' );
			return;
		}

		if ( $unless_queued && as_has_scheduled_action( self::ACTION_HOOK, [], 'woocommerce-payments' ) ) {
			return;
		}

		as_schedule_single_action( $timestamp, self::ACTION_HOOK, [], 'woocommerce-payments' );
	}

	/**
	 * Add one to a counter.
	 *
	 * @param string $key Counter name.
	 */
	private function increment_stat( string $key ): void {
		$stats         = $this->get_stats();
		$stats[ $key ] = ( $stats[ $key ] ?? 0 ) + 1;
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Get the account service.
	 *
	 * @return WC_Payments_Account
	 */
	private function get_account(): WC_Payments_Account {
		if ( null === $this->account ) {
			$this->account = WC_Payments::get_account_service();
		}
		return $this->account;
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
