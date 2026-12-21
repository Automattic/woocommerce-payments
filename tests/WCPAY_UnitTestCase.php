<?php
/**
 * Class WP_UnitTestCase
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request;
use WCPay\Core\Server\Response;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;

/**
 * This stub assists IDE in recognizing PHPUnit tests.
 *
 * Class WP_UnitTestCase
 */
class WCPAY_UnitTestCase extends WP_UnitTestCase {
	/**
	 * Order total that is beyond the int range once converted to cents.
	 */
	const TOTAL_BEYOND_INT_RANGE = 184467440737095540;

	/**
	 * Copy of the shared `WC_Payments::mode()` state, restored after each test.
	 *
	 * @var \WCPay\Core\Mode|null
	 */
	private $mode_backup;

	/**
	 * `WC_Payments` account service and express checkout helper before the test, restored after it.
	 *
	 * @var array
	 */
	private $wc_payments_services_backup = [];

	/**
	 * Copy of the `PaymentMethodDefinitionRegistry` singleton before the test, which tests reset, empty or
	 * add definitions to. Null when the singleton wasn't created yet.
	 *
	 * @var PaymentMethodDefinitionRegistry|null
	 */
	private $payment_method_registry_backup;

	/**
	 * Settings on the real gateway instances that a fixture intends to change.
	 *
	 * @var array<int, array{WC_Payment_Gateway_WCPay, array, string}>
	 */
	private $gateway_settings_backup = [];

	/**
	 * Option cache slots owned by a fixture that writes shared options.
	 *
	 * @var array
	 */
	private $option_cache_backup = [];

	/**
	 * Whether the current case writes the captured options.
	 *
	 * @var bool
	 */
	private $restore_captured_option_cache = false;

	/**
	 * Prior values of the public subscription test stubs.
	 *
	 * @var array<string, array>
	 */
	private $subscription_helper_state = [];

	/**
	 * Preserve live gateway settings before changing them in a fixture. WordPress rolls back the option rows.
	 *
	 * @param WC_Payment_Gateway_WCPay ...$gateways Gateway instances the fixture touches.
	 */
	protected function preserve_gateway_settings( WC_Payment_Gateway_WCPay ...$gateways ): void {
		foreach ( $gateways as $gateway ) {
			$this->gateway_settings_backup[ spl_object_id( $gateway ) ] ??= [ $gateway, $gateway->settings, $gateway->enabled ];
		}
	}

	/**
	 * Capture selected option cache slots before the WordPress setup flush.
	 *
	 * @param string ...$names Option names the fixture writes.
	 */
	protected function capture_option_cache( string ...$names ): void {
		$owned = array_diff_key( array_fill_keys( $names, true ), $this->option_cache_backup['owned'] ?? [] );
		if ( ! $owned ) {
			return;
		}

		$alloptions = wp_cache_get( 'alloptions', 'options' );
		if ( ! is_array( $alloptions ) ) {
			$alloptions = wp_load_alloptions();
		}
		$notoptions = wp_cache_get( 'notoptions', 'options' );

		$this->option_cache_backup += [
			'owned'      => [],
			'alloptions' => [],
			'notoptions' => [],
			'individual' => [],
		];

		$this->option_cache_backup['owned']      += $owned;
		$this->option_cache_backup['alloptions'] += array_intersect_key( $alloptions, $owned );
		$this->option_cache_backup['notoptions'] += array_intersect_key( is_array( $notoptions ) ? $notoptions : [], $owned );

		foreach ( array_keys( $owned ) as $name ) {
			$found = false;
			$value = wp_cache_get( $name, 'options', false, $found );
			if ( $found ) {
				$this->option_cache_backup['individual'][ $name ] = $value;
			}
		}
	}

	/**
	 * Restore the captured slots when this case writes options.
	 */
	protected function restore_captured_option_cache_on_tear_down(): void {
		$this->restore_captured_option_cache = true;
	}

