/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * How long checkout waits for Stripe.js before telling the shopper. Loading
 * keeps going after this: a consent banner or script optimizer can release
 * Stripe.js later, and the fields mount when it arrives.
 */
export const stripeJsSlowLoadMs = 5000;

export const settleTimeout: unique symbol = Symbol( 'settle-timeout' );

// Errors thrown while waiting for Stripe.js, as opposed to anything else that
// fails around it, such as missing checkout config.
const stripeJsWaitErrors = new WeakSet< object >();

/**
 * Marks an error as coming from the wait for Stripe.js, so callers can tell a
 * blocked or never-loaded Stripe.js apart from other failures.
 */
export const markStripeJsWaitError = < T >( error: T ): T => {
	if ( typeof error === 'object' && error !== null ) {
		stripeJsWaitErrors.add( error );
	}
	return error;
};

export const isStripeJsWaitError = ( error: unknown ): boolean =>
	typeof error === 'object' &&
	error !== null &&
	stripeJsWaitErrors.has( error );

export const getStripeJsUnavailableMessage = (): string =>
	__(
		"This payment method isn't available right now. The payment form couldn't load, which can happen when an ad blocker or privacy extension is active. Please choose another payment method or refresh the page.",
		'woocommerce-payments'
	);

/**
 * Resolves with the promise's value, or with `settleTimeout` once `ms` pass
 * first. The promise itself keeps running.
 */
export function settleWithin< T >(
	promise: Promise< T >,
	ms: number
): Promise< T | typeof settleTimeout > {
	if ( ms <= 0 ) {
		// An already settled promise wins the race; a pending one loses.
		return Promise.race( [ promise, Promise.resolve( settleTimeout ) ] );
	}

	let timeoutId: ReturnType< typeof setTimeout >;
	const timeout = new Promise< typeof settleTimeout >( ( resolve ) => {
		timeoutId = setTimeout( () => resolve( settleTimeout ), ms );
	} );

	return Promise.race( [ promise, timeout ] ).finally( () =>
		clearTimeout( timeoutId )
	);
}
