/**
 * External dependencies
 */
import { useEffect, useRef, useState } from '@wordpress/element';
import { usePrevious } from '@wordpress/compose';
import { speak } from '@wordpress/a11y';
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import confirmCardPayment from './confirm-card-payment.js';
import { usePlaceOrderCheck } from './use-place-order-check';
import {
	getPaymentFormLoadedMessage,
	getStripeJsWaitMessage,
	getTimeLeftSincePageLoad,
	stripeJsSlowLoadMs,
} from '../utils/stripe-js-load';
import {
	WC_PAYMENT_ERROR_NOTICE_ID,
	WC_PAYMENTS_NOTICE_CONTEXT,
} from '../constants';
import {
	getFingerprint,
	FINGERPRINT_GENERIC_ERROR,
} from '../utils/fingerprint.js';

export const usePaymentCompleteHandler = (
	api,
	onCheckoutSuccess,
	emitResponse,
	shouldSavePayment
) => {
	// Once the server has completed payment processing, confirm the intent of necessary.
	useEffect(
		() =>
			onCheckoutSuccess( ( { processingResponse: { paymentDetails } } ) =>
				confirmCardPayment(
					api,
					paymentDetails,
					emitResponse,
					shouldSavePayment
				)
			),
		// not sure if we need to disable this, but kept it as-is to ensure nothing breaks. Please consider passing all the deps.
		// eslint-disable-next-line react-hooks/exhaustive-deps
		[ api, shouldSavePayment ]
	);
};

/**
 * Handles onCheckoutFail event emitter which fires after Blocks checkout processor responds with error.
 *
 * Displays the error message returned from checkout processor in the noticeContexts.PAYMENTS area.
 * Without a non-blank string error message, Blocks keeps its default checkout error notice.
 *
 * @param {Function} onCheckoutFail The onCheckoutFail event emitter.
 * @param {Object}   emitResponse   Various helpers for usage with observer.
 */
export const usePaymentFailHandler = ( onCheckoutFail, emitResponse ) => {
	useEffect(
		() =>
			onCheckoutFail( ( { processingResponse } ) => {
				const errorMessage =
					processingResponse?.paymentDetails?.errorMessage;

				if (
					typeof errorMessage !== 'string' ||
					! errorMessage.trim()
				) {
					return true;
				}

				return {
					type: 'failure',
					message: errorMessage,
					messageContext: emitResponse.noticeContexts.PAYMENTS,
				};
			} ),
		[ onCheckoutFail, emitResponse?.noticeContexts?.PAYMENTS ]
	);
};

export const useFingerprint = () => {
	const [ fingerprint, setFingerprint ] = useState( '' );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		( async () => {
			try {
				const { visitorId } = await getFingerprint();
				setFingerprint( visitorId );
			} catch ( err ) {
				setError(
					err.message ? err.message : FINGERPRINT_GENERIC_ERROR
				);
			}
		} )();
	}, [] );

	return [ fingerprint, error ];
};

/**
 * Whether Stripe has been missing for longer than checkout should wait before
 * telling the shopper. Turns false again as soon as Stripe arrives.
 *
 * The wait counts from page load: Blocks lists no payment method until the
 * express checks finish, which can itself take the whole wait.
 *
 * @param {Object|null} stripe The Stripe instance, or null while it loads.
 * @return {boolean} True once Stripe has been missing for too long.
 */
export const useIsStripeJsSlow = ( stripe ) => {
	const [ hasWaitedTooLong, setHasWaitedTooLong ] = useState( false );
	const isMissing = ! stripe;

	useEffect( () => {
		if ( ! isMissing ) {
			return;
		}

		const timeoutId = setTimeout(
			() => setHasWaitedTooLong( true ),
			getTimeLeftSincePageLoad( stripeJsSlowLoadMs )
		);
		return () => clearTimeout( timeoutId );
	}, [ isMissing ] );

	return isMissing && hasWaitedTooLong;
};

/**
 * Covers a WooPayments method whose card fields wait on Stripe.js.
 *
 * Until Stripe loads, Place Order is refused for the active method: the
 * PaymentProcessor only mounts once Stripe has loaded, so nothing else stops
 * it submitting without payment details. Once Stripe arrives, the payment
 * error a refused press left is cleared, and if the unavailable notice had
 * shown, screen reader users hear that the form loaded.
 *
 * @param {Object|null} stripe                 The Stripe instance, or null while it loads.
 * @param {Object}      options
 * @param {string}      options.gatewayId      The method's gateway ID.
 * @param {boolean}     options.isActive       Whether this method is the active one.
 * @param {Function}    options.onPaymentSetup Blocks' payment setup observer registration.
 * @return {boolean} True once Stripe has been missing for too long.
 */
export const useStripeJsLoadGuard = (
	stripe,
	{ gatewayId, isActive, onPaymentSetup }
) => {
	const isStripeJsSlow = useIsStripeJsSlow( stripe );
	const wasStripeJsSlow = usePrevious( isStripeJsSlow );
	const isStripeMissing = ! stripe;
	const markRefusalRegistered = usePlaceOrderCheck( gatewayId, {
		isEnabled: isStripeMissing,
		waitsForStripeJs: true,
	} );

	// The unavailable notice is announced when it appears. Without this, a
	// screen reader user isn't told the fields came back after a late load.
	useEffect( () => {
		if ( wasStripeJsSlow && ! isStripeJsSlow ) {
			speak( getPaymentFormLoadedMessage(), 'polite' );
		}
	}, [ wasStripeJsSlow, isStripeJsSlow ] );

	// A press refused below leaves Blocks' payment error up, and Blocks only
	// clears it on the next submit. Only clear our own refusal: another error,
	// such as a decline, stays. Blocks gives whichever observer refuses first
	// the same notice ID, so match the exact message we returned. The
	// PaymentProcessor, the other source of the "still loading" copy, only
	// mounts once Stripe has loaded, so it can't have refused in the meantime.
	const refusedMessageRef = useRef( null );
	useEffect( () => {
		const refusedMessage = refusedMessageRef.current;
		if ( isStripeMissing || ! refusedMessage ) {
			return;
		}
		refusedMessageRef.current = null;

		const isOurRefusalShown = select( 'core/notices' )
			.getNotices( WC_PAYMENTS_NOTICE_CONTEXT )
			.some(
				( notice ) =>
					notice.id === WC_PAYMENT_ERROR_NOTICE_ID &&
					notice.content === refusedMessage
			);
		if ( isOurRefusalShown ) {
			dispatch( 'core/notices' ).removeNotice(
				WC_PAYMENT_ERROR_NOTICE_ID,
				WC_PAYMENTS_NOTICE_CONTEXT
			);
		}
	}, [ isStripeMissing ] );

	useEffect( () => {
		if ( ! isStripeMissing ) {
			return;
		}

		const removeRefusal = onPaymentSetup( () => {
			if ( ! isActive ) {
				return;
			}

			const message = getStripeJsWaitMessage( isStripeJsSlow );
			refusedMessageRef.current = message;
			return { type: 'error', message };
		} );
		// Only once the refusal above is in place can the Place Order guard
		// let go.
		markRefusalRegistered();
		return removeRefusal;
	}, [
		isStripeMissing,
		onPaymentSetup,
		isActive,
		isStripeJsSlow,
		markRefusalRegistered,
	] );

	return isStripeJsSlow;
};
