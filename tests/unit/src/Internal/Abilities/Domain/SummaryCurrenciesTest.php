<?php
/**
 * Tests for the currencies of the summary abilities.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetDepositsSummary;
use WCPay\Internal\Abilities\Domain\GetFeesSummary;
use WCPay\Internal\Abilities\Domain\GetTransactionsSummary;

/**
 * The server names one currency beside the totals, whatever currencies the rows have.
 */
class SummaryCurrenciesTest extends WCPAY_UnitTestCase {

	/**
	 * @dataProvider provider_summaries
	 */
	public function test_totals_belong_to_the_named_currency_or_are_null( string $ability, array $answer, array $changes ): void {
		add_filter(
			'rest_pre_dispatch',
			static function () use ( $answer ) {
				return $answer;
			}
		);

		$result = $ability::execute( [] );

		$this->assertSame( ! isset( $result['currency'] ), isset( $result['note'] ) );
		unset( $result['note'] );
		$this->assertSame( array_merge( $answer, $changes ), $result );
	}

	public function provider_summaries(): array {
		$euros       = [
			'count' => 3,
			'total' => 5000,
			'fees'  => 200,
			'net'   => 4800,
		];
		$dollars     = [
			'count' => 1,
			'total' => 1000,
			'fees'  => 59,
			'net'   => 941,
		];
		$no_rows     = [
			'count'              => 0,
			'currency'           => 'usd',
			'total'              => 0,
			'fees'               => 0,
			'net'                => 0,
			'totals_by_currency' => [],
		];
		$only_euros  = [
			'count'              => 3,
			'totals_by_currency' => [ 'eur' => $euros ],
		] + $no_rows;
		$both        = [
			'count'              => 4,
			'currency'           => 'usd',
			'totals_by_currency' => [
				'eur' => $euros,
				'usd' => $dollars,
			],
		] + $dollars;
		$null_totals = [
			'currency' => null,
			'total'    => null,
			'fees'     => null,
			'net'      => null,
		];

		return [
			'transactions in euros only, beside zero dollars' => [
				GetTransactionsSummary::class,
				$only_euros,
				[
					'currency' => 'eur',
					'total'    => 5000,
					'fees'     => 200,
					'net'      => 4800,
				],
			],
			'transactions in two currencies' => [ GetTransactionsSummary::class, $both, $null_totals ],
			'fees in two currencies'         => [ GetFeesSummary::class, $both, $null_totals ],
			'payouts in two currencies'      => [
				GetDepositsSummary::class,
				[
					'count'              => 2,
					'total'              => 6000,
					'currency'           => 'usd',
					'totals_by_currency' => [
						'eur' => [
							'count' => 1,
							'total' => 5000,
						],
						'usd' => [
							'count' => 1,
							'total' => 1000,
						],
					],
				],
				[
					'total'    => null,
					'currency' => null,
				],
			],
			'no transactions'                => [ GetTransactionsSummary::class, $no_rows, [] ],
		];
	}
}
