<?php
/**
 * Tests the number of pages that the list abilities name.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\AbilitiesRegistrar;
use WCPay\Internal\Abilities\Domain;

/**
 * Checks where the total comes from. The REST routes are stand-ins with the keys of the real answers.
 */
class ListTotalsTest extends WCPAY_UnitTestCase {

	/**
	 * Parameters that each asked route got, by route.
	 *
	 * @var array
	 */
	private $asked = [];

	/**
	 * @dataProvider provider_lists
	 */
	public function test_a_full_page_asks_the_summary_of_the_list( string $ability_class, string $route, array $filters, array $page_total = [] ): void {
		$this->answer(
			[
				$route              => [ 'data' => [ [], [] ] ] + $page_total,
				$route . '/summary' => [ 'count' => 5 ],
			]
		);

		$result = $ability_class::execute(
			$filters + [
				'page'     => 2,
				'per_page' => 2,
			]
		);

		$this->assertSame( 3, $result['total_pages'] );
		$this->assertSame( $filters, array_intersect_key( $this->asked[ $route . '/summary' ], $filters ) );
	}

	/**
	 * Columns: class, its route, a filter that has to reach the summary too, and the total that the route names. For payouts, that is only the rows of the page.
	 */
	public function provider_lists(): array {
		return [
			'transactions'   => [ Domain\GetTransactions::class, '/wc/v3/payments/transactions', [ 'type_is' => 'refund' ] ],
			'payouts'        => [ Domain\GetDeposits::class, '/wc/v3/payments/deposits', [ 'status_is' => 'paid' ], [ 'total_count' => 2 ] ],
			'disputes'       => [ Domain\GetDisputes::class, '/wc/v3/payments/disputes', [ 'status_is' => 'lost' ] ],
			'authorizations' => [ Domain\GetAuthorizations::class, '/wc/v3/payments/authorizations', [] ],
		];
	}

	/**
	 * A new list whose route names no total would say that there is one page. Fraud outcomes are the only list with a total from its route.
	 */
	public function test_table_covers_every_list(): void {
		$lists = array_filter(
			AbilitiesRegistrar::append_classes( [] ),
			static function ( $ability_class ) {
				return isset( $ability_class::get_registration_args()['output_schema']['properties']['total_pages'] );
			}
		);

		$this->assertEqualsCanonicalizing( array_merge( array_column( $this->provider_lists(), 0 ), [ Domain\GetFraudOutcomes::class ] ), $lists );
	}

	public function test_an_empty_list_has_no_pages_and_asks_no_summary(): void {
		$this->answer( [ '/wc/v3/payments/transactions' => [ 'data' => [] ] ] );

		$result = Domain\GetTransactions::execute( [] );

		$this->assertSame( 0, $result['total_pages'] );
		$this->assertSame( [ '/wc/v3/payments/transactions' ], array_keys( $this->asked ) );
	}

	public function test_a_page_past_the_end_still_names_the_number_of_pages(): void {
		$this->answer(
			[
				'/wc/v3/payments/transactions'         => [ 'data' => [] ],
				'/wc/v3/payments/transactions/summary' => [ 'count' => 5 ],
			]
		);

		$result = Domain\GetTransactions::execute(
			[
				'page'     => 9,
				'per_page' => 2,
			]
		);

		$this->assertSame( 3, $result['total_pages'] );
	}

	/**
	 * For example, an authorization that is captured between the two requests.
	 */
	public function test_a_row_that_leaves_the_list_meanwhile_does_not_undercut_the_page(): void {
		$this->answer(
			[
				'/wc/v3/payments/authorizations'         => [ 'data' => [ [], [] ] ],
				'/wc/v3/payments/authorizations/summary' => [ 'count' => 2 ],
			]
		);

		$result = Domain\GetAuthorizations::execute(
			[
				'page'     => 2,
				'per_page' => 2,
			]
		);

		$this->assertSame( 2, $result['total_pages'] );
	}

	/**
	 * @dataProvider provider_useless_summaries
	 */
	public function test_without_a_count_there_is_an_error_and_not_a_wrong_number( $summary, string $error_code ): void {
		add_filter( 'woocommerce_logger_log_message', '__return_null' );
		$this->answer(
			[
				'/wc/v3/payments/transactions'         => [ 'data' => [ [] ] ],
				'/wc/v3/payments/transactions/summary' => $summary,
			]
		);

		$result = Domain\GetTransactions::execute( [ 'per_page' => 1 ] );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $error_code, $result->get_error_code() );
	}

	public function provider_useless_summaries(): array {
		return [
			'the summary fails'        => [ new \WP_Error( 'wcpay_test_error', 'Intentional test failure' ), 'wcpay_test_error' ],
			'the summary has no count' => [ [ 'total' => 1 ], 'wcpay_missing_total' ],
		];
	}

	/**
	 * Answers the REST routes, and keeps what each of them was asked.
	 *
	 * @param array $answers Data or error by route.
	 */
	private function answer( array $answers ): void {
		add_filter(
			'rest_pre_dispatch',
			function ( $result, $server, $request ) use ( $answers ) {
				$route                 = $request->get_route();
				$this->asked[ $route ] = $request->get_params();
				return $answers[ $route ] ?? new \WP_Error( 'unexpected_route', $route );
			},
			10,
			3
		);
	}
}
