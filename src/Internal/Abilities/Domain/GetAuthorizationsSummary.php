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
			'description'         => __( 'Return aggregate counts and total authorized amount for pending authorizations. Answers \'how much money is held in uncaptured authorizations?\'. When the authorizations span more than one currency (see all_currencies), total and currency are null and mixed_currencies is true, because no single amount exists.', 'woocommerce-payments' ),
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

		$currencies = $result['all_currencies'] ?? null;
		if ( ! is_array( $currencies ) ) {
			return $result;
		}

		if ( count( $currencies ) < 2 ) {
			return $result;
		}

		// The server adds amounts across currencies and labels the sum with one of them.
		// Same guard as the Uncaptured page in client/transactions/uncaptured/index.tsx.
		$result['total']            = null;
		$result['currency']         = null;
		$result['mixed_currencies'] = true;
		$result['note']             = __( 'Authorizations span more than one currency, so there is no single total. List them with woocommerce-payments/get-authorizations to sum each currency.', 'woocommerce-payments' );

		return $result;
	}
}
