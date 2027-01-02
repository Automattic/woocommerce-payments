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

	const READ_FILTER  = 'woocommerce_payments_abilities_enabled';
	const WRITE_FILTER = 'woocommerce_payments_write_abilities_enabled';

	/**
	 * Reset filters and the current user between tests, then restore the
	 * loader filter wired at plugin bootstrap. The upstream `WP_Abilities_Registry`
	 * singleton keeps registrations across tests, so ability-presence
	 * assertions are suite post-conditions, not per-test.
	 */
	public function tear_down(): void {
		remove_all_filters( self::READ_FILTER );
		remove_all_filters( self::WRITE_FILTER );
		remove_filter( 'woocommerce_ability_definition_classes', [ AbilitiesRegistrar::class, 'append_classes' ] );
		AbilitiesRegistrar::init();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	public function test_registers_only_read_abilities_by_default(): void {
		$names = $this->get_enabled_ability_names();
		$this->assertCount( 17, $names );
		$this->assertContains( 'woocommerce-payments/get-transactions', $names );
		$this->assertContains( 'woocommerce-payments/get-fees-summary', $names );
		$this->assertNotContains( 'woocommerce-payments/get-balance', $names, 'The balance belongs to the Reports area, which is off by default.' );
		$this->assertNotContains( 'woocommerce-payments/refund-charge', $names );
		$this->assertNotContains( 'woocommerce-payments/submit-dispute-evidence', $names );
		$this->assertNotContains( 'woocommerce-payments/accept-dispute', $names );
		$this->assertNotContains( 'woocommerce-payments/upload-dispute-evidence-file', $names );
	}

	/**
	 * Some REST routes exist only while a feature is on. An ability that is offered without its route answers every call with an error.
	 *
	 * @dataProvider provider_reports_area
	 */
	public function test_every_offered_ability_reaches_its_route( string $reports_area_flag ): void {
		update_option( \WC_Payments_Features::REPORTS_AREA_FLAG_NAME, $reports_area_flag );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$GLOBALS['wp_rest_server'] = null;
		// WooCommerce can ask a route of its own while the server is built. That one needs its real answer.
		rest_get_server();

		// Stands in for the callback of a route, after the route was found and has accepted the request.
		add_filter(
			'rest_dispatch_request',
			static function () {
				return new \WP_REST_Response( [ 'data' => [] ], 200 );
			}
		);

		$errors = [];
		foreach ( AbilitiesRegistrar::append_classes( [] ) as $ability_class ) {
			$result = $ability_class::execute(
				[
					'dispute_id'        => 'dp_123',
					'charge_id'         => 'ch_123',
					'payment_intent_id' => 'pi_123',
					'intention_id'      => 'pi_123',
					'status'            => 'review',
					'date_start'        => '2026-12-01T00:00:00',
					'date_end'          => '2026-12-28T23:59:59',
					'currency'          => 'usd',
				]
			);
			if ( is_wp_error( $result ) ) {
				$errors[ $ability_class::get_name() ] = $result->get_error_code();
			}
		}

		$this->assertSame( [], $errors );
	}

	public function provider_reports_area(): array {
		return [
			'the Reports area is off' => [ '0' ],
			'the Reports area is on'  => [ '1' ],
		];
	}

	public function test_init_wires_filter_by_default_when_loader_present(): void {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesLoader' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilitiesLoader required.' );
		}

		remove_filter( 'woocommerce_ability_definition_classes', [ AbilitiesRegistrar::class, 'append_classes' ] );
		AbilitiesRegistrar::init();

		$this->assertNotFalse(
			has_filter( 'woocommerce_ability_definition_classes', [ AbilitiesRegistrar::class, 'append_classes' ] )
		);
	}

	public function test_read_opt_out_leaves_existing_classes_unchanged(): void {
		add_filter( self::READ_FILTER, '__return_false' );

		$caller = [ '\\Some\\Other\\Class' ];

		AbilitiesRegistrar::init();

		// WooCommerce consumes the class list returned by this filter.
		$result = apply_filters( 'woocommerce_ability_definition_classes', $caller );

		$this->assertSame( [ '\\Some\\Other\\Class' ], $result );
	}

	/**
	 * `init()` runs on `plugins_loaded`, before the theme's `functions.php`
	 * loads, so it must not read the enablement filters.
	 */
	public function test_init_does_not_read_enablement_filters(): void {
		$calls    = 0;
		$callback = function ( $enabled ) use ( &$calls ) {
			++$calls;
			return $enabled;
		};
		add_filter( self::READ_FILTER, $callback );
		add_filter( self::WRITE_FILTER, $callback );

		AbilitiesRegistrar::init();

		$this->assertSame( 0, $calls );
	}

	/**
	 * A theme adds its callbacks after `init()` has run; the loader applies
	 * `woocommerce_ability_definition_classes` later, on `wp_abilities_api_init`.
	 */
	public function test_read_opt_out_added_after_init_takes_effect(): void {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesLoader' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilitiesLoader required.' );
		}

		AbilitiesRegistrar::init();
		add_filter( self::READ_FILTER, '__return_false' );

		/** This filter is documented in WooCommerce's AbilitiesLoader. */
		$classes = apply_filters( 'woocommerce_ability_definition_classes', [] );

		$this->assertNotContains( 'WCPay\\Internal\\Abilities\\Domain\\GetTransactions', $classes );
		$this->assertNotContains( 'WCPay\\Internal\\Abilities\\Domain\\RefundCharge', $classes );
	}

	public function test_write_opt_in_added_after_init_takes_effect(): void {
		if ( ! class_exists( '\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesLoader' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilitiesLoader required.' );
		}

		AbilitiesRegistrar::init();
		add_filter( self::WRITE_FILTER, '__return_true' );

		/** This filter is documented in WooCommerce's AbilitiesLoader. */
		$classes = apply_filters( 'woocommerce_ability_definition_classes', [] );

		$this->assertContains( 'WCPay\\Internal\\Abilities\\Domain\\GetTransactions', $classes );
		$this->assertContains( 'WCPay\\Internal\\Abilities\\Domain\\RefundCharge', $classes );
	}

	public function test_append_classes_ignores_non_array_input(): void {
		$this->assertCount( 17, AbilitiesRegistrar::append_classes( null ) );
	}

	public function test_write_filter_adds_write_abilities(): void {
		add_filter( self::WRITE_FILTER, '__return_true' );

		$names = $this->get_enabled_ability_names();
		$this->assertCount( 21, $names );
		$this->assertContains( 'woocommerce-payments/get-transactions', $names );
		$this->assertContains( 'woocommerce-payments/refund-charge', $names );
		$this->assertContains( 'woocommerce-payments/submit-dispute-evidence', $names );
		$this->assertContains( 'woocommerce-payments/accept-dispute', $names );
		$this->assertContains( 'woocommerce-payments/upload-dispute-evidence-file', $names );
	}

	public function test_read_filter_false_disables_read_abilities(): void {
		add_filter( self::READ_FILTER, '__return_false' );

		$this->assertSame( [], AbilitiesRegistrar::append_classes( [] ) );
	}

	/**
	 * Existing callbacks that returned true to opt in now enable the
	 * read-only abilities only.
	 */
	public function test_read_filter_true_does_not_enable_write_abilities(): void {
		add_filter( self::READ_FILTER, '__return_true' );

		$names = $this->get_enabled_ability_names();
		$this->assertCount( 17, $names );
		$this->assertNotContains( 'woocommerce-payments/refund-charge', $names );
	}

	/**
	 * The read filter keeps its existing check: only `false` disables.
	 */
	public function test_read_filter_non_false_value_keeps_read_abilities(): void {
		add_filter( self::READ_FILTER, '__return_zero' );

		$this->assertCount( 17, $this->get_enabled_ability_names() );
	}

	/**
	 * Write abilities need charge and dispute IDs that agents get from the
	 * read abilities, so enabling writes keeps reads on.
	 */
	public function test_write_filter_on_enables_read_abilities_even_when_read_filter_is_off(): void {
		add_filter( self::READ_FILTER, '__return_false' );
		add_filter( self::WRITE_FILTER, '__return_true' );

		$names = $this->get_enabled_ability_names();
		$this->assertCount( 21, $names );
		$this->assertContains( 'woocommerce-payments/get-transactions', $names );
		$this->assertContains( 'woocommerce-payments/refund-charge', $names );
	}

	public function test_filters_receive_their_defaults(): void {
		$received_read  = null;
		$received_write = null;
		add_filter(
			self::READ_FILTER,
			function ( $enabled ) use ( &$received_read ) {
				$received_read = $enabled;
				return $enabled;
			}
		);
		add_filter(
			self::WRITE_FILTER,
			function ( $enabled ) use ( &$received_write ) {
				$received_write = $enabled;
				return $enabled;
			}
		);

		AbilitiesRegistrar::append_classes( [] );

		$this->assertTrue( $received_read );
		$this->assertFalse( $received_write );
	}

	/**
	 * Write abilities can refund charges and accept disputes, so a truthy
	 * value other than `true` must not enable them.
	 *
	 * @dataProvider provider_truthy_non_true_values
	 *
	 * @param mixed $value Value returned by the write filter.
	 */
	public function test_truthy_non_true_write_filter_value_does_not_enable_write_abilities( $value ): void {
		add_filter(
			self::WRITE_FILTER,
			function () use ( $value ) {
				return $value;
			}
		);

		$this->assertNotContains( 'woocommerce-payments/refund-charge', $this->get_enabled_ability_names() );
	}

	public function provider_truthy_non_true_values(): array {
		return [
			'yes string' => [ 'yes' ],
			'one'        => [ 1 ],
			'one string' => [ '1' ],
			'array'      => [ [ 'yes' ] ],
		];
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
			$result = AbilitiesRegistrar::delegate_to_rest_controller(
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
		$this->assertSame( [], $result, 'An empty list is an answer, not an error.' );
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
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/transactions', [] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'fake_error', $result->get_error_code() );
	}

	/**
	 * An empty list means "nothing found", so it can't stand for an answer that nobody could read.
	 */
	public function test_delegate_returns_wp_error_for_an_unreadable_answer(): void {
		$filter = static function ( $result, $server, $request ) {
			return '/wc/v3/payments/transactions' === $request->get_route() ? new \WP_REST_Response( 'Bad gateway for Jane Doe', 200 ) : $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = AbilitiesRegistrar::delegate_to_rest_controller( 'GET', '/wc/v3/payments/transactions' );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_unexpected_response', $result->get_error_code() );
		// The message is logged, so it can't quote the answer, which can hold the details of a payer.
		$this->assertSame( 'The answer from WooPayments could not be read (type: string).', $result->get_error_message() );
	}

	// -------------------------------------------------------------------------
	// Coordinator-level tests (Phase 8)
	// -------------------------------------------------------------------------

	public function test_append_classes_returns_all_ability_classes_when_writes_enabled(): void {
		add_filter( self::WRITE_FILTER, '__return_true' );
		update_option( \WC_Payments_Features::REPORTS_AREA_FLAG_NAME, '1' );

		$expected = $this->get_all_ability_classes();
		$this->assertCount( 22, $expected, 'READ_ABILITY_CLASSES and WRITE_ABILITY_CLASSES should contain all registered abilities.' );

		// Empty input → returns just the WCPay classes.
		$result = AbilitiesRegistrar::append_classes( [] );
		$this->assertSame( $expected, $result );

		// Merging onto a non-empty caller list.
		$caller = [ '\\Some\\Other\\Class' ];
		$result = AbilitiesRegistrar::append_classes( $caller );
		$this->assertSame( '\\Some\\Other\\Class', $result[0] );
		$this->assertCount( 23, $result );
	}

	/**
	 * Guards the read/write split: a write ability added to the read list
	 * would be registered by default.
	 */
	public function test_ability_lists_match_readonly_annotations(): void {
		if ( ! interface_exists( '\\Automattic\\WooCommerce\\Abilities\\AbilityDefinition' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilityDefinition interface required.' );
		}

		foreach ( $this->get_ability_class_constant( 'READ_ABILITY_CLASSES' ) as $class ) {
			$args = $class::get_registration_args();
			$this->assertTrue( $args['meta']['annotations']['readonly'] ?? null, "$class is in READ_ABILITY_CLASSES but is not annotated readonly." );
		}

		foreach ( $this->get_ability_class_constant( 'WRITE_ABILITY_CLASSES' ) as $class ) {
			$args = $class::get_registration_args();
			$this->assertFalse( $args['meta']['annotations']['readonly'] ?? null, "$class is in WRITE_ABILITY_CLASSES but is not annotated as non-readonly." );
		}
	}

	public function test_every_ability_class_implements_ability_definition(): void {
		if ( ! interface_exists( '\\Automattic\\WooCommerce\\Abilities\\AbilityDefinition' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilityDefinition interface required.' );
		}

		$classes = $this->get_all_ability_classes();

		foreach ( $classes as $class ) {
			$this->assertContains(
				'Automattic\\WooCommerce\\Abilities\\AbilityDefinition',
				class_implements( $class ),
				"$class should implement AbilityDefinition."
			);
		}
	}

	public function test_every_ability_class_has_a_well_formed_slug(): void {
		if ( ! interface_exists( '\\Automattic\\WooCommerce\\Abilities\\AbilityDefinition' ) ) {
			$this->markTestSkipped( 'WooCommerce 10.9 AbilityDefinition interface required.' );
		}

		$classes = $this->get_all_ability_classes();

		foreach ( $classes as $class ) {
			$this->assertTrue( method_exists( $class, 'get_name' ), "$class should define get_name()." );
			$name = $class::get_name();
			// Namespace (not category) — plugin ownership lives in the ability
			// name's leading prefix. Category is the broader `woocommerce`
			// discoverability bucket and would not match here.
			$this->assertStringStartsWith( 'woocommerce-payments/', $name );
		}
	}

	/**
	 * An agent that takes hundredths for whole dollars reports or refunds a hundred times the amount.
	 */
	public function test_every_ability_with_amounts_names_their_unit(): void {
		$with_amounts = array_diff( $this->get_all_ability_classes(), [ \WCPay\Internal\Abilities\Domain\UploadDisputeEvidenceFile::class ] );

		foreach ( $with_amounts as $ability_class ) {
			$description = $ability_class::get_registration_args()['description'];
			$this->assertStringContainsString( '1234 means 12.34 USD', $description, $ability_class );
			$this->assertStringContainsString( '1234 means 1234 JPY', $description, $ability_class );
		}
	}

	/**
	 * Names of the abilities `init()` enabled, via the loader filter callback.
	 *
	 * @return string[]
	 */
	private function get_enabled_ability_names(): array {
		return array_map(
			function ( $ability_class ) {
				return $ability_class::get_name();
			},
			AbilitiesRegistrar::append_classes( [] )
		);
	}

	/**
	 * @return string[]
	 */
	private function get_all_ability_classes(): array {
		return array_merge(
			$this->get_ability_class_constant( 'READ_ABILITY_CLASSES' ),
			$this->get_ability_class_constant( 'WRITE_ABILITY_CLASSES' )
		);
	}

	/**
	 * @param string $name Private constant name on AbilitiesRegistrar.
	 * @return string[]
	 */
	private function get_ability_class_constant( string $name ): array {
		return ( new \ReflectionClass( AbilitiesRegistrar::class ) )->getReflectionConstant( $name )->getValue();
	}
}
