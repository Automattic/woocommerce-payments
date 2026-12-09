<?php
/**
 * Refund request capture for PHPUnit tests.
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Refund_Charge;

/**
 * Capture serialized refund requests while exercising the real API client.
 */
trait WCPay_Refund_Request_Capture {
	/**
	 * Capture the processor request after the real API client serializes it.
	 *
	 * @param array $sent Captured HTTP requests.
	 * @param array $payload Processor response body.
	 * @param int   $status HTTP response status.
	 * @return WC_Payments_API_Client
	 */
	private function capture_refund_requests( array &$sent, array $payload, int $status = 200 ): WC_Payments_API_Client {
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( &$sent, $status, $payload ): array {
				$sent[] = [ $request, json_decode( $body, true ) ];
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
				return Refund_Charge::class === $class_name ? new Refund_Charge( $api_client, $http, $id ) : $request;
			},
			10,
			3
		);
		return $api_client;
	}
}
