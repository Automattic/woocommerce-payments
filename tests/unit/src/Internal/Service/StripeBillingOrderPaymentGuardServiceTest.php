<?php
/**
 * Class StripeBillingOrderPaymentGuardServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use PHPUnit\Framework\MockObject\MockObject;
use WC_Helper_Order;
use WC_Order;
use WC_Payments_Invoice_Service;
use WCPay\Constants\Order_Status;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\StripeBillingOrderPaymentGuardService;
use WCPAY_UnitTestCase;
use RuntimeException;
use WP_REST_Request;

/**
 * StripeBillingOrderPaymentGuardService unit tests.
 *
 * The suite defines `wcs_get_subscriptions()` as a test double, so whether a subscriptions engine runs is decided
 * through the legacy proxy, whose `call_function()` alone is mocked.
 */
class StripeBillingOrderPaymentGuardServiceTest extends WCPAY_UnitTestCase {
	const INVOICE_ID       = 'in_test_123';
	const OTHER_INVOICE_ID = 'in_test_456';

	/**
	 * @var LegacyProxy|MockObject
	 */
	private $mock_legacy_proxy;

	/**
	 * @var StripeBillingOrderPaymentGuardService
	 */
	private $guard;

	/**
	 * Whether the simulated subscriptions engine runs.
	 *
	 * @var bool
	 */
	private $engine_runs = false;

	public function set_up() {
		parent::set_up();

		$this->mock_legacy_proxy = $this->getMockBuilder( LegacyProxy::class )->onlyMethods( [ 'call_function' ] )->getMock();
		$this->mock_legacy_proxy->method( 'call_function' )->willReturnCallback(
			function ( string $name, ...$params ) {
				if ( 'function_exists' === $name && 'wcs_get_subscriptions' === $params[0] ) {
					return $this->engine_runs;
				}
				return $name( ...$params );
			}
		);

		$this->guard = new StripeBillingOrderPaymentGuardService( $this->mock_legacy_proxy );
		$this->guard->init_hooks();
	}

	public function tear_down() {
		unset( $_GET['pay_for_order'], $_GET['key'], $GLOBALS['wp']->query_vars['order-pay'] );
		parent::tear_down();
	}

	public function test_hooks_in_before_woocommerce_handles_the_order_pay_form() {
		$guard_priority = has_action( 'wp', [ $this->guard, 'detect_order_pay_request' ] );
		$form_priority  = has_action( 'wp', [ 'WC_Form_Handler', 'pay_action' ] );

		$this->assertIsInt( $guard_priority );
		$this->assertIsInt( $form_priority );
		$this->assertLessThan( $form_priority, $guard_priority );
	}

	/**
	 * @return array
	 */
	public function provide_order_pay_endpoint_cases(): array {
		return [
			'invoice, no engine'    => [ false, self::INVOICE_ID, false ],
			'invoice, engine runs'  => [ true, self::INVOICE_ID, true ],
			'no invoice, no engine' => [ false, '', true ],
		];
	}

	/**
	 * @dataProvider provide_order_pay_endpoint_cases
	 */
	public function test_on_the_order_pay_endpoint_only_an_invoice_order_without_an_engine_needs_no_payment( bool $engine_runs, string $invoice_id, bool $expected ) {
		$this->engine_runs = $engine_runs;
		$order             = $this->create_failed_order( $invoice_id );

		$this->open_order_pay_endpoint( $order );

		$this->assertSame( $expected, $order->needs_payment() );
	}

	public function test_outside_customer_payment_the_order_still_needs_payment_and_can_be_marked_paid() {
		$order   = $this->create_failed_order( self::INVOICE_ID );
		$request = new WP_REST_Request( 'PUT' );
		$request->set_param( 'id', $order->get_id() );
		$request->set_param( 'set_paid', true );

		$this->assertTrue( $order->needs_payment() );

		$response = ( new \WC_REST_Orders_Controller() )->update_item( $request );

		$this->assertNotWPError( $response );
		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	public function test_another_order_on_the_same_order_pay_request_still_needs_payment() {
		$named = $this->create_failed_order( self::INVOICE_ID );
		$other = $this->create_failed_order( self::OTHER_INVOICE_ID );

		$this->open_order_pay_endpoint( $named );

		$this->assertTrue( $other->needs_payment() );
	}

	public function test_the_store_api_order_payment_route_refuses_such_an_order() {
		$order   = $this->create_failed_order( self::INVOICE_ID );
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() );
		$request->set_param( 'id', $order->get_id() );

		$result = $this->dispatch_through_route( '/wc/store/v1/checkout/(?P<id>[\d]+)', 'POST', $request );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpay_stripe_billing_invoice_order', $result->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $result->get_error_data() );
		// Nothing lingers for the rest of the request.
		$this->assertTrue( $order->needs_payment() );
	}

