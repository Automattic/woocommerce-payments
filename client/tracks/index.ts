/**
 * External dependencies
 */
import domReady from '@wordpress/dom-ready';

/**
 * Internal dependencies
 */
import { getConfig } from 'wcpay/utils/checkout';
import { getExpressCheckoutConfig } from 'wcpay/utils/express-checkout';
import { MerchantEvent, ShopperEvent } from './event';

/**
 * Checks if site tracking is enabled.
 *
 * @return {boolean} True if site tracking is enabled.
 */
export const isEnabled = (): boolean => wcTracks.isEnabled;

/**
 * Records site event.
 *
 * By default Woo adds `url`, `blog_lang`, `blog_id`, `store_id`, `products_count`, and `wc_version`
 * properties to every event.
 *
 * Event names will be prefixed with 'wcadmin_' when recorded.
 *
 * @param {Event}  eventName         Name of the event – don't include the 'wcadmin_' prefix, which will be added when recorded.
 * @param {Object} [eventProperties] Event properties (optional).
 */
export const recordEvent = (
	eventName: MerchantEvent,
	eventProperties: Record< string, unknown > = {}
): void => {
	if ( window.wcpayTracksRuntime ) {
		eventProperties.wcpay_runtime = window.wcpayTracksRuntime;
	}
	// TODO: Load these properties in a new script to ensure it's available everywhere.
	// wcpaySettings is not available outside of WCPay pages.
	if ( window.wcpaySettings ) {
		// Add default properties to every event.
		Object.assign( eventProperties, {
			is_test_mode: wcpaySettings.testMode,
			jetpack_connected: wcpaySettings.isJetpackConnected,
			wcpay_version: wcpaySettings.version,
			woo_country_code: wcpaySettings.connect.country,
			hosting_provider: wcpaySettings.trackingInfo?.hosting_provider,
		} );

		// Filter our undefined properties.
		for ( const key in eventProperties ) {
			if ( eventProperties[ key ] === undefined ) {
				delete eventProperties[ key ];
			}
		}
	}
	// Wc-admin track script is enqueued after ours, wrap in domReady
	// to make sure we're not too early.
	domReady( () => {
		const recordFunction = wc?.tracks?.recordEvent ?? wcTracks.recordEvent;
		recordFunction( eventName, eventProperties );
	} );
};

// Each `platform_tracks` request loads WordPress on the merchant's server, so shopper events
// are queued and sent together. The delay covers the page view and the express checkout
// button loads, which arrive a second or two apart.
export const shopperEventsFlushDelay = 2000;
export const shopperEventsMaxWait = 5000;
// Keep in sync with `WooPay_Tracker::MAX_BATCHED_EVENTS`.
export const maxBatchedShopperEvents = 20;
// Sent right away. Checkout can log a guest in when it creates their account, and a request
// sent after that fails the nonce check, because the nonce was created for the guest.
const immediateShopperEvents: ShopperEvent[] = [
	'checkout_place_order_button_click',
];

interface ShopperEventsQueue {
	events: { name: ShopperEvent; properties: Record< string, unknown > }[];
	flushTimer?: ReturnType< typeof setTimeout >;
	firstQueuedAt?: number;
	hasPageHideListeners?: boolean;
}

// Kept on `window` because several WooPayments bundles on the same page include this module.
const getShopperEventsQueue = (): ShopperEventsQueue => {
	const globalWindow = window as typeof window & {
		wcpayShopperEventsQueue?: ShopperEventsQueue;
	};
	if ( ! globalWindow.wcpayShopperEventsQueue ) {
		globalWindow.wcpayShopperEventsQueue = { events: [] };
	}
	return globalWindow.wcpayShopperEventsQueue;
};

/**
 * Sends all queued shopper events in a single request.
 *
 * @param {boolean} isPageHiding Whether the page is being hidden or unloaded.
 */
export const flushShopperEvents = ( isPageHiding = false ): void => {
	const queue = getShopperEventsQueue();
	clearTimeout( queue.flushTimer );
	queue.flushTimer = undefined;
	queue.firstQueuedAt = undefined;

	if ( queue.events.length === 0 ) {
		return;
	}

	const events = queue.events.splice( 0, queue.events.length );
	const nonce =
		getConfig( 'platformTrackerNonce' ) ??
		getExpressCheckoutConfig( 'nonce' )?.platform_tracker;
	const ajaxUrl =
		getConfig( 'ajaxUrl' ) ?? getExpressCheckoutConfig( 'ajax_url' );
	const body = new FormData();

	body.append( 'tracksNonce', nonce );
	body.append( 'action', 'platform_tracks' );
	body.append( 'tracksEvents', JSON.stringify( events ) );

	// `fetch` can be cancelled when the page unloads, so use a beacon instead.
	if ( isPageHiding && navigator.sendBeacon?.( ajaxUrl, body ) ) {
		return;
	}

	fetch( ajaxUrl, {
		method: 'post',
		body,
		keepalive: true,
	} ).catch( () => undefined );
};

