<?php
/**
 * Starts the bundled subscriptions with one active plugin, and prints which guard hooks are registered.
 *
 * @package WooCommerce\Payments\Tests
 */

// phpcs:disable VariableAnalysis, PSR2.Methods.MethodDeclaration.Underscore -- Globals WordPress reads, and a stand-in for wpdb.

define( 'ABSPATH', $argv[1] );
define( 'WPINC', 'wp-includes' );
define( 'WP_PLUGIN_DIR', $argv[3] );
define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
define( 'WP_PLUGIN_URL', 'https://example.test/wp-content/plugins' );

foreach ( [ 'compat', 'load', 'plugin', 'functions', 'option', 'cache', 'formatting', 'link-template', 'rest-api' ] as $file ) {
	require_once ABSPATH . WPINC . '/' . $file . '.php';
}

wp_cache_init();
// No database: every option the filters below don't answer reads as unset.
$GLOBALS['wpdb'] = new class() {
	/** @var string */
	public $options = 'wp_options';

	public function suppress_errors( $suppress = true ) {
		return false;
	}

	public function get_results( ...$args ) {
		return [];
	}

	public function get_row( ...$args ) {
		return null;
	}

	public function prepare( $query, ...$args ) {
		return $query;
	}

	public function _escape( $data ) {
		return $data;
	}
};
$wp_plugin_paths = [];

/** WooCommerce counts as active. */
class WooCommerce {}
add_filter( 'pre_option_active_plugins', static fn() => [ $argv[4] ] );
add_filter( 'pre_option__wcpay_feature_subscriptions', static fn() => '1' );

require $argv[2] . '/woocommerce-payments.php';
wcpay_init_subscriptions_core();

$registered = [];
foreach ( [ 'wp_loaded', 'woocommerce_subscription_needs_payment', 'rest_dispatch_request' ] as $hook ) {
	foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof WC_Payments_Subscriptions_Core_Payment_Guard ) {
				$registered[] = $hook . ':' . $priority . ':' . $callback['function'][1];
			}
		}
	}
}

echo json_encode( $registered, JSON_THROW_ON_ERROR );
