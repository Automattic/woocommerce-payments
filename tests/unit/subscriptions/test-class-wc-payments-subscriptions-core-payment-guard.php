<?php
/**
 * Class WC_Payments_Subscriptions_Core_Payment_Guard_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\StoreApi\Routes\V1\CheckoutOrder;

/**
 * WC_Payments_Subscriptions_Core_Payment_Guard unit tests.
 */
class WC_Payments_Subscriptions_Core_Payment_Guard_Test extends WCPAY_UnitTestCase {

	private const SUBSCRIPTION_ID        = 7001;
	private const RENEWAL_ID             = 7002;
	private const CHANGE_PAYMENT_HANDLER = 'WC_Subscriptions_Change_Payment_Gateway::change_payment_method_via_pay_shortcode';
	private const TEST_GATEWAY_ID        = 'wcpay_unit_test_gateway';
	private const SUBSCRIPTION_KEY       = 'wc_order_subscription';

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Subscriptions_Core_Payment_Guard
	 */
	private $guard;

	/**
	 * The `user_has_cap` callback that grants the change payment capability, if a test added one.
	 *
	 * @var callable|null
	 */
	private $grant_change_payment_capability;

	/**
	 * Whether the test rebuilt the REST server.
	 *
	 * @var bool
	 */
	private $rest_server_was_reset = false;

	/**
	 * Stub plugin folders the test created.
	 *
	 * @var string[]
	 */
	private $stub_plugin_dirs = [];

	/**
	 * The `order-pay` query var before the test, if any.
	 *
	 * @var mixed
	 */
	private $original_order_pay;

