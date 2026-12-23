<?php
/**
 * Class WC_Payments_Checkout_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Order_Status;
use WCPay\WC_Payments_Checkout;
use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Payment_Method;
use WCPay\Fraud_Prevention\Fraud_Prevention_Service;
use WCPay\WooPay\WooPay_Utilities;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\PaymentMethods\Configs\Definitions\KlarnaDefinition;
use WCPay\PaymentMethods\Configs\Definitions\BancontactDefinition;
use WCPay\PaymentMethods\Configs\Definitions\EpsDefinition;
use WCPay\PaymentMethods\Configs\Definitions\IdealDefinition;
use WCPay\PaymentMethods\Configs\Definitions\LinkDefinition;
use WCPay\PaymentMethods\Configs\Definitions\P24Definition;

/**
 * Class WC_Payments_Checkout_Test
 *
 * @package WooCommerce\Payments\Tests
 */
class WC_Payments_Checkout_Test extends WCPAY_UnitTestCase {

	private const ORDER_BILLING_EMAIL  = 'admin@example.org';
	private const OUTSIDE_GRACE_PERIOD = 15 * MINUTE_IN_SECONDS;

	/**
	 * Holds the object, which will be tested.
	 *
	 * @var WC_Payments_Checkout
	 */
	private $system_under_test;

	/**
	 * WC_Payment_Gateway_WCPay instance.
	 *
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_wcpay_gateway;

	/**
	 * WooPay_Utilities instance.
	 *
	 * @var WooPay_Utilities|MockObject
	 */
	private $mock_woopay_utilities;

	/**
	 * WC_Payments_Account instance.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;


	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock Fraud Service.
	 *
	 * @var WC_Payments_Fraud_Service|MockObject
	 */
	private $mock_fraud_service;

	/**
	 * Mock Token Service.
	 *
	 * @var WC_Payments_Token_Service|MockObject
	 */
	private $mock_token_service;

	/**
	 * Default gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $default_gateway;

	/**
	 * Snapshot of global $wp->query_vars, restored in tear_down.
	 *
	 * @var array|null
	 */
	private $original_wp_query_vars;

	/**
	 * Snapshot of global $wp_query->query_vars, restored in tear_down.
	 *
	 * @var array|null
	 */
	private $original_wp_query_query_vars;

	/**
	 * Number of times the wcpay_link_replaces_card_save_prompt filter ran.
	 *
	 * @var int
	 */
	private $link_filter_calls = 0;

	/**
	 * Value the wcpay_link_replaces_card_save_prompt spy returns, as [ 'value' => ... ]; empty passes the value through.
	 *
	 * @var array
	 */
	private $link_filter_override = [];

	private const CARD_ONLY_FEES = [
		Payment_Method::CARD => [ 'base' => [] ],
	];

	private const CARD_AND_LINK_FEES = [
		Payment_Method::CARD => [ 'base' => [] ],
		Payment_Method::LINK => [ 'base' => [] ],
	];

	private const ORDER_PAY_GET_FIELDS  = [ 'key' => true ];
	private const ORDER_PAY_POST_FIELDS = [
		'check_submission' => true,
		'email'            => true,
	];

	/**
	 * Order-pay request fields present before the fixture runs.
	 *
	 * @var array
	 */
	private $original_get = [];

	/**
	 * Email verification fields present before the fixture runs.
	 *
	 * @var array
	 */
	private $original_post = [];

	/**
	 * Script registry present before the test.
	 *
	 * @var array
	 */
	private $original_script_registry = [];

	/**
	 * Customer billing country before the test changed it; null when the test left it alone.
	 *
	 * @var string|null
	 */
	private $original_billing_country;

	/**
	 * WooCommerce's country locale cache before the test.
	 *
	 * @var array
	 */
	private $original_country_locale;

	public function set_up() {
		parent::set_up();

		// WooCommerce caches the locale for the allowed countries of the request that built it; start empty, as a new request would.
		$this->original_country_locale = WC()->countries->locale;
		WC()->countries->locale        = [];

		$this->original_script_registry = array_intersect_key( $GLOBALS, [ 'wp_scripts' => true ] );
		foreach ( $this->original_script_registry as $name => $scripts ) {
			if ( null === $scripts ) {
				continue;
			}
			// Detach the checkout handles before they can be enqueued or localized by the test.
			$GLOBALS[ $name ] = clone $scripts;
			foreach ( [ 'wcpay-upe-checkout', 'stripe' ] as $handle ) {
				wp_dequeue_script( $handle );
				wp_deregister_script( $handle );
			}
		}

		$this->original_get  = array_intersect_key( $_GET, self::ORDER_PAY_GET_FIELDS );
		$this->original_post = array_intersect_key( $_POST, self::ORDER_PAY_POST_FIELDS );

		global $wp, $wp_query;
		$this->original_wp_query_vars       = isset( $wp->query_vars ) ? $wp->query_vars : null;
		$this->original_wp_query_query_vars = isset( $wp_query->query_vars ) ? $wp_query->query_vars : null;

		// Setup the gateway mock.
		$this->mock_wcpay_gateway     = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->onlyMethods(
				[
					'get_account_domestic_currency',
					'should_use_stripe_platform_on_checkout_page',
					'should_support_saved_payments',
					'is_saved_cards_enabled',
					'get_account_statement_descriptor',
					'get_icon_url',
					'get_payment_method_ids_enabled_at_checkout',
					'get_payment_method_ids_enabled_at_checkout_filtered_by_fees',
					'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits',
					'is_subscription_item_in_cart',
					'wc_payments_get_payment_method_by_id',
					'display_gateway_html',
					'init_settings',
					'get_stripe_id',
				]
			)
			->disableOriginalConstructor()
			->getMock();
		$this->mock_wcpay_gateway->id = 'woocommerce_payments';
		$this->mock_wcpay_gateway
			->method( 'get_account_domestic_currency' )
			->willReturn( Currency_Code::UNITED_STATES_DOLLAR );

		$this->mock_woopay_utilities = $this->createMock( WooPay_Utilities::class );
		$this->mock_woopay_utilities = $this->getMockBuilder( WooPay_Utilities::class )
			->onlyMethods( [ 'should_enable_woopay', 'should_enable_woopay_on_guest_checkout' ] )
			->disableOriginalConstructor()
			->getMock();
		$this->mock_wcpay_account    = $this->createMock( WC_Payments_Account::class );
		$this->mock_customer_service = $this->createMock( WC_Payments_Customer_Service::class );
		$this->mock_fraud_service    = $this->createMock( WC_Payments_Fraud_Service::class );

		$this->mock_wcpay_gateway
			->method( 'get_account_statement_descriptor' )
			->willReturn( 'localhost' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_filtered_by_fees' )
			->willReturn( [] );

		$this->mock_token_service = $this->createMock( WC_Payments_Token_Service::class );

		// This is needed to ensure that only the mocked gateway is always used by the checkout class.
		$this->default_gateway = WC_Payments::get_gateway();
		WC_Payments::set_gateway( $this->mock_wcpay_gateway );

		// Discard markup in tests that do not inspect it.
		$this->setOutputCallback( '__return_empty_string' );

		$this->system_under_test = new WC_Payments_Checkout( $this->mock_wcpay_gateway, $this->mock_woopay_utilities, $this->mock_wcpay_account, $this->mock_customer_service, $this->mock_fraud_service );
	}

	public function tear_down() {
		WC_Payments::set_gateway( $this->default_gateway );
		$_GET  = array_replace( array_diff_key( $_GET, self::ORDER_PAY_GET_FIELDS ), $this->original_get );
		$_POST = array_replace( array_diff_key( $_POST, self::ORDER_PAY_POST_FIELDS ), $this->original_post );
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		delete_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME );
		WC()->countries->locale = $this->original_country_locale;
		if ( null !== $this->original_billing_country ) {
			WC()->customer->set_billing_country( $this->original_billing_country );
			$this->reset_checkout_fields_cache();
		}

		global $wp, $wp_query;
		if ( isset( $wp ) ) {
			$wp->query_vars = $this->original_wp_query_vars;
		}
		if ( isset( $wp_query ) ) {
			$wp_query->query_vars = $this->original_wp_query_query_vars;
		}

		// Keep database calls before the parent rolls back, so a separate-process test can install.
		try {
			parent::tear_down();
		} finally {
			unset( $GLOBALS['wp_scripts'] );
			foreach ( $this->original_script_registry as $name => $scripts ) {
				$GLOBALS[ $name ] = $scripts;
			}
		}
	}

	/**
	 * Sets the order-pay query data for the given order.
	 *
	 * Merges the endpoint query var rather than replacing the whole array; the originals are
	 * snapshotted in set_up and restored in tear_down so these process-shared globals do not
	 * leak into later tests.
	 *
	 * @param \WC_Order $order The order being paid.
	 */
	private function setup_order_pay_query_data( \WC_Order $order ) {
		global $wp, $wp_query;
		$wp->query_vars       = array_merge( (array) ( $wp->query_vars ?? [] ), [ 'order-pay' => strval( $order->get_id() ) ] );
		$wp_query->query_vars = array_merge( (array) ( $wp_query->query_vars ?? [] ), [ 'order-pay' => strval( $order->get_id() ) ] );
		set_query_var( 'order-pay', $order->get_id() );
		$_GET['key'] = $order->get_order_key();
	}

