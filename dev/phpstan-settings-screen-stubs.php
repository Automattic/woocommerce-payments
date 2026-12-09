<?php
/**
 * Stub for the function that adds a route to WooCommerce's experimental settings screen.
 *
 * wp-build generates it in WooCommerce's build output, and WooCommerce only loads it while it loads
 * the screen. `SettingsScreenService` checks that it exists before calling it.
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

/**
 * Registers fields for an entity (WordPress 7.2+).
 *
 * @param string      $origin        Who registers the fields: `core`, or the slug of the plugin or theme.
 * @param string      $kind          The entity kind (e.g. `woo_settings_payments`).
 * @param string      $name          The entity name (e.g. `woopayments`).
 * @param array[]     $fields        The list of field definitions, each with an `id`.
 * @param string|null $script_module The id of the script module providing the JavaScript parts of the fields, if any.
 * @return string[] The ids of the fields registered.
 */
function wp_register_entity_fields( $origin, $kind, $name, $fields, $script_module = null ) {
	return [];
}