/**
 * Records events from buyers (aka shoppers).
 *
 * Event names will be prefixed with 'wcpay_' when recorded. Events are queued and sent
 * together, see `flushShopperEvents()`.
 *
 * @param {string} eventName         Name of the event – don't include the 'wcpay_' prefix, which will be added when recorded.
 * @param {Object} [eventProperties] Event properties (optional).
 */
export const recordUserEvent = (
	eventName: ShopperEvent,
	eventProperties: Record< string, unknown > = {}
): void => {
	// Don't send tracking request if tracking is disabled on the server.
	const isShopperTrackingEnabled =
		getConfig( 'isShopperTrackingEnabled' ) ??
		getExpressCheckoutConfig( 'is_shopper_tracking_enabled' );
	if ( isShopperTrackingEnabled === false ) {
		return;
	}

	const queue = getShopperEventsQueue();
	queue.events.push( { name: eventName, properties: eventProperties } );

	if ( ! queue.hasPageHideListeners ) {
		queue.hasPageHideListeners = true;
		window.addEventListener( 'pagehide', () => flushShopperEvents( true ) );
		document.addEventListener( 'visibilitychange', () => {
			if ( document.visibilityState === 'hidden' ) {
				flushShopperEvents( true );
			}
		} );
	}

	if (
		queue.events.length >= maxBatchedShopperEvents ||
		immediateShopperEvents.includes( eventName )
	) {
		flushShopperEvents();
		return;
	}

	const now = Date.now();
	if ( queue.firstQueuedAt === undefined ) {
		queue.firstQueuedAt = now;
	}
	clearTimeout( queue.flushTimer );
	queue.flushTimer = setTimeout(
		flushShopperEvents,
		Math.min(
			shopperEventsFlushDelay,
			queue.firstQueuedAt + shopperEventsMaxWait - now
		)
	);
};

/**
 * Retrieves the value of the 'tk_ai' cookie from the document's cookies.
 *
 * @return {string | undefined} The value of the 'tk_ai' cookie if found, otherwise undefined.
 */
const getIdentityCookieValue = (): string | undefined => {
	const nameEQ = 'tk_ai=';
	const ca = document.cookie.split( ';' ); // Split cookie string and get all individual name=value pairs in an array
	for ( let i = 0; i < ca.length; i++ ) {
		let c = ca[ i ];
		while ( c.charAt( 0 ) === ' ' ) c = c.substring( 1, c.length ); // Trim leading whitespace
		if ( c.indexOf( nameEQ ) === 0 )
			return c.substring( nameEQ.length, c.length ); // Check if it's the right cookie and return its value
	}
	return undefined; // Return undefined if the cookie is not found
};

/**
 * Asynchronously retrieves the user's Tracks identity, either from a cookie or via an Ajax request.
 *
 * @return {Promise<string | undefined>} A promise that resolves to a stringified object containing the user's Tracks identity,
 *                                        or undefined if the identity cannot be obtained.
 */
export const getTracksIdentity = async (): Promise< string | undefined > => {
	// if cookie is set, get identity from the cookie.
	// eslint-disable-next-line
	let _ui = getIdentityCookieValue();
	if ( _ui ) {
		const data = { _ut: 'anon', _ui: _ui };
		return JSON.stringify( data );
	}
	// Otherwise get it via an Ajax request.
	const nonce =
		getConfig( 'platformTrackerNonce' ) ??
		getExpressCheckoutConfig( 'nonce' )?.platform_tracker;
	const ajaxUrl =
		getConfig( 'ajaxUrl' ) ?? getExpressCheckoutConfig( 'ajax_url' );
	const body = new FormData();

	body.append( 'tracksNonce', nonce );
	body.append( 'action', 'get_identity' );

	try {
		const response = await fetch( ajaxUrl, {
			method: 'post',
			body,
		} );
		if ( ! response.ok ) {
			return undefined;
		}

		const data = await response.json();
		if ( data.success && data.data && data.data._ui && data.data._ut ) {
			return JSON.stringify( data.data );
		}
		return undefined;
	} catch ( error ) {
		return undefined;
	}
};