	public function test_the_store_api_order_payment_route_lets_other_orders_through() {
		$order   = $this->create_failed_order( '' );
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() );
		$request->set_param( 'id', $order->get_id() );

		$this->assertNull( $this->dispatch_through_route( '/wc/store/v1/checkout/(?P<id>[\d]+)', 'POST', $request ) );
	}

	public function test_other_rest_routes_are_left_alone() {
		$order   = $this->create_failed_order( self::INVOICE_ID );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/orders/' . $order->get_id() );
		$request->set_param( 'id', $order->get_id() );

		$this->assertNull( $this->dispatch_through_route( '/wc/v3/orders/(?P<id>[\d]+)', 'PUT', $request ) );
		$this->assertTrue( $order->needs_payment() );
	}

	public function test_my_account_offers_no_pay_action_for_such_orders() {
		$blocked = $this->create_failed_order( self::INVOICE_ID );
		$other   = $this->create_failed_order( '' );

		$this->assertArrayNotHasKey( 'pay', wc_get_account_orders_actions( $blocked ) );
		$this->assertArrayHasKey( 'pay', wc_get_account_orders_actions( $other ) );
	}

	public function test_the_order_pay_page_explains_why_the_order_cannot_be_paid() {
		$order = $this->create_failed_order( self::INVOICE_ID );
		wp_set_current_user( $order->get_customer_id() );
		$this->request_order_pay( $order, $order->get_order_key() );

		ob_start();
		\WC_Shortcode_Checkout::output( [] );
		$output = ob_get_clean();

		$this->assertStringContainsString( 'This subscription renewal is billed automatically, so it cannot be paid on this page.', $output );
		$this->assertStringContainsString( 'it cannot be paid for', $output );
		$this->assertStringNotContainsString( 'id="order_review"', $output );
	}

	public function test_a_guest_order_gets_woocommerces_own_flow_without_the_explanation() {
		$order = $this->create_failed_order( self::INVOICE_ID );
		$order->set_customer_id( 0 );
		$order->save();
		wp_set_current_user( 0 );
		$this->request_order_pay( $order, $order->get_order_key() );

		ob_start();
		\WC_Shortcode_Checkout::output( [] );
		$output = ob_get_clean();

		$this->assertStringNotContainsString( 'billed automatically', $output );
		$this->assertStringNotContainsString( 'id="order_review"', $output );
	}

	/**
	 * @return array
	 */
	public function provide_requests_without_an_explanation(): array {
		return [
			'no order key'                  => [ 'no_key', 'owner', Order_Status::FAILED ],
			'wrong order key'               => [ 'wrong_key', 'owner', Order_Status::FAILED ],
			'another customer'              => [ 'right_key', 'someone_else', Order_Status::FAILED ],
			'order not payable in any case' => [ 'right_key', 'owner', Order_Status::COMPLETED ],
		];
	}

	/**
	 * @dataProvider provide_requests_without_an_explanation
	 */
	public function test_the_explanation_is_only_for_the_customer_of_an_otherwise_payable_order( string $key, string $user, string $status ) {
		$order = $this->create_failed_order( self::INVOICE_ID );
		$order->set_status( $status );
		$order->save();
		wp_set_current_user( 'owner' === $user ? $order->get_customer_id() : self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$this->request_order_pay( $order, 'right_key' === $key ? $order->get_order_key() : 'wc_order_wrong' );
		if ( 'no_key' === $key ) {
			unset( $_GET['key'] );
		}

		ob_start();
		$this->guard->maybe_explain_on_order_pay();
		$output = ob_get_clean();

		$this->assertSame( '', $output );
	}

	/**
	 * @return array
	 */
	public function provide_engine_states(): array {
		return [
			'no engine: blocked'     => [ false, false ],
			'engine runs: reachable' => [ true, true ],
		];
	}

	/**
	 * @dataProvider provide_engine_states
	 */
	public function test_a_direct_order_pay_submission_reaches_the_before_pay_action_only_while_an_engine_runs( bool $engine_runs, bool $expected ) {
		$this->engine_runs = $engine_runs;
		$order             = $this->create_failed_order( self::INVOICE_ID );
		wp_set_current_user( $order->get_customer_id() );
		// The endpoint is attached to an ordinary page here, not the configured checkout page.
		$this->open_order_pay_endpoint( $order );
		$_GET['key']                       = $order->get_order_key();
		$_POST['woocommerce_pay']          = '1';
		$_REQUEST['woocommerce-pay-nonce'] = wp_create_nonce( 'woocommerce-pay' );
		$reached_payment                   = false;
		$buffer_level                      = ob_get_level();
		$stop_before_payment               = new RuntimeException( 'Payment reached' );
		add_action(
			'woocommerce_before_pay_action',
			static function () use ( $stop_before_payment ) {
				// Stop before the payment itself; reaching this point is what is checked.
				throw $stop_before_payment;
			}
		);

		try {
			\WC_Form_Handler::pay_action();
		} catch ( RuntimeException $exception ) {
			$this->assertSame( $stop_before_payment, $exception );
			$reached_payment = true;
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			unset( $_POST['woocommerce_pay'], $_REQUEST['woocommerce-pay-nonce'] );
		}

		$this->assertSame( $expected, $reached_payment );
	}

	/**
	 * Simulates WordPress reaching the `wp` action on a request for the order-pay endpoint of an order.
	 *
	 * @param WC_Order $order The order the endpoint names.
	 */
	private function open_order_pay_endpoint( WC_Order $order ) {
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();
		$this->guard->detect_order_pay_request();
	}

	/**
	 * Opens the order-pay page for an order with an order key.
	 *
	 * @param WC_Order $order     The order.
	 * @param string   $order_key The key in the URL.
	 */
	private function request_order_pay( WC_Order $order, string $order_key ) {
		$this->open_order_pay_endpoint( $order );
		$_GET['pay_for_order'] = 'true';
		$_GET['key']           = $order_key;
	}

	/**
	 * Runs the dispatch filter with a registered route's handler, as WordPress does once the request is authorized.
	 *
	 * @param string          $route   Route pattern.
	 * @param string          $method  HTTP method.
	 * @param WP_REST_Request $request The request.
	 *
	 * @return mixed
	 */
	private function dispatch_through_route( string $route, string $method, WP_REST_Request $request ) {
		/** This filter is documented in WordPress's wp-includes/rest-api/class-wp-rest-server.php */
		return apply_filters( 'rest_dispatch_request', null, $request, $route, $this->get_route_handler( $route, $method ) );
	}

	/**
	 * The registered handler of a REST route for a method.
	 *
	 * @param string $route  Route pattern.
	 * @param string $method HTTP method.
	 *
	 * @return array
	 */
	private function get_route_handler( string $route, string $method ): array {
		$routes = rest_get_server()->get_routes();
		if ( ! isset( $routes[ $route ] ) ) {
			$this->markTestSkipped( "This WooCommerce version does not register $route." );
		}

		foreach ( $routes[ $route ] as $handler ) {
			if ( ! empty( $handler['methods'][ $method ] ) ) {
				return $handler;
			}
		}

		$this->fail( "No $method handler for $route." );
	}

	/**
	 * Creates a failed order, linked to a Stripe Billing invoice when an ID is given.
	 *
	 * @param string $invoice_id Stripe invoice ID, or '' for none.
	 *
	 * @return WC_Order
	 */
	private function create_failed_order( string $invoice_id ): WC_Order {
		$customer_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		$order       = WC_Helper_Order::create_order( $customer_id );
		$order->set_status( Order_Status::FAILED );
		if ( '' !== $invoice_id ) {
			$order->update_meta_data( WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, $invoice_id );
		}
		$order->save();

		return $order;
	}
}
