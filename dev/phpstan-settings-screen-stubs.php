<?php
/**
 * Stubs for WooCommerce's experimental settings screen route helpers.
 *
 * `SettingsScreenService` checks `function_exists()` before calling each function.
 *
 * Consumers: PHPStan (discovered via `phpstan.neon` → `scanFiles`).
 *
 * @package WooCommerce\Payments
 */

/**
 * Register a route for the wc-settings-screen-wp-admin page.
 *
 * @param string      $path           Route path (e.g., '/types/$type/edit/$id').
 * @param string|null $content_module Script module ID for content (stage/inspector).
 * @param string|null $route_module   Script module ID for route lifecycle hooks.
 */
function woocommerce_routes_register_wc_settings_screen_wp_admin_route( $path, $content_module = null, $route_module = null ) {}

/**
 * Render the wc-settings-screen-wp-admin page.
 */
function woocommerce_routes_wc_settings_screen_wp_admin_render_page() {}
