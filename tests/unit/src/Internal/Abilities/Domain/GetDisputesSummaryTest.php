<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetDisputesSummary.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetDisputesSummary;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetDisputesSummary
 */
class GetDisputesSummaryTest extends WCPAY_UnitTestCase {

	public function test_execute_delegates_to_disputes_summary_endpoint(): void {
		$canned = [
			'count'    => 10,
			'currency' => 'eur',
		];
		$filter = function ( $result, $server, $request ) use ( $canned ) {
			if ( $request->get_route() === '/wc/v3/payments/disputes/summary' ) {
				$this->assertSame( 'GET', $request->get_method() );
				$query = $request->get_query_params();
				$this->assertSame( 'eur', $query['store_currency_is'] ?? null );
				return new \WP_REST_Response( $canned, 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetDisputesSummary::execute( [ 'store_currency_is' => 'eur' ] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertSame(
			$canned,
			$result,
			'execute() must delegate to /wc/v3/payments/disputes/summary and unwrap the response.'
		);
	}
}
