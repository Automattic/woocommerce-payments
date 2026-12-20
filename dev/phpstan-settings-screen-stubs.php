<?php
/**
 * Stub for the WordPress 7.2 Entity Fields API function used by `SettingsScreenService`.
 *
 * `SettingsScreenService` checks `function_exists( 'wp_register_entity_fields' )` before calling it.
 *
 * Consumers: PHPStan (discovered via `phpstan.neon` → `scanFiles`).
 *
 * @package WooCommerce\Payments
 */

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
