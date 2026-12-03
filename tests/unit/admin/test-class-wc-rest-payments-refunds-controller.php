<?php
/**
 * Class WC_REST_Payments_Refunds_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Refund_Status;
use WCPay\Core\Server\Request\Refund_Charge;

/**
 * WC_REST_Payments_Refunds_Controller_Test unit tests.
 */
class WC_REST_Payments_Refunds_Controller_Test extends WCPAY_UnitTestCase {
	/**
	 * @dataProvider refund_reason_provider
	 *
	 * @param string|null $reason Merchant-supplied refund reason.
	 * @param string|null $processor_reason Reason sent to the processor.
	 * @param array       $metadata Metadata sent to the processor.
	 */
	public function test_process_refund_without_order_id( ?string $reason, ?string $processor_reason, array $metadata ): void {
		$sent       = [];
		$api_client = $this->capture_refund_requests( $sent, [ 'id' => 're_test' ] );

		$controller = new WC_REST_Payments_Refunds_Controller( $api_client );
		$request    = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'order_id'  => null,
				'charge_id' => 'ch_test',
				'amount'    => 5000,
				'reason'    => $reason,
			]
		);

		$response = $controller->process_refund( $request );

		$this->assertCount( 1, $sent );
		[ $http_request, $refund ] = $sent[0];
		$this->assertSame( 'POST', $http_request['method'] );
		$this->assertSame( '/wpcom/v2/sites/%s/wcpay/refunds', wp_parse_url( $http_request['url'], PHP_URL_PATH ) );
		$this->assertSame( 'ch_test', $refund['charge'] );
		$this->assertSame( 5000, $refund['amount'] );
		$this->assertSame( $processor_reason, $refund['reason'] );
		$actual_metadata = $refund['metadata'];
		ksort( $actual_metadata );
		$this->assertSame( $metadata, $actual_metadata );
		$this->assertArrayNotHasKey( 'idempotency_key', $refund );
		$key = $http_request['headers']['Idempotency-Key'] ?? null;
		$this->assertIsString( $key );
		$this->assertNotSame( '', $key );
		$this->assertInstanceOf( WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 're_test', $response->get_data()['id'] );

		// A second refund for the same charge and amount starts a separate write.
		$controller->process_refund( $request );

		$this->assertCount( 2, $sent );
		[ $next_request ] = $sent[1];
		$next_key         = $next_request['headers']['Idempotency-Key'] ?? null;
		$this->assertIsString( $next_key );
		$this->assertNotSame( '', $next_key );
		$this->assertNotSame( $key, $next_key );
	}

	/**
	 * Refund the captured charge and save the major-unit credit on the linked order.
	 */
	public function test_process_refund_with_order_id(): void {
		update_option( 'woocommerce_currency', Currency_Code::JAPANESE_YEN );
		$merchant_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $merchant_id );

		$order_charge   = 'ch_paid_order';
		$request_charge = 'ch_other_order';
		$order          = $this->create_paid_order( $order_charge );
		$other_order    = $this->create_paid_order( $request_charge );

		$amount     = 1250;
		$sent       = [];
		$api_client = $this->capture_refund_requests(
			$sent,
			[
				'id'       => 're_paid_order',
				'object'   => 'refund',
				'charge'   => $order_charge,
				'amount'   => $amount,
				'currency' => strtolower( Currency_Code::EURO ),
				'status'   => Refund_Status::SUCCEEDED,
			]
		);
		$request    = new WP_REST_Request( 'POST', '/wc/v3/payments/refund' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				[
					'order_id'  => $order->get_id(),
					'charge_id' => $request_charge,
					'amount'    => $amount,
					'reason'    => 'duplicate',
				]
			)
		);

		// Initialize the gateway registry before scoping the REST hooks so its callbacks stay registered.
		WC()->payment_gateways();
		$controller = new WC_REST_Payments_Refunds_Controller( $api_client );
		$response   = $this->dispatch_refund_request( $controller, $request );

		$this->assertSame( 200, $response->get_status() );
		$created_refund = $response->get_data();
		$this->assertInstanceOf( WC_Order_Refund::class, $created_refund );
		$refund = wc_get_order( $created_refund->get_id() );
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		$this->assertSame( $order->get_id(), $refund->get_parent_id() );
		$this->assertSame( 12.50, (float) $refund->get_amount() );
		$this->assertTrue( $refund->get_refunded_payment() );
		$this->assertSame( 're_paid_order', $refund->get_meta( '_wcpay_refund_id' ) );
		$this->assertSame( 0.0, (float) wc_get_order( $other_order->get_id() )->get_total_refunded() );

		$this->assertCount( 1, $sent );
		[ $http_request, $payload ] = $sent[0];
		$this->assertSame( 'POST', $http_request['method'] );
		$this->assertSame( '/wpcom/v2/sites/%s/wcpay/refunds', wp_parse_url( $http_request['url'], PHP_URL_PATH ) );
		$this->assertSame( 'ch_paid_order', $payload['charge'] );
		$this->assertSame( 1250, $payload['amount'] );
	}

	/**
	 * @return array[]
	 */
	public function refund_reason_provider(): array {
		return [
			'recognized reason'  => [
				'duplicate',
				'duplicate',
				[
					'merchant_refund_reason' => 'duplicate',
					'refund_source'          => 'transaction_details_no_order',
				],
			],
			'no merchant reason' => [
				null,
				null,
				[ 'refund_source' => 'transaction_details_no_order' ],
			],
		];
	}

	/**
	 * Dispatch through WordPress with only the refund controller registered.
	 *
	 * @param WC_REST_Payments_Refunds_Controller $controller Refund route owner.
	 * @param WP_REST_Request                    $request    Merchant request.
	 * @return WP_REST_Response
	 */
	private function dispatch_refund_request( WC_REST_Payments_Refunds_Controller $controller, WP_REST_Request $request ): WP_REST_Response {
		$keys     = [ 'wp_rest_server', 'wp_filter', 'wp_actions', 'wp_filters', 'wp_current_filter' ];
		$original = [];
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$original[ $key ] = $GLOBALS[ $key ];
			}
		}

		$hooks = &$GLOBALS['wp_filter'];
		try {
			// Use separate hook objects because an interrupted dispatch leaves their active iterations behind.
			$hooks                     = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $hooks );
			$GLOBALS['wp_rest_server'] = null;
			unset( $hooks['rest_api_init'] );
			add_action( 'rest_api_init', [ $controller, 'register_routes' ] );
			return rest_do_request( $request );
		} finally {
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $original ) ) {
					$GLOBALS[ $key ] = $original[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	/**
	 * Save a captured euro order with enough value to distinguish amount conversions.
	 *
	 * @param string $charge Charge stored on the order.
	 * @return WC_Order
	 */
	private function create_paid_order( string $charge ): WC_Order {
		$order = new WC_Order();
		$order->set_currency( Currency_Code::EURO );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_status( Order_Status::PROCESSING );
		$order->set_total( '2000.00' );
		$order->save();
		WC_Payments::get_order_service()->set_charge_id_for_order( $order, $charge );
		return $order;
	}

	/**
	 * Record the outgoing refund API request and return the supplied processor response.
	 *
	 * @param array $sent   Outgoing requests and decoded payloads.
	 * @param array $refund Refund data returned by the processor.
	 * @return WC_Payments_API_Client
	 */
	private function capture_refund_requests( array &$sent, array $refund ): WC_Payments_API_Client {
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( &$sent, $refund ): array {
				$sent[] = [ $request, json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( $refund ),
				];
			}
		);
		$api_client = new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() );
		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name, $id ) use ( $api_client, $http ) {
				return Refund_Charge::class === $class_name ? new Refund_Charge( $api_client, $http, $id ) : $request;
			},
			10,
			3
		);
		return $api_client;
	}

	public function test_process_refund_explains_an_order_already_refunded_in_woocommerce(): void {
		$order_total   = 18;
		$charge_amount = 1800;
		$order         = WC_Helper_Order::create_order( 1, $order_total );
		wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => $order_total,
				'refund_payment' => false,
			]
		);

		$this->mock_wcpay_request( Refund_Charge::class, 0 );

		$controller = new WC_REST_Payments_Refunds_Controller( WC_Payments::get_payments_api_client() );
		$response   = $controller->process_refund( $this->order_refund_request( $order, $charge_amount ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'wcpay_refund_exceeds_order_remaining', $response->get_error_code() );
		$this->assertSame( [ 'status' => 400 ], $response->get_error_data() );
		$this->assertSame(
			sprintf(
				'Order #%s already has $18.00 refunded in WooCommerce, which leaves $0.00 to refund. If a refund on the order was recorded without refunding the payment, delete it from the order and refund again.',
				$order->get_order_number()
			),
			$response->get_error_message()
		);
	}

	public function test_process_refund_names_what_is_left_after_a_partial_woocommerce_refund(): void {
		$order_total   = 18;
		$local_refund  = 5;
		$charge_amount = 1800;
		$order         = WC_Helper_Order::create_order( 1, $order_total );
		wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => $local_refund,
				'refund_payment' => false,
			]
		);

		$this->mock_wcpay_request( Refund_Charge::class, 0 );

		$controller = new WC_REST_Payments_Refunds_Controller( WC_Payments::get_payments_api_client() );
		$response   = $controller->process_refund( $this->order_refund_request( $order, $charge_amount ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame(
			sprintf(
				'Order #%s already has $5.00 refunded in WooCommerce, which leaves $13.00 to refund. If a refund on the order was recorded without refunding the payment, delete it from the order and refund again.',
				$order->get_order_number()
			),
			$response->get_error_message()
		);
	}

	public function test_process_refund_passes_through_why_woocommerce_refused_the_refund(): void {
		// The helper order is paid with BACS, which cannot refund automatically.
		$order = WC_Helper_Order::create_order( 1, 50 );

		$controller = new WC_REST_Payments_Refunds_Controller( WC_Payments::get_payments_api_client() );
		$response   = $controller->process_refund( $this->order_refund_request( $order, 5000 ) );

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'wcpay_refund_payment', $response->get_error_code() );
		$this->assertSame(
			'The payment gateway for this order does not support automatic refunds.',
			$response->get_error_message()
		);
	}

	/**
	 * Builds a refund request for a charge that belongs to an order.
	 *
	 * @param WC_Order $order  The order.
	 * @param int      $amount Amount in the smallest currency unit.
	 * @return WP_REST_Request
	 */
	private function order_refund_request( WC_Order $order, int $amount ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST' );
		$request->set_body_params(
			[
				'order_id'  => $order->get_id(),
				'charge_id' => 'ch_test',
				'amount'    => $amount,
				'reason'    => null,
			]
		);
		return $request;
	}
}
