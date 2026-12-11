/**
 * External dependencies
 */
import { dispatch, select, subscribe } from '@wordpress/data';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import {
	getPaymentDetailsLoadingMessage,
	getPaymentFormLoadedMessage,
	getPaymentMethodsStuckMessage,
	getStripeJsUnavailableMessage,
	getTimeLeftSincePageLoad,
	stripeJsSlowLoadMs,
} from 'wcpay/checkout/utils/stripe-js-load';
import {
	WC_STORE_CART,
	WC_STORE_CHECKOUT,
	WC_STORE_PAYMENT,
	WC_STORE_VALIDATION,
	WC_CHECKOUT_NOTICE_CONTEXT,
} from 'wcpay/checkout/constants';

const VALIDATION_ERROR_ID = 'wcpay-payment-methods-loading';
// Both from page load. The express checks give up on Stripe.js after
// stripeJsSlowLoadMs, so it should have loaded well before the first. They
// then give up on their hidden element after another stripeJsSlowLoadMs, both
// waits starting after page load, so the payment methods should have loaded
// well before the second.
const STRIPE_JS_UNAVAILABLE_MS = stripeJsSlowLoadMs * 2;
const PAYMENT_METHODS_STUCK_MS = stripeJsSlowLoadMs * 3;

// How many Place Order checks each WooPayments method has in place right now,
// by gateway ID, how many of those only refuse the press until Stripe.js
// loads, and the guards to tell when that changes.
const placeOrderChecks = new Map();
const stripeJsWaitChecks = new Map();
const checksListeners = new Set();

const notifyChecksListeners = () =>
	checksListeners.forEach( ( listener ) => listener() );

const addCheck = ( checks, gatewayId ) =>
	checks.set( gatewayId, ( checks.get( gatewayId ) ?? 0 ) + 1 );

const removeCheck = ( checks, gatewayId ) => {
	const count = checks.get( gatewayId ) - 1;
	if ( count > 0 ) {
		checks.set( gatewayId, count );
	} else {
		checks.delete( gatewayId );
	}
};

// Whether the method has a check that lets a payment through, not only one
// refusing it while Stripe.js loads.
const hasReadyCheck = ( gatewayId ) =>
	( placeOrderChecks.get( gatewayId ) ?? 0 ) >
	( stripeJsWaitChecks.get( gatewayId ) ?? 0 );

/**
 * Tells the Place Order guard that a WooPayments method has a Place Order
 * check in place, so the guard can let go for that method. Components use
 * usePlaceOrderCheck instead, which calls this once Blocks takes up the check's
 * onPaymentSetup observer.
 *
 * @param {string}  gatewayId                  The gateway ID of the method the check is for.
 * @param {Object}  [options]
 * @param {boolean} [options.waitsForStripeJs] Whether the check only refuses the press until Stripe.js loads.
 * @return {() => void} Call it when the check is removed.
 */
export const registerPlaceOrderCheck = (
	gatewayId,
	{ waitsForStripeJs = false } = {}
) => {
	addCheck( placeOrderChecks, gatewayId );
	if ( waitsForStripeJs ) {
		addCheck( stripeJsWaitChecks, gatewayId );
	}
	notifyChecksListeners();

	return () => {
		removeCheck( placeOrderChecks, gatewayId );
		if ( waitsForStripeJs ) {
			removeCheck( stripeJsWaitChecks, gatewayId );
		}
		notifyChecksListeners();
	};
};

const hold = () =>
	dispatch( WC_STORE_VALIDATION ).setValidationErrors( {
		[ VALIDATION_ERROR_ID ]: {
			message: getPaymentDetailsLoadingMessage(),
			hidden: true,
		},
	} );

const release = () => {
	dispatch( WC_STORE_VALIDATION ).clearValidationError( VALIDATION_ERROR_ID );
	// Blocks only clears checkout notices on a submit that gets through, so
	// the notice would outlive the wait.
	dispatch( 'core/notices' ).removeNotice(
		VALIDATION_ERROR_ID,
		WC_CHECKOUT_NOTICE_CONTEXT
	);
};

// Blocks shows nothing for a validation error with no field, so say why
// Place Order did nothing. A held press counts as a failed checkout, so Blocks
// scrolls to the top of the checkout, where this context's notices render.
const getHeldPressNotice = () =>
	select( 'core/notices' )
		.getNotices( WC_CHECKOUT_NOTICE_CONTEXT )
		.find( ( notice ) => notice.id === VALIDATION_ERROR_ID );

const explainHeldPress = ( message ) => {
	if ( getHeldPressNotice()?.content === message ) {
		// The same notice again neither re-renders nor is re-announced.
		speak( message, 'assertive' );
		return;
	}
	dispatch( 'core/notices' ).createErrorNotice( message, {
		id: VALIDATION_ERROR_ID,
		context: WC_CHECKOUT_NOTICE_CONTEXT,
		// It goes away on its own, which shouldn't pull a focused Dismiss
		// button out from under a keyboard user.
		isDismissible: false,
	} );
};

// Once the payment methods should have loaded, say what is likely wrong
// instead of asking the shopper to keep trying.
const getHeldPressMessage = ( isInitialized ) => {
	if ( ! window.Stripe ) {
		return getTimeLeftSincePageLoad( STRIPE_JS_UNAVAILABLE_MS ) > 0
			? getPaymentDetailsLoadingMessage()
			: getStripeJsUnavailableMessage();
	}
	// With Stripe.js there, a payment method that never answered
	// canMakePayment is what keeps Blocks from loading them.
	return isInitialized ||
		getTimeLeftSincePageLoad( PAYMENT_METHODS_STUCK_MS ) > 0
		? getPaymentDetailsLoadingMessage()
		: getPaymentMethodsStuckMessage();
};

