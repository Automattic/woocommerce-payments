<?php
/**
 * Get Transactions Summary ability definition.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use WCPay\Internal\Abilities\AbilitiesRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `woocommerce-payments/get-transactions-summary` ability.
 *
 * Filters-only read that returns aggregate counts and totals for a
 * transactions filter. Answers "how many transactions / how much volume
 * in this window?" without paging the list.
 *
 * @see \WC_REST_Payments_Transactions_Controller::get_transactions_summary()
 */
class GetTransactionsSummary extends AbstractWCPayAbility implements AbilityDefinition {

	/**
	 * Return the ability name.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return 'woocommerce-payments/get-transactions-summary';
	}

	/**
	 * Return registration args for this ability.
	 *
	 * @return array
	 */
	public static function get_registration_args(): array {
		return [
			'label'               => __( 'Get transactions summary', 'woocommerce-payments' ),
			'description'         => __( 'Return aggregate counts and totals for a transactions filter. Answers \'how many transactions / how much volume in this window?\' without paging the list. With several currencies, the totals and currency are null; use totals_by_currency.', 'woocommerce-payments' ) . ' ' . AbilitiesRegistrar::get_amounts_note(),
			'category'            => AbilitiesRegistrar::CATEGORY_SLUG,
			'input_schema'        => [
				'type'                 => 'object',
				'default'              => (object) [],
				'properties'           => self::get_date_filter_properties() + [
					'match'                => [
						'type'        => 'string',
						'description' => 'Filter join mode (any|all).',
					],
					'store_currency_is'    => [ 'type' => 'string' ],
					'customer_currency_is' => [ 'type' => 'string' ],
					'deposit_id'           => [
						'type'        => 'string',
						'description' => 'Filter to transactions belonging to a single payout (deposit) ID. Accepted by both the list and the summary endpoints.',
					],
				] + GetTransactions::get_filter_properties_with_values(),
				'additionalProperties' => false,
			],
			'execute_callback'    => [ self::class, 'execute' ],
			'permission_callback' => [ AbilitiesRegistrar::class, 'current_user_can_manage_woocommerce' ],
			'meta'                => [
				'annotations'  => [
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
				],
				'show_in_rest' => true,
				'mcp'          => [
					'public' => true,
				],
			],
		];
	}

	/**
	 * Execute the get-transactions-summary ability.
	 *
	 * @see \WC_REST_Payments_Transactions_Controller::get_transactions_summary()
	 *
	 * @param array<string, mixed> $input Filter parameters. See
	 *                                    `get_registration_args()` for shape.
	 * @return array|\WP_Error
	 */
	public static function execute( $input = null ) {
		return self::match_totals_to_currency( AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/transactions/summary', self::read_date_filters( $input ) ) );
	}
}
