<?php
/**
 * These tests make assertions against class WC_Payments_WooPay_Button_Handler.
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\Session_Rate_Limiter;
use WCPay\WooPay\WooPay_Utilities;

/**
 * WC_Payments_WooPay_Button_Handler_Test class.
 */
class WC_Payments_WooPay_Button_Handler_Test extends WCPAY_UnitTestCase {
	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client
	 */
	private $mock_api_client;

	/**
	 * Payment request mock instance.
	 *
	 * @var WC_Payments_WooPay_Button_Handler&MockObject
	 */
	private $mock_pr;

	/**
	 * WC_Payments_Account instance.
	 *
	 * @var WC_Payments_Account
	 */
	private $mock_wcpay_account;

	/**
	 * Used to get the settings.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $mock_wcpay_gateway;

	/**
	 * WooPay_Utilities instance.
	 *
	 * @var WooPay_Utilities&MockObject
	 */
	private $mock_woopay_utilities;

	/**
	 * Express Checkout Helper instance.
	 *
	 * @var WC_Payments_Express_Checkout_Button_Helper
	 */
	private $mock_express_checkout_helper;

	/**
	 * Sets up things all tests need.
	 */
	public function set_up() {
		parent::set_up();

		// Clean up orphaned product meta lookup entries from previous tests.
		// WooCommerce's product deletion doesn't always clean up the lookup table properly in test environments,
		// which can cause duplicate primary key errors when product IDs get reused.
		global $wpdb;
		$wpdb->query( "DELETE FROM {$wpdb->prefix}wc_product_meta_lookup WHERE product_id NOT IN (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product')" );

		$this->mock_api_client = $this->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->setMethods(
				[
					'get_account_data',
					'is_server_connected',
					'capture_intention',
					'cancel_intention',
					'get_intent',
					'create_and_confirm_setup_intent',
					'get_payment_method',
				]
			)
			->getMock();
		$this->mock_api_client->expects( $this->any() )->method( 'is_server_connected' )->willReturn( true );
		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );

		$this->mock_wcpay_gateway = $this->make_wcpay_gateway();

		$this->mock_woopay_utilities = $this->getMockBuilder( WooPay_Utilities::class )
			->disableOriginalConstructor()
			->setMethods( [ 'is_country_available' ] )
			->getMock();

		$this->mock_express_checkout_helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs(
				[
					$this->mock_wcpay_gateway,
					$this->mock_wcpay_account,
				]
			)
			->setMethods(
				[
					'is_cart',
					'is_checkout',
					'is_product',
					'is_express_checkout_method_enabled_at',
					'is_product_purchasable',
					'is_pay_for_order_page',
					'is_pay_for_order_supported_by_woopay',
				]
			)
			->getMock();

		$this->mock_pr = $this->getMockBuilder( WC_Payments_WooPay_Button_Handler::class )
			->setConstructorArgs(
				[
					$this->mock_wcpay_account,
					$this->mock_wcpay_gateway,
					$this->mock_woopay_utilities,
					$this->mock_express_checkout_helper,
				]
			)
			->setMethods(
				[
					'is_woopay_enabled',
				]
			)
			->getMock();

		$simple_product = WC_Helper_Product::create_simple_product();

		WC()->session->init();
		WC()->cart->add_to_cart( $simple_product->get_id(), 1 );
		WC()->cart->calculate_totals();

