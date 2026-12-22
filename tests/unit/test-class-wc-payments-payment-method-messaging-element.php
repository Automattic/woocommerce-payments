<?php
/**
 * Class WC_Payments_Payment_Method_Messaging_Element_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Constants;
use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Payment_Method;

require_once WCPAY_ABSPATH . 'includes/class-wc-payments-payment-method-messaging-element.php';

/**
 * WC_Payments_Payment_Method_Messaging_Element unit tests.
 */
class WC_Payments_Payment_Method_Messaging_Element_Test extends WCPAY_UnitTestCase {

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var MockObject|WC_Payments_Account
	 */
	private $mock_account;

	/**
	 * Mock WC_Payment_Gateway_WCPay.
	 *
	 * @var MockObject|WC_Payment_Gateway_WCPay
	 */
	private $mock_gateway;

	/**
	 * Payment method messaging element instance.
	 *
	 * @var WC_Payments_Payment_Method_Messaging_Element
	 */
	private $messaging_element;

	/**
	 * Pre-test setup.
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );

		$this->messaging_element = new WC_Payments_Payment_Method_Messaging_Element(
			$this->mock_account,
			$this->mock_gateway
		);

		global $wp_query;

		$wp_query->is_tax         = false;
		$wp_query->is_singular    = true;
		$wp_query->is_page        = false;
		$wp_query->queried_object = (object) [
			'post_type' => 'product',
			'post_name' => 'test',
		];
	}

	public function tear_down(): void {
		parent::tear_down();
		wp_reset_postdata();
		wp_dequeue_script( 'WCPAY_BNPL_SITE_MESSAGING' );
		wp_deregister_script( 'WCPAY_BNPL_SITE_MESSAGING' );
		wp_dequeue_style( 'wcpay-bnpl-site-messaging' );
		wp_deregister_style( 'wcpay-bnpl-site-messaging' );
	}

	private function setup_gateway_mocks() {
		$this->mock_account->method( 'get_stripe_account_id' )->willReturn( 'acct_test' );
		$this->mock_account->method( 'get_publishable_key' )->willReturn( 'pk_test_key' );
		$this->mock_gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn(
			[ Payment_Method::AFFIRM ]
		);
		$this->mock_gateway->method( 'get_upe_enabled_payment_method_statuses' )->willReturn(
			[ 'affirm_payments' => [ 'status' => 'active' ] ]
		);
		$this->mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[ Payment_Method::AFFIRM => 'affirm_payments' ]
		);
	}

	private function get_script_data() {
		// this returns a string with value `var wcpayStripeSiteMessaging = {[...]};`.
		// but we just need the object within this string, so we can parse it through `json_decode`.
		$script_data_string = wp_scripts()->get_data( 'WCPAY_BNPL_SITE_MESSAGING', 'data' );

		// finding the position of the first '{' and the last '}'.
		$start_pos = strpos( $script_data_string, '{' );
		$end_pos   = strrpos( $script_data_string, '}' );

		// extracting the substring within the braces.
		$json_substring = substr( $script_data_string, $start_pos, ( $end_pos - $start_pos ) + 1 );

		// now we got the associative array back!
		return json_decode( $json_substring, true );
	}

	public function test_init_puts_the_cart_total_on_the_classic_cart_container() {
		$this->setup_gateway_mocks();
		// The constant, as `is_cart()` has no filter in the oldest supported WooCommerce.
		Constants::set_constant( 'WOOCOMMERCE_CART', true );

		try {
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 2 );
			WC()->cart->calculate_totals();

			$result = $this->messaging_element->init();

			// Two of the helper's 10.00 product, in cents.
			$this->assertSame( '<div id="payment-method-message" data-cart-total="2000"></div>', $result );
			$this->assertStringContainsString( 'data-cart-total="2000"', wp_kses( $result, 'post' ), 'The attribute must survive the escaping the container is printed with.' );
		} finally {
			Constants::clear_single_constant( 'WOOCOMMERCE_CART' );
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Test that only active BNPL payment methods are returned in the script data.
	 */
	public function test_init_filters_active_bnpl_methods_only() {
		$this->mock_account->method( 'get_stripe_account_id' )->willReturn( 'acct_test' );
		$this->mock_account->method( 'get_publishable_key' )->willReturn( 'pk_test_key' );
		$this->mock_gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn(
			[
				Payment_Method::CARD,
				Payment_Method::AFFIRM,
				Payment_Method::AFTERPAY,
				Payment_Method::KLARNA,
				Payment_Method::IDEAL,
			]
		);
		$this->mock_gateway->method( 'get_upe_enabled_payment_method_statuses' )->willReturn(
			[
				'affirm_payments'            => [ 'status' => 'active' ],
				'afterpay_clearpay_payments' => [ 'status' => 'inactive' ],
				'klarna_payments'            => [ 'status' => 'active' ],
				'ideal_payments'             => [ 'status' => 'active' ],
			]
		);
		$this->mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[
				Payment_Method::AFFIRM   => 'affirm_payments',
				Payment_Method::AFTERPAY => 'afterpay_clearpay_payments',
				Payment_Method::KLARNA   => 'klarna_payments',
				Payment_Method::IDEAL    => 'ideal_payments',
			]
		);

		$result = $this->messaging_element->init();

