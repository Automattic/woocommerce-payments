<?php
/**
 * Global stub for WooCommerce Core's experimental settings screen route registration helper.
 *
 * @package WooCommerce\Payments\Tests
 */

if ( ! function_exists( 'woocommerce_routes_register_wc_settings_screen_wp_admin_route' ) ) {
	/**
	 * Records route registrations during unit tests, matching WooCommerce Core's global format.
	 *
	 * @param string      $path           Route path.
	 * @param string|null $content_module Stage script module ID.
	 * @param string|null $route_module   Route script module ID.
	 */
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Matches WooCommerce Core's runtime helper name.
	function woocommerce_routes_register_wc_settings_screen_wp_admin_route( string $path, ?string $content_module = null, ?string $route_module = null ): void {
		$route = [ 'path' => $path ];
		if ( ! empty( $content_module ) ) {
			$route['content_module'] = $content_module;
		}
		if ( ! empty( $route_module ) ) {
			$route['route_module'] = $route_module;
		}
		$GLOBALS['woocommerce_routes_wc_settings_screen_wp_admin_routes'][] = $route;
	}
}
