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

	/**
	 * Registers the settings route next to a stand-in for the existing settings route.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->previous_server     = $GLOBALS['wp_rest_server'];
		$GLOBALS['wp_rest_server'] = new WP_REST_Server();
		$this->sut                 = new SettingsScreenService();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Runs the WordPress REST lifecycle.
		do_action( 'rest_api_init' );
		$this->sut->register_routes();
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				[
					'methods'             => 'GET',
					'permission_callback' => '__return_true',
					'callback'            => function () {
						return new WP_REST_Response( [ 'is_debug_log_enabled' => (bool) get_option( 'wcpay_settings_screen_test', false ) ] );
					},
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
					'callback'            => function ( $request ) {
						update_option( 'wcpay_settings_screen_test', $request['is_debug_log_enabled'] );
						// The existing route wraps the record in a second response.
						return new WP_REST_Response( new WP_REST_Response( [ 'is_debug_log_enabled' => $request['is_debug_log_enabled'] ] ) );
					},
				],
			],
			true
		);
	}

	/**
	 * Restores the REST server.
	 */
	protected function tearDown(): void {
		$GLOBALS['wp_rest_server'] = $this->previous_server;
		delete_option( 'wcpay_settings_screen_test' );
		parent::tearDown();
	}

	public function test_entities_include_the_main_page(): void {
		$this->assertSame(
			[
				'woopayments' => 'WooPayments settings',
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
				'is_debug_log_enabled' => true,
				'id'                   => 'woopayments',
			],
			$response->get_data()
		);
	}

	/**
	 * @dataProvider provide_other_ids
	 */
	public function test_route_rejects_other_ids( string $id ): void {
		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/' . $id ) );

		$this->assertSame( 404, $response->get_status() );
	}

	public function provide_other_ids(): array {
		return [
			'other gateway' => [ 'other' ],
			'sub-page name' => [ 'woopayments-woopay' ],
		];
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
				'is_debug_log_enabled' => false,
				'id'                   => 'woopayments',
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

	public function test_save_keeps_fraud_rules_when_only_protection_level_changes(): void {
		$payload = null;
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				'methods'             => [ 'GET', 'POST' ],
				'permission_callback' => '__return_true',
				'callback'            => function ( $request ) use ( &$payload ) {
					if ( 'POST' === $request->get_method() ) {
						$payload = $request->get_params();
					}
					return new WP_REST_Response( [ 'advanced_fraud_protection_settings' => [ [ 'key' => 'existing-rule' ] ] ] );
				},
			],
			true
		);
		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_body_params( [ 'current_protection_level' => 'advanced' ] );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'advanced', $payload['current_protection_level'] );
		$this->assertSame( [ [ 'key' => 'existing-rule' ] ], $payload['advanced_fraud_protection_settings'] );
	}

	public function test_save_keeps_protection_level_when_only_fraud_rules_change(): void {
		$payload = null;
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				'methods'             => [ 'GET', 'POST' ],
				'permission_callback' => '__return_true',
				'callback'            => function ( $request ) use ( &$payload ) {
					if ( 'POST' === $request->get_method() ) {
						$payload = $request->get_params();
					}
					return new WP_REST_Response( [ 'current_protection_level' => 'advanced' ] );
				},
			],
			true
		);
		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_body_params( [ 'advanced_fraud_protection_settings' => [ [ 'key' => 'new-rule' ] ] ] );

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'advanced', $payload['current_protection_level'] );
		$this->assertSame( [ [ 'key' => 'new-rule' ] ], $payload['advanced_fraud_protection_settings'] );
	}

	public function test_view_config_places_every_field_in_a_card(): void {
		$in_cards = $this->get_fields_in_cards( $this->sut->get_view_config( $this->create_config() ) );
		// The payment methods control shows the express checkouts in its own tabs.
		$in_cards[] = 'is_payment_request_enabled';
		$field_ids  = array_column( $this->sut->get_fields(), 'id' );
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
			$expected_open = 'connection' !== $card['id'];
			$this->assertSame( $expected_open, $card['layout']['isOpened'], "Card {$card['id']} initial open state mismatch." );
		}
	}

	public function test_init_hooks_respects_feature_flag(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$disable_filter = static fn() => [];
		$enable_filter  = static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] );

		try {
			add_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );
			$this->assertFalse( SettingsScreenService::is_enabled() );

			$service_disabled = new SettingsScreenService();
			$service_disabled->init_hooks();
			$this->assertFalse( has_action( 'rest_api_init', [ $service_disabled, 'register_routes' ] ) );
			remove_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );

			add_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
			$this->assertTrue( SettingsScreenService::is_enabled() );

			$service_enabled = new SettingsScreenService();
			$service_enabled->init_hooks();
			$this->assertNotFalse( has_action( 'rest_api_init', [ $service_enabled, 'register_routes' ] ) );
			$this->assertNotFalse( has_action( 'wp_entity_fields_api_init', [ $service_enabled, 'register_entity_fields' ] ) );
			$this->assertNotFalse( has_filter( 'get_entity_view_config_woo_settings_payments_woopayments', [ $service_enabled, 'get_view_config' ] ) );
			$this->assertNotFalse( has_action( 'wc-settings-screen-wp-admin_init', [ $service_enabled, 'enqueue_scripts' ] ) );

			remove_action( 'rest_api_init', [ $service_enabled, 'register_routes' ] );
			remove_action( 'wp_entity_fields_api_init', [ $service_enabled, 'register_entity_fields' ] );
			remove_filter( 'get_entity_view_config_woo_settings_payments_woopayments', [ $service_enabled, 'get_view_config' ] );
			remove_action( 'wc-settings-screen-wp-admin_init', [ $service_enabled, 'enqueue_scripts' ] );
		} finally {
			remove_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );
			remove_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
		}
	}

	public function test_get_record_returns_error_when_settings_route_fails(): void {
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => new WP_Error( 'wcpay_test_error', 'Boom', [ 'status' => 500 ] ),
			],
			true
		);

		$get_response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );
		$this->assertSame( 500, $get_response->get_status() );
		$this->assertSame( 'wcpay_test_error', $get_response->get_data()['code'] );

		$save_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$save_request->set_body_params( [ 'current_protection_level' => 'advanced' ] );
		$save_response = rest_do_request( $save_request );
		$this->assertSame( 500, $save_response->get_status() );
		$this->assertSame( 'wcpay_test_error', $save_response->get_data()['code'] );
	}

	public function test_get_record_coerces_integer_fields(): void {
		register_rest_route(
			'wc/v3',
			'/payments/settings',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static fn() => new WP_REST_Response( [ 'deposit_schedule_monthly_anchor' => '15' ] ),
			],
			true
		);

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 15, $response->get_data()['deposit_schedule_monthly_anchor'] );
	}

	public function test_get_fields_omits_daily_payout_interval_for_japanese_accounts(): void {
		$original_gateway = WC_Payments::get_gateway();
		$mock_gateway     = $this->createMock( \WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'get_option' )->with( 'account_country' )->willReturn( 'JP' );
		try {
			WC_Payments::set_gateway( $mock_gateway );
			$fields   = array_column( $this->sut->get_fields(), null, 'id' );
			$elements = array_column( $fields['deposit_schedule_interval']['elements'], 'value' );

			$this->assertNotContains( 'daily', $elements );
			$this->assertSame( [ 'weekly', 'monthly' ], $elements );
		} finally {
			WC_Payments::set_gateway( $original_gateway );
		}
	}

	public function test_get_view_config_returns_non_mergeable_input_unchanged(): void {
		$this->assertNull( $this->sut->get_view_config( null ) );
		$this->assertSame( [ 'raw' => true ], $this->sut->get_view_config( [ 'raw' => true ] ) );
	}

	public function test_register_entity_fields_registers_with_and_without_built_module(): void {
		if ( ! class_exists( \WP_Entity_Fields_Registry::class ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$asset_path     = WCPAY_ABSPATH . 'dist/settings-screen-modules/settings-screen-fields.asset.php';
		$asset_backup   = null;
		$created_dir    = false;
		$dir            = dirname( $asset_path );
		$register       = [ $this->sut, 'register_entity_fields' ];
		$reset_registry = static function (): void {
			$ref = new \ReflectionProperty( \WP_Entity_Fields_Registry::class, 'instance' );
			$ref->setAccessible( true );
			$ref->setValue( null, null );
		};

		try {
			if ( file_exists( $asset_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local test fixture backup.
				$asset_backup = file_get_contents( $asset_path );
			} else {
				if ( ! is_dir( $dir ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Local test fixture directory.
					mkdir( $dir, 0777, true );
					$created_dir = true;
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local test fixture file.
				file_put_contents( $asset_path, "<?php return [ 'dependencies' => [], 'module_dependencies' => [], 'version' => 'test' ];\n" );
			}

			add_action( 'wp_entity_fields_api_init', $register );
			$reset_registry();
			$with_module = \WP_Entity_Fields_Registry::get_instance()->get_registered( 'woo_settings_payments', 'woopayments' );
			$this->assertNotEmpty( $with_module );

			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exercise missing-asset branch.
			unlink( $asset_path );
			$reset_registry();
			$without_module = \WP_Entity_Fields_Registry::get_instance()->get_registered( 'woo_settings_payments', 'woopayments' );
			$this->assertNotEmpty( $without_module );
		} finally {
			remove_action( 'wp_entity_fields_api_init', $register );
			$reset_registry();
			if ( null !== $asset_backup ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Restore original built asset.
				file_put_contents( $asset_path, $asset_backup );
			} elseif ( file_exists( $asset_path ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Remove temporary test fixture.
				unlink( $asset_path );
			}
			if ( $created_dir && is_dir( $dir ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove temporary test directory.
				@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	public function test_enqueue_scripts_checks_capability_and_enqueues_assets(): void {
		$action_handle = null;
		$listener      = static function ( string $handle ) use ( &$action_handle ): void {
			$action_handle = $handle;
		};
		add_action( 'wcpay_settings_screen_register_scripts', $listener );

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
			remove_action( 'wcpay_settings_screen_register_scripts', $listener );
			wp_dequeue_script( 'wcpay-settings-screen' );
			wp_deregister_script( 'wcpay-settings-screen' );
			wp_dequeue_style( 'wcpay-settings-screen' );
			wp_deregister_style( 'wcpay-settings-screen' );
		}
	}

	/**
	 * Creates a View Config container that records what's merged into it.
	 *
	 * @return object
	 */
	private function create_config() {
		return new class() {
			/**
			 * The merged config.
			 *
			 * @var array
			 */
			public $merged = [];

			/**
			 * Records the merged config.
			 *
			 * @param array $config The config.
			 */
			public function merge( array $config ) {
				$this->merged = $config;
				return $this;
			}
		};
	}

	/**
	 * Collects the IDs of the fields in a config's cards, including those inside groups such as the payout schedule row.
	 *
	 * @param object $config The View Config container.
	 * @return string[]
	 */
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
