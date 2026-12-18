<?php
/**
 * Class SettingsScreenServiceTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\Service;

use WCPay\Internal\Service\SettingsScreenService;
use WCPAY_UnitTestCase;
use WC_Payments;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Tests the WooPayments settings entities, their layouts and their settings route.
 */
class SettingsScreenServiceTest extends WCPAY_UnitTestCase {
	/**
	 * The REST server before the test.
	 *
	 * @var mixed
	 */
	private $previous_server;

	/**
	 * Service under test.
	 *
	 * @var SettingsScreenService
	 */
	private $sut;

	public function set_up(): void {
		parent::set_up();
		$this->previous_server     = $GLOBALS['wp_rest_server'];
		$GLOBALS['wp_rest_server'] = new WP_REST_Server();
		$this->sut                 = new SettingsScreenService();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		do_action( 'rest_api_init' );
		$this->sut->register_routes();
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				[
					'methods'             => 'GET',
					'permission_callback' => '__return_true',
					'callback'            => static fn() => new WP_REST_Response(
						[
							'is_debug_log_enabled' => (bool) get_option( 'wcpay_settings_screen_test', false ),
							'deposit_schedule_monthly_anchor' => '15',
						]
					),
				],
				[
					'methods'             => 'POST',
					'permission_callback' => '__return_true',
					'args'                => [
						'is_debug_log_enabled' => [
							'type'              => 'boolean',
							'validate_callback' => 'rest_validate_request_arg',
						],
					],
					'callback'            => static function ( $request ) {
						update_option( 'wcpay_settings_screen_test', $request['is_debug_log_enabled'] );
						// The existing route wraps the record in a second response.
						return new WP_REST_Response( new WP_REST_Response( [ 'is_debug_log_enabled' => $request['is_debug_log_enabled'] ] ) );
					},
				],
			],
			true
		);
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = $this->previous_server;
		parent::tear_down();
	}

	public function test_entities_are_the_main_page_and_its_sub_pages(): void {
		$this->assertSame(
			[
				'woopayments'                      => 'WooPayments settings',
				'woopayments/woopay'               => 'WooPay',
				'woopayments/apple-pay-google-pay' => 'Apple Pay / Google Pay',
				'woopayments/amazon-pay'           => 'Amazon Pay',
				'woopayments/fraud-protection'     => 'Advanced fraud protection',
			],
			array_column( $this->sut->get_entities(), 'label', 'name' )
		);
	}
	public function test_read_returns_settings_as_the_shared_record(): void {
		update_option( 'wcpay_settings_screen_test', true );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'is_debug_log_enabled'            => true,
				'deposit_schedule_monthly_anchor' => 15,
				'id'                              => 'woopayments',
			],
			$response->get_data()
		);
	}

	public function test_save_returns_saved_record(): void {
		update_option( 'wcpay_settings_screen_test', true );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'id'                   => 'woopayments',
					'is_debug_log_enabled' => false,
				]
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'is_debug_log_enabled'            => false,
				'deposit_schedule_monthly_anchor' => 15,
				'id'                              => 'woopayments',
			],
			$response->get_data()
		);
		$this->assertFalse( (bool) get_option( 'wcpay_settings_screen_test' ) );
	}

	public function test_save_returns_validation_errors_without_saving(): void {
		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_body_params( [ 'is_debug_log_enabled' => [ 'invalid' ] ] );

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'rest_invalid_param', $response->get_data()['code'] );
		$this->assertFalse( get_option( 'wcpay_settings_screen_test' ) );
	}

	public function test_denies_customers(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );

		$this->assertSame( 403, $response->get_status() );
	}

	/**
	 * @dataProvider provide_partial_fraud_saves
	 */
	public function test_save_preserves_paired_fraud_protection_field( array $current, array $body, array $expected ): void {
		$payload = null;
		$this->stub_settings_route(
			static function ( $request ) use ( &$payload, $current ) {
				if ( 'POST' === $request->get_method() ) {
					$payload = $request->get_params();
				}
				return new WP_REST_Response( $current );
			},
			[ 'GET', 'POST' ]
		);

		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_body_params( $body );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		foreach ( $expected as $key => $value ) {
			$this->assertSame( $value, $payload[ $key ] );
		}
	}

	public function provide_partial_fraud_saves(): array {
		return [
			'only protection level changes' => [
				[ 'advanced_fraud_protection_settings' => [ [ 'key' => 'existing-rule' ] ] ],
				[ 'current_protection_level' => 'advanced' ],
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [ [ 'key' => 'existing-rule' ] ],
				],
			],
			'only fraud rules change'       => [
				[ 'current_protection_level' => 'advanced' ],
				[ 'advanced_fraud_protection_settings' => [ [ 'key' => 'new-rule' ] ] ],
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [ [ 'key' => 'new-rule' ] ],
				],
			],
		];
	}

	public function test_get_record_returns_error_when_settings_route_fails(): void {
		$this->stub_settings_route( static fn() => new WP_Error( 'wcpay_test_error', 'Boom', [ 'status' => 500 ] ) );

		$get_response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );
		$this->assertSame( 500, $get_response->get_status() );
		$this->assertSame( 'wcpay_test_error', $get_response->get_data()['code'] );

		$save_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$save_request->set_body_params( [ 'current_protection_level' => 'advanced' ] );
		$save_response = rest_do_request( $save_request );
		$this->assertSame( 500, $save_response->get_status() );
		$this->assertSame( 'wcpay_test_error', $save_response->get_data()['code'] );
	}

	public function test_view_config_places_every_field_in_a_card(): void {
		$in_cards  = $this->get_fields_in_cards( $this->sut->get_view_config( $this->create_config() ) );
		$field_ids = array_column( $this->sut->get_fields(), 'id' );
		sort( $in_cards );
		sort( $field_ids );
		$this->assertSame( $field_ids, $in_cards );
	}

	public function test_view_config_makes_every_card_collapsible(): void {
		$config = $this->sut->get_view_config( $this->create_config() );
		$cards  = array_values(
			array_filter(
				$config->merged['form']['fields'],
				static fn( $entry ): bool => is_array( $entry ) && 'card' === ( $entry['layout']['type'] ?? null )
			)
		);

		$this->assertNotEmpty( $cards );
		foreach ( $cards as $card ) {
			$this->assertTrue( $card['layout']['isCollapsible'], "Card {$card['id']} should be collapsible." );
			$this->assertSame( 'connection' !== $card['id'], $card['layout']['isOpened'], "Card {$card['id']} initial open state mismatch." );
		}
	}

	public function test_get_view_config_returns_non_mergeable_input_unchanged(): void {
		$this->assertNull( $this->sut->get_view_config( null ) );
		$this->assertSame( [ 'raw' => true ], $this->sut->get_view_config( [ 'raw' => true ] ) );
	}

	public function test_get_fields_omits_daily_payout_interval_for_japanese_accounts(): void {
		$original_gateway = WC_Payments::get_gateway();
		$mock_gateway     = $this->createMock( \WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'get_option' )->with( 'account_country' )->willReturn( 'JP' );
		try {
			WC_Payments::set_gateway( $mock_gateway );
			$fields   = array_column( $this->sut->get_fields(), null, 'id' );
			$elements = array_column( $fields['deposit_schedule_interval']['elements'], 'value' );

			$this->assertSame( [ 'weekly', 'monthly' ], $elements );
		} finally {
			WC_Payments::set_gateway( $original_gateway );
		}
	}

	public function test_init_hooks_respects_feature_flag(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$disable_filter = static fn() => [];
		add_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );
		$this->assertFalse( SettingsScreenService::is_enabled() );

		$service_disabled = new SettingsScreenService();
		$service_disabled->init_hooks();
		$this->assertFalse( has_action( 'rest_api_init', [ $service_disabled, 'register_routes' ] ) );
		remove_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );

		add_filter( 'woocommerce_admin_features', static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] ), PHP_INT_MAX );
		$this->assertTrue( SettingsScreenService::is_enabled() );

		$service_enabled = new SettingsScreenService();
		$service_enabled->init_hooks();
		$this->assertNotFalse( has_action( 'rest_api_init', [ $service_enabled, 'register_routes' ] ) );
		$this->assertNotFalse( has_action( 'wp_entity_fields_api_init', [ $service_enabled, 'register_entity_fields' ] ) );
		$this->assertNotFalse( has_filter( 'get_entity_view_config_woo_settings_payments_woopayments', [ $service_enabled, 'get_view_config' ] ) );
		$this->assertNotFalse( has_action( 'wc-settings-screen-wp-admin_init', [ $service_enabled, 'enqueue_scripts' ] ) );
	}

	public function test_register_entity_fields_registers_with_and_without_built_module(): void {
		if ( ! class_exists( \WP_Entity_Fields_Registry::class ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$asset_path     = WCPAY_ABSPATH . 'dist/settings-screen-modules/settings-screen-fields.asset.php';
		$reset_registry = static function (): void {
			$ref = new \ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' );
			$ref->setAccessible( true );
			$ref->setValue( null, null );
		};

		add_action( 'wp_entity_fields_api_init', [ $this->sut, 'register_entity_fields' ] );
		try {
			$this->with_module_assets(
				[ $asset_path ],
				function () use ( $asset_path, $reset_registry ): void {
					file_put_contents( $asset_path, "<?php return [ 'dependencies' => [], 'module_dependencies' => [], 'version' => 'test' ];\n" );
					$reset_registry();
					$registry = \WP_Entity_Fields_Registry::get_instance();
					$this->assertNotEmpty( $registry->get_registered( 'woo_settings_payments', 'woopayments' ) );
					$this->assertSame(
						[ 'wcpay-settings-screen/fields' ],
						array_column( $registry->get_registered_field_modules( 'woo_settings_payments', 'woopayments' ), 'id' )
					);

					unlink( $asset_path );
					$reset_registry();
					$registry = \WP_Entity_Fields_Registry::get_instance();
					$this->assertNotEmpty( $registry->get_registered( 'woo_settings_payments', 'woopayments' ) );
					$this->assertSame( [], $registry->get_registered_field_modules( 'woo_settings_payments', 'woopayments' ) );
				}
			);
		} finally {
			$reset_registry();
		}
	}

	public function test_enqueue_scripts_checks_capability_and_enqueues_assets(): void {
		$action_handle = null;
		add_action(
			'wcpay_settings_screen_register_scripts',
			static function ( string $handle ) use ( &$action_handle ): void {
				$action_handle = $handle;
			}
		);

		try {
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
			$this->sut->enqueue_scripts();
			$this->assertNull( $action_handle );

			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
			$this->sut->enqueue_scripts();
			$this->assertSame( 'wcpay-settings-screen', $action_handle );
			$this->assertTrue( wp_script_is( 'wcpay-settings-screen', 'enqueued' ) );
			$this->assertTrue( wp_style_is( 'wcpay-settings-screen', 'enqueued' ) );
		} finally {
			wp_dequeue_script( 'wcpay-settings-screen' );
			wp_deregister_script( 'wcpay-settings-screen' );
			wp_dequeue_style( 'wcpay-settings-screen' );
			wp_deregister_style( 'wcpay-settings-screen' );
		}
	}

	/**
	 * @testWith ["woopay"]
	 *           ["payment_request"]
	 *           ["amazon_pay"]
	 *
	 * @param string $method The express checkout method.
	 */
	public function test_sub_page_view_config_places_every_field_in_a_card( string $method ): void {
		$in_cards  = $this->get_fields_in_cards( $this->sut->get_subpage_view_config( $this->create_config(), $method ) );
		$field_ids = array_column( $this->sut->get_subpage_fields( $method ), 'id' );
		sort( $in_cards );
		sort( $field_ids );
		$this->assertSame( $field_ids, $in_cards );
	}

	public function test_fraud_protection_view_config_places_every_field(): void {
		$in_form   = $this->get_fields_in_cards( $this->sut->get_fraud_protection_view_config( $this->create_config() ) );
		$field_ids = array_column( $this->sut->get_fraud_protection_fields(), 'id' );
		sort( $in_form );
		sort( $field_ids );
		$this->assertSame( $field_ids, $in_form );
	}

	/**
	 * @dataProvider provide_classic_redirect_cases
	 */
	public function test_resolve_classic_redirect_url( array $query_params, ?string $expected_suffix ): void {
		$expected = null === $expected_suffix ? null : admin_url( $expected_suffix );

		$this->assertSame( $expected, SettingsScreenService::resolve_classic_redirect_url( $query_params ) );
	}

	/**
	 * Classic query params and their expected new settings screen URL suffix (or null when untouched).
	 *
	 * @return array<string, array{array<string, string>, string|null}>
	 */
	public function provide_classic_redirect_cases(): array {
		return [
			'main WooPayments settings'     => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments',
			],
			'WooPay customize'              => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
					'method'  => 'woopay',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/woopay',
			],
			'Apple Pay / Google Pay'        => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
					'method'  => 'payment_request',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/apple-pay-google-pay',
			],
			'Amazon Pay'                    => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
					'method'  => 'amazon_pay',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/amazon-pay',
			],
			'unknown method falls back'     => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
					'method'  => 'other',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments',
			],
			'method-specific section'       => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments_klarna',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments',
			],
			'advanced fraud protection'     => [
				[
					'page' => 'wc-admin',
					'path' => '/payments/fraud-protection',
				],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/fraud-protection',
			],
			'payments list is not captured' => [
				[
					'page' => 'wc-settings',
					'tab'  => 'checkout',
				],
				null,
			],
			'other gateway is not captured' => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'bacs',
				],
				null,
			],
			'other wc-admin path ignored'   => [
				[
					'page' => 'wc-admin',
					'path' => '/payments/overview',
				],
				null,
			],
			'other admin page ignored'      => [
				[
					'page' => 'other-page',
				],
				null,
			],
			'non-checkout tab ignored'      => [
				[
					'page'    => 'wc-settings',
					'tab'     => 'general',
					'section' => 'woocommerce_payments',
				],
				null,
			],
		];
	}

	public function test_subpage_view_configs_return_non_mergeable_input_unchanged(): void {
		$this->assertNull( $this->sut->get_subpage_view_config( null, 'woopay' ) );
		$this->assertNull( $this->sut->get_fraud_protection_view_config( null ) );
	}

	public function test_is_screen_available_and_add_js_settings(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$disable_filter = static fn() => [];
		$enable_filter  = static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] );
		if ( ! class_exists( \Automattic\WooCommerce\Internal\Admin\Screens\Settings\SettingsScreen::class ) ) {
			class_alias( self::class, \Automattic\WooCommerce\Internal\Admin\Screens\Settings\SettingsScreen::class );
		}

		try {
			add_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );
			$this->assertFalse( SettingsScreenService::is_screen_available() );
			$this->assertSame(
				[ 'isSettingsScreenEnabled' => false ],
				$this->sut->add_js_settings( [] )
			);
			remove_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );

			add_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
			set_current_screen( 'front' );
			$this->assertTrue( SettingsScreenService::is_screen_available() );
			$this->assertSame(
				[ 'isSettingsScreenEnabled' => true ],
				$this->sut->add_js_settings( [] )
			);

			set_current_screen( 'dashboard' );
			$this->assertSame(
				function_exists( 'woocommerce_routes_wc_settings_screen_wp_admin_render_page' ),
				SettingsScreenService::is_screen_available()
			);
		} finally {
			remove_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );
			remove_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
			set_current_screen( 'front' );
		}
	}

	public function test_maybe_redirect_classic_settings(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$enable_filter = static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] );
		if ( ! class_exists( \Automattic\WooCommerce\Internal\Admin\Screens\Settings\SettingsScreen::class ) ) {
			class_alias( self::class, \Automattic\WooCommerce\Internal\Admin\Screens\Settings\SettingsScreen::class );
		}
		$redirected_to   = null;
		$redirect_filter = static function ( string $location ) use ( &$redirected_to ) {
			$redirected_to = $location;
			return false;
		};
		$original_get    = $_GET;
		$original_post   = $_POST;

		try {
			add_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
			add_filter( 'wp_redirect', $redirect_filter );
			set_current_screen( 'front' );

			// Customer lacks capability -> no redirect.
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
			$_GET = [
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => 'woocommerce_payments',
			];
			$this->sut->maybe_redirect_classic_settings();
			$this->assertNull( $redirected_to );

			// Admin with non-empty POST -> no redirect.
			wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
			$_POST = [ 'save' => '1' ];
			$this->sut->maybe_redirect_classic_settings();
			$this->assertNull( $redirected_to );
			$_POST = [];

			// Admin with non-matching GET -> no redirect.
			$_GET = [ 'page' => 'other' ];
			$this->sut->maybe_redirect_classic_settings();
			$this->assertNull( $redirected_to );

			// Admin with matching GET -> redirects to modernized settings screen.
			$_GET = [
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => 'woocommerce_payments',
			];
			$this->sut->maybe_redirect_classic_settings();
			$this->assertSame(
				admin_url( 'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments' ),
				$redirected_to
			);
		} finally {
			remove_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
			remove_filter( 'wp_redirect', $redirect_filter );
			$_GET  = $original_get;
			$_POST = $original_post;
			set_current_screen( 'front' );
		}
	}

	public function test_enqueue_scripts_registers_subpage_route_when_available(): void {
		if ( ! function_exists( 'wp_register_script_module' ) ) {
			$this->markTestSkipped( 'Requires WordPress Script Modules API.' );
		}

		$GLOBALS['wcpay_test_registered_routes'] = [];
		require_once __DIR__ . '/fixtures/settings-screen-route-stub.php';

		$module_paths = [
			WCPAY_ABSPATH . 'dist/settings-screen-modules/settings-screen-route.asset.php',
			WCPAY_ABSPATH . 'dist/settings-screen-modules/settings-screen-stage.asset.php',
		];

		try {
			$this->with_module_assets(
				$module_paths,
				function () use ( $module_paths ): void {
					foreach ( $module_paths as $path ) {
						if ( file_exists( $path ) ) {
							unlink( $path );
						}
					}
					$this->sut->enqueue_scripts();
					$this->assertSame( [], $GLOBALS['wcpay_test_registered_routes'] );

					foreach ( $module_paths as $path ) {
						file_put_contents( $path, "<?php return [ 'dependencies' => [ 'wp-element' ], 'module_dependencies' => [], 'version' => 'test' ];\n" );
					}
					$this->sut->enqueue_scripts();
					$this->assertSame(
						[
							[
								'/settings/payments/woopayments/$subpage',
								'wcpay-settings-screen/stage',
								'wcpay-settings-screen/route',
							],
						],
						$GLOBALS['wcpay_test_registered_routes']
					);
				}
			);
		} finally {
			unset( $GLOBALS['wcpay_test_registered_routes'] );
			wp_dequeue_script( 'wcpay-settings-screen' );
			wp_deregister_script( 'wcpay-settings-screen' );
			wp_dequeue_style( 'wcpay-settings-screen' );
			wp_deregister_style( 'wcpay-settings-screen' );
		}
	}

	private function stub_settings_route( callable $callback, $methods = 'GET' ): void {
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				'methods'             => $methods,
				'permission_callback' => '__return_true',
				'callback'            => $callback,
			],
			true
		);
	}

	private function with_module_assets( array $paths, callable $callback ): void {
		$backups     = [];
		$created_dir = false;
		$dir         = dirname( $paths[0] );

		try {
			if ( ! is_dir( $dir ) ) {
				mkdir( $dir, 0777, true );
				$created_dir = true;
			}
			foreach ( $paths as $path ) {
				if ( file_exists( $path ) ) {
					$backups[ $path ] = file_get_contents( $path );
				}
			}

			$callback();
		} finally {
			foreach ( $paths as $path ) {
				if ( isset( $backups[ $path ] ) ) {
					file_put_contents( $path, $backups[ $path ] );
				} elseif ( file_exists( $path ) ) {
					unlink( $path );
				}
			}
			if ( $created_dir && is_dir( $dir ) && [] === array_diff( scandir( $dir ), [ '.', '..' ] ) ) {
				rmdir( $dir );
			}
		}
	}
	private function create_config() {
		return new class() {
			/**
			 * Merged config.
			 *
			 * @var array
			 */
			public $merged = [];

			public function merge( array $config ) {
				$this->merged = $config;
				return $this;
			}
		};
	}

	private function get_fields_in_cards( $config ): array {
		$collect = static function ( array $entries ) use ( &$collect ): array {
			$ids = [];
			foreach ( $entries as $entry ) {
				if ( is_array( $entry ) && isset( $entry['children'] ) ) {
					$ids = array_merge( $ids, $collect( $entry['children'] ) );
				} else {
					$ids[] = is_array( $entry ) ? $entry['id'] : $entry;
				}
			}
			return $ids;
		};
		return $collect( $config->merged['form']['fields'] );
	}
}