	/**
	 * Points the current request at the checkout Pay for Order page for the given order.
	 *
	 * @param \WC_Order $order The order being paid.
	 */
	private function setup_pay_for_order_endpoint( \WC_Order $order ) {
		$this->setup_order_pay_query_data( $order );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
	}

	/**
	 * Saves a payable order in a different currency from the store.
	 *
	 * @param int $customer_id Customer who owns the order, or zero for a guest.
	 * @return \WC_Order
	 */
	private function create_order_needing_payment( int $customer_id = 0 ): \WC_Order {
		$order = new \WC_Order();
		$order->set_props(
			[
				'customer_id'   => $customer_id,
				'status'        => Order_Status::PENDING,
				'billing_email' => self::ORDER_BILLING_EMAIL,
				'currency'      => Currency_Code::EURO,
				'total'         => '123.45',
			]
		);
		$order->save();

		return $order;
	}

	private function enable_pay_for_order_script() {
		$this->mock_wcpay_gateway->enabled = 'yes';
		// In production register_scripts() runs before the footer loader.
		wp_register_script( 'wcpay-upe-checkout', 'https://example.com/wcpay-checkout.js', [], '1.0.0', true );
	}

	private function assert_pay_for_order_script_is_not_enqueued() {
		$this->enable_pay_for_order_script();

		$this->system_under_test->maybe_load_pay_for_order_scripts();

		$this->assertFalse( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) );
	}

	public function test_maybe_load_pay_for_order_scripts_skips_order_pay_query_var_outside_checkout() {
		wp_set_current_user( 0 );
		$order = $this->create_order_needing_payment();
		$this->setup_order_pay_query_data( $order );

		$this->assert_pay_for_order_script_is_not_enqueued();
	}

	public function test_maybe_load_pay_for_order_scripts_skips_an_order_that_does_not_need_payment() {
		wp_set_current_user( 0 );
		$order = $this->create_order_needing_payment();
		$order->set_status( 'completed' );
		$order->save();
		$this->setup_pay_for_order_endpoint( $order );

		$this->assert_pay_for_order_script_is_not_enqueued();
	}

	public function test_maybe_load_pay_for_order_scripts_skips_a_missing_order() {
		global $wp, $wp_query;

		wp_set_current_user( 0 );
		$wp->query_vars       = [ 'order-pay' => '999999' ];
		$wp_query->query_vars = [ 'order-pay' => '999999' ];
		set_query_var( 'order-pay', 999999 );
		$_GET['key'] = 'wc_order_whatever';
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		$this->assert_pay_for_order_script_is_not_enqueued();
	}

	/**
	 * Stubs out paymentMethodsConfig, which is irrelevant to the order-pay gating under test.
	 */
	private function stub_enabled_payment_methods() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );
	}

	public function test_get_payment_fields_js_config_sends_the_country_the_billing_fields_were_built_for() {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::HONG_KONG );

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertSame( 'HK', $payment_fields['enabledBillingFieldsCountry'] );
		$this->assertFalse( $payment_fields['enabledBillingFields']['billing_postcode']['required'] );
	}

	public function test_get_payment_fields_js_config_sends_the_store_country_when_the_customer_has_none() {
		$this->stub_enabled_payment_methods();
		update_option( 'woocommerce_default_country', Country_Code::DENMARK );
		$this->set_customer_billing_country( '' );

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertSame( 'DK', $payment_fields['enabledBillingFieldsCountry'] );
		$this->assertTrue( $payment_fields['enabledBillingFields']['billing_postcode']['required'] );
	}

	public function test_get_payment_fields_js_config_sends_the_first_allowed_country_when_the_customer_country_is_not_allowed() {
		$this->stub_enabled_payment_methods();
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', [ Country_Code::DENMARK ] );
		$this->set_customer_billing_country( Country_Code::UNITED_STATES );

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertSame( 'DK', $payment_fields['enabledBillingFieldsCountry'] );
		$this->assertTrue( $payment_fields['enabledBillingFields']['billing_postcode']['required'] );
	}

	public function test_get_payment_fields_js_config_reads_a_required_flag_as_woocommerce_validates_it() {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::DENMARK );
		$make_postcode_optional_with_a_string = static function ( $fields ) {
			$fields['billing']['billing_postcode']['required'] = '0';
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $make_postcode_optional_with_a_string );

		try {
			$payment_fields = $this->system_under_test->get_payment_fields_js_config();
		} finally {
			remove_filter( 'woocommerce_checkout_fields', $make_postcode_optional_with_a_string );
		}

		$this->assertFalse( $payment_fields['enabledBillingFields']['billing_postcode']['required'] );
		$this->assertTrue( $payment_fields['enabledBillingFields']['billing_city']['required'] );
	}

	/**
	 * Sets the session customer's billing country and drops WC_Checkout's cached fields, as a new request would;
	 * tear_down restores both.
	 *
	 * @param string $country Country code, or '' for none.
	 */
	private function set_customer_billing_country( string $country ) {
		$this->original_billing_country = WC()->customer->get_billing_country();
		WC()->customer->set_billing_country( $country );
		$this->reset_checkout_fields_cache();
	}

	/**
	 * Drops the checkout fields WC_Checkout built for an earlier customer country.
	 */
	private function reset_checkout_fields_cache() {
		$fields = new ReflectionProperty( WC_Checkout::class, 'fields' );
		$fields->setAccessible( true );
		$fields->setValue( WC()->checkout(), null );
	}

	public function test_get_payment_fields_js_config_exposes_order_for_guest_order_with_matching_key() {
		$this->stub_enabled_payment_methods();
		wp_set_current_user( 0 );
		$order = $this->create_order_needing_payment();
		$this->setup_pay_for_order_endpoint( $order );

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertTrue( $payment_fields['isOrderPay'] );
		$this->assertSame( $order->get_id(), $payment_fields['orderId'] );

		$this->assertSame( 'EUR', $payment_fields['currency'] );
		$this->assertSame( 12345, $payment_fields['cartTotal'] );
	}

	/**
	 * @dataProvider provider_unauthorized_order_pay_requests
	 *
	 * @param callable $arrange Sets up the unauthorized request.
	 */
	public function test_pay_for_order_withholds_script_and_order_config_for_unauthorized_key( callable $arrange ) {
		$this->stub_enabled_payment_methods();
		wp_set_current_user( 0 );
		$order = $this->create_order_needing_payment();
		$this->setup_pay_for_order_endpoint( $order );
		$arrange();

		$this->assert_pay_for_order_script_is_not_enqueued();

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertArrayNotHasKey( 'isOrderPay', $payment_fields );
		$this->assertArrayNotHasKey( 'orderId', $payment_fields );

		$this->assertSame( 'USD', $payment_fields['currency'] );
		$this->assertSame( 0, $payment_fields['cartTotal'] );
	}

	/**
	 * @return array<string, array{callable}>
	 */
	public function provider_unauthorized_order_pay_requests(): array {
		return [
			'no key'    => [
				function () {
					unset( $_GET['key'] );
				},
			],
			'wrong key' => [
				function () {
					$_GET['key'] = 'wc_order_wrongkey';
				},
			],
			'array key' => [
				function () {
					$_GET['key'] = [ 'x' ];
				},
			],
		];
	}

	public function test_get_payment_fields_js_config_withholds_the_order_on_the_add_payment_method_page() {
		$this->stub_enabled_payment_methods();
		$this->open_guest_order_link_on_add_payment_method_page();

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertArrayNotHasKey( 'isOrderPay', $payment_fields );
		$this->assertArrayNotHasKey( 'orderId', $payment_fields );
		$this->assertSame( 'USD', $payment_fields['currency'] );
		$this->assertSame( 0, $payment_fields['cartTotal'] );
	}

	/**
	 * A checkout submission can give the add-payment-method page checkout context.
	 */
	public function test_get_payment_fields_js_config_withholds_the_order_on_the_add_payment_method_page_posted_as_a_checkout() {
		$payment_fields = $this->with_checkout_request_context(
			function () {
				$this->stub_enabled_payment_methods();
				$this->open_guest_order_link_on_add_payment_method_page();

				$this->assertTrue( is_add_payment_method_page() );
				return $this->system_under_test->get_payment_fields_js_config();
			}
		);

		$this->assertTrue( $payment_fields['isCheckout'] );
		$this->assertArrayNotHasKey( 'isOrderPay', $payment_fields );
		$this->assertArrayNotHasKey( 'orderId', $payment_fields );
		$this->assertSame( 'USD', $payment_fields['currency'] );
		$this->assertSame( 0, $payment_fields['cartTotal'] );
	}

	/**
	 * Logs in a customer and opens a guest order's payment link on the "Add payment method" page.
	 */
	private function open_guest_order_link_on_add_payment_method_page(): void {
		$order = wc_create_order();
		$order->set_currency( Currency_Code::EURO );
		$order->set_total( '123.45' );
		$order->set_status( 'pending' );
		$order->save();

		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$this->open_payment_link_on_add_payment_method_page( $order );
	}

	public function test_get_payment_fields_js_config_withholds_guest_order_while_woocommerce_asks_for_the_email() {
		$this->skip_without_woocommerce_email_verification();
		$this->stub_enabled_payment_methods();
		wp_set_current_user( 0 );
		$order = $this->create_order_needing_payment();
		$order->set_date_created( time() - self::OUTSIDE_GRACE_PERIOD );
		$order->save();
		$this->setup_pay_for_order_endpoint( $order );

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertArrayNotHasKey( 'isOrderPay', $payment_fields );
		$this->assertArrayNotHasKey( 'orderId', $payment_fields );
		$this->assertSame( 'USD', $payment_fields['currency'] );
		$this->assertSame( 0, $payment_fields['cartTotal'] );
	}

	public function test_get_payment_fields_js_config_exposes_guest_order_once_the_visitor_verifies_the_email() {
		$this->skip_without_woocommerce_email_verification();
		$this->stub_enabled_payment_methods();
		wp_set_current_user( 0 );
		$order = $this->create_order_needing_payment();
		$order->set_date_created( time() - self::OUTSIDE_GRACE_PERIOD );
		$order->save();
		$this->setup_pay_for_order_endpoint( $order );
		$_POST['check_submission'] = wp_create_nonce( 'wc_verify_email' );
		$_POST['email']            = self::ORDER_BILLING_EMAIL;

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertTrue( $payment_fields['isOrderPay'] );
		$this->assertSame( $order->get_id(), $payment_fields['orderId'] );
		$this->assertSame( 'EUR', $payment_fields['currency'] );
		$this->assertSame( 12345, $payment_fields['cartTotal'] );
	}

	public function test_pay_for_order_withholds_script_and_order_config_for_non_owner() {
		$this->stub_enabled_payment_methods();
		$owner_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		$other_id = self::factory()->user->create( [ 'role' => 'customer' ] );

		$order = $this->create_order_needing_payment( $owner_id );

		wp_set_current_user( $other_id );
		$this->setup_pay_for_order_endpoint( $order );

		$this->assert_pay_for_order_script_is_not_enqueued();

		$payment_fields = $this->system_under_test->get_payment_fields_js_config();

		$this->assertArrayNotHasKey( 'isOrderPay', $payment_fields );
		$this->assertArrayNotHasKey( 'orderId', $payment_fields );

		wp_set_current_user( 0 );
	}

	public function test_maybe_load_pay_for_order_scripts_skips_a_refund_id() {
		wp_set_current_user( 0 );
		$order  = $this->create_order_needing_payment();
		$refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 1,
			]
		);
		$this->setup_pay_for_order_endpoint( $order );

		global $wp, $wp_query;
		$wp->query_vars['order-pay']       = strval( $refund->get_id() );
		$wp_query->query_vars['order-pay'] = strval( $refund->get_id() );
		set_query_var( 'order-pay', $refund->get_id() );

		$this->assert_pay_for_order_script_is_not_enqueued();
	}

	public function test_maybe_load_pay_for_order_scripts_localizes_the_payable_order() {
		wp_set_current_user( 0 );
		$this->enable_pay_for_order_script();
		$order = $this->create_order_needing_payment();
		$this->setup_pay_for_order_endpoint( $order );

		$this->assertFalse( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) );

		$this->system_under_test->maybe_load_pay_for_order_scripts();

		$this->assertTrue( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) );

		$data = wp_scripts()->get_data( 'wcpay-upe-checkout', 'data' );
		preg_match_all( '/^var wcpay_upe_config = (.+);$/m', (string) $data, $matches );
		$this->assertNotEmpty( $matches[1] );
		$config = json_decode( end( $matches[1] ), true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( '1', $config['isOrderPay'] );
		$this->assertSame( (string) $order->get_id(), $config['orderId'] );
		$this->assertSame( 'EUR', $config['currency'] );
		$this->assertSame( '12345', $config['cartTotal'] );
	}

	public function test_maybe_load_pay_for_order_scripts_skips_when_gateway_disabled() {
		wp_set_current_user( 0 );
		$this->mock_wcpay_gateway->enabled = 'no';
		wp_register_script( 'wcpay-upe-checkout', 'https://example.com/wcpay-checkout.js', [], '1.0.0', true );
		$order = $this->create_order_needing_payment();
		$this->setup_pay_for_order_endpoint( $order );

		$this->system_under_test->maybe_load_pay_for_order_scripts();

		$this->assertFalse( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ) );
	}

	public function test_maybe_load_pay_for_order_scripts_skips_when_not_pay_for_order_endpoint() {
		$order       = $this->create_order_needing_payment();
		$_GET['key'] = $order->get_order_key();
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		$this->assert_pay_for_order_script_is_not_enqueued();
	}

	public function test_maybe_load_pay_for_order_scripts_skips_when_already_enqueued() {
		wp_set_current_user( 0 );
		$this->mock_wcpay_gateway->enabled = 'yes';
		$order                             = $this->create_order_needing_payment();
		$this->setup_pay_for_order_endpoint( $order );

		// Simulate payment_fields() having already enqueued the script (the normal-page case).
		wp_register_script( 'wcpay-upe-checkout', 'https://example.com/wcpay-checkout.js', [], '1.0.0', true );
		wp_enqueue_script( 'wcpay-upe-checkout' );
		$this->assertTrue( wp_script_is( 'wcpay-upe-checkout', 'enqueued' ), 'Precondition: the script is already enqueued.' );

		$this->system_under_test->maybe_load_pay_for_order_scripts();

		// The loader must early-return without running load_checkout_scripts(), so it must not
		// localize its own wcpay_upe_config over what payment_fields() already set up.
		$data = wp_scripts()->get_data( 'wcpay-upe-checkout', 'data' );
		$this->assertStringNotContainsString( 'wcpay_upe_config', (string) $data );
	}

	public function test_maybe_load_pay_for_order_scripts_is_hooked_on_wp_footer_not_enqueue_scripts() {
		$this->system_under_test->init_hooks();

		try {
			// wp_footer wins the race with wp_print_footer_scripts (priority 20) and, crucially,
			// runs after payment_fields() on a normal page so this loader no-ops there.
			$this->assertNotFalse(
				has_action( 'wp_footer', [ $this->system_under_test, 'maybe_load_pay_for_order_scripts' ] ),
				'The pay-for-order loader must run on wp_footer.'
			);
			$this->assertFalse(
				has_action( 'wp_enqueue_scripts', [ $this->system_under_test, 'maybe_load_pay_for_order_scripts' ] ),
				'The pay-for-order loader must not run on wp_enqueue_scripts, where it would pre-empt payment_fields().'
			);
		} finally {
			$this->remove_checkout_hooks();
		}
	}

	/**
	 * Removes the hooks init_hooks() adds.
	 */
	private function remove_checkout_hooks() {
		remove_action( 'wc_payments_set_gateway', [ $this->system_under_test, 'set_gateway' ] );
		remove_action( 'wc_payments_add_upe_payment_fields', [ $this->system_under_test, 'payment_fields' ] );
		remove_action( 'wp', [ $this->mock_wcpay_gateway, 'maybe_process_upe_redirect' ] );
		remove_action( 'wp_enqueue_scripts', [ $this->system_under_test, 'register_scripts' ] );
		remove_action( 'wp_enqueue_scripts', [ $this->system_under_test, 'register_scripts_for_zero_order_total' ], 11 );
		remove_action( 'wp_footer', [ $this->system_under_test, 'maybe_load_pay_for_order_scripts' ] );
		remove_action( 'woocommerce_after_checkout_form', [ $this->system_under_test, 'maybe_load_checkout_scripts' ] );
		remove_action( 'woocommerce_after_checkout_form', [ $this->system_under_test, 'render_billing_fields_config_placeholder' ] );
		remove_filter( 'woocommerce_update_order_review_fragments', [ $this->system_under_test, 'add_payment_methods_config_to_update_order_review_fragments' ] );
	}

	public function test_payment_fields_omit_save_checkbox_when_saved_cards_are_disabled() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'customer' ] ) );
		$this->mock_wcpay_gateway->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )->willReturn( [] );
		$this->mock_wcpay_gateway->method( 'is_saved_cards_enabled' )->willReturn( false );
		$this->mock_wcpay_gateway->method( 'should_support_saved_payments' )->willReturn( true );

		$this->assert_save_payment_checkbox_visibility( false );
	}

	public function test_payment_fields_omit_save_checkbox_for_logged_out_shopper() {
		wp_set_current_user( 0 );
		$this->mock_wcpay_gateway->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )->willReturn( [] );
		$this->mock_wcpay_gateway->method( 'is_saved_cards_enabled' )->willReturn( true );
		$this->mock_wcpay_gateway->method( 'should_support_saved_payments' )->willReturn( true );

		$this->assert_save_payment_checkbox_visibility( false );
	}

	public function test_payment_fields_render_save_checkbox_for_eligible_shopper() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'customer' ] ) );
		$this->mock_wcpay_gateway->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )->willReturn( [] );
		$this->mock_wcpay_gateway->method( 'is_saved_cards_enabled' )->willReturn( true );
		$method_supports_saving = true;
		$this->mock_wcpay_gateway
			->method( 'should_support_saved_payments' )
			->willReturnCallback(
				static function () use ( &$method_supports_saving ): bool {
					return $method_supports_saving;
				}
			);

		$this->assert_save_payment_checkbox_visibility( true );

		$method_supports_saving = false;
		$this->assert_save_payment_checkbox_visibility( false );
	}

	/**
	 * @dataProvider classic_save_checkbox_with_link_provider
	 */
	public function test_payment_fields_save_checkbox_follows_whether_link_is_shown( string $gateway_stripe_id, array $checkout_payment_method_ids, array $fees, array $filter_override, bool $should_show, bool $filter_runs ) {
		$this->arrange_classic_payment_fields( $gateway_stripe_id, $checkout_payment_method_ids, $fees );
		$this->spy_on_link_filter( $filter_override );

		$this->assert_save_payment_checkbox_visibility( $should_show );
		$this->assertSame( $filter_runs, $this->link_filter_calls > 0 );
	}

	public function classic_save_checkbox_with_link_provider(): array {
		return [
			'Card, Link shown at checkout'                => [ Payment_Method::CARD, [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_AND_LINK_FEES, [], false, true ],
			'Card, Link filtered out at checkout'         => [ Payment_Method::CARD, [ Payment_Method::CARD ], self::CARD_AND_LINK_FEES, [], true, false ],
			'Card, Link at checkout without a fees entry' => [ Payment_Method::CARD, [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_ONLY_FEES, [], true, false ],
			'Non-card gateway, Link shown at checkout'    => [ Payment_Method::SEPA, [ Payment_Method::CARD, Payment_Method::LINK, Payment_Method::SEPA ], self::CARD_AND_LINK_FEES, [], true, false ],
			'Card, Link shown, opt-out filter false'      => [ Payment_Method::CARD, [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_AND_LINK_FEES, [ 'value' => false ], true, true ],
		];
	}

	public function test_payment_fields_keep_forced_save_for_card_when_link_is_shown() {
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		// A callback returning false forces saving, as the Subscriptions integration does for subscription carts.
		add_filter( 'wc_payments_display_save_payment_method_checkbox', '__return_false' );
		$this->mock_wcpay_gateway->supports = [ 'products', 'tokenization' ];
		$this->arrange_classic_payment_fields( Payment_Method::CARD, [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_AND_LINK_FEES );
		$this->spy_on_link_filter();

		$this->assert_forced_save_payment_checkbox();
		$this->assertSame( 0, $this->link_filter_calls );
	}

	public function test_payment_fields_keep_forced_save_for_card_on_add_payment_method_page_when_link_is_shown() {
		$this->open_add_payment_method_page();
		$this->assertTrue( is_add_payment_method_page() );
		$this->mock_wcpay_gateway->supports = [ 'products', 'tokenization' ];
		$this->arrange_classic_payment_fields( Payment_Method::CARD, [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_AND_LINK_FEES );
		$this->spy_on_link_filter();

		$this->assert_forced_save_payment_checkbox();
		$this->assertSame( 0, $this->link_filter_calls );
	}

	/**
	 * Check the rendered save control is hidden and checked, which forces saving.
	 */
	private function assert_forced_save_payment_checkbox(): void {
		$xpath    = $this->render_payment_fields();
		$checkbox = $xpath->query( '//input[@id="wc-woocommerce_payments-new-payment-method"]' )->item( 0 );

		$this->assertInstanceOf( DOMElement::class, $checkbox );
		$this->assertTrue( $checkbox->hasAttribute( 'checked' ) );
		$this->assertSame( 1.0, $xpath->evaluate( 'count(ancestor-or-self::*[contains(translate(@style, " ", ""), "display:none")][1])', $checkbox ) );
	}

	/**
	 * Point the current request at My account > Add payment method.
	 */
	private function open_add_payment_method_page(): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '[woocommerce_my_account]',
			]
		);
		update_option( 'woocommerce_myaccount_page_id', $page_id );
		$this->go_to(
			add_query_arg(
				[
					'page_id'            => $page_id,
					'add-payment-method' => '',
				],
				home_url( '/' )
			)
		);
	}

	/**
	 * Set up a logged-in shopper on the classic checkout with saved cards on.
	 *
	 * @param string $gateway_stripe_id           Payment method ID of the rendered gateway.
	 * @param array  $checkout_payment_method_ids Payment method IDs enabled at checkout.
	 * @param array  $fees                        Account fees.
	 */
	private function arrange_classic_payment_fields( string $gateway_stripe_id, array $checkout_payment_method_ids, array $fees ): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'customer' ] ) );
		$this->mock_wcpay_gateway->method( 'get_stripe_id' )->willReturn( $gateway_stripe_id );
		$this->mock_wcpay_gateway->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )->willReturn( $checkout_payment_method_ids );
		$this->mock_wcpay_account->method( 'get_fees' )->willReturn( $fees );
		$this->mock_wcpay_gateway->method( 'is_saved_cards_enabled' )->willReturn( true );
		$this->mock_wcpay_gateway->method( 'should_support_saved_payments' )->willReturn( true );
	}

	/**
	 * Count calls to wcpay_link_replaces_card_save_prompt, optionally overriding its value.
	 *
	 * @param array $override [ 'value' => mixed ] to return that value; empty to pass the value through.
	 */
	private function spy_on_link_filter( array $override = [] ): void {
		$this->link_filter_override = $override;
		add_filter( 'wcpay_link_replaces_card_save_prompt', [ $this, 'link_filter_spy' ] );
	}

	/**
	 * Callback for spy_on_link_filter().
	 *
	 * @param bool $link_replaces_prompt The filtered value.
	 * @return mixed
	 */
	public function link_filter_spy( $link_replaces_prompt ) {
		++$this->link_filter_calls;
		return array_key_exists( 'value', $this->link_filter_override ) ? $this->link_filter_override['value'] : $link_replaces_prompt;
	}

	/**
	 * Render the classic checkout payment fields.
	 *
	 * @return DOMXPath XPath over the rendered markup.
	 */
	private function render_payment_fields(): DOMXPath {
		ob_start();
		try {
			$this->system_under_test->payment_fields();
		} finally {
			$html = ob_get_clean();
		}

		$document = new DOMDocument();
		$document->loadHTML( '<html><body>' . $html . '</body></html>', LIBXML_NONET );

		return new DOMXPath( $document );
	}

	/**
	 * Check the save control in the rendered classic checkout form.
	 *
	 * @param bool $should_show Whether the shopper should see the checkbox.
	 */
	private function assert_save_payment_checkbox_visibility( bool $should_show ): void {
		$xpath = $this->render_payment_fields();
		$this->assertCount( 1, $xpath->query( '//fieldset[contains(concat(" ", normalize-space(@class), " "), " wc-payment-form ")]' ) );

		$checkboxes = $xpath->query( '//input[@name="wc-woocommerce_payments-new-payment-method" or @id="wc-woocommerce_payments-new-payment-method" or parent::*[contains(concat(" ", normalize-space(@class), " "), " woocommerce-SavedPaymentMethods-saveNew ")]]' );
		$this->assertCount( $should_show ? 1 : 0, $checkboxes );
		if ( ! $should_show ) {
			return;
		}

		$checkbox = $checkboxes->item( 0 );
		$this->assertInstanceOf( DOMElement::class, $checkbox );
		$this->assertSame( 'wc-woocommerce_payments-new-payment-method', $checkbox->getAttribute( 'id' ) );
		$this->assertSame( 'wc-woocommerce_payments-new-payment-method', $checkbox->getAttribute( 'name' ) );
		$this->assertSame( 'checkbox', $checkbox->getAttribute( 'type' ) );
		$this->assertSame( 'true', $checkbox->getAttribute( 'value' ) );
		$this->assertFalse( $checkbox->hasAttribute( 'checked' ) );
		$this->assertSame( 0.0, $xpath->evaluate( 'count(ancestor-or-self::*[@hidden or contains(translate(@style, " ", ""), "display:none")])', $checkbox ) );
	}

	public function test_display_gateway_html_called() {
			$this->mock_wcpay_gateway
				->expects( $this->any() )
				->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
				->willReturn( [] );

		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'display_gateway_html' );

		$this->system_under_test->payment_fields();
	}

	public function test_is_woopay_enabled_when_should_enable_woopay_and_enable_it_on_cart_or_checkout() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_woopay_utilities->method( 'should_enable_woopay' )->willReturn( true );
		$this->mock_woopay_utilities->method( 'should_enable_woopay_on_guest_checkout' )->willReturn( true );

		$is_woopay_enabled = $this->system_under_test->get_payment_fields_js_config()['isWooPayEnabled'];
		$this->assertTrue( $is_woopay_enabled );
	}

	public function test_is_woopay_enabled_false_when_should_not_enable_woopay() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_woopay_utilities->method( 'should_enable_woopay' )->willReturn( false );
		$this->mock_woopay_utilities->method( 'should_enable_woopay_on_guest_checkout' )->willReturn( true );

		$is_woopay_enabled = $this->system_under_test->get_payment_fields_js_config()['isWooPayEnabled'];
		$this->assertFalse( $is_woopay_enabled );
	}

	public function test_is_woopay_enabled_false_when_should_enable_woopay_but_not_enable_it_on_cart_or_checkout() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_woopay_utilities->method( 'should_enable_woopay' )->willReturn( true );
		$this->mock_woopay_utilities->method( 'should_enable_woopay_on_guest_checkout' )->willReturn( false );

		$is_woopay_enabled = $this->system_under_test->get_payment_fields_js_config()['isWooPayEnabled'];
		$this->assertFalse( $is_woopay_enabled );
	}

	public function test_return_icon_url() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_wcpay_gateway
			->method( 'get_icon_url' )
			->willReturn( 'assets/images/payment-methods/cc.svg' );

		$returned_icon = $this->system_under_test->get_payment_fields_js_config()['icon'];

		$this->assertNotNull( $returned_icon );
		$this->assertStringContainsString( 'assets/images/payment-methods/cc.svg', $returned_icon );
	}

	public function test_force_network_saved_cards_enabled_when_should_use_stripe_platform() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_wcpay_gateway
			->method( 'should_use_stripe_platform_on_checkout_page' )
			->willReturn( true );

		$force_network_saved_cards = $this->system_under_test->get_payment_fields_js_config()['forceNetworkSavedCards'];
		$this->assertTrue( $force_network_saved_cards );
	}

	public function test_force_network_saved_cards_disabled_when_should_not_use_stripe_platform() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_wcpay_gateway
			->method( 'should_use_stripe_platform_on_checkout_page' )
			->willReturn( false );

		$force_network_saved_cards = $this->system_under_test->get_payment_fields_js_config()['forceNetworkSavedCards'];
		$this->assertFalse( $force_network_saved_cards );
	}

	public function test_link_payment_method_provided_when_card_enabled() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );
		$icon_url      = 'test-icon-url';
		$dark_icon_url = 'test-dark-icon-url';
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card', 'link' ] );

		$this->mock_wcpay_gateway
			->method( 'is_saved_cards_enabled' )
			->willReturn( true );

		$this->mock_wcpay_gateway
			->method( 'is_subscription_item_in_cart' )
			->willReturn( false );

		$payment_methods = [
			'card' => [ 'base' => 0.1 ],
			'link' => [
				'base' => 0.1,
			],
		];

		$card_pm = $this->getMockBuilder( UPE_Payment_Method::class )
			->setConstructorArgs( [ $this->mock_token_service, CardDefinition::class ] )
			->onlyMethods( [ 'get_icon', 'get_dark_icon' ] )
			->getMock();

		$link_pm = $this->getMockBuilder( UPE_Payment_Method::class )
			->setConstructorArgs( [ $this->mock_token_service, LinkDefinition::class ] )
			->onlyMethods( [ 'get_icon', 'get_dark_icon' ] )
			->getMock();

		$card_pm->expects( $this->any() )
			->method( 'get_icon' )
			->will(
				$this->returnValue( $icon_url )
			);
		$card_pm->expects( $this->any() )
			->method( 'get_dark_icon' )
			->will(
				$this->returnValue( $dark_icon_url )
			);

		$link_pm->expects( $this->any() )
			->method( 'get_icon' )
			->will(
				$this->returnValue( $icon_url )
			);
		$link_pm->expects( $this->any() )
			->method( 'get_dark_icon' )
			->will(
				$this->returnValue( $dark_icon_url )
			);

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturnMap(
				[
					[ 'card', $card_pm ],
					[ 'link', $link_pm ],
				]
			);

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_fees' )
			->willReturn( $payment_methods );

		$this->assertSame(
			[
				'card' => [
					'isReusable'             => true,
					'isBnpl'                 => false,
					'isExpressCheckout'      => false,
					'title'                  => 'Card',
					'icon'                   => $icon_url,
					'darkIcon'               => $dark_icon_url,
					// Link offers its own save prompt, so the store's is not shown for card.
					'showSaveOption'         => false,
					'countries'              => [],
					'gatewayId'              => 'woocommerce_payments',
					'testingInstructions'    => 'Use test card <button type="button" class="js-woopayments-copy-test-number" aria-label="Click to copy the test number to clipboard" title="Copy to clipboard"><i></i><span>4242 4242 4242 4242</button> or refer to our <a href="https://woocommerce.com/document/woopayments/testing-and-troubleshooting/testing/#test-cards" target="_blank">testing guide</a>.',
					'forceNetworkSavedCards' => false,
				],
				'link' => [
					'isReusable'             => true,
					'isBnpl'                 => false,
					'isExpressCheckout'      => false,
					'title'                  => 'Link',
					'icon'                   => $icon_url,
					'darkIcon'               => $dark_icon_url,
					'showSaveOption'         => true,
					'countries'              => [],
					'gatewayId'              => 'woocommerce_payments_link',
					'testingInstructions'    => '',
					'forceNetworkSavedCards' => false,
				],
			],
			$this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig']
		);
	}

		/**
		 * @dataProvider non_reusable_payment_method_provider
		 */
	public function test_no_save_option_for_non_reusable_payment_method( $payment_method_id, $payment_method_class ) {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn(
				[
					$payment_method_id,
				]
			);

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn(
				new UPE_Payment_Method( $this->mock_token_service, $payment_method_class )
			);

		$this->assertSame( false, $this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig'][ $payment_method_id ]['showSaveOption'] );
	}

	public function non_reusable_payment_method_provider() {
		return [
			[ Payment_Method::BANCONTACT, BancontactDefinition::class ],
			[ Payment_Method::EPS, EpsDefinition::class ],
			[ Payment_Method::IDEAL, IdealDefinition::class ],
			[ Payment_Method::P24, P24Definition::class ],
		];
	}

	public function test_no_save_option_for_reusable_payment_payment_with_subscription_in_cart() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );
		$this->mock_wcpay_gateway
			->method( 'is_subscription_item_in_cart' )
			->willReturn( true );

		$this->mock_wcpay_gateway
			->method( 'is_saved_cards_enabled' )
			->willReturn( true );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn(
				[
					Payment_Method::CARD,
				]
			);

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn(
				new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class )
			);
			$this->assertSame( false, $this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig'][ Payment_Method::CARD ]['showSaveOption'] );
	}

	public function test_no_save_option_for_reusable_payment_payment_but_with_saved_cards_disabled() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );
		$this->mock_wcpay_gateway
			->method( 'is_subscription_item_in_cart' )
			->willReturn( false );

		$this->mock_wcpay_gateway
			->method( 'is_saved_cards_enabled' )
			->willReturn( false );

			$this->mock_wcpay_gateway
				->expects( $this->any() )
				->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
				->willReturn(
					[
						Payment_Method::CARD,
					]
				);

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn(
				new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class )
			);
			$this->assertSame( false, $this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig'][ Payment_Method::CARD ]['showSaveOption'] );
	}

	public function test_save_option_for_reusable_payment_payment() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );
		$this->mock_wcpay_gateway
			->method( 'is_subscription_item_in_cart' )
			->willReturn( false );

		$this->mock_wcpay_gateway
			->method( 'is_saved_cards_enabled' )
			->willReturn( true );

			$this->mock_wcpay_gateway
				->expects( $this->any() )
				->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
				->willReturn(
					[
						Payment_Method::CARD,
					]
				);

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn(
				new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class )
			);
			$this->assertSame( true, $this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig'][ Payment_Method::CARD ]['showSaveOption'] );
	}

	/**
	 * @dataProvider card_save_option_with_link_provider
	 */
	public function test_card_save_option_follows_whether_link_is_shown_at_checkout( array $checkout_payment_method_ids, array $fees, array $filter_override, bool $link_in_config, bool $expected, bool $filter_runs ) {
		$this->arrange_card_save_option_config( $checkout_payment_method_ids, $fees );
		$this->spy_on_link_filter( $filter_override );

		$config = $this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig'];

		$this->assertSame( $link_in_config, array_key_exists( Payment_Method::LINK, $config ) );
		$this->assertSame( $expected, $config[ Payment_Method::CARD ]['showSaveOption'] );
		$this->assertSame( $filter_runs, $this->link_filter_calls > 0 );
	}

	public function card_save_option_with_link_provider(): array {
		$link_shown = [ Payment_Method::CARD, Payment_Method::LINK ];

		return [
			'Link shown at checkout'                 => [ $link_shown, self::CARD_AND_LINK_FEES, [], true, false, true ],
			'Link filtered out at checkout'          => [ [ Payment_Method::CARD ], self::CARD_AND_LINK_FEES, [], false, true, false ],
			'Link at checkout without a fees entry'  => [ $link_shown, self::CARD_ONLY_FEES, [], false, true, false ],
			'Opt-out filter returns false'           => [ $link_shown, self::CARD_AND_LINK_FEES, [ 'value' => false ], true, true, true ],
			'Opt-out filter returns null'            => [ $link_shown, self::CARD_AND_LINK_FEES, [ 'value' => null ], true, false, true ],
			'Opt-out filter returns 0'               => [ $link_shown, self::CARD_AND_LINK_FEES, [ 'value' => 0 ], true, false, true ],
			'Opt-out filter returns an empty string' => [ $link_shown, self::CARD_AND_LINK_FEES, [ 'value' => '' ], true, false, true ],
			'Opt-out filter returns "no"'            => [ $link_shown, self::CARD_AND_LINK_FEES, [ 'value' => 'no' ], true, false, true ],
		];
	}

	/**
	 * @dataProvider card_save_option_off_regardless_of_link_provider
	 */
	public function test_card_save_option_skips_link_check_when_saving_is_not_offered( bool $saved_cards_enabled, bool $subscription_in_cart ) {
		$this->arrange_card_save_option_config( [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_AND_LINK_FEES, $saved_cards_enabled, $subscription_in_cart );
		$this->spy_on_link_filter();

		$this->assertFalse( $this->system_under_test->get_payment_fields_js_config()['paymentMethodsConfig'][ Payment_Method::CARD ]['showSaveOption'] );
		$this->assertSame( 0, $this->link_filter_calls );
	}

	public function card_save_option_off_regardless_of_link_provider(): array {
		return [
			'Subscription in the cart' => [ true, true ],
			'Saved cards disabled'     => [ false, false ],
		];
	}

	public function test_all_payment_method_config_does_not_check_link_at_checkout() {
		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' );
		$this->arrange_card_save_option_config( [ Payment_Method::CARD, Payment_Method::LINK ], self::CARD_AND_LINK_FEES );
		$payment_methods = new ReflectionProperty( WC_Payment_Gateway_WCPay::class, 'payment_methods' );
		$payment_methods->setAccessible( true );
		$payment_methods->setValue( $this->mock_wcpay_gateway, [ Payment_Method::CARD => new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class ) ] );
		$this->spy_on_link_filter();

		$config = $this->system_under_test->get_all_payment_method_config();

		$this->assertTrue( $config[ Payment_Method::CARD ]['showSaveOption'] );
		$this->assertSame( 0, $this->link_filter_calls );
	}

	/**
	 * Set up the account and gateway for building the card and Link payment method config.
	 *
	 * @param array $checkout_payment_method_ids Payment method IDs enabled at checkout.
	 * @param array $fees                        Account fees.
	 * @param bool  $saved_cards_enabled         Whether saved cards are enabled.
	 * @param bool  $subscription_in_cart        Whether the cart holds a subscription.
	 */
	private function arrange_card_save_option_config( array $checkout_payment_method_ids, array $fees, bool $saved_cards_enabled = true, bool $subscription_in_cart = false ): void {
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( 'US' );
		$this->mock_wcpay_account->method( 'get_fees' )->willReturn( $fees );
		$this->mock_wcpay_gateway->method( 'is_subscription_item_in_cart' )->willReturn( $subscription_in_cart );
		$this->mock_wcpay_gateway->method( 'is_saved_cards_enabled' )->willReturn( $saved_cards_enabled );
		$this->mock_wcpay_gateway->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )->willReturn( $checkout_payment_method_ids );
		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturnCallback(
				function ( string $payment_method_id ) {
					return new UPE_Payment_Method( $this->mock_token_service, Payment_Method::LINK === $payment_method_id ? LinkDefinition::class : CardDefinition::class );
				}
			);
	}

	/**
	 * Data provider for testing different country card numbers
	 */
	public function country_test_cards_provider(): array {
		return [
			'US card'                        => [
				'country'       => 'US',
				'expected_card' => '4242 4242 4242 4242',
			],
			'Brazil card'                    => [
				'country'       => 'BR',
				'expected_card' => '4000 0007 6000 0002',
			],
			'UK card'                        => [
				'country'       => 'GB',
				'expected_card' => '4000 0082 6000 0000',
			],
			'Invalid country defaults to US' => [
				'country'       => 'XX',
				'expected_card' => '4242 4242 4242 4242',
			],
		];
	}

	/**
	 * @dataProvider country_test_cards_provider
	 */
	public function test_credit_card_testing_instructions_by_country( string $country, string $expected_card ) {
		$cc_payment_method = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_country' )
			->willReturn( $country );

		$this->mock_wcpay_gateway
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn( $cc_payment_method );

		$config = $this->system_under_test->get_payment_fields_js_config();

		$expected_instructions = sprintf(
			'Use test card <button type="button" class="js-woopayments-copy-test-number" aria-label="Click to copy the test number to clipboard" title="Copy to clipboard"><i></i><span>%s</button> or refer to our <a href="https://woocommerce.com/document/woopayments/testing-and-troubleshooting/testing/#test-cards" target="_blank">testing guide</a>.',
			$expected_card
		);

		$this->assertEquals(
			$expected_instructions,
			$config['paymentMethodsConfig']['card']['testingInstructions']
		);
	}

	/**
	 * Tests that get_enabled_payment_method_config uses get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits,
	 * which still filters payment methods by currency. This ensures Link is only available for USD and GBP.
	 */
	public function test_get_enabled_payment_method_config_uses_currency_filtered_payment_methods() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		// Simulate that get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits returns only 'card'
		// (because Link would be filtered out for currencies other than USD and GBP).
		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		$card_pm = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->with( 'card' )
			->willReturn( $card_pm );

		$config = $this->system_under_test->get_enabled_payment_method_config();

		// Link should not be in the config because get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits
		// filters it out based on currency.
		$this->assertArrayHasKey( 'card', $config );
		$this->assertArrayNotHasKey( 'link', $config );
	}

	public function test_get_enabled_payment_method_config_includes_methods_outside_their_amount_limits() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( Country_Code::GERMANY );

		// Klarna is over its limit for this cart, so only the list that ignores amount limits has it.
		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'get_payment_method_ids_enabled_at_checkout' );
		$this->mock_wcpay_gateway
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ Payment_Method::CARD, Payment_Method::KLARNA ] );

		$payment_methods = [
			Payment_Method::CARD   => new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class ),
			Payment_Method::KLARNA => new UPE_Payment_Method( $this->mock_token_service, KlarnaDefinition::class ),
		];
		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturnCallback(
				static function ( $payment_method_id ) use ( $payment_methods ) {
					return $payment_methods[ $payment_method_id ] ?? false;
				}
			);

		$config = $this->system_under_test->get_enabled_payment_method_config();

		$this->assertSame( [ 'card', 'klarna' ], array_keys( $config ) );
		$this->assertSame( 'woocommerce_payments_klarna', $config['klarna']['gatewayId'] );
	}

	public function test_add_payment_methods_config_to_fragments_returns_unchanged_when_payment_fragment_missing() {
		$fragments = [
			'.some-other-selector' => '<div>Some content</div>',
		];

		$result = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( $fragments );

		$this->assertSame( $fragments, $result );
	}

	public function test_update_order_review_fragments_refresh_the_billing_fields_the_store_set_for_the_shopper_country() {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::DENMARK );
		$make_postcode_optional = static function ( $fields ) {
			$fields['billing']['billing_postcode']['required'] = false;
			return $fields;
		};
		add_filter( 'woocommerce_checkout_fields', $make_postcode_optional );
		$this->system_under_test->init_hooks();

		try {
			/** This filter is documented in WooCommerce's WC_AJAX::update_order_review(). */
			$fragments = apply_filters( 'woocommerce_update_order_review_fragments', [ '.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment"></div>' ] );
		} finally {
			$this->remove_checkout_hooks();
			remove_filter( 'woocommerce_checkout_fields', $make_postcode_optional );
		}

		$config = $this->get_billing_fields_config_from_fragments( $fragments );
		$this->assertSame( 'DK', $config['enabledBillingFieldsCountry'] );
		$this->assertFalse( $config['enabledBillingFields']['billing_postcode']['required'] );
		$this->assertTrue( $config['enabledBillingFields']['billing_city']['required'] );
	}

	public function test_add_payment_methods_config_to_fragments_builds_the_billing_fields_for_the_shopper_country_when_an_extension_returns_another() {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::DENMARK );
		// As WooCommerce Subscriptions does with a renewal order in the cart.
		$return_renewal_order_country = static function ( $value, $input ) {
			return 'billing_country' === $input ? Country_Code::HONG_KONG : $value;
		};
		add_filter( 'woocommerce_checkout_get_value', $return_renewal_order_country, 10, 2 );

		try {
			$fragments = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( [ '.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment"></div>' ] );
		} finally {
			remove_filter( 'woocommerce_checkout_get_value', $return_renewal_order_country, 10 );
		}

		$config = $this->get_billing_fields_config_from_fragments( $fragments );
		$this->assertSame( 'DK', $config['enabledBillingFieldsCountry'] );
		$this->assertTrue( $config['enabledBillingFields']['billing_postcode']['required'] );
	}

	public function test_add_payment_methods_config_to_fragments_builds_the_billing_fields_for_the_shopper_country_when_woocommerce_cached_them_earlier() {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::HONG_KONG );
		// As an extension reading the fields on woocommerce_checkout_update_order_review does, before the session update.
		WC()->checkout()->get_checkout_fields();
		WC()->customer->set_billing_country( Country_Code::DENMARK );

		$fragments = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( [ '.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment"></div>' ] );

		$config = $this->get_billing_fields_config_from_fragments( $fragments );
		$this->assertSame( 'DK', $config['enabledBillingFieldsCountry'] );
		$this->assertTrue( $config['enabledBillingFields']['billing_postcode']['required'] );
		$this->assertFalse( WC()->checkout()->get_checkout_fields( 'billing' )['billing_postcode']['required'] );
	}

	/**
	 * @dataProvider provider_billing_fields_changed_on_checkout_init
	 */
	public function test_add_payment_methods_config_to_fragments_keeps_the_billing_fields_a_plugin_changed_on_checkout_init( callable $change_fields, string $changed_field, ?array $expected ) {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::DENMARK );
		$runs             = 0;
		$on_checkout_init = static function ( $checkout ) use ( $change_fields, &$runs ) {
			++$runs;
			$checkout->checkout_fields = $change_fields( $checkout->get_checkout_fields() );
		};
		add_action( 'woocommerce_checkout_init', $on_checkout_init );
		/** This action is documented in WooCommerce's WC_Checkout::instance(), which runs it once per request. */
		do_action( 'woocommerce_checkout_init', WC()->checkout() );

		try {
			$fragments = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( [ '.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment"></div>' ] );
		} finally {
			remove_action( 'woocommerce_checkout_init', $on_checkout_init );
		}

		$fields = $this->get_billing_fields_config_from_fragments( $fragments )['enabledBillingFields'];
		$this->assertSame( $expected, $fields[ $changed_field ] ?? null );
		$this->assertTrue( $fields['billing_city']['required'] );
		$this->assertSame( 1, $runs );
	}

	public function provider_billing_fields_changed_on_checkout_init(): array {
		return [
			'field removed'       => [
				static function ( $fields ) {
					unset( $fields['billing']['billing_postcode'] );
					return $fields;
				},
				'billing_postcode',
				null,
			],
			'email made optional' => [
				static function ( $fields ) {
					$fields['billing']['billing_email']['required'] = false;
					return $fields;
				},
				'billing_email',
				[ 'required' => false ],
			],
			'field made optional' => [
				static function ( $fields ) {
					$fields['billing']['billing_postcode']['required'] = false;
					return $fields;
				},
				'billing_postcode',
				[ 'required' => false ],
			],
		];
	}

	public function test_add_payment_methods_config_to_fragments_does_not_require_a_field_only_the_previous_country_requires_when_checkout_init_is_used() {
		$this->stub_enabled_payment_methods();
		$this->set_customer_billing_country( Country_Code::DENMARK );
		$rebuild_fields = static function ( $checkout ) {
			$checkout->checkout_fields = $checkout->get_checkout_fields();
		};
		add_action( 'woocommerce_checkout_init', $rebuild_fields );
		/** This action is documented in WooCommerce's WC_Checkout::instance(). */
		do_action( 'woocommerce_checkout_init', WC()->checkout() );
		WC()->customer->set_billing_country( Country_Code::HONG_KONG );

		try {
			$fragments = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( [ '.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment"></div>' ] );
		} finally {
			remove_action( 'woocommerce_checkout_init', $rebuild_fields );
		}

		$config = $this->get_billing_fields_config_from_fragments( $fragments );
		$this->assertSame( 'HK', $config['enabledBillingFieldsCountry'] );
		$this->assertFalse( $config['enabledBillingFields']['billing_postcode']['required'] );
		$this->assertTrue( WC()->checkout()->get_checkout_fields( 'billing' )['billing_postcode']['required'] );
	}

	/**
	 * Reads the billing field settings from the fragment that carries them.
	 *
	 * @param array $fragments The update_order_review fragments.
	 * @return array The settings the fragment assigns to wcpay_upe_config.
	 */
	private function get_billing_fields_config_from_fragments( array $fragments ): array {
		$this->assertSame( 1, preg_match( '~^<script id="wcpay-billing-fields-config">.*Object\.assign\(\s*window\.wcpay_upe_config,\s*(\{.*\})\s*\);</script>$~s', $fragments['#wcpay-billing-fields-config'], $match ) );

		return json_decode( $match[1], true );
	}

	public function test_add_payment_methods_config_to_fragments_keeps_the_billing_fields_out_of_the_payment_section() {
		$this->stub_enabled_payment_methods();
		$fragments = [ '.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment"></div>' ];

		$result = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( $fragments );

		// WooCommerce re-renders the payment section, and clears the card typed into it, whenever this fragment changes.
		$this->assertStringNotContainsString( 'enabledBillingFields', $result['.woocommerce-checkout-payment'] );
	}

	public function test_checkout_form_renders_the_billing_fields_config_placeholder() {
		$this->system_under_test->init_hooks();
		try {
			$is_hooked = has_action( 'woocommerce_after_checkout_form', [ $this->system_under_test, 'render_billing_fields_config_placeholder' ] );
		} finally {
			$this->remove_checkout_hooks();
		}

		ob_start();
		$this->system_under_test->render_billing_fields_config_placeholder();
		$output = ob_get_clean();

		$this->assertNotFalse( $is_hooked );
		$this->assertSame( '<script id="wcpay-billing-fields-config"></script>', $output );
	}

	public function test_add_payment_methods_config_to_fragments_includes_dynamic_config_values() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		$card_pm = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn( $card_pm );

		$original_payment_html = '<div class="woocommerce-checkout-payment">Stuff</div>';

		$fragments = [
			'.woocommerce-checkout-payment' => $original_payment_html,
		];

		$cart            = WC()->cart;
		$original_totals = $cart->get_totals();
		$currency        = static function () {
			return Currency_Code::CANADIAN_DOLLAR;
		};
		add_filter( 'woocommerce_currency', $currency );

		try {
			$cart->set_total( '24.75' );
			$result = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( $fragments );
		} finally {
			$cart->set_totals( $original_totals );
			remove_filter( 'woocommerce_currency', $currency );
		}

		$html = $result['.woocommerce-checkout-payment'];
		$this->assertStringStartsWith( $original_payment_html, $html );
		$appended_html = substr( $html, strlen( $original_payment_html ) );
		$this->assertSame( 1, preg_match( '~<script\b[^>]*>(.*?)</script>~s', $appended_html, $match ) );
		$script = $match[1];

		// Check the settings PHP emits for the browser's checkout configuration.
		$this->assertMatchesRegularExpression( '/\bObject\.assign\s*\(\s*window\.wcpay_upe_config\s*,/', $script );
		$this->assertMatchesRegularExpression( '/"cartTotal"\s*:\s*2475\s*[,}]/', $script );
		$this->assertMatchesRegularExpression( '/"currency"\s*:\s*"CAD"\s*[,}]/', $script );
		$this->assertMatchesRegularExpression( '/"paymentMethodsConfig"\s*:\s*\{\s*"card"\s*:\s*\{/', $script );
		$this->assertMatchesRegularExpression( '/"gatewayId"\s*:\s*"woocommerce_payments"\s*[,}]/', $script );
		$this->assertMatchesRegularExpression( '/"isReusable"\s*:\s*true\s*[,}]/', $script );
	}

	public function test_payment_fields_js_config_includes_is_express_checkout_in_payment_methods_enabled_when_feature_and_option_enabled() {
		// Requires WooCommerce 10.6.0+ for the feature flag (or dev mode).
		WC_Payments::mode()->dev();

		update_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_wcpay_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		$js_config = $this->system_under_test->get_payment_fields_js_config();

		$this->assertTrue( $js_config['isExpressCheckoutInPaymentMethodsEnabled'] );

		delete_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME );
		WC_Payments::mode()->live();
	}

	public function test_payment_fields_js_config_includes_is_express_checkout_in_payment_methods_enabled_false_when_option_is_no() {
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_wcpay_gateway->update_option( 'express_checkout_in_payment_methods', 'no' );

		$js_config = $this->system_under_test->get_payment_fields_js_config();

		$this->assertFalse( $js_config['isExpressCheckoutInPaymentMethodsEnabled'] );
	}

	public function test_payment_fields_js_config_includes_is_express_checkout_in_payment_methods_enabled_false_when_feature_disabled() {
		delete_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME );
		WC_Payments::mode()->live();

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$this->mock_wcpay_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		$js_config = $this->system_under_test->get_payment_fields_js_config();

		// Even with option 'yes', result should be false when feature flag is disabled.
		$this->assertFalse( $js_config['isExpressCheckoutInPaymentMethodsEnabled'] );
	}

	public function test_get_enabled_payment_method_config_includes_express_methods_when_feature_enabled() {
		WC_Payments::mode()->dev();
		update_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		// Set up payment gateway map so is_payment_request_enabled() returns true.
		$mock_google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_google_pay_gateway->method( 'is_enabled' )->willReturn( true );

		// Add gateways for card, google_pay, and apple_pay.
		$mock_card_gateway     = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_card_gateway->id = 'woocommerce_payments';
		$mock_card_gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( false );
		$mock_apple_pay_gateway     = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_apple_pay_gateway->id = 'woocommerce_payments_apple_pay';
		$mock_apple_pay_gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( false );
		$mock_google_pay_gateway->id = 'woocommerce_payments_google_pay';
		$mock_google_pay_gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( false );

		// Mock payment method lookups.
		$card_pm = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$mock_apple_pay_pm = $this->createMock( UPE_Payment_Method::class );
		$mock_apple_pay_pm->method( 'is_reusable' )->willReturn( false );
		$mock_apple_pay_pm->method( 'is_bnpl' )->willReturn( false );
		$mock_apple_pay_pm->method( 'is_express_checkout' )->willReturn( true );
		$mock_apple_pay_pm->method( 'get_title' )->willReturn( 'Apple Pay' );
		$mock_apple_pay_pm->method( 'get_icon' )->willReturn( '' );
		$mock_apple_pay_pm->method( 'get_dark_icon' )->willReturn( '' );
		$mock_apple_pay_pm->method( 'get_countries' )->willReturn( [] );
		$mock_apple_pay_pm->method( 'get_testing_instructions' )->willReturn( '' );

		$mock_google_pay_pm = $this->createMock( UPE_Payment_Method::class );
		$mock_google_pay_pm->method( 'is_reusable' )->willReturn( false );
		$mock_google_pay_pm->method( 'is_bnpl' )->willReturn( false );
		$mock_google_pay_pm->method( 'is_express_checkout' )->willReturn( true );
		$mock_google_pay_pm->method( 'get_title' )->willReturn( 'Google Pay' );
		$mock_google_pay_pm->method( 'get_icon' )->willReturn( '' );
		$mock_google_pay_pm->method( 'get_dark_icon' )->willReturn( '' );
		$mock_google_pay_pm->method( 'get_countries' )->willReturn( [] );
		$mock_google_pay_pm->method( 'get_testing_instructions' )->willReturn( '' );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturnCallback(
				function ( $id ) use ( $card_pm, $mock_apple_pay_pm, $mock_google_pay_pm ) {
					$map = [
						'card'       => $card_pm,
						'apple_pay'  => $mock_apple_pay_pm,
						'google_pay' => $mock_google_pay_pm,
					];
					return $map[ $id ] ?? null;
				}
			);

		$original_map = WC_Payments::get_payment_gateway_map();
		$this->set_payment_gateway_map(
			[
				'card'       => $mock_card_gateway,
				'google_pay' => $mock_google_pay_gateway,
				'apple_pay'  => $mock_apple_pay_gateway,
			]
		);
		try {
			$config = $this->system_under_test->get_enabled_payment_method_config();

			$this->assertArrayHasKey( 'card', $config );
			$this->assertArrayHasKey( 'apple_pay', $config );
			$this->assertArrayHasKey( 'google_pay', $config );
			$this->assertTrue( $config['apple_pay']['isExpressCheckout'] );
			$this->assertTrue( $config['google_pay']['isExpressCheckout'] );
		} finally {
			$this->set_payment_gateway_map( $original_map );
		}
	}

	public function test_get_enabled_payment_method_config_excludes_express_methods_when_feature_disabled() {
		delete_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME );
		WC_Payments::mode()->live();

		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		$card_pm = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );
		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn( $card_pm );

		$config = $this->system_under_test->get_enabled_payment_method_config();

		$this->assertArrayHasKey( 'card', $config );
		$this->assertArrayNotHasKey( 'apple_pay', $config );
		$this->assertArrayNotHasKey( 'google_pay', $config );
	}

	public function test_get_config_for_payment_method_returns_empty_when_gateway_not_found() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'nonexistent_method' ] );

		// Return a valid payment method object so we pass the first null guard.
		$mock_pm = $this->createMock( UPE_Payment_Method::class );
		$mock_pm->method( 'is_reusable' )->willReturn( false );
		$mock_pm->method( 'is_bnpl' )->willReturn( false );
		$mock_pm->method( 'is_express_checkout' )->willReturn( false );
		$mock_pm->method( 'get_title' )->willReturn( 'Test' );
		$mock_pm->method( 'get_icon' )->willReturn( '' );
		$mock_pm->method( 'get_dark_icon' )->willReturn( '' );
		$mock_pm->method( 'get_countries' )->willReturn( [] );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->with( 'nonexistent_method' )
			->willReturn( $mock_pm );

		// 'nonexistent_method' is not in the gateway map, so
		// wc_payments_get_payment_gateway_by_id returns false → empty config.
		$config = $this->system_under_test->get_enabled_payment_method_config();

		$this->assertArrayHasKey( 'nonexistent_method', $config );
		$this->assertSame( [], $config['nonexistent_method'] );
	}

	public function test_update_order_review_fragments_include_express_methods_when_feature_enabled() {
		WC_Payments::mode()->dev();
		update_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );
		$this->mock_wcpay_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		// Set up payment gateway map so is_payment_request_enabled() returns true.
		$mock_google_pay_gateway     = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_google_pay_gateway->id = 'woocommerce_payments_google_pay';
		$mock_google_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_google_pay_gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( false );

		$mock_apple_pay_gateway     = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_apple_pay_gateway->id = 'woocommerce_payments_apple_pay';
		$mock_apple_pay_gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( false );

		$mock_card_gateway     = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_card_gateway->id = 'woocommerce_payments';
		$mock_card_gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( false );

		// Mock payment method lookups.
		$card_pm = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$mock_express_pm = $this->createMock( UPE_Payment_Method::class );
		$mock_express_pm->method( 'is_reusable' )->willReturn( false );
		$mock_express_pm->method( 'is_bnpl' )->willReturn( false );
		$mock_express_pm->method( 'is_express_checkout' )->willReturn( true );
		$mock_express_pm->method( 'get_title' )->willReturn( 'Express' );
		$mock_express_pm->method( 'get_icon' )->willReturn( '' );
		$mock_express_pm->method( 'get_dark_icon' )->willReturn( '' );
		$mock_express_pm->method( 'get_countries' )->willReturn( [] );
		$mock_express_pm->method( 'get_testing_instructions' )->willReturn( '' );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturnCallback(
				function ( $id ) use ( $card_pm, $mock_express_pm ) {
					if ( 'card' === $id ) {
						return $card_pm;
					}
					if ( in_array( $id, [ 'apple_pay', 'google_pay' ], true ) ) {
						return $mock_express_pm;
					}
					return null;
				}
			);

		$fragments = [
			'.woocommerce-checkout-payment' => '<div class="woocommerce-checkout-payment">Payment</div>',
		];

		$original_map = WC_Payments::get_payment_gateway_map();
		$this->set_payment_gateway_map(
			[
				'card'       => $mock_card_gateway,
				'google_pay' => $mock_google_pay_gateway,
				'apple_pay'  => $mock_apple_pay_gateway,
			]
		);
		try {
			$result = $this->system_under_test->add_payment_methods_config_to_update_order_review_fragments( $fragments );

			$this->assertStringContainsString( 'apple_pay', $result['.woocommerce-checkout-payment'] );
			$this->assertStringContainsString( 'google_pay', $result['.woocommerce-checkout-payment'] );
		} finally {
			$this->set_payment_gateway_map( $original_map );
		}
	}

	public function test_payment_method_config_includes_is_express_checkout() {
		$this->mock_wcpay_account
			->method( 'get_account_country' )
			->willReturn( 'US' );

		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [ 'card' ] );

		$card_pm = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$this->mock_wcpay_gateway
			->method( 'wc_payments_get_payment_method_by_id' )
			->willReturn( $card_pm );

		$js_config = $this->system_under_test->get_payment_fields_js_config();

		$this->assertArrayHasKey( 'isExpressCheckout', $js_config['paymentMethodsConfig']['card'] );
		$this->assertFalse( $js_config['paymentMethodsConfig']['card']['isExpressCheckout'] );
	}

	/**
	 * @dataProvider stripe_js_flag_provider
	 */
	public function test_register_scripts_registers_stripe_js_for_flag( string $flag_value, string $expected_src, $expected_ver ) {
		update_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME, $flag_value );
		wp_deregister_script( 'stripe' );

		// Script registration resolves fraud eligibility through the global gateway and session.
		$fraud_service_instance = new ReflectionProperty( Fraud_Prevention_Service::class, 'instance' );
		$fraud_service_instance->setAccessible( true );
		$previous_fraud_service = $fraud_service_instance->getValue();
		$previous_session       = WC()->session;

		WC()->session = new WC_Session_Handler();
		WC_Payments::set_gateway( $this->default_gateway );
		Fraud_Prevention_Service::set_instance();

		try {
			$this->system_under_test->register_scripts();
		} finally {
			Fraud_Prevention_Service::set_instance( $previous_fraud_service );
			WC_Payments::set_gateway( $this->mock_wcpay_gateway );
			WC()->session = $previous_session;
		}

		$this->assertArrayHasKey( 'stripe', wp_scripts()->registered );
		$this->assertSame( $expected_src, wp_scripts()->registered['stripe']->src );
		$this->assertSame( $expected_ver, wp_scripts()->registered['stripe']->ver );
	}

	/**
	 * @dataProvider stripe_js_flag_provider
	 */
	public function test_payment_fields_js_config_includes_stripe_js_url_for_flag( string $flag_value, string $expected_src ) {
		update_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME, $flag_value );
		$this->mock_wcpay_gateway
			->method( 'get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits' )
			->willReturn( [] );

		$js_config = $this->system_under_test->get_payment_fields_js_config();

		$this->assertSame( $expected_src, $js_config['stripeJsUrl'] );
	}

	public function stripe_js_flag_provider(): array {
		return [
			'flag off' => [ '0', 'https://js.stripe.com/v3/', '3.0' ],
			'flag on'  => [ '1', 'https://js.stripe.com/dahlia/stripe.js', null ],
		];
	}
}
