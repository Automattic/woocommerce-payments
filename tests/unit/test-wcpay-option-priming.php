<?php
/**
 * Class WCPay_Option_Priming_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Constants;

/**
 * Tests for the per-request option priming in woocommerce-payments.php.
 */
class WCPay_Option_Priming_Test extends WCPAY_UnitTestCase {
	const STORED_OPTION   = 'wcpay_account_data';
	const STORED_VALUE    = [ 'data' => [ 'country' => 'US' ] ];
	const MISSING_OPTION  = '_wcpay_feature_woopay_direct_checkout';
	const MISSING_DEFAULT = 'default';
	const ADMIN_OPTION    = 'wcpay_should_redirect_to_onboarding';
	const ADMIN_SCREEN    = 'dashboard';
	const NEW_VALUE       = '0';

	public function set_up() {
		parent::set_up();

		if ( ! function_exists( 'wp_prime_option_caches' ) ) {
			$this->markTestSkipped( 'Nothing is primed before WordPress 6.4: wp_prime_option_caches() does not exist.' );
		}

		delete_option( self::STORED_OPTION );
		add_option( self::STORED_OPTION, self::STORED_VALUE, '', false );
		delete_option( self::MISSING_OPTION );
		delete_option( self::ADMIN_OPTION );
	}

	public function tear_down() {
		Constants::clear_single_constant( 'DOING_AJAX' );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_options_are_primed_before_the_first_reader_and_then_read_without_queries() {
		$priority = has_action( 'plugins_loaded', 'wcpay_prime_per_request_options' );
		$this->assertIsInt( $priority );
		$this->assertLessThan( has_action( 'plugins_loaded', 'wcpay_init_subscriptions_core' ), $priority );

		$priming_queries = $this->prime_from_a_cold_cache();
		$values          = [];
		$read_queries    = $this->count_queries(
			static function () use ( &$values ) {
				$values = [ get_option( self::STORED_OPTION ), get_option( self::MISSING_OPTION, self::MISSING_DEFAULT ) ];
			}
		);

		$this->assertSame( 1, $priming_queries );
		$this->assertSame( 0, $read_queries );
		$this->assertSame( [ [ 'data' => [ 'country' => 'US' ] ], 'default' ], $values );
	}

	public function test_admin_page_options_are_primed_only_in_admin() {
		$read_admin_option = static function () {
			get_option( self::ADMIN_OPTION );
		};

		$this->prime_from_a_cold_cache();
		$queries_on_the_front_end = $this->count_queries( $read_admin_option );

		set_current_screen( self::ADMIN_SCREEN );
		$this->prime_from_a_cold_cache();
		$queries_in_admin = $this->count_queries( $read_admin_option );

		$this->assertSame( 1, $queries_on_the_front_end );
		$this->assertSame( 0, $queries_in_admin );
	}

	public function test_admin_page_options_are_not_primed_on_admin_ajax_requests() {
		set_current_screen( self::ADMIN_SCREEN );
		Constants::set_constant( 'DOING_AJAX', true );

		$this->prime_from_a_cold_cache();
		$queries = $this->count_queries(
			static function () {
				get_option( self::ADMIN_OPTION );
			}
		);

		$this->assertSame( 1, $queries );
	}

	public function test_nothing_is_primed_with_a_persistent_object_cache() {
		$was_using_ext_object_cache = wp_using_ext_object_cache( true );

		try {
			$priming_queries = $this->prime_from_a_cold_cache();
		} finally {
			// A null would leave the flag on.
			wp_using_ext_object_cache( (bool) $was_using_ext_object_cache );
		}
		$read_queries = $this->count_queries(
			static function () {
				get_option( self::STORED_OPTION );
			}
		);

		$this->assertSame( 0, $priming_queries );
		$this->assertSame( 1, $read_queries );
	}

	/**
	 * The filters add_option() asks whether an option exists, and the priming queries expected with each attached.
	 *
	 * @return array
	 */
	public function provider_filters_that_can_supply_an_option(): array {
		return [
			'its own pre_option filter: the other options are still primed' => [ 'pre_option_' . self::MISSING_OPTION, 1 ],
			'its own default_option filter: the other options are still primed' => [ 'default_option_' . self::MISSING_OPTION, 1 ],
			'a generic pre_option filter: nothing is primed' => [ 'pre_option', 0 ],
		];
	}

	/**
	 * @dataProvider provider_filters_that_can_supply_an_option
	 */
	public function test_an_option_a_filter_can_supply_is_not_primed_so_add_option_is_still_refused( string $hook, int $expected_priming_queries ) {
		// A new object on every call, so add_option() never sees the "no such option" default twice.
		$supply = static function ( $value, $option ) {
			return self::MISSING_OPTION === $option ? new stdClass() : $value;
		};
		add_filter( $hook, $supply, 10, 2 );

		$priming_queries = $this->prime_from_a_cold_cache();
		$added           = add_option( self::MISSING_OPTION, self::NEW_VALUE );

		$this->assertSame( $expected_priming_queries, $priming_queries );
		$this->assertFalse( $added );
	}

	/**
	 * Runs the plugins_loaded callback with nothing but the autoloaded options in the cache.
	 *
	 * @return int The queries it ran.
	 */
	private function prime_from_a_cold_cache(): int {
		wp_cache_flush();
		wp_load_alloptions();

		return $this->count_queries( 'wcpay_prime_per_request_options' );
	}

	/**
	 * @param callable $callback The code to run.
	 * @return int The database queries it ran.
	 */
	private function count_queries( callable $callback ): int {
		global $wpdb;

		$queries_before = $wpdb->num_queries;
		$callback();

		return $wpdb->num_queries - $queries_before;
	}
}
