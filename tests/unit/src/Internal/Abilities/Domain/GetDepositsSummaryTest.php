<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetDepositsSummary.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetDepositsSummary;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetDepositsSummary
 */
class GetDepositsSummaryTest extends WCPAY_UnitTestCase {

	public function test_execute_delegates_to_deposits_summary_endpoint(): void {
		$cases = [
			'unfiltered' => [
				[],
				[
					'count'    => 5,
					'currency' => 'usd',
				],
			],
			'filtered'   => [
				[ 'store_currency_is' => 'usd' ],
				[
					'count'    => 2,
					'currency' => 'usd',
				],
			],
		];

		foreach ( $cases as $scenario => [ $input, $canned ] ) {
			$filter = function ( $result, $server, $request ) use ( $input, $canned ) {
				if ( $request->get_route() === '/wc/v3/payments/deposits/summary' ) {
					$this->assertSame( 'GET', $request->get_method() );
					$currency_query = array_intersect_key( $request->get_query_params(), [ 'store_currency_is' => true ] );
					$this->assertSame( $input, $currency_query );
					return new \WP_REST_Response( $canned, 200 );
				}
				return $result;
			};
			add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

			try {
				$result = GetDepositsSummary::execute( $input );
			} finally {
				remove_filter( 'rest_pre_dispatch', $filter, 10 );
			}

			$this->assertSame( $canned, $result, "Expected the {$scenario} deposits summary body." );
		}
	}
}
