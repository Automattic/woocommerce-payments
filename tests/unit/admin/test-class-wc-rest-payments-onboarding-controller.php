<?php
/**
 * Class WC_REST_Payments_Onboarding_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;

/**
 * WC_REST_Payments_Onboarding_Controller unit tests.
 */
class WC_REST_Payments_Onboarding_Controller_Test extends WCPAY_UnitTestCase {
	/**
	 * Controller under test.
	 *
	 * @var WC_REST_Payments_Onboarding_Controller
	 */
	private $controller;

	/**
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * @var WC_Payments_Onboarding_Service|MockObject
	 */
	private $mock_onboarding_service;

	public function set_up() {
		$test_drive_key = WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT;
		$this->capture_option_cache(
			WC_Payments::get_gateway()->get_option_key(),
			'_transient_' . $test_drive_key,
			'_transient_timeout_' . $test_drive_key,
			Database_Cache::ACCOUNT_KEY,
			Database_Cache::ONBOARDING_FIELDS_DATA_KEY,
			Database_Cache::BUSINESS_TYPES_KEY,
			Database_Cache::RECOMMENDED_PAYMENT_METHODS,
			'_wcpay_onboarding_stripe_connected'
		);
		parent::set_up();

		// Set the user so that we can pass the authentication.
		wp_set_current_user( 1 );

		$this->mock_api_client         = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_onboarding_service = $this->createMock( WC_Payments_Onboarding_Service::class );

		$this->controller = new WC_REST_Payments_Onboarding_Controller(
			$this->mock_api_client,
			$this->mock_onboarding_service
		);
	}

	public function test_get_business_types() {
		$mock_business_types = [
			'key'   => 'TEST',
			'name'  => 'Test',
			'types' => [],
		];

		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'get_cached_business_types' )
			->willReturn( $mock_business_types );

		$request = new WP_REST_Request( 'GET' );

		$response = $this->controller->get_business_types( $request );

