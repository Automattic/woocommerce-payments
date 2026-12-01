<?php
/**
 * Class WC_REST_Payments_Refunds_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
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
		$sent = [];
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( &$sent ): array {
				$sent[] = [ $request, json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( [ 'id' => 're_test' ] ),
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
}
