<?php
/**
 * Get Authorizations Summary ability definition.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Abilities\Domain;

use Automattic\WooCommerce\Abilities\AbilityDefinition;
use WCPay\Internal\Abilities\AbilitiesRegistrar;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the `woocommerce-payments/get-authorizations-summary` ability.
 *
 * Zero-arg read that returns aggregate counts and total authorized amount
 * for pending authorizations. Answers "how much money is held in uncaptured
 * authorizations?".
 *
 * @see \WC_REST_Payments_Authorizations_Controller::get_authorizations_summary()
 */
class GetAuthorizationsSummary implements AbilityDefinition {

	/**
	 * Return the ability name.
	 *
	 * @return string
	 */
	public static function get_name(): string {
		return 'woocommerce-payments/get-authorizations-summary';
	}

	/**
	 * Return registration args for this ability.
	 *
	 * @return array
	 */
	public static function get_registration_args(): array {
		return [
			'label'               => __( 'Get authorizations summary', 'woocommerce-payments' ),
			'description'         => __( 'Return the count and total of uncaptured authorizations. For multiple holds, total and currency are null unless the cached list contains only the reported currency. If it lists several currencies, mixed_currencies is true.', 'woocommerce-payments' ),
			'category'            => AbilitiesRegistrar::CATEGORY_SLUG,
			'input_schema'        => [
				'type'                 => 'object',
				'default'              => (object) [],
				'properties'           => [],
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
	 * Execute the get-authorizations-summary ability.
	 *
	 * @see \WC_REST_Payments_Authorizations_Controller::get_authorizations_summary()
	 *
	 * @param mixed $_unused_input Unused (zero-arg ability).
	 * @return array|\WP_Error
	 */
	public static function execute( $_unused_input = null ) {
		$result = AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/authorizations/summary' );

		if ( ! is_array( $result ) ) {
			return $result;
		}

		// The cached currency list can outlast a hold, but the count is current.
		if ( ( $result['count'] ?? 0 ) < 2 ) {
			return $result;
		}

		$currencies = $result['all_currencies'] ?? [];
		if ( isset( $result['currency'] ) && [ $result['currency'] ] === $currencies ) {
			return $result;
		}

		// The server adds amounts across currencies and labels the sum with one of them.
		$result['total']    = null;
		$result['currency'] = null;
		if ( is_array( $currencies ) && count( $currencies ) > 1 ) {
			$result['mixed_currencies'] = true;
		}

		$result['note'] = sprintf(
			/* translators: 1: Ability name, 2: Number of uncaptured authorizations. */
			__( 'No reliable total is available. Fetch pages from %1$s until you have %2$d distinct authorizations or reach an empty page. Sum amounts by currency only if the list is complete.', 'woocommerce-payments' ),
			GetAuthorizations::get_name(),
			$result['count']
		);

		return $result;
	}
}
