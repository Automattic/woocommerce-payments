<?php
/**
 * Class WCPay_Init_Subscriptions_Core_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Tests for wcpay_init_subscriptions_core() in woocommerce-payments.php.
 */
class WCPay_Init_Subscriptions_Core_Test extends WCPAY_UnitTestCase {
	const ACTIVE_PLUGINS = [ 'woocommerce-subscriptions/woocommerce-subscriptions.php' ];

	public function test_plugin_activity_is_checked_without_reading_plugin_headers() {
		$active_plugins_reads = 0;
		add_filter( 'wcpay_is_wcpay_subscriptions_enabled', '__return_true' );
		add_filter(
			'pre_option_active_plugins',
			static function () use ( &$active_plugins_reads ) {
				++$active_plugins_reads;
				return self::ACTIVE_PLUGINS;
			}
		);

		wcpay_init_subscriptions_core();

		$this->assertGreaterThan( 0, $active_plugins_reads, 'The active plugins option should be consulted.' );
		$this->assertFalse(
			has_filter( 'wc_subscriptions_object_data', 'wcpay_prepare_subscriptions_copied_data' ),
			'WooCommerce Subscriptions is active, so the bundled subscriptions-core should not start.'
		);
		// get_plugins() keeps the list it builds from the plugin headers in this cache group, which set_up() empties.
		$this->assertFalse( (bool) wp_cache_get( 'plugins', 'plugins' ), 'get_plugins() ran, which reads the header of every plugin file.' );
	}
}
