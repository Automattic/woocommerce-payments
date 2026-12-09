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
		$cases = [
			'unfiltered' => [
				[],
				[
					'count'    => 10,
					'currency' => 'usd',
				],
			],
			'filtered'   => [
				[ 'store_currency_is' => 'eur' ],
				[
					'count'    => 3,
					'currency' => 'eur',
				],
			],
		];

		foreach ( $cases as $scenario => [ $input, $canned ] ) {
			$filter = function ( $result, $server, $request ) use ( $input, $canned ) {
				if ( $request->get_route() === '/wc/v3/payments/disputes/summary' ) {
					$this->assertSame( 'GET', $request->get_method() );
					$currency_query = array_intersect_key( $request->get_query_params(), [ 'store_currency_is' => true ] );
					$this->assertSame( $input, $currency_query );
					return new \WP_REST_Response( $canned, 200 );
				}
				return $result;
			};
			add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

			try {
				$result = GetDisputesSummary::execute( $input );
			} finally {
				remove_filter( 'rest_pre_dispatch', $filter, 10 );
			}

			$this->assertSame( $canned, $result, "Expected the {$scenario} disputes summary body." );
		}
	}
}
