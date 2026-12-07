<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetTransactionsSummary.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetTransactionsSummary;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetTransactionsSummary
 */
class GetTransactionsSummaryTest extends WCPAY_UnitTestCase {

	public function test_execute_delegates_to_transactions_summary_endpoint(): void {
		$cases = [
			'unfiltered' => [
				[],
				[
					'count' => 42,
					'total' => 9999,
				],
			],
			'filtered'   => [
				[ 'store_currency_is' => 'usd' ],
				[
					'count' => 14,
					'total' => 3333,
				],
			],
		];

		foreach ( $cases as $scenario => [ $input, $canned ] ) {
			$filter = function ( $result, $server, $request ) use ( $input, $canned ) {
				if ( $request->get_route() === '/wc/v3/payments/transactions/summary' ) {
					$this->assertSame( 'GET', $request->get_method() );
					$currency_query = array_intersect_key( $request->get_query_params(), [ 'store_currency_is' => true ] );
					$this->assertSame( $input, $currency_query );
					return new \WP_REST_Response( $canned, 200 );
				}
				return $result;
			};
			add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

			try {
				$result = GetTransactionsSummary::execute( $input );
			} finally {
				remove_filter( 'rest_pre_dispatch', $filter, 10 );
			}

			$this->assertSame( $canned, $result, "Expected the {$scenario} transactions summary body." );
		}
	}
}
