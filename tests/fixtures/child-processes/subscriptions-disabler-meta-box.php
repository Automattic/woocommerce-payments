<?php
/**
 * Removes the Related Orders meta box on a store where WooCommerce Subscriptions defines its functions.
 *
 * @package WooCommerce\Payments\Tests
 */

// phpcs:disable VariableAnalysis -- Globals WordPress writes.

define( 'ABSPATH', $argv[1] );
define( 'WPINC', 'wp-includes' );

require ABSPATH . 'wp-includes/compat.php';
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/formatting.php';
require ABSPATH . 'wp-includes/post.php';
require ABSPATH . 'wp-includes/class-wp-walker.php';
require ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require ABSPATH . 'wp-admin/includes/screen.php';
require ABSPATH . 'wp-admin/includes/template.php';
require $argv[2];

function wcs_get_page_screen_id( $type ) {
	return 'wc-orders--' . $type;
}

$screen_id = 'wc-orders--shop_order';
add_meta_box( 'subscription_renewal_orders', 'Related Orders', '__return_true', $screen_id, 'normal', 'low' );
$was_added = isset( $wp_meta_boxes[ $screen_id ]['normal']['low']['subscription_renewal_orders'] );

( new WC_Payments_Subscriptions_Disabler() )->remove_related_orders_meta_box( 'shop_order', null );

echo json_encode(
	[
		$was_added,
		$wp_meta_boxes[ $screen_id ]['normal']['low']['subscription_renewal_orders'],
	],
	JSON_THROW_ON_ERROR
);
