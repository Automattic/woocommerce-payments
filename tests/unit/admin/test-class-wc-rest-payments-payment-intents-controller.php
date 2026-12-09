<?php
/**
 * Class WC_REST_Payments_Payment_Intents_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Method;
use WCPay\Constants\Payment_Type;
use WCPay\Internal\Service\Level3Service;
use WCPay\Internal\Service\OrderService;

/**
 * WC_REST_Payments_Payment_Intents_Controller unit tests.
 */
class WC_REST_Payments_Payment_Intents_Controller_Test extends WCPAY_UnitTestCase {

	/**
	 * Controller under test.
	 *
	 * @var WC_REST_Payments_Payment_Intents_Controller
	 */
	private $controller;

	/**
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * @var OrderService|MockObject
	 */
	private $mock_order_service;

	/**
	 * @var Level3Service|MockObject
	 */
	private $mock_level3_service;

	/**
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_gateway;

	public function set_up() {
		parent::set_up();

		$this->mock_api_client     = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_gateway        = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$this->mock_order_service  = $this->createMock( OrderService::class );
		$this->mock_level3_service = $this->createMock( Level3Service::class );

		$this->controller = new WC_REST_Payments_Payment_Intents_Controller(
			$this->mock_api_client,
			$this->mock_gateway,
			$this->mock_order_service,
			$this->mock_level3_service
		);
	}

	public function test_create_payment_intent_success() {
		$request = $this->create_payment_intent_request();
		$this->mock_gateway->method( 'get_option' )->with( 'manual_capture' )->willReturn( 'yes' );

		// The collection response uses the processor's values, independent of the order values sent.
		$sent = [];
		$this->intercept_intent_http(
			$sent,
			200,
			[
				'id'             => 'pi_created',
				'amount'         => 1250,
				'currency'       => 'usd',
				'customer'       => 'cus_returned',
				'payment_method' => 'pm_returned',
				'created'        => 1653073538,
				'status'         => Intent_Status::SUCCEEDED,
				'client_secret'  => 'pi_created_secret',
				'metadata'       => [ 'order_id' => (string) $request->get_param( 'order_id' ) ],
				'charges'        => [
					'total_count' => 1,
					'data'        => [
						[
							'id'                     => 'ch_created',
							'amount'                 => 1250,
							'created'                => 1653073538,
							'application_fee_amount' => 45,
							'status'                 => Intent_Status::SUCCEEDED,
							'payment_method_details' => [
								'type' => Payment_Method::CARD,
								'card' => [
									'amount_authorized' => 1250,
									'brand'             => 'visa',
									'last4'             => '4242',
								],
							],
						],
					],
				],
			]
		);

		$response = $this->controller->create_payment_intent( $request );

		$this->assertCount( 1, $sent );
		[ $method, $path, $payment ] = $sent[0];
		$this->assertSame( 'POST', $method );
		$this->assertSame( '/wpcom/v2/sites/%s/wcpay/intentions', $path );
		$this->assertSame( 1234, $payment['amount'] );
		$this->assertSame( 'gbp', $payment['currency'] );
		$this->assertSame( $request->get_param( 'order_id' ), $payment['metadata']['order_id'] );
		$this->assertSame( 'cus_123', $payment['customer'] );
		$this->assertSame( 'pm_123', $payment['payment_method'] );
		$this->assertSame( [ 'card' ], $payment['payment_method_types'] );
		$this->assertSame( 'true', $payment['off_session'] ?? null );
		$this->assertSame( 'manual', $payment['capture_method'] );

		$this->assertInstanceOf( WP_REST_Response::class, $response, is_wp_error( $response ) ? $response->get_error_message() : '' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'pi_created', $data['id'] );
		$this->assertSame( 'USD', $data['currency'] );
		$this->assertSame( 1250, $data['amount'] );
		$this->assertSame( 'cus_returned', $data['customer'] );
		$this->assertSame( 'pm_returned', $data['payment_method'] );
		$this->assertSame( 'ch_created', $data['charge']['id'] );
		$this->assertSame( '4242', $data['charge']['payment_method_details']['card']['last4'] ?? null );
	}

	public function test_create_payment_intent_no_order() {
		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'order_id'             => 'no_such_order',
				'customer'             => 'cus_123',
				'payment_method'       => 'pm_123',
				'payment_method_types' => [ 'card' ],
			]
		);

		$response = $this->controller->create_payment_intent( $request );
		$this->assertInstanceOf( 'WP_Error', $response );
		$data = $response->get_error_data();
		$this->assertArrayHasKey( 'status', $data );
		$this->assertSame( 500, $data['status'] );
	}


	public function test_create_payment_intent_missing_required_params() {
		$current_order    = WC_Helper_Order::create_order();
		$current_order_id = $current_order->get_id();
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_payment_metadata' )
			->with( $current_order_id, Payment_Type::SINGLE() )
			->willReturn(
				[
					'order_id' => $current_order->get_id(),
				]
			);

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'order_id' => $current_order_id,
			]
		);

		$response = $this->controller->create_payment_intent( $request );
		$this->assertInstanceOf( 'WP_Error', $response );
		$data = $response->get_error_data();
		$this->assertArrayHasKey( 'status', $data );
		$this->assertSame( 500, $data['status'] );
	}

	public function test_create_payment_intent_server_error() {
		$request = $this->create_payment_intent_request();
		$sent    = [];
		$this->intercept_intent_http(
			$sent,
			400,
			[
				'code'    => 'test_error',
				'message' => 'Test error.',
			]
		);

		$response = $this->controller->create_payment_intent( $request );

		$this->assertCount( 1, $sent );
		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'wcpay_server_error', $response->get_error_code() );
		$this->assertSame( 500, $response->get_error_data()['status'] );
		$this->assertSame( 'Error: Test error.', $response->get_error_message() );
	}

	/**
	 * Create the REST request for a persisted order.
	 *
	 * @return WP_REST_Request
	 */
	private function create_payment_intent_request(): WP_REST_Request {
		$order = new WC_Order();
		$order->set_currency( Currency_Code::POUND_STERLING );
		$order->set_total( '12.34' );
		$order->save();
		$order_id = $order->get_id();
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_payment_metadata' )
			->with( $order_id, Payment_Type::SINGLE() )
			->willReturn( [ 'order_id' => $order_id ] );

		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'order_id'             => $order_id,
				'customer'             => 'cus_123',
				'payment_method'       => 'pm_123',
				'payment_method_types' => [ Payment_Method::CARD ],
			]
		);

		return $request;
	}

	/**
	 * Capture the processor request after the real API client serializes it.
	 *
	 * @param array $sent Captured HTTP requests.
	 * @param int   $status HTTP response status.
	 * @param array $payload Processor response body.
	 */
	private function intercept_intent_http( array &$sent, int $status, array $payload ): void {
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( &$sent, $status, $payload ): array {
				$sent[] = [ $request['method'], wp_parse_url( $request['url'], PHP_URL_PATH ), json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => $status ],
					'body'     => wp_json_encode( $payload ),
				];
			}
		);
		$api_client = new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() );
		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name, $id ) use ( $api_client, $http ) {
				return Create_And_Confirm_Intention::class === $class_name ? new Create_And_Confirm_Intention( $api_client, $http, $id ) : $request;
			},
			10,
			3
		);
	}
}
