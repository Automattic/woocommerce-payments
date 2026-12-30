<?php
/**
 * Class TracksRuntimeService
 *
 * @package WooCommerce\Payments
 */

declare( strict_types=1 );

namespace WCPay\Internal\Service;

use WCPay\Internal\Proxy\HooksProxy;

/**
 * Marks WooPayments' Tracks events with the copy of WooPayments that sent them.
 *
 * WooCommerce's filters run for every event of the store, so only WooPayments' own events, and the views of
 * WooPayments pages that WooCommerce records, get the property. `WooPay_Tracker` builds its events without
 * these filters and adds the property itself.
 */
class TracksRuntimeService {
	/**
	 * Event property that holds the copy.
	 */
	const PROPERTY = 'wcpay_runtime';

	/**
	 * Value sent by this copy.
	 */
	const RUNTIME = 'extension';

	/**
	 * Hooks proxy instance.
	 *
	 * @var HooksProxy
	 */
	private $hooks_proxy;

	/**
	 * Class constructor.
	 *
	 * @param HooksProxy $hooks_proxy Hooks proxy instance.
	 */
	public function __construct( HooksProxy $hooks_proxy ) {
		$this->hooks_proxy = $hooks_proxy;
	}

	/**
	 * Adds the hooks.
	 */
	public function init_hooks() {
		$this->hooks_proxy->add_filter( 'woocommerce_tracks_event_properties', [ $this, 'mark_server_event' ], 10, 2 );
		$this->hooks_proxy->add_action( 'admin_enqueue_scripts', [ $this, 'mark_browser_events' ] );
	}

	/**
	 * Marks an event that WooPayments records on the server.
	 *
	 * @param array|mixed  $properties Event properties.
	 * @param string|false $event_name Event name with WooCommerce's prefix, or false for the properties of all browser events.
	 *
	 * @return array|mixed
	 */
	public function mark_server_event( $properties, $event_name = false ) {
		if ( is_array( $properties ) && 0 === strpos( (string) $event_name, 'wcadmin_wcpay_' ) ) {
			$properties[ self::PROPERTY ] = self::RUNTIME;
		}

		return $properties;
	}

	/**
	 * Gives the value to `recordEvent()` in `client/tracks`, and marks WooCommerce's views of WooPayments pages.
	 *
	 * The script is attached to `wp-hooks` because WooCommerce can record the view before WooPayments' scripts run.
	 */
	public function mark_browser_events() {
		wp_add_inline_script(
			'wp-hooks',
			sprintf(
				'window.wcpayTracksRuntime = %2$s;
wp.hooks.addFilter( "woocommerce_tracks_client_event_properties", "woocommerce-payments/tracks-runtime", function ( properties, eventName ) {
	var isPaymentsPage = /^payments_|[?&](section=woocommerce_payments|tab=wcpay_multi_currency)/;
	return "wcadmin_page_view" === eventName && isPaymentsPage.test( properties.path ) ? Object.assign( {}, properties, { %1$s: %2$s } ) : properties;
} );',
				self::PROPERTY,
				wp_json_encode( self::RUNTIME )
			)
		);
	}
}
