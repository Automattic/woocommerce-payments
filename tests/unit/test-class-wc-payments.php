<?php
/**
 * Class WC_Payments_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\WooPay\WooPay_Session;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Payment_Method;

/**
 * WC_Payments unit tests.
 */
class WC_Payments_Test extends WCPAY_UnitTestCase {

	const EXPECTED_WOOPAY_HOOKS = [
		'wc_ajax_wcpay_init_woopay'        => [ WooPay_Session::class, 'ajax_init_woopay' ],
		'wc_ajax_wcpay_get_woopay_session' => [ WooPay_Session::class, 'ajax_get_woopay_session' ],
	];

	public function set_up() {
		$option_keys = [ 'woocommerce_woocommerce_payments_version' ];
		foreach ( WC_Payments::get_payment_gateway_map() as $gateway ) {
			$option_keys[] = $gateway->get_option_key();
		}
		$this->capture_option_cache( ...$option_keys );
		parent::set_up();

		// Mock the main class's cache service.
		$this->_cache        = WC_Payments::get_database_cache();
		$this->_card_gateway = WC_Payments::get_gateway();
		$this->mock_cache    = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );
	}

	public function tear_down() {
		// Restore the cache service in the main class.
		WC_Payments::set_database_cache( $this->_cache );
		WC_Payments::set_gateway( $this->_card_gateway );
		WC_Payments::mode()->live();
		parent::tear_down();
	}

	public function test_it_runs_upgrade_routines_during_init_at_priority_10() {
		$install_actions_priority = has_action(
			'init',
			[ WC_Payments::class, 'install_actions' ]
		);

		$this->assertEquals( 10, $install_actions_priority );
	}

	public function test_it_inits_subscriptions_core_before_woocommerce_loaded_is_fired() {
		$init_priority               = has_action( 'plugins_loaded', 'wcpay_init_subscriptions_core' );
		$woocommerce_loaded_priority = has_action( 'plugins_loaded', [ WC(), 'on_plugins_loaded' ] );

		$this->assertIsInt( $init_priority );
		$this->assertLessThan( $woocommerce_loaded_priority, $init_priority );
	}

	public function test_it_inits_subscriptions_core_again_after_woocommerce_loaded_is_fired() {
		// A `wcpay_is_wcpay_subscriptions_enabled` callback added on `woocommerce_loaded` can only be read by a later call.
		$early_priority = has_action( 'plugins_loaded', 'wcpay_init_subscriptions_core' );
		remove_action( 'plugins_loaded', 'wcpay_init_subscriptions_core', $early_priority );
		try {
			$late_priority = has_action( 'plugins_loaded', 'wcpay_init_subscriptions_core' );
		} finally {
			add_action( 'plugins_loaded', 'wcpay_init_subscriptions_core', $early_priority );
		}
		$woocommerce_loaded_priority = has_action( 'plugins_loaded', [ WC(), 'on_plugins_loaded' ] );

		$this->assertIsInt( $late_priority );
		$this->assertGreaterThan( $woocommerce_loaded_priority, $late_priority );
	}

	public function test_it_does_not_clean_up_deprecated_notes_on_admin_init() {
		$this->assertFalse( has_action( 'admin_init', [ WC_Payments::class, 'remove_deprecated_notes' ] ) );
	}

	public function test_it_calls_upgrade_hook_during_upgrade() {
		$gateways = WC_Payments::get_payment_gateway_map();
		$this->restore_captured_option_cache_on_tear_down();
		$this->preserve_gateway_settings( ...array_values( $gateways ) );

		$selected_gateway   = $gateways[ Payment_Method::BANCONTACT ];
		$unselected_gateway = $gateways[ Payment_Method::EPS ];
		foreach ( [ $selected_gateway, $unselected_gateway ] as $gateway ) {
			$gateway->disable();
			$gateway->update_option( 'upe_enabled_payment_method_ids', [] );
		}

		$card_gateway = $gateways[ Payment_Method::CARD ];
		$card_gateway->update_option( 'manual_capture', 'no' );
		$card_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::BANCONTACT ] );
		update_option( 'woocommerce_woocommerce_payments_version', '1.0.0' );

		$upgrade_run_count = did_action( 'woocommerce_woocommerce_payments_updated' );
		WC_Payments::install_actions();

		$selected_settings   = get_option( $selected_gateway->get_option_key(), [] );
		$unselected_settings = get_option( $unselected_gateway->get_option_key(), [] );
		$this->assertSame( 1, did_action( 'woocommerce_woocommerce_payments_updated' ) - $upgrade_run_count );
		$this->assertSame( 'yes', $selected_settings['enabled'] ?? null );
		$this->assertSame( 'no', $unselected_settings['enabled'] ?? null );
		$this->assertSame( [ 'card', 'bancontact' ], $selected_settings['upe_enabled_payment_method_ids'] ?? null );
		$this->assertSame( [ 'card', 'bancontact' ], $unselected_settings['upe_enabled_payment_method_ids'] ?? null );
	}

	public function test_upgrades_follow_the_code_version_and_not_the_reported_one() {
		$this->restore_captured_option_cache_on_tear_down();
		$headers = new ReflectionProperty( WC_Payments::class, 'plugin_headers' );
		$headers->setAccessible( true );
		$original_headers = WC_Payments::get_plugin_headers();
		$headers->setValue( null, array_merge( $original_headers, [ 'Version' => '99.0.0-beta.1' ] ) );
		update_option( 'woocommerce_woocommerce_payments_version', '98.0.0' );

		try {
			WC_Payments::install_actions();
		} finally {
			$headers->setValue( null, $original_headers );
		}

		$this->assertSame( '99.0.0-beta.1', get_option( 'woocommerce_woocommerce_payments_version' ) );
	}

	public function test_a_second_start_adds_no_hooks() {
		global $wp_filter;
		$callback_count = count( $wp_filter['init']->callbacks, COUNT_RECURSIVE );

		WC_Payments::init();

		$this->assertSame( $callback_count, count( $wp_filter['init']->callbacks, COUNT_RECURSIVE ) );
	}

	/**
	 * @dataProvider cart_block_bnpl_capability_statuses
	 *
	 * @param string $status Capability status.
	 * @param bool   $should_enqueue Whether BNPL messaging should load.
	 */
	public function test_cart_block_only_enqueues_bnpl_script_for_active_method( $status, $should_enqueue ) {
		$previous_post   = $GLOBALS['post'] ?? null;
		$GLOBALS['post'] = get_post(
			self::factory()->post->create( [ 'post_content' => '<!-- wp:woocommerce/cart /-->' ] )
		);

		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'is_enabled' )->willReturn( true );
		$gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn( [ Payment_Method::AFTERPAY ] );
		$gateway->method( 'get_upe_enabled_payment_method_statuses' )->willReturn(
			[ 'afterpay_clearpay_payments' => [ 'status' => $status ] ]
		);
		$gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[ Payment_Method::AFTERPAY => 'afterpay_clearpay_payments' ]
		);
		WC_Payments::set_gateway( $gateway );

		try {
			WC_Payments::enqueue_cart_scripts();

			$this->assertTrue( wp_script_is( 'WCPAY_CART', 'enqueued' ) );
			$this->assertTrue( wp_script_is( 'WCPAY_BNPL_CART_BLOCK', 'registered' ) );
			$this->assertStringEndsWith( '/dist/bnpl-cart-block.js', wp_scripts()->registered['WCPAY_BNPL_CART_BLOCK']->src );
			$this->assertSame( $should_enqueue, wp_script_is( 'WCPAY_BNPL_CART_BLOCK', 'enqueued' ) );
			$this->assertTrue( wp_style_is( 'WCPAY_CART_BLOCK', 'enqueued' ) );
			$this->assertStringEndsWith( '/dist/cart-block.css', wp_styles()->registered['WCPAY_CART_BLOCK']->src );
		} finally {
			$GLOBALS['post'] = $previous_post;
			wp_dequeue_script( 'WCPAY_CART' );
			wp_deregister_script( 'WCPAY_CART' );
			wp_dequeue_script( 'WCPAY_BNPL_CART_BLOCK' );
			wp_deregister_script( 'WCPAY_BNPL_CART_BLOCK' );
			wp_dequeue_style( 'WCPAY_CART_BLOCK' );
			wp_deregister_style( 'WCPAY_CART_BLOCK' );
		}
	}

	public function cart_block_bnpl_capability_statuses() {
		return [
			'approved' => [ 'active', true ],
			'rejected' => [ 'rejected', false ],
		];
	}

	/**
	 * @dataProvider bnpl_availability_prices
	 *
	 * @param int  $price_in_cents Cart total sent by the product page.
	 * @param bool $expected_is_available Expected AJAX response flag.
	 */
	public function test_bnpl_availability_ignores_rejected_methods( $price_in_cents, $expected_is_available ) {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn( [ Payment_Method::AFFIRM, Payment_Method::AFTERPAY ] );
		$gateway->method( 'get_upe_enabled_payment_method_statuses' )->willReturn(
			[
				'affirm_payments'            => [ 'status' => 'active' ],
				'afterpay_clearpay_payments' => [ 'status' => 'rejected' ],
			]
		);
		$gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[
				Payment_Method::AFFIRM   => 'affirm_payments',
				Payment_Method::AFTERPAY => 'afterpay_clearpay_payments',
			]
		);
		WC_Payments::set_gateway( $gateway );

		$_POST                = [
			'price'    => $price_in_cents,
			'currency' => Currency_Code::UNITED_STATES_DOLLAR,
			'country'  => Country_Code::UNITED_STATES,
		];
		$_REQUEST['security'] = wp_create_nonce( 'wcpay-is-bnpl-available' );

		// wp_send_json_*() only goes through wp_die(), which can be intercepted, on AJAX requests.
		$die_handler = function () {
			return function () {
				throw new WPDieException();
			};
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		ob_start();
		try {
			WC_Payments::ajax_check_bnpl_availability();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$response = json_decode( ob_get_clean(), true );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
			unset( $_REQUEST['security'] );
			$_POST = [];
		}

		$this->assertTrue( $response['success'] );
		$this->assertSame( $expected_is_available, $response['data']['is_available'] );
	}

	public function bnpl_availability_prices() {
		return [
			'below the active method minimum' => [ 2000, false ],
			'within the active method limits' => [ 5000, true ],
		];
	}

	public function test_it_registers_woopay_hooks_if_feature_flag_is_enabled_but_not_in_dev_mode() {
		$this->set_woopay_enabled( true );

		foreach ( self::EXPECTED_WOOPAY_HOOKS as $hook => $callback ) {
			$this->assertEquals( 10, has_filter( $hook, $callback ) );
		}
	}

	public function test_it_does_not_register_woopay_hooks_if_feature_flag_is_disabled() {
		$this->set_woopay_enabled( false );

		foreach ( self::EXPECTED_WOOPAY_HOOKS as $hook => $callback ) {
			$this->assertEquals( false, has_filter( $hook, $callback ) );
		}
	}

	public function test_maybe_display_express_checkout_buttons_bails_during_cron_requests() {
		$this->mock_cache->expects( $this->never() )->method( 'get' );

		add_filter( 'wp_doing_cron', '__return_true' );
		WC_Payments::maybe_display_express_checkout_buttons();
		remove_filter( 'wp_doing_cron', '__return_true' );
	}

	public function test_maybe_display_express_checkout_buttons_checks_account_on_regular_requests() {
		$this->mock_cache->expects( $this->once() )
			->method( 'get' )
			->with( 'wcpay_account_data', true )
			->willReturn( null );

		WC_Payments::maybe_display_express_checkout_buttons();
	}

	public function test_it_skips_stripe_link_gateway_registration() {
		$all_gateways_before_registration = count( WC_Payments::get_payment_method_map() );
		$card_gateway_mock                = $this->createMock( WC_Payment_Gateway_WCPay::class );

		$card_gateway_mock
			->expects( $this->once() )
			->method( 'get_stripe_id' )
			->willReturn( 'card' );
		WC_Payments::set_gateway( $card_gateway_mock );

		$registered_gateways = WC_Payments::register_gateway( [] );

		$this->assertCount( $all_gateways_before_registration - 1, $registered_gateways );
		$this->assertInstanceOf( WC_Payment_Gateway_WCPay::class, $registered_gateways[0] );
		$this->assertEquals( $registered_gateways[0]->get_stripe_id(), 'card' );
	}

	public function test_fit_card_brand_icon_for_printable_order_receipt_updates_wcpay_receipt_css() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$result = WC_Payments::fit_card_brand_icon_for_printable_order_receipt( '.card-icon { width: 2rem; }', $order );

		$this->assertStringContainsString( 'background-position: center', $result );
		$this->assertStringContainsString( 'background-size: contain', $result );
	}

	public function test_fit_card_brand_icon_for_printable_order_receipt_leaves_non_wcpay_receipts_unchanged() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'bacs' );

		$css = '.card-icon { width: 2rem; }';

		$this->assertSame( $css, WC_Payments::fit_card_brand_icon_for_printable_order_receipt( $css, $order ) );
	}

	public function test_rest_endpoints_validate_nonce() {

		if ( $this->is_wpcom() ) {
			$this->markTestSkipped( 'must be revisited. "/wc/store/checkout" is returning 404' );
		}

		$this->set_woopay_feature_flag_enabled( true );
		$request = new WP_REST_Request( 'GET', '/wc/store/checkout' );

		$response = rest_do_request( $request );

		$this->assertEquals( 401, $response->get_status() );
		$this->assertEquals( 'woocommerce_rest_missing_nonce', $response->get_data()['code'] );
	}

	public function test_init_rest_api_registers_routes_when_admin_screen_is_set() {
		global $wp_rest_server, $current_screen;
		$previous_server = $wp_rest_server;
		$previous_screen = $current_screen;
		$wp_rest_server  = null;

		set_current_screen( 'edit-page' );

		try {
			$routes = rest_get_server()->get_routes( 'wc/v3' );
			$this->assertArrayHasKey( '/wc/v3/payments/onboarding/fields', $routes );
		} finally {
			$wp_rest_server = $previous_server;
			$current_screen = $previous_screen;
		}
	}

	/**
	 * @param bool $is_enabled
	 */
	private function set_woopay_feature_flag_enabled( $is_enabled ) {
		// Make sure woopay hooks are not registered.
		foreach ( self::EXPECTED_WOOPAY_HOOKS as $hook => $callback ) {
			remove_filter( $hook, $callback );
		}

		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => $is_enabled ] );
		// Testing feature flag, so woopay setting should always be on.
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );

		WC_Payments::maybe_register_woopay_hooks();

		// Trigger the addition of the disable nonce filter when appropriate.
		apply_filters( 'rest_request_before_callbacks', [], [], new WP_REST_Request() );
	}

	private function set_woopay_enabled( $is_enabled ) {
		// Make sure woopay hooks are not registered.
		foreach ( self::EXPECTED_WOOPAY_HOOKS as $hook => $callback ) {
			remove_filter( $hook, $callback );
		}

		// Testing woopay, so feature flag should always be on.
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', $is_enabled ? 'yes' : 'no' );

		WC_Payments::maybe_register_woopay_hooks();

		// Trigger the addition of the disable nonce filter when appropriate.
		apply_filters( 'rest_request_before_callbacks', [], [], new WP_REST_Request() );
	}

	public function test_set_woopayments_gateways_before_other_gateways_when_not_in_ordering() {
		$woopayments_gateway_ids = WC_Payments::get_woopayments_gateway_ids();
		$main_gateway_id         = WC_Payments::get_gateway()->id;

		$initial_ordering = [
			'other_gateway_1' => 0,
			'other_gateway_2' => 1,
		];

		$result = WC_Payments::order_woopayments_gateways( $initial_ordering );

		$this->assertContainsAllGateways( $woopayments_gateway_ids, $result );
		$this->assertSequentialOrdering( $woopayments_gateway_ids, $result );
		$this->assertLessThan( $result['other_gateway_1'], $result[ $main_gateway_id ] );
	}

	public function test_set_woopayments_gateways_after_main_gateway() {
		$woopayments_gateway_ids = WC_Payments::get_woopayments_gateway_ids();
		$main_gateway_id         = WC_Payments::get_gateway()->id;

		$initial_ordering = [
			'other_gateway_1' => 0,
			$main_gateway_id  => 1,
			'other_gateway_2' => 2,
		];

		$result = WC_Payments::order_woopayments_gateways( $initial_ordering );

		$this->assertContainsAllGateways( $woopayments_gateway_ids, $result );
		$this->assertSequentialOrdering( $woopayments_gateway_ids, $result );
		$this->assertLessThan( $result[ $main_gateway_id ], $result['other_gateway_1'] );
		$this->assertLessThan( $result['other_gateway_2'], $result[ $main_gateway_id ] );
	}

	public function test_set_woopayments_gateways_at_beginning_when_ordering_is_empty() {
		$woopayments_gateway_ids = WC_Payments::get_woopayments_gateway_ids();
		$initial_ordering        = [];

		$result = WC_Payments::order_woopayments_gateways( $initial_ordering );

		$this->assertContainsAllGateways( $woopayments_gateway_ids, $result );
		$this->assertSequentialOrdering( $woopayments_gateway_ids, $result );
		$this->assertEquals( count( $woopayments_gateway_ids ), count( $result ) );
	}

	/**
	 * @dataProvider scripts_using_wp_i18n
	 *
	 * @param string $script       Script path relative to the plugin, without extension.
	 * @param array  $dependencies Extra dependencies passed by the caller.
	 */
	public function test_register_script_with_dependencies_sets_translations_for_scripts_using_wp_i18n( $script, $dependencies ) {
		$handle = 'wcpay-test-i18n-script';

		try {
			WC_Payments::register_script_with_dependencies( $handle, $script, $dependencies );

			$this->assertSame( 'woocommerce-payments', wp_scripts()->registered[ $handle ]->textdomain );
		} finally {
			wp_deregister_script( $handle );
		}
	}

	public function scripts_using_wp_i18n() {
		return [
			'wp-i18n in the asset manifest' => [ 'tests/unit/fixtures/script-assets/i18n-script', [] ],
			'wp-i18n passed by the caller'  => [ 'tests/unit/fixtures/script-assets/no-manifest-script', [ 'wp-i18n' ] ],
		];
	}

	public function test_register_script_with_dependencies_leaves_scripts_without_wp_i18n_untouched() {
		$handle = 'wcpay-test-no-i18n-script';

		try {
			WC_Payments::register_script_with_dependencies( $handle, 'tests/unit/fixtures/script-assets/no-manifest-script', [ 'jquery' ] );

			$this->assertNull( wp_scripts()->registered[ $handle ]->textdomain );
			$this->assertNotContains( 'wp-i18n', wp_scripts()->registered[ $handle ]->deps );
		} finally {
			wp_deregister_script( $handle );
		}
	}

	/**
	 * @dataProvider wordpress_versions_and_their_polyfill
	 *
	 * @param string   $wp_version   WordPress version.
	 * @param string[] $dependencies Expected dependencies.
	 */
	public function test_register_script_with_dependencies_adds_wp_polyfill_only_where_it_covers_the_bundles( $wp_version, $dependencies ) {
		$handle              = 'wcpay-test-polyfill-script';
		$original_wp_version = $GLOBALS['wp_version'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
		$GLOBALS['wp_version'] = $wp_version;

		try {
			WC_Payments::register_script_with_dependencies( $handle, 'tests/unit/fixtures/script-assets/no-manifest-script', [ 'jquery' ] );

			$this->assertSame( $dependencies, wp_scripts()->registered[ $handle ]->deps );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the real version.
			$GLOBALS['wp_version'] = $original_wp_version;
			wp_deregister_script( $handle );
		}
	}

	public function wordpress_versions_and_their_polyfill() {
		return [
			'WordPress 6.0'   => [ '6.0', [ 'jquery', 'wp-polyfill' ] ],
			'WordPress 6.3.5' => [ '6.3.5', [ 'jquery', 'wp-polyfill' ] ],
			'WordPress 6.4'   => [ '6.4', [ 'jquery' ] ],
			'WordPress 7.2'   => [ '7.2', [ 'jquery' ] ],
		];
	}

	public function test_the_wordpress_function_that_jetpack_assets_calls_exists() {
		$this->assertTrue( function_exists( 'wp_is_serving_rest_request' ) );
	}

	public function test_register_missing_jsx_runtime_adds_it_where_wordpress_lacks_it() {
		$scripts = new WP_Scripts();
		$scripts->remove( 'react-jsx-runtime' );

		WC_Payments::register_missing_jsx_runtime( $scripts );

		$this->assertSame( [ 'react' ], $scripts->query( 'react-jsx-runtime' )->deps );
		$this->assertSame( 1, $scripts->query( 'react-jsx-runtime' )->args );
		$this->assertStringContainsString( 'window.ReactJSXRuntime = ', implode( $scripts->get_data( 'react-jsx-runtime', 'after' ) ) );
		$this->assertNotFalse( has_action( 'wp_default_scripts', [ WC_Payments::class, 'register_missing_jsx_runtime' ] ) );
	}

	public function test_register_missing_jsx_runtime_leaves_an_existing_one_untouched() {
		$scripts = new WP_Scripts();
		$scripts->remove( 'react-jsx-runtime' );
		$scripts->add( 'react-jsx-runtime', '/existing.js' );

		WC_Payments::register_missing_jsx_runtime( $scripts );

		$this->assertSame( '/existing.js', $scripts->query( 'react-jsx-runtime' )->src );
		$this->assertFalse( $scripts->get_data( 'react-jsx-runtime', 'after' ) );
	}

	public function test_register_script_with_dependencies_leaves_a_handle_registered_by_another_plugin_untouched() {
		$handle = 'wcpay-test-taken-script';
		wp_register_script( $handle, 'https://example.org/other-plugin.js', [ 'jquery' ], '1.0', true );

		try {
			WC_Payments::register_script_with_dependencies( $handle, 'tests/unit/fixtures/script-assets/i18n-script' );

			$this->assertSame( 'https://example.org/other-plugin.js', wp_scripts()->registered[ $handle ]->src );
			$this->assertNull( wp_scripts()->registered[ $handle ]->textdomain );
			$this->assertSame( [ 'jquery' ], wp_scripts()->registered[ $handle ]->deps );
		} finally {
			wp_deregister_script( $handle );
		}
	}

	/**
	 * Assert that all WooPayments gateways are in the result
	 *
	 * @param array $gateways Expected gateway IDs
	 * @param array $result   Result from order_woopayments_gateways
	 */
	private function assertContainsAllGateways( $gateways, $result ) {
		foreach ( $gateways as $gateway_id ) {
			$this->assertArrayHasKey( $gateway_id, $result );
		}
	}

	/**
	 * Assert that the WooPayments gateways are in sequential order
	 *
	 * @param array $gateways Expected gateway IDs
	 * @param array $result   Result from order_woopayments_gateways
	 */
	private function assertSequentialOrdering( $gateways, $result ) {
		$positions = [];
		foreach ( $gateways as $gateway_id ) {
			$positions[ $gateway_id ] = $result[ $gateway_id ];
		}

		asort( $positions );

		// Check that positions are sequential.
		$previous_position = null;
		foreach ( $positions as $position ) {
			if ( null !== $previous_position ) {
				$this->assertEquals( $previous_position + 1, $position, 'Gateway positions should be sequential' );
			}
			$previous_position = $position;
		}
	}

	public function test_init_starts_the_sessions_even_when_it_stops_early() {
		remove_all_filters( 'woocommerce_session_handler' );

		// It already ran in the test setup, so everything else stays as it is.
		WC_Payments::init();

		$callbacks = array_column( $GLOBALS['wp_filter']['woocommerce_session_handler']->callbacks[20], 'function' );
		$this->assertSame( [ WooPay_Session::class, 'add_woopay_store_api_session_handler' ], $callbacks[0] );
		$this->assertInstanceOf( WC_Payments_Payment_Request_Session::class, $callbacks[1][0] );
	}
}
