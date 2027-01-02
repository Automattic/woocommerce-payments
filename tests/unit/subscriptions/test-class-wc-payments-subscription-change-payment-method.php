<?php
/**
 * Class WC_Payments_Invoice_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Order_Status;
use WCPay\Exceptions\API_Exception;
use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * WC_Payments_Invoice_Service_Test unit tests.
 */
class WC_Payments_Subscription_Change_Payment_Method_Test extends WCPAY_UnitTestCase {

	const INVOICE_ID            = 'in_test123';
	const OTHER_INVOICE_ID      = 'in_test456';
	const WCPAY_SUBSCRIPTION_ID = 'sub_test123';
	const SUBSCRIPTION_KEY      = 'wc_order_sub_key';
	const DEFAULT_TITLE         = 'Change payment method';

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

		$this->act_as( 'owner', $subscription );
		$result = $this->change_payment_method_handler->update_subscription_change_payment_button( $default_actions, $subscription );

		$this->assertSame( [ 'suspend', 'change_payment_method' ], array_keys( $result ) );
		$this->assertSame( $default_actions['suspend'], $result['suspend'] );
		$this->assertCount( 2, $result['change_payment_method'] );
		$this->assertSame( 'Update payment method', $result['change_payment_method']['name'] );
		$this->assert_subscription_payment_url( $result['change_payment_method']['url'], $subscription->get_id() );
	}

	/**
	 * A viewer who can't change the payment method, such as a gift recipient, gets no button to do it.
	 */
	public function test_subscription_actions_are_unchanged_for_viewer_who_cannot_update_payment_method() {
		$this->register_handler_hooks();
		$subscription = $this->create_subscription_needing_payment_update( WC_Helper_Order::create_order() );
		$this->act_as( 'another_customer', $subscription );
		$actions = [
			'cancel' => [
				'name' => 'Cancel',
				'url'  => 'https://example.org/cancel',
			],
		];

		$this->assertSame( $actions, apply_filters( 'wcs_view_subscription_actions', $actions, $subscription ) );
	}

	/**
	 * Another plugin's callback may return nothing. For a subscription that needs no update, that value is passed on.
	 *
	 * @dataProvider provider_filters_with_a_missing_value
	 *
	 * @param string $hook The filter.
	 */
	public function test_filters_accept_a_missing_value( string $hook ) {
		$this->register_handler_hooks();

		$this->assertNull( apply_filters( $hook, null, new WC_Subscription() ) );
	}

	/**
	 * Filters whose value other plugins can change before the handler's callback runs.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provider_filters_with_a_missing_value(): array {
		return [
			'can update payment method' => [ 'woocommerce_can_subscription_be_updated_to_new-payment-method' ],
			'page title'                => [ 'woocommerce_subscriptions_change_payment_method_page_title' ],
			'page notice'               => [ 'woocommerce_subscriptions_change_payment_method_page_notice_message' ],
		];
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
				return ( is_int( $id ) || is_string( $id ) )
					&& (string) $mock_order->get_id() === ltrim( (string) $id, '0' )
					&& ( in_array( 'any', $relations, true ) || in_array( 'renewal', $relations, true ) )
					? [ $subscription ]
					: [];
			}
		);

		$this->register_handler_hooks();
		$this->act_as( 'owner', $subscription );
		$result = apply_filters( 'woocommerce_my_account_my_orders_actions', $test_actions, $mock_order );

		$this->assertSame( [ 'cancel', 'pay' ], array_keys( $result ) );
		$this->assertSame( $test_actions['cancel'], $result['cancel'] );
		$this->assertSame( [ 'url' ], array_keys( $result['pay'] ) );
		$this->assert_subscription_payment_url( $result['pay']['url'], $subscription->get_id() );
	}

	/**
	 * A gift recipient sees the renewal order too, but can't open the page that updates the payment method.
	 */
	public function test_order_has_no_pay_link_for_viewer_who_cannot_update_payment_method() {
		$this->register_handler_hooks();
		$renewal_order = $this->create_renewal_order();
		$subscription  = $this->create_subscription_needing_payment_update( $renewal_order );
		$this->mock_wcs_get_subscriptions_for_order( [ $subscription ] );
		$this->act_as( 'another_customer', $subscription );
		$view = [
			'name' => 'View',
			'url'  => 'https://example.org/view',
		];

		$actions = apply_filters(
			'woocommerce_my_account_my_orders_actions',
			[
				'pay'  => [
					'name' => 'Pay',
					'url'  => 'https://example.org/pay',
				],
				'view' => $view,
			],
			$renewal_order
		);

		$this->assertSame( [ 'view' => $view ], $actions );
	}

	/**
	 * Mocks the wcs_get_subscriptions_for_order function return.
	 *
	 * @param WC_Subscription[] $subscriptions The subscriptions to return to wcs_get_subscriptions_for_order calls.
	 */
	private function mock_wcs_get_subscriptions_for_order( $subscriptions ) {
		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			function ( $_unused_order ) use ( $subscriptions ) {
				return $subscriptions;
			}
		);
	}

	/**
	 * Creates a subscription waiting for the customer to update their payment method.
	 *
	 * @param WC_Order $failed_order The last renewal order.
	 */
	private function create_payment_recovery_subscription( WC_Order $failed_order ): WC_Subscription {
		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $failed_order->get_customer_id() );
		$subscription->status = Order_Status::ON_HOLD;
		$subscription->set_last_order( $failed_order );
		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );
		$subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, 'in_test123' );
		$subscription->save();
		$subscription->checkout_payment_url = 'https://example.org/checkout/?order-pay=' . $subscription->get_id() . '&pay_for_order=true&key=wc_order_subscription_fixture';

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
	}

	/**
	 * @dataProvider provider_title_viewers
	 */
	public function test_change_payment_method_page_title_by_viewer( string $viewer, string $expected_title, string $status = 'on-hold' ) {
		$this->register_handler_hooks();
		$subscription         = $this->create_subscription_needing_payment_update( WC_Helper_Order::create_order() );
		$subscription->status = $status;
		$this->act_as( $viewer, $subscription );

		$title = apply_filters( 'woocommerce_subscriptions_change_payment_method_page_title', self::DEFAULT_TITLE, $subscription );

		$this->assertSame( $expected_title, $title );
	}

	public function provider_title_viewers() {
		return [
			'owner'                                 => [ 'owner', 'Update payment details' ],
			'owner on a healthy subscription'       => [ 'owner', 'Change payment method', 'active' ],
			'another customer'                      => [ 'another_customer', 'Change payment method' ],
			'guest on a subscription without owner' => [ 'guest_on_subscription_without_owner', 'Change payment method' ],
		];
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

	/**
	 * @dataProvider provider_store_api_requests
	 */
	public function test_store_api_refuses_payment_submission_for_renewal_with_failed_invoice( string $method, string $pending_invoice_id, $expected_error ) {
		$this->register_handler_hooks();
		$renewal_order = $this->create_renewal_order();
		$this->mock_wcs_get_subscriptions_for_order( [ $this->create_subscription_needing_payment_update( $renewal_order, $pending_invoice_id ) ] );

		$error = null;
		try {
			do_action( 'woocommerce_store_api_checkout_update_order_from_request', $renewal_order, new WP_REST_Request( $method, '/wc/store/v1/checkout/' . $renewal_order->get_id() ) );
		} catch ( RouteException $e ) {
			$error = [ $e->getErrorCode(), $e->getCode() ];
		}

		$this->assertSame( $expected_error, $error );
	}

	public function provider_store_api_requests() {
		return [
			'payment submission'                    => [ 'POST', self::INVOICE_ID, [ 'wcpay_subscription_payment_method_update_required', 400 ] ],
			'draft update'                          => [ 'PUT', self::INVOICE_ID, null ],
			'subscription waits on another invoice' => [ 'POST', self::OTHER_INVOICE_ID, [ 'wcpay_subscription_payment_method_update_required', 400 ] ],
		];
	}

	/**
	 * The Store API's order payment route saves the request's addresses on the order right after it fires
	 * `woocommerce_store_api_checkout_update_customer_from_request`, so a refusal must come from that action
	 * to leave the renewal order unchanged.
	 *
	 * @dataProvider provider_store_api_order_payment_requests
	 */
	public function test_store_api_refuses_order_payment_before_the_order_is_updated( bool $order_in_route, $expected_error ) {
		$this->register_handler_hooks();
		$renewal_order = $this->create_renewal_order();
		$this->mock_wcs_get_subscriptions_for_order( [ $this->create_subscription_needing_payment_update( $renewal_order ) ] );

		if ( $order_in_route ) {
			$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $renewal_order->get_id() );
			$request->set_url_params( [ 'id' => (string) $renewal_order->get_id() ] );
		} else {
			// The cart checkout route has no order in its path; an `id` in the body names no order to pay.
			$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
			$request->set_body_params( [ 'id' => $renewal_order->get_id() ] );
		}

		$error = null;
		try {
			do_action( 'woocommerce_store_api_checkout_update_customer_from_request', new WC_Customer(), $request );
		} catch ( RouteException $e ) {
			$error = [ $e->getErrorCode(), $e->getCode() ];
		}

		$this->assertSame( $expected_error, $error );
	}

	public function provider_store_api_order_payment_requests() {
		return [
			'order payment route'          => [ true, [ 'wcpay_subscription_payment_method_update_required', 400 ] ],
			'cart checkout with a body id' => [ false, null ],
		];
	}

	/**
	 * The classic checkout creates no order and takes no payment once a `woocommerce_checkout_process` callback adds an
	 * error notice. A renewal put in the cart earlier gets here without passing the page that asks for a card update.
	 *
	 * @dataProvider provider_classic_checkout_carts
	 *
	 * @param bool     $has_invoice      Whether the renewal order has a Stripe Billing invoice.
	 * @param bool     $is_in_cart       Whether the cart holds the renewal.
	 * @param string[] $expected_notices The error notices.
	 */
	public function test_classic_checkout_refuses_renewal_in_cart_with_failed_invoice( bool $has_invoice, bool $is_in_cart, array $expected_notices ) {
		$this->register_handler_hooks();
		$renewal_order = $has_invoice ? $this->create_renewal_order() : WC_Helper_Order::create_order();
		$this->mock_wcs_get_subscriptions_for_order( [ $this->create_subscription_needing_payment_update( $renewal_order ) ] );
		WC_Subscriptions::wcs_cart_contains_renewal(
			function () use ( $renewal_order, $is_in_cart ) {
				return $is_in_cart ? [ 'subscription_renewal' => [ 'renewal_order_id' => $renewal_order->get_id() ] ] : false;
			}
		);

		do_action( 'woocommerce_checkout_process' );
		$notices = wp_list_pluck( wc_get_notices( 'error' ), 'notice' );
		wc_clear_notices();
		WC_Subscriptions::wcs_cart_contains_renewal( null );

		$this->assertSame( $expected_notices, $notices );
	}

	/**
	 * Carts submitted on the classic checkout.
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: string[]}>
	 */
	public function provider_classic_checkout_carts(): array {
		return [
			'renewal waiting on its invoice' => [ true, true, [ "This renewal can't be paid here. Update your subscription's payment details in My Account, or contact the store." ] ],
			'renewal without an invoice'     => [ false, true, [] ],
			'no renewal'                     => [ true, false, [] ],
		];
	}

	public function test_pay_action_sends_the_owner_to_update_the_payment_method() {
		$this->register_handler_hooks();
		$renewal_order = $this->create_renewal_order();
		$subscription  = $this->create_subscription_needing_payment_update( $renewal_order );
		// Listed last, so array_pop() would pick it: a sibling waiting on another invoice.
		$sibling = $this->create_subscription_needing_payment_update( WC_Helper_Order::create_order(), self::OTHER_INVOICE_ID );
		$this->mock_wcs_get_subscriptions_for_order( [ $subscription, $sibling ] );
		$this->act_as( 'owner', $subscription );

		$location = $this->get_attempted_redirect(
			function () use ( $renewal_order ) {
				do_action( 'woocommerce_before_pay_action', $renewal_order );
			}
		);

		$this->assertNotNull( $location );
		$query = [];
		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		// The endpoint is the subscription's own checkout payment URL with the two update arguments added.
		$this->assertSame( $subscription->get_checkout_payment_url(), remove_query_arg( [ 'change_payment_method', '_wpnonce' ], $location ) );
		$this->assertSame( 'wc_order_sub_key', $query['key'] ?? null );
		$this->assertSame( (string) $subscription->get_id(), $query['change_payment_method'] ?? null );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'] ?? '' ) );
	}

	/**
	 * @dataProvider provider_submitters_not_sent_to_update_the_payment_method
	 */
	public function test_pay_action_stops_other_submissions_without_the_update_url( string $viewer, string $pending_invoice_id ) {
		$this->register_handler_hooks();
		$renewal_order = $this->create_renewal_order();
		$subscription  = $this->create_subscription_needing_payment_update( $renewal_order, $pending_invoice_id );
		$this->mock_wcs_get_subscriptions_for_order( [ $subscription ] );
		$this->act_as( $viewer, $subscription );

		$location = $this->get_attempted_redirect(
			function () use ( $renewal_order ) {
				do_action( 'woocommerce_before_pay_action', $renewal_order );
			}
		);
		$notices  = wc_get_notices( 'error' );
		wc_clear_notices();

		$this->assertSame( wc_get_page_permalink( 'myaccount' ), $location );
		$this->assertSame( 'This order cannot be paid for here.', $notices[0]['notice'] ?? null );
	}

	public function provider_submitters_not_sent_to_update_the_payment_method() {
		return [
			'another customer'                             => [ 'another_customer', self::INVOICE_ID ],
			'guest on a subscription without owner'        => [ 'guest_on_subscription_without_owner', self::INVOICE_ID ],
			'owner, subscription waits on another invoice' => [ 'owner', self::OTHER_INVOICE_ID ],
		];
	}

	public function test_order_without_invoice_is_left_to_the_chosen_payment_method() {
		$this->register_handler_hooks();
		$order        = WC_Helper_Order::create_order();
		$subscription = $this->create_subscription_needing_payment_update( $order );
		$this->mock_wcs_get_subscriptions_for_order( [ $subscription ] );
		$this->act_as( 'owner', $subscription );

		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $order->get_id() ) );
		$location = $this->get_attempted_redirect(
			function () use ( $order ) {
				do_action( 'woocommerce_before_pay_action', $order );
			}
		);

		$this->assertNull( $location );
	}

	/**
	 * Registers the handler's hooks on a store with the Stripe Billing setting off. The setting only decides how new
	 * subscriptions are billed; the ones already linked to Stripe Billing stay linked.
	 */
	private function register_handler_hooks() {
		update_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME, '0' );
		$this->change_payment_method_handler->init_hooks();
	}

	/**
	 * Creates an order linked to a Stripe Billing invoice.
	 *
	 * @return WC_Order
	 */
	private function create_renewal_order() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, self::INVOICE_ID );
		$order->save();

		return $order;
	}

	/**
	 * Creates a WooPayments subscription that is on hold after its last order failed, waiting on an invoice.
	 * The test double serves its checkout payment URL, keyed with SUBSCRIPTION_KEY, from its parent order.
	 *
	 * @param WC_Order $last_order         The subscription's last order, set to failed.
	 * @param string   $pending_invoice_id The invoice the subscription waits on.
	 * @return WC_Subscription
	 */
	private function create_subscription_needing_payment_update( WC_Order $last_order, string $pending_invoice_id = self::INVOICE_ID ) {
		$last_order->set_status( 'failed' );
		$last_order->save();

		$parent_order = WC_Helper_Order::create_order();
		$parent_order->set_order_key( self::SUBSCRIPTION_KEY );
		$parent_order->save();

		$subscription         = new WC_Subscription();
		$subscription->status = 'on-hold';
		$subscription->set_parent( $parent_order );
		$subscription->set_last_order( $last_order );
		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, self::WCPAY_SUBSCRIPTION_ID );
		$subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, $pending_invoice_id );
		$subscription->save();

		return $subscription;
	}

	/**
	 * Signs in as the given viewer. The subscription's owner gets the capability subscriptions core gives owners;
	 * for the ownerless case that owner is user 0, as the capability mapper compares user IDs.
	 *
	 * @param string          $viewer       owner, another_customer or guest_on_subscription_without_owner.
	 * @param WC_Subscription $subscription The subscription.
	 */
	private function act_as( string $viewer, $subscription ) {
		$owner_id = 'guest_on_subscription_without_owner' === $viewer ? 0 : self::factory()->user->create( [ 'role' => 'customer' ] );
		$this->grant_payment_method_capability( $owner_id, $subscription->get_id() );

		if ( 'owner' === $viewer ) {
			wp_set_current_user( $owner_id );
		} elseif ( 'another_customer' === $viewer ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		} else {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Grants a user the capability subscriptions core gives a subscription's owner to update its payment method.
	 *
	 * @param int $user_id         The owner.
	 * @param int $subscription_id The subscription.
	 */
	private function grant_payment_method_capability( int $user_id, int $subscription_id ) {
		add_filter(
			'user_has_cap',
			function ( $allcaps, $caps, $args ) use ( $user_id, $subscription_id ) {
				if ( 'edit_shop_subscription_payment_method' === $args[0] && $user_id === (int) $args[1] && (int) ( $args[2] ?? 0 ) === $subscription_id ) {
					$allcaps['edit_shop_subscription_payment_method'] = true;
				}
				return $allcaps;
			},
			10,
			3
		);
	}

	/**
	 * Runs $act and returns the URL it tried to redirect to, or null. The redirect is stopped before exit().
	 *
	 * @param callable $act The code under test.
	 * @return string|null
	 *
	 * @throws Exception When the code under test throws something other than the intercepted redirect.
	 */
	private function get_attempted_redirect( callable $act ) {
		$location  = null;
		$intercept = function ( $url ) use ( &$location ) {
			$location = $url;
			throw new Exception( 'Redirect intercepted.' );
		};
		add_filter( 'wp_redirect', $intercept );

		try {
			$act();
		} catch ( Exception $e ) {
			if ( null === $location ) {
				throw $e;
			}
		}

		return $location;
	}
}
