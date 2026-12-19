<?php
/**
 * These tests make assertions against class WC_Payments_WooPay_Button_Handler.
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\WooPay\WooPay_Utilities;

require_once __DIR__ . '/helpers/trait-wcpay-checkout-endpoint-fixture.php';

/**
 * WC_Payments_WooPay_Button_Handler_Test class.
 */
class WC_Payments_WooPay_Button_Handler_Test extends WCPAY_UnitTestCase {
	use WCPay_Checkout_Endpoint_Fixture;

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
	private $gateway;

	/**
	 * WooPay_Utilities instance.
	 *
	 * @var WooPay_Utilities&MockObject
	 */
	private $mock_woopay_utilities;

	/**
	 * Express Checkout Helper instance.
	 *
	 * @var WC_Payments_Express_Checkout_Button_Helper&MockObject
	 */
	private $mock_express_checkout_helper;

	/**
	 * Sets up things all tests need.
	 */
	public function set_up() {
		parent::set_up();

		$gateway = WC_Payments::get_gateway();
		$this->preserve_gateway_settings( $gateway );
		$this->gateway            = clone $gateway;
		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );

		$this->mock_woopay_utilities = $this->getMockBuilder( WooPay_Utilities::class )
			->disableOriginalConstructor()
			->setMethods( [ 'is_country_available' ] )
			->getMock();

		$this->mock_express_checkout_helper = $this->getMockBuilder( WC_Payments_Express_Checkout_Button_Helper::class )
			->setConstructorArgs(
				[
					$this->gateway,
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
					$this->gateway,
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

		add_filter(
			'woocommerce_available_payment_gateways',
			function ( $gateways ) {
				$gateways[ WC_Payment_Gateway_WCPay::GATEWAY_ID ] = $this->gateway;
				return $gateways;
			}
		);
	}

	/**
	 * Leaves the checkout endpoint a test viewed.
	 */
	public function tear_down() {
		$this->tear_down_checkout_endpoint_fixture();

		parent::tear_down();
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

		$this->assertTrue( $this->with_shippable_cart( fn() => $this->mock_pr->should_show_woopay_button() ) );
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

		$this->assertFalse( $this->with_shippable_cart( fn() => $this->mock_pr->should_show_woopay_button() ) );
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
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->atLeastOnce() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->atLeastOnce() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'checkout', 'woopay' )
			->willReturn( true );

		$scripts = $this->with_shippable_cart(
			function () {
				$this->assertTrue( $this->mock_pr->should_show_woopay_button() );

				return $this->with_fresh_script_registries( [ $this->mock_pr, 'scripts' ] );
			}
		);

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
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

		$scripts = $this->with_shippable_cart( fn() => $this->load_woopay_scripts() );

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

		$scripts = $this->with_shippable_cart( fn() => $this->load_woopay_scripts() );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_COMMON_CONFIG', 'enqueued' ) );
	}

