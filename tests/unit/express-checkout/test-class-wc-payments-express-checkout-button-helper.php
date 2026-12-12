<?php
/**
 * These tests make assertions against class WC_Payments_Express_Checkout_Button_Helper.
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Payment_Method;
use WCPay\Database_Cache;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\Session_Rate_Limiter;

/**
 * WC_Payments_Express_Checkout_Button_Helper_Test class.
 */
class WC_Payments_Express_Checkout_Button_Helper_Test extends WCPAY_UnitTestCase {
	/**
	 * Used to get the settings.
	 *
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_wcpay_gateway;

	/**
	 * WC_Payments_Account instance.
	 *
	 * @var WC_Payments_Account
	 */
	private $mock_wcpay_account;

	/**
	 * Caller's cart and session while a case uses its own cart.
	 *
	 * @var array{WC_Cart|null, WC_Session|null}|null
	 */
	private $original_cart_and_session;

	/**
	 * The caller's shipping singleton and its slot while a case uses its own shipping state.
	 *
	 * @var array{ReflectionProperty, WC_Shipping|null}|null
	 */
	private $original_shipping;

	/**
	 * Express Checkout Helper instance.
	 *
	 * @var WC_Payments_Express_Checkout_Button_Helper
	 */
	private $system_under_test;

	const COMPLETE_GB_ADDRESS = [
		'first_name' => 'Jane',
		'last_name'  => 'Smith',
		'address_1'  => '1 High Street',
		'city'       => 'London',
		'postcode'   => 'SW1A 1AA',
		'country'    => 'GB',
	];

	const COMPLETE_US_ADDRESS = [
		'first_name' => 'John',
		'last_name'  => 'Doe',
		'address_1'  => '1 Main Street',
		'city'       => 'New York',
		'state'      => 'NY',
		'postcode'   => '10001',
		'country'    => 'US',
	];

	const ADDITIONAL_FIELD_ID = 'wcpay-test/purchase-order';

	const WRONG_ORDER_KEY = 'wc_order_notthekey';

	private const AMAZON_PAY_GATEWAY_OPTION_PREFIX = 'wcpay_amazon_cart_test_';

	/**
	 * Sets up things all tests need.
	 */
	public function set_up() {
		$this->capture_option_cache(
			'woocommerce_flat_rate_settings',
			'woocommerce_flat_rate',
			'_transient_shipping-transient-version',
			'_transient_timeout_shipping-transient-version',
			'_transient_wc_shipping_method_count',
			'_transient_timeout_wc_shipping_method_count',
			'_transient_wc_shipping_method_count_legacy',
			'_transient_timeout_wc_shipping_method_count_legacy'
		);
		parent::set_up();
		$this->restore_captured_option_cache_on_tear_down();

		// Keep the shipping registry and packages from the cart and zone fixtures local to each test.
		$shipping_instance = new ReflectionProperty( WC_Shipping::class, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$shipping_instance->setAccessible( true );
		}
		$this->original_shipping = [ $shipping_instance, $shipping_instance->getValue() ];
		$shipping_instance->setValue( null, null );

		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::wcs_cart_contains_renewal( null );
		WC_Subscriptions::wcs_cart_contains_resubscribe( null );
		WC_Subscriptions::wcs_cart_contains_switches( null );
		WC_Subscriptions::set_wcs_order_contains_subscription( null );
		WC_Subscriptions::wcs_order_contains_renewal( null );

		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_gateway = $this->make_wcpay_gateway();

		$this->mock_wcpay_gateway->update_option( 'express_checkout_product_methods', [ 'payment_request', 'woopay' ] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [ 'payment_request', 'woopay' ] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [ 'payment_request', 'woopay' ] );

		$this->system_under_test = new WC_Payments_Express_Checkout_Button_Helper( $this->mock_wcpay_gateway, $this->mock_wcpay_account );
	}

	/**
	 * Starts with a real, empty cart without modifying the caller's cart or session.
	 */
	private function set_up_cart(): void {
		if ( null !== $this->original_cart_and_session ) {
			return;
		}

		$this->original_cart_and_session = [ WC()->cart, WC()->session ];

		WC()->session = new WC_Session_Handler();
		WC()->session->set( 'cart', [] );
		WC()->cart = new WC_Cart();
	}

	/**
	 * Provides real configured shipping for the product and cart eligibility paths.
	 */
	private function set_up_shipping_zone(): void {

		$zone = new WC_Shipping_Zone();
		$zone->set_zone_name( 'Worldwide' );
		$zone->set_zone_order( 1 );
		$zone->save();

		self::set_shipping_method_cost( $zone->add_shipping_method( 'flat_rate' ), '5' );
		self::set_shipping_method_cost( $zone->add_shipping_method( 'local_pickup' ), '1' );
	}

	/**
	 * Sets up a nonempty cart with a purchasable, shippable product and calculated totals.
	 */
	private function set_up_paid_cart(): void {
		$this->set_up_cart();
		$this->set_up_shipping_zone();

		$this->put_product_in_cart( WC_Helper_Product::create_simple_product() );
	}

	/**
	 * Seeds the cart for an eligibility check and lets WooCommerce calculate the totals.
	 *
	 * @param WC_Product $product The product in the cart.
	 */
	private function put_product_in_cart( WC_Product $product ): void {
		$cart = WC()->cart;
		$cart->get_cart(); // Load the empty session before populating its cart.
		$key = $cart->generate_cart_id( $product->get_id() );
		$cart->set_cart_contents(
			[
				$key => [
					'key'          => $key,
					'data'         => $product,
					'product_id'   => $product->get_id(),
					'variation_id' => 0,
					'variation'    => [],
					'quantity'     => 1,
				],
			]
		);
		// Run the cart totals and shipping hooks with the seeded item.
		$cart->calculate_totals();
	}

	public function tear_down() {
		unset( $GLOBALS['wp']->query_vars['order-pay'] );
		unset( $_GET['key'], $_GET['pay_for_order'] );
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		wp_set_current_user( 0 );
		if ( null !== $this->original_cart_and_session ) {
			[ WC()->cart, WC()->session ]    = $this->original_cart_and_session;
			$this->original_cart_and_session = null;
		}
		remove_filter( 'wc_tax_enabled', '__return_true' );
		remove_filter( 'wc_tax_enabled', '__return_false' );
		remove_filter( 'pre_option_woocommerce_tax_display_cart', [ $this, '__return_excl' ] );
		remove_filter( 'pre_option_woocommerce_tax_display_cart', [ $this, '__return_incl' ] );

		try {
			parent::tear_down();
		} finally {
			if ( null !== $this->original_shipping ) {
				[ $shipping_instance, $shipping ] = $this->original_shipping;
				$shipping_instance->setValue( null, $shipping );
				$this->original_shipping = null;
			}
		}
	}

	public function __return_excl() {
		return 'excl';
	}

	public function __return_incl() {
		return 'incl';
	}

	/**
	 * @return WC_Payment_Gateway_WCPay
	 */
	private function make_wcpay_gateway() {
		$mock_api_client               = $this->createMock( WC_Payments_API_Client::class );
		$mock_customer_service         = $this->createMock( WC_Payments_Customer_Service::class );
		$mock_token_service            = $this->createMock( WC_Payments_Token_Service::class );
		$mock_action_scheduler_service = $this->createMock( WC_Payments_Action_Scheduler_Service::class );
		$mock_rate_limiter             = $this->createMock( Session_Rate_Limiter::class );
		$mock_order_service            = $this->createMock( WC_Payments_Order_Service::class );
		$mock_dpps                     = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$mock_payment_method           = $this->createMock( UPE_Payment_Method::class );
		$mock_payment_method->method( 'get_id' )->willReturn( CardDefinition::get_id() );

		return new WC_Payment_Gateway_WCPay(
			$mock_api_client,
			$this->mock_wcpay_account,
			$mock_customer_service,
			$mock_token_service,
			$mock_action_scheduler_service,
			$mock_payment_method,
			[ 'card' => $mock_payment_method ],
			$mock_order_service,
			$mock_dpps,
			$this->createMock( WC_Payments_Localization_Service::class ),
			$this->createMock( WC_Payments_Fraud_Service::class ),
			$this->createMock( Duplicates_Detection_Service::class ),
			$mock_rate_limiter
		);
	}

	/**
	 * Creates a helper on the cart page with a connected account and an express checkout method enabled,
	 * so should_show_express_checkout_button() reaches the cart checks.
	 *
	 * @return WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private function create_helper_on_cart_with_express_checkout_enabled() {
		$this->mock_wcpay_account
			->method( 'is_stripe_connected' )
			->willReturn( true );
		WC_Payments::mode()->dev();

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page', 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		return $helper;
	}

	public function test_has_subscription_product_on_cart() {
		WC_Subscriptions_Product::$is_subscription = true;
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );

		$this->assertTrue( $helper->has_subscription_product() );

		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
	}

	public function test_has_subscription_product_on_product_page_with_no_subscription_product() {
		WC_Subscriptions_Product::$is_subscription = false;
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( false );

		$this->assertFalse( $helper->has_subscription_product() );

		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
	}

	public function test_has_subscription_product_on_product_page_with_subscription_product() {
		WC_Subscriptions_Product::$is_subscription = true;
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( false );

		$this->assertTrue( $helper->has_subscription_product() );

		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
	}

	public function test_has_subscription_product_on_cart_with_renewal() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::wcs_cart_contains_renewal(
			function () {
				return true;
			}
		);

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );

		$this->assertTrue( $helper->has_subscription_product() );

		WC_Subscriptions::wcs_cart_contains_renewal( null );
	}

	public function test_has_subscription_product_on_checkout_with_resubscribe() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::wcs_cart_contains_resubscribe(
			function () {
				return true;
			}
		);

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( true );

		$this->assertTrue( $helper->has_subscription_product() );

		WC_Subscriptions::wcs_cart_contains_resubscribe( null );
	}

	public function test_has_subscription_product_on_checkout_with_switch() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::wcs_cart_contains_switches(
			function () {
				return true;
			}
		);

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( true );

		$this->assertTrue( $helper->has_subscription_product() );

		WC_Subscriptions::wcs_cart_contains_switches( null );
	}

	public function test_has_subscription_product_on_cart_with_no_subscription_variants() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );

		$this->assertFalse( $helper->has_subscription_product() );
	}

	public function test_named_cart_context_reads_cart_state_without_page_context() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		// No is_cart()/is_checkout() stubbing: the point is that this works with no page context.
		$this->assertSame( 'off_session', $this->system_under_test->get_setup_future_usage( 'cart' ) );
	}

	public function test_named_cart_context_detects_renewal_carts() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::wcs_cart_contains_renewal(
			function () {
				return true;
			}
		);

		$this->assertSame( 'off_session', $this->system_under_test->get_setup_future_usage( 'cart' ) );
	}

	public function test_named_cart_context_is_null_for_a_plain_cart() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$this->assertNull( $this->system_under_test->get_setup_future_usage( 'cart' ) );
	}

	/**
	 * @dataProvider provider_cart_totals_in_stripe_minor_units
	 */
	public function test_get_cart_total_in_stripe_minor_units_reads_the_totals_the_cart_holds( string $currency, int $expected ) {
		update_option( 'woocommerce_currency', $currency );
		$this->set_up_cart();
		$this->assertSame( 0, $this->system_under_test->get_cart_total_in_stripe_minor_units( 'cart' ) );
		$product = WC_Helper_Product::create_simple_product();
		$this->put_product_in_cart( $product );
		// A later price change reaches the totals only once WooCommerce recalculates them.
		$product->set_price( 25 );

		$this->assertSame( $expected, $this->system_under_test->get_cart_total_in_stripe_minor_units( 'cart' ) );
		$this->assertSame( $expected, $this->system_under_test->get_cart_total_in_stripe_minor_units( 'checkout' ) );
	}

