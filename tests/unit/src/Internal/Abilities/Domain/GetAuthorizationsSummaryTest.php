<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetAuthorizationsSummary.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetAuthorizations;
use WCPay\Internal\Abilities\Domain\GetAuthorizationsSummary;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetAuthorizationsSummary
 */
class GetAuthorizationsSummaryTest extends WCPAY_UnitTestCase {

	/**
	 * @dataProvider provider_unambiguous_summaries
	 */
	public function test_execute_returns_unambiguous_summary_unchanged( array $summary ): void {
		[ $result, $log_level ] = $this->execute_with_summary_response( new \WP_REST_Response( $summary, 200 ) );

		$this->assertSame( $summary, $result );
		$this->assertNull( $log_level );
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

	/**
	 * @dataProvider provider_unconfirmed_currencies
	 */
	public function test_execute_hides_unconfirmed_total_without_claiming_mixed_currencies( int $count, array $currency_data, ?string $expected_log_level ): void {
		$summary = [
			'count' => $count,
			'total' => 15000,
		] + $currency_data;

		[ $result, $log_level ] = $this->execute_with_summary_response( new \WP_REST_Response( $summary, 200 ) );

		$this->assertSame( $count, $result['count'] );
		$this->assertNull( $result['total'] );
		$this->assertNull( $result['currency'] );
		$this->assertSame( $currency_data['all_currencies'] ?? null, $result['all_currencies'] ?? null );
		$this->assertArrayNotHasKey( 'mixed_currencies', $result );
		$this->assertStringContainsString( GetAuthorizations::get_name(), $result['note'] );
		$this->assertStringContainsString( (string) $count, $result['note'] );
		$this->assertSame( $expected_log_level, $log_level );
	}

	public function provider_unconfirmed_currencies(): array {
		$usd = [ 'currency' => 'usd' ];

		return [
			'several listed currencies'    => [ 26, $usd + [ 'all_currencies' => [ 'eur', 'usd' ] ], null ],
			'empty list'                   => [ 2, $usd + [ 'all_currencies' => [] ], 'warning' ],
			'missing list'                 => [ 2, $usd, 'warning' ],
			'malformed list'               => [ 2, $usd + [ 'all_currencies' => 'usd,eur' ], 'warning' ],
			'stale currency'               => [ 2, $usd + [ 'all_currencies' => [ 'eur' ] ], 'warning' ],
			'missing currency'             => [ 2, [ 'all_currencies' => [ 'usd' ] ], 'warning' ],
			'null currency and list entry' => [
				2,
				[
					'currency'       => null,
					'all_currencies' => [ null ],
				],
				'warning',
			],
		];
	}

	public function test_execute_returns_endpoint_error(): void {
		$error = new \WP_Error( 'wcpay_server_error', 'Server unavailable', [ 'status' => 500 ] );

		[ $result, $log_level ] = $this->execute_with_summary_response( $error );

		$this->assertWPError( $result );
		$this->assertSame( 'wcpay_server_error', $result->get_error_code() );
		$this->assertSame( 'error', $log_level );
	}

	/**
	 * Runs the ability against a canned summary endpoint result.
	 *
	 * @param \WP_REST_Response|\WP_Error $response What the summary endpoint returns.
	 * @return array{array|\WP_Error, string|null} Ability result and log level.
	 */
	private function execute_with_summary_response( $response ): array {
		$filter = function ( $result, $server, $request ) use ( $response ) {
			if ( $request->get_route() === '/wc/v3/payments/authorizations/summary' ) {
				$this->assertSame( 'GET', $request->get_method() );

				return $response;
			}
			return $result;
		};

		$log_level   = null;
		$capture_log = static function ( $message, $level, $context ) use ( &$log_level ) {
			if ( 'woopayments-abilities' !== ( $context['source'] ?? null ) ) {
				return $message;
			}

			$log_level = $level;
			return null;
		};

		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );
		add_filter( 'woocommerce_logger_log_message', $capture_log, 10, 3 );

		try {
			$result = GetAuthorizationsSummary::execute( null );

			return [ $result, $log_level ];
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
			remove_filter( 'woocommerce_logger_log_message', $capture_log );
		}
	}
}
