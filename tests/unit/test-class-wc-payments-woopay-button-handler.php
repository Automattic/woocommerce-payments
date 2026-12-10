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

	public function test_scripts_register_the_button_but_do_not_load_it_on_the_order_received_page() {
		$this->use_empty_cart();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_scripts( $handler );

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertNotEmpty( $scripts->get_data( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'before' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_scripts_load_the_button_on_the_order_pay_page() {
		$this->use_empty_cart();
		$this->view_checkout_endpoint( [ 'order-pay' => '7727' ] );
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_scripts( $handler );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_scripts_load_the_button_on_the_order_pay_page_with_an_empty_order_received_argument() {
		$this->use_empty_cart();
		// WooCommerce renders the payment form when both endpoints are in the request.
		$this->view_checkout_endpoint(
			[
				'order-pay'      => '7727',
				'order-received' => '',
			]
		);
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_scripts( $handler );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_scripts_load_the_button_for_a_product_shortcode_on_the_order_received_page() {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ], '[product_page id="' . $product_id . '"]' . self::checkout_block_content() );
		$handler = $this->make_woopay_button_handler();

		[ $scripts, $styles ] = $this->run_scripts( $handler );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_a_product_offer_rendered_on_the_order_received_page_loads_its_button() {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_express_checkout_display();
		// A thank-you add-on offering a product, as upsell plugins do. It renders after the scripts were enqueued.
		remove_all_actions( 'woocommerce_thankyou' );
		add_action(
			'woocommerce_thankyou',
			static function () use ( $product_id ) {
				echo do_shortcode( '[product_page id="' . $product_id . '"]' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
		);

		$loaded_before_offer = null;
		$offer               = '';
		$styles              = null;
		$scripts             = $this->with_fresh_script_registries(
			function () use ( $handler, &$loaded_before_offer, &$offer, &$styles ) {
				$handler->scripts();
				$loaded_before_offer = wp_script_is( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' );
				ob_start();
				/** This action is documented in woocommerce/templates/checkout/thankyou.php */
				do_action( 'woocommerce_thankyou', 7725 );
				$offer  = ob_get_clean();
				$styles = wp_styles();
			}
		);

		$this->assertFalse( $loaded_before_offer );
		$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $offer );
		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_a_product_offer_on_the_order_received_page_loads_the_button_style_when_another_plugin_queued_the_script() {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_express_checkout_display();
		// An integration that queues the button script on its own, without the style.
		remove_all_actions( 'wp_enqueue_scripts' );
		add_action( 'wp_enqueue_scripts', [ $handler, 'scripts' ] );
		add_action(
			'wp_enqueue_scripts',
			static function () {
				wp_enqueue_script( 'WCPAY_WOOPAY_EXPRESS_BUTTON' );
			},
			99
		);

		$offer   = '';
		$styles  = null;
		$scripts = $this->with_fresh_script_registries(
			function () use ( $product_id, &$offer, &$styles ) {
				/** This action is documented in wp-includes/script-loader.php */
				do_action( 'wp_enqueue_scripts' );
				$offer  = do_shortcode( '[product_page id="' . $product_id . '"]' );
				$styles = wp_styles();
			}
		);

		$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $offer );
		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_a_product_offer_a_block_theme_renders_before_the_scripts_loads_its_button() {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_express_checkout_display();

		$offer   = '';
		$styles  = null;
		$scripts = $this->with_fresh_script_registries(
			function () use ( $handler, $product_id, &$offer, &$styles ) {
				// A block theme renders the template, and the thank-you offer in it, before the head enqueues scripts.
				$offer = do_shortcode( '[product_page id="' . $product_id . '"]' );
				$handler->scripts();
				$styles = wp_styles();
			}
		);

		$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $offer );
		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_an_extension_dequeue_of_the_button_survives_the_product_form_rendering() {
		$this->use_empty_cart();
		$product_id = $this->create_offer_product();
		$this->go_to( get_permalink( $product_id ) );
		$handler = $this->make_express_checkout_display();
		// An extension that turns the WooPay button off on its own terms, after WooPayments loaded it.
		remove_all_actions( 'wp_enqueue_scripts' );
		add_action( 'wp_enqueue_scripts', [ $handler, 'scripts' ] );
		add_action(
			'wp_enqueue_scripts',
			static function () {
				wp_dequeue_script( 'WCPAY_WOOPAY_EXPRESS_BUTTON' );
				wp_dequeue_style( 'WCPAY_WOOPAY' );
			},
			99
		);

		$loaded_before_dequeue = null;
		add_action(
			'wp_enqueue_scripts',
			static function () use ( &$loaded_before_dequeue ) {
				$loaded_before_dequeue = wp_script_is( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' );
			},
			98
		);

		$form    = '';
		$styles  = null;
		$scripts = $this->with_fresh_script_registries(
			function () use ( $product_id, &$form, &$styles ) {
				/** This action is documented in wp-includes/script-loader.php */
				do_action( 'wp_enqueue_scripts' );
				$form   = do_shortcode( '[product_page id="' . $product_id . '"]' );
				$styles = wp_styles();
			}
		);

		$this->assertTrue( $loaded_before_dequeue );
		$this->assertStringContainsString( '<div id="wcpay-woopay-button"', $form );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_common_config_request_on_the_order_received_page_prints_the_config_without_the_button() {
		$this->use_empty_cart();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );
		$handler = $this->make_woopay_button_handler();

		$printed = '';
		$scripts = $this->with_fresh_script_registries(
			function () use ( $handler, &$printed ) {
				$handler->scripts();
				WC_Payments::enqueue_woopay_common_config_script();
				ob_start();
				wp_print_scripts();
				$printed = ob_get_clean();
			}
		);

		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY_EXPRESS_BUTTON', 'enqueued' ) );
		$this->assertSame( 1, substr_count( $printed, 'var wcpayConfig = wcpayConfig || JSON.parse' ) );
		$this->assertStringNotContainsString( 'id="WCPAY_WOOPAY_EXPRESS_BUTTON-js"', $printed );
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
	 * Runs the handler's `scripts()` in fresh registries.
	 *
	 * @param WC_Payments_WooPay_Button_Handler $handler Handler.
	 * @return array{0: WP_Scripts, 1: WP_Styles}
	 */
	private function run_scripts( $handler ) {
		$styles  = null;
		$scripts = $this->with_fresh_script_registries(
			function () use ( $handler, &$styles ) {
				$handler->scripts();
				$styles = wp_styles();
			}
		);

		return [ $scripts, $styles ];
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

			$enqueue();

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
		$remove_woopay_gateway = static function ( $gateways ) {
			unset( $gateways[ WC_Payment_Gateway_WCPay::GATEWAY_ID ] );
			return $gateways;
		};
		add_filter( 'woocommerce_available_payment_gateways', $remove_woopay_gateway, 20 );

		$this->mock_pr
			->method( 'is_woopay_enabled' )
			->willReturn( true );

		$this->mock_woopay_utilities
			->expects( $this->never() )
			->method( 'is_country_available' );

		$this->mock_express_checkout_helper
			->expects( $this->never() )
			->method( 'is_product' );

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
			->expects( $this->never() )
			->method( 'is_cart' );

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

	public function test_display_woopay_button_html_renders_div_placeholder() {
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