	/**
	 * Restore the fixture's cache slots after database rollback.
	 */
	private function restore_option_cache(): void {
		$backup = $this->option_cache_backup;
		$owned  = $backup['owned'];
		foreach ( [ 'alloptions', 'notoptions' ] as $bucket ) {
			$cached = wp_cache_get( $bucket, 'options' );
			if ( 'alloptions' === $bucket && ! is_array( $cached ) ) {
				$cached = wp_load_alloptions();
			}

			$cached  = is_array( $cached ) ? $cached : [];
			$initial = $backup[ $bucket ];
			if ( array_intersect_key( $cached, $owned ) !== $initial ) {
				wp_cache_set( $bucket, array_replace( array_diff_key( $cached, $owned ), $initial ), 'options' );
			}
		}

		foreach ( array_keys( $owned ) as $name ) {
			if ( array_key_exists( $name, $backup['individual'] ) ) {
				wp_cache_set( $name, $backup['individual'][ $name ], 'options' );
			} else {
				wp_cache_delete( $name, 'options' );
			}
		}
	}

	/**
	 * Subscription classes can be provided by the extension or by our test helpers.
	 * Only restore public static properties declared by a test helper.
	 *
	 * @return Generator<string, array>
	 */
	private function subscription_stub_defaults(): Generator {
		static $defaults = [];

		foreach ( [
			WC_Subscriptions::class,
			WC_Subscriptions_Cart::class,
			WC_Subscriptions_Product::class,
			WC_Subscriptions_Synchroniser::class,
			WC_Subscriptions_Change_Payment_Gateway::class,
		] as $helper ) {
			if ( ! class_exists( $helper, false ) ) {
				continue;
			}
			if ( ! isset( $defaults[ $helper ] ) ) {
				$defaults[ $helper ] = [];
				$class               = new ReflectionClass( $helper );
				if ( dirname( (string) $class->getFileName() ) === __DIR__ . '/unit/helpers' ) {
					$declared = $class->getDefaultProperties();
					foreach ( $class->getProperties( ReflectionProperty::IS_STATIC ) as $property ) {
						if ( $property->isPublic() && $property->getDeclaringClass()->getName() === $helper ) {
							$defaults[ $helper ][ $property->name ] = $declared[ $property->name ];
						}
					}
				}
			}
			yield $helper => $defaults[ $helper ];
		}
	}

