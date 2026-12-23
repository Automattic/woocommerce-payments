<?php
/**
 * Guarded stub for WooCommerce Core's experimental settings screen render helper in unit tests.
 *
 * @package WooCommerce\Payments\Tests
 */

if ( ! function_exists( 'woocommerce_routes_wc_settings_screen_wp_admin_render_page' ) ) {
	/**
	 * Stub matching the function existence check in SettingsScreenService::is_screen_available().
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Matches WooCommerce Core's runtime helper name.
	function woocommerce_routes_wc_settings_screen_wp_admin_render_page(): void {}
}
