<?php
/**
 * Tests the registration arguments shared by every WooPayments ability.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\AbilitiesRegistrar;
use WCPay\Internal\Abilities\Domain;

/**
 * Checks each ability's name, annotations and required input in one table.
 *
 * Ability-specific schema properties are tested in each ability's own test class.
 */
class AbilityRegistrationTest extends WCPAY_UnitTestCase {

	public function test_table_covers_every_registered_ability(): void {
		$reflection = new \ReflectionClass( AbilitiesRegistrar::class );
		$registered = array_merge(
			$reflection->getReflectionConstant( 'READ_ABILITY_CLASSES' )->getValue(),
			$reflection->getReflectionConstant( 'WRITE_ABILITY_CLASSES' )->getValue()
		);

		$tested = array_column( $this->provider_abilities(), 0 );

		sort( $registered );
		sort( $tested );
		$this->assertSame( $registered, $tested );
	}

	/**
	 * Without a fixed list, an unknown value gives a wrong answer and no error: payments of normal risk for "high", every dispute for "not won,lost".
	 *
	 * @dataProvider provider_filter_values
	 */
	public function test_filters_refuse_unknown_values( array $ability_classes, string $filter, $known, $unknown ): void {
		foreach ( $ability_classes as $ability_class ) {
			$schema = $ability_class::get_registration_args()['input_schema']['properties'][ $filter ];

			$this->assertTrue( rest_validate_value_from_schema( $known, $schema ), $ability_class );
			$this->assertWPError( rest_validate_value_from_schema( $unknown, $schema ), $ability_class );
		}
	}

	public function provider_filter_values(): array {
		$transactions = [ Domain\GetTransactions::class, Domain\GetTransactionsSummary::class ];
		$disputes     = [ Domain\GetDisputes::class, Domain\GetDisputesSummary::class ];
		$payouts      = [ Domain\GetDeposits::class, Domain\GetDepositsSummary::class ];

		return [
			'risk level'                 => [ $transactions, 'risk_level_is', '0', 'high' ],
			'channel'                    => [ $transactions, 'channel_is', 'online', 'in-person' ],
			'dispute status'             => [ $disputes, 'status_is', 'charge_refunded', 'closed' ],
			'excluded dispute status'    => [ $disputes, 'status_is_not', 'lost', 'won,lost' ],
			'dispute search'             => [ $disputes, 'search', [ 'won', 'lost' ], [ 'Jane' ] ],
			'payout status'              => [ $payouts, 'status_is', 'in_transit', 'sent' ],
			'excluded payout status'     => [ $payouts, 'status_is_not', 'canceled', 'cancelled' ],
			'fees that match any filter' => [ [ Domain\GetFeesSummary::class ], 'match', 'all', 'any' ],
			'sorting of fraud outcomes'  => [ [ Domain\GetFraudOutcomes::class ], 'orderby', 'created', 'total' ],
		];
	}

	public function test_append_classes_preserves_existing_entries_and_adds_every_ability(): void {
		add_filter( 'woocommerce_payments_write_abilities_enabled', '__return_true' );
		update_option( \WC_Payments_Features::REPORTS_AREA_FLAG_NAME, '1' );

		$caller   = [ '\\Some\\Other\\Class', '\\Another\\Extension\\Class' ];
		$appended = AbilitiesRegistrar::append_classes( $caller );

		$this->assertSame( [ '\\Some\\Other\\Class', '\\Another\\Extension\\Class' ], array_slice( $appended, 0, 2 ) );
		$this->assert_registered_abilities( array_slice( $appended, 2 ) );
		$this->assert_registered_abilities( AbilitiesRegistrar::append_classes( [] ) );
	}