		$script_data = $this->get_script_data();

		$this->assertSame( '<div id="payment-method-message"></div>', $result );
		$this->assertTrue( wp_script_is( 'WCPAY_BNPL_SITE_MESSAGING', 'enqueued' ) );
		$this->assertStringEndsWith( '/dist/bnpl-site-messaging.js', wp_scripts()->registered['WCPAY_BNPL_SITE_MESSAGING']->src );
		$this->assertTrue( wp_style_is( 'wcpay-bnpl-site-messaging', 'enqueued' ) );
		$this->assertStringEndsWith( '/dist/bnpl-site-messaging.css', wp_styles()->registered['wcpay-bnpl-site-messaging']->src );
		$payment_methods = $script_data['paymentMethods'];
		$this->assertSame( [ 0, 1 ], array_keys( $payment_methods ) );
		sort( $payment_methods, SORT_STRING );
		$this->assertSame( [ 'affirm', 'klarna' ], $payment_methods );
	}

	/**
	 * Test that rejected and inactive BNPL methods do not load messaging.
	 */
	public function test_init_skips_messaging_when_no_bnpl_method_is_active() {
		$this->mock_account->method( 'get_stripe_account_id' )->willReturn( 'acct_test' );
		$this->mock_account->method( 'get_publishable_key' )->willReturn( 'pk_test_key' );
		$this->mock_gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn(
			[
				Payment_Method::AFFIRM,
				Payment_Method::AFTERPAY,
				Payment_Method::KLARNA,
			]
		);
		$this->mock_gateway->method( 'get_upe_enabled_payment_method_statuses' )->willReturn(
			[
				'affirm_payments'            => [ 'status' => 'inactive' ],
				'afterpay_clearpay_payments' => [ 'status' => 'rejected' ],
				'klarna_payments'            => [ 'status' => 'inactive' ],
			]
		);
		$this->mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[
				Payment_Method::AFFIRM   => 'affirm_payments',
				Payment_Method::AFTERPAY => 'afterpay_clearpay_payments',
				Payment_Method::KLARNA   => 'klarna_payments',
			]
		);

		$result = $this->messaging_element->init();

		$this->assertNull( $result );
		$this->assertTrue( wp_script_is( 'WCPAY_BNPL_SITE_MESSAGING', 'registered' ) );
		$this->assertFalse( wp_script_is( 'WCPAY_BNPL_SITE_MESSAGING', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'wcpay-bnpl-site-messaging', 'registered' ) );
		$this->assertFalse( wp_style_is( 'wcpay-bnpl-site-messaging', 'enqueued' ) );
		$this->assertFalse( wp_scripts()->get_data( 'WCPAY_BNPL_SITE_MESSAGING', 'data' ) );
	}

	public function test_init_uses_store_country_without_a_customer() {
		$this->setup_gateway_mocks();

		update_option( 'woocommerce_default_country', 'CA:ON' );
		$original_customer = WC()->customer;
		WC()->customer     = null;

		try {
			$result = $this->messaging_element->init();
		} finally {
			WC()->customer = $original_customer;
		}

		$this->assertSame( '<div id="payment-method-message"></div>', $result );
		$this->assertSame( 'CA', $this->get_script_data()['country'] );
	}

	/**
	 * The product page carries the amount ranges of the active BNPL methods, so it can answer
	 * availability for a new quantity or variation without asking the server.
	 */
	public function test_init_puts_the_bnpl_amount_ranges_on_product_pages() {
		global $product;
		$this->setup_gateway_mocks();
		update_option( 'woocommerce_default_country', 'US:CA' );
		$product = WC_Helper_Product::create_simple_product();

		try {
			$this->messaging_element->init();
		} finally {
			$product = null;
		}

		// Affirm, the only active method, in US dollars for the US.
		$this->assertSame(
			[
				[
					'min' => 3500,
					'max' => 3000000,
				],
			],
			$this->get_script_data()['bnplAmountRanges']
		);
	}

	/**
	 * Test that init handles null WC()->cart gracefully.
	 */
	public function test_init_handles_null_cart() {
		$this->setup_gateway_mocks();

		$original_cart = WC()->cart;
		WC()->cart     = null;

		try {
			$result = $this->messaging_element->init();
		} finally {
			WC()->cart = $original_cart;
		}

		// Should complete without fatal error and return the container div.
		$this->assertSame( '<div id="payment-method-message"></div>', $result );

		$script_data = $this->get_script_data();
		$this->assertEquals( 0, $script_data['cartTotal'] );
	}

	/**
	 * Test that no wcpayConfig inline script is injected, to avoid claiming the global
	 * before WooPay's full config can load on product pages.
	 */
	public function test_init_does_not_inject_wcpay_config_inline_script() {
		$this->setup_gateway_mocks();

		$this->messaging_element->init();

		// No inline script should be added before WCPAY_BNPL_SITE_MESSAGING.
		$registered = wp_scripts()->registered['WCPAY_BNPL_SITE_MESSAGING'];
		$before     = $registered->extra['before'] ?? [];
		$inline_js  = implode( '', $before );

		$this->assertStringNotContainsString( 'wcpayConfig', $inline_js, 'No wcpayConfig inline script should be injected — it would break the WooPay button on product pages.' );
	}
}
