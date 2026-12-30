<?php
/**
 * Get Transactions ability definition.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use WCPay\Internal\Abilities\AbilitiesRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `woocommerce-payments/get-transactions` ability.
 *
 * Paginated list of transactions. Returns the WC 10.9 paginated envelope:
 * `{ transactions: [...], total_pages, page, per_page }`. `page` / `per_page`
 * echo what the ability sent to the controller (the caller's input, or this
 * class's defaults).
 *
 * @see \WC_REST_Payments_Transactions_Controller::get_transactions()
 */
class GetTransactions extends AbstractWCPayAbility implements AbilityDefinition {

	private const DEFAULT_PER_PAGE = 25;
	private const MAX_PER_PAGE     = 100;

	/**
	 * Return the ability name.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return 'woocommerce-payments/get-transactions';
	}

	/**
	 * Return registration args for this ability.
	 *
	 * @return array
	 */
	public static function get_registration_args(): array {
		$filter_properties = [
			'match'                => [
				'type'        => 'string',
				'description' => 'Filter join mode (any|all).',
			],
			'store_currency_is'    => [ 'type' => 'string' ],
			'customer_currency_is' => [ 'type' => 'string' ],
			'orderby'              => [ 'type' => 'string' ],
			'order'                => [
				'type' => 'string',
				'enum' => [ 'asc', 'desc' ],
			],
			'deposit_id'           => [
				'type'        => 'string',
				'description' => 'Filter to transactions belonging to a single payout (deposit) ID. Accepted by both the list and the summary endpoints.',
			],
		] + self::get_filter_properties_with_values();

		return [
			'label'               => __( 'List transactions', 'woocommerce-payments' ),
			'description'         => __( 'List WooPayments transactions with filters (date range, type, source device, channel, customer country, risk level, currency, search). Answers \'show me transactions where X\'.', 'woocommerce-payments' ) . ' ' . AbilitiesRegistrar::get_amounts_note(),
			'category'            => AbilitiesRegistrar::CATEGORY_SLUG,
			'input_schema'        => [
				'type'                 => 'object',
				'default'              => (object) [],
				'properties'           => array_merge(
					self::get_pagination_input_properties( self::DEFAULT_PER_PAGE, self::MAX_PER_PAGE ),
					self::get_date_filter_properties(),
					$filter_properties
				),
				'additionalProperties' => false,
			],
			'output_schema'       => self::get_collection_output_schema(
				'transactions',
				[ 'type' => 'object' ]
			),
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
	 * The filters whose values an agent can't guess, for the list and its summary.
	 *
	 * The server answers an unknown value with an empty list, and an unknown risk level with the payments of normal risk.
	 * Keep the values in step with client/transactions/strings.ts.
	 *
	 * @return array
	 */
	public static function get_filter_properties_with_values(): array {
		return [
			'type_is'             => [
				'type'        => 'string',
				'description' => 'Transaction type filter (charge|payment|refund|payment_refund|dispute|adjustment|…). charge is a card payment, payment is one without a card.',
			],
			'source_device_is'    => [
				'type'        => 'string',
				'description' => __( 'Device of a tap-to-pay payment: ios or android.', 'woocommerce-payments' ),
			],
			'channel_is'          => [
				'type'        => 'string',
				'enum'        => [ 'online', 'in_person', 'in_person_pos' ],
				'description' => __( 'Where the customer paid. in_person leaves out payments at the point of sale: those are in_person_pos.', 'woocommerce-payments' ),
			],
			'customer_country_is' => [
				'type'        => 'string',
				'description' => __( 'Two-letter country code, for example US or DE.', 'woocommerce-payments' ),
			],
			'risk_level_is'       => [
				'type'        => 'string',
				'enum'        => [ '0', '1', '2' ],
				'description' => __( 'Fraud risk of the payment: 0 is normal, 1 is elevated and 2 is highest.', 'woocommerce-payments' ),
			],
			'search'              => [
				'type'        => 'array',
				'items'       => [ 'type' => 'string' ],
				'description' => __( 'Each term is a part of the customer\'s name or email, or a charge ID. It does not look at order numbers.', 'woocommerce-payments' ),
			],
		];
	}

	/**
	 * Execute the get-transactions ability.
	 *
	 * @see \WC_REST_Payments_Transactions_Controller::get_transactions()
	 *
	 * @param array<string, mixed> $input Pagination + filter parameters. See
	 *                                    `get_registration_args()` for shape.
	 * @return array|\WP_Error
	 */
	public static function execute( $input = null ) {
		$input             = self::read_date_filters( $input );
		$input['page']     = isset( $input['page'] ) ? (int) $input['page'] : 1;
		$input['per_page'] = isset( $input['per_page'] ) ? (int) $input['per_page'] : self::DEFAULT_PER_PAGE;

		$response = AbilitiesRegistrar::delegate_to_rest_controller(
			'GET',
			'/wc/v3/payments/transactions',
			$input
		);

		$response = self::add_total_count( $response, '/wc/v3/payments/transactions/summary', $input );

		return self::wrap_paginated_response( $response, 'transactions', $input['page'], $input['per_page'] );
	}
}
