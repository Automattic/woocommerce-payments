<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetAuthorizationsSummary.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetAuthorizationsSummary;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetAuthorizationsSummary
 */
class GetAuthorizationsSummaryTest extends WCPAY_UnitTestCase {

	public function test_execute_returns_single_currency_summary_unchanged(): void {
		$canned = [
			'count'          => 7,
			'total'          => 500,
			'currency'       => 'usd',
			'all_currencies' => [ 'usd' ],
		];

		$result = $this->execute_with_summary_response( new \WP_REST_Response( $canned, 200 ) );

		$this->assertSame(
			[
				'count'          => 7,
				'total'          => 500,
				'currency'       => 'usd',
				'all_currencies' => [ 'usd' ],
			],
			$result,
			'execute() must delegate to /wc/v3/payments/authorizations/summary and unwrap the response.'
		);
	}

	public function test_execute_hides_total_when_holds_span_several_currencies(): void {
		$canned = [
			'count'          => 3,
			'total'          => 4500,
			'currency'       => 'usd',
			'all_currencies' => [ 'eur', 'usd' ],
		];

		$result = $this->execute_with_summary_response( new \WP_REST_Response( $canned, 200 ) );

		$this->assertSame( 3, $result['count'] );
		$this->assertNull( $result['total'] );
		$this->assertNull( $result['currency'] );
		$this->assertSame( [ 'eur', 'usd' ], $result['all_currencies'] );
		$this->assertTrue( $result['mixed_currencies'] );
		$this->assertIsString( $result['note'] );
	}

	public function test_execute_returns_summary_without_currency_list_unchanged(): void {
		$canned = [ 'count' => 0 ];

		$result = $this->execute_with_summary_response( new \WP_REST_Response( $canned, 200 ) );

		$this->assertSame( [ 'count' => 0 ], $result );
	}

	public function test_execute_returns_endpoint_error(): void {
		$error = new \WP_Error( 'wcpay_server_error', 'Server unavailable', [ 'status' => 500 ] );

		$result = $this->execute_with_summary_response( $error );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpay_server_error', $result->get_error_code() );
	}

	/**
	 * Runs the ability against a canned summary endpoint result.
	 *
	 * @param \WP_REST_Response|\WP_Error $response What the summary endpoint returns.
	 * @return array|\WP_Error
	 */
	private function execute_with_summary_response( $response ) {
		$filter = function ( $result, $server, $request ) use ( $response ) {
			if ( $request->get_route() === '/wc/v3/payments/authorizations/summary' ) {
				return $response;
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			return GetAuthorizationsSummary::execute( null );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}
	}
}
