<?php
/**
 * Class UnpaidOrderPaymentCheckServiceTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\Service;

use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Intention;
use WC_Helper_Order;
use WC_Order;
use WC_Payment_Gateway_WCPay;
use WC_Payments;
use WCPAY_UnitTestCase;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Exceptions\API_Exception;
use WCPay\Internal\Logger;
use WCPay\Internal\Service\UnpaidOrderPaymentCheckService;

/**
 * Unpaid order payment check service unit tests. The order service is the real one.
 */
class UnpaidOrderPaymentCheckServiceTest extends WCPAY_UnitTestCase {
	private const INTENT_ID = 'pi_unpaid_order';

	/**
	 * @var UnpaidOrderPaymentCheckService
	 */
	private $sut;

	/**
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_gateway;

	public function set_up() {
		parent::set_up();

		$this->mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$this->sut          = new UnpaidOrderPaymentCheckService( $this->mock_gateway, WC_Payments::get_order_service(), $this->createMock( Logger::class ) );
	}

	/**
	 * @dataProvider provider_payments_that_keep_the_order
	 */
	public function test_records_the_payment_and_keeps_the_order( string $intent_status, string $expected_order_status, string $expected_note ) {
		$order = $this->create_unpaid_order();
		$this->mock_payment( $order, $intent_status );
		// The plugin's own instance of the service is on the filter too.
		remove_all_filters( 'woocommerce_cancel_unpaid_order' );
		$this->sut->init_hooks();

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Asks as WooCommerce's timer does.
		$this->assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_order_status, $order->get_status() );
		// Refunds need the charge.
		$this->assertSame( 'ch_unpaid_order', $order->get_meta( '_charge_id' ) );
		$this->assertStringContainsString( $expected_note, $this->get_notes( $order ) );
	}

	public function provider_payments_that_keep_the_order(): array {
		return [
			'paid'       => [ 'succeeded', 'processing', 'its payment had succeeded' ],
			'authorized' => [ 'requires_capture', 'on-hold', 'its payment had been authorized' ],
		];
	}

	/**
	 * @dataProvider provider_payments_that_change_nothing
	 */
	public function test_leaves_the_order_pending( string $intent_status, bool $is_intent_of_order, bool $expected_cancel ) {
		$order = $this->create_unpaid_order();
		$this->mock_payment( $order, $intent_status, $is_intent_of_order ? [] : [ 'metadata' => [ 'order_id' => $order->get_id() + 1 ] ] );

		$this->assertSame( $expected_cancel, $this->sut->keep_order_with_payment( true, $order ) );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	public function provider_payments_that_change_nothing(): array {
		return [
			'still processing'     => [ 'processing', true, false ],
			'abandoned 3DS'        => [ 'requires_action', true, true ],
			'paid for other order' => [ 'succeeded', false, true ],
		];
	}

	/**
	 * Asking again for each order could hold up the timer for minutes, so the next order is kept without a request.
	 *
	 * @dataProvider provider_temporary_failures
	 */
	public function test_temporary_failure_keeps_this_order_and_the_next( \Throwable $error ) {
		$this->mock_failed_request( $error );

		$this->assertFalse( $this->sut->keep_order_with_payment( true, $this->create_unpaid_order() ) );
		$this->assertFalse( $this->sut->keep_order_with_payment( true, $this->create_unpaid_order() ) );
	}

	public function provider_temporary_failures(): array {
		return [
			'server not reachable'    => [ new API_Exception( 'Timed out', 'wcpay_http_request_failed', 500 ) ],
			'too many requests'       => [ new API_Exception( 'Slow down', 'rate_limit', 429 ) ],
			'store not connected'     => [ new API_Exception( 'Not connected', 'wcpay_wpcom_not_connected', 409 ) ],
			'unreadable answer'       => [ new API_Exception( 'Unable to decode', 'wcpay_unparseable_or_null_body', 200 ) ],
			'answer is not a payment' => [ new \TypeError( 'Not an array' ) ],
		];
	}

	public function test_payment_that_does_not_exist_lets_the_timer_cancel() {
		$this->mock_failed_request( new API_Exception( 'No such payment_intent', 'resource_missing', 404 ) );

		$this->assertTrue( $this->sut->keep_order_with_payment( true, $this->create_unpaid_order() ) );
	}

	/**
	 * @dataProvider provider_orders_not_checked
	 */
	public function test_does_not_ask_about_other_orders( bool $cancel, string $gateway_id, string $intent_id ) {
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->assertSame( $cancel, $this->sut->keep_order_with_payment( $cancel, $this->create_unpaid_order( $gateway_id, $intent_id ) ) );
	}

	public function provider_orders_not_checked(): array {
		return [
			'already kept'          => [ false, 'woocommerce_payments', self::INTENT_ID ],
			'other gateway'         => [ true, 'cod', self::INTENT_ID ],
			'payment never started' => [ true, 'woocommerce_payments', '' ],
		];
	}

	public function test_keeps_a_paid_order_that_was_put_back_to_pending() {
		$this->mock_wcpay_request( Get_Intention::class, 0 );
		$order = $this->create_unpaid_order();
		$order->update_meta_data( '_wcpay_completed_intent_id', self::INTENT_ID );
		$order->save();

		$this->assertFalse( $this->sut->keep_order_with_payment( true, $order ) );
	}

	public function test_keeps_the_order_while_another_request_records_the_payment() {
		$order = $this->create_unpaid_order();
		$this->mock_payment( $order, 'succeeded' );
		set_transient( 'wcpay_processing_intent_' . $order->get_id(), self::INTENT_ID, MINUTE_IN_SECONDS );

		$this->assertFalse( $this->sut->keep_order_with_payment( true, $order ) );

		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( '', $this->get_notes( $order ) );
	}

	/**
	 * The late event skips a paid order's card, so renewals would have no card to charge.
	 */
	public function test_saves_the_card_of_a_subscription_order() {
		$order = $this->create_unpaid_order();
		$this->mock_payment( $order, 'succeeded' );
		$this->mock_gateway->method( 'is_payment_recurring' )->with( $order->get_id() )->willReturn( true );
		$this->mock_gateway->expects( $this->once() )->method( 'ensure_payment_method_token_for_order' )->with( $order, 'pm_unpaid_order' );

		$this->sut->keep_order_with_payment( true, $order );
	}

	public function test_records_the_payment_when_the_card_cannot_be_saved() {
		$order = $this->create_unpaid_order();
		$this->mock_payment( $order, 'succeeded' );
		$this->mock_gateway->method( 'is_payment_recurring' )->willReturn( true );
		$this->mock_gateway->method( 'ensure_payment_method_token_for_order' )->willThrowException( new \Exception( 'No customer' ) );

		$this->assertFalse( $this->sut->keep_order_with_payment( true, $order ) );

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertStringContainsString( 'Unable to save payment method for subscription', $this->get_notes( $order ) );
	}

	/**
	 * An uncaught error would stop the timer before the next order.
	 */
	public function test_keeps_a_paid_order_that_cannot_be_recorded() {
		$order = $this->create_unpaid_order();
		$this->mock_payment( $order, 'succeeded' );
		$this->mock_gateway->method( 'is_payment_recurring' )->willThrowException( new \Error( 'Broken by another plugin' ) );

		$this->assertFalse( $this->sut->keep_order_with_payment( true, $order ) );
	}

	private function create_unpaid_order( string $gateway_id = 'woocommerce_payments_ideal', string $intent_id = self::INTENT_ID ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $gateway_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		return $order;
	}

	private function mock_payment( WC_Order $order, string $status, array $overrides = [] ): void {
		$intent = WC_Helper_Intention::create_intention(
			$overrides + [
				'id'                => self::INTENT_ID,
				'status'            => $status,
				'amount'            => 5000,
				'payment_method_id' => 'pm_unpaid_order',
				'charge'            => [ 'id' => 'ch_unpaid_order' ],
				'metadata'          => [ 'order_id' => $order->get_id() ],
			]
		);
		$this->mock_wcpay_request( Get_Intention::class, 1, self::INTENT_ID )
			->method( 'format_response' )
			->willReturn( $intent );
	}

	private function mock_failed_request( \Throwable $error ): void {
		$this->mock_wcpay_request( Get_Intention::class, 1, self::INTENT_ID )
			->method( 'format_response' )
			->willThrowException( $error );
	}

	private function get_notes( WC_Order $order ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}
}
