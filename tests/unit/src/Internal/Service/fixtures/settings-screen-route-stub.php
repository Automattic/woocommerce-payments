<?php
/**
 * Global stub for WooCommerce Core's experimental settings screen route registration helper.
 *
 * @package WooCommerce\Payments\Tests
 */

if ( ! function_exists( 'woocommerce_routes_register_wc_settings_screen_wp_admin_route' ) ) {
	/**
	 * Records route registrations during unit tests.
	 *
	 * @param string $path  Route path.
	 * @param string $stage Stage script module ID.
	 * @param string $route Route script module ID.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Matches WooCommerce Core's runtime helper name.
	function woocommerce_routes_register_wc_settings_screen_wp_admin_route( string $path, string $stage, string $route ): void {
		$GLOBALS['wcpay_test_registered_routes'][] = [ $path, $stage, $route ];
	}
}
