<?php
/**
 * Class WC_Payments_Express_Checkout_Button_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;

/**
 * WC_Payments_Express_Checkout_Button_Handler unit tests.
 */
class WC_Payments_Express_Checkout_Button_Handler_Test extends WCPAY_UnitTestCase {
	/**
	 * System under test.
	 *
	 * @var WC_Payments_Express_Checkout_Button_Handler
	 */
	private $system_under_test;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * Mock WC_Payment_Gateway_WCPay.
	 *
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_wcpay_gateway;

	/**
	 * Mock Express Checkout Button Helper.
	 *
	 * @var WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private $mock_ece_button_helper;

	/**
	 * Mock Express Checkout Ajax Handler.
	 *
	 * @var WC_Payments_Express_Checkout_Ajax_Handler|MockObject
	 */
	private $mock_express_checkout_ajax_handler;


	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_wcpay_account                 = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_gateway                 = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$this->mock_ece_button_helper             = $this->createMock( WC_Payments_Express_Checkout_Button_Helper::class );
		$this->mock_express_checkout_ajax_handler = $this->createMock( WC_Payments_Express_Checkout_Ajax_Handler::class );

		$this->system_under_test = new WC_Payments_Express_Checkout_Button_Handler(
			$this->mock_wcpay_account,
			$this->mock_wcpay_gateway,
			$this->mock_ece_button_helper,
			$this->mock_express_checkout_ajax_handler
		);
	}

	public function test_filter_cart_needs_shipping_address_regular_products() {
		$this->assertEquals(
			true,
			$this->system_under_test->filter_cart_needs_shipping_address( true ),
			'Should not modify shipping address requirement for regular products'
		);
	}


	public function test_filter_cart_needs_shipping_address_subscription_products() {
		$this->mock_ece_button_helper->method( 'is_checkout' )->willReturn( true );
		$this->mock_ece_button_helper->method( 'has_subscription_product' )->willReturn( true );

		// An earlier order fixture can leave a legacy method loaded after its option rolls back.
		$shipping         = WC()->shipping();
		$shipping_methods = new ReflectionProperty( WC_Shipping::class, 'shipping_methods' );
		if ( PHP_VERSION_ID < 80100 ) {
			$shipping_methods->setAccessible( true );
		}
		$original_methods = $shipping_methods->getValue( $shipping );

		try {
			$shipping->unregister_shipping_methods();

			$zone = new WC_Shipping_Zone();
			$zone->set_zone_name( 'Worldwide' );
			$zone->save();
			$flat_rate_id = $zone->add_shipping_method( 'flat_rate' );

			// Older WooCommerce versions use second-resolution shipping cache versions.
			delete_transient( 'wc_shipping_method_count' );
			delete_transient( 'wc_shipping_method_count_legacy' );
			$this->assertTrue(
				$this->system_under_test->filter_cart_needs_shipping_address( true ),
				'Should keep requiring a shipping address for a subscription with a shipping method'
			);

			$zone->delete_shipping_method( $flat_rate_id );
			delete_transient( 'wc_shipping_method_count' );
			delete_transient( 'wc_shipping_method_count_legacy' );

			$this->assertFalse(
				$this->system_under_test->filter_cart_needs_shipping_address( true ),
				'Should not require shipping address for subscription without shipping methods'
			);
		} finally {
			$shipping_methods->setValue( $shipping, $original_methods );
		}
	}

	public function test_get_express_checkout_params() {
		$this->mock_ece_button_helper
			->method( 'get_common_button_settings' )
			->willReturn(
				[
					'type'   => 'buy',
					'theme'  => 'white',
					'height' => '30',
					'radius' => '10',
				]
			);
		$this->mock_ece_button_helper
			->method( 'get_button_context' )
			->willReturn( 'product' );
		$this->mock_ece_button_helper
			->expects( $this->once() )
			->method( 'get_setup_future_usage' )
			->with( 'product' )
			->willReturn( 'off_session' );

		$params = $this->system_under_test->get_express_checkout_params();
		$this->assertArrayHasKey( 'store_name', $params );
		$this->assertEquals( get_bloginfo( 'name' ), $params['store_name'] );
		// The product page has no Store API cart to carry this, so it ships localized.
		$this->assertSame( 'off_session', $params['setup_future_usage'] );
	}

	public function test_get_express_checkout_params_remembers_wallet_availability_by_default() {
		$this->mock_ece_button_helper->method( 'get_common_button_settings' )->willReturn( [] );

		$params = $this->system_under_test->get_express_checkout_params();

		$this->assertTrue( $params['flags']['isWalletAvailabilityRemembered'] );
	}

	public function test_get_express_checkout_params_lets_the_store_turn_off_remembering_wallet_availability() {
		$this->mock_ece_button_helper->method( 'get_common_button_settings' )->willReturn( [] );
		add_filter( 'wcpay_express_checkout_remember_wallet_availability', '__return_false' );

		try {
			$params = $this->system_under_test->get_express_checkout_params();
		} finally {
			remove_filter( 'wcpay_express_checkout_remember_wallet_availability', '__return_false' );
		}

		$this->assertFalse( $params['flags']['isWalletAvailabilityRemembered'] );
	}

	public function test_payment_fields_js_config_on_cart_page_with_cart_disabled() {
		$this->mock_ece_button_helper
			->method( 'get_button_context' )
			->willReturn( 'cart' );

		$this->mock_wcpay_gateway
			->method( 'is_payment_request_enabled' )
			->willReturn( true );

		$this->mock_ece_button_helper
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'payment_request' )
			->willReturn( false );

		$this->mock_ece_button_helper
			->method( 'is_amazon_pay_enabled_by_merchant' )
			->willReturn( false );

		$config = $this->system_under_test->payment_fields_js_config( [] );

		$this->assertFalse( $config['isPaymentRequestEnabled'] );
	}

	public function test_payment_fields_js_config_on_checkout_page_with_checkout_enabled() {
		$this->mock_ece_button_helper
			->method( 'get_button_context' )
			->willReturn( 'checkout' );

		$this->mock_wcpay_gateway
			->method( 'is_payment_request_enabled' )
			->willReturn( true );

		$this->mock_ece_button_helper
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'checkout', 'payment_request' )
			->willReturn( true );

		$this->mock_ece_button_helper
			->method( 'is_amazon_pay_enabled_by_merchant' )
			->willReturn( false );

		$config = $this->system_under_test->payment_fields_js_config( [] );

		$this->assertTrue( $config['isPaymentRequestEnabled'] );
	}

	public function test_payment_fields_js_config_with_empty_context_defaults_to_enabled() {
		$this->mock_ece_button_helper
			->method( 'get_button_context' )
			->willReturn( '' );

		$this->mock_wcpay_gateway
			->method( 'is_payment_request_enabled' )
			->willReturn( true );

		$this->mock_ece_button_helper
			->method( 'is_amazon_pay_enabled_by_merchant' )
			->willReturn( true );

		$config = $this->system_under_test->payment_fields_js_config( [] );

		$this->assertTrue( $config['isPaymentRequestEnabled'] );
		$this->assertTrue( $config['isAmazonPayEnabled'] );
	}

	public function test_payment_fields_js_config_amazon_pay_on_cart_with_cart_disabled() {
		$this->mock_ece_button_helper
			->method( 'get_button_context' )
			->willReturn( 'cart' );

		$this->mock_wcpay_gateway
			->method( 'is_payment_request_enabled' )
			->willReturn( false );

		$this->mock_ece_button_helper
			->method( 'is_amazon_pay_enabled_by_merchant' )
			->willReturn( true );

		$this->mock_ece_button_helper
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'amazon_pay' )
			->willReturn( false );

		$config = $this->system_under_test->payment_fields_js_config( [] );

		$this->assertFalse( $config['isAmazonPayEnabled'] );
	}

	public function test_payment_fields_js_config_enables_amazon_pay_when_the_current_currency_rules_it_out() {
		$this->mock_ece_button_helper
			->method( 'get_button_context' )
			->willReturn( 'checkout' );

		$this->mock_ece_button_helper
			->method( 'is_amazon_pay_enabled_by_merchant' )
			->willReturn( true );

		$this->mock_ece_button_helper
			->method( 'can_use_amazon_pay' )
			->willReturn( false );

		$this->mock_ece_button_helper
			->method( 'is_express_checkout_method_enabled_at' )
			->willReturn( true );

		$config = $this->system_under_test->payment_fields_js_config( [] );

		$this->assertTrue( $config['isAmazonPayEnabled'] );
	}

	public function test_init_registers_hooks_when_only_amazon_pay_is_on_and_the_current_currency_rules_it_out() {
		$this->mock_wcpay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_wcpay_gateway->method( 'is_payment_request_enabled' )->willReturn( false );
		$this->mock_ece_button_helper->method( 'is_amazon_pay_enabled_by_merchant' )->willReturn( true );
		$this->mock_ece_button_helper->method( 'can_use_amazon_pay' )->willReturn( false );

		$this->system_under_test->init();

		$this->assertSame( 10, has_filter( 'wcpay_payment_fields_js_config', [ $this->system_under_test, 'payment_fields_js_config' ] ) );
		$this->assertSame( 10, has_action( 'wp_enqueue_scripts', [ $this->system_under_test, 'scripts' ] ) );
	}

	public function test_init_skips_hooks_when_no_express_checkout_method_is_on() {
		$this->mock_wcpay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_wcpay_gateway->method( 'is_payment_request_enabled' )->willReturn( false );
		$this->mock_ece_button_helper->method( 'is_amazon_pay_enabled_by_merchant' )->willReturn( false );

		$this->system_under_test->init();

		$this->assertFalse( has_filter( 'wcpay_payment_fields_js_config', [ $this->system_under_test, 'payment_fields_js_config' ] ) );
	}

	public function test_account_creation_is_possible_when_username_and_password_generation_are_disabled() {
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' );
		update_option( 'woocommerce_registration_generate_username', 'no' );
		update_option( 'woocommerce_registration_generate_password', 'no' );

		$this->assertTrue( $this->system_under_test->is_account_creation_possible() );
	}

	public function test_account_creation_is_not_possible_when_signup_from_checkout_is_disabled() {
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );

		$this->assertFalse( $this->system_under_test->is_account_creation_possible() );
	}
}