		$this->assertSame( 200, $response->status );
		$this->assertSame( [ 'data' => $mock_business_types ], $response->get_data() );
	}

	public function test_create_embedded_kyc_session() {
		$kyc_session = [
			'clientSecret'   => 'accs_secret__XXX',
			'expiresAt'      => time() + 120,
			'accountId'      => 'acct_XXX',
			'isLive'         => false,
			'accountCreated' => true,
			'publishableKey' => 'pk_test_XXX',
		];

		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'create_embedded_kyc_session' )
			->willReturn(
				$kyc_session
			);

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'create_live_account' => true,
			]
		);

		$response = $this->controller->create_embedded_kyc_session( $request );
		$this->assertSame( 200, $response->status );
		$this->assertSame(
			array_merge(
				$kyc_session,
				[
					'locale' => 'en_US',
				]
			),
			$response->get_data()
		);
	}

	public function test_init_test_drive_account_forwards_account_data_to_service() {
		$account_data = [ 'extra_bootstrapping' => false ];

		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'init_test_drive_account' )
			->with( 'US', [], $account_data )
			->willReturn( true );

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'country'      => 'US',
				'account_data' => $account_data,
			]
		);

		$response = $this->controller->init_test_drive_account( $request );
		$this->assertSame( 200, $response->status );
		$this->assertSame( [ 'success' => true ], $response->get_data() );
	}

	public function test_init_test_drive_account_defaults_account_data_to_empty_array() {
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'init_test_drive_account' )
			->with( 'US', [], [] )
			->willReturn( true );

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params( [ 'country' => 'US' ] );

		$response = $this->controller->init_test_drive_account( $request );
		$this->assertSame( 200, $response->status );
		$this->assertSame( [ 'success' => true ], $response->get_data() );
	}

	public function test_init_test_drive_account_returns_error_on_service_exception() {
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'init_test_drive_account' )
			->willThrowException( new Exception( 'Something went wrong' ) );

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params( [ 'country' => 'US' ] );

		$response = $this->controller->init_test_drive_account( $request );
		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'bad_request', $response->get_error_code() );
		$this->assertSame( 'Something went wrong', $response->get_error_message() );
	}

	public function test_reset_onboarding_returns_success() {
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'reset_onboarding' )
			->willReturn( true );

		$response = $this->controller->reset_onboarding( new WP_REST_Request( 'POST' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'success' => true ], $response->get_data() );
	}

	public function test_reset_onboarding_keeps_bad_request_for_other_errors() {
		$this->mock_onboarding_service
			->method( 'reset_onboarding' )
			->willThrowException( new API_Exception( 'Failed to delete account.', 'wcpay-onboarding-account-error', 400 ) );

		$response = $this->controller->reset_onboarding( new WP_REST_Request( 'POST' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'bad_request', $response->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $response->get_error_data() );
	}

	public function test_reset_onboarding_returns_distinct_error_when_reset_is_unavailable() {
		$this->mock_onboarding_service
			->method( 'reset_onboarding' )
			->willThrowException( new API_Exception( 'Please try again.', WC_Payments_Onboarding_Service::ONBOARDING_RESET_UNAVAILABLE_ERROR_CODE, 409 ) );

		$response = $this->controller->reset_onboarding( new WP_REST_Request( 'POST' ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'wcpay_onboarding_reset_unavailable', $response->get_error_code() );
		$this->assertSame( 'Please try again.', $response->get_error_message() );
		$this->assertSame( [ 'status' => 409 ], $response->get_error_data() );
	}

	public function test_init_test_drive_account_forwards_error_details_on_api_exception() {
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'init_test_drive_account' )
			->willThrowException(
				new API_Exception(
					"Error: The statement descriptor matches a common term or website URL, and can't be used.",
					'account_country_invalid',
					409,
					'invalid_request_error'
				)
			);

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params( [ 'country' => 'US' ] );

		$response = $this->controller->init_test_drive_account( $request );
		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'bad_request', $response->get_error_code() );

		$error_data = $response->get_error_data();
		$this->assertSame( 409, $error_data['status'] );
		$this->assertSame( 'account_country_invalid', $error_data['error_code'] );
		$this->assertSame( 'invalid_request_error', $error_data['error_type'] );
	}

	public function test_init_test_drive_account_falls_back_to_400_when_api_exception_has_no_http_code() {
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'init_test_drive_account' )
			->willThrowException(
				new API_Exception(
					'Something went wrong',
					'wcpay_account_creation_failed',
					0,
					'api_error'
				)
			);

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params( [ 'country' => 'US' ] );

		$response = $this->controller->init_test_drive_account( $request );
		$this->assertInstanceOf( WP_Error::class, $response );

		$error_data = $response->get_error_data();
		$this->assertSame( 400, $error_data['status'] );
	}

	public function test_finalize_embedded_kyc() {
		$this->restore_captured_option_cache_on_tear_down();
		$gateway = WC_Payments::get_gateway();
		$this->preserve_gateway_settings( $gateway );
		$gateway->disable();
		$gateway->update_option( 'test_mode', 'no' );

		$response_data = [
			'success'           => true,
			'account_id'        => 'acct_test_embedded_onboarding',
			'details_submitted' => true,
			'mode'              => 'test',
			'promotion_id'      => null,
		];
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'finalize_embedded_kyc' )
			->willReturn(
				$response_data
			);

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'source' => 'embedded',
				'from'   => 'wcpay-connect',
			]
		);

		// Exercise a fresh connection without carrying wallet settings over from a prior test drive.
		delete_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT );
		$response = $this->controller->finalize_embedded_kyc( $request );
		$this->assertSame( 200, $response->status );
		$this->assertSame(
			array_merge(
				$response_data,
				[
					'params' => [
						'promo'                    => '',
						'from'                     => 'wcpay-connect',
						'source'                   => 'embedded',
						'wcpay-connection-success' => '1',
					],
				]
			),
			$response->get_data()
		);

		$stored_settings = get_option( $gateway->get_option_key() );
		$this->assertSame( 'yes', $stored_settings['enabled'] ?? null );
		$this->assertSame( 'yes', $stored_settings['test_mode'] ?? null );
		$this->assertTrue( $gateway->is_enabled() );
	}
}