	public function test_write_enabled_registrar_appends_all_abilities_through_the_filter(): void {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesLoader' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilitiesLoader required.' );
		}

		$caller = [ '\\Some\\Other\\Class', '\\Another\\Extension\\Class' ];
		add_filter( 'woocommerce_payments_write_abilities_enabled', '__return_true' );
		update_option( \WC_Payments_Features::REPORTS_AREA_FLAG_NAME, '1' );
		AbilitiesRegistrar::init();

		// WooCommerce consumes the class list returned by this filter.
		$registered = apply_filters( 'woocommerce_ability_definition_classes', $caller );

		$this->assertSame( [ '\\Some\\Other\\Class', '\\Another\\Extension\\Class' ], array_slice( $registered, 0, 2 ) );
		$this->assert_registered_abilities( array_slice( $registered, 2 ) );
	}

	private function assert_registered_abilities( array $registered ): void {
		$expected = array_column( $this->provider_abilities(), 0 );

		sort( $expected );
		sort( $registered );

		$this->assertSame( $expected, $registered );
	}

	/**
	 * @dataProvider provider_abilities
	 */
	public function test_registration_args( string $ability_class, string $name, array $flags, array $required ): void {
		$args = $ability_class::get_registration_args();

		$this->assertSame( $name, $ability_class::get_name() );
		$this->assertSame( 'woocommerce', $args['category'] );
		$this->assertSame( [ $ability_class, 'execute' ], $args['execute_callback'] );
		$this->assertSame( [ AbilitiesRegistrar::class, 'current_user_can_manage_woocommerce' ], $args['permission_callback'] );
		$this->assertTrue( $args['meta']['show_in_rest'] );
		$this->assertSame(
			$flags,
			[
				'readonly'    => $args['meta']['annotations']['readonly'],
				'destructive' => $args['meta']['annotations']['destructive'],
				'idempotent'  => $args['meta']['annotations']['idempotent'],
				'mcp_public'  => $args['meta']['mcp']['public'],
			]
		);
		$this->assertSame( 'object', $args['input_schema']['type'] );
		$this->assertFalse( $args['input_schema']['additionalProperties'] );
		$this->assertSame( $required, $args['input_schema']['required'] ?? [] );
	}

	/**
	 * Columns: class, name, flags, required input.
	 */
	public function provider_abilities(): array {
		$read_only      = [
			'readonly'    => true,
			'destructive' => false,
			'idempotent'  => true,
			'mcp_public'  => true,
		];
		$refund         = [
			'readonly'    => false,
			'destructive' => true,
			'idempotent'  => true,
			'mcp_public'  => false,
		];
		$dispute_action = [
			'readonly'    => false,
			'destructive' => true,
			'idempotent'  => false,
			'mcp_public'  => false,
		];
		$file_upload    = [
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => false,
			'mcp_public'  => false,
		];

		return [
			'get account'                  => [ Domain\GetAccount::class, 'woocommerce-payments/get-account', $read_only, [] ],
			'get deposits overview'        => [ Domain\GetDepositsOverview::class, 'woocommerce-payments/get-deposits-overview', $read_only, [] ],
			'get active loan summary'      => [ Domain\GetActiveLoanSummary::class, 'woocommerce-payments/get-active-loan-summary', $read_only, [] ],
			'get transactions summary'     => [ Domain\GetTransactionsSummary::class, 'woocommerce-payments/get-transactions-summary', $read_only, [] ],
			'get disputes summary'         => [ Domain\GetDisputesSummary::class, 'woocommerce-payments/get-disputes-summary', $read_only, [] ],
			'get authorizations summary'   => [ Domain\GetAuthorizationsSummary::class, 'woocommerce-payments/get-authorizations-summary', $read_only, [] ],
			'get deposits summary'         => [ Domain\GetDepositsSummary::class, 'woocommerce-payments/get-deposits-summary', $read_only, [] ],
			'get dispute'                  => [ Domain\GetDispute::class, 'woocommerce-payments/get-dispute', $read_only, [ 'dispute_id' ] ],
			'get payment intent'           => [ Domain\GetPaymentIntent::class, 'woocommerce-payments/get-payment-intent', $read_only, [ 'payment_intent_id' ] ],
			'get charge'                   => [ Domain\GetCharge::class, 'woocommerce-payments/get-charge', $read_only, [ 'charge_id' ] ],
			'get timeline'                 => [ Domain\GetTimeline::class, 'woocommerce-payments/get-timeline', $read_only, [ 'intention_id' ] ],
			'get transactions'             => [ Domain\GetTransactions::class, 'woocommerce-payments/get-transactions', $read_only, [] ],
			'get disputes'                 => [ Domain\GetDisputes::class, 'woocommerce-payments/get-disputes', $read_only, [] ],
			'get authorizations'           => [ Domain\GetAuthorizations::class, 'woocommerce-payments/get-authorizations', $read_only, [] ],
			'get deposits'                 => [ Domain\GetDeposits::class, 'woocommerce-payments/get-deposits', $read_only, [] ],
			'get balance'                  => [ Domain\GetBalance::class, 'woocommerce-payments/get-balance', $read_only, [ 'date_start', 'date_end', 'currency' ] ],
			'get fraud outcomes'           => [ Domain\GetFraudOutcomes::class, 'woocommerce-payments/get-fraud-outcomes', $read_only, [ 'status' ] ],
			'get fees summary'             => [ Domain\GetFeesSummary::class, 'woocommerce-payments/get-fees-summary', $read_only, [] ],
			'refund charge'                => [ Domain\RefundCharge::class, 'woocommerce-payments/refund-charge', $refund, [ 'charge_id', 'idempotency_key' ] ],
			'submit dispute evidence'      => [ Domain\SubmitDisputeEvidence::class, 'woocommerce-payments/submit-dispute-evidence', $dispute_action, [ 'dispute_id' ] ],
			'accept dispute'               => [ Domain\AcceptDispute::class, 'woocommerce-payments/accept-dispute', $dispute_action, [ 'dispute_id' ] ],
			'upload dispute evidence file' => [ Domain\UploadDisputeEvidenceFile::class, 'woocommerce-payments/upload-dispute-evidence-file', $file_upload, [ 'file_name', 'file_type', 'file_contents' ] ],
		];
	}
}