/**
 * Stops Place Order from submitting a WooPayments method before its fields mount.
 *
 * Blocks renders no payment method, so none of our Place Order guards, until
 * every express method has answered canMakePayment, which waits for Stripe.js.
 * Even then it keeps the methods behind a skeleton for up to 2 s more. The
 * shopper's remembered method can already be ours by then, and Place Order is
 * enabled, so it would submit without payment details and fail the order. A
 * validation error is the one block Blocks honours before any payment method
 * component exists.
 *
 * @param {string[]} gatewayIds The WooPayments gateway IDs registered with Blocks.
 * @return {Function} Stops the guard and lifts any hold it has in place.
 */
export const guardPlaceOrderUntilPaymentMethodsLoad = ( gatewayIds ) => {
	let isBlocking = false;
	let wasBeforeProcessing = false;

	// Only runs once unsubscribe and stuckTimer below are set. Every step is
	// safe to repeat.
	const stop = () => {
		unsubscribe();
		checksListeners.delete( sync );
		clearTimeout( stuckTimer );
		// After unsubscribing, so releasing can't put the hold back.
		if ( isBlocking ) {
			isBlocking = false;
			release();
		}
	};

	function sync() {
		const payment = select( WC_STORE_PAYMENT );
		const checkout = select( WC_STORE_CHECKOUT );
		const cart = select( WC_STORE_CART );
		if ( ! payment || ! checkout || ! cart ) {
			return;
		}

		// A free order submits without any payment method.
		const { needsPayment } = cart.getCartData();
		const activeMethod = payment.getActivePaymentMethod();
		const isInitialized = payment.paymentMethodsInitialized();
		// The card fields, or SavedTokenHandler for a saved card, register
		// their checks once they mount, behind Blocks' skeleton.
		const areChecksInPlace =
			isInitialized && placeOrderChecks.has( activeMethod );
		const isWaitingForFields =
			needsPayment &&
			gatewayIds.includes( activeMethod ) &&
			! areChecksInPlace;
		const isBeforeProcessing = checkout.isBeforeProcessing();
		const isNewSubmit = isBeforeProcessing && ! wasBeforeProcessing;
		// Blocks checks validation errors a render after the press, so a press
		// held just before the fields mount would otherwise get through before
		// they register their own checks.
		const shouldBlock =
			isWaitingForFields || ( isBlocking && isBeforeProcessing );

		// The effects below call this listener again, so the state goes first.
		const hasBlockingChanged = shouldBlock !== isBlocking;
		isBlocking = shouldBlock;
		wasBeforeProcessing = isBeforeProcessing;

		if ( hasBlockingChanged ) {
			if ( shouldBlock ) {
				hold();
			} else {
				// The notice goes away silently, so a screen reader user told
				// to wait would never hear that they can go on. Not when the
				// shopper moved on to another method or a free cart, nor while
				// the only check refuses the press until Stripe.js loads.
				const isFormReady =
					needsPayment &&
					areChecksInPlace &&
					hasReadyCheck( activeMethod ) &&
					!! getHeldPressNotice();
				release();
				if ( isFormReady ) {
					speak( getPaymentFormLoadedMessage(), 'polite' );
				}
			}
		}
		if ( shouldBlock && isNewSubmit ) {
			explainHeldPress( getHeldPressMessage( isInitialized ) );
		}
		// Once our fields have mounted after the skeleton, switching methods
		// mounts the new method's fields with it, and they bring their own
		// checks. Until then, keep watching: Blocks can still switch the active
		// method to ours while the skeleton shows.
		if (
			isInitialized &&
			placeOrderChecks.has( activeMethod ) &&
			! shouldBlock
		) {
			stop();
		}
	}

	const unsubscribe = subscribe( sync );
	checksListeners.add( sync );

	// Blocks waits on every canMakePayment with no time limit, so if one never
	// answers, Place Order stays on hold. Say so where it can be diagnosed.
	const stuckTimer = setTimeout( () => {
		if ( isBlocking ) {
			// eslint-disable-next-line no-console
			console.warn(
				'WooPayments: Place Order is on hold because WooCommerce has not finished loading the payment methods. ' +
					'A payment method may never have answered canMakePayment.'
			);
		}
	}, getTimeLeftSincePageLoad( PAYMENT_METHODS_STUCK_MS ) );

	// The remembered method is in the store before this runs.
	sync();

	return stop;
};

/**
 * Starts the Place Order guard when the page has the Checkout block.
 *
 * @param {Object} paymentMethodsConfig The UPE payment methods config, keyed by payment method.
 * @return {Function|null} Stops the guard, or null when it didn't start.
 */
export const startPlaceOrderGuardOnCheckoutBlock = ( paymentMethodsConfig ) => {
	if (
		! document.querySelector( '[data-block-name="woocommerce/checkout"]' )
	) {
		return null;
	}

	return guardPlaceOrderUntilPaymentMethodsLoad(
		Object.values( paymentMethodsConfig ).map(
			( { gatewayId } ) => gatewayId
		)
	);
};
