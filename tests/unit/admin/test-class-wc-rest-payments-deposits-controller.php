<?php
/**
 * Class WC_REST_Payments_Deposits_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Connection\Manager;
use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Currency_Code;

/**
 * WC_REST_Payments_Deposits_Controller unit tests.
 */
class WC_REST_Payments_Deposits_Controller_Test extends WCPAY_UnitTestCase {

	private const DOWNLOAD_ROUTE = '/wc/v3/payments/deposits/download/';

	private const VALID_EXPORT_ID = 'Ab3dE5gH7jK9mN1';

	private const PAYOUT_SITE_ID = 731;

	/**
	 * The controller instance behind the registered download route.
	 *
	 * @var WC_REST_Payments_Deposits_Controller
	 */
	private $registered_controller;

	/**
	 * The API client the registered controller had before the test.
	 *
	 * @var WC_Payments_API_Client|null
	 */
	private $original_api_client = null;

	public function tear_down() {
		if ( null !== $this->original_api_client ) {
			$this->swap_api_client( $this->original_api_client );
		}

		parent::tear_down();
	}

	public function test_download_route_forwards_valid_export_id() {
		$this->mock_download_api_client()
			->expects( $this->once() )
			->method( 'get_payouts_export_url' )
			->with( 'Ab3dE5gH7jK9mN1' )
			->willReturn( [ 'download_url' => 'https://example.com/export.csv' ] );

		$response = rest_do_request( new WP_REST_Request( 'GET', self::DOWNLOAD_ROUTE . self::VALID_EXPORT_ID ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'download_url' => 'https://example.com/export.csv' ], $response->get_data() );
	}

	/**
	 * @dataProvider reserved_character_export_id_provider
	 *
	 * @param string $export_id Export ID containing a character the route rejects.
	 */
	public function test_download_route_rejects_export_id_with_reserved_characters( string $export_id ) {
		$this->mock_download_api_client()
			->expects( $this->never() )
			->method( 'get_payouts_export_url' );

		$response = rest_do_request( new WP_REST_Request( 'GET', self::DOWNLOAD_ROUTE . $export_id ) );

		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'rest_no_route', $response->get_data()['code'] );
	}

	public function test_shop_manager_creates_instant_payout_in_selected_currency(): void {
		$merchant_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $merchant_id );
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );

		$currency = strtolower( Currency_Code::EURO );
		$request  = new WP_REST_Request( 'POST', '/wc/v3/payments/deposits' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'type'     => 'instant',
					'currency' => $currency,
				]
			)
		);

		// Complete native REST registration before intercepting the shared client's transport.
		rest_get_server();
		$client   = WC_Payments::get_payments_api_client();
		$property = new ReflectionProperty( WC_Payments_API_Client::class, 'http_client' );
		$property->setAccessible( true );
		$transport = $property->getValue( $client );
		$http      = $this->getMockBuilder( WC_Payments_Http::class )
			->setConstructorArgs( [ new Manager( 'woocommerce-payments' ) ] )
			->onlyMethods( [ 'remote_request' ] )
			->getMock();

		$sent = [];
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $args, $body, $is_site_specific ) use ( &$sent, $currency ): array {
				// The transport fills in the connected site ID only for site-specific requests.
				$path = wp_parse_url( $args['url'], PHP_URL_PATH );
				if ( $is_site_specific && is_string( $path ) ) {
					$path = sprintf( $path, self::PAYOUT_SITE_ID );
				}

				$sent[] = [ $args['method'], $path, json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						[
							'id'       => 'po_instant_test',
							'amount'   => 2479,
							'currency' => $currency,
							'status'   => 'in_transit',
						]
					),
				];
			}
		);

		try {
			$property->setValue( $client, $http );
			$response = rest_do_request( $request );
		} finally {
			$property->setValue( $client, $transport );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertCount( 1, $sent );
		[ $method, $path, $payload ] = $sent[0];
		$this->assertSame( 'POST', $method );
		$this->assertSame( '/wpcom/v2/sites/731/wcpay/deposits', $path );
		$this->assertSame( 'instant', $payload['type'] );
		$this->assertSame( 'eur', $payload['currency'] );
		$this->assertSame( 'po_instant_test', $response->get_data()['id'] );
		$this->assertSame( 2479, $response->get_data()['amount'] );
	}

	public function reserved_character_export_id_provider(): array {
		return [
			'embedded slash'       => [ 'id/suffix' ],
			'dot segments'         => [ '../../accounts' ],
			'backslash'            => [ 'id\\suffix' ],
			'encoded slash'        => [ 'id%2fsuffix' ],
			'encoded dot segments' => [ '%2e%2e%2faccounts' ],
			'percent sign'         => [ 'id%' ],
			'double-encoded slash' => [ 'id%252fsuffix' ],
		];
	}

	/**
	 * Installs the existing API client double for a download case.
	 *
	 * @return MockObject
	 */
	private function mock_download_api_client(): MockObject {
		wp_set_current_user( 1 );

		$mock_api_client             = $this->createMock( WC_Payments_API_Client::class );
		$this->registered_controller = $this->get_registered_export_url_controller();
		$this->original_api_client   = $this->swap_api_client( $mock_api_client );
		return $mock_api_client;
	}

	/**
	 * Finds the controller that the plugin registered for the payout export download route.
	 *
	 * @return WC_REST_Payments_Deposits_Controller
	 */
	private function get_registered_export_url_controller(): WC_REST_Payments_Deposits_Controller {
		foreach ( rest_get_server()->get_routes() as $handlers ) {
			foreach ( $handlers as $handler ) {
				$callback = $handler['callback'] ?? null;
				if ( is_array( $callback ) && $callback[0] instanceof WC_REST_Payments_Deposits_Controller && 'get_export_url' === $callback[1] ) {
					return $callback[0];
				}
			}
		}

		$this->fail( 'The deposits export download route is not registered.' );
	}

	/**
	 * Replaces the API client on the registered controller.
	 *
	 * @param WC_Payments_API_Client|MockObject $api_client The client to use.
	 *
	 * @return WC_Payments_API_Client The previous client.
	 */
	private function swap_api_client( $api_client ) {
		$property = new ReflectionProperty( WC_Payments_REST_Controller::class, 'api_client' );
		$property->setAccessible( true );
		$previous = $property->getValue( $this->registered_controller );
		$property->setValue( $this->registered_controller, $api_client );

		return $previous;
	}
}
