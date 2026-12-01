<?php
/**
 * Class RefundServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use PHPUnit\Framework\MockObject\MockObject;
use WC_Payments_API_Client;
use WC_Payments_DB;
use WC_Payments_Http;
use WCPay\Core\Server\Request\Refund_Charge;
use WCPay\Exceptions\API_Exception;
use WCPay\Internal\Service\RefundService;
use WCPAY_UnitTestCase;
use WP_Error;

/**
 * @covers \WCPay\Internal\Service\RefundService
 */
class RefundServiceTest extends WCPAY_UnitTestCase {

	/**
	 * @var RefundService
	 */
	private $sut;

	protected function setUp(): void {
		parent::setUp();
		$this->sut = new RefundService();
	}

	/**
	 * @dataProvider refund_options_provider
	 *
	 * @param array       $options Arguments after the charge ID.
	 * @param int|null    $amount Amount expected by the processor.
	 * @param string|null $reason Reason expected by the processor.
	 * @param string|null $fixed_key Caller key expected in the header, or null for a generated key.
	 */
	public function test_refund_charge_sends_processor_request( array $options, ?int $amount, ?string $reason, ?string $fixed_key ): void {
		$sent = [];
		$this->intercept_refund_http( $sent, 200, [ 'id' => 're_ability' ] );

		$result = $this->sut->refund_charge( 'ch_ability', ...$options );

		$this->assertCount( 1, $sent );
		[ $http_request, $refund ] = $sent[0];
		$this->assertSame( 'POST', $http_request['method'] );
		$this->assertSame( '/wpcom/v2/sites/%s/wcpay/refunds', wp_parse_url( $http_request['url'], PHP_URL_PATH ) );
		$this->assertSame( 'ch_ability', $refund['charge'] );
		$this->assertSame( $amount, $refund['amount'] );
		$this->assertSame( $reason, $refund['reason'] );
		$this->assertSame( [ 'refund_source' => 'woopayments_ability' ], $refund['metadata'] );
		$this->assertArrayNotHasKey( 'idempotency_key', $refund );

		$key = $http_request['headers']['Idempotency-Key'] ?? null;
		if ( null === $fixed_key ) {
			$this->assertIsString( $key );
			$this->assertNotSame( '', $key );

			// A separate invocation with the same options needs its own key.
			$this->sut->refund_charge( 'ch_ability', ...$options );

			$this->assertCount( 2, $sent );
			[ $next_request ] = $sent[1];
			$next_key         = $next_request['headers']['Idempotency-Key'] ?? null;
			$this->assertIsString( $next_key );
			$this->assertNotSame( '', $next_key );
			$this->assertNotSame( $key, $next_key );
		} else {
			$this->assertSame( $fixed_key, $key );
		}

		$this->assertNotInstanceOf( WP_Error::class, $result );
		$this->assertSame( 're_ability', $result['id'] );
	}

	/**
	 * @return array[]
	 */
	public function refund_options_provider(): array {
		return [
			'partial refund with a caller key'     => [
				[ 500, 'requested_by_customer', 'ik_ability' ],
				500,
				'requested_by_customer',
				'ik_ability',
			],
			'full refund with omitted options'     => [
				[],
				null,
				null,
				null,
			],
			'full refund with an empty caller key' => [
				[ null, null, '' ],
				null,
				null,
				null,
			],
		];
	}

	public function test_refund_charge_returns_wp_error_when_request_throws(): void {
		$sent = [];
		$this->intercept_refund_http(
			$sent,
			400,
			[
				'code'    => 'balance_unavailable',
				'message' => 'Insufficient funds for refund.',
			]
		);

		$result = $this->sut->refund_charge( 'ch_failed', null, null, 'ik_failed' );

		$this->assertCount( 1, $sent );
		[ $http_request, $refund ] = $sent[0];
		$this->assertSame( 'ch_failed', $refund['charge'] );
		$this->assertSame( 'ik_failed', $http_request['headers']['Idempotency-Key'] );
		$this->assertSame( [ 'refund_source' => 'woopayments_ability' ], $refund['metadata'] );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_refund_failed', $result->get_error_code() );
		$this->assertSame( 'Error: Insufficient funds for refund.', $result->get_error_message() );
		$exception = $result->get_error_data()['exception'];
		$this->assertInstanceOf( API_Exception::class, $exception );
		$this->assertSame( 'balance_unavailable', $exception->get_error_code() );
		$this->assertSame( 400, $exception->get_http_code() );
	}

	/**
	 * Capture the processor request after the real API client serializes it.
	 *
	 * @param array $sent Captured HTTP requests.
	 * @param int   $status HTTP response status.
	 * @param array $payload Processor response body.
	 */
	private function intercept_refund_http( array &$sent, int $status, array $payload ): void {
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
	}
}
