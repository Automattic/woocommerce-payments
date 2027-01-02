/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getConfig } from 'wcpay/utils/checkout';
import { getTracksIdentity } from 'tracks';
import {
	INJECTED_STATE,
	setConnectIframeInjectedState,
} from 'wcpay/checkout/woopay/connect/connect-utils';

/**
 * Builds the URL of the WooPay connect page for this store and visitor.
 *
 * @return {Promise<string>} The connect iframe URL.
 */
const getWooPayConnectIframeUrl = async () => {
	const urlParams = new URLSearchParams( {
		testMode: getConfig( 'testMode' ),
		source_url: window.location.href, // TODO: refactor this to camel case.
		blogId: getConfig( 'woopayMerchantId' ),
	} );

	const tracksUserId = await getTracksIdentity();
	if ( tracksUserId ) {
		urlParams.append( 'tracksUserIdentity', tracksUserId );
	}

	return `${ getConfig( 'woopayHost' ) }/connect/?${ urlParams.toString() }`;
};

/**
 * Appends the hidden WooPay connect iframe to a container. Once the iframe loads, it marks the
 * iframe as injected and announces a postMessage function for it with a
 * `get_iframe_post_message_success` message event, which the WooPay connects listen for.
 *
 * Plain DOM on purpose: the Direct Checkout bundle uses this on every page with a Mini-Cart,
 * and rendering one hidden iframe is not worth loading React and ReactDOM there.
 *
 * @param {HTMLElement} container The element to append the iframe to.
 * @return {Promise<HTMLIFrameElement>} The appended iframe.
 */
export const appendWooPayConnectIframe = async ( container ) => {
	const iframeUrl = await getWooPayConnectIframeUrl();

	const iframe = document.createElement( 'iframe' );
	iframe.id = 'woopay-connect-iframe';
	iframe.title = __(
		'WooPay Connect Direct Checkout',
		'woocommerce-payments'
	);
	Object.assign( iframe.style, {
		height: '0',
		width: '0',
		border: 'none',
		margin: '0',
		padding: '0',
		overflow: 'hidden',
		display: 'block',
		visibility: 'hidden',
		position: 'fixed',
		pointerEvents: 'none',
		userSelect: 'none',
	} );
	iframe.addEventListener( 'load', () => {
		setConnectIframeInjectedState( INJECTED_STATE.INJECTED );

		window.dispatchEvent(
			new MessageEvent( 'message', {
				source: window,
				origin: getConfig( 'woopayHost' ),
				data: {
					action: 'get_iframe_post_message_success',
					value: ( message ) =>
						iframe.contentWindow.postMessage(
							message,
							getConfig( 'woopayHost' )
						),
				},
			} )
		);
	} );
	iframe.src = iframeUrl;

	container.appendChild( iframe );

	return iframe;
};
