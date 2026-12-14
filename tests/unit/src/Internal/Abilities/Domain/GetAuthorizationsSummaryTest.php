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

	/**
	 * @dataProvider provider_unambiguous_summaries
	 */
	public function test_execute_returns_unambiguous_summary_unchanged( array $summary ): void {
		$result = $this->execute_with_summary_response( new \WP_REST_Response( $summary, 200 ) );

		$this->assertSame( $summary, $result );
	}

	public function provider_unambiguous_summaries(): array {
		return [
			'one currency'       => [
				[
					'count'          => 7,
					'total'          => 500,
					'currency'       => 'usd',
					'all_currencies' => [ 'usd' ],
				],
			],
			'one hold left'      => [
				[
					'count'          => 1,
					'total'          => 10000,
					'currency'       => 'usd',
					'all_currencies' => [ 'eur', 'usd' ],
				],
			],
			'all holds captured' => [
				[
					'count'          => 0,
					'total'          => 0,
					'currency'       => null,
					'all_currencies' => [ 'eur', 'usd' ],
				],
			],
			'no holds or list'   => [ [ 'count' => 0 ] ],
		];
	}

	public function test_execute_hides_total_when_holds_span_several_currencies(): void {
		$canned = [
			'count'          => 26,
			'total'          => 4500,
			'currency'       => 'usd',
			'all_currencies' => [ 'eur', 'usd' ],
		];

		$result = $this->execute_with_summary_response( new \WP_REST_Response( $canned, 200 ) );

		$this->assertSame( 26, $result['count'] );
		$this->assertNull( $result['total'] );
		$this->assertNull( $result['currency'] );
		$this->assertSame( [ 'eur', 'usd' ], $result['all_currencies'] );
		$this->assertTrue( $result['mixed_currencies'] );
		$this->assertStringContainsString( 'Fetch pages from woocommerce-payments/get-authorizations until you have 26 distinct authorizations', $result['note'] );
	}

	/**
	 * @dataProvider provider_unconfirmed_currencies
	 */
	public function test_execute_hides_unconfirmed_total_without_claiming_mixed_currencies( array $currency_data ): void {
		$canned = [
			'count'    => 2,
			'total'    => 15000,
			'currency' => 'usd',
		] + $currency_data;

		$result = $this->execute_with_summary_response( new \WP_REST_Response( $canned, 200 ) );

		$this->assertSame( 2, $result['count'] );
		$this->assertNull( $result['total'] );
		$this->assertNull( $result['currency'] );
		$this->assertArrayNotHasKey( 'mixed_currencies', $result );
		$this->assertStringContainsString( '2 distinct authorizations', $result['note'] );
	}

	public function provider_unconfirmed_currencies(): array {
		return [
			'empty list'     => [ [ 'all_currencies' => [] ] ],
			'missing list'   => [ [] ],
			'malformed list' => [ [ 'all_currencies' => 'usd,eur' ] ],
			'stale currency' => [ [ 'all_currencies' => [ 'eur' ] ] ],
		];
	}

	public function test_execute_returns_endpoint_error(): void {
		$error = new \WP_Error( 'wcpay_server_error', 'Server unavailable', [ 'status' => 500 ] );

		$discard_ability_log = static function ( $message, $level, $context ) {
			$fixture_message = 'AbilitiesRegistrar delegation failed [GET /wc/v3/payments/authorizations/summary]: Server unavailable (wcpay_server_error)';
			return 'woopayments-abilities' === ( $context['source'] ?? null ) && $fixture_message === $message ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_ability_log, 10, 3 );

		try {
			$result = $this->execute_with_summary_response( $error );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $discard_ability_log );
		}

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
				$this->assertSame( 'GET', $request->get_method() );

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
