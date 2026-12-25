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
						array_merge(
							[
								'is_debug_log_enabled' => (bool) get_option( 'wcpay_settings_screen_test', false ),
								'deposit_schedule_monthly_anchor' => '15',
								'payment_request_button_border_radius' => '8',
							],
							get_option( 'wcpay_settings_screen_test_settings', [] )
						)
					),
				],
				[
					'methods'             => 'POST',
					'permission_callback' => '__return_true',
					'callback'            => static function ( $request ) {
						update_option( 'wcpay_settings_screen_test', $request['is_debug_log_enabled'] );
						// The existing route wraps the record in a second response.
						return new WP_REST_Response(
							new WP_REST_Response(
								[
									'is_debug_log_enabled' => (bool) $request['is_debug_log_enabled'],
									'deposit_schedule_monthly_anchor' => '15',
								]
							)
						);
					},
				],
			],
			true
		);
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = $this->previous_server;
		delete_option( 'wcpay_settings_screen_test' );
		delete_option( 'wcpay_settings_screen_test_settings' );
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

		$request = new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_query_params( [ 'id' => 'cheque' ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'is_debug_log_enabled'                 => true,
				'deposit_schedule_monthly_anchor'      => 15,
				'payment_request_button_border_radius' => 8,
				'decline_on_avs_failure'               => false,
				'id'                                   => 'woopayments',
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
				'deposit_schedule_monthly_anchor'      => 15,
				'payment_request_button_border_radius' => 0,
				'account_statement_descriptor'         => '123',
				'decline_on_avs_failure'               => false,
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

	public function test_head_request_reads_without_writing(): void {
		$methods = [];
		$this->stub_settings_route(
			static function ( $request ) use ( &$methods ) {
				$methods[] = $request->get_method();
				return new WP_REST_Response( [ 'is_debug_log_enabled' => false ] );
			},
			[ 'GET', 'POST' ]
		);

		$request = new WP_REST_Request( 'HEAD', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_query_params( [ 'is_debug_log_enabled' => true ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'GET' ], $methods );
	}

	public function test_save_returns_post_response_without_follow_up_get(): void {
		$methods         = [];
		$received_params = null;
		$this->stub_settings_route(
			static function ( $request ) use ( &$methods, &$received_params ) {
				$methods[]       = $request->get_method();
				$received_params = $request->get_body_params();
				update_option( 'wcpay_settings_screen_test', $request['is_debug_log_enabled'] );
				return new WP_REST_Response(
					new WP_REST_Response(
						[
							'is_debug_log_enabled' => (bool) $request['is_debug_log_enabled'],
							'deposit_schedule_monthly_anchor' => '15',
						]
					)
				);
			},
			[ 'GET', 'POST' ]
		);

		update_option( 'wcpay_settings_screen_test', false );
		$request = new WP_REST_Request( 'PUT', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'id'                   => 'woopayments',
					'is_debug_log_enabled' => true,
				]
			)
		);

		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'POST' ], $methods );
		$this->assertSame( [ 'is_debug_log_enabled' => true ], $received_params );
		$this->assertSame(
			[
				'is_debug_log_enabled'            => true,
				'deposit_schedule_monthly_anchor' => 15,
				'decline_on_avs_failure'          => false,
				'id'                              => 'woopayments',
			],
			$response->get_data()
		);
		$this->assertTrue( (bool) get_option( 'wcpay_settings_screen_test' ) );
	}

	public function test_record_includes_decline_on_avs_failure_from_account_cache(): void {
		$original_cache = WC_Payments::get_database_cache()->get( \WCPay\Database_Cache::ACCOUNT_KEY, true );
		$this->stub_settings_route(
			static fn() => new WP_REST_Response( [ 'current_protection_level' => 'basic' ] ),
			'GET'
		);

		try {
			WC_Payments::get_database_cache()->add(
				\WCPay\Database_Cache::ACCOUNT_KEY,
				[
					'fraud_mitigation_settings' => [
						'avs_check_enabled' => true,
					],
				]
			);

			$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );
			$this->assertSame( 200, $response->get_status() );
			$this->assertTrue( $response->get_data()['decline_on_avs_failure'] );

			WC_Payments::get_database_cache()->add(
				\WCPay\Database_Cache::ACCOUNT_KEY,
				[
					'fraud_mitigation_settings' => [
						'avs_check_enabled' => false,
					],
				]
			);

			$cleared_response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );
			$this->assertSame( 200, $cleared_response->get_status() );
			$this->assertFalse( $cleared_response->get_data()['decline_on_avs_failure'] );
		} finally {
			if ( null === $original_cache ) {
				WC_Payments::get_database_cache()->delete( \WCPay\Database_Cache::ACCOUNT_KEY );
			} else {
				WC_Payments::get_database_cache()->add( \WCPay\Database_Cache::ACCOUNT_KEY, $original_cache );
			}
		}
	}

	public function test_save_returns_real_controller_validation_errors_with_readable_messages(): void {
		$GLOBALS['wp_rest_server'] = new WP_REST_Server();
		do_action( 'rest_api_init' );
		$this->sut->register_routes();

		$gateway = WC_Payments::get_gateway();
		$before  = $gateway->get_option( 'manual_capture' );

		$descriptor_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$descriptor_request->set_body_params( [ 'account_statement_descriptor' => 'ABC' ] );
		$descriptor_response = rest_do_request( $descriptor_request );

		$this->assertSame( 400, $descriptor_response->get_status() );
		$this->assertSame( 'rest_invalid_param', $descriptor_response->get_data()['code'] );
		$this->assertStringContainsString( 'Customer bank statement is invalid', $descriptor_response->get_data()['message'] );
		$this->assertStringContainsString( "' \" * < >", $descriptor_response->get_data()['message'] );
		$this->assertStringNotContainsString( 'account_statement_descriptor', $descriptor_response->get_data()['message'] );
		$this->assertArrayHasKey( 'account_statement_descriptor', $descriptor_response->get_data()['data']['params'] );

		$phone_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$phone_request->set_body_params( [ 'account_business_support_phone' => 'not-a-phone' ] );
		$phone_response = rest_do_request( $phone_request );

		$this->assertSame( 400, $phone_response->get_status() );
		$this->assertSame( 'rest_invalid_param', $phone_response->get_data()['code'] );
		$this->assertSame( 'Support phone number: Error: Invalid phone number: not-a-phone', $phone_response->get_data()['message'] );
		$this->assertSame( $before, $gateway->get_option( 'manual_capture' ) );
	}

	public function test_denies_customers(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );

		$this->assertSame( 403, $response->get_status() );
	}

	public function test_save_preserves_plain_server_error_status_and_message(): void {
		$this->stub_settings_route(
			static function () {
				$response = new WP_REST_Response(
					[
						'server_error' => 'Account update rejected',
						'field'        => 'account_business_support_phone',
						'status'       => 'ignored',
					],
					400
				);
				$response->header( 'Retry-After', '30' );
				return $response;
			},
			'POST'
		);

		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$request->set_body_params( [ 'account_business_support_phone' => 'invalid' ] );

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( '30', $response->get_headers()['Retry-After'] ?? null );
		$this->assertSame( 'wcpay_server_error', $response->get_data()['code'] );
		$this->assertSame( 'Account update rejected', $response->get_data()['message'] );
		$this->assertSame(
			[
				'field'  => 'account_business_support_phone',
				'status' => 400,
			],
			$response->get_data()['data']
		);
	}

	public function test_save_skips_blank_or_non_string_param_messages_and_preserves_non_array_errors(): void {
		$this->stub_settings_route(
			static function () {
				return new WP_REST_Response( 'Service unavailable', 503 );
			},
			'POST'
		);

		$non_array_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$non_array_request->set_body_params( [ 'is_debug_log_enabled' => true ] );
		$non_array_response = rest_do_request( $non_array_request );

		$this->assertSame( 503, $non_array_response->get_status() );
		$this->assertSame( 'Service unavailable', $non_array_response->get_data() );

		$this->stub_settings_route(
			static function () {
				return new WP_REST_Response(
					[
						'code'    => 'rest_invalid_param',
						'message' => 'Invalid parameter(s): account_statement_descriptor',
						'data'    => [
							'status' => 400,
							'params' => [
								'blank'      => '   ',
								'non_string' => [ 'ignored' ],
								'account_statement_descriptor' => 'Too short.',
							],
						],
					],
					400
				);
			},
			'POST'
		);

		$mixed_params_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$mixed_params_request->set_body_params( [ 'account_statement_descriptor' => 'A' ] );
		$mixed_params_response = rest_do_request( $mixed_params_request );

		$this->assertSame( 400, $mixed_params_response->get_status() );
		$this->assertSame( 'Customer bank statement: Too short.', $mixed_params_response->get_data()['message'] );
	}

	public function test_preserves_custom_status_headers_and_error_data_from_delegated_route(): void {
		$this->stub_settings_route(
			static function () {
				$response = new WP_REST_Response( [ 'is_debug_log_enabled' => true ], 202 );
				$response->header( 'X-WCPay-Accepted', '1' );
				return $response;
			},
			'POST'
		);

		$save_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$save_request->set_body_params( [ 'is_debug_log_enabled' => true ] );
		$save_response = rest_do_request( $save_request );

		$this->assertSame( 202, $save_response->get_status() );
		$this->assertSame( '1', $save_response->get_headers()['X-WCPay-Accepted'] ?? null );
		$this->assertSame( 'woopayments', $save_response->get_data()['id'] );

		$this->stub_settings_route(
			static function () {
				$response = new WP_REST_Response(
					[
						'code'    => 'rate_limited',
						'message' => 'Too many requests',
						'data'    => [
							'status'      => 429,
							'retry_after' => 45,
						],
					],
					429
				);
				$response->header( 'Retry-After', '45' );
				return $response;
			},
			'POST'
		);

		$error_response = rest_do_request( $save_request );
		$this->assertSame( 429, $error_response->get_status() );
		$this->assertSame( '45', $error_response->get_headers()['Retry-After'] ?? null );
		$this->assertSame( 'rate_limited', $error_response->get_data()['code'] );
		$this->assertSame(
			[
				'status'      => 429,
				'retry_after' => 45,
			],
			$error_response->get_data()['data']
		);
	}

	public function test_returns_error_when_settings_route_fails(): void {
		$this->stub_settings_route(
			static fn() => new WP_Error( 'wcpay_test_error', 'Boom', [ 'status' => 500 ] ),
			[ 'GET', 'POST' ]
		);

		$get_response = rest_do_request( new WP_REST_Request( 'GET', '/wc/v3/payments/settings-dataform/woopayments' ) );
		$this->assertSame( 500, $get_response->get_status() );
		$this->assertSame( 'wcpay_test_error', $get_response->get_data()['code'] );

		$save_request = new WP_REST_Request( 'POST', '/wc/v3/payments/settings-dataform/woopayments' );
		$save_request->set_body_params( [ 'is_debug_log_enabled' => true ] );
		$save_response = rest_do_request( $save_request );
		$this->assertSame( 500, $save_response->get_status() );
		$this->assertSame( 'wcpay_test_error', $save_response->get_data()['code'] );
	}

	/**
	 * @testWith [null]
	 *           ["woopay"]
	 *           ["payment_request"]
	 *           ["amazon_pay"]
	 */
	public function test_view_config_places_every_field_in_expected_top_level_or_card_slot( ?string $method ): void {
		$config = null === $method
			? $this->sut->get_view_config( $this->create_config() )
			: $this->sut->get_subpage_view_config( $this->create_config(), $method );
		$top    = [];
		$cards  = [];
		foreach ( $config->merged['form']['fields'] as $entry ) {
			if ( is_array( $entry ) && 'card' === ( $entry['layout']['type'] ?? null ) ) {
				$cards = array_merge( $cards, $this->collect_field_ids( $entry['children'] ?? [] ) );
			} else {
				$top[] = is_array( $entry ) ? $entry['id'] : $entry;
			}
		}

		$this->assertSame( null === $method ? [ 'test_account_notice', 'account_status_notice' ] : [], $top );
		$all       = array_merge( $top, $cards );
		$field_ids = array_column(
			null === $method ? $this->sut->get_fields() : $this->sut->get_subpage_fields( $method ),
			'id'
		);

		$this->assertNotEmpty( $field_ids );
		sort( $all );
		sort( $field_ids );
		$this->assertSame( $field_ids, $all );
	}

	public function test_subpage_helpers_ignore_unknown_methods_and_filters(): void {
		$this->assertSame( [], $this->sut->get_subpage_fields( 'unknown' ) );
		$config = $this->create_config();
		$this->assertSame( $config, $this->sut->get_subpage_view_config( $config, 'unknown' ) );
		$this->assertSame( $config, $this->sut->get_subpage_view_config( $config, [ 'name' => 'woopayments/unknown' ] ) );
		$this->assertSame( $config, $this->sut->get_subpage_view_config( $config ) );
	}

	/**
	 * @dataProvider provide_subpage_expected_fields
	 */
	public function test_subpage_fields_match_expected_layout( string $method, array $expected_cards ): void {
		$original_cache = WC_Payments::get_database_cache()->get( \WCPay\Database_Cache::ACCOUNT_KEY, true );
		$original_flag  = get_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME );
		WC_Payments::get_database_cache()->add(
			\WCPay\Database_Cache::ACCOUNT_KEY,
			[ 'platform_checkout_eligible' => true ]
		);
		update_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );

		try {
			$expected_fields = array_merge( ...array_values( $expected_cards ) );
			$field_ids       = array_column( $this->sut->get_subpage_fields( $method ), 'id' );
			$this->assertSame( $expected_fields, $field_ids );

			$config       = $this->sut->get_subpage_view_config( $this->create_config(), $method );
			$actual_cards = [];
			foreach ( $config->merged['form']['fields'] as $card ) {
				$actual_cards[ $card['id'] ] = $this->collect_field_ids( $card['children'] ?? [] );
			}
			$this->assertSame( $expected_cards, $actual_cards );
		} finally {
			if ( false === $original_flag ) {
				delete_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME );
			} else {
				update_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, $original_flag );
			}
			if ( null === $original_cache ) {
				WC_Payments::get_database_cache()->delete( \WCPay\Database_Cache::ACCOUNT_KEY );
			} else {
				WC_Payments::get_database_cache()->add( \WCPay\Database_Cache::ACCOUNT_KEY, $original_cache );
			}
		}
	}

	public function provide_subpage_expected_fields(): array {
		return [
			'woopay'          => [
				'woopay',
				[
					'placement'    => [
						'woopay_placement_description',
						'woopay_on_product',
						'woopay_on_cart',
						'woopay_on_checkout',
					],
					'appearance'   => [
						'woopay_store_logo',
						'is_woopay_global_theme_support_enabled',
						'woopay_custom_message',
						'woopay_checkout_preview',
					],
					'button-style' => [
						'woopay_button_style_description',
						'payment_request_button_type',
						'payment_request_button_size',
						'payment_request_button_theme',
						'payment_request_button_border_radius',
						'button_preview',
					],
				],
			],
			'payment_request' => [
				'payment_request',
				[
					'placement'    => [
						'payment_request_placement_description',
						'payment_request_on_product',
						'payment_request_on_cart',
						'payment_request_on_checkout',
					],
					'button-style' => [
						'payment_request_button_style_description',
						'payment_request_button_type',
						'payment_request_button_size',
						'payment_request_button_theme',
						'payment_request_button_border_radius',
						'button_preview',
					],
				],
			],
			'amazon_pay'      => [
				'amazon_pay',
				[
					'placement'    => [
						'amazon_pay_placement_description',
						'amazon_pay_on_product',
						'amazon_pay_on_cart',
						'amazon_pay_on_checkout',
					],
					'button-style' => [
						'amazon_pay_button_style_description',
						'payment_request_button_size',
						'button_preview',
					],
				],
			],
		];
	}

	public function test_woopay_subpage_omits_button_style_when_woopay_express_checkout_is_disabled(): void {
		$original_cache = WC_Payments::get_database_cache()->get( \WCPay\Database_Cache::ACCOUNT_KEY, true );
		$original_flag  = get_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME );
		WC_Payments::get_database_cache()->add(
			\WCPay\Database_Cache::ACCOUNT_KEY,
			[ 'platform_checkout_eligible' => true ]
		);
		update_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '0' );

		try {
			$field_ids = array_column( $this->sut->get_subpage_fields( 'woopay' ), 'id' );
			$this->assertNotContains( 'woopay_button_style_description', $field_ids );
			$this->assertNotContains( 'payment_request_button_type', $field_ids );
			$this->assertNotContains( 'button_preview', $field_ids );

			$config   = $this->sut->get_subpage_view_config( $this->create_config(), 'woopay' );
			$card_ids = array_column( $config->merged['form']['fields'], 'id' );
			$this->assertSame( [ 'placement', 'appearance' ], $card_ids );
		} finally {
			if ( false === $original_flag ) {
				delete_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME );
			} else {
				update_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, $original_flag );
			}
			if ( null === $original_cache ) {
				WC_Payments::get_database_cache()->delete( \WCPay\Database_Cache::ACCOUNT_KEY );
			} else {
				WC_Payments::get_database_cache()->add( \WCPay\Database_Cache::ACCOUNT_KEY, $original_cache );
			}
		}
	}

	public function test_save_merges_per_method_express_location_booleans_without_overwriting_other_methods(): void {
		$gateway           = WC_Payments::get_gateway();
		$original_product  = $gateway->get_option( 'express_checkout_product_methods' );
		$original_cart     = $gateway->get_option( 'express_checkout_cart_methods' );
		$original_checkout = $gateway->get_option( 'express_checkout_checkout_methods' );

		try {
			$gateway->update_option( 'express_checkout_product_methods', [ 'woopay', 'amazon_pay' ] );
			$gateway->update_option( 'express_checkout_cart_methods', [ 'woopay' ] );
			$gateway->update_option( 'express_checkout_checkout_methods', [ 'woopay', 'amazon_pay' ] );

			$this->stub_settings_route(
				static function ( $request ) use ( $gateway ) {
					foreach ( [ 'product', 'cart', 'checkout' ] as $location ) {
						$key = "express_checkout_{$location}_methods";
						if ( $request->has_param( $key ) ) {
							$gateway->update_option( $key, $request->get_param( $key ) );
						}
					}
					return new WP_REST_Response(
						[
							'express_checkout_product_methods'  => $gateway->get_option( 'express_checkout_product_methods', [] ),
							'express_checkout_cart_methods'     => $gateway->get_option( 'express_checkout_cart_methods', [] ),
							'express_checkout_checkout_methods' => $gateway->get_option( 'express_checkout_checkout_methods', [] ),
						]
					);
				},
				[ 'GET', 'POST' ]
			);

			// Sub-page 1 disables Amazon Pay on product page (string 'false' must sanitize to false) and enables it on cart.
			$amazon_save = new WP_REST_Request( 'PUT', '/wc/v3/payments/settings-dataform/woopayments' );
			$amazon_save->set_body_params(
				[
					'amazon_pay_on_product' => 'false',
					'amazon_pay_on_cart'    => true,
				]
			);
			$amazon_response = rest_do_request( $amazon_save );
			$this->assertSame( 200, $amazon_response->get_status() );
			$this->assertSame( [ 'woopay' ], $amazon_response->get_data()['express_checkout_product_methods'] );
			$this->assertSame( [ 'woopay', 'amazon_pay' ], $amazon_response->get_data()['express_checkout_cart_methods'] );
			$this->assertFalse( $amazon_response->get_data()['amazon_pay_on_product'] );
			$this->assertTrue( $amazon_response->get_data()['amazon_pay_on_cart'] );
			$this->assertTrue( $amazon_response->get_data()['woopay_on_product'] );

			// Sub-page 2 disables WooPay on product and checkout without reverting Amazon Pay on product or cart.
			$woopay_save = new WP_REST_Request( 'PUT', '/wc/v3/payments/settings-dataform/woopayments' );
			$woopay_save->set_body_params(
				[
					'woopay_on_product'  => false,
					'woopay_on_checkout' => false,
				]
			);
			$woopay_response = rest_do_request( $woopay_save );
			$this->assertSame( 200, $woopay_response->get_status() );
			$this->assertSame( [], $woopay_response->get_data()['express_checkout_product_methods'] );
			$this->assertSame( [ 'woopay', 'amazon_pay' ], $woopay_response->get_data()['express_checkout_cart_methods'] );
			$this->assertSame( [ 'amazon_pay' ], $woopay_response->get_data()['express_checkout_checkout_methods'] );
			$this->assertFalse( $woopay_response->get_data()['amazon_pay_on_product'] );
			$this->assertFalse( $woopay_response->get_data()['woopay_on_product'] );
			$this->assertFalse( $woopay_response->get_data()['woopay_on_checkout'] );
			$this->assertTrue( $woopay_response->get_data()['amazon_pay_on_checkout'] );

			// Sending both an explicit location list and a per-method boolean merges onto the provided list.
			$combined_save = new WP_REST_Request( 'PUT', '/wc/v3/payments/settings-dataform/woopayments' );
			$combined_save->set_body_params(
				[
					'express_checkout_cart_methods' => [ 'woopay' ],
					'payment_request_on_cart'       => true,
				]
			);
			$combined_response = rest_do_request( $combined_save );
			$this->assertSame( 200, $combined_response->get_status() );
			$this->assertSame( [ 'woopay', 'payment_request' ], $combined_response->get_data()['express_checkout_cart_methods'] );
		} finally {
			$gateway->update_option( 'express_checkout_product_methods', $original_product );
			$gateway->update_option( 'express_checkout_cart_methods', $original_cart );
			$gateway->update_option( 'express_checkout_checkout_methods', $original_checkout );
		}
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

	/**
	 * @dataProvider provider_payout_intervals_by_country
	 */
	public function test_get_fields_payout_intervals_by_country( string $country, array $expected_intervals ): void {
		$original_gateway = WC_Payments::get_gateway();
		$mock_gateway     = $this->createMock( \WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'get_option' )->with( 'account_country' )->willReturn( $country );
		try {
			WC_Payments::set_gateway( $mock_gateway );
			$fields   = array_column( $this->sut->get_fields(), null, 'id' );
			$elements = array_column( $fields['deposit_schedule_interval']['elements'], 'value' );

			$this->assertSame( $expected_intervals, $elements );
		} finally {
			WC_Payments::set_gateway( $original_gateway );
		}
	}

	public function provider_payout_intervals_by_country(): array {
		return [
			'US includes daily' => [ 'US', [ 'daily', 'weekly', 'monthly' ] ],
			'JP omits daily'    => [ 'JP', [ 'weekly', 'monthly' ] ],
		];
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
		$this->assertSame( 15, has_action( 'admin_init', [ $service_enabled, 'maybe_redirect_classic_settings' ] ) );
		$this->assertNotFalse( has_filter( 'wcpay_js_settings', [ $service_enabled, 'add_js_settings' ] ) );

		foreach ( SettingsScreenService::EXPRESS_SUBPAGES as $method => $path ) {
			$entity_name = 'woopayments/' . $path;
			$hook        = 'get_entity_view_config_woo_settings_payments_' . $entity_name;
			$this->assertNotFalse( has_filter( $hook, [ $service_enabled, 'get_subpage_view_config' ] ) );
			$filtered = apply_filters(
				$hook,
				$this->create_config(),
				[
					'kind' => 'woo_settings_payments',
					'name' => $entity_name,
				]
			);
			$expected = array_column( $service_enabled->get_subpage_fields( $method ), 'id' );
			$this->assertSame( $expected, $this->collect_field_ids( $filtered->merged['form']['fields'] ), "Filter {$hook} should populate cards for {$method}." );
			remove_filter( $hook, [ $service_enabled, 'get_subpage_view_config' ] );
		}

		$fraud_hook = 'get_entity_view_config_woo_settings_payments_woopayments/fraud-protection';
		$this->assertNotFalse( has_filter( $fraud_hook, [ $service_enabled, 'get_fraud_protection_view_config' ] ) );
		$fraud_filtered = apply_filters( $fraud_hook, $this->create_config() );
		$this->assertSame(
			[ 'fraud_prevention_proxy_support', 'advanced_fraud_protection_settings' ],
			$this->collect_field_ids( $fraud_filtered->merged['form']['fields'] )
		);
		remove_filter( $fraud_hook, [ $service_enabled, 'get_fraud_protection_view_config' ] );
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

	public function test_enqueue_scripts_checks_capability_and_built_assets(): void {
		$action_handle = null;
		add_action(
			'wcpay_settings_screen_register_scripts',
			static function ( string $handle ) use ( &$action_handle ): void {
				$action_handle = $handle;
			}
		);

		$js_path    = WCPAY_ABSPATH . 'dist/settings-screen.js';
		$asset_path = WCPAY_ABSPATH . 'dist/settings-screen.asset.php';
		$css_path   = WCPAY_ABSPATH . 'dist/settings-screen.css';

		try {
			$this->with_module_assets(
				[ $js_path, $asset_path, $css_path ],
				function () use ( &$action_handle, $js_path, $asset_path, $css_path ): void {
					foreach ( [ $js_path, $asset_path, $css_path ] as $path ) {
						if ( file_exists( $path ) ) {
							unlink( $path );
						}
					}

					// Without built assets, nothing is enqueued even for administrators.
					wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
					$this->sut->enqueue_scripts();
					$this->assertNull( $action_handle );
					$this->assertFalse( wp_script_is( 'wcpay-settings-screen', 'enqueued' ) );
					$this->assertFalse( wp_style_is( 'wcpay-settings-screen', 'enqueued' ) );

					// Create built assets and verify capability gating.
					file_put_contents( $js_path, '' );
					file_put_contents( $asset_path, "<?php return [ 'dependencies' => [], 'version' => 'test' ];\n" );
					file_put_contents( $css_path, '' );

					wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
					$this->sut->enqueue_scripts();
					$this->assertNull( $action_handle );

					wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
					$this->sut->enqueue_scripts();
					$this->assertSame( 'wcpay-settings-screen', $action_handle );
					$this->assertTrue( wp_script_is( 'wcpay-settings-screen', 'enqueued' ) );
					$this->assertTrue( wp_style_is( 'wcpay-settings-screen', 'enqueued' ) );
					$localized = wp_scripts()->get_data( 'wcpay-settings-screen', 'data' );
					$this->assertIsString( $localized );
					// Decode the localized JSON so assertions work on WP 6.0, which escapes slashes; can simplify once the WP floor rises.
					$this->assertSame( 1, preg_match( '/var wcpaySettingsScreenConfig = (\{.*\});/', $localized, $matches ) );
					$config = json_decode( $matches[1], true );
					$this->assertIsArray( $config );
					$this->assertSame( 'woo_settings_payments', $config['kind'] ?? null );
					$this->assertSame( 'woopayments', $config['recordId'] ?? null );
					$this->assertStringContainsString( '/payments/payouts', (string) ( $config['payoutsUrl'] ?? '' ) );
					$this->assertStringContainsString( '/payments/overview', (string) ( $config['overviewUrl'] ?? '' ) );
					$this->assertSame(
						[
							[
								'name'  => 'woopayments',
								'label' => 'WooPayments settings',
							],
							[
								'name'  => 'woopayments/woopay',
								'label' => 'WooPay',
							],
							[
								'name'  => 'woopayments/apple-pay-google-pay',
								'label' => 'Apple Pay / Google Pay',
							],
							[
								'name'  => 'woopayments/amazon-pay',
								'label' => 'Amazon Pay',
							],
							[
								'name'  => 'woopayments/fraud-protection',
								'label' => 'Advanced fraud protection',
							],
						],
						$config['entities'] ?? null
					);
				}
			);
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
	 *
	 * @param string $method The express checkout method.
	 */
	public function test_corner_radius_is_a_required_number_from_0_to_30( string $method ): void {
		$original_cache = WC_Payments::get_database_cache()->get( \WCPay\Database_Cache::ACCOUNT_KEY, true );
		$original_flag  = get_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME );
		WC_Payments::get_database_cache()->add(
			\WCPay\Database_Cache::ACCOUNT_KEY,
			[ 'platform_checkout_eligible' => true ]
		);
		update_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );

		try {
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
		} finally {
			if ( false === $original_flag ) {
				delete_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME );
			} else {
				update_option( \WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, $original_flag );
			}
			if ( null === $original_cache ) {
				WC_Payments::get_database_cache()->delete( \WCPay\Database_Cache::ACCOUNT_KEY );
			} else {
				WC_Payments::get_database_cache()->add( \WCPay\Database_Cache::ACCOUNT_KEY, $original_cache );
			}
		}
	}

	public function test_fraud_protection_view_config_places_every_field(): void {
		$config    = $this->sut->get_fraud_protection_view_config( $this->create_config() );
		$in_form   = $this->collect_field_ids( $config->merged['form']['fields'] );
		$field_ids = array_column( $this->sut->get_fraud_protection_fields(), 'id' );
		$this->assertSame( [ 'fraud_prevention_proxy_support', 'advanced_fraud_protection_settings' ], $field_ids );
		$this->assertSame( $field_ids, $in_form );
	}

	/**
	 * @dataProvider provide_classic_redirect_cases
	 */
	public function test_resolve_classic_redirect_url( array $query_params, ?string $expected_suffix ): void {
		$expected = null === $expected_suffix ? null : admin_url( $expected_suffix );

		$this->assertSame( $expected, SettingsScreenService::resolve_classic_redirect_url( $query_params ) );
	}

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
			'Amazon Pay customize'          => [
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
			'subscription disabled notice'  => [
				[
					'page'                        => 'wc-settings',
					'tab'                         => 'checkout',
					'section'                     => 'woocommerce_payments',
					'wcpay_subscription_disabled' => '1',
				],
				null,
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
				[ 'page' => 'other-page' ],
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

	/**
	 * @dataProvider provider_is_settings_screen_request
	 */
	public function test_is_settings_screen_request( array $query_params, bool $expected ): void {
		$this->assertSame( $expected, SettingsScreenService::is_settings_screen_request( $query_params ) );
	}

	public function provider_is_settings_screen_request(): array {
		return [
			'main page'              => [
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments',
				],
				true,
			],
			'sub-page'               => [
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments/fraud-protection',
				],
				true,
			],
			'other gateway'          => [
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/cheque',
				],
				false,
			],
			'similar prefix gateway' => [
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments-other',
				],
				false,
			],
			'different admin page'   => [
				[
					'page' => 'wc-settings',
					'p'    => '/settings/payments/woopayments',
				],
				false,
			],
			'missing path param'     => [
				[ 'page' => 'wc-settings-screen-wp-admin' ],
				false,
			],
			'non-string path param'  => [
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => [ '/settings/payments/woopayments' ],
				],
				false,
			],
		];
	}

	public function test_is_screen_available_and_add_js_settings(): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$this->load_settings_screen_stub();

		$disable_filter = static fn() => [];
		add_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );
		$this->assertFalse( SettingsScreenService::is_screen_available() );
		$this->assertSame( [ 'isSettingsScreenEnabled' => false ], $this->sut->add_js_settings( [] ) );
		$this->assertSame( 'not-an-array', $this->sut->add_js_settings( 'not-an-array' ) );
		remove_filter( 'woocommerce_admin_features', $disable_filter, PHP_INT_MAX );

		$enable_filter = $this->enable_settings_screen_feature();
		try {
			set_current_screen( 'front' );
			$this->assertTrue( SettingsScreenService::is_screen_available() );
			$this->assertSame(
				[
					'isSettingsScreenEnabled'   => true,
					'paymentMethodSettingsUrls' => [
						'woopay'          => admin_url( 'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/woopay' ),
						'payment_request' => admin_url( 'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/apple-pay-google-pay' ),
						'amazon_pay'      => admin_url( 'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/amazon-pay' ),
					],
				],
				$this->sut->add_js_settings( [] )
			);

			set_current_screen( 'dashboard' );
			if ( ! function_exists( 'woocommerce_routes_wc_settings_screen_wp_admin_render_page' ) ) {
				$this->assertFalse( SettingsScreenService::is_screen_available() );
				require_once WCPAY_ABSPATH . 'tests/fixtures/settings-screen/settings-screen-render-stub.php';
			}
			$this->assertTrue( SettingsScreenService::is_screen_available() );
		} finally {
			remove_filter( 'woocommerce_admin_features', $enable_filter, PHP_INT_MAX );
		}
	}

	/**
	 * @dataProvider provider_maybe_redirect_classic_settings
	 */
	public function test_maybe_redirect_classic_settings(
		string $role,
		bool $feature_enabled,
		bool $doing_ajax,
		array $get,
		array $post,
		?string $expected_path
	): void {
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		$this->load_settings_screen_stub();

		$redirected_to  = null;
		$feature_filter = $feature_enabled
			? $this->enable_settings_screen_feature()
			: static fn() => [];
		if ( ! $feature_enabled ) {
			add_filter( 'woocommerce_admin_features', $feature_filter, PHP_INT_MAX );
		}

		$ajax_filter = static fn() => $doing_ajax;
		add_filter( 'wp_doing_ajax', $ajax_filter, PHP_INT_MAX );

		$redirect_filter = static function ( string $location ) use ( &$redirected_to ) {
			$redirected_to = $location;
			return false;
		};
		add_filter( 'wp_redirect', $redirect_filter );

		try {
			set_current_screen( 'front' );
			if ( 'administrator' !== $role ) {
				wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			}
			$_GET  = $get;
			$_POST = $post;

			$this->sut->maybe_redirect_classic_settings();

			$expected = null === $expected_path ? null : admin_url( $expected_path );
			$this->assertSame( $expected, $redirected_to );
		} finally {
			remove_filter( 'woocommerce_admin_features', $feature_filter, PHP_INT_MAX );
			remove_filter( 'wp_doing_ajax', $ajax_filter, PHP_INT_MAX );
			remove_filter( 'wp_redirect', $redirect_filter );
		}
	}

	public function provider_maybe_redirect_classic_settings(): array {
		$main_query = [
			'page'    => 'wc-settings',
			'tab'     => 'checkout',
			'section' => 'woocommerce_payments',
		];

		return [
			'customer lacks capability' => [ 'customer', true, false, $main_query, [], null ],
			'ajax request ignored'      => [ 'administrator', true, true, $main_query, [], null ],
			'feature flag disabled'     => [ 'administrator', false, false, $main_query, [], null ],
			'post submission ignored'   => [ 'administrator', true, false, $main_query, [ 'save' => '1' ], null ],
			'non-matching get ignored'  => [ 'administrator', true, false, [ 'page' => 'other' ], [], null ],
			'matching get redirects'    => [ 'administrator', true, false, $main_query, [], 'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments' ],
		];
	}

	private function load_settings_screen_stub(): void {
		require_once WCPAY_ABSPATH . 'tests/fixtures/settings-screen/settings-screen-stub.php';
	}

	private function enable_settings_screen_feature(): callable {
		$filter = static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] );
		add_filter( 'woocommerce_admin_features', $filter, PHP_INT_MAX );
		return $filter;
	}

	public function test_enqueue_scripts_registers_subpage_route_when_available(): void {
		if ( ! function_exists( 'wp_register_script_module' ) ) {
			$this->markTestSkipped( 'Requires WordPress Script Modules API.' );
		}

		$routes_key      = 'woocommerce_routes_wc_settings_screen_wp_admin_routes';
		$had_routes      = array_key_exists( $routes_key, $GLOBALS );
		$original_routes = $GLOBALS[ $routes_key ] ?? null;
		// Matches WooCommerce Core's global used by woocommerce_routes_register_wc_settings_screen_wp_admin_route().
		$GLOBALS[ $routes_key ] = [];
		require_once WCPAY_ABSPATH . 'tests/fixtures/settings-screen/settings-screen-route-stub.php';

		$js_path      = WCPAY_ABSPATH . 'dist/settings-screen.js';
		$asset_path   = WCPAY_ABSPATH . 'dist/settings-screen.asset.php';
		$module_paths = [
			WCPAY_ABSPATH . 'dist/settings-screen-modules/settings-screen-route.asset.php',
			WCPAY_ABSPATH . 'dist/settings-screen-modules/settings-screen-stage.asset.php',
		];

		try {
			$this->with_module_assets(
				array_merge( [ $js_path, $asset_path ], $module_paths ),
				function () use ( $js_path, $asset_path, $module_paths, $routes_key ): void {
					file_put_contents( $js_path, '' );
					file_put_contents( $asset_path, "<?php return [ 'dependencies' => [], 'version' => 'test' ];\n" );
					foreach ( $module_paths as $path ) {
						if ( file_exists( $path ) ) {
							unlink( $path );
						}
					}
					$this->sut->enqueue_scripts();
					$this->assertSame( [], $GLOBALS[ $routes_key ] );

					wp_dequeue_script( 'wcpay-settings-screen' );
					wp_deregister_script( 'wcpay-settings-screen' );

					foreach ( $module_paths as $path ) {
						file_put_contents( $path, "<?php return [ 'dependencies' => [ 'wp-element' ], 'module_dependencies' => [], 'version' => 'test' ];\n" );
					}
					$this->sut->enqueue_scripts();
					$this->assertSame(
						[
							[
								'path'           => '/settings/payments/woopayments/$subpage',
								'content_module' => 'wcpay-settings-screen/stage',
								'route_module'   => 'wcpay-settings-screen/route',
							],
						],
						$GLOBALS[ $routes_key ]
					);
					$registered = wp_scripts()->registered['wcpay-settings-screen'] ?? null;
					$this->assertNotNull( $registered );
					$this->assertContains( 'wp-element', $registered->deps );
					$this->assertContains( 'wp-api-request', $registered->deps );
				}
			);
		} finally {
			if ( $had_routes ) {
				$GLOBALS[ $routes_key ] = $original_routes;
			} else {
				unset( $GLOBALS[ $routes_key ] );
			}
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
		$backups      = [];
		$created_dirs = [];

		try {
			foreach ( $paths as $path ) {
				$dir = dirname( $path );
				if ( ! is_dir( $dir ) ) {
					mkdir( $dir, 0777, true );
					$created_dirs[] = $dir;
				}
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
			foreach ( array_reverse( $created_dirs ) as $dir ) {
				if ( is_dir( $dir ) && [] === array_diff( scandir( $dir ), [ '.', '..' ] ) ) {
					rmdir( $dir );
				}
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

	private function collect_field_ids( array $entries ): array {
		$ids = [];
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) && isset( $entry['children'] ) ) {
				$ids = array_merge( $ids, $this->collect_field_ids( $entry['children'] ) );
			} else {
				$ids[] = is_array( $entry ) ? $entry['id'] : $entry;
			}
		}
		return $ids;
	}
}
