<?php
/**
 * Function in the WCPay namespace kept for code outside WooPayments that calls it. See plugin-functions.php.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay;

defined( 'ABSPATH' ) || exit;

/**
 * Moves all events from Tracker to WC_Tracks.
 *
 * @deprecated 11.5.0 Use Tracker::record_admin_events().
 */
function record_tracker_events() {
	Tracker::record_admin_events();
}