	public function set_up() {
		parent::set_up();

		foreach ( $this->subscription_stub_defaults() as $helper => $defaults ) {
			foreach ( array_keys( $defaults ) as $name ) {
				$this->subscription_helper_state[ $helper ][ $name ] = $helper::${$name};
			}
		}

		$this->mode_backup                 = WC_Payments::mode() ? clone WC_Payments::mode() : null;
		$this->wc_payments_services_backup = [
			'account'                 => WC_Payments::get_account_service(),
			'express_checkout_helper' => WC_Payments::get_express_checkout_helper(),
		];

		$registry                             = $this->get_payment_method_registry_instance_property()->getValue();
		$this->payment_method_registry_backup = $registry ? clone $registry : null;

		// Use a priority of 9 to ensure that these filters will allow tests that want to mock external requests
		// to hook in with the regular 10 priority and do their thing.
		// But by default we will intercept all external requests.
		add_filter( 'pre_http_request', [ $this, 'filter_intercept_external_requests' ], 9, 3 );
		add_filter( 'woocommerce_get_geolocation', [ $this, 'filter_mock_wc_geolocation' ], 9, 2 );

		// WC 10.9+ EmailLogger adds order notes after every transactional email. Suppress in tests
		// so note-count and note-index assertions remain stable across WC versions. Priority 9
		// matches the other filters here, so a test that wants notes back can re-enable at 10.
		add_filter( 'woocommerce_email_log_add_order_note', '__return_false', 9 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', [ $this, 'filter_intercept_external_requests' ], 9, 3 );
		remove_filter( 'woocommerce_get_geolocation', [ $this, 'filter_mock_wc_geolocation' ], 9, 2 );
		remove_filter( 'woocommerce_email_log_add_order_note', '__return_false', 9 );

		foreach ( $this->gateway_settings_backup as [ $gateway, $settings, $enabled ] ) {
			$gateway->settings = $settings;
			$gateway->enabled  = $enabled;
		}
		$this->gateway_settings_backup = [];

		foreach ( $this->subscription_stub_defaults() as $helper => $defaults ) {
			// A stub first loaded during the case had no incoming values.
			$properties = $this->subscription_helper_state[ $helper ] ?? $defaults;
			foreach ( $properties as $name => $value ) {
				$helper::${$name} = $value;
			}
		}
		$this->subscription_helper_state = [];

		$this->restore_mode();
		$this->restore_wc_payments_services();

		if ( class_exists( \WCPay\Payment_Methods\WC_Helper_Site_Currency::class ) ) {
			\WCPay\Payment_Methods\WC_Helper_Site_Currency::$mock_site_currency = '';
		}

		$this->get_payment_method_registry_instance_property()->setValue( null, $this->payment_method_registry_backup );
		$this->payment_method_registry_backup = null;

		try {
			parent::tear_down();
		} finally {
			if ( $this->option_cache_backup && $this->restore_captured_option_cache ) {
				$this->restore_option_cache();
			}
			$this->option_cache_backup           = [];
			$this->restore_captured_option_cache = false;
		}
	}

	/**
	 * Restores `WC_Payments::mode()` to the state it had before the test, so a test that
	 * switches to dev, test or live mode doesn't change the mode of the tests that follow.
	 */
	private function restore_mode() {
		if ( null === $this->mode_backup || ! WC_Payments::mode() ) {
			return;
		}

		foreach ( ( new ReflectionClass( $this->mode_backup ) )->getProperties() as $property ) {
			if ( $property->isStatic() ) {
				continue;
			}
			$property->setAccessible( true );
			$property->setValue( WC_Payments::mode(), $property->getValue( $this->mode_backup ) );
		}
		$this->mode_backup = null;
	}

	/**
	 * Puts back the `WC_Payments` account service and express checkout helper that a test replaced
	 * with `set_account_service()` or `set_express_checkout_helper()`.
	 */
	private function restore_wc_payments_services() {
		if ( $this->wc_payments_services_backup['account'] ?? null ) {
			WC_Payments::set_account_service( $this->wc_payments_services_backup['account'] );
		}
		if ( $this->wc_payments_services_backup['express_checkout_helper'] ?? null ) {
			WC_Payments::set_express_checkout_helper( $this->wc_payments_services_backup['express_checkout_helper'] );
		}
		$this->wc_payments_services_backup = [];
	}

	/**
	 * Returns the private static `instance` property of `PaymentMethodDefinitionRegistry`.
	 *
	 * @return ReflectionProperty
	 */
	private function get_payment_method_registry_instance_property(): ReflectionProperty {
		$property = new ReflectionProperty( PaymentMethodDefinitionRegistry::class, 'instance' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * Intercept external requests and return a service unavailable response.
	 *
	 * This way we don't allow relying on external services for tests (fragile and slow tests) and force those tests
	 * that care about a response to mock the request response.
	 *
	 * @see WP_Http::request()
	 *
	 * @param false|array|WP_Error $_unused_response    A preemptive return value of an HTTP request. Default false.
	 * @param array                $_unused_parsed_args HTTP request arguments.
	 * @param string               $_unused_url         The request URL.
	 *
	 * @return array
	 */
	public function filter_intercept_external_requests( $_unused_response, $_unused_parsed_args, $_unused_url ) {
		// Return a service unavailable response.
		return [
			'body'          => '',
			'response'      => [
				'code' => WP_Http::SERVICE_UNAVAILABLE,
			],
			'headers'       => [],
			'cookies'       => [],
			'http_response' => null,
		];
	}

	/**
	 * Intercept geolocation requests and return mock data.
	 *
	 * @param array $geolocation
	 * @param string $ip_address
	 *
	 * @return array
	 */
	public function filter_mock_wc_geolocation( $geolocation, $ip_address ) {
		$ip_geolocation_test_data = json_decode( file_get_contents( __DIR__ . '/unit/test-data/ip-geolocation.json' ), true );

		if ( ! empty( $ip_geolocation_test_data[ $ip_address ] ) ) {
			$geolocation = array_merge( $geolocation, $ip_geolocation_test_data[ $ip_address ] );
		}

		return $geolocation;
	}

	protected function is_wpcom() {
		return defined( 'IS_WPCOM' ) && IS_WPCOM;
	}

	/**
	 * Creates a mock object.
	 *
	 * This method does not work differently from `createMock`,
	 * but the DocBlock comment indicates a proper return type,
	 * combining `MockObject` and the provided class name.
	 *
	 * @template ID of object
	 * @param class-string<ID> $original_class_name Name of the class to mock.
	 * @return ID&MockObject
	 */
	public function createMock( string $original_class_name ): MockObject { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found
		return parent::createMock( $original_class_name );
	}


	/**
	 * Mocks an outgoing WCPay request (Those from WCPay\Core\Server\Request).
	 *
	 * Creates a new mock of the particular request class, and uses the `wcpay_create_request`
	 * filter to plug it in, just once, and whenver this particular class of request is created.
	 *
	 * The API client and HTTP mocks can be optionally provided, if they need manipulation as well.
	 *
	 * If the given request class does not have a specific `format_response` method, you can provide
	 * the expexted response here. If there is a `format_response` method, mock it manually.
	 *
	 * With `$total_api_calls = 0`, the test fails if that request is sent. This is a mock expectation,
	 * so it still fails when production code catches the exception.
	 *
	 * @param  string                 $request_class                The class of the mocked request.
	 * @param  int                    $total_api_calls              Number of same api calls that will be executed. Used when you want to send multiple request, using the same instance of class, i.e. retry mechanism.
	 * @param  string|null            $request_class_constructor_id Used when constructor class gets ID (like intent id or charge id) and passes it as a constructor dependency in mocked request class.
	 * @param  mixed                  $response                     The expected response.
	 * @param (WC_Payments_API_Client&MockObject)|null $api_client_mock              Specific API client mock if necessary.
	 * @param  WC_Payments_Http       $http_mock                    Specific HTTP mock if necessary.
	 *
	 * @return Request|MockObject|null                              The mocked request, or null when no calls are expected.
	 */
	protected function mock_wcpay_request( string $request_class, int $total_api_calls = 1, $request_class_constructor_id = null, $response = null, $api_client_mock = null, $http_mock = null ) {
		if ( 1 > $total_api_calls ) {
			$this->expect_no_wcpay_request( $request_class, $api_client_mock, $http_mock );
			return null;
		}

		$http_mock       = $http_mock ? $http_mock : $this->createMock( WC_Payments_Http::class );
		$api_client_mock = $api_client_mock ? $api_client_mock : $this->createMock( WC_Payments_API_Client::class );

		// Since setMethodsExcept is deprecated, this is the only alternative I came upon.
		$methods_to_mock = array_diff( get_class_methods( $request_class ), [ 'set_hook_args', 'assign_hook', 'get_hook' ] );

		$request = $this->getMockBuilder( $request_class )
			->setConstructorArgs( [ $api_client_mock, $http_mock, $request_class_constructor_id ] )
			->onlyMethods( $methods_to_mock )  // Mock all methods except set_hook_args and assign_hook to accommodate filter args when apply_filters is called.
			->getMock();

		$api_client_mock->expects( $this->exactly( $total_api_calls ) )
			->method( 'send_request' )
			->with(
				$this->callback(
					// With filters there is a chance that mock will be changed. With this code we are sure that it belongs to same class.
					function ( $argument ) use ( $request_class, $request ) {
						return get_class( $request ) === get_class( $argument ) || is_subclass_of( $argument, $request_class );
					}
				)
			);

		if ( ! is_null( $response ) ) {
			$request
				->expects( $this->exactly( $total_api_calls ) )
				->method( 'format_response' )
				->willReturn( $response instanceof Response ? $response : new Response( $response ) );
		}

		// An anonymous callback, which will be used once and disposed.
		$fn = function ( $existing_request, $class_name ) use ( &$fn, $request ) {
			if ( ! is_null( $existing_request ) ) {
				return $existing_request; // Another `mock_wcpay_request` in action.
			}

			if ( ! ( $request instanceof $class_name ) ) {
				return $existing_request; // Another mock.
			}

			// Only do this once.
			remove_filter( 'wcpay_create_request', $fn );
			return $request;
		};

		add_filter( 'wcpay_create_request', $fn, 10, 2 );

		return $request;
	}

	/**
	 * Plugs in a request mock whose API client fails the test if the request is sent.
	 *
	 * The mock is built when production creates the request, so it gets the real ID.
	 *
	 * @param string                 $request_class   The request class that must not be sent.
	 * @param (WC_Payments_API_Client&MockObject)|null $api_client_mock Specific API client mock if necessary.
	 * @param WC_Payments_Http       $http_mock       Specific HTTP mock if necessary.
	 */
	private function expect_no_wcpay_request( string $request_class, $api_client_mock = null, $http_mock = null ) {
		$http_mock       = $http_mock ? $http_mock : $this->createMock( WC_Payments_Http::class );
		$api_client_mock = $api_client_mock ? $api_client_mock : $this->createMock( WC_Payments_API_Client::class );
		$api_client_mock->expects( $this->never() )->method( 'send_request' );

		add_filter(
			'wcpay_create_request',
			function ( $existing_request, $class_name, $id ) use ( $request_class, $api_client_mock, $http_mock ) {
				if ( null !== $existing_request || ! is_a( $class_name, $request_class, true ) ) {
					return $existing_request;
				}
				return $this->getMockBuilder( $request_class )
					->setConstructorArgs( [ $api_client_mock, $http_mock, $id ] )
					->onlyMethods( array_diff( get_class_methods( $request_class ), [ 'set_hook_args', 'assign_hook', 'get_hook' ] ) )
					->getMock();
			},
			10,
			3
		);
	}

	/**
	 * Gets the current payment_gateway_map from WC_Payments.
	 *
	 * @return array|null The current payment_gateway_map.
	 */
	protected function get_payment_gateway_map() {
		$reflection = new \ReflectionClass( WC_Payments::class );
		$property   = $reflection->getProperty( 'payment_gateway_map' );
		$property->setAccessible( true );
		$value = $property->getValue( null );
		$property->setAccessible( false );
		return $value;
	}

	/**
	 * Sets the payment_gateway_map in WC_Payments.
	 *
	 * @param array $gateway_map Associative array of gateway_id => gateway_instance.
	 */
	protected function set_payment_gateway_map( $gateway_map ) {
		$reflection = new \ReflectionClass( WC_Payments::class );
		$property   = $reflection->getProperty( 'payment_gateway_map' );
		$property->setAccessible( true );
		$property->setValue( null, $gateway_map );
		$property->setAccessible( false );
	}

	/**
	 * Gets the payment_method_map from WC_Payments.
	 *
	 * @return array|null The current payment_method_map.
	 */
	protected function get_payment_method_map() {
		$reflection = new \ReflectionClass( WC_Payments::class );
		$property   = $reflection->getProperty( 'payment_method_map' );
		$property->setAccessible( true );
		$value = $property->getValue( null );
		$property->setAccessible( false );
		return $value;
	}

	/**
	 * Sets the payment_method_map in WC_Payments.
	 *
	 * @param array $method_map Associative array of payment_method_id => payment_method_instance.
	 */
	protected function set_payment_method_map( $method_map ) {
		$reflection = new \ReflectionClass( WC_Payments::class );
		$property   = $reflection->getProperty( 'payment_method_map' );
		$property->setAccessible( true );
		$property->setValue( null, $method_map );
		$property->setAccessible( false );
	}

	/**
	 * Empties the `PaymentMethodDefinitionRegistry` singleton, so the next `instance()` call builds a
	 * new registry. `tear_down` puts the shared registry back.
	 */
	protected function reset_payment_method_registry() {
		$this->get_payment_method_registry_instance_property()->setValue( null, null );
	}

	/**
	 * Select the order store for this test without forcing a sync of existing orders.
	 *
	 * @param bool $hpos Whether to use the HPOS tables.
	 */
	protected function set_order_storage( bool $hpos ): void {
		$option_value = static function () use ( $hpos ) {
			return $hpos ? 'yes' : 'no';
		};
		// WooCommerce 7.6 checks the feature flag as well as the storage setting.
		add_filter( 'pre_option_woocommerce_feature_custom_order_tables_enabled', $option_value );
		add_filter( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $option_value );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/**
	 * Uses HPOS where the feature is already enabled, with data caching on where WooCommerce supports it.
	 * With that caching, even a forced read of an order's meta answers from this process's cache.
	 */
	protected function store_orders_in_hpos_with_data_caching(): void {
		// Keep WooCommerce 7.6 on its default store unless a test explicitly enables experimental HPOS.
		add_filter( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, [ $this, 'return_yes' ] );
		// HPOS data caching arrived after WooCommerce 7.6, the oldest version supported.
		if ( defined( CustomOrdersTableController::class . '::HPOS_DATASTORE_CACHING_ENABLED_OPTION' ) ) {
			add_filter( 'pre_option_' . CustomOrdersTableController::HPOS_DATASTORE_CACHING_ENABLED_OPTION, [ $this, 'return_yes' ] );
		}
	}

	/**
	 * The value of an enabled WooCommerce option.
	 *
	 * @return string
	 */
	public function return_yes(): string {
		return 'yes';
	}

	/**
	 * Changes the stored intent of an order as another request would: the row changes, and none of this
	 * process's caches hear of it.
	 *
	 * @param int    $order_id  The order.
	 * @param string $intent_id The intent the other request writes.
	 */
	protected function write_intent_id_in_another_request( int $order_id, string $intent_id ): void {
		$this->write_meta_in_another_request( $order_id, '_intent_id', $intent_id );
	}

	/**
	 * Changes a stored meta value of an order as another request would: the row changes, or is added when the
	 * order has none, and none of this process's caches hear of it.
	 *
	 * @param int    $order_id   The order.
	 * @param string $meta_key   The meta key.
	 * @param string $meta_value The value the other request writes.
	 */
	protected function write_meta_in_another_request( int $order_id, string $meta_key, string $meta_value ): void {
		global $wpdb;

		[ $table, $column ] = $this->order_meta_table();
		$row                = [
			$column    => $order_id,
			'meta_key' => $meta_key,
		];

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One row of a test order; the table and column are fixed.
		$stored = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$column} = %d AND meta_key = %s", $order_id, $meta_key ) );
		if ( 0 < $stored ) {
			$wpdb->update( $table, [ 'meta_value' => $meta_value ], $row );
		} else {
			$wpdb->insert( $table, $row + [ 'meta_value' => $meta_value ] );
		}
	}

	/**
	 * Reads a meta value of an order from its table, past every cache, as the next request would see it.
	 *
	 * @param int    $order_id The order.
	 * @param string $meta_key The meta key.
	 *
	 * @return string|null The first stored value, or null when the order has none.
	 */
	protected function get_stored_meta( int $order_id, string $meta_key ): ?string {
		global $wpdb;

		[ $table, $column, $row_id ] = $this->order_meta_table();

		// The lowest row ID first, as `get_meta()` returns the first of several values.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table and columns are fixed.
		return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$table} WHERE {$column} = %d AND meta_key = %s ORDER BY {$row_id} ASC LIMIT 1", $order_id, $meta_key ) );
	}

	/**
	 * Opens the order's payment link on the My account "Add payment method" page.
	 *
	 * WooCommerce reads `?order-pay=` on any page, so the order lands in the query vars there too.
	 *
	 * @param WC_Order $order              The order the link is for.
	 * @param bool     $is_my_account_page Whether the page is the one set as My account, or another page with its shortcode.
	 */
	protected function open_payment_link_on_add_payment_method_page( WC_Order $order, bool $is_my_account_page = true ): void {
		$page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_content' => '[woocommerce_my_account]',
			]
		);
		if ( $is_my_account_page ) {
			update_option( 'woocommerce_myaccount_page_id', $page_id );
		}

		// It sets a cookie for any `?order-pay=` request, and headers are long sent in tests.
		$session_cookie = [ WC()->session, 'maybe_set_customer_session_cookie' ];
		$priority       = has_action( 'wp', $session_cookie );
		if ( false !== $priority ) {
			remove_action( 'wp', $session_cookie, $priority );
		}

		$this->go_to(
			add_query_arg(
				[
					'page_id'            => $page_id,
					'add-payment-method' => '',
					'order-pay'          => $order->get_id(),
					'pay_for_order'      => 'true',
					'key'                => $order->get_order_key(),
				],
				home_url( '/' )
			)
		);
	}