	public function set_up() {
		parent::set_up();

		require_once WCPAY_ABSPATH . 'includes/subscriptions/class-wc-payments-subscriptions-core-payment-guard.php';

		global $wp;
		$this->original_order_pay = $wp->query_vars['order-pay'] ?? null;

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) {
				$id = $order instanceof WC_Order ? $order->get_id() : absint( $order );

				return self::SUBSCRIPTION_ID === $id;
			}
		);

		$this->guard = new WC_Payments_Subscriptions_Core_Payment_Guard();

		if ( ! WC()->session ) {
			WC()->initialize_session();
		}
	}

	public function tear_down() {
		global $wp;

		if ( null === $this->original_order_pay ) {
			unset( $wp->query_vars['order-pay'] );
		} else {
			$wp->query_vars['order-pay'] = $this->original_order_pay;
		}

		unset( $_POST['woocommerce_pay'], $_POST['_wcsnonce'], $_POST['woocommerce_change_payment'], $_POST['payment_method'], $_GET['change_payment_method'], $_GET['change_subscription_to'], $_GET['cancel_order'], $_GET['key'] );
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = false;
		unset( WC()->payment_gateways()->payment_gateways[ self::TEST_GATEWAY_ID ] );
		if ( $this->rest_server_was_reset ) {
			$this->reset_rest_server();
		}
		wc_clear_notices();
		if ( $this->grant_change_payment_capability ) {
			remove_filter( 'user_has_cap', $this->grant_change_payment_capability );
		}
		wp_set_current_user( 0 );
		WC_Subscriptions::set_wcs_is_subscription( null );
		WC_Subscriptions::set_wcs_get_subscription( null );
		remove_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
		remove_action( 'wp_loaded', [ $this->guard, 'refuse_invalid_change_payment_request' ], 19 );
		remove_action( 'wp_loaded', [ $this->guard, 'ignore_change_payment_flag_on_status_change' ], 19 );

		foreach ( $this->stub_plugin_dirs as $plugins_dir ) {
			array_map( 'unlink', glob( $plugins_dir . '/woocommerce-subscriptions-core/includes/*' ) );
			rmdir( $plugins_dir . '/woocommerce-subscriptions-core/includes' );
			rmdir( $plugins_dir . '/woocommerce-subscriptions-core' );
			rmdir( $plugins_dir );
		}
		remove_filter( 'woocommerce_subscription_needs_payment', [ $this->guard, 'refuse_order_pay_form_for_subscription' ], 100 );
		remove_filter( 'rest_dispatch_request', [ $this->guard, 'refuse_store_api_order_payment_for_subscription' ], 10 );

		parent::tear_down();
	}

	/**
	 * Which guard hooks the real wcpay_init_subscriptions_core() registers, depending on the active plugins.
	 *
	 * @dataProvider provide_active_subscriptions_plugins
	 *
	 * @param string $active_plugin The active subscriptions plugin.
	 * @param array  $expected      The guard hooks expected, as `hook:priority:method`.
	 */
	public function test_init_subscriptions_core_registers_the_guard_only_with_the_bundled_core( $active_plugin, $expected ) {
		// The unit bootstrap replaces wcpay_init_subscriptions_core(), so load the real one in a fresh process. A stub of
		// the standalone subscriptions-core plugin stands in for the core it loads.
		$result = PHPUnit_Utils::run_in_fresh_process(
			<<<'PHP'
			define( 'ABSPATH', $argv[1] );
			define( 'WPINC', 'wp-includes' );
			define( 'WP_PLUGIN_DIR', $argv[3] );
			define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
			define( 'WP_PLUGIN_URL', 'https://example.test/wp-content/plugins' );

			foreach ( [ 'compat', 'load', 'plugin', 'functions', 'option', 'cache', 'formatting', 'link-template', 'rest-api' ] as $file ) {
				require_once ABSPATH . WPINC . '/' . $file . '.php';
			}

			wp_cache_init();
			// No database: every option the filters below don't answer reads as unset.
			$GLOBALS['wpdb'] = new class() {
				public $options = 'wp_options';
				public function suppress_errors( $suppress = true ) { return false; }
				public function get_results( ...$args ) { return []; }
				public function get_row( ...$args ) { return null; }
				public function prepare( $query, ...$args ) { return $query; }
				public function _escape( $data ) { return $data; }
			};
			$wp_plugin_paths = [];

			class WooCommerce {}
			add_filter( 'pre_option_active_plugins', static fn() => [ $argv[4] ] );
			add_filter( 'pre_option__wcpay_feature_subscriptions', static fn() => '1' );

			require $argv[2] . '/woocommerce-payments.php';
			wcpay_init_subscriptions_core();

			$registered = [];
			foreach ( [ 'wp_loaded', 'woocommerce_subscription_needs_payment', 'rest_dispatch_request' ] as $hook ) {
				foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WC_Payments_Subscriptions_Core_Payment_Guard ) {
							$registered[] = $hook . ':' . $priority . ':' . $callback['function'][1];
						}
					}
				}
			}

			echo json_encode( $registered, JSON_THROW_ON_ERROR );
			PHP,
			ABSPATH,
			untrailingslashit( WCPAY_ABSPATH ),
			$this->make_stub_subscriptions_core_plugin_dir(),
			$active_plugin
		);

		$this->assertSame( $expected, json_decode( $result, true, 512, JSON_THROW_ON_ERROR ) );
	}

	/**
	 * Active subscriptions plugins, and the guard hooks each should get.
	 *
	 * @return array
	 */
	public function provide_active_subscriptions_plugins() {
		return [
			'subscriptions-core plugin'        => [
				'woocommerce-subscriptions-core/woocommerce-subscriptions-core.php',
				[
					'wp_loaded:19:refuse_invalid_change_payment_request',
					'wp_loaded:19:ignore_change_payment_flag_on_status_change',
					'woocommerce_subscription_needs_payment:100:refuse_order_pay_form_for_subscription',
					'rest_dispatch_request:10:refuse_store_api_order_payment_for_subscription',
				],
			],
			'WooCommerce Subscriptions plugin' => [
				'woocommerce-subscriptions/woocommerce-subscriptions.php',
				[],
			],
		];
	}

	public function test_init_hooks_registers_the_payment_guards() {
		$this->guard->init_hooks();

		$this->assertSame( 19, has_action( 'wp_loaded', [ $this->guard, 'refuse_invalid_change_payment_request' ] ) );
		$this->assertSame( 19, has_action( 'wp_loaded', [ $this->guard, 'ignore_change_payment_flag_on_status_change' ] ) );
		$this->assertSame( 100, has_filter( 'woocommerce_subscription_needs_payment', [ $this->guard, 'refuse_order_pay_form_for_subscription' ] ) );
		$this->assertSame( 10, has_filter( 'rest_dispatch_request', [ $this->guard, 'refuse_store_api_order_payment_for_subscription' ] ) );
	}

	public function test_change_payment_request_from_the_form_reaches_the_handler() {
		$this->set_up_change_payment_request();

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertSame( 20, has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	public function test_change_payment_request_from_someone_else_is_refused() {
		$this->set_up_change_payment_request( true, false );

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'That doesn\'t appear to be one of your subscriptions.' );
	}

	public function test_change_payment_request_without_change_payment_method_is_refused() {
		$this->set_up_change_payment_request();
		unset( $_GET['change_payment_method'] );

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'The payment method cannot be changed for that subscription.' );
	}

	public function test_change_payment_request_naming_another_subscription_is_refused() {
		$this->set_up_change_payment_request();
		$_GET['change_payment_method'] = (string) self::RENEWAL_ID;

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'The payment method cannot be changed for that subscription.' );
	}

	public function test_change_payment_request_for_a_subscription_that_cannot_change_its_payment_method_is_refused() {
		$this->set_up_change_payment_request( false );

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'The payment method cannot be changed for that subscription.' );
	}

	public function test_change_payment_request_with_a_gateway_the_form_does_not_offer_is_refused() {
		$this->set_up_change_payment_request();
		$_POST['payment_method'] = 'cheque';

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'That payment method cannot be used to change the payment method of this subscription.' );
	}

	public function test_change_payment_request_without_a_subscription_is_refused() {
		$this->set_up_change_payment_request();
		unset( $_POST['woocommerce_change_payment'] );

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'There was an unexpected problem with your request. Please try again.' );
	}

	public function test_change_payment_request_without_a_session_is_refused_without_a_notice() {
		$this->set_up_change_payment_request();
		unset( $_POST['woocommerce_change_payment'] );
		$session      = WC()->session;
		WC()->session = null;

		try {
			$this->guard->refuse_invalid_change_payment_request();
		} finally {
			WC()->session = $session;
		}

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	public function test_change_payment_request_with_another_key_is_refused_without_a_notice() {
		$this->set_up_change_payment_request( false );
		$_GET['key'] = 'wc_order_another';

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	public function test_change_payment_request_with_a_gateway_that_cannot_take_payment_method_changes_is_refused() {
		$this->set_up_change_payment_request();
		WC()->payment_gateways()->payment_gateways[ self::TEST_GATEWAY_ID ] = $this->make_test_gateway( false );

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'That payment method cannot be used to change the payment method of this subscription.' );
	}

	public function test_change_payment_request_with_a_disabled_gateway_is_refused() {
		$this->set_up_change_payment_request();
		WC()->payment_gateways()->payment_gateways[ self::TEST_GATEWAY_ID ] = $this->make_test_gateway( true, false );

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assert_error_notice( 'That payment method cannot be used to change the payment method of this subscription.' );
	}

	public function test_change_payment_request_with_an_invalid_nonce_is_left_to_the_handler() {
		$this->set_up_change_payment_request();
		unset( $_GET['change_payment_method'] );
		$_POST['_wcsnonce'] = 'invalid';

		$this->guard->refuse_invalid_change_payment_request();

		$this->assertSame( 20, has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
		$this->assertSame( 0, wc_notice_count( 'error' ) );
	}

	public function test_status_change_request_is_not_treated_as_a_change_payment_request() {
		// A real request has both query args, and the bundled core sets the flag for the first.
		$_GET['change_payment_method']  = '1';
		$_GET['change_subscription_to'] = 'active';
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;

		$this->guard->ignore_change_payment_flag_on_status_change();

		$this->assertFalse( WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment );
	}

	public function test_cancel_order_request_is_not_treated_as_a_change_payment_request() {
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;
		$_GET['change_payment_method'] = '1';
		$_GET['cancel_order']          = 'true';

		$this->guard->ignore_change_payment_flag_on_status_change();

		$this->assertFalse( WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment );
	}

	/**
	 * A change payment field posted to a status change or cancel order URL keeps neither the flag nor the handler.
	 *
	 * @dataProvider provide_status_change_query_args
	 *
	 * @param string $query_arg The query arg that makes the request a status change or order cancellation.
	 * @param string $value     Its value.
	 */
	public function test_change_payment_field_posted_to_a_status_change_url_is_ignored( $query_arg, $value ) {
		// Registered the way subscriptions-core registers it.
		add_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;
		$_GET['change_payment_method']       = (string) self::SUBSCRIPTION_ID;
		$_GET[ $query_arg ]                  = $value;
		$_POST['woocommerce_change_payment'] = (string) self::SUBSCRIPTION_ID;

		$this->guard->ignore_change_payment_flag_on_status_change();

		$this->assertFalse( WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment );
		$this->assertFalse( has_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER ) );
	}

	/**
	 * Query args of the status change and cancel order requests.
	 *
	 * @return array
	 */
	public function provide_status_change_query_args() {
		return [
			'subscription status change' => [ 'change_subscription_to', 'active' ],
			'order cancellation'         => [ 'cancel_order', 'true' ],
		];
	}

	public function test_change_payment_request_keeps_its_flag() {
		WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment = true;

		$this->guard->ignore_change_payment_flag_on_status_change();

		$this->assertTrue( WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment );
	}

	public function test_pay_form_posted_to_the_subscription_order_pay_page_does_not_need_payment() {
		global $wp;
		$wp->query_vars['order-pay'] = (string) self::SUBSCRIPTION_ID;
		$_POST['woocommerce_pay']    = '1';

		$this->assertFalse( $this->guard->refuse_order_pay_form_for_subscription( true, $this->make_subscription() ) );
	}

	public function test_subscription_needs_payment_without_the_pay_form() {
		global $wp;
		$wp->query_vars['order-pay'] = (string) self::SUBSCRIPTION_ID;

		$this->assertTrue( $this->guard->refuse_order_pay_form_for_subscription( true, $this->make_subscription() ) );
	}

	public function test_subscription_needs_payment_when_the_pay_form_is_for_another_order() {
		global $wp;
		$wp->query_vars['order-pay'] = (string) self::RENEWAL_ID;
		$_POST['woocommerce_pay']    = '1';

		$this->assertTrue( $this->guard->refuse_order_pay_form_for_subscription( true, $this->make_subscription() ) );
	}

	public function test_pay_form_guard_keeps_a_subscription_that_does_not_need_payment() {
		global $wp;
		$wp->query_vars['order-pay'] = (string) self::SUBSCRIPTION_ID;
		$_POST['woocommerce_pay']    = '1';

		$this->assertFalse( $this->guard->refuse_order_pay_form_for_subscription( false, $this->make_subscription() ) );
	}

	public function test_subscription_needs_payment_when_the_pay_form_is_posted_outside_order_pay() {
		global $wp;
		unset( $wp->query_vars['order-pay'] );
		$_POST['woocommerce_pay'] = '1';

		$this->assertTrue( $this->guard->refuse_order_pay_form_for_subscription( true, $this->make_subscription() ) );
	}

	public function test_pay_form_posted_to_the_subscription_order_pay_page_is_refused_through_the_filter() {
		global $wp;
		$wp->query_vars['order-pay'] = (string) self::SUBSCRIPTION_ID;
		$_POST['woocommerce_pay']    = '1';
		$this->guard->init_hooks();

		$this->assertFalse( apply_filters( 'woocommerce_subscription_needs_payment', true, $this->make_subscription() ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
	}

	public function test_pay_form_guard_ignores_anything_but_a_subscription() {
		global $wp;
		$wp->query_vars['order-pay'] = (string) self::SUBSCRIPTION_ID;
		$_POST['woocommerce_pay']    = '1';

		$this->assertTrue( $this->guard->refuse_order_pay_form_for_subscription( true, null ) );
	}

	public function test_store_api_pay_for_order_is_refused_for_a_subscription_in_the_path() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . self::SUBSCRIPTION_ID );
		$request->set_url_params( [ 'id' => (string) self::SUBSCRIPTION_ID ] );

		$result = $this->guard->refuse_store_api_order_payment_for_subscription( null, $request, '/wc/store/v1/checkout/(?P<id>[\d]+)', $this->make_checkout_order_handler() );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpay_subscription_not_payable', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function test_store_api_pay_for_order_is_refused_for_a_subscription_in_the_query() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . self::RENEWAL_ID );
		$request->set_url_params( [ 'id' => (string) self::RENEWAL_ID ] );
		$request->set_query_params( [ 'id' => (string) self::SUBSCRIPTION_ID ] );

		$result = $this->guard->refuse_store_api_order_payment_for_subscription( null, $request, '/wc/store/v1/checkout/(?P<id>[\d]+)', $this->make_checkout_order_handler() );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpay_subscription_not_payable', $result->get_error_code() );
	}

	public function test_store_api_pay_for_order_is_refused_for_a_subscription_in_the_body() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . self::RENEWAL_ID );
		$request->set_url_params( [ 'id' => (string) self::RENEWAL_ID ] );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'id' => self::SUBSCRIPTION_ID ] ) );

		$result = $this->guard->refuse_store_api_order_payment_for_subscription( null, $request, '/wc/store/v1/checkout/(?P<id>[\d]+)', $this->make_checkout_order_handler() );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpay_subscription_not_payable', $result->get_error_code() );
	}

	public function test_store_api_pay_for_order_is_allowed_for_a_renewal_order() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . self::RENEWAL_ID );
		$request->set_url_params( [ 'id' => (string) self::RENEWAL_ID ] );

		$this->assertNull( $this->guard->refuse_store_api_order_payment_for_subscription( null, $request, '/wc/store/v1/checkout/(?P<id>[\d]+)', $this->make_checkout_order_handler() ) );
	}

	public function test_store_api_guard_allows_reading_a_subscription() {
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/checkout/' . self::SUBSCRIPTION_ID );
		$request->set_url_params( [ 'id' => (string) self::SUBSCRIPTION_ID ] );

		$this->assertNull( $this->guard->refuse_store_api_order_payment_for_subscription( null, $request, '/wc/store/v1/checkout/(?P<id>[\d]+)', $this->make_checkout_order_handler() ) );
	}

	public function test_store_api_guard_ignores_other_routes() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_query_params( [ 'id' => (string) self::SUBSCRIPTION_ID ] );
		$handler = [ 'callback' => [ new stdClass(), 'get_response' ] ];

		$this->assertNull( $this->guard->refuse_store_api_order_payment_for_subscription( null, $request, '/wc/store/v1/checkout', $handler ) );
	}

	public function test_store_api_guard_keeps_an_earlier_dispatch_result() {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . self::SUBSCRIPTION_ID );
		$request->set_url_params( [ 'id' => (string) self::SUBSCRIPTION_ID ] );
		$earlier = new WP_REST_Response( [ 'handled' => true ] );

		$this->assertSame( $earlier, $this->guard->refuse_store_api_order_payment_for_subscription( $earlier, $request, '/wc/store/v1/checkout/(?P<id>[\d]+)', $this->make_checkout_order_handler() ) );
	}

	public function test_store_api_pay_for_order_request_for_a_subscription_is_refused_on_dispatch() {
		$this->skip_unless_the_pay_for_order_route_exists();
		$customer_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $customer_id );
		// A real order stands in for the subscription, so the route's own permission check passes for its owner.
		$order           = WC_Helper_Order::create_order( $customer_id );
		$subscription_id = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) use ( $subscription_id ) {
				return absint( $order ) === $subscription_id;
			}
		);
		// The gateway pays any order it's given, so the order's status shows whether the request got through.
		WC()->payment_gateways()->payment_gateways[ self::TEST_GATEWAY_ID ] = $this->make_test_gateway();
		// The route lists the gateways it accepts when it registers.
		$this->reset_rest_server();
		$this->guard->init_hooks();

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $subscription_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_body( wp_json_encode( $this->make_pay_for_order_body( $order, self::TEST_GATEWAY_ID ) ) );

		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( 'wcpay_subscription_not_payable', $response->get_data()['code'] );
		$this->assertSame( 'pending', wc_get_order( $subscription_id )->get_status() );
		$this->assertNull( wc_get_order( $subscription_id )->get_date_paid() );
	}

	public function test_store_api_pay_for_order_request_keeps_the_route_error_for_another_customer() {
		$this->skip_unless_the_pay_for_order_route_exists();
		$owner_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$order           = WC_Helper_Order::create_order( $owner_id );
		$subscription_id = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) use ( $subscription_id ) {
				return absint( $order ) === $subscription_id;
			}
		);
		$this->guard->init_hooks();

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout/' . $subscription_id );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $this->make_pay_for_order_body( $order ) ) );

		$response = rest_do_request( $request );

		$this->assertSame( 'woocommerce_rest_invalid_user', $response->get_data()['code'] );
	}

	/**
	 * Skips a test that dispatches to the Store API's pay for order route, which WooCommerce added in 8.1.
	 *
	 * It checks the route rather than the class: on older versions, mocking `CheckoutOrder` in the tests above
	 * declares an empty class.
	 */
	private function skip_unless_the_pay_for_order_route_exists() {
		if ( ! isset( rest_get_server()->get_routes()['/wc/store/v1/checkout/(?P<id>[\d]+)'] ) ) {
			$this->markTestSkipped( 'The Store API pay for order route needs WooCommerce 8.1 or later.' );
		}
	}

	/**
	 * Rebuilds the REST server, so its routes register again.
	 */
	private function reset_rest_server() {
		global $wp_rest_server;

		$wp_rest_server              = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Tests rebuild the server.
		$this->rest_server_was_reset = true;
		rest_get_server();
	}

	/**
	 * Builds a Store API pay for order body that passes the route's argument validation.
	 *
	 * @param WC_Order $order      The order the request pays for.
	 * @param string   $gateway_id The gateway the request pays with.
	 * @return array
	 */
	private function make_pay_for_order_body( $order, $gateway_id = 'cheque' ) {
		$address = [
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'company'    => $order->get_billing_company(),
			'address_1'  => $order->get_billing_address_1(),
			'address_2'  => $order->get_billing_address_2(),
			'city'       => $order->get_billing_city(),
			'state'      => $order->get_billing_state(),
			'postcode'   => $order->get_billing_postcode(),
			'country'    => $order->get_billing_country(),
			'phone'      => $order->get_billing_phone(),
		];

		return [
			'payment_method'   => $gateway_id,
			'billing_address'  => $address + [ 'email' => $order->get_billing_email() ],
			'shipping_address' => $address,
		];
	}

	/**
	 * Creates a plugins folder holding a stub of the standalone subscriptions-core plugin, removed after the test.
	 *
	 * @return string The plugins folder.
	 */
	private function make_stub_subscriptions_core_plugin_dir() {
		$plugins_dir = get_temp_dir() . 'wcpay-subscriptions-core-stub-' . wp_generate_password( 8, false );
		$includes    = $plugins_dir . '/woocommerce-subscriptions-core/includes';
		wp_mkdir_p( $includes );
		file_put_contents( $includes . '/class-wc-subscriptions-core-plugin.php', '<?php class WC_Subscriptions_Core_Plugin {}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		$this->stub_plugin_dirs[] = $plugins_dir;

		return $plugins_dir;
	}

	/**
	 * Asserts the customer got exactly this error notice.
	 *
	 * @param string $expected The notice.
	 */
	private function assert_error_notice( $expected ) {
		$this->assertSame( [ $expected ], array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	/**
	 * Sets up a change payment form submission for the test subscription, as the form sends it.
	 *
	 * @param bool $can_change_payment_method Whether the subscription's payment method can change.
	 * @param bool $is_customer               Whether the current user may change the subscription's payment method.
	 */
	private function set_up_change_payment_request( $can_change_payment_method = true, $is_customer = true ) {
		// Registered the way subscriptions-core registers it.
		add_action( 'wp_loaded', self::CHANGE_PAYMENT_HANDLER, 20 );

		$subscription = $this->getMockBuilder( WC_Subscription::class )->addMethods( [ 'can_be_updated_to', 'get_order_key' ] )->getMock();
		$subscription->set_id( self::SUBSCRIPTION_ID );
		$subscription->method( 'can_be_updated_to' )->with( 'new-payment-method' )->willReturn( $can_change_payment_method );
		$subscription->method( 'get_order_key' )->willReturn( self::SUBSCRIPTION_KEY );
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $id ) use ( $subscription ) {
				return self::SUBSCRIPTION_ID === absint( $id ) ? $subscription : false;
			}
		);

		WC()->payment_gateways()->payment_gateways[ self::TEST_GATEWAY_ID ] = $this->make_test_gateway();

		// The bundled core grants this capability to the subscription's customer.
		$this->grant_change_payment_capability = static function ( $allcaps, $caps, $args ) use ( $is_customer ) {
			if ( $is_customer && 'edit_shop_subscription_payment_method' === ( $args[0] ?? '' ) && self::SUBSCRIPTION_ID === ( $args[2] ?? 0 ) ) {
				$allcaps['edit_shop_subscription_payment_method'] = true;
			}

			return $allcaps;
		};
		add_filter( 'user_has_cap', $this->grant_change_payment_capability, 10, 3 );

		$_GET['change_payment_method']       = (string) self::SUBSCRIPTION_ID;
		$_GET['key']                         = self::SUBSCRIPTION_KEY;
		$_POST['_wcsnonce']                  = wp_create_nonce( 'wcs_change_payment_method' );
		$_POST['woocommerce_change_payment'] = (string) self::SUBSCRIPTION_ID;
		$_POST['payment_method']             = self::TEST_GATEWAY_ID;
	}

	/**
	 * Builds an enabled gateway that completes every payment it's given.
	 *
	 * @param bool $supports_change_payment_method Whether customers can change a subscription's payment method to it.
	 * @param bool $is_enabled                     Whether the gateway is enabled.
	 * @return WC_Payment_Gateway
	 */
	private function make_test_gateway( $supports_change_payment_method = true, $is_enabled = true ) {
		$gateway = new class( $supports_change_payment_method, $is_enabled ) extends WC_Payment_Gateway {
			public function __construct( $supports_change_payment_method, $is_enabled ) {
				$this->id       = 'wcpay_unit_test_gateway';
				$this->enabled  = $is_enabled ? 'yes' : 'no';
				$this->supports = $supports_change_payment_method ? [ 'products', 'subscription_payment_method_change_customer' ] : [ 'products' ];
			}

			public function process_payment( $order_id ) {
				wc_get_order( $order_id )->payment_complete();

				return [
					'result'   => 'success',
					'redirect' => '',
				];
			}
		};

		return $gateway;
	}

	/**
	 * Builds a subscription with the test subscription ID.
	 *
	 * @return WC_Subscription
	 */
	private function make_subscription() {
		$subscription = new WC_Subscription();
		$subscription->set_id( self::SUBSCRIPTION_ID );

		return $subscription;
	}

	/**
	 * Builds a route handler whose callback belongs to the Store API's pay for order route.
	 *
	 * @return array
	 */
	private function make_checkout_order_handler() {
		$route = $this->getMockBuilder( CheckoutOrder::class )->disableOriginalConstructor()->getMock();

		return [ 'callback' => [ $route, 'get_response' ] ];
	}
}
