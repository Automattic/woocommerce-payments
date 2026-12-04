<?php
/**
 * Class WC_REST_Payments_Terminal_Locations_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WC_REST_Payments_Terminal_Locations_Controller as Controller;
use WCPay\Constants\Country_Code;
use WCPay\Core\Server\Request\Get_Request;
use WCPay\Exceptions\API_Exception;

/**
 * WC_REST_Payments_Tos_Controller unit tests.
 */
class WC_REST_Payments_Terminal_Locations_Controller_Test extends WCPAY_UnitTestCase {

	/**
	 * The system under test.
	 *
	 * @var WC_REST_Payments_Terminal_Locations_Controller
	 */
	private $controller;

	/**
	 * An API client mock.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * The existing store terminal location.
	 *
	 * @var array
	 */
	private $location;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		$this->capture_option_cache(
			'_transient_' . Controller::STORE_LOCATIONS_TRANSIENT_KEY,
			'_transient_timeout_' . Controller::STORE_LOCATIONS_TRANSIENT_KEY
		);
		parent::set_up();
		delete_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY );

		// Set the user so that we can pass the authentication.
		wp_set_current_user( 1 );

		// Set the store location for running test cases as intended.
		update_option( 'woocommerce_store_city', 'San Francisco' );
		update_option( 'woocommerce_default_country', 'US:CA' );
		update_option( 'woocommerce_store_address', '60 29th Street Suite 343' );
		update_option( 'woocommerce_store_postcode', '94110' );

		$this->mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->getMock();

		$this->controller = new WC_REST_Payments_Terminal_Locations_Controller( $this->mock_api_client );
		$this->location   = [
			'id'           => 'tml_XXXXXX',
			'livemode'     => true,
			'display_name' => str_replace( [ 'https://', 'http://' ], '', get_site_url() ),
			'address'      => [
				'city'        => WC()->countries->get_base_city(),
				'country'     => WC()->countries->get_base_country(),
				'line1'       => WC()->countries->get_base_address(),
				'postal_code' => WC()->countries->get_base_postcode(),
				'state'       => WC()->countries->get_base_state(),
			],
		];
	}

	public function test_emits_error_when_address_not_populated() {

		// Set the store location settings for running the test case as intended.
		delete_option( 'woocommerce_store_city' );
		delete_option( 'woocommerce_store_address' );
		delete_option( 'woocommerce_store_postcode' );

		$this->mock_wcpay_request( Get_Request::class, 0 );
		$this->mock_api_client
			->expects( $this->never() )
			->method( 'create_terminal_location' );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertSame( 'store_address_is_incomplete', $result->get_error_code() );
		$this->assertStringEndsWith( '/admin.php?page=wc-settings&tab=general', $result->get_error_message() );
	}

	public function test_emits_error_when_country_is_empty() {

		// Remove the country setting so array_filter() strips the key.
		update_option( 'woocommerce_default_country', '' );

		$this->mock_wcpay_request( Get_Request::class, 0 );
		$this->mock_api_client
			->expects( $this->never() )
			->method( 'create_terminal_location' );

		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertSame( 'store_address_is_incomplete', $result->get_error_code() );
	}

	public function test_emits_error_when_address_is_incorrect() {

		// Set the store location settings for running the test case as intended.
		update_option( 'woocommerce_default_country', 'US:InvalidState' );

		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [] );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'create_terminal_location' )
			->will(
				$this->throwException(
					new API_Exception(
						'Invalid US state or province',
						'invalid_request_error',
						400
					)
				)
			);

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertSame( 'store_address_is_incomplete', $result->get_error_code() );
		$this->assertStringEndsWith( '/admin.php?page=wc-settings&tab=general', $result->get_error_message() );
	}

	public function test_creates_location_from_scratch() {
		// First call is to populate empty cache, force fetching the location individually and repopulate cache.

		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls( [] );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'create_terminal_location' )
			->with( $this->location['display_name'], $this->location['address'] )
			->willReturn( $this->location );

		// Setup the request.
		$request       = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$wcpay_request = $this->mock_wcpay_request( Get_Request::class );

		$wcpay_request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$wcpay_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls( [ $this->location ] );
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertSame( [ $this->location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
		$this->assertEquals( $this->location, $result->get_data() );
	}

	public function test_creates_location_upon_mismatch() {
		// This location will have a slight change compared to the current settings.
		$mismatched_location = array_merge( $this->location, [ 'display_name' => 'Example' ] );
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $mismatched_location ] );

		// Ensures the transient will be re-populated on mismatch.
		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $mismatched_location, $this->location ] );
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'create_terminal_location' )
			->with( $this->location['display_name'], $this->location['address'] )
			->willReturn( $this->location );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertEquals( $this->location, $result->get_data() );
		$this->assertSame( [ $mismatched_location, $this->location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}

	public function test_uses_existing_location_without_cache() {
		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $this->location ] );

		$this->mock_api_client
			->expects( $this->never() )
			->method( 'create_terminal_location' );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertEquals( $this->location, $result->get_data() );
		$this->assertEquals( [ $this->location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}

	public function test_uses_existing_location_with_cache() {
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $this->location ] );

		$this->mock_wcpay_request( Get_Request::class, 0 );

		$this->mock_api_client
			->expects( $this->never() )
			->method( 'create_terminal_location' );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_store_location( $request );
		$this->assertEquals( $this->location, $result->get_data() );
	}

	public function test_repopulates_cache_on_successful_delete_request() {
		$this->restore_captured_option_cache_on_tear_down();
		$remaining_location = array_replace( $this->location, [ 'id' => 'tml_remaining' ] );
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $this->location, $remaining_location ] );

		$list_request = $this->mock_wcpay_request( Get_Request::class );
		// Pin the server route used to refresh the terminal locations list.
		$list_request->expects( $this->once() )
			->method( 'set_api' )
			->with( 'terminal/locations' );
		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $remaining_location ] );
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'delete_terminal_location' )
			->with( 'tml_XXXXXX' )
			->willReturn(
				[
					'id'      => $this->location['id'],
					'object'  => 'terminal.location',
					'deleted' => true,
				]
			);

		$request = new WP_REST_Request( 'DELETE', '/wc/v3/payments/terminal/locations/' . $this->location['id'] );
		$request->set_url_params( [ 'location_id' => $this->location['id'] ] );

		$response = $this->controller->delete_location( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'deleted' => true,
				'id'      => 'tml_XXXXXX',
				'object'  => 'terminal.location',
			],
			$this->get_sorted_location_response( $response )
		);
		$this->assertSame( [ $remaining_location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}

	public function test_repopulates_cache_on_successful_update_request() {
		$this->restore_captured_option_cache_on_tear_down();
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $this->location ] );
		$address          = [
			'city'        => 'Oakland',
			'country'     => Country_Code::UNITED_STATES,
			'line1'       => '15 Market Street',
			'postal_code' => '94607',
			'state'       => 'CA',
		];
		$updated_location = array_replace(
			$this->location,
			[
				'display_name' => 'Market counter',
				'address'      => $address,
			]
		);

		$list_request = $this->mock_wcpay_request( Get_Request::class );
		$list_request->expects( $this->once() )
			->method( 'set_api' )
			->with( 'terminal/locations' );
		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $updated_location ] );
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'update_terminal_location' )
			->with(
				'tml_XXXXXX',
				'Market counter',
				[
					'city'        => 'Oakland',
					'country'     => 'US',
					'line1'       => '15 Market Street',
					'postal_code' => '94607',
					'state'       => 'CA',
				]
			)
			->willReturn( $updated_location );

		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/terminal/locations/' . $this->location['id'] );
		$request->set_url_params( [ 'location_id' => $this->location['id'] ] );
		$request->set_body_params(
			[
				'display_name' => 'Market counter',
				'address'      => $address,
			]
		);

		$response = $this->controller->update_location( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'address'      => [
					'city'        => 'Oakland',
					'country'     => 'US',
					'line1'       => '15 Market Street',
					'postal_code' => '94607',
					'state'       => 'CA',
				],
				'display_name' => 'Market counter',
				'id'           => 'tml_XXXXXX',
				'livemode'     => true,
			],
			$this->get_sorted_location_response( $response )
		);
		$this->assertSame( [ $updated_location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}

	public function test_retreive_non_cached_location_repopulates_cache() {
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [] );

		// First call is to populate empty cache, force fetching the location individually and repopulate cache.

		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [] );

		// Setup the request.
		$request              = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$get_location_request = $this->mock_wcpay_request( Get_Request::class, 1, $this->location['id'] );

		$get_location_request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$get_location_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $this->location );
		$get_locations_request = $this->mock_wcpay_request( Get_Request::class );

		$get_locations_request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$get_locations_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $this->location ] );

		$request->set_param( 'location_id', $this->location['id'] );
		$request->set_header( 'Content-Type', 'application/json' );

		$this->controller->get_location( $request );
		$this->assertSame( [ $this->location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}

	public function test_retreive_uses_cache_for_existing_location() {
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $this->location ] );

		$this->mock_wcpay_request( Get_Request::class, 0, $this->location['id'] );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_param( 'location_id', $this->location['id'] );
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_location( $request );
		$this->assertEquals( $this->location, $result->get_data() );
	}

	public function test_creating_new_location_repopulates_cache() {
		$this->restore_captured_option_cache_on_tear_down();
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $this->location ] );
		$address      = [
			'city'        => 'Berkeley',
			'country'     => Country_Code::UNITED_STATES,
			'line1'       => '40 Market Street',
			'postal_code' => '94702',
			'state'       => 'CA',
		];
		$new_location = [
			'id'           => 'tml_new',
			'address'      => $address,
			'display_name' => 'Second counter',
			'livemode'     => false,
		];

		$list_request = $this->mock_wcpay_request( Get_Request::class );
		$list_request->expects( $this->once() )
			->method( 'set_api' )
			->with( 'terminal/locations' );
		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $this->location, $new_location ] );
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'create_terminal_location' )
			->with(
				'Second counter',
				[
					'city'        => 'Berkeley',
					'country'     => 'US',
					'line1'       => '40 Market Street',
					'postal_code' => '94702',
					'state'       => 'CA',
				]
			)
			->willReturn( $new_location );

		$request = new WP_REST_Request( 'POST', '/wc/v3/payments/terminal/locations' );
		$request->set_body_params(
			[
				'display_name' => 'Second counter',
				'address'      => $address,
			]
		);

		$response = $this->controller->create_location( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			[
				'address'      => [
					'city'        => 'Berkeley',
					'country'     => 'US',
					'line1'       => '40 Market Street',
					'postal_code' => '94702',
					'state'       => 'CA',
				],
				'display_name' => 'Second counter',
				'id'           => 'tml_new',
				'livemode'     => false,
			],
			$this->get_sorted_location_response( $response )
		);
		$this->assertSame( [ $this->location, $new_location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}

	/**
	 * Orders the response's JSON object members for a strict value comparison.
	 *
	 * @param WP_REST_Response $response Terminal REST response.
	 * @return array
	 */
	private function get_sorted_location_response( WP_REST_Response $response ): array {
		$data = $response->get_data();
		$this->assertIsArray( $data );
		ksort( $data );
		if ( isset( $data['address'] ) && is_array( $data['address'] ) ) {
			ksort( $data['address'] );
		}
		return $data;
	}

	public function test_fetching_all_uses_cache_for_existing_locations() {
		set_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY, [ $this->location ] );

		$this->mock_wcpay_request( Get_Request::class, 0 );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		$result = $this->controller->get_all_locations( $request );
		$this->assertEquals( [ $this->location ], $result->get_data() );
	}

	public function test_handles_puerto_rico_as_us_state() {

		// Set the store location for Puerto Rico.
		update_option( 'woocommerce_store_city', 'San Juan' );
		update_option( 'woocommerce_default_country', 'PR' );
		update_option( 'woocommerce_store_address', 'Calle Normandie' );
		update_option( 'woocommerce_store_postcode', '00907' );

		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [] );

		// Verify that create_terminal_location is called with US as country and PR as state.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'create_terminal_location' )
			->with(
				$this->location['display_name'],
				[
					'city'        => 'San Juan',
					'country'     => 'US',
					'line1'       => 'Calle Normandie',
					'postal_code' => '00907',
					'state'       => 'PR',
				]
			)
			->willReturn( $this->location );

		// Setup the request.
		$request = new WP_REST_Request(
			'GET',
			'/wc/v3/payments/terminal/locations/store'
		);
		$request->set_header( 'Content-Type', 'application/json' );

		// Mock the second request that fetches all locations.
		$get_locations_request = $this->mock_wcpay_request( Get_Request::class );
		$get_locations_request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::TERMINAL_LOCATIONS_API );
		$get_locations_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ $this->location ] );

		$response = $this->controller->get_store_location( $request );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertEquals( $this->location, $response->get_data() );
		$this->assertSame( [ $this->location ], get_transient( Controller::STORE_LOCATIONS_TRANSIENT_KEY ) );
	}
}
