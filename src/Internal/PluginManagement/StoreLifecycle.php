<?php
/**
 * Class StoreLifecycle
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\PluginManagement;

use ActionScheduler;
use ActionScheduler_Store;
use Automattic\Jetpack\Sync\Actions as Jetpack_Sync;
use Throwable;
use WC_Payments;
use WC_Payments_Action_Scheduler_Service;
use WC_Payments_Order_Service;
use WC_Payments_Webhook_Reliability_Service;
use WCPay\Logger;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\WooPay\WooPay_Order_Status_Sync;
use WCPay\WooPay\WooPay_Scheduler;
use WCPay\WooPay\WooPay_Session;

/**
 * What happens when WooPayments leaves a store, and when it comes back.
 *
 * Settings, account data, orders and saved payment methods always stay.
 */
class StoreLifecycle {
	/**
	 * Action Scheduler groups with WooPayments' actions. The one-time repairs use the second.
	 *
	 * The Stripe Billing migration has no group and is left alone: a merchant can start it again from the tools.
	 */
	private const ACTION_GROUPS = [ WC_Payments_Action_Scheduler_Service::GROUP_ID, 'woocommerce-payments' ];

	/**
	 * Option with the scheduled actions to put back when WooPayments returns.
	 */
	private const PAUSED_ACTIONS_OPTION = 'wcpay_paused_scheduled_actions';

	/**
	 * Cleans up everything that would keep running, or fail, without WooPayments.
	 *
	 * Call it while WooPayments is still running. It is safe to call again.
	 *
	 * @return bool Whether every step ran.
	 */
	public static function leave(): bool {
		// Shared with WooCommerce, and depends on which plugins are active.
		delete_transient( 'woocommerce_admin_pes_incentive_woopayments_cache' );

		// WooPayments did not start, for example because WooCommerce is off.
		if ( ! class_exists( WooPay_Scheduler::class ) ) {
			return false; // @codeCoverageIgnore
		}

		$steps = [
			static function () {
				WooPay_Session::run_and_remove_woopay_restore_order_customer_id_schedules();
			},
			// After the orders, since saving an order can schedule an action.
			static function () {
				self::finish_order_actions();
			},
			static function () {
				self::pause_actions();
			},
			static function () {
				WooPay_Scheduler::remove_scheduler();
			},
			static function () {
				WooPay_Order_Status_Sync::remove_webhook();
			},
			// Any other plugin that uses Jetpack Sync schedules these again on the next request.
			static function () {
				Jetpack_Sync::clear_sync_cron_jobs();
			},
			static function () {
				WC_Payments::remove_woo_admin_notes();
			},
			static function () {
				MultiCurrency::remove_woo_admin_notes();
			},
		];

		$all_ran = true;
		foreach ( $steps as $step ) {
			try {
				$step();
			} catch ( Throwable $e ) {
				$all_ran = false;
				Logger::exception( 'A clean-up step failed while WooPayments was being turned off.', $e );
			}
		}

		return $all_ran;
	}

	/**
	 * Puts back the scheduled actions that were waiting when WooPayments left. The rest comes back on its own.
	 *
	 * @return void
	 */
	public static function come_back(): void {
		delete_transient( 'woocommerce_admin_pes_incentive_woopayments_cache' );

		if ( ! class_exists( ActionScheduler::class ) || ! ActionScheduler::is_initialized() ) {
			return; // @codeCoverageIgnore
		}

		foreach ( get_option( self::PAUSED_ACTIONS_OPTION, [] ) as [ $timestamp, $hook, $args, $group ] ) {
			if ( ! as_has_scheduled_action( $hook, $args, $group ) ) {
				as_schedule_single_action( $timestamp, $hook, $args, $group );
			}
		}
		delete_option( self::PAUSED_ACTIONS_OPTION );
	}

	/**
	 * Runs the actions that orders already paid are owed, and that should not wait for WooPayments to return.
	 *
	 * @return void
	 */
	private static function finish_order_actions(): void {
		$hooks = [
			// The fetched event is only kept for a day, and the server does not send it again.
			WC_Payments_Webhook_Reliability_Service::WEBHOOK_PROCESS_EVENT_ACTION,
			WC_Payments_Order_Service::ADD_FEE_BREAKDOWN_TO_ORDER_NOTES,
			WC_Payments_Order_Service::ADD_FEE_BREAKDOWN_TO_ORDER_NOTES_FALLBACK,
		];

		// Slow requests must not keep a merchant from turning WooPayments off. What did not start is paused.
		$stop_at       = time() + 10;
		$limit_timeout = function ( array $args ): array {
			$args['timeout'] = min( 5, $args['timeout'] );
			return $args;
		};
		add_filter( 'http_request_args', $limit_timeout );
		foreach ( $hooks as $hook ) {
			$action_ids = as_get_scheduled_actions(
				[
					'hook'     => $hook,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				],
				'ids'
			);
			foreach ( $action_ids as $action_id ) {
				if ( time() < $stop_at ) {
					ActionScheduler::runner()->process_action( $action_id, 'WooPayments' );
				}
			}
		}
		remove_filter( 'http_request_args', $limit_timeout );
	}

	/**
	 * Takes the waiting actions out of the queue, where they would fail, and remembers them.
	 *
	 * @return void
	 */
	private static function pause_actions(): void {
		$paused = get_option( self::PAUSED_ACTIONS_OPTION, [] );
		foreach ( self::ACTION_GROUPS as $group ) {
			$actions = as_get_scheduled_actions(
				[
					'group'    => $group,
					'status'   => ActionScheduler_Store::STATUS_PENDING,
					'per_page' => -1,
				]
			);
			foreach ( $actions as $action ) {
				// An action to run as soon as possible has no date.
				$date     = $action->get_schedule()->get_date();
				$paused[] = [ $date ? $date->getTimestamp() : time(), $action->get_hook(), $action->get_args(), $group ];
			}
			update_option( self::PAUSED_ACTIONS_OPTION, $paused, false );
			as_unschedule_all_actions( '', [], $group );
		}
	}
}
