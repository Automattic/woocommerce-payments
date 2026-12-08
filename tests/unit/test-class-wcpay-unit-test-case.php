<?php
/**
 * Class WCPAY_UnitTestCase_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Get_Intention;

/**
 * Tests for the helpers in WCPAY_UnitTestCase.
 */
class WCPAY_UnitTestCase_Test extends WCPAY_UnitTestCase {

	public function test_repeated_option_cache_capture_preserves_each_original_value() {
		$first  = 'wcpay_test_first_cache_slot';
		$second = 'wcpay_test_second_cache_slot';

		try {
			wp_cache_set( $first, 'original', 'options' );
			wp_cache_delete( $second, 'options' );
			$this->capture_option_cache( $first );
			wp_cache_set( $first, 'changed', 'options' );
			$this->capture_option_cache( $first, $second );
			wp_cache_set( $second, 'new', 'options' );

			PHPUnit_Utils::call_method( $this, 'restore_option_cache', [] );

			$this->assertSame( 'original', wp_cache_get( $first, 'options' ) );
			$found = false;
			wp_cache_get( $second, 'options', false, $found );
			$this->assertFalse( $found );
		} finally {
			wp_cache_delete( $first, 'options' );
			wp_cache_delete( $second, 'options' );
		}
	}

	public function test_zero_call_mock_replaces_the_request() {
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->assertInstanceOf( MockObject::class, Get_Intention::create( 'pi_test' ) );
	}
}