	public function test_scripts_register_the_save_user_stylesheet_without_loading_it_with_the_button() {
		$this->mock_pr->method( 'is_woopay_enabled' )->willReturn( true );
		$this->mock_woopay_utilities->method( 'is_country_available' )->willReturn( true );
		$this->mock_express_checkout_helper->method( 'is_cart' )->willReturn( true );
		$this->mock_express_checkout_helper
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart', 'woopay' )
			->willReturn( true );

		[ , $styles ] = $this->with_shippable_cart( fn() => $this->run_in_fresh_registries( [ $this->mock_pr, 'scripts' ] ) );

		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_scripts_register_the_button_but_do_not_load_it_on_the_order_received_page() {
		$this->use_empty_cart();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $handler, 'scripts' ] );

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertNotEmpty( $scripts->get_data( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'before' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_scripts_load_the_button_on_the_order_pay_page_with_an_empty_order_received_argument() {
		$this->use_empty_cart();
		// With both endpoints in the request the button still loads: the shortcode checkout gives order-pay priority and can show the payment form.
		$this->view_checkout_endpoint(
			[
				'order-pay'      => '7727',
				'order-received' => '',
			]
		);
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $handler, 'scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_scripts_load_the_button_on_the_checkout_page() {
		$this->use_empty_cart();
		$this->view_checkout_endpoint( [] );
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $handler, 'scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	/**
	 * @dataProvider provider_product_offer_render_order
	 */
	public function test_a_product_offer_on_the_order_received_page_loads_its_button( bool $offer_renders_before_scripts ) {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_express_checkout_display();

		$offer                = '';
		[ $scripts, $styles ] = $this->run_in_fresh_registries(
			function () use ( $handler, $product_id, $offer_renders_before_scripts, &$offer ) {
				if ( $offer_renders_before_scripts ) {
					$offer = do_shortcode( '[product_page id="' . $product_id . '"]' );
				}
				$handler->scripts();
				if ( ! $offer_renders_before_scripts ) {
					$offer = do_shortcode( '[product_page id="' . $product_id . '"]' );
				}
			}
		);

		$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $offer );
		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_receipt_offer_after_footer_scripts_prints_the_button_script_once() {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_express_checkout_display();

		$this->run_in_fresh_registries(
			function () use ( $handler, $product_id ) {
				// Keep the core footer printer. WooCommerce 7.6's Mini-Cart calls the deprecated WP_Scripts::print_inline_script().
				remove_all_actions( 'wp_print_footer_scripts' );
				add_action( 'wp_print_footer_scripts', '_wp_footer_scripts' );

				$handler->scripts();
				$footer = get_echo( 'wp_print_footer_scripts' );
				$offer  = do_shortcode( '[product_page id="' . $product_id . '"]' );

				$this->assertStringNotContainsString( 'woopay-express-button.js', $footer );
				$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $offer );
				$this->assertSame( 1, substr_count( $offer, 'woopay-express-button.js' ) );
				$this->assertStringContainsString( 'var wcpayConfig', $offer );
			}
		);
	}

	/**
	 * Whether the offer renders before scripts() runs.
	 *
	 * @return array
	 */
	public function provider_product_offer_render_order(): array {
		return [
			'offer in a thank-you hook or purchase note, after the head' => [ false ],
			'offer in a block theme template, before the head'           => [ true ],
		];
	}

	/**
	 * The WooPay button handler as WooPayments builds it, on a store with WooPay on: the real gateway, WooPay
	 * utilities, express checkout helper and account service, with the account in a seeded cache.
	 *
	 * @return WC_Payments_WooPay_Button_Handler
	 */
	private function make_woopay_button_handler(): WC_Payments_WooPay_Button_Handler {
		$account = $this->connect_test_mode_account();
		$gateway = WC_Payments::get_gateway();
		$this->turn_on_woopay( $gateway );

		$handler = new WC_Payments_WooPay_Button_Handler( $account, $gateway, new WooPay_Utilities(), new WC_Payments_Express_Checkout_Button_Helper( $gateway, $account ) );
		$handler->init();
		$this->assertTrue( $handler->is_woopay_enabled() );

		return $handler;
	}

	/**
	 * The express checkout buttons as WooPayments wires them on a store with WooPay on: the display handler hooks them
	 * under the add-to-cart form, with the real WooPay and express checkout handlers, helper and account service.
	 *
	 * @return WC_Payments_WooPay_Button_Handler The WooPay button handler the display handler initialized.
	 */
	private function make_express_checkout_display(): WC_Payments_WooPay_Button_Handler {
		$account = $this->connect_test_mode_account();
		$gateway = WC_Payments::get_gateway();
		$this->turn_on_woopay( $gateway );

		$helper  = new WC_Payments_Express_Checkout_Button_Helper( $gateway, $account );
		$woopay  = new WC_Payments_WooPay_Button_Handler( $account, $gateway, new WooPay_Utilities(), $helper );
		$ajax    = new WC_Payments_Express_Checkout_Ajax_Handler( $helper );
		$display = new WC_Payments_Express_Checkout_Button_Display_Handler( $gateway, $woopay, new WC_Payments_Express_Checkout_Button_Handler( $account, $gateway, $helper, $ajax ), $ajax, $helper );
		$display->init();
		$this->assertTrue( $woopay->is_woopay_enabled() );

		return $woopay;
	}

	/**
	 * Runs a shopper action with an ordinary paid cart without changing the caller's cart or session.
	 *
	 * @template T
	 * @param callable(): T $action The action to run with the physical product in the cart.
	 * @return T The action's result.
	 * @throws RuntimeException If WooCommerce cannot load the saved product.
	 */
	private function with_shippable_cart( callable $action ) {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_sku( '' );
		$product_id = $product->save();
		$product    = wc_get_product( $product_id );
		if ( ! $product ) {
			throw new RuntimeException( 'Cannot load the WooPay shopper product.' );
		}

		$price         = $product->get_price();
		$original_cart = WC()->cart;
		$cart          = clone $original_cart;
		$item_key      = $cart->generate_cart_id( $product_id );
		$cart->set_cart_contents(
			[
				$item_key => [
					'key'          => $item_key,
					'product_id'   => $product_id,
					'variation_id' => 0,
					'variation'    => [],
					'quantity'     => 1,
					'data'         => $product,
					'data_hash'    => wc_get_cart_item_data_hash( $product ),
				],
			]
		);
		$cart->set_totals();
		$cart->set_subtotal( $price );
		$cart->set_cart_contents_total( $price );
		$cart->set_total( $price );

		WC()->cart = $cart;
		try {
			return $action();
		} finally {
			WC()->cart = $original_cart;
		}
	}

	/**
	 * Loads the express button and lets WordPress run the cart's common-config hook.
	 *
	 * @return WP_Scripts The script registry for the simulated request.
	 */
	private function load_woopay_scripts(): WP_Scripts {
		return $this->with_fresh_script_registries(
			function () {
				WC_Payments::set_express_checkout_helper( $this->mock_express_checkout_helper );
				$this->mock_pr->scripts();
				WC_Payments::maybe_enqueue_woopay_common_config_script( true );
				wp_enqueue_scripts();
			}
		);
	}

	/**
	 * Observes only the assets enqueued by the supplied action, in fresh registries.
	 *
	 * @param callable(): void $enqueue The enqueue action to run.
	 * @return WP_Scripts The script registry for the simulated request.
	 */
	private function with_fresh_script_registries( callable $enqueue ): WP_Scripts {
		return $this->run_in_fresh_registries( $enqueue )[0];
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
			$this->assertSame( $is_supported, $this->with_shippable_cart( fn() => $this->mock_pr->should_show_woopay_button() ) );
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
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->atLeastOnce() )
			->method( 'is_country_available' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_checkout' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->atLeastOnce() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'checkout', 'woopay' )
			->willReturn( true );

		$deny_cart_items = static fn() => false;
		add_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', $deny_cart_items );

		try {
			$scripts = $this->with_shippable_cart(
				function () {
					$this->assertFalse( $this->mock_pr->should_show_woopay_button() );

					return $this->with_fresh_script_registries( [ $this->mock_pr, 'scripts' ] );
				}
			);
		} finally {
			remove_filter( 'wcpay_platform_checkout_button_are_cart_items_supported', $deny_cart_items );
		}

		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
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

		$this->mock_express_checkout_helper
			->method( 'is_product_purchasable' )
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
		$gateway_passes       = 0;
		$count_gateway_passes = static function ( $gateways ) use ( &$gateway_passes ) {
			++$gateway_passes;
			return $gateways;
		};
		add_filter( 'woocommerce_available_payment_gateways', $count_gateway_passes );

		$this->mock_pr
			->expects( $this->never() )
			->method( 'is_woopay_enabled' );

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
		$this->assertSame( 0, $gateway_passes );
	}

	public function test_should_show_woopay_button_builds_gateways_on_page_not_supported() {
		$gateway_builds       = 0;
		$count_gateway_builds = static function () use ( &$gateway_builds ) {
			++$gateway_builds;
			return []; // Keeps gateway constructors out of the throwaway registry.
		};
		add_filter( 'woocommerce_payment_gateways', $count_gateway_builds, PHP_INT_MAX );

		$registry = new ReflectionProperty( WC_Payment_Gateways::class, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$registry->setAccessible( true );
		}
		$original_registry = $registry->getValue();
		try {
			$registry->setValue( null, null );
			$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
		} finally {
			$registry->setValue( null, $original_registry );
			remove_filter( 'woocommerce_payment_gateways', $count_gateway_builds, PHP_INT_MAX );
		}

		$this->assertSame( 1, $gateway_builds );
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
		$remove_woopay_gateway = static function ( $gateways ) {
			unset( $gateways[ WC_Payment_Gateway_WCPay::GATEWAY_ID ] );
			return $gateways;
		};
		add_filter( 'woocommerce_available_payment_gateways', $remove_woopay_gateway, 20 );

		// On a supported page, the gateways are checked before the WooPay enabled filter runs.
		$this->mock_pr
			->expects( $this->never() )
			->method( 'is_woopay_enabled' );

		$this->mock_woopay_utilities
			->expects( $this->never() )
			->method( 'is_country_available' );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
	}

	public function test_should_show_woopay_button_woopay_not_enabled() {
		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( false );

		$this->mock_woopay_utilities
			->expects( $this->never() )
			->method( 'is_country_available' );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( true );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_express_checkout_method_enabled_at' )
			->with( 'cart' );

		$this->assertFalse( $this->mock_pr->should_show_woopay_button() );
	}

	public function test_get_button_settings() {
		// Omit button values so WooCommerce resolves the real form-field defaults.
		$this->gateway->settings = [ WC_Payment_Gateway_WCPay::METHOD_ENABLED_KEY => 'yes' ];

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

	/**
	 * @testWith [true, "1"]
	 *           [false, ""]
	 */
	public function test_display_woopay_button_html_renders_div_placeholder( bool $is_product, string $expected_flag ) {
		$mock_handler = $this->getMockBuilder( WC_Payments_WooPay_Button_Handler::class )
			->setConstructorArgs(
				[
					$this->mock_wcpay_account,
					$this->gateway,
					$this->mock_woopay_utilities,
					$this->mock_express_checkout_helper,
				]
			)
			->setMethods( [ 'should_show_woopay_button' ] )
			->getMock();

		$mock_handler->method( 'should_show_woopay_button' )->willReturn( true );

		$this->mock_express_checkout_helper
			->method( 'is_product' )
			->willReturn( $is_product );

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
		$this->assertStringContainsString( 'data-product_page="' . $expected_flag . '"', $output );
	}
}
