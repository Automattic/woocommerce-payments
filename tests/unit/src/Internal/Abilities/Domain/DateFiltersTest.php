<?php
/**
 * Tests the date filters of every ability that has them.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\AbilitiesRegistrar;
use WCPay\Internal\Abilities\Domain;

/**
 * Checks the dates that reach the REST route, for a store in New York (UTC-5 in December).
 */
class DateFiltersTest extends WCPAY_UnitTestCase {

	public function set_up() {
		parent::set_up();

		update_option( 'timezone_string', 'America/New_York' );
	}

	/**
	 * @dataProvider provider_abilities
	 */
	public function test_a_plain_day_is_a_whole_day( string $ability_class, string $start, string $end, string $described_as ): void {
		$sent = $this->get_sent_params(
			$ability_class,
			[
				'date_after'   => '2026-12-27',
				'date_before'  => '2026-12-27',
				'date_between' => [ '2026-12-27', '2026-12-27' ],
			]
		);

		$this->assertSame( $start, $sent['date_after'] );
		$this->assertSame( $end, $sent['date_before'] );
		$this->assertSame( [ $start, $end ], $sent['date_between'] );
		$this->assertStringContainsString( $described_as, $ability_class::get_registration_args()['input_schema']['properties']['date_between']['description'] );
	}

	/**
	 * Columns: class, first and last second of December 27, 2026 in UTC, and what the schema calls the day. A payout's date is a calendar day at midnight UTC.
	 */
	public function provider_abilities(): array {
		$store_day    = [ '2026-12-27 05:00:00', '2026-12-28 04:59:59', "a day in the store's timezone" ];
		$calendar_day = [ '2026-12-27 00:00:00', '2026-12-27 23:59:59', 'a calendar day in UTC' ];

		return [
			'get transactions'         => [ Domain\GetTransactions::class, ...$store_day ],
			'get transactions summary' => [ Domain\GetTransactionsSummary::class, ...$store_day ],
			'get disputes'             => [ Domain\GetDisputes::class, ...$store_day ],
			'get disputes summary'     => [ Domain\GetDisputesSummary::class, ...$store_day ],
			'get fees summary'         => [ Domain\GetFeesSummary::class, ...$store_day ],
			'get deposits'             => [ Domain\GetDeposits::class, ...$calendar_day ],
			'get deposits summary'     => [ Domain\GetDepositsSummary::class, ...$calendar_day ],
		];
	}

	/**
	 * @dataProvider provider_written_dates
	 */
	public function test_reads_only_the_documented_forms( string $date, string $expected ): void {
		$sent = $this->get_sent_params( Domain\GetTransactions::class, [ 'date_before' => $date ] );

		$this->assertSame( $expected, $sent['date_before'] );
	}

	/**
	 * Columns: the date as the caller writes it, and as it is sent.
	 */
	public function provider_written_dates(): array {
		return [
			'a time is in UTC, as before'        => [ '2026-12-27 10:00:00', '2026-12-27 10:00:00' ],
			'ISO 8601 without an offset'         => [ '2026-12-27T10:00:00', '2026-12-27 10:00:00' ],
			'ISO 8601 in UTC, with milliseconds' => [ '2026-12-27T10:00:00.000Z', '2026-12-27 10:00:00' ],
			'ISO 8601 with an offset'            => [ '2026-12-27T01:30:00+02:00', '2026-12-26 23:30:00' ],
			'an offset after a space'            => [ '2026-12-27 01:30:00+02:00', '2026-12-26 23:30:00' ],
			'the last day there is'              => [ '9999-12-31', '9999-12-31 23:59:59' ],
			'a day that does not exist'          => [ '2026-02-30', '2026-02-30' ],
			'the same with a time'               => [ '2026-02-30T10:00:00Z', '2026-02-30T10:00:00Z' ],
			'a word is left to the route'        => [ 'yesterday', 'yesterday' ],
		];
	}

	/**
	 * @dataProvider provider_ranges
	 */
	public function test_a_range_has_all_of_its_days( array $range, array $expected ): void {
		$sent = $this->get_sent_params( Domain\GetTransactions::class, [ 'date_between' => $range ] );

		$this->assertSame( $expected, $sent['date_between'] );
	}

	/**
	 * Columns: the range as the caller writes it, and as it is sent.
	 */
	public function provider_ranges(): array {
		return [
			'the wrong way round'                  => [ [ '2026-12-28', '2026-12-27' ], [ '2026-12-27 05:00:00', '2026-12-29 04:59:59' ] ],
			'from a time to the end of that day'   => [ [ '2026-12-27T10:00:00Z', '2026-12-27' ], [ '2026-12-27 10:00:00', '2026-12-28 04:59:59' ] ],
			'from the start of a day until a time' => [ [ '2026-12-27', '2026-12-27T10:00:00Z' ], [ '2026-12-27 05:00:00', '2026-12-27 10:00:00' ] ],
		];
	}

	/**
	 * An ability that offers these filters and does not read them would refuse a day or lose the last one.
	 */
	public function test_table_covers_every_ability_with_date_filters(): void {
		$with_date_filters = array_filter(
			AbilitiesRegistrar::append_classes( [] ),
			static function ( $ability_class ) {
				return isset( $ability_class::get_registration_args()['input_schema']['properties']['date_before'] );
			}
		);

		$this->assertEqualsCanonicalizing( array_column( $this->provider_abilities(), 0 ), $with_date_filters );
	}

	/**
	 * Runs an ability and returns the parameters that its REST route gets. The route itself does not run.
	 */
	private function get_sent_params( string $ability_class, array $input ): array {
		$sent = [];
		add_filter(
			'rest_pre_dispatch',
			static function ( $result, $server, $request ) use ( &$sent ) {
				$sent = $request->get_params();
				return new \WP_REST_Response( [], 200 );
			},
			10,
			3
		);
		$ability_class::execute( $input );

		return $sent;
	}
}
