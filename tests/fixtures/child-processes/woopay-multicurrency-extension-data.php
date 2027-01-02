<?php
/**
 * Compares the extension data for WooPay while WooCommerce Multi-Currency is active.
 *
 * @package WooCommerce\Payments\Tests
 */

// phpcs:disable WordPress.PHP.DevelopmentFunctions -- The output explains a failure.

define( 'ABSPATH', $argv[1] );
define( 'WPINC', $argv[2] );
define( 'WC_ABSPATH', $argv[3] );
require ABSPATH . WPINC . '/load.php';
require ABSPATH . WPINC . '/plugin.php';
require ABSPATH . WPINC . '/functions.php';
require ABSPATH . WPINC . '/cache.php';
require ABSPATH . WPINC . '/shortcodes.php';
require ABSPATH . WPINC . '/class-wp-embed.php';
require ABSPATH . WPINC . '/class-wp-widget.php';

// WooCommerce registers its product description filters when its functions load.
$GLOBALS['wp_embed'] = new WP_Embed();
require WC_ABSPATH . 'includes/wc-core-functions.php';
require $argv[4];
require $argv[5];

define( 'WOOCOMMERCE_MULTICURRENCY_VERSION', '0.0.0' );
$store_currency   = $argv[6];
$shopper_currency = $argv[7];

// Prime the WordPress option cache so the currency lookup needs no database.
wp_cache_init();
wp_cache_add( 'alloptions', [ 'woocommerce_currency' => $store_currency ], 'options' );

$extensions = new \WCPay\WooPay\WooPay_Adapted_Extensions();
$store_data = $extensions->get_extension_data();

add_filter( 'woocommerce_currency', static fn( $currency ) => $store_currency === $currency ? $shopper_currency : $currency );
$shopper_data = $extensions->get_extension_data();

// Compare the PHP values here so transport preserves the array contract.
$expected = [
	[ 'woocommerce-multicurrency' => [ 'currency' => 'USD' ] ],
	[ 'woocommerce-multicurrency' => [ 'currency' => 'EUR' ] ],
];
$actual   = [ $store_data, $shopper_data ];

if ( $expected === $actual ) {
	echo 'Checkout currency payloads match.';
	return;
}

echo 'Expected PHP payloads:', PHP_EOL, var_export( $expected, true ), PHP_EOL;
echo 'Actual PHP payloads:', PHP_EOL, var_export( $actual, true ), PHP_EOL;
