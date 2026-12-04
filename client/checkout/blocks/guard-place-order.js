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
	getStripeJsUnavailableMessage,
	stripeJsSlowLoadMs,
} from 'wcpay/checkout/utils/stripe-js-load';
import { WC_STORE_CART } from 'wcpay/checkout/constants';

const VALIDATION_ERROR_ID = 'wcpay-payment-methods-loading';
// From page load. The express checks give up on Stripe.js after
// stripeJsSlowLoadMs, so the payment methods should have loaded well before.
const PAYMENT_METHODS_STUCK_MS = stripeJsSlowLoadMs * 2;
// A held press counts as a failed checkout, so Blocks scrolls to the top of
// the checkout, which is where this context's notices render.
const NOTICE_CONTEXT = 'wc/checkout';

const hold = () =>
	dispatch( 'wc/store/validation' ).setValidationErrors( {
		[ VALIDATION_ERROR_ID ]: {
			message: getPaymentDetailsLoadingMessage(),
			hidden: true,
		},
	} );

const release = () => {
	dispatch( 'wc/store/validation' ).clearValidationError(
		VALIDATION_ERROR_ID
	);
	// Blocks only clears checkout notices on a submit that gets through, so
	// the notice would outlive the wait.
	dispatch( 'core/notices' ).removeNotice(
		VALIDATION_ERROR_ID,
		NOTICE_CONTEXT
	);
};

// Blocks shows nothing for a validation error with no field, so say why
// Place Order did nothing.
const explainHeldPress = ( message ) => {
	const isSameNoticeShown = select( 'core/notices' )
		.getNotices( NOTICE_CONTEXT )
		.some(
			( notice ) =>
				notice.id === VALIDATION_ERROR_ID && notice.content === message
		);
	if ( isSameNoticeShown ) {
		// The same notice again neither re-renders nor is re-announced.
		speak( message, 'assertive' );
		return;
	}
	dispatch( 'core/notices' ).createErrorNotice( message, {
		id: VALIDATION_ERROR_ID,
		context: NOTICE_CONTEXT,
		// It goes away on its own, which shouldn't pull a focused Dismiss
		// button out from under a keyboard user.
		isDismissible: false,
	} );
};

// After the wait, a missing Stripe.js is the likely reason.
const getHeldPressMessage = ( hasWaitedTooLong ) =>
	hasWaitedTooLong && ! window.Stripe
		? getStripeJsUnavailableMessage()
		: getPaymentDetailsLoadingMessage();

/**
 * Stops Place Order from submitting a WooPayments method before its fields mount.
 *
 * Blocks renders no payment method, so none of our Place Order guards, until
 * every express method has answered canMakePayment, which waits for Stripe.js.
 * The shopper's remembered method can already be ours by then, and Place Order
 * is enabled, so it would submit without payment details and fail the order.
 * A validation error is the one block Blocks honours before any payment method
 * component exists.
 *
 * @param {string[]} gatewayIds The WooPayments gateway IDs registered with Blocks.
 * @return {Function} Stops the guard and lifts any hold it has in place.
 */
export const guardPlaceOrderUntilPaymentMethodsLoad = ( gatewayIds ) => {
	let isBlocking = false;
	let wasBeforeProcessing = false;
	let hasWaitedTooLong = false;
	let isStopped = false;

	// Only runs once unsubscribe and stuckTimer below are set.
	const stop = () => {
		if ( isStopped ) {
			return;
		}
		isStopped = true;
		unsubscribe();
		clearTimeout( stuckTimer );
		// After unsubscribing, so releasing can't put the hold back.
		if ( isBlocking ) {
			isBlocking = false;
			release();
		}
	};

	const sync = () => {
		const payment = select( 'wc/store/payment' );
		const checkout = select( 'wc/store/checkout' );
		if ( ! payment || ! checkout ) {
			return;
		}

		// A free order submits without any payment method.
		const needsPayment =
			select( WC_STORE_CART )?.getCartData?.().needsPayment ?? true;
		const isLoading =
			needsPayment &&
			! payment.paymentMethodsInitialized() &&
			gatewayIds.includes( payment.getActivePaymentMethod() );
		const isBeforeProcessing = checkout.isBeforeProcessing();
		const isNewSubmit = isBeforeProcessing && ! wasBeforeProcessing;
		// Blocks checks validation errors a render after the press, so a press
		// held just before the payment methods load would otherwise get through
		// before our payment fields mount.
		const shouldBlock = isLoading || ( isBlocking && isBeforeProcessing );

		// The effects below call this listener again, so the state goes first.
		const hasBlockingChanged = shouldBlock !== isBlocking;
		isBlocking = shouldBlock;
		wasBeforeProcessing = isBeforeProcessing;

		if ( hasBlockingChanged ) {
			if ( shouldBlock ) {
				hold();
			} else {
				release();
			}
		}
		if ( shouldBlock && isNewSubmit ) {
			explainHeldPress( getHeldPressMessage( hasWaitedTooLong ) );
		}
		// Blocks never marks the payment methods as loading again.
		if ( payment.paymentMethodsInitialized() && ! shouldBlock ) {
			stop();
		}
	};

	const unsubscribe = subscribe( sync );

	// Blocks waits on every canMakePayment with no time limit, so if one never
	// answers, Place Order stays on hold. Say so where it can be diagnosed.
	const stuckTimer = setTimeout(
		() => {
			hasWaitedTooLong = true;
			if ( isBlocking ) {
				// eslint-disable-next-line no-console
				console.warn(
					'WooPayments: Place Order is on hold because WooCommerce has not finished loading the payment methods. ' +
						'A payment method may never have answered canMakePayment.'
				);
			}
		},
		Math.max( 0, PAYMENT_METHODS_STUCK_MS - performance.now() )
	);

	// The remembered method is in the store before this runs.
	sync();

	return stop;
};
