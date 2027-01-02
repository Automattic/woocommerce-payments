<?php
/**
 * Get Disputes Summary ability definition.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use WCPay\Internal\Abilities\AbilitiesRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `woocommerce-payments/get-disputes-summary` ability.
 *
 * Filters-only read that returns aggregate counts of disputes by status.
 * Answers "how many disputes are pending response right now?".
 *
 * @see \WC_REST_Payments_Disputes_Controller::get_disputes_summary()
 */
class GetDisputesSummary extends AbstractWCPayAbility implements AbilityDefinition {

	/**
	 * Return the ability name.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return 'woocommerce-payments/get-disputes-summary';
	}

	/**
	 * Return registration args for this ability.
	 *
	 * @return array
	 */
	public static function get_registration_args(): array {
		return [
			'label'               => __( 'Get disputes summary', 'woocommerce-payments' ),
			'description'         => __( 'Return aggregate counts of disputes by status. Answers \'how many disputes are pending response right now?\'.', 'woocommerce-payments' ) . ' ' . AbilitiesRegistrar::get_amounts_note(),
			'category'            => AbilitiesRegistrar::CATEGORY_SLUG,
			'input_schema'        => [
				'type'                 => 'object',
				'default'              => (object) [],
				'properties'           => self::get_date_filter_properties() + [
					'match'             => [ 'type' => 'string' ],
					'store_currency_is' => [ 'type' => 'string' ],
					'search'            => [
						'type'        => 'array',
						'items'       => [
							'type' => 'string',
							'enum' => GetDisputes::STATUSES,
						],
						'description' => __( 'Finds disputes with any of these statuses. It takes no customer and no order; the list of disputes names both.', 'woocommerce-payments' ),
					],
					'status_is'         => [
						'type' => 'string',
						'enum' => GetDisputes::STATUSES,
					],
					'status_is_not'     => [
						'type' => 'string',
						'enum' => GetDisputes::STATUSES,
					],
				],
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
	 * Execute the get-disputes-summary ability.
	 *
	 * @see \WC_REST_Payments_Disputes_Controller::get_disputes_summary()
	 *
	 * @param array<string, mixed> $input Filter parameters. See
	 *                                    `get_registration_args()` for shape.
	 * @return array|\WP_Error
	 */
	public static function execute( $input = null ) {
		return AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/disputes/summary', self::read_date_filters( $input ) );
	}
}
