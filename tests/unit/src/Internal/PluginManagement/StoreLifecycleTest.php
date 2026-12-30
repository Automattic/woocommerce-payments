<?php
/**
 * Class StoreLifecycleTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\PluginManagement;

use Exception;
use WC_Helper_Order;
use WC_Payments_Action_Scheduler_Service;
use WCPAY_UnitTestCase;
use WCPay\Internal\PluginManagement\StoreLifecycle;

/**
 * Tests for StoreLifecycle.
 */
class StoreLifecycleTest extends WCPAY_UnitTestCase {
	const FEE_NOTE_HOOK = 'wcpay_add_fee_breakdown_to_order_notes';
	const OTHER_HOOK    = 'wcpay_test_other_work';
	const ARGS          = [
		'order_id'  => 12,
		'intent_id' => 'pi_test',
	];

	public function test_the_fee_note_is_written_on_leaving_and_other_work_waits_for_the_return() {
		$due       = time() - MINUTE_IN_SECONDS;
		$fee_notes = [];
		$timeout   = null;
		add_action(
			self::FEE_NOTE_HOOK,
			function ( $order_id ) use ( &$fee_notes, &$timeout ) {
				$fee_notes[] = $order_id;
				$timeout     = apply_filters( 'http_request_args', [ 'timeout' => 70 ], 'https://example.com' )['timeout'];
			}
		);
		as_schedule_single_action( $due, self::FEE_NOTE_HOOK, self::ARGS, WC_Payments_Action_Scheduler_Service::GROUP_ID );
		as_schedule_single_action( $due, self::OTHER_HOOK, self::ARGS, WC_Payments_Action_Scheduler_Service::GROUP_ID );
		// The one-time repairs use this other group.
		as_schedule_single_action( $due, self::OTHER_HOOK, self::ARGS, 'woocommerce-payments' );

		$this->assertTrue( StoreLifecycle::leave() );
		// Asked again, as after a request that died half-way.
		$this->assertTrue( StoreLifecycle::leave() );

		$this->assertSame( [ 12 ], $fee_notes );
		$this->assertSame( 5, $timeout );
		$this->assertFalse( as_has_scheduled_action( self::OTHER_HOOK ) );

		StoreLifecycle::come_back();

		$this->assertSame( $due, as_next_scheduled_action( self::OTHER_HOOK, self::ARGS, 'woocommerce-payments' ) );
		$this->assertFalse( as_has_scheduled_action( self::FEE_NOTE_HOOK ) );
	}

	public function test_a_failing_step_is_reported_and_does_not_stop_the_later_ones() {
		wp_schedule_event( time(), 'daily', 'validate_woopay_compatibility' );
		add_filter(
			'woocommerce_order_query_args',
			function () {
				throw new Exception( 'The orders cannot be read.' );
			}
		);

		$this->assertFalse( StoreLifecycle::leave() );
		$this->assertFalse( wp_next_scheduled( 'validate_woopay_compatibility' ) );
	}

	public function test_leaving_gives_every_held_woopay_order_back_to_its_customer() {
		$customer_id = self::factory()->user->create();
		$order_ids   = [];
		update_option( 'posts_per_page', 1 );
		for ( $i = 0; $i < 2; $i++ ) {
			$order = WC_Helper_Order::create_order( 0 );
			$order->update_meta_data( 'woopay_merchant_customer_id', $customer_id );
			$order->save();
			$order_ids[] = $order->get_id();
			wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'woopay_restore_order_customer_id', [ $order->get_id() ] );
		}

		StoreLifecycle::leave();

		foreach ( $order_ids as $order_id ) {
			$this->assertSame( $customer_id, wc_get_order( $order_id )->get_customer_id() );
			$this->assertFalse( wp_next_scheduled( 'woopay_restore_order_customer_id', [ $order_id ] ) );
		}
	}
}
