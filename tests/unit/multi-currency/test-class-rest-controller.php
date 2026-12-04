<?php
/**
 * Class WCPay_Multi_Currency_Rest_Controller_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\Currency;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyAccountInterface;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyApiClientInterface;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyCacheInterface;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyLocalizationInterface;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\MultiCurrency\RestController;

/**
 * WC_REST_Payments_Tos_Controller unit tests.
 */
class WCPay_Multi_Currency_Rest_Controller_Tests extends WCPAY_UnitTestCase {

	/**
	 * Tested REST route.
	 */
	const ROUTE = '/wc/v3/payments/multi-currency';

	/**
	 * The system under test.
	 *
	 * @var RestController
	 */
	private $controller;

	/**
	 * Mock MultiCurrency.
	 *
	 * @var MultiCurrency|MockObject
	 */
	private $mock_multi_currency;

	/**
	 * The localization service.
	 *
	 * @var MultiCurrencyLocalizationInterface
	 */
	private $mock_localization_service;

	/**
	 * Mock available currencies.
	 *
	 * @var array An array of available currencies.
	 */
	private $mock_available_currencies = [];

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		// Set the user so that we can pass the authentication.
		wp_set_current_user( 1 );

		$mock_api_client   = $this->createMock( MultiCurrencyApiClientInterface::class );
		$mock_account      = $this->createMock( MultiCurrencyAccountInterface::class );
		$mock_localization = $this->createMock( MultiCurrencyLocalizationInterface::class );
		$mock_cache        = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_settings     = $this->createMock( WC_Payments_Settings_Service::class );

		$mock_account->method( 'is_provider_connected' )->willReturn( true );
		$mock_api_client->method( 'is_server_connected' )->willReturn( true );

		$mock_localization
			->method( 'get_currency_format' )
			->willReturn(
				[
					'currency_pos' => 'right_space',
					'num_decimals' => 2,
				]
			);

		$this->mock_multi_currency = $this->getMockBuilder( MultiCurrency::class )
			->setConstructorArgs( [ $mock_settings, $mock_api_client, $mock_account, $mock_localization, $mock_cache ] )
			->enableOriginalConstructor()
			->onlyMethods( [ 'get_available_currencies', 'get_public_config' ] )
			->getMock();

		$this->mock_multi_currency->expects( $this->any() )
			->method( 'get_available_currencies' )
			->willReturn( $this->get_mock_available_currencies() );