	/**
	 * Runs a routed page fixture with WooCommerce's checkout predicate enabled.
	 *
	 * @template TResult
	 * @param callable(): TResult $callback The fixture that opens the page and reads its result.
	 * @return TResult The result from the routed page.
	 */
	protected function with_checkout_request_context( callable $callback ) {
		$server_fields    = array_fill_keys( [ 'REQUEST_URI', 'PATH_INFO' ], true );
		$request_globals  = array_fill_keys( [ '_GET', '_POST', 'pagenow' ], true );
		$previous_server  = array_intersect_key( $_SERVER, $server_fields );
		$previous_globals = array_intersect_key( $GLOBALS, $request_globals );
		$checkout_context = static function () {
			return true;
		};

		add_filter( 'woocommerce_is_checkout', $checkout_context );
		try {
			return $callback();
		} finally {
			remove_filter( 'woocommerce_is_checkout', $checkout_context );

			// go_to() replaces the request fields outside the WordPress query objects.
			$_SERVER = array_replace( array_diff_key( $_SERVER, $server_fields ), $previous_server );
			foreach ( array_keys( $request_globals ) as $name ) {
				unset( $GLOBALS[ $name ] );
			}
			foreach ( $previous_globals as $name => $value ) {
				$GLOBALS[ $name ] = $value;
			}
		}
	}

	/**
	 * Skips a test that needs WooCommerce's pay-page email verification check, public from WooCommerce 8.6.
	 */
	protected function skip_without_woocommerce_email_verification(): void {
		if ( ! is_callable( [ 'Automattic\WooCommerce\Internal\Utilities\Users', 'should_user_verify_order_email' ] ) ) {
			$this->markTestSkipped( 'WooCommerce has no callable pay-page email verification check before 8.6.' );
		}
	}

	/**
	 * Skips a test that needs WC_Order::set_payment_mode(), added in WooCommerce 11.5.
	 */
	protected function skip_without_payment_mode(): void {
		if ( ! method_exists( WC_Order::class, 'set_payment_mode' ) ) {
			$this->markTestSkipped( 'WC_Order::set_payment_mode() needs WooCommerce 11.5 or later.' );
		}
	}

	/**
	 * The table order meta is stored in, its order ID column and its row ID column.
	 *
	 * @return string[]
	 */
	private function order_meta_table(): array {
		global $wpdb;

		return WC_Payments_Utils::is_hpos_tables_usage_enabled()
			? [ $wpdb->prefix . 'wc_orders_meta', 'order_id', 'id' ]
			: [ $wpdb->postmeta, 'post_id', 'meta_id' ];
	}
}
