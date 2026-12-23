/**
 * External dependencies
 */
import { act } from '@testing-library/react';

/**
 * Internal dependencies
 */
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';
import { replaceProperties } from './properties';

const attributionId = 'wcpay-express-checkout__order-attribution-inputs';
const compatibilityNodes = `#${ attributionId }, .a11y-speak-intro-text, .a11y-speak-region`;

/**
 * Apply the opacity rules from express-checkout-buttons.scss. The PHP-rendered
 * slot starts transparent and stays that way until the wallet is ready.
 *
 * @return {Function} Removes this fixture's stylesheet.
 */
export const classicWalletStyles = () => {
	const style = document.createElement( 'style' );
	style.textContent = `
		.wcpay-express-checkout-wrapper #wcpay-express-checkout-element { opacity: 0; }
		.wcpay-express-checkout-wrapper #wcpay-express-checkout-element.is-ready { opacity: 1; }
	`;
	document.head.append( style );
	return () => style.remove();
};

/**
 * Create Store API responses the shopper tests can release out of order.
 *
 * @return {Object} Deferred responses and a failure-safe release.
 */
export const classicHeldResponses = () => {
	const pending = new Set();
	return {
		hold( response ) {
			const { resolve, promise } = Promise.withResolvers();
			const release = () => {
				pending.delete( release );
				resolve( response );
			};
			pending.add( release );
			return { promise, release };
		},
		async releaseAll() {
			if ( pending.size ) {
				await act( async () => {
					for ( const release of pending ) {
						release();
					}
				} );
			}
		},
	};
};

/**
 * Supply the jQuery blockUI integration that WooCommerce loads on classic pages.
 *
 * @param {Function} $ jQuery.
 * @return {Function} Restores the original plugin methods.
 */
export const classicElementBlockUi = ( $ ) =>
	replaceProperties( $.fn, {
		block: jest.fn( function () {
			return this.data( 'blockUI.isBlocked', 1 );
		} ),
		unblock: jest.fn( function () {
			return this.data( 'blockUI.isBlocked', 0 );
		} ),
	} );

/**
 * Mount the fake Stripe wallet into the page using the target given to Stripe.
 *
 * @return {Object} Stripe Element mount lifecycle.
 */
export const classicWalletMount = () => {
	const frame = document.createElement( 'iframe' );
	frame.title = 'Express payment';

	return {
		mount: jest.fn( ( target ) => {
			const container =
				typeof target === 'string'
					? document.querySelector( target )
					: target;
			container?.append( frame );
		} ),
		unmount: jest.fn( () => frame.remove() ),
		destroy: jest.fn( () => frame.remove() ),
	};
};

/**
 * Collect jQuery listeners and compatibility nodes added during page startup.
 * The classic scripts bind anonymous handlers without a jQuery namespace.
 *
 * @param {Function} $ jQuery.
 * @return {Object} Registration scope and listener cleanup.
 */
export const classicPageListeners = ( $ ) => {
	const listeners = [];
	const startupNodes = new Set();
	const restoreAnnouncements = preserveWordPressAnnouncements();

	return {
		start() {
			const existingNodes = new Set(
				document.querySelectorAll( compatibilityNodes )
			);
			const on = $.fn.on;
			const restoreJQuery = replaceProperties( $.fn, {
				ready( callback ) {
					callback( $ );
					return this;
				},
				on( events, handler, ...args ) {
					listeners.push( [ this, events, handler, ...args ] );
					return on.call( this, events, handler, ...args );
				},
			} );

			return () => {
				restoreJQuery();
				for ( const node of document.querySelectorAll(
					compatibilityNodes
				) ) {
					if ( ! existingNodes.has( node ) ) {
						startupNodes.add( node );
					}
				}
			};
		},
		dispose() {
			for ( const [ target, ...args ] of listeners ) {
				target.off( ...args );
			}
			for ( const node of startupNodes ) {
				node.remove();
			}
			restoreAnnouncements();
		},
	};
};
