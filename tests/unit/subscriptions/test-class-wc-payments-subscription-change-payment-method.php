<?php
/**
 * Class WC_Payments_Invoice_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Order_Status;
use WCPay\Exceptions\API_Exception;

/**
 * WC_Payments_Invoice_Service_Test unit tests.
 */
class WC_Payments_Subscription_Change_Payment_Method_Test extends WCPAY_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Product_Service
	 */
	private $change_payment_method_handler;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->change_payment_method_handler = new WC_Payments_Subscription_Change_Payment_Method_Handler();
	}

	/**
	 * Tests for WC_Payments_Subscription_Change_Payment_Method_Handler::update_subscription_change_payment_button().
	 */
	public function test_update_subscription_change_payment_button() {
		$this->assertSame( [], $this->change_payment_method_handler->update_subscription_change_payment_button( [], new WC_Subscription() ) );

		$failed_order = WC_Helper_Order::create_order();
		$failed_order->set_status( Order_Status::FAILED );
		$failed_order->save();
		$subscription = $this->create_payment_recovery_subscription( $failed_order );

		$default_actions = [
			'suspend'               => [
				'name' => 'suspend',
				'url'  => 'example.com',
			],
			'change_payment_method' => [
				'name' => 'Change payment',
				'url'  => 'example.com',
			],
		];

		$result = $this->change_payment_method_handler->update_subscription_change_payment_button( $default_actions, $subscription );

		$this->assertSame( [ 'suspend', 'change_payment_method' ], array_keys( $result ) );
		$this->assertSame( $default_actions['suspend'], $result['suspend'] );
		$this->assertSame( [ 'url', 'name' ], array_keys( $result['change_payment_method'] ) );
		$this->assertSame( 'Update payment method', $result['change_payment_method']['name'] );
		$this->assert_subscription_payment_url( $result['change_payment_method']['url'], $subscription->get_id() );
	}

	/**
	 * Tests for WC_Payments_Subscription_Change_Payment_Method_Handler::update_order_pay_button().
	 */
	public function test_update_order_pay_button() {
		$mock_order   = WC_Helper_Order::create_order();
		$test_actions = [
			'cancel' => [
				'url' => 'example.com',
			],
		];

		// Without a 'pay' key element, the array input should remain unchanged.
		$this->assertSame( [], $this->change_payment_method_handler->update_order_pay_button( [], $mock_order ) );
		$this->assertSame( $test_actions, $this->change_payment_method_handler->update_order_pay_button( $test_actions, $mock_order ) );

		// Add the 'pay' element.
		$test_actions['pay']['url'] = 'example.com?pay=123';
		$this->assertSame( $test_actions, $this->change_payment_method_handler->update_order_pay_button( $test_actions, $mock_order ) );

		// Set up the positive/true case.
		$mock_order->set_status( Order_Status::FAILED );
		$mock_order->update_meta_data( WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, 'in_test123' );
		$mock_order->save();
		$subscription = $this->create_payment_recovery_subscription( $mock_order );

		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			static function ( $related_order, $args = [] ) use ( $mock_order, $subscription ) {
				$id        = $related_order instanceof WC_Order ? $related_order->get_id() : $related_order;
				$relations = (array) ( $args['order_type'] ?? [] );
				return (string) $mock_order->get_id() === (string) $id
					&& ( in_array( 'any', $relations, true ) || in_array( 'renewal', $relations, true ) )
					? [ $subscription ]
					: [];
			}
		);

		$result = $this->change_payment_method_handler->update_order_pay_button( $test_actions, $mock_order );

		$this->assertSame( [ 'cancel', 'pay' ], array_keys( $result ) );
		$this->assertSame( $test_actions['cancel'], $result['cancel'] );
		$this->assertSame( [ 'url' ], array_keys( $result['pay'] ) );
		$this->assert_subscription_payment_url( $result['pay']['url'], $subscription->get_id() );
	}

	/**
	 * Creates a subscription waiting for the customer to update their payment method.
	 *
	 * @param WC_Order $failed_order The last renewal order.
	 */
	private function create_payment_recovery_subscription( WC_Order $failed_order ): WC_Subscription {
		$subscription = new class() extends WC_Subscription {
			/**
			 * Returns the base checkout link supplied by WooCommerce Subscriptions.
			 *
			 * @return string
			 */
			public function get_checkout_payment_url(): string {
				return 'https://example.org/checkout/?order-pay=' . $this->get_id() . '&pay_for_order=true&key=wc_order_subscription_fixture';
			}
		};
		$subscription->set_customer_id( $failed_order->get_customer_id() );
		$subscription->status = Order_Status::ON_HOLD;
		$subscription->set_last_order( $failed_order );
		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );
		$subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, 'in_test123' );
		$subscription->save();

		return $subscription;
	}

	/**
	 * Checks the checkout destination and stable parameters for subscription recovery.
	 *
	 * @param string $url Generated customer-facing link.
	 * @param int    $subscription_id ID of the subscription the customer must update.
	 */
	private function assert_subscription_payment_url( string $url, int $subscription_id ): void {
		$parts = wp_parse_url( $url );
		$query = [];
		wp_parse_str( $parts['query'] ?? '', $query );
		$this->assertSame( 'https', $parts['scheme'] ?? null );
		$this->assertSame( 'example.org', $parts['host'] ?? null );
		$this->assertSame( '/checkout/', $parts['path'] ?? null );
		$this->assertNotEmpty( $query['_wpnonce'] ?? '' );
		unset( $query['_wpnonce'] );
		ksort( $query );
		$this->assertSame(
			[
				'change_payment_method' => (string) $subscription_id,
				'key'                   => 'wc_order_subscription_fixture',
				'order-pay'             => (string) $subscription_id,
				'pay_for_order'         => 'true',
			],
			$query
		);
	}

	/**
	 * Tests for WC_Payments_Subscription_Change_Payment_Method_Handler::can_update_payment_method().
	 */
	public function test_can_update_payment_method() {
		$mock_subscription = new WC_Subscription();
		$mock_order        = WC_Helper_Order::create_order();

		$mock_subscription->last_order = $mock_order;
		$mock_subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );
		$mock_subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, 'in_test123' );
		$mock_subscription->save();

		// Confirm the input is unchanged on the negative case.
		foreach ( [ false, true ] as $input ) {
			$this->assertEquals( $input, $this->change_payment_method_handler->can_update_payment_method( $input, $mock_subscription ) );
		}

		$mock_subscription->status = 'on-hold';
		$this->assertFalse( $this->change_payment_method_handler->can_update_payment_method( false, $mock_subscription ) );
		$this->assertTrue( $this->change_payment_method_handler->can_update_payment_method( true, $mock_subscription ) );

		// Set up the positive case - last order is failed.
		$mock_order->set_status( 'failed' );
		$mock_order->save();
		$this->assertTrue( $this->change_payment_method_handler->can_update_payment_method( true, $mock_subscription ) );
		$this->assertTrue( $this->change_payment_method_handler->can_update_payment_method( false, $mock_subscription ) );
	}

	/**
	 * Tests for WC_Payments_Subscription_Change_Payment_Method_Handler::change_payment_method_page_title().
	 */
	public function test_change_payment_method_page_title() {
		$mock_subscription = new WC_Subscription();
		$mock_order        = WC_Helper_Order::create_order();
		$default_title     = 'Test Title';

		// Confirm the input is unchanged on the negative case.
		$this->assertSame( $default_title, $this->change_payment_method_handler->change_payment_method_page_title( $default_title, $mock_subscription ) );

		$mock_subscription->last_order = $mock_order;
		$mock_subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );
		$mock_subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, 'in_test123' );
		$mock_subscription->save();

		// Confirm the input is unchanged on the negative case.
		$this->assertSame( $default_title, $this->change_payment_method_handler->change_payment_method_page_title( $default_title, $mock_subscription ) );

		$mock_subscription->status = 'on-hold';
		$this->assertSame( $default_title, $this->change_payment_method_handler->change_payment_method_page_title( $default_title, $mock_subscription ) );

		// Set up the positive case - last order is failed.
		$mock_order->set_status( 'failed' );
		$mock_order->save();
		$this->assertSame( 'Update payment details', $this->change_payment_method_handler->change_payment_method_page_title( $default_title, $mock_subscription ) );
	}

	/**
	 * Tests for WC_Payments_Subscription_Change_Payment_Method_Handler::change_payment_method_form_submit_text().
	 */
	public function test_change_payment_method_form_submit_text() {
		$mock_subscription = new WC_Subscription();
		$mock_order        = WC_Helper_Order::create_order();
		$default_text      = 'Change payment';

		// Confirm the input is unchanged on the negative case.
		$this->assertSame( $default_text, $this->change_payment_method_handler->change_payment_method_form_submit_text( $default_text ) );

		// Simulate the change payment method request.
		$_GET['change_payment_method'] = 10;

		// Mock the wcs_get_subscription function to return our mock subscription.
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $_unused_id ) use ( $mock_subscription ) {
				return $mock_subscription;
			}
		);

		$mock_subscription->last_order = $mock_order;
		$mock_subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );
		$mock_subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, 'in_test123' );
		$mock_subscription->save();

		// Confirm the input is unchanged on the negative case.
		$this->assertSame( $default_text, $this->change_payment_method_handler->change_payment_method_form_submit_text( $default_text ) );

		$mock_subscription->status = 'on-hold';
		$this->assertSame( $default_text, $this->change_payment_method_handler->change_payment_method_form_submit_text( $default_text ) );

		// Set up the positive case - last order is failed.
		$mock_order->set_status( 'failed' );
		$mock_order->save();
		$this->assertSame( 'Update and retry payment', $this->change_payment_method_handler->change_payment_method_form_submit_text( $default_text ) );
	}
}