		$this->controller = new RestController( $this->mock_multi_currency );
	}

	/**
	 * Post-test teardown
	 */
	public function tear_down() {
		remove_all_filters( 'wcpay_multi_currency_available_currencies' );
		delete_option( '_wcpay_feature_mc_cache_optimized' );
		delete_option( 'wcpay_multi_currency_cache_recommendation_dismissed' );
		parent::tear_down();
	}

	public function test_get_store_currencies_gets_expected_response() {
		// Arrange: Create expected response.
		$expected = rest_ensure_response( $this->mock_multi_currency->get_store_currencies() );

		// Act: Get the store currencies.
		$response = $this->controller->get_store_currencies();

		// Assert: Confirm the response is what we expected.
		$this->assertEquals( $expected, $response );
	}

	/**
	 * This test is not possible to test correctly due to when MC is initialized it attempts to get the available currencies based on the
	 * WCPay server connection and account currencies. If there is not a valid JP connection, it just returns the store currency.
	 *
	 * We get the expected currencies, then delete the enabled currencies option, then set it again.
	 */
	public function test_update_enabled_currencies_updates_currencies() {
		// Arrange: Create expected response.
		$expected = rest_ensure_response( $this->mock_multi_currency->get_store_currencies() );

		// Arrange: Delete the enabled currencies option.
		delete_option( 'wcpay_multi_currency_enabled_currencies' );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/update-enabled-currencies' );
		$request->set_body_params(
			[
				'enabled' => [ 'USD' ],
			]
		);

		// Act: Update the enabled currencies.
		$response = $this->controller->update_enabled_currencies( $request );

		// Assert: Confirm the response is what we expected.
		$this->assertEquals( $expected, $response );
		$this->assertSame( [ 'USD' ], get_option( 'wcpay_multi_currency_enabled_currencies' ) );
	}

	public function test_update_enabled_currencies_throws_exception_on_unavailable_currency() {
		// Arrange: Set the currencies to use.
		$valid_currencies = [ 'USD' ];
		$error_currencies = [ 'EUR', 'GBP', 'banana' ];

		// Arrange: Set expected result.
		$error_message = 'Invalid currency passed to set_enabled_currencies: ' . implode( ', ', $error_currencies );
		$expected      = rest_ensure_response( new WP_Error( 500, $error_message ) );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/update-enabled-currencies' );
		$request->set_body_params(
			[
				'enabled' => array_merge( $valid_currencies, $error_currencies ),
			]
		);

		// Act: Attempt to update the enabled currencies.
		$response = $this->controller->update_enabled_currencies( $request );

		// Assert: Confirm the response is as expected.
		$this->assertSame( $expected->get_error_code(), $response->get_error_code() );
		$this->assertSame( $expected->get_error_message(), $response->get_error_message() );
	}

	public function test_get_single_currency_settings() {
		// Arrange: Add the single currency settings.
		update_option( 'wcpay_multi_currency_exchange_rate_usd', 'manual' );
		update_option( 'wcpay_multi_currency_manual_rate_usd', 2 );
		update_option( 'wcpay_multi_currency_price_rounding_usd', 1 );
		update_option( 'wcpay_multi_currency_price_charm_usd', 0 );

		// Arrange: Create expected response.
		$expected = rest_ensure_response( $this->mock_multi_currency->get_single_currency_settings( 'USD' ) );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'GET', self::ROUTE . '/currencies/USD' );
		$request->set_query_params(
			[
				'currency_code' => 'USD',
			]
		);

		// Act: Get the single currency settings.
		$response = $this->controller->get_single_currency_settings( $request );

		// Assert: Confirm the response is what we expected.
		$this->assertEquals( $expected, $response );
	}

	public function test_get_single_currency_settings_throws_exception_on_unavailable_currency() {
		// Arrange: Set expected result.
		$error_message = 'Invalid currency passed to get_single_currency_settings: AAA';
		$expected      = rest_ensure_response( new WP_Error( 500, $error_message ) );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'GET', self::ROUTE . '/currencies/AAA' );
		$request->set_query_params(
			[
				'currency_code' => 'AAA',
			]
		);

		// Act: Attempt to update the enabled currencies.
		$response = $this->controller->get_single_currency_settings( $request );

		// Assert: Confirm the response is as expected.
		$this->assertSame( $expected->get_error_code(), $response->get_error_code() );
		$this->assertSame( $expected->get_error_message(), $response->get_error_message() );
	}

	/**
	 * This test uses USD due to that's the only currency available to test with.
	 * This is due to when MC is initialized it attempts to get the available currencies based on the WCPay server
	 * connection and account currencies. If there is not a valid JP connection, it just returns the store currency.
	 */
	public function test_update_single_currency_settings() {
		// Arrange: Add the single currency settings.
		update_option( 'wcpay_multi_currency_exchange_rate_usd', 'manual' );
		update_option( 'wcpay_multi_currency_manual_rate_usd', 2 );
		update_option( 'wcpay_multi_currency_price_rounding_usd', 1 );
		update_option( 'wcpay_multi_currency_price_charm_usd', 0 );

		// Arrange: Create expected response.
		$expected = rest_ensure_response( $this->mock_multi_currency->get_single_currency_settings( 'USD' ) );

		// Arrange: Now remove all the options.
		delete_option( 'wcpay_multi_currency_exchange_rate_usd' );
		delete_option( 'wcpay_multi_currency_manual_rate_usd' );
		delete_option( 'wcpay_multi_currency_price_rounding_usd' );
		delete_option( 'wcpay_multi_currency_price_charm_usd' );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/currencies/USD' );
		$request->set_body_params(
			[
				'currency_code'      => 'USD',
				'exchange_rate_type' => 'manual',
				'manual_rate'        => 2,
				'price_rounding'     => 1,
				'price_charm'        => 0,
			]
		);

		// Act: Update the single currency settings.
		$response = $this->controller->update_single_currency_settings( $request );

		// Assert: Confirm the response is what we expected.
		$this->assertEquals( $expected, $response );
	}

	public function test_update_single_currency_settings_throws_exception_on_unavailable_currency() {
		// Arrange: Set expected result.
		$error_message = 'Invalid currency passed to update_single_currency_settings: AAA';
		$expected      = rest_ensure_response( new WP_Error( 500, $error_message ) );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/currencies/AAA' );
		$request->set_body_params(
			[
				'currency_code'      => 'AAA',
				'exchange_rate_type' => 'manual',
				'manual_rate'        => 2,
				'price_rounding'     => 1,
				'price_charm'        => 0,
			]
		);

		// Act: Attempt to update the enabled currencies.
		$response = $this->controller->update_single_currency_settings( $request );

		// Assert: Confirm the response is as expected.
		$this->assertSame( $expected->get_error_code(), $response->get_error_code() );
		$this->assertSame( $expected->get_error_message(), $response->get_error_message() );
	}

	/**
	 * @dataProvider update_single_currency_settings_throws_exception_on_invalid_currency_rate_provider
	 */
	public function test_update_single_currency_settings_throws_exception_on_invalid_currency_rate( $manual_rate ) {
		// Arrange: Set expected result.
		$error_message = 'Invalid manual currency rate passed to update_single_currency_settings: ' . $manual_rate;
		$expected      = rest_ensure_response( new WP_Error( 500, $error_message ) );

		// Arrange: Create the new REST request.
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/currencies/USD' );
		$request->set_body_params(
			[
				'currency_code'      => 'USD',
				'exchange_rate_type' => 'manual',
				'manual_rate'        => $manual_rate,
				'price_rounding'     => 1,
				'price_charm'        => 0,
			]
		);

		// Act: Attempt to update the enabled currencies.
		$response = $this->controller->update_single_currency_settings( $request );

		// Assert: Confirm the response is as expected.
		$this->assertSame( $expected->get_error_code(), $response->get_error_code() );
		$this->assertSame( $expected->get_error_message(), $response->get_error_message() );
	}

	public function update_single_currency_settings_throws_exception_on_invalid_currency_rate_provider() {
		return [
			'invalid'  => [
				'rate' => 'invalid',
			],
			'zero'     => [
				'rate' => 0,
			],
			'negative' => [
				'rate' => -1,
			],
		];
	}

	public function test_get_settings_gets_expected_response() {
		delete_option( 'wcpay_multi_currency_enable_auto_currency' );
		update_option( 'wcpay_multi_currency_enable_storefront_switcher', 'yes' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, MultiCurrency::RENDERING_MODE_CACHE );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( MultiCurrency::CACHE_RECOMMENDATION_DISMISSED_OPTION, 'yes' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );

		$response = $this->controller->get_settings();

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$expected = [
			'wcpay_multi_currency_enable_auto_currency' => false,
			'wcpay_multi_currency_enable_storefront_switcher' => true,
			'wcpay_multi_currency_rendering_mode'       => 'cache',
			'is_cache_optimized_feature_enabled'        => true,
			'should_recommend_cache_mode'               => false,
			'cache_recommendation_dismissed'            => true,
			'site_theme'                                => wp_get_theme()->get( 'Name' ),
			'date_format'                               => 'Y-m-d',
			'time_format'                               => 'H:i',
			'store_url'                                 => (string) get_page_uri( wc_get_page_id( 'shop' ) ),
		];

		$this->assertJsonStringEqualsJsonString( wp_json_encode( $expected ), wp_json_encode( $response->get_data() ) );
	}

	public function test_get_public_config_returns_expected_response() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		$config = [
			'default_currency'    => Currency_Code::UNITED_STATES_DOLLAR,
			'selected_currency'   => Currency_Code::POUND_STERLING,
			'charm_only_products' => true,
			'currencies'          => [
				'USD' => [
					'code'         => Currency_Code::UNITED_STATES_DOLLAR,
					'symbol'       => '$',
					'rate'         => 1.0,
					'decimals'     => 2,
					'decimal_sep'  => '.',
					'thousand_sep' => ',',
					'symbol_pos'   => 'left',
					'rounding'     => 0.0,
					'charm'        => 0.0,
				],
				'GBP' => [
					'code'         => Currency_Code::POUND_STERLING,
					'symbol'       => '£',
					'rate'         => 0.75,
					'decimals'     => 3,
					'decimal_sep'  => ',',
					'thousand_sep' => '.',
					'symbol_pos'   => 'right_space',
					'rounding'     => 0.5,
					'charm'        => -0.01,
				],
			],
			'geolocation_notice'  => null,
		];
		$this->mock_multi_currency->method( 'get_public_config' )->willReturn( $config );

		$response = $this->controller->get_public_config();

		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertJsonStringEqualsJsonString( wp_json_encode( $config ), wp_json_encode( $response->get_data() ) );
	}

	public function test_get_public_config_sets_cache_control_header() {
		// Arrange: Enable the feature flag.
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );

		$this->mock_multi_currency
			->method( 'get_public_config' )
			->willReturn( [ 'default_currency' => 'USD' ] );

		// Act: Call the endpoint.
		$response = $this->controller->get_public_config();

		// Assert: Cache-Control header is set correctly.
		$headers = $response->get_headers();
		$this->assertArrayHasKey( 'Cache-Control', $headers );
		$this->assertEquals( 'private, max-age=300', $headers['Cache-Control'] );
	}

	public function test_check_public_config_permission_allows_anonymous_access() {
		// Act & Assert: The public config endpoint permission callback allows any visitor, logged in or not.
		wp_set_current_user( 0 );
		$this->assertTrue( $this->controller->check_public_config_permission() );
	}

	public function test_update_multi_currency_settings() {
		$auto_currency = 'wcpay_multi_currency_enable_auto_currency';
		$switcher      = 'wcpay_multi_currency_enable_storefront_switcher';
		delete_option( $auto_currency );
		delete_option( $switcher );

		$expected = $this->controller->get_settings()->get_data();
		$request  = new WP_REST_Request( 'POST', self::ROUTE . '/update-settings' );

		// Create and disable both options, then flip both from different stored values.
		foreach ( [ [ true, true ], [ false, false ], [ false, true ], [ true, false ] ] as [ $auto_enabled, $switcher_enabled ] ) {
			$payload = [
				$auto_currency => $auto_enabled ? 'yes' : 'no',
				$switcher      => $switcher_enabled ? 'yes' : 'no',
			];
			$request->set_body_params( $payload );
			$expected[ $auto_currency ] = $auto_enabled;
			$expected[ $switcher ]      = $switcher_enabled;

			$response = $this->controller->update_settings( $request );

			$this->assertSame( $payload[ $auto_currency ], get_option( $auto_currency ) );
			$this->assertSame( $payload[ $switcher ], get_option( $switcher ) );
			$this->assertInstanceOf( WP_REST_Response::class, $response );
			$this->assertSame( 200, $response->get_status() );
			$this->assertJsonStringEqualsJsonString( wp_json_encode( $expected ), wp_json_encode( $response->get_data() ) );
			$this->assertJsonStringEqualsJsonString( wp_json_encode( $expected ), wp_json_encode( $this->controller->get_settings()->get_data() ) );
		}
	}

	public function test_update_settings_persists_cache_recommendation_dismissed() {
		// Assert: the dismissal flag posted to the endpoint is persisted through MultiCurrency.
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/update-settings' );
		$request->set_body_params(
			[
				// Include the route's required params so the request mirrors the real endpoint contract.
				'wcpay_multi_currency_enable_auto_currency'           => 'no',
				'wcpay_multi_currency_enable_storefront_switcher'     => 'no',
				'wcpay_multi_currency_cache_recommendation_dismissed' => 'yes',
			]
		);

		$this->controller->update_settings( $request );

		$this->assertSame( 'yes', get_option( 'wcpay_multi_currency_cache_recommendation_dismissed' ) );
	}

	private function get_mock_available_currencies() {
		$this->mock_localization_service = $this->createMock( MultiCurrencyLocalizationInterface::class );
		if ( empty( $this->mock_available_currencies ) ) {
			$this->mock_localization_service
				->expects( $this->any() )
				->method( 'get_currency_format' )
				->willReturn( [ 'num_decimals' => 2 ] );

			$this->mock_available_currencies = [
				'USD' => new Currency( $this->mock_localization_service, 'USD', 1 ),
			];
		}

		return $this->mock_available_currencies;
	}
}
