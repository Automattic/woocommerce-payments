<?php
/**
 * Class AbilitiesRegistrarTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\Abilities;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\AbilitiesRegistrar;

/**
 * Tests for the AbilitiesRegistrar scaffold.
 */
class AbilitiesRegistrarTest extends WCPAY_UnitTestCase {

	const FEATURE_FILTER = 'woocommerce_payments_abilities_enabled';

	/**
	 * Reset filters and the current user between tests. The upstream
	 * `WP_Abilities_Registry` singleton keeps registrations across tests,
	 * so ability-presence assertions are suite post-conditions, not
	 * per-test.
	 */
	public function tear_down(): void {
		remove_all_filters( self::FEATURE_FILTER );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_init_is_no_op_when_feature_flag_disabled(): void {
		remove_all_filters( self::FEATURE_FILTER );

		$caller = [ '\\Some\\Other\\Class' ];

		AbilitiesRegistrar::init();

		/** WooCommerce consumes the class list returned by this filter. */
		$result = apply_filters( 'woocommerce_ability_definition_classes', $caller ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Exercises an existing hook.
		$this->assertSame( [ '\\Some\\Other\\Class' ], $result );
	}

	public function test_current_user_can_manage_woocommerce_matches_capability(): void {
		$subscriber_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber_id );
		$this->assertFalse(
			AbilitiesRegistrar::current_user_can_manage_woocommerce(),
			'Subscribers must not pass the manage_woocommerce capability check.'
		);

		$admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_id );
		$this->assertTrue(
			AbilitiesRegistrar::current_user_can_manage_woocommerce(),
			'Administrators must pass the manage_woocommerce capability check.'
		);
	}

	/**
	 * Asserts the pagination/sort key translation reaches the dispatched
	 * `WP_REST_Request`. A regression here would silently revert list
	 * abilities to the controller's default page size / sort order.
	 */
	public function test_delegate_translates_pagination_keys_at_request_layer(): void {
		$captured = null;
		$filter   = function ( $result, $server, $request ) use ( &$captured ) {
			if ( $request->get_route() === '/wc/v3/payments/transactions' ) {
				$captured = [
					'per_page'  => $request->get_param( 'per_page' ),
					'pagesize'  => $request->get_param( 'pagesize' ),
					'orderby'   => $request->get_param( 'orderby' ),
					'sort'      => $request->get_param( 'sort' ),
					'order'     => $request->get_param( 'order' ),
					'direction' => $request->get_param( 'direction' ),
				];
				return new \WP_REST_Response( [], 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			AbilitiesRegistrar::delegate_to_rest_controller(
				'GET',
				'/wc/v3/payments/transactions',
				[
					'per_page' => 5,
					'orderby'  => 'amount',
					'order'    => 'asc',
				]
			);
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertNotNull( $captured, 'rest_pre_dispatch filter did not capture the transactions request — route mismatch.' );
		$this->assertSame( 5, $captured['pagesize'], 'per_page must translate to pagesize on the WP_REST_Request.' );
		$this->assertSame( 'amount', $captured['sort'], 'orderby must translate to sort on the WP_REST_Request.' );
		$this->assertSame( 'asc', $captured['direction'], 'order must translate to direction on the WP_REST_Request.' );
		$this->assertNull( $captured['per_page'], 'per_page must be removed after translation.' );
		$this->assertNull( $captured['orderby'], 'orderby must be removed after translation.' );
		$this->assertNull( $captured['order'], 'order must be removed after translation.' );
	}

	/**
	 * When the caller supplies both the agent-facing key (`per_page`) and
	 * the canonical Paginated key (`pagesize`), the canonical value wins.
	 */
	public function test_delegate_preserves_canonical_key_when_caller_supplies_both(): void {
		$captured = null;
		$filter   = function ( $result, $server, $request ) use ( &$captured ) {
			if ( $request->get_route() === '/wc/v3/payments/transactions' ) {
				$captured = $request->get_param( 'pagesize' );
				return new \WP_REST_Response( [], 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			AbilitiesRegistrar::delegate_to_rest_controller(
				'GET',
				'/wc/v3/payments/transactions',
				[
					'per_page' => 5,
					'pagesize' => 99,
				]
			);
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertSame( 99, $captured, 'When both `per_page` and `pagesize` are supplied, the canonical `pagesize` must win.' );
	}

	/**
	 * Exercises the success-unwrap branch: a `WP_REST_Response` returned by
	 * `rest_pre_dispatch` should reach `delegate_to_rest_controller()` and
	 * be unwrapped to its data array.
	 */
	public function test_delegate_unwraps_successful_wp_rest_response(): void {
		$filter = function ( $result, $server, $request ) {
			if ( strpos( $request->get_route(), '/wc/v3/payments/transactions' ) === 0 ) {
				return new \WP_REST_Response( [ 'data' => 'fake-success' ], 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/transactions', [ 'per_page' => 5 ] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertIsArray( $result );
		$this->assertSame( [ 'data' => 'fake-success' ], $result );
	}

	/**
	 * Error-status `WP_REST_Response` should be converted to `WP_Error` via
	 * `is_error()` → `as_error()` so callers can use `is_wp_error()`.
	 */
	public function test_delegate_returns_wp_error_for_error_wp_rest_response(): void {
		$filter = function ( $result, $server, $request ) {
			if ( strpos( $request->get_route(), '/wc/v3/payments/transactions' ) === 0 ) {
				return new \WP_REST_Response(
					[
						'code'    => 'fake_error',
						'message' => 'Intentional test failure',
						'data'    => [ 'status' => 400 ],
					],
					400
				);
			}
			return $result;
		};
		// This fixture owns the diagnostic from the synthetic abilities error.
		$discard_ability_log = static function ( $message, $level, $context ) {
			$fixture_message = 'AbilitiesRegistrar delegation failed [GET /wc/v3/payments/transactions]: Intentional test failure (fake_error)';
			return 'woopayments-abilities' === ( $context['source'] ?? null ) && $fixture_message === $message ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_ability_log, 10, 3 );
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/transactions', [] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
			remove_filter( 'woocommerce_logger_log_message', $discard_ability_log );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'fake_error', $result->get_error_code() );
	}

	public function test_every_ability_class_implements_ability_definition(): void {
		if ( ! interface_exists( '\\Automattic\\WooCommerce\\Abilities\\AbilityDefinition' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilityDefinition interface required.' );
		}

		$classes = AbilitiesRegistrar::append_classes( [] );

		foreach ( $classes as $class ) {
			$this->assertContains(
				'Automattic\\WooCommerce\\Abilities\\AbilityDefinition',
				class_implements( $class ),
				"$class should implement AbilityDefinition."
			);
		}
	}
}