	public function provider_cart_totals_in_stripe_minor_units(): array {
		return [
			'two-decimal currency'  => [ Currency_Code::UNITED_STATES_DOLLAR, 1000 ],
			'zero-decimal currency' => [ Currency_Code::JAPANESE_YEN, 10 ],
		];
	}

	public function test_get_cart_total_in_stripe_minor_units_is_null_outside_the_cart_and_checkout_or_without_a_cart() {
		$this->assertNull( $this->system_under_test->get_cart_total_in_stripe_minor_units( 'product' ) );
		$this->assertNull( $this->system_under_test->get_cart_total_in_stripe_minor_units( 'pay_for_order' ) );
		$this->assertNull( $this->system_under_test->get_cart_total_in_stripe_minor_units( '' ) );

		// The tear down puts back the cart `set_up_cart()` saved.
		$this->set_up_cart();
		WC()->cart = null;
		$this->assertNull( $this->system_under_test->get_cart_total_in_stripe_minor_units( 'checkout' ) );
	}

	public function test_get_setup_future_usage_is_off_session_for_a_subscription_cart() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$helper = $this->make_helper_for_context( 'cart' );

		$this->assertSame( 'off_session', $helper->get_setup_future_usage() );
	}

	public function test_get_setup_future_usage_is_null_for_a_plain_cart() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$helper = $this->make_helper_for_context( 'cart' );

		$this->assertNull( $helper->get_setup_future_usage() );
	}

	public function test_get_setup_future_usage_is_off_session_on_a_subscription_product_page() {
		WC_Subscriptions_Product::$is_subscription = true;
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$helper = $this->make_helper_for_context( 'product' );

		$this->assertSame( 'off_session', $helper->get_setup_future_usage() );
	}

	/**
	 * Counterpart to the test above. The subscription-product stub defaults to true, so
	 * without this the product branch would assert `off_session` for every product page
	 * and pin nothing.
	 */
	public function test_get_setup_future_usage_is_null_on_a_non_subscription_product_page() {
		WC_Subscriptions_Product::$is_subscription = false;
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$helper = $this->make_helper_for_context( 'product' );

		$this->assertNull( $helper->get_setup_future_usage() );
	}

	public function test_get_setup_future_usage_filter_can_declare_off_session() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$seen_context = null;
		$filter       = function ( $value, $context ) use ( &$seen_context ) {
			$seen_context = $context;
			return 'off_session';
		};
		add_filter( 'wcpay_express_checkout_setup_future_usage', $filter, 10, 2 );

		$actual = $this->system_under_test->get_setup_future_usage( 'cart' );

		remove_filter( 'wcpay_express_checkout_setup_future_usage', $filter, 10 );

		$this->assertSame( 'off_session', $actual );
		$this->assertSame( 'cart', $seen_context );
	}

	public function test_get_setup_future_usage_filter_can_suppress_off_session() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$filter = function () {
			return null;
		};
		add_filter( 'wcpay_express_checkout_setup_future_usage', $filter );

		$actual = $this->system_under_test->get_setup_future_usage( 'cart' );

		remove_filter( 'wcpay_express_checkout_setup_future_usage', $filter );

		$this->assertNull( $actual );
	}

	/**
	 * Pay-for-order reads the order, not the cart. The cart predicates can be false
	 * while the gateway still saves the payment method for the subscription on the order.
	 */
	public function test_get_setup_future_usage_reads_the_order_for_pay_for_order() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return true;
			}
		);
		$this->set_order_pay_endpoint( WC_Helper_Order::create_order() );

		$actual = $this->system_under_test->get_setup_future_usage( 'pay_for_order' );

		$this->assertSame( 'off_session', $actual );
	}

	public function test_get_setup_future_usage_is_null_for_a_pay_for_order_without_a_subscription() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		$this->set_order_pay_endpoint( WC_Helper_Order::create_order() );

		$actual = $this->system_under_test->get_setup_future_usage( 'pay_for_order' );

		$this->assertNull( $actual );
	}

	/**
	 * The order-pay page carries the order in a query var. `get_current_order()` reads the
	 * admin globals, where `$post` is the checkout page on the front end — so resolving
	 * through it returns no order and the subscription goes undetected.
	 */
	public function test_pay_for_order_resolves_the_order_from_the_query_var() {
		$order = WC_Helper_Order::create_order();

		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function ( $order_id ) use ( $order ) {
				// Answers only for this exact order, so resolving the checkout page — or
				// nothing at all — cannot pass this.
				return (int) $order_id === $order->get_id();
			}
		);
		$this->set_order_pay_endpoint( $order );

		$this->assertSame( 'off_session', $this->system_under_test->get_setup_future_usage( 'pay_for_order' ) );
	}

	/**
	 * Scripts are enqueued on `wp_enqueue_scripts`, while core validates the order key on
	 * `the_content` — so without a key check here, an anonymous visitor walking order IDs
	 * would read each order's `setup_future_usage` out of the localized params.
	 *
	 * @dataProvider provider_unauthorized_order_pay_requests
	 *
	 * @param string $key_mode Whether the request carries a 'valid', 'missing', 'wrong', 'empty' or 'array' order key.
	 * @param bool   $as_guest Whether to make the request logged out.
	 */
	public function test_get_setup_future_usage_does_not_read_an_order_without_authorization( string $key_mode, bool $as_guest ) {
		$order = WC_Helper_Order::create_order();

		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function ( $order_id ) use ( $order ) {
				return (int) $order_id === $order->get_id();
			}
		);

		// The authorized request first, so the assertion below is about authorization and
		// not about the order failing to look like a subscription.
		$this->set_order_pay_endpoint( $order );
		$this->assertSame( 'off_session', $this->system_under_test->get_setup_future_usage( 'pay_for_order' ) );

		switch ( $key_mode ) {
			case 'missing':
				unset( $_GET['key'] );
				break;
			case 'wrong':
				$_GET['key'] = 'wc_order_notthekey';
				break;
			case 'empty':
				$_GET['key'] = '';
				break;
			case 'array':
				// `wc_clean()` recurses into arrays, so an unguarded key reaches `hash_equals()`
				// as an array and fatals instead of failing closed.
				$_GET['key'] = [ $order->get_order_key() ];
				break;
		}

		if ( $as_guest ) {
			wp_set_current_user( 0 );
		}

		$this->assertNull( $this->system_under_test->get_setup_future_usage( 'pay_for_order' ) );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provider_unauthorized_order_pay_requests() {
		return [
			'no order key'                   => [ 'missing', false ],
			'wrong order key'                => [ 'wrong', false ],
			'empty order key'                => [ 'empty', false ],
			'order key sent as an array'     => [ 'array', false ],
			'valid key but not the customer' => [ 'valid', true ],
		];
	}

	/**
	 * A renewal order carries the renewed subscription by reference rather than as a
	 * subscription line item, so `wcs_order_contains_subscription()` alone misses it.
	 */
	public function test_get_setup_future_usage_recognises_a_renewal_order() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return false;
			}
		);
		WC_Subscriptions::wcs_order_contains_renewal(
			function () {
				return true;
			}
		);

		$this->set_order_pay_endpoint( WC_Helper_Order::create_order() );

		$actual = $this->system_under_test->get_setup_future_usage( 'pay_for_order' );

		$this->assertSame( 'off_session', $actual );
	}

	/**
	 * Off the order-pay endpoint there is no order to read, and the subscription
	 * predicates must not be handed a non-order in its place.
	 */
	public function test_get_setup_future_usage_is_null_when_no_order_resolves() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return true;
			}
		);
		WC_Subscriptions::wcs_order_contains_renewal(
			function () {
				return true;
			}
		);

		$actual = $this->system_under_test->get_setup_future_usage( 'pay_for_order' );

		$this->assertNull( $actual );
	}

	/**
	 * Callers that omit the argument still resolve via `get_button_context()`.
	 */
	public function test_get_setup_future_usage_resolves_pay_for_order_with_no_argument() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function () {
				return true;
			}
		);
		$this->set_order_pay_endpoint( WC_Helper_Order::create_order() );

		$helper = $this->make_helper_for_context( 'pay_for_order' );

		$this->assertSame( 'off_session', $helper->get_setup_future_usage() );
	}

	/**
	 * Every client consumer gates on truthiness while the server infers from `null !==`, so
	 * a filter returning anything other than 'off_session' or null has the two sides
	 * disagreeing about the same payment.
	 *
	 * @dataProvider provider_non_canonical_filter_returns
	 *
	 * @param mixed $returned What the filter hands back.
	 */
	public function test_get_setup_future_usage_normalises_non_canonical_filter_returns( $returned ) {
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );

		$filter = function () use ( $returned ) {
			return $returned;
		};
		add_filter( 'wcpay_express_checkout_setup_future_usage', $filter );

		$actual = $this->system_under_test->get_setup_future_usage( 'cart' );

		remove_filter( 'wcpay_express_checkout_setup_future_usage', $filter );

		$this->assertNull( $actual );
	}

	/**
	 * Data provider for the filter normalisation test.
	 *
	 * @return array
	 */
	public function provider_non_canonical_filter_returns() {
		return [
			'__return_false' => [ false ],
			'__return_true'  => [ true ],
			'empty string'   => [ '' ],
			'on_session'     => [ 'on_session' ],
			'zero'           => [ 0 ],
		];
	}

	/**
	 * Puts a real order on the order-pay endpoint, the way the front end does. Resolution
	 * is deliberately left unmocked — mocking it is what hid the order going unresolved
	 * outside the admin.
	 *
	 * @param WC_Order $order Order being paid.
	 */
	private function set_order_pay_endpoint( WC_Order $order ) {
		global $wp;

		$wp->query_vars['order-pay'] = (string) $order->get_id();

		// An authorized request: the payment link carries the order key, and the visitor is
		// the customer it belongs to. Both are what core requires before it will render the
		// pay form, so anything less never reaches the express checkout button either.
		$_GET['key'] = $order->get_order_key();
		wp_set_current_user( $order->get_user_id() );
	}

	/**
	 * Builds a helper whose page context is pinned, so context-dependent predicates
	 * can be exercised off an actual request.
	 *
	 * @param string $context Button context to report: 'product', 'cart', 'checkout' or
	 *                        'pay_for_order'.
	 *
	 * @return WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private function make_helper_for_context( string $context ) {
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( 'product' === $context );
		$helper->method( 'is_cart' )->willReturn( 'cart' === $context );
		// The order-pay page is part of checkout, so `is_checkout()` is true there too.
		$helper->method( 'is_checkout' )->willReturn( in_array( $context, [ 'checkout', 'pay_for_order' ], true ) );
		$helper->method( 'is_pay_for_order_page' )->willReturn( 'pay_for_order' === $context );

		return $helper;
	}

	public function test_common_get_button_settings() {
		$this->assertEquals(
			[
				'type'   => 'default',
				'theme'  => 'dark',
				'height' => '48',
				'radius' => '',
			],
			$this->system_under_test->get_common_button_settings()
		);
	}

	public function test_cart_prices_include_tax_with_tax_disabled() {
		add_filter( 'wc_tax_enabled', '__return_false' );
		$this->assertTrue( $this->system_under_test->cart_prices_include_tax() );
	}

	public function test_cart_prices_include_tax_with_tax_enabled_and_display_incl() {
		add_filter( 'wc_tax_enabled', '__return_true' ); // reset in tear_down.
		add_filter( 'pre_option_woocommerce_tax_display_cart', [ $this, '__return_incl' ] ); // reset in tear_down.

		$this->assertTrue( $this->system_under_test->cart_prices_include_tax() );
	}

	public function test_cart_prices_include_tax_with_tax_enabled_and_display_excl() {
		add_filter( 'wc_tax_enabled', '__return_true' ); // reset in tear_down.
		add_filter( 'pre_option_woocommerce_tax_display_cart', [ $this, '__return_excl' ] ); // reset in tear_down.

		$this->assertFalse( $this->system_under_test->cart_prices_include_tax() );
	}

	public function test_get_total_label() {
		$this->mock_wcpay_account->method( 'get_statement_descriptor' )
			->willReturn( 'Google Pay' );

		$result = $this->system_under_test->get_total_label();

		$this->assertEquals( 'Google Pay (via WooCommerce)', $result );
	}

	public function test_get_total_label_with_filter() {
		$this->mock_wcpay_account->method( 'get_statement_descriptor' )
			->willReturn( 'Google Pay' );

		add_filter(
			'wcpay_payment_request_total_label_suffix',
			function () {
				return ' (via WooPayments)';
			}
		);

		$result = $this->system_under_test->get_total_label();

		$this->assertEquals( 'Google Pay (via WooPayments)', $result );

		remove_all_filters( 'wcpay_payment_request_total_label_suffix' );
	}

	public function test_get_quantity_preserves_decimal_on_decimal_stores() {
		// Stores that sell in fractional units (e.g. fabric by the metre) swap the
		// default integer stock-amount filter for a float one; mirror that here so
		// wc_stock_amount() keeps the fraction instead of truncating it.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$_POST['qty'] = '0.25';

			$result = $this->system_under_test->get_quantity();
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
			unset( $_POST['qty'] );
		}

		$this->assertEqualsWithDelta( 0.25, $result, 0.0001 );
	}

	public function test_get_quantity_preserves_decimal_from_woopay_quantity_key() {
		// WooPay posts the quantity as `quantity`; it must be preserved the same way.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		try {
			$_POST['quantity'] = '0.25';

			$result = $this->system_under_test->get_quantity();
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
			unset( $_POST['quantity'] );
		}

		$this->assertEqualsWithDelta( 0.25, $result, 0.0001 );
	}

	public function test_get_quantity_returns_integer_on_default_stores() {
		try {
			$_POST['qty'] = '3';

			$result = $this->system_under_test->get_quantity();
		} finally {
			unset( $_POST['qty'] );
		}

		$this->assertSame( 3, $result );
	}

	public function test_should_show_express_checkout_button_for_tokenized_ece_with_billing_email() {
		// Total is 100 USD, which is above both payment methods (Affirm and AfterPay) minimums.
		$order = $this->create_shipped_order();
		$this->set_order_address( $order, 'shipping', self::COMPLETE_US_ADDRESS );

		$helper = $this->make_helper_for_pay_for_order_page( $order );

		$this->assertTrue( $helper->should_show_express_checkout_button() );
	}

	public function test_should_show_express_checkout_button_for_pay_for_order_without_billing_email() {
		// Order created without a billing email (e.g. by the merchant). The email is captured
		// from the wallet at payment time, so the button should still be offered.
		$order = $this->create_shipped_order();
		$order->set_billing_email( '' );
		$this->set_order_address( $order, 'shipping', self::COMPLETE_US_ADDRESS );

		$helper = $this->make_helper_for_pay_for_order_page( $order );

		$this->assertTrue( $helper->should_show_express_checkout_button() );
	}

	/**
	 * The express checkout sends the order's saved billing address to the Store API, which rejects
	 * one the checkout would reject. The pre-11.0 fallback must agree with WooCommerce's own check.
	 *
	 * @dataProvider provider_pay_for_order_billing_addresses
	 */
	public function test_pay_for_order_button_depends_on_the_billing_address( array $billing_address, bool $expected, string $checked_since = '' ) {
		// Before WooCommerce 9.9 the order's addresses are only checked for their format, so the
		// payment may fail there, as it did before this check existed.
		if ( '' !== $checked_since && version_compare( WC_VERSION, $checked_since, '<' ) ) {
			$expected = true;
		}

		$order = $this->create_fee_only_order( $billing_address );

		$this->assertSame( $expected, $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button(), 'Store API validation' );
		$this->assertSame( $expected, $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button(), 'Fallback validation' );
	}

	public function provider_pay_for_order_billing_addresses(): array {
		return [
			'no address'                                 => [ [], false, '9.9.0-dev' ],
			'only a country'                             => [ [ 'country' => 'GB' ], false, '9.9.0-dev' ],
			'complete, phone and email left to wallet'   => [ self::COMPLETE_GB_ADDRESS, true ],
			'complete with a state'                      => [ self::COMPLETE_US_ADDRESS, true ],
			'missing a field the country requires'       => [ array_merge( self::COMPLETE_GB_ADDRESS, [ 'city' => '' ] ), false, '9.9.0-dev' ],
			'blank field the country does not require'   => [ array_merge( self::COMPLETE_GB_ADDRESS, [ 'state' => '' ] ), true ],
			// The Store API blanks a state it doesn't know, and then requires one.
			'state that is not valid for the country'    => [ array_merge( self::COMPLETE_US_ADDRESS, [ 'state' => 'XX' ] ), false, '9.9.0-dev' ],
			'postcode that is not valid for the country' => [ array_merge( self::COMPLETE_GB_ADDRESS, [ 'postcode' => '123' ] ), false ],
			'phone that is not valid'                    => [ array_merge( self::COMPLETE_GB_ADDRESS, [ 'phone' => 'not a phone' ] ), false ],
			// The address schema limits the phone to 100 characters from WooCommerce 11.3.
			'phone longer than the Store API allows'     => [ array_merge( self::COMPLETE_GB_ADDRESS, [ 'phone' => str_repeat( '1', 101 ) ] ), false, '11.3.0-dev' ],
			'lowercase country the Store API normalises' => [ array_merge( self::COMPLETE_GB_ADDRESS, [ 'country' => 'gb' ] ), true ],
		];
	}

	/**
	 * Before WooCommerce 11.3 the Store API response texturizes address fields, turning " - " into
	 * "&#8211;", which the request then rejects as a phone (woocommerce/woocommerce#69161).
	 */
	public function test_pay_for_order_button_follows_how_the_store_api_formats_the_phone() {
		$order    = $this->create_fee_only_order( array_merge( self::COMPLETE_GB_ADDRESS, [ 'phone' => '020 - 7946 0000' ] ) );
		$expected = version_compare( WC_VERSION, '11.3.0-dev', '>=' );

		$this->assertSame( $expected, $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		$this->assertSame( $expected, $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
	}

	public function test_pay_for_order_button_is_hidden_when_the_store_does_not_sell_to_the_billing_country() {
		$this->skip_before_wc_9_9();
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', [ 'US' ] );
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );

		try {
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
		} finally {
			delete_option( 'woocommerce_allowed_countries' );
			delete_option( 'woocommerce_specific_allowed_countries' );
		}
	}

	public function test_pay_for_order_button_is_hidden_when_a_shipped_order_has_no_shipping_address() {
		$this->skip_before_wc_9_9();
		// Has a product that needs shipping, a billing address and no shipping address.
		$order = $this->create_shipped_order();

		$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
	}

	public function test_pay_for_order_button_is_shown_for_a_shipped_order_without_a_shipping_address_when_the_store_ships_to_billing_only() {
		$this->skip_before_wc_ships_existing_orders_to_billing();
		update_option( 'woocommerce_ship_to_destination', 'billing_only' );
		// Has a product that needs shipping, a billing address and no shipping address.
		$order = $this->create_shipped_order();

		try {
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			delete_option( 'woocommerce_ship_to_destination' );
		}
	}

	public function test_pay_for_order_button_is_hidden_when_a_store_ships_to_billing_only_and_the_order_keeps_an_incomplete_shipping_address() {
		$this->skip_before_wc_ships_existing_orders_to_billing();
		update_option( 'woocommerce_ship_to_destination', 'billing_only' );
		// The order already ships elsewhere, so the Store API keeps its shipping address as saved,
		// without the express checkout's "-" for a blank last name.
		$order = $this->create_shipped_order();
		$this->set_order_address( $order, 'shipping', array_merge( self::COMPLETE_GB_ADDRESS, [ 'last_name' => '' ] ) );

		try {
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			delete_option( 'woocommerce_ship_to_destination' );
		}
	}

	public function test_pay_for_order_button_ignores_the_shipping_address_of_an_order_that_does_not_ship() {
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		$this->set_order_address( $order, 'shipping', [ 'city' => 'London' ] );

		$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
	}

	public function test_pay_for_order_button_does_not_save_changes_to_the_order() {
		$order = $this->create_fee_only_order( array_merge( self::COMPLETE_US_ADDRESS, [ 'state' => 'XX' ] ) );

		$this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button();

		$this->assertSame( 'XX', wc_get_order( $order->get_id() )->get_billing_state() );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_billing_phone() );
	}

	public function test_pay_for_order_button_checks_the_shipping_address_format_of_an_order_that_does_not_ship() {
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		$this->set_order_address( $order, 'shipping', array_merge( self::COMPLETE_GB_ADDRESS, [ 'postcode' => '123' ] ) );

		$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
	}

	public function test_pay_for_order_button_is_shown_when_the_shipping_last_name_is_blank() {
		// The express checkout sends "-" for a blank shipping last name.
		$order = $this->create_shipped_order();
		$this->set_order_address( $order, 'shipping', array_merge( self::COMPLETE_US_ADDRESS, [ 'last_name' => '' ] ) );

		$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
	}

	/**
	 * The fallback checks the shipping country from the order's shipping lines; upstream reads the
	 * visitor's cart, which is empty on a payment link, so only the fallback is checked here.
	 */
	public function test_pay_for_order_fallback_checks_the_shipping_country_unless_the_order_is_local_pickup() {
		$this->skip_before_wc_9_9();
		update_option( 'woocommerce_ship_to_countries', 'specific' );
		update_option( 'woocommerce_specific_ship_to_countries', [ 'US' ] );
		$order = $this->create_shipped_order();
		$this->set_order_address( $order, 'shipping', self::COMPLETE_GB_ADDRESS );

		try {
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button(), 'Flat rate' );

			foreach ( $order->get_shipping_methods() as $shipping_item ) {
				$shipping_item->set_method_id( 'local_pickup' );
				$shipping_item->save();
			}

			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button(), 'Local pickup' );
		} finally {
			delete_option( 'woocommerce_ship_to_countries' );
			delete_option( 'woocommerce_specific_ship_to_countries' );
		}
	}

	public function test_pay_for_order_button_is_shown_without_a_phone_when_the_wallet_provides_a_required_one() {
		update_option( 'woocommerce_checkout_phone_field', 'required' );
		// WooCommerce caches the country locale, which reads this option, for the request.
		WC()->countries->locale = [];
		$order                  = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );

		try {
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
		} finally {
			delete_option( 'woocommerce_checkout_phone_field' );
			WC()->countries->locale = [];
		}
	}

	public function test_pay_for_order_button_is_shown_when_an_address_validator_checks_the_phone_the_wallet_provides() {
		$this->skip_without_additional_checkout_fields();
		$order     = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		$validator = function ( WP_Error $errors, array $fields ) {
			if ( isset( $fields['phone'] ) && ! WC_Validation::is_phone( $fields['phone'] ) ) {
				$errors->add( 'invalid_phone', 'Invalid phone' );
			}
		};
		add_action( 'woocommerce_blocks_validate_location_address_fields', $validator, 10, 2 );

		try {
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			remove_action( 'woocommerce_blocks_validate_location_address_fields', $validator, 10 );
		}
	}

	/**
	 * @dataProvider provider_pay_for_order_woopay_orders
	 */
	public function test_pay_for_order_woopay_needs_the_details_the_wallet_would_fill( array $billing_address, array $shipping_address, bool $expected_woopay, string $checked_since = '' ) {
		// Older WooCommerce versions don't check the field, so WooPay can pay the order there.
		if ( '' !== $checked_since && version_compare( WC_VERSION, $checked_since, '<' ) ) {
			$expected_woopay = true;
		}

		update_option( 'woocommerce_checkout_phone_field', 'required' );
		WC()->countries->locale = [];
		$order                  = empty( $shipping_address ) ? $this->create_fee_only_order( $billing_address ) : $this->create_shipped_order();
		if ( ! empty( $shipping_address ) ) {
			$this->set_order_address( $order, 'billing', $billing_address );
			$this->set_order_address( $order, 'shipping', $shipping_address );
		}

		try {
			foreach ( [
				'Store API validation' => false,
				'Fallback validation'  => true,
			] as $path => $use_fallback ) {
				$helper = $this->make_helper_for_pay_for_order_page( $order, $use_fallback );
				$this->assertSame( $expected_woopay, $helper->is_pay_for_order_supported_by_woopay(), "WooPay, $path" );
				$this->assertTrue( $helper->should_show_express_checkout_button(), "Express checkout, $path" );
			}
		} finally {
			delete_option( 'woocommerce_checkout_phone_field' );
			WC()->countries->locale = [];
		}
	}

	public function provider_pay_for_order_woopay_orders(): array {
		$complete_billing = array_merge(
			self::COMPLETE_GB_ADDRESS,
			[
				'email' => 'jane@example.com',
				'phone' => '020 7946 0000',
			]
		);

		// The shipping address needs its own phone when the phone is required.
		$complete_shipping = array_merge( self::COMPLETE_US_ADDRESS, [ 'phone' => '212 555 0100' ] );

		return [
			'complete billing address'   => [ $complete_billing, [], true ],
			'no email'                   => [ array_merge( $complete_billing, [ 'email' => '' ] ), [], true ],
			'no phone'                   => [ array_merge( $complete_billing, [ 'phone' => '' ] ), [], false, '9.9.0-dev' ],
			'complete shipping address'  => [ $complete_billing, $complete_shipping, true ],
			'shipping without last name' => [ $complete_billing, array_merge( $complete_shipping, [ 'last_name' => '' ] ), false, '9.9.0-dev' ],
		];
	}

	public function test_pay_for_order_woopay_is_hidden_when_the_order_address_is_rejected() {
		$order = $this->create_fee_only_order(
			array_merge(
				self::COMPLETE_GB_ADDRESS,
				[
					'email'    => 'jane@example.com',
					'postcode' => '123',
				]
			)
		);

		$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->is_pay_for_order_supported_by_woopay() );
	}

	public function test_pay_for_order_woopay_is_hidden_without_the_order_key() {
		$order  = $this->create_fee_only_order(
			array_merge(
				self::COMPLETE_GB_ADDRESS,
				[
					'email' => 'jane@example.com',
					'phone' => '020 7946 0000',
				]
			)
		);
		$helper = $this->make_helper_for_pay_for_order_page( $order );

		$_GET['key'] = self::WRONG_ORDER_KEY;

		$this->assertFalse( $helper->is_pay_for_order_supported_by_woopay() );
	}

	public function test_pay_for_order_button_is_hidden_when_validation_throws_an_error() {
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		$throw = function () {
			throw new Error( 'A third-party filter failed.' );
		};
		add_filter( 'woocommerce_order_get_billing_country', $throw );
		$logged = $this->capture_wcpay_logs();

		try {
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button() );
		} finally {
			remove_filter( 'woocommerce_order_get_billing_country', $throw );
			wcpay_get_test_container()->reset_all_replacements();
		}

		$this->assertContains( 'The Pay for Order address check failed: Error: A third-party filter failed.', $logged->getArrayCopy() );
	}

	public function test_pay_for_order_button_is_hidden_without_the_order_key() {
		$order  = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		$helper = $this->make_helper_for_pay_for_order_page( $order );

		$_GET['key'] = self::WRONG_ORDER_KEY;

		$this->assertFalse( $helper->should_show_express_checkout_button() );
	}

	public function test_pay_for_order_buttons_are_hidden_for_a_user_who_cannot_pay_the_order() {
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		$order->set_customer_id( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$order->save();
		$helper = $this->make_helper_for_pay_for_order_page( $order );

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$this->assertFalse( $helper->should_show_express_checkout_button() );
		$this->assertFalse( $helper->is_pay_for_order_supported_by_woopay() );
	}

	public function test_pay_for_order_button_takes_a_saved_required_address_field_into_account() {
		$this->skip_before_wc_9_9();
		$this->skip_without_additional_checkout_fields();
		$original_locale = WC()->countries->locale;
		woocommerce_register_additional_checkout_field(
			[
				'id'       => self::ADDITIONAL_FIELD_ID,
				'label'    => 'Door code',
				'location' => 'address',
				'required' => true,
			]
		);

		try {
			// The country locale lists address fields and is cached for the request.
			WC()->countries->locale = [];

			$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );

			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button(), 'Not saved, Store API validation' );
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button(), 'Not saved, fallback validation' );

			Automattic\WooCommerce\Blocks\Package::container()
				->get( Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class )
				->persist_field_for_order( self::ADDITIONAL_FIELD_ID, '1234', $order, 'billing', false );
			$order->save();

			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button(), 'Saved, Store API validation' );
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order, true )->should_show_express_checkout_button(), 'Saved, fallback validation' );
		} finally {
			__internal_woocommerce_blocks_deregister_checkout_field( self::ADDITIONAL_FIELD_ID );
			WC()->countries->locale = $original_locale;
		}
	}

	public function test_pay_for_order_button_is_hidden_when_the_store_has_a_required_contact_checkout_field() {
		$this->skip_without_additional_checkout_fields();
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		woocommerce_register_additional_checkout_field(
			[
				'id'       => self::ADDITIONAL_FIELD_ID,
				'label'    => 'Purchase order number',
				'location' => 'contact',
				'required' => true,
			]
		);

		try {
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			__internal_woocommerce_blocks_deregister_checkout_field( self::ADDITIONAL_FIELD_ID );
		}
	}

	public function test_pay_for_order_button_is_shown_when_the_store_has_a_conditionally_hidden_required_checkout_field() {
		$this->skip_without_additional_checkout_fields();
		if ( ! method_exists( Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields::class, 'is_conditional_field' ) ) {
			$this->markTestSkipped( 'Conditionally required checkout fields need a newer WooCommerce.' );
		}
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		woocommerce_register_additional_checkout_field(
			[
				'id'       => self::ADDITIONAL_FIELD_ID,
				'label'    => 'Purchase order number',
				'location' => 'order',
				// Hidden by a rule, so the request schema doesn't require it.
				'required' => true,
				'hidden'   => [
					'cart' => [
						'properties' => [
							'needs_shipping' => [ 'const' => false ],
						],
					],
				],
			]
		);

		try {
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			__internal_woocommerce_blocks_deregister_checkout_field( self::ADDITIONAL_FIELD_ID );
		}
	}

	public function test_pay_for_order_button_is_hidden_when_the_store_has_a_required_additional_checkout_field() {
		$this->skip_without_additional_checkout_fields();
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		woocommerce_register_additional_checkout_field(
			[
				'id'       => self::ADDITIONAL_FIELD_ID,
				'label'    => 'Purchase order number',
				'location' => 'order',
				'required' => true,
			]
		);

		try {
			$this->assertFalse( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			__internal_woocommerce_blocks_deregister_checkout_field( self::ADDITIONAL_FIELD_ID );
		}
	}

	public function test_pay_for_order_button_is_shown_when_the_store_has_an_optional_additional_checkout_field() {
		$this->skip_without_additional_checkout_fields();
		$order = $this->create_fee_only_order( self::COMPLETE_GB_ADDRESS );
		woocommerce_register_additional_checkout_field(
			[
				'id'       => self::ADDITIONAL_FIELD_ID,
				'label'    => 'Purchase order number',
				'location' => 'order',
			]
		);

		try {
			$this->assertTrue( $this->make_helper_for_pay_for_order_page( $order )->should_show_express_checkout_button() );
		} finally {
			__internal_woocommerce_blocks_deregister_checkout_field( self::ADDITIONAL_FIELD_ID );
		}
	}

	/**
	 * Before WooCommerce 9.9 the order's addresses aren't checked for missing fields or countries
	 * the store doesn't sell or ship to.
	 */
	private function skip_before_wc_9_9() {
		if ( version_compare( WC_VERSION, '9.9.0-dev', '<' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce 9.9.' );
		}
	}

	/**
	 * From WooCommerce 11.3 the Store API ships an existing order to its billing address on stores
	 * that ship to the billing address only.
	 */
	private function skip_before_wc_ships_existing_orders_to_billing() {
		if ( ! method_exists( Automattic\WooCommerce\StoreApi\Utilities\OrderController::class, 'update_existing_order_addresses' ) ) {
			$this->markTestSkipped( 'Needs WooCommerce 11.3.' );
		}
	}

	/**
	 * Additional checkout fields can be registered from WooCommerce 8.9.
	 */
	private function skip_without_additional_checkout_fields() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			$this->markTestSkipped( 'Additional checkout fields need WooCommerce 8.9.' );
		}
	}

	/**
	 * Replaces the internal logger with one that records every message.
	 *
	 * @return ArrayObject The logged messages, filled as the test runs.
	 */
	private function capture_wcpay_logs(): ArrayObject {
		$logged      = new ArrayObject();
		$mock_logger = $this->getMockBuilder( 'WC_Logger' )
			->setMethods( [ 'log' ] )
			->getMock();
		$mock_logger
			->method( 'log' )
			->willReturnCallback(
				function ( $level, $message ) use ( $logged ) {
					$logged[] = $message;
				}
			);

		wcpay_get_test_container()->replace(
			WCPay\Internal\Logger::class,
			new WCPay\Internal\Logger( $mock_logger, WC_Payments::mode() )
		);

		return $logged;
	}

	/**
	 * Puts the order on the Pay for Order page and returns a helper with an express checkout
	 * method enabled there.
	 *
	 * @param WC_Order $order        The order to pay.
	 * @param bool     $use_fallback Whether to validate as on WooCommerce before 11.0.
	 *
	 * @return WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private function make_helper_for_pay_for_order_page( WC_Order $order, bool $use_fallback = false ) {
		global $wp;
		global $wp_query;

		$this->mock_wcpay_account
			->method( 'is_stripe_connected' )
			->willReturn( true );
		WC_Payments::mode()->dev();
		$_GET['pay_for_order'] = true;
		$wp->query_vars        = [ 'order-pay' => strval( $order->get_id() ) ];
		$wp_query->query_vars  = [ 'order-pay' => strval( $order->get_id() ) ];
		$_GET['key']           = $order->get_order_key();
		wp_set_current_user( $order->get_customer_id() );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		// Like a customer opening a payment link.
		$this->set_up_cart();

		$mocked_methods = [ 'get_enabled_express_checkout_methods_for_context' ];
		if ( $use_fallback ) {
			$mocked_methods[] = 'get_store_api_order_controller';
		}

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( $mocked_methods )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );
		if ( $use_fallback ) {
			$helper->method( 'get_store_api_order_controller' )->willReturn( null );
		}

		return $helper;
	}

	/**
	 * Creates a physical order for a pay-for-order shop with shipping configured.
	 *
	 * @return WC_Order
	 */
	private function create_shipped_order(): WC_Order {
		$zone = new WC_Shipping_Zone( 0 );
		$zone->add_shipping_method( 'flat_rate' );
		return WC_Helper_Order::create_order( 1, 100 );
	}

	/**
	 * Creates a pending order with a single fee and the given billing address, the way a merchant
	 * creates one to share its payment link.
	 *
	 * @param array $billing_address Billing address fields.
	 *
	 * @return WC_Order
	 */
	private function create_fee_only_order( array $billing_address ): WC_Order {
		$order = wc_create_order();
		$fee   = new WC_Order_Item_Fee();
		$fee->set_name( 'Service' );
		$fee->set_amount( '100' );
		$fee->set_total( '100' );
		$order->add_item( $fee );
		$order->calculate_totals( false );
		$this->set_order_address( $order, 'billing', $billing_address );

		return $order;
	}

	/**
	 * Saves an address on the order.
	 *
	 * @param WC_Order $order   The order.
	 * @param string   $type    Address type, 'billing' or 'shipping'.
	 * @param array    $address Address fields.
	 */
	private function set_order_address( WC_Order $order, string $type, array $address ): void {
		foreach ( $address as $key => $value ) {
			$order->{"set_{$type}_{$key}"}( $value );
		}
		$order->save();
	}

	public function test_should_show_express_checkout_button_for_non_shipping_but_price_includes_tax() {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account
			->method( 'is_stripe_connected' )
			->willReturn( true );

		WC_Payments::mode()->dev();

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'wc_shipping_enabled', '__return_false' );
		add_filter( 'wc_tax_enabled', '__return_true' );

		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_prices_include_tax', 'yes' );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();

		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		$this->assertTrue( $helper->should_show_express_checkout_button() );

		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		remove_filter( 'wc_tax_enabled', '__return_true' );
		remove_filter( 'pre_option_woocommerce_tax_display_cart', [ $this, '__return_incl' ] );
	}

	public function test_should_not_show_express_checkout_button_when_no_methods_enabled_at_location() {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account
			->method( 'is_stripe_connected' )
			->willReturn( true );

		WC_Payments::mode()->dev();

		add_filter( 'woocommerce_is_checkout', '__return_true' );

		// Clear all express checkout methods from the checkout location.
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [] );

		// Without mocking get_enabled_express_checkout_methods_for_context, it should
		// return empty because no methods are enabled at the checkout location, causing
		// should_show_express_checkout_button to return false.
		$this->assertFalse( $this->system_under_test->should_show_express_checkout_button() );

		remove_filter( 'woocommerce_is_checkout', '__return_true' );

		// Restore for other tests.
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [ 'payment_request', 'woopay' ] );
	}

	public function test_paid_cart_uses_the_configured_flat_rate() {
		$customer      = WC()->customer;
		WC()->customer = clone $customer;
		try {
			WC()->customer->set_shipping_country( Country_Code::UNITED_STATES );
			WC()->customer->set_shipping_state( 'CA' );
			WC()->customer->set_shipping_postcode( '94103' );
			$this->set_up_paid_cart();

			$package = WC()->shipping()->get_packages()[0];
			$this->assertStringStartsWith( 'flat_rate:', wc_get_chosen_shipping_method_for_package( 0, $package ) );
			$this->assertSame( 5.0, (float) WC()->cart->get_shipping_total() );
			$this->assertSame( 15.0, (float) WC()->cart->get_total( 'edit' ) );
		} finally {
			WC()->customer = $customer;
		}
	}

	public function test_should_show_express_checkout_button_on_cart() {
		$this->set_up_paid_cart();
		// A shippable paid cart still shows Express Checkout when tax is based on billing.
		add_filter( 'wc_tax_enabled', '__return_true' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		$helper = $this->create_helper_on_cart_with_express_checkout_enabled();

		$this->assertTrue( $helper->should_show_express_checkout_button() );
	}

	/**
	 * @dataProvider provider_block_page_content
	 */
	public function test_should_not_show_express_checkout_button_on_block_page_without_cart( string $post_content ) {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( $post_content );
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );
		// REST requests, such as the block editor loading the page, have no cart.
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$this->assertFalse( $helper->should_show_express_checkout_button() );
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			WC()->cart = $cart;
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_show_express_checkout_button_on_product_page_without_cart() {
		$this->set_up_shipping_zone();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$product = WC_Helper_Product::create_simple_product();
		$helper  = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page', 'get_enabled_express_checkout_methods_for_context', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );
		$helper->method( 'get_product' )->willReturn( $product );
		// Product pages don't read the cart, so they still show the button without one.
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$this->assertTrue( $helper->should_show_express_checkout_button() );
		} finally {
			WC()->cart = $cart;
			WC_Payments::mode()->live();
		}
	}

	public function test_has_allowed_items_in_cart_returns_false_without_cart() {
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$this->assertFalse( $this->system_under_test->has_allowed_items_in_cart() );
		} finally {
			WC()->cart = $cart;
		}
	}

	public function test_should_not_show_express_checkout_button_for_non_shipping_but_price_does_not_include_tax() {
		$this->set_up_paid_cart();
		$helper = $this->create_helper_on_cart_with_express_checkout_enabled();

		add_filter( 'wc_shipping_enabled', '__return_false' );
		add_filter( 'wc_tax_enabled', '__return_true' );

		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_prices_include_tax', 'no' );

		$this->assertFalse( $helper->should_show_express_checkout_button() );

		remove_filter( 'wc_shipping_enabled', '__return_false' );
		remove_filter( 'wc_tax_enabled', '__return_true' );
		remove_filter( 'pre_option_woocommerce_tax_display_cart', [ $this, '__return_incl' ] );
	}

	/**
	 * Sets shipping method cost
	 *
	 * @param string $instance_id Shipping method instance id
	 * @param string $cost Shipping method cost in USD
	 */
	private static function set_shipping_method_cost( $instance_id, $cost ) {
		$method          = WC_Shipping_Zones::get_shipping_method( $instance_id );
		$option_key      = $method->get_instance_option_key();
		$options         = get_option( $option_key );
		$options['cost'] = $cost;
		update_option( $option_key, $options );
	}

	public function test_get_enabled_express_checkout_methods_for_context_returns_payment_request_when_enabled_on_product_page() {
		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'is_payment_request_enabled' )->willReturn( true );
		$mock_gateway->method( 'get_option' )
			->willReturnCallback(
				function ( $option ) {
					if ( 'express_checkout_product_methods' === $option ) {
						return [ 'payment_request' ];
					}
					return null;
				}
			);

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $mock_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );

		$enabled_methods = $helper->get_enabled_express_checkout_methods_for_context();

		$this->assertContains( 'payment_request', $enabled_methods );
		$this->assertNotContains( 'amazon_pay', $enabled_methods );
	}

	public function test_get_enabled_express_checkout_methods_for_context_returns_amazon_pay_when_enabled() {
		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'is_payment_request_enabled' )->willReturn( false );
		$mock_gateway->method( 'get_option' )
			->willReturnCallback(
				function ( $option ) {
					if ( 'express_checkout_cart_methods' === $option ) {
						return [ 'amazon_pay' ];
					}
					return null;
				}
			);

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $mock_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page', 'can_use_amazon_pay' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );
		$helper->method( 'can_use_amazon_pay' )->willReturn( true );

		$enabled_methods = $helper->get_enabled_express_checkout_methods_for_context();

		$this->assertContains( 'amazon_pay', $enabled_methods );
	}

	public function test_get_enabled_express_checkout_methods_for_context_returns_both_when_both_enabled() {
		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'is_payment_request_enabled' )->willReturn( true );
		$mock_gateway->method( 'get_option' )
			->willReturnCallback(
				function ( $option ) {
					if ( 'express_checkout_checkout_methods' === $option ) {
						return [ 'payment_request', 'amazon_pay' ];
					}
					return null;
				}
			);

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $mock_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page', 'can_use_amazon_pay' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( true );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );
		$helper->method( 'can_use_amazon_pay' )->willReturn( true );

		$enabled_methods = $helper->get_enabled_express_checkout_methods_for_context();

		$this->assertContains( 'payment_request', $enabled_methods );
		$this->assertContains( 'amazon_pay', $enabled_methods );
	}

	public function test_get_enabled_express_checkout_methods_for_context_returns_empty_when_no_valid_context() {
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );

		$enabled_methods = $helper->get_enabled_express_checkout_methods_for_context();

		$this->assertEmpty( $enabled_methods );
	}

	public function test_get_enabled_express_checkout_methods_for_context_respects_location_settings() {
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [ 'payment_request' ] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [] );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( true );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );

		$enabled_methods = $helper->get_enabled_express_checkout_methods_for_context();

		$this->assertEmpty( $enabled_methods );
	}

	public function test_get_methods_enabled_at_current_location_returns_raw_location_settings() {
		// Unlike get_enabled_express_checkout_methods_for_context(), this reads
		// the location settings verbatim — no currency or availability gating.
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [ 'payment_request', 'amazon_pay' ] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [ 'payment_request' ] );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );

		$this->assertSame(
			[ 'payment_request', 'amazon_pay' ],
			$helper->get_methods_enabled_at_current_location()
		);
	}

	public function test_get_methods_enabled_at_current_location_returns_empty_without_context() {
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'is_pay_for_order_page' ] )
			->getMock();

		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( false );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );

		$this->assertSame( [], $helper->get_methods_enabled_at_current_location() );
	}

	public function test_get_enabled_express_checkout_methods_for_context_excludes_amazon_pay_when_currency_not_supported() {
		$this->set_up_paid_cart();
		$this->with_amazon_pay_cart(
			function ( WC_Payments_Express_Checkout_Button_Helper $helper ) {
				$this->assertSame( [ 'amazon_pay' ], $helper->get_enabled_express_checkout_methods_for_context() );

				update_option( 'woocommerce_currency', Currency_Code::EURO );
				$this->assertSame( [], $helper->get_enabled_express_checkout_methods_for_context() );
			}
		);
	}

	/**
	 * Runs a cart assertion with a connected US test-drive merchant offering Amazon Pay.
	 *
	 * @param callable $assertions Receives the real express helper and card gateway.
	 */
	private function with_amazon_pay_cart( callable $assertions ): void {
		$cache         = new Database_Cache();
		$account_cache = [
			'data'    => [
				'country'             => Country_Code::UNITED_STATES,
				'status'              => 'complete',
				'is_live'             => false,
				'is_test_drive'       => true,
				'payments_enabled'    => true,
				'capabilities'        => [
					'card_payments'       => 'active',
					'amazon_pay_payments' => 'active',
				],
				// The account accepts both currencies. Amazon Pay still applies its own currency rules.
				'customer_currencies' => [ 'supported' => [ strtolower( Currency_Code::UNITED_STATES_DOLLAR ), strtolower( Currency_Code::EURO ) ] ],
			],
			'fetched' => time(),
			'errored' => false,
		];
		$cached_account = static function () use ( $account_cache ) {
			return $account_cache;
		};

		/** @var WC_Payments_Http&\PHPUnit\Framework\MockObject\MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'is_connected' )->willReturn( true );
		$api_client = new WC_Payments_API_Client( 'checkout-test', $http, new WC_Payments_DB() );
		$account    = new WC_Payments_Account(
			$api_client,
			$cache,
			WC_Payments::get_action_scheduler_service(),
			new WC_Payments_Onboarding_Service( $api_client, $cache, WC_Payments::get_session_service() ),
			new WC_Payments_Redirect_Service( $api_client )
		);

		$fixture_options      = [
			WC_Payments_Features::AMAZON_PAY_FLAG_NAME => '1',
			WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME => '1',
			WC_Payments_Onboarding_Service::TEST_MODE_OPTION => 'yes',
			'woocommerce_currency'                     => Currency_Code::UNITED_STATES_DOLLAR,
			'woocommerce_tax_based_on'                 => 'shipping',
		];
		$original_options     = [];
		$original_gateway     = WC_Payments::get_gateway();
		$original_gateway_map = WC_Payments::get_payment_gateway_map();
		$original_account     = WC_Payments::get_account_service();
		$original_cache       = WC_Payments::get_database_cache();
		$original_https       = array_intersect_key( $_SERVER, [ 'HTTPS' => true ] );
		$original_post        = array_intersect_key( $GLOBALS, [ 'post' => true ] );

		try {
			add_filter( 'pre_option_' . Database_Cache::ACCOUNT_KEY, $cached_account );
			WC_Payments::set_database_cache( $cache );
			WC_Payments::set_account_service( $account );
			foreach ( $fixture_options as $key => $value ) {
				$original_options[ $key ] = get_option( $key );
				update_option( $key, $value );
			}
			$_SERVER['HTTPS'] = 'on';
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads raw block content from the current post.
			$GLOBALS['post'] = new WP_Post(
				(object) [
					'filter'       => 'raw',
					'post_content' => '<!-- wp:woocommerce/cart /-->',
				]
			);

			$token_service   = WC_Payments::get_token_service();
			$payment_methods = [
				Payment_Method::CARD       => new UPE_Payment_Method( $token_service, CardDefinition::class ),
				Payment_Method::AMAZON_PAY => new UPE_Payment_Method( $token_service, AmazonPayDefinition::class ),
			];
			$card_gateway    = $this->make_merchant_gateway(
				$api_client,
				$account,
				$payment_methods[ Payment_Method::CARD ],
				$payment_methods,
				[
					'enabled'                             => 'yes',
					'upe_enabled_payment_method_ids'      => [ Payment_Method::CARD, Payment_Method::AMAZON_PAY ],
					'express_checkout_cart_methods'       => [ Payment_Method::AMAZON_PAY ],
					'express_checkout_in_payment_methods' => 'no',
				]
			);
			WC_Payments::set_gateway( $card_gateway );
			$amazon_pay_gateway = $this->make_merchant_gateway(
				$api_client,
				$account,
				$payment_methods[ Payment_Method::AMAZON_PAY ],
				$payment_methods,
				[
					'enabled'                        => 'yes',
					'upe_enabled_payment_method_ids' => [ Payment_Method::AMAZON_PAY ],
				]
			);
			$this->set_payment_gateway_map(
				[
					Payment_Method::CARD       => $card_gateway,
					Payment_Method::AMAZON_PAY => $amazon_pay_gateway,
				]
			);

			$assertions( new WC_Payments_Express_Checkout_Button_Helper( $card_gateway, $account ), $card_gateway );
		} finally {
			WC_Payments::set_gateway( $original_gateway );
			$this->set_payment_gateway_map( $original_gateway_map );
			WC_Payments::set_account_service( $original_account );
			WC_Payments::set_database_cache( $original_cache );
			remove_filter( 'pre_option_' . Database_Cache::ACCOUNT_KEY, $cached_account );

			foreach ( $original_options as $key => $value ) {
				if ( false === $value ) {
					delete_option( $key );
				} else {
					update_option( $key, $value );
				}
			}
			if ( array_key_exists( 'HTTPS', $original_https ) ) {
				$_SERVER['HTTPS'] = $original_https['HTTPS'];
			} else {
				unset( $_SERVER['HTTPS'] );
			}
			if ( array_key_exists( 'post', $original_post ) ) {
				$GLOBALS['post'] = $original_post['post']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the prior cart context.
			} else {
				unset( $GLOBALS['post'] );
			}
		}
	}

	/**
	 * Builds a real WooPayments gateway for an isolated merchant fixture.
	 *
	 * @param WC_Payments_API_Client $api_client      Client using the fixture's outgoing transport.
	 * @param WC_Payments_Account    $account         Synthetic merchant account.
	 * @param UPE_Payment_Method     $payment_method  Method for this gateway instance.
	 * @param UPE_Payment_Method[]   $payment_methods Merchant's active gateway methods.
	 * @param array                  $settings        Initial settings for this fixture gateway.
	 * @return WC_Payment_Gateway_WCPay
	 */
	private function make_merchant_gateway( WC_Payments_API_Client $api_client, WC_Payments_Account $account, UPE_Payment_Method $payment_method, array $payment_methods, array $settings ): WC_Payment_Gateway_WCPay {
		$gateway = new WC_Payment_Gateway_WCPay(
			$api_client,
			$account,
			WC_Payments::get_customer_service(),
			WC_Payments::get_token_service(),
			WC_Payments::get_action_scheduler_service(),
			$payment_method,
			$payment_methods,
			WC_Payments::get_order_service(),
			new Duplicate_Payment_Prevention_Service(),
			WC_Payments::get_localization_service(),
			WC_Payments::get_fraud_service(),
			new Duplicates_Detection_Service()
		);

		$gateway->settings = $settings;
		$gateway->enabled  = $settings['enabled'];

		return $gateway;
	}

	/**
	 * Data provider for is_amazon_pay_enabled_by_merchant() and can_use_amazon_pay() tests.
	 *
	 * @return array
	 */
	public function amazon_pay_availability_provider() {
		return [
			'feature flag disabled'                => [
				'feature_flag_enabled'         => false,
				'gateway_enabled'              => true,
				'gateway_available'            => true,
				'tax_on_billing'               => false,
				'expected_enabled_by_merchant' => false,
				'expected_can_use'             => false,
			],
			'gateway disabled'                     => [
				'feature_flag_enabled'         => true,
				'gateway_enabled'              => false,
				'gateway_available'            => true,
				'tax_on_billing'               => false,
				'expected_enabled_by_merchant' => false,
				'expected_can_use'             => false,
			],
			'gateway not available, e.g. currency' => [
				'feature_flag_enabled'         => true,
				'gateway_enabled'              => true,
				'gateway_available'            => false,
				'tax_on_billing'               => false,
				'expected_enabled_by_merchant' => true,
				'expected_can_use'             => false,
			],
			'tax based on billing'                 => [
				'feature_flag_enabled'         => true,
				'gateway_enabled'              => true,
				'gateway_available'            => true,
				'tax_on_billing'               => true,
				'expected_enabled_by_merchant' => false,
				'expected_can_use'             => false,
			],
			'all conditions met'                   => [
				'feature_flag_enabled'         => true,
				'gateway_enabled'              => true,
				'gateway_available'            => true,
				'tax_on_billing'               => false,
				'expected_enabled_by_merchant' => true,
				'expected_can_use'             => true,
			],
		];
	}

	/**
	 * @dataProvider amazon_pay_availability_provider
	 */
	public function test_amazon_pay_availability( $feature_flag_enabled, $gateway_enabled, $gateway_available, $tax_on_billing, $expected_enabled_by_merchant, $expected_can_use ) {
		$original_gateway_map = WC_Payments::get_payment_gateway_map();
		$original_cache       = WC_Payments::get_database_cache();

		// The Amazon Pay flag also requires confirmation tokens to be enabled for the account.
		$mock_cache = $this->createMock( WCPay\Database_Cache::class );
		$mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => false ] );

		$mock_amazon_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_amazon_pay_gateway->method( 'is_enabled' )->willReturn( $gateway_enabled );
		$mock_amazon_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( $gateway_available );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_pay_for_order_page' ] )
			->getMock();
		$helper->method( 'is_pay_for_order_page' )->willReturn( false );

		$amazon_pay_flag       = static function () use ( $feature_flag_enabled ) {
			return $feature_flag_enabled ? '1' : '0';
		};
		$tax_enabled           = static function () use ( $tax_on_billing ) {
			return $tax_on_billing;
		};
		$original_tax_based_on = get_option( 'woocommerce_tax_based_on' );

		try {
			WC_Payments::set_database_cache( $mock_cache );
			$this->set_payment_gateway_map( [ 'amazon_pay' => $mock_amazon_pay_gateway ] );
			add_filter( 'pre_option_' . WC_Payments_Features::AMAZON_PAY_FLAG_NAME, $amazon_pay_flag );
			add_filter( 'wc_tax_enabled', $tax_enabled );
			if ( $tax_on_billing ) {
				update_option( 'woocommerce_tax_based_on', 'billing' );
			}

			$this->assertSame( $expected_enabled_by_merchant, $helper->is_amazon_pay_enabled_by_merchant() );
			$this->assertSame( $expected_can_use, $helper->can_use_amazon_pay() );
		} finally {
			remove_filter( 'wc_tax_enabled', $tax_enabled );
			remove_filter( 'pre_option_' . WC_Payments_Features::AMAZON_PAY_FLAG_NAME, $amazon_pay_flag );
			$this->set_payment_gateway_map( $original_gateway_map );
			WC_Payments::set_database_cache( $original_cache );
			if ( $tax_on_billing ) {
				if ( false === $original_tax_based_on ) {
					delete_option( 'woocommerce_tax_based_on' );
				} else {
					update_option( 'woocommerce_tax_based_on', $original_tax_based_on );
				}
			}
		}
	}

	public function test_can_use_amazon_pay_returns_false_when_express_checkout_in_payment_methods_enabled() {
		$this->set_up_paid_cart();
		$this->with_amazon_pay_cart(
			function ( WC_Payments_Express_Checkout_Button_Helper $helper, WC_Payment_Gateway_WCPay $card_gateway ) {
				$this->assertTrue( $helper->can_use_amazon_pay() );

				// Give the native save its own option without changing the autoload policy of any existing row.
				$missing_option = new stdClass();
				do {
					$card_gateway->plugin_id = self::AMAZON_PAY_GATEWAY_OPTION_PREFIX . wp_generate_uuid4() . '_';
					$option_key              = $card_gateway->get_option_key();
				} while ( get_option( $option_key, $missing_option ) !== $missing_option );

				try {
					$card_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );
					if ( WC_Payments::mode()->is_dev() || version_compare( WC_VERSION, '10.6.0', '>=' ) ) {
						$this->assertFalse( $helper->can_use_amazon_pay() );
					} else {
						// WooCommerce versions without the custom place-order button keep Amazon Pay separate.
						$this->assertTrue( $helper->can_use_amazon_pay() );
					}
				} finally {
					delete_option( $option_key );
					$notoptions = wp_cache_get( 'notoptions', 'options' );
					if ( isset( $notoptions[ $option_key ] ) ) {
						unset( $notoptions[ $option_key ] );
						wp_cache_set( 'notoptions', $notoptions, 'options' );
					}
				}
			}
		);
	}

	public function test_should_show_express_checkout_button_returns_false_when_express_checkout_in_payment_methods_enabled() {
		$this->set_up_paid_cart();
		$original_gateway = WC_Payments::get_gateway();
		$helper           = $this->create_helper_on_cart_with_express_checkout_enabled();

		update_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		WC_Payments::set_gateway( $this->mock_wcpay_gateway );
		try {
			$result = $helper->should_show_express_checkout_button();

			$this->assertFalse( $result );
		} finally {
			WC_Payments::set_gateway( $original_gateway );
		}
	}

	/**
	 * @dataProvider provider_block_page_content
	 */
	public function test_should_load_express_checkout_scripts_on_block_page_with_empty_cart( string $post_content ) {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( $post_content );
		$this->set_up_cart();
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		try {
			// The empty cart's 0 total hides the buttons, but the block's `canMakePayment()`
			// needs the params once the first product is added without a reload.
			$this->assertFalse( $helper->should_show_express_checkout_button() );
			$this->assertTrue( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	/**
	 * Makes a post with the given content the current one, which `has_block()` reads.
	 *
	 * @param string $post_content The post content.
	 */
	private function set_current_post_content( string $post_content ) {
		$GLOBALS['post'] = $this->factory->post->create_and_get( [ 'post_content' => $post_content ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
	}

	public function provider_block_page_content(): array {
		return [
			'cart block'     => [ '<!-- wp:woocommerce/cart /-->' ],
			'checkout block' => [ '<!-- wp:woocommerce/checkout /-->' ],
		];
	}

	public function test_should_load_express_checkout_scripts_on_block_page_with_empty_cart_respects_page_requirements() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( false );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		$this->set_up_cart();
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_load_express_checkout_scripts_on_block_page_with_empty_cart_when_tax_is_based_on_billing() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		add_filter( 'wc_tax_enabled', '__return_true' );
		update_option( 'woocommerce_tax_based_on', 'billing' );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		$this->set_up_cart();
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		try {
			// The empty cart fails the non-shipping tax check before it reaches the 0 total check.
			$this->assertFalse( $helper->should_show_express_checkout_button() );
			$this->assertTrue( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_not_load_express_checkout_scripts_on_block_page_with_non_empty_zero_total_cart() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		$free_product = WC_Helper_Product::create_simple_product();
		$free_product->set_props(
			[
				'regular_price' => 0,
				'price'         => 0,
				'virtual'       => true,
			]
		);
		$free_product->save();
		$this->set_up_cart();
		$this->put_product_in_cart( $free_product );
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_load_express_checkout_scripts_on_block_page_with_empty_cart_respects_should_show_override() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		$this->set_up_cart();
		$helper = new class( $this->mock_wcpay_gateway, $this->mock_wcpay_account ) extends WC_Payments_Express_Checkout_Button_Helper {
			public function should_show_express_checkout_button() {
				return false;
			}

			public function get_enabled_express_checkout_methods_for_context() {
				return [ 'payment_request' ];
			}
		};

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_load_express_checkout_scripts_on_block_page_with_empty_cart_respects_location_settings() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [] );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		$this->set_up_cart();

		try {
			$this->assertFalse( $this->system_under_test->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_not_load_express_checkout_scripts_on_classic_cart_with_empty_cart() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_up_cart();
		$helper = $this->get_classic_cart_helper();

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			WC_Payments::mode()->live();
		}
	}

	public function test_should_load_express_checkout_scripts_when_buttons_are_shown() {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$helper = $this->get_classic_cart_helper();

		try {
			$this->assertTrue( $helper->should_show_express_checkout_button() );
			$this->assertTrue( $helper->should_load_express_checkout_scripts() );
		} finally {
			WC_Payments::mode()->live();
		}
	}

	/**
	 * @dataProvider provider_block_page_content
	 */
	public function test_should_load_express_checkout_scripts_on_block_page_when_the_currency_rules_out_amazon_pay( string $post_content ) {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( $post_content );
		$helper = $this->get_helper_with_only_amazon_pay_ruled_out_by_currency();

		try {
			// Switching the address to a country with a supported currency can bring Amazon Pay back.
			$this->assertFalse( $helper->should_show_express_checkout_button() );
			$this->assertTrue( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_not_load_express_checkout_scripts_on_block_page_when_the_currency_rules_out_amazon_pay_and_cart_items_are_unsupported() {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		add_filter( 'wcpay_payment_request_is_cart_supported', '__return_false' );
		$helper = $this->get_helper_with_only_amazon_pay_ruled_out_by_currency();

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_not_load_express_checkout_scripts_on_block_page_when_amazon_pay_is_off_at_this_location() {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$this->set_current_post_content( '<!-- wp:woocommerce/cart /-->' );
		$helper = $this->get_helper_with_only_amazon_pay_ruled_out_by_currency();
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [ 'payment_request' ] );

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			unset( $GLOBALS['post'] );
			WC_Payments::mode()->live();
		}
	}

	public function test_should_not_load_express_checkout_scripts_on_classic_cart_when_the_currency_rules_out_amazon_pay() {
		$this->set_up_paid_cart();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'get_enabled_express_checkout_methods_for_context', 'is_amazon_pay_enabled_by_merchant' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [] );
		$helper->method( 'is_amazon_pay_enabled_by_merchant' )->willReturn( true );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [ 'amazon_pay' ] );

		try {
			$this->assertFalse( $helper->should_load_express_checkout_scripts() );
		} finally {
			WC_Payments::mode()->live();
		}
	}

	public function test_should_not_show_express_checkout_button_for_pay_for_order_when_the_currency_rules_out_amazon_pay() {
		global $wp;
		global $wp_query;

		$this->set_up_paid_cart();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();
		$_GET['pay_for_order'] = true;
		$order                 = WC_Helper_Order::create_order( 1, 100 );
		$wp->query_vars        = [ 'order-pay' => strval( $order->get_id() ) ];
		$wp_query->query_vars  = [ 'order-pay' => strval( $order->get_id() ) ];
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		$helper = $this->get_helper_with_only_amazon_pay_ruled_out_by_currency();

		try {
			$this->assertFalse( $helper->should_show_express_checkout_button() );
		} finally {
			unset( $_GET['pay_for_order'] );
			remove_filter( 'woocommerce_is_checkout', '__return_true' );
			WC_Payments::mode()->live();
		}
	}

	/**
	 * Builds a helper where Amazon Pay is the only method switched on, and the current currency rules it out.
	 *
	 * @return WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private function get_helper_with_only_amazon_pay_ruled_out_by_currency() {
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [ 'amazon_pay' ] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [ 'amazon_pay' ] );

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_enabled_express_checkout_methods_for_context', 'is_amazon_pay_enabled_by_merchant' ] )
			->getMock();
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [] );
		$helper->method( 'is_amazon_pay_enabled_by_merchant' )->willReturn( true );

		return $helper;
	}

	/**
	 * Stubs the page context rather than using the `woocommerce_is_cart` filter, which `is_cart()` lacks in older supported WooCommerce versions (e.g. 7.6).
	 *
	 * @return WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private function get_classic_cart_helper() {
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'is_cart', 'is_checkout', 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( false );
		$helper->method( 'is_cart' )->willReturn( true );
		$helper->method( 'is_checkout' )->willReturn( false );
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		return $helper;
	}

	public function test_is_express_checkout_method_enabled_at_maps_pay_for_order_to_checkout() {
		// Set up checkout methods only - pay_for_order should use these.
		$this->mock_wcpay_gateway->update_option( 'express_checkout_checkout_methods', [ 'payment_request', 'amazon_pay' ] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_cart_methods', [] );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_product_methods', [] );

		// Test that pay_for_order location uses checkout settings.
		$this->assertTrue(
			$this->system_under_test->is_express_checkout_method_enabled_at( 'pay_for_order', 'payment_request' ),
			'pay_for_order location should use checkout settings for payment_request'
		);
		$this->assertTrue(
			$this->system_under_test->is_express_checkout_method_enabled_at( 'pay_for_order', 'amazon_pay' ),
			'pay_for_order location should use checkout settings for amazon_pay'
		);

		// Test that other locations still work correctly.
		$this->assertTrue(
			$this->system_under_test->is_express_checkout_method_enabled_at( 'checkout', 'payment_request' ),
			'checkout location should still work'
		);
		$this->assertFalse(
			$this->system_under_test->is_express_checkout_method_enabled_at( 'cart', 'payment_request' ),
			'cart location should return false when not configured'
		);
	}

	public function test_should_not_show_express_checkout_button_with_zero_total_and_no_trial_subscription() {
		// Set up a zero-total cart without trial subscriptions.
		$this->set_up_cart();
		$product = new WC_Product_Simple();
		$product->set_props(
			[
				'name'          => 'Free Product',
				'regular_price' => 0,
				'price'         => 0,
				'virtual'       => true,
			]
		);
		$product->save();
		$this->put_product_in_cart( $product );

		$helper = $this->create_helper_on_cart_with_express_checkout_enabled();

		$this->assertFalse( $helper->should_show_express_checkout_button() );
	}

	public function test_is_product_purchasable_returns_false_when_no_product() {
		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'get_product' ] )
			->getMock();
		$helper->method( 'get_product' )->willReturn( null );

		// No resolvable product (e.g. off a product page, where get_product()
		// returns null) -> not purchasable. Callers still guard with is_product(),
		// so this never gates the cart or checkout.
		$this->assertFalse( $helper->is_product_purchasable() );
	}

	public function test_is_product_purchasable_returns_true_for_purchasable_in_stock_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_stock_status( 'instock' );
		$product->save();

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );

		$this->assertTrue( $helper->is_product_purchasable() );
	}

	public function test_is_product_purchasable_returns_false_for_out_of_stock_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_stock_status( 'outofstock' );
		$product->save();

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );

		$this->assertFalse( $helper->is_product_purchasable() );
	}

	public function test_is_product_purchasable_returns_true_for_backorder_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 0 );
		$product->set_backorders( 'yes' );
		$product->save();

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );

		// is_in_stock() returns true for backorder products, so they remain purchasable.
		$this->assertTrue( $helper->is_product_purchasable() );
	}

	public function test_is_product_purchasable_returns_false_for_non_purchasable_product() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '' );
		$product->set_price( '' );
		$product->save();

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );

		// A product with no price is not purchasable.
		$this->assertFalse( $helper->is_product_purchasable() );
	}

	/**
	 * Data provider for get_product() shortcode-parsing tests.
	 *
	 * Each entry is [ post_content_template, use_sku ].
	 * "use_sku" tells the test whether to substitute the product ID or its SKU.
	 */
	public function get_product_shortcode_syntaxes_provider(): array {
		return [
			'double-quoted id'           => [ '[product_page id="%s"]', false ],
			'single-quoted id'           => [ "[product_page id='%s']", false ],
			'unquoted id'                => [ '[product_page id=%s]', false ],
			'extra attributes after id'  => [ '[product_page id="%s" show_title="false"]', false ],
			'extra attributes before id' => [ '[product_page show_title="false" id="%s"]', false ],
			'sku double-quoted'          => [ '[product_page sku="%s"]', true ],
			'sku single-quoted'          => [ "[product_page sku='%s']", true ],
			'sku unquoted'               => [ '[product_page sku=%s]', true ],
		];
	}

	/**
	 * Creates a product with a known SKU plus a page embedding it via the given shortcode
	 * syntax, then navigates to that page. Returns the product and its SKU.
	 *
	 * @param string $shortcode_template Template with a single %s placeholder.
	 * @param bool   $use_sku            Substitute the SKU instead of the product ID.
	 * @return array{0: WC_Product, 1: string}
	 */
	private function go_to_page_embedding_product( string $shortcode_template, bool $use_sku ): array {
		$product = WC_Helper_Product::create_simple_product();
		$sku     = 'test-sku-' . $product->get_id();
		$product->set_sku( $sku );
		$product->save();

		$this->go_to_page_with_content( sprintf( $shortcode_template, $use_sku ? $sku : $product->get_id() ) );

		return [ $product, $sku ];
	}

	/**
	 * Puts the main query back to the unparsed state a request has on `init`.
	 *
	 * WordPress 6.0's test teardown resets $wp_query but not $wp_the_query, so an earlier
	 * test's go_to() otherwise leaves the main query pointing at its page for the rest of
	 * the run. Mirrors what go_to() itself does.
	 *
	 * @return void
	 */
	private function reset_main_query() {
		unset( $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting the main query, as go_to() does.
		$GLOBALS['wp_the_query'] = new WP_Query();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Resetting the main query, as go_to() does.
		$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'];
	}

	/**
	 * Publishes a page with the given content and navigates to it.
	 *
	 * @param string $content The page content.
	 * @return int The page ID.
	 */
	private function go_to_page_with_content( string $content ): int {
		$this->set_up_cart();
		$page_id = wp_insert_post(
			[
				'post_title'   => 'Test page',
				'post_content' => $content,
				'post_status'  => 'publish',
				'post_type'    => 'page',
			]
		);

		$this->go_to( get_permalink( $page_id ) );

		return $page_id;
	}

	/**
	 * @dataProvider get_product_shortcode_syntaxes_provider
	 */
	public function test_get_product_from_product_page_shortcode( string $shortcode_template, bool $use_sku ) {
		list( $product ) = $this->go_to_page_embedding_product( $shortcode_template, $use_sku );

		$resolved = $this->system_under_test->get_product();

		$this->assertInstanceOf( WC_Product::class, $resolved );
		$this->assertSame( $product->get_id(), $resolved->get_id() );
	}

	/**
	 * The express checkout markup is emitted from `woocommerce_after_add_to_cart_form`, which
	 * fires inside the shortcode's own WP_Query loop — so by then the `$post` and `$wp_query`
	 * globals point at the embedded product rather than the host page. The helper has to keep
	 * recognising the page there, or the buttons are never rendered.
	 *
	 * The `sku` attribute is what exposes this: WooCommerce queries it via `meta_query` with no
	 * post ID, so the inner query never derives `is_singular` the way the `id` attribute does.
	 *
	 * @dataProvider get_product_shortcode_syntaxes_provider
	 */
	public function test_get_product_while_product_page_shortcode_renders( string $shortcode_template, bool $use_sku ) {
		list( $product, $sku ) = $this->go_to_page_embedding_product( $shortcode_template, $use_sku );

		$observed = [];
		add_action(
			'woocommerce_after_add_to_cart_form',
			function () use ( &$observed ) {
				$resolved               = $this->system_under_test->get_product();
				$observed['is_product'] = $this->system_under_test->is_product();
				$observed['product_id'] = $resolved instanceof WC_Product ? $resolved->get_id() : null;
			}
		);

		// The single-product template renders reviews, and the default test theme ships no
		// comments.php.
		$this->setExpectedDeprecated( 'Theme without comments.php' );

		// Render through WooCommerce's real shortcode rather than emulating its query, so this
		// keeps testing the actual conditions the button markup is emitted under.
		ob_start();
		do_shortcode( sprintf( $shortcode_template, $use_sku ? $sku : $product->get_id() ) );
		ob_end_clean();

		$this->assertArrayHasKey( 'is_product', $observed, 'woocommerce_after_add_to_cart_form did not fire.' );
		$this->assertTrue( $observed['is_product'] );
		$this->assertSame( $product->get_id(), $observed['product_id'] );
	}

	/**
	 * is_product() and get_product() are public, so anything hooked early — a third-party
	 * plugin on `init`, say — can reach them before WordPress has parsed the request. The
	 * answer at that point is meaningless, and caching it would silently disable express
	 * checkout for the rest of the request.
	 */
	public function test_early_call_does_not_pin_the_shortcode_context() {
		$this->reset_main_query();

		$this->assertFalse( $this->system_under_test->is_product() );
		$this->assertNull( $this->system_under_test->get_product() );

		list( $product ) = $this->go_to_page_embedding_product( '[product_page sku="%s"]', true );

		$this->assertTrue( $this->system_under_test->is_product() );
		$this->assertSame( $product->get_id(), $this->system_under_test->get_product()->get_id() );
	}

	/**
	 * wc_get_product_id_by_sku() is an uncached direct database query, and a single page
	 * render asks the helper for the page context dozens of times.
	 */
	public function test_repeated_calls_look_the_sku_up_once() {
		list( $product ) = $this->go_to_page_embedding_product( '[product_page sku="%s"]', true );

		// Counted from here so the uniqueness check WooCommerce runs when the fixture saves
		// its SKU isn't mistaken for one of the helper's lookups.
		$lookups = 0;
		add_filter(
			'woocommerce_get_product_id_by_sku',
			function ( $id ) use ( &$lookups ) {
				++$lookups;
				return $id;
			}
		);

		for ( $i = 0; $i < 5; $i++ ) {
			$this->system_under_test->is_product();
			$this->system_under_test->get_product();
		}

		$this->assertSame( 1, $lookups );
		$this->assertSame( $product->get_id(), $this->system_under_test->get_product()->get_id() );
	}

	/**
	 * The global product is only the right answer while the button markup is being emitted.
	 * Anywhere else it can be left over from an archive, cross-sell or [products] loop.
	 */
	public function test_unrelated_global_product_does_not_override_the_shortcode_product() {
		list( $product ) = $this->go_to_page_embedding_product( '[product_page id="%s"]', false );

		$GLOBALS['product'] = WC_Helper_Product::create_simple_product();

		$resolved = $this->system_under_test->get_product();
		unset( $GLOBALS['product'] );

		$this->assertSame( $product->get_id(), $resolved->get_id() );
	}

	/**
	 * do_shortcode() leaves [[product_page]] alone and prints it literally, so no product
	 * is ever rendered and no express checkout button belongs on the page.
	 */
	public function test_escaped_shortcode_is_not_treated_as_a_product_page() {
		$product = WC_Helper_Product::create_simple_product();
		$this->go_to_page_with_content( '[[product_page id="' . $product->get_id() . '"]]' );

		$this->assertFalse( $this->system_under_test->is_product() );
		$this->assertNull( $this->system_under_test->get_product() );
	}

	/**
	 * A page documenting the shortcode alongside a live one is the shape that catches a parser
	 * skipping the escaping: the escaped tag has to be passed over and the real one behind it
	 * still resolve, which is what do_shortcode() renders.
	 */
	public function test_escaped_shortcode_does_not_shadow_a_real_one_after_it() {
		$escaped = WC_Helper_Product::create_simple_product();
		$real    = WC_Helper_Product::create_simple_product();

		$this->go_to_page_with_content(
			sprintf( '[[product_page id="%d"]] [product_page id="%d"]', $escaped->get_id(), $real->get_id() )
		);

		$this->assertTrue( $this->system_under_test->is_product() );
		$this->assertSame( $real->get_id(), $this->system_under_test->get_product()->get_id() );
	}

	/**
	 * is_product() answers "does this page embed the shortcode", which it has to keep doing
	 * when the shortcode names a product that no longer exists — it is public, and callers
	 * gate their own product handling on get_product() returning something.
	 */
	public function test_shortcode_naming_a_missing_product_is_still_a_product_page() {
		$this->go_to_page_with_content( '[product_page id="999999"]' );

		$this->assertTrue( $this->system_under_test->is_product() );
		$this->assertNull( $this->system_under_test->get_product() );
	}

	public function test_should_not_show_express_checkout_button_when_product_not_purchasable() {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::mode()->dev();

		// A supported, priced product that is out of stock: every other gate in
		// should_show_express_checkout_button() passes, so the purchasability gate
		// is the only thing that makes it return false — exercising the real
		// is_product_purchasable() through the full flow.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_stock_status( 'outofstock' );
		$product->save();

		$helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs( [ $this->mock_wcpay_gateway, $this->mock_wcpay_account ] )
			->onlyMethods( [ 'is_product', 'get_product', 'get_enabled_express_checkout_methods_for_context' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );
		$helper->method( 'get_enabled_express_checkout_methods_for_context' )->willReturn( [ 'payment_request' ] );

		$this->assertFalse( $helper->should_show_express_checkout_button() );
	}
}
