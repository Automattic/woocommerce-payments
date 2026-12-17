<?php
/**
 * Class SettingsScreenServiceTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\Service;

use WCPay\Internal\Service\SettingsScreenService;
use WCPAY_UnitTestCase;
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
						return new WP_REST_Response(
							array_merge(
								[ 'is_debug_log_enabled' => (bool) get_option( 'wcpay_settings_screen_test', false ) ],
								get_option( 'wcpay_settings_screen_test_settings', [] )
							)
						);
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
		delete_option( 'wcpay_settings_screen_test_settings' );
		parent::tearDown();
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
				'is_debug_log_enabled' => true,
				'id'                   => 'woopayments',
			],
			$response->get_data()
		);
	}

	public function test_read_returns_numeric_strings_of_integer_fields_as_integers(): void {
		update_option(
			'wcpay_settings_screen_test_settings',
			[
				'payment_request_button_border_radius' => '0',
				'deposit_schedule_monthly_anchor'      => '15',
				'account_statement_descriptor'         => '123',
			]
		);

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );

		$this->assertSame(
			[
				'is_debug_log_enabled'                 => false,
				'payment_request_button_border_radius' => 0,
				'deposit_schedule_monthly_anchor'      => 15,
				'account_statement_descriptor'         => '123',
				'id'                                   => 'woopayments',
			],
			$response->get_data()
		);
	}

	public function test_read_keeps_fractional_strings_of_integer_fields(): void {
		update_option( 'wcpay_settings_screen_test_settings', [ 'payment_request_button_border_radius' => '4.5' ] );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );

		$this->assertSame( '4.5', $response->get_data()['payment_request_button_border_radius'] );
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

	/**
	 * @testWith ["woopay"]
	 *           ["payment_request"]
	 *
	 * @param string $method The express checkout method.
	 */
	public function test_corner_radius_is_a_required_number_from_0_to_30( string $method ): void {
		$fields = array_column( $this->sut->get_subpage_fields( $method ), null, 'id' );

		$this->assertSame( 'integer', $fields['payment_request_button_border_radius']['type'] );
		$this->assertSame(
			[
				'required' => true,
				'min'      => 0,
				'max'      => 30,
			],
			$fields['payment_request_button_border_radius']['isValid']
		);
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
		];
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