		add_filter(
			'woocommerce_available_payment_gateways',
			function () {
				return [ 'woocommerce_payments' => $this->mock_wcpay_gateway ];
			}
		);
	}

	public function tear_down() {
		WC()->cart->empty_cart();
		WC()->session->cleanup_sessions();

		remove_all_filters( 'woocommerce_available_payment_gateways' );

		parent::tear_down();
	}

	/**
	 * @return WC_Payment_Gateway_WCPay
	 */
	private function make_wcpay_gateway() {
		$mock_customer_service         = $this->createMock( WC_Payments_Customer_Service::class );
		$mock_token_service            = $this->createMock( WC_Payments_Token_Service::class );
		$mock_action_scheduler_service = $this->createMock( WC_Payments_Action_Scheduler_Service::class );
		$mock_rate_limiter             = $this->createMock( Session_Rate_Limiter::class );
		$mock_order_service            = $this->createMock( WC_Payments_Order_Service::class );
		$mock_dpps                     = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$mock_payment_method           = $this->createMock( UPE_Payment_Method::class );
		$mock_payment_method->method( 'get_id' )->willReturn( CardDefinition::get_id() );

		return new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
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

	public function test_should_show_woopay_button_all_good_at_cart() {
		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_cart' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'woopay' )
			->willReturn( true );

		$this->assertTrue( $this->mock_pr->should_show_woopay_button() );
	}

	public function test_should_show_woopay_button_not_available_at_cart() {
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_cart' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'woopay' )
			->willReturn( false );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
	}

	/**
	 * @dataProvider provider_cart_and_checkout_pages
	 */
	public function test_should_not_show_woopay_button_without_cart( string $page ) {
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_cart' )
			->willReturn( 'cart' === $page );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( 'checkout' === $page );

		$this->mock_express_checkout_helper
			->method( 'is_express_checkout_method_enabled_at' )
			->willReturn( true );

		// REST requests, such as the block editor loading the page, have no cart.
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
		} finally {
			WC()->cart = $cart;
		}
	}

	public function provider_cart_and_checkout_pages(): array {
		return [
			'cart page'     => [ 'cart' ],
			'checkout page' => [ 'checkout' ],
		];
	}

	public function test_should_show_woopay_button_all_good_at_checkout() {
		add_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', '__return_true' );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'checkout', 'woopay' )
			->willReturn( true );

		$this->assertTrue( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', '__return_true' );
	}

	public function test_should_only_load_common_config_script() {
		$this->mock_pr->method( 'is_woopay_enabled' )->willReturn( true );
		$this->mock_woopay_utilities->method( 'is_country_available' )->willReturn( true );

		// Ensure we are on the cart page.
		$this->mock_express_checkout_helper
			->method( 'is_cart' )
			->willReturn( true );
		// Ensure the express button is not available in the cart page.
		$this->mock_express_checkout_helper
			->expects( $this->any() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'woopay' )
			->willReturn( false );

		$scripts = $this->load_woopay_scripts();

		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_COMMON_CONFIG', 'enqueued' ) );
	}

	public function test_should_not_load_common_config_script() {
		// Ensure WooPay is enabled.
		$this->mock_pr
			->expects( $this->any() )
			->method( 'is_woopay_enabled' )
			->willReturn( true );
		// Ensure WooPay is available in the given country.
		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );
		// Ensure we are on the cart page.
		$this->mock_express_checkout_helper
			->expects( $this->any() )
			->method( 'is_cart' )
			->willReturn( true );
		// Ensure the express button is available in the cart page.
		$this->mock_express_checkout_helper
			->expects( $this->any() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'woopay' )
			->willReturn( true );

		$scripts = $this->load_woopay_scripts();

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_COMMON_CONFIG', 'enqueued' ) );
	}

	/**
	 * Runs the enqueue hooks with fresh registries so each case observes its own assets.
	 *
	 * @return WP_Scripts The script registry for the simulated request.
	 */
	private function load_woopay_scripts(): WP_Scripts {
		$registry_names      = [
			'wp_scripts',
			'wp_styles',
			'wp_script_modules',
			'wp_interactivity',
		];
		$previous_registries = array_intersect_key( $GLOBALS, array_flip( $registry_names ) );

		try {
			foreach ( $registry_names as $name ) {
				unset( $GLOBALS[ $name ] );
			}

			// WordPress can register default modules and their navigation support while initializing scripts.
			wp_scripts();
			wp_styles();

			WC_Payments::set_express_checkout_helper( $this->mock_express_checkout_helper );
			$this->mock_pr->scripts();
			WC_Payments::maybe_enqueue_woopay_common_config_script( true );
			wp_enqueue_scripts();

			return wp_scripts();
		} finally {
			foreach ( $registry_names as $name ) {
				if ( array_key_exists( $name, $previous_registries ) ) {
					$GLOBALS[ $name ] = $previous_registries[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	/**
	 * @dataProvider provider_pay_for_order_support
	 */
	public function test_should_show_woopay_button_on_pay_for_order_depends_on_the_order( bool $is_supported ) {
		add_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', '__return_true' );
		$this->mock_pr->method( 'is_woopay_enabled' )->willReturn( true );
		$this->mock_woopay_utilities->method( 'is_country_available' )->willReturn( true );
		$this->mock_express_checkout_helper->method( 'is_checkout' )->willReturn( true );
		$this->mock_express_checkout_helper->method( 'is_express_checkout_method_enabled_at' )->willReturn( true );
		$this->mock_express_checkout_helper->method( 'is_pay_for_order_page' )->willReturn( true );
		$this->mock_express_checkout_helper->method( 'is_pay_for_order_supported_by_woopay' )->willReturn( $is_supported );

		try {
			$this->assertSame( $is_supported, $this->mock_pr->should_show_woopay_button() );
		} finally {
			remove_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', '__return_true' );
		}
	}

	public function provider_pay_for_order_support(): array {
		return [
			'order the Store API accepts' => [ true ],
			'order the Store API rejects' => [ false ],
		];
	}

	public function test_should_show_woopay_button_unsupported_product_at_checkout() {
		add_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', '__return_false' );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'checkout', 'woopay' )
			->willReturn( true );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', '__return_false' );
	}

	public function test_should_show_woopay_button_all_good_at_product() {
		add_filter( 'wcpay_woopay_button_is_product_supported', '__return_true' );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'product', 'woopay' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product_purchasable' )
			->willReturn( true );

		$this->assertTrue( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'wcpay_woopay_button_is_product_supported', '__return_true' );
	}

	public function test_should_show_woopay_button_unsupported_product_at_product() {
		add_filter( 'wcpay_woopay_button_is_product_supported', '__return_false' );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'product', 'woopay' )
			->willReturn( true );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'wcpay_woopay_button_is_product_supported', '__return_false' );
	}

	public function test_should_show_woopay_button_not_available_at_product() {
		add_filter( 'wcpay_woopay_button_is_product_supported', '__return_true' );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'product', 'woopay' )
			->willReturn( false );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'wcpay_woopay_button_is_product_supported', '__return_true' );
	}

	public function test_should_show_woopay_button_page_not_supported() {
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->never() )
			->method( 'is_country_available' );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( false );

		$this->mock_express_checkout_helper
			->method( 'is_cart' )
			->willReturn( false );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( false );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_express_checkout_method_enabled_at' );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
	}

	public function test_should_show_woopay_button_country_not_supported() {
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( false );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_cart' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_express_checkout_method_enabled_at' );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
	}

	public function test_should_show_woopay_button_unavailable_wcpay() {
		add_filter( 'woocommerce_available_payment_gateways', '__return_empty_array' );

		$this->mock_woopay_utilities
			->expects( $this->never() )
			->method( 'is_country_available' );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_product' );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'woocommerce_available_payment_gateways', '__return_empty_array' );
	}

	public function test_should_show_woopay_button_woopay_not_enabled() {
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( false );

		$this->mock_woopay_utilities
			->expects( $this->never() )
			->method( 'is_country_available' );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_cart' );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart' );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
	}

	public function test_get_button_settings() {
		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->assertEquals(
			[
				'type'    => 'default',
				'theme'   => 'dark',
				'height'  => '48',
				'size'    => 'medium',
				'context' => 'product',
				'radius'  => '',
			],
			$this->mock_pr->get_button_settings()
		);
	}

	public function test_should_not_show_woopay_button_when_product_not_purchasable() {
		add_filter( 'wcpay_woopay_button_is_product_supported', '__return_true' );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->once() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->once() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'product', 'woopay' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product_purchasable' )
			->willReturn( false );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );

		remove_filter( 'wcpay_woopay_button_is_product_supported', '__return_true' );
	}

	public function test_display_woopay_button_html_renders_div_placeholder() {
		$mock_handler = $this->getMockBuilder( WC_Payments_WooPay_Button_Handler::class )
			->setConstructorArgs(
				[
					$this->mock_wcpay_account,
					$this->mock_wcpay_gateway,
					$this->mock_woopay_utilities,
					$this->mock_express_checkout_helper,
				]
			)
			->setMethods( [ 'should_show_woopay_button' ] )
			->getMock();

		$mock_handler->method( 'should_show_woopay_button' )->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		ob_start();
		$mock_handler->display_woopay_button_html();
		$output = ob_get_clean();

		// The placeholder must be a <div> — never a <button> — to avoid triggering
		// has_form_elements() in the Add to Cart + Options block, which would force
		// legacy form mode and break the mini-cart drawer.
		$this->assertStringNotContainsString( '<button', $output );
		$this->assertStringNotContainsString( 'disabled', $output );
		$this->assertStringContainsString( 'woopay-express-button', $output );
		$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $output );
	}
}
