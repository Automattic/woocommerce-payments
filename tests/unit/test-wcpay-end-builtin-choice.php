<?php
/**
 * Class WCPay_End_Builtin_Choice_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Tests for wcpay_end_builtin_choice().
 */
class WCPay_End_Builtin_Choice_Test extends WCPAY_UnitTestCase {
	private const OPTION_NAME = 'woocommerce_woopayments_builtin';

	/**
	 * @dataProvider provider_stored_choices
	 *
	 * @param string       $stored   The stored choice.
	 * @param string|false $expected The option afterwards.
	 */
	public function test_ends_only_a_choice_of_the_builtin( string $stored, $expected ) {
		update_option( self::OPTION_NAME, $stored, true );

		wcpay_end_builtin_choice();

		$this->assertSame( $expected, get_option( self::OPTION_NAME ) );
	}

	public function provider_stored_choices(): array {
		return [
			'chosen'                   => [ 'yes', false ],
			'turned off'               => [ 'no', 'no' ],
			'went back, not yet noted' => [ 'left', 'left' ],
		];
	}

	public function test_store_without_the_option_gets_no_extra_query() {
		global $wpdb;
		wp_load_alloptions();
		// As at the start of a request: nothing has looked for the option yet.
		wp_cache_delete( 'notoptions', 'options' );
		$queries_before = $wpdb->num_queries;

		wcpay_end_builtin_choice();

		$this->assertSame( $queries_before, $wpdb->num_queries );
	}
}
