/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import {
	getPaymentFormLoadedMessage,
	getStripeJsUnavailableMessage,
	getTimeLeftSincePageLoad,
	stripeJsSlowLoadMs,
} from 'wcpay/checkout/utils/stripe-js-load';
import { isStripeJsReady } from 'wcpay/checkout/utils/verify-stripe-origin';

/**
 * The notices in a classic checkout payment method's box when its fields
 * can't show: Stripe's own load error, and the notice shown while Stripe.js
 * hasn't loaded.
 *
 * Functions that need a method's state take its entry in the payment
 * processing module's components registry (or a lookup for it). They read
 * `mountedIn` and own the blocked state: `hasLoadError` for Stripe's load
 * error, `loadErrorMessage` while Stripe.js hasn't loaded.
 * `getBlockedMethodMessage()` is how `processPayment()` reads it.
 */

const STRIPE_JS_NOTICE_CLASS = 'wcpay-stripe-js-unavailable';
// Hides the "save payment method" box through the stylesheet: WooCommerce's
// tokenization form calls jQuery's show() on it after token changes and
// updated_checkout, which would undo an inline display: none.
const SAVE_NEW_HIDDEN_CLASS = 'wcpay-save-new-hidden';

// Whether screen readers heard the notice, or a submit refused because the
// fields hadn't loaded, and haven't yet heard that the payment form loaded.
// Every blocked method recovers when Stripe.js arrives, one mount after
// another, so the recovery is said once for all of them.
let isBlockageAnnounced = false;

const isRendered = ( element ) => !! element?.getClientRects().length;

/**
 * Finds the radio that leads to the method's fields: the "new payment
 * method" radio when saved payment methods are listed, else the method's own.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @return {HTMLInputElement|null} The radio, if the markup has one.
 */
function getMethodRadio( domElement ) {
	const paymentBox = domElement.closest( '.payment_box' );
	return (
		paymentBox?.querySelector(
			'input[name$="-payment-token"][value="new"]'
		) ??
		// Themes can wrap the box, so look from the method's list item.
		(
			paymentBox?.closest( '.wc_payment_method' ) ??
			paymentBox?.parentElement
		)?.querySelector( 'input[name="payment_method"]' ) ??
		null
	);
}

/**
 * Finds the payment method's "save payment method" box.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @return {HTMLElement|null} The box, if the method offers saving.
 */
function getSavePaymentMethodWrapper( domElement ) {
	return (
		domElement
			.closest( '.payment_box' )
			?.querySelector( '.woocommerce-SavedPaymentMethods-saveNew' ) ??
		null
	);
}

/**
 * Shows or hides the payment method's "save payment method" box.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {boolean}     isVisible  Whether to show the box.
 * @param {HTMLElement} [notice]   Takes focus when the radio can't.
 */
function setSavePaymentMethodVisible( domElement, isVisible, notice ) {
	const savePaymentMethodWrapper = getSavePaymentMethodWrapper( domElement );
	if ( ! savePaymentMethodWrapper ) {
		return;
	}

	// The notice can appear on a timer while the shopper is on the
	// checkbox; hiding it would drop their focus to the page body.
	if (
		! isVisible &&
		savePaymentMethodWrapper.contains(
			savePaymentMethodWrapper.ownerDocument.activeElement
		)
	) {
		// WooCommerce hides the radio when it is the only payment method.
		const radio = getMethodRadio( domElement );
		if ( isRendered( radio ) ) {
			radio.focus();
		} else if ( notice ) {
			notice.setAttribute( 'tabindex', '-1' );
			notice.focus();
		}
	}
	// Only the class is touched, so showing it again leaves WooCommerce's own
	// hiding (e.g. while a saved card is selected) in place.
	savePaymentMethodWrapper.classList.toggle(
		SAVE_NEW_HIDDEN_CLASS,
		! isVisible
	);
}

/**
 * Adds an error box in place of a payment method's fields, so the WC error
 * styling can take the full width, and hides its "save payment method" box.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {Function}    [prepare]  Fills the box before it reaches the page.
 * @return {HTMLElement} The error box.
 */
function renderLoadErrorNotice( domElement, prepare ) {
	domElement.style.padding = '0';
	const messageWrapper = document.createElement( 'div' );
	messageWrapper.classList.add( 'woocommerce-error' );
	messageWrapper.style.margin = '0';
	prepare?.( messageWrapper );
	domElement.appendChild( messageWrapper );
	setSavePaymentMethodVisible( domElement, false, messageWrapper );
	return messageWrapper;
}

/**
 * Shows Stripe's own load error in the method's box and blocks the method.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {Object}      components The method's components entry.
 * @param {string}      message    Stripe's error message.
 */
export function showStripeLoadError( domElement, components, message ) {
	components.hasLoadError = true;
	renderLoadErrorNotice( domElement, ( notice ) => {
		notice.innerHTML = message;
	} );
}

/**
 * Why a submit of the method must be refused, if it must.
 *
 * @param {Object} components The method's components entry.
 * @return {string|null} The refusal's copy, or null when the method works.
 */
export function getBlockedMethodMessage( components ) {
	if ( components.loadErrorMessage ) {
		return components.loadErrorMessage;
	}
	return components.hasLoadError
		? __(
				'Invalid or missing payment details. Please ensure the provided payment method is correctly entered.',
				'woocommerce-payments'
			)
		: null;
}

/**
 * Has the next mount tell screen readers that the payment form loaded: a
 * submit was refused, and the shopper told to wait, because it hadn't.
 */
export function announceWhenFieldsLoad() {
	isBlockageAnnounced = true;
}

const getStripeJsNoticeId = ( domElement ) =>
	`${ STRIPE_JS_NOTICE_CLASS }-${ domElement.dataset.paymentMethodType }`;

/**
 * Points the radio that leads to the method's fields at the notice, so
 * screen readers convey it when the shopper reaches the method. A notice
 * added while its box is hidden is never announced on its own.
 *
 * With saved payment methods listed, that is the "new payment method"
 * radio: a selected saved method hides the fields and still works, so the
 * method's own radio must not call it unavailable.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {boolean}     isLinked   Whether to add or remove the reference.
 */
function linkStripeJsNoticeToRadio( domElement, isLinked ) {
	const radio = getMethodRadio( domElement );
	if ( ! radio ) {
		return;
	}

	const noticeId = getStripeJsNoticeId( domElement );
	const ids = ( radio.getAttribute( 'aria-describedby' ) || '' )
		.split( /\s+/ )
		.filter( ( id ) => id && id !== noticeId );
	if ( isLinked ) {
		ids.push( noticeId );
	}

	if ( ids.length ) {
		radio.setAttribute( 'aria-describedby', ids.join( ' ' ) );
	} else {
		radio.removeAttribute( 'aria-describedby' );
	}
}

/**
 * Whether a box is still waiting for Stripe.js and doesn't show the notice
 * yet. A box WooCommerce has since replaced is skipped: a notice there would
 * use up the one announcement where nobody can hear it.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {Object}      components The method's components entry.
 * @return {boolean} Whether the box should get the notice.
 */
function needsStripeJsNotice( domElement, components ) {
	return (
		!! components &&
		domElement.isConnected &&
		components.mountedIn !== domElement &&
		! domElement.querySelector( `.${ STRIPE_JS_NOTICE_CLASS }` )
	);
}

/**
 * Adds the Stripe.js notice. It is filled and linked before it reaches the
 * page and before focus can move to the radio, so screen readers find it
 * complete. It has no live role: some screen readers repeat an alert each
 * time WooCommerce slides its box open, so it is announced with speak().
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 */
function renderStripeJsSlowNotice( domElement ) {
	linkStripeJsNoticeToRadio( domElement, true );
	renderLoadErrorNotice( domElement, ( notice ) => {
		notice.classList.add( STRIPE_JS_NOTICE_CLASS );
		notice.id = getStripeJsNoticeId( domElement );
		notice.textContent = getStripeJsUnavailableMessage();
	} );
}

/**
 * After a few seconds without Stripe.js, explains in each payment method's
 * box that hasn't mounted yet why its fields are missing, and stops that
 * method from being submitted until it mounts. An async Stripe.js that may
 * still be downloading gets until the page's load, within a limit.
 *
 * @param {HTMLElement[]} domElements   The UPE elements waiting to mount.
 * @param {Function}      getComponents Returns a UPE element's components entry.
 * @return {Function} Cancels the notice if everything mounts in time.
 */
export function startStripeJsSlowNotice( domElements, getComponents ) {
	const showNotice = () => {
		// Stripe.js is here, so the fields are only slow to mount. The ad
		// blocker notice would mislead, and blocking the method could stop a
		// payment that is about to work.
		if ( isStripeJsReady() ) {
			return;
		}

		let shouldAnnounce = false;
		for ( const domElement of domElements ) {
			const components = getComponents( domElement );
			if ( ! needsStripeJsNotice( domElement, components ) ) {
				continue;
			}

			// Announce only a method's first notice, and only in a box the
			// shopper can see. WooCommerce replaces the payment boxes
			// whenever the order total changes, and repeating the news each
			// time would interrupt the shopper. A hidden box's notice reaches
			// them through the radio once they pick the method.
			if ( ! components.loadErrorMessage && isRendered( domElement ) ) {
				shouldAnnounce = true;
			}
			components.loadErrorMessage = getStripeJsUnavailableMessage();
			renderStripeJsSlowNotice( domElement );
		}

		if ( shouldAnnounce ) {
			isBlockageAnnounced = true;
			speak( getStripeJsUnavailableMessage(), 'assertive' );
		}
	};
	let timeoutId = setTimeout( () => {
		// An async Stripe.js that is still downloading holds back the window's
		// load event, so until then it is late, not blocked. A slow image or
		// third-party script holds it back too, so don't wait for it forever.
		if (
			document.querySelector( 'script#stripe-js' )?.async &&
			document.readyState !== 'complete'
		) {
			window.addEventListener( 'load', showNotice, { once: true } );
			timeoutId = setTimeout(
				showNotice,
				getTimeLeftSincePageLoad( stripeJsSlowLoadMs * 2 )
			);
			return;
		}
		showNotice();
	}, stripeJsSlowLoadMs );

	return () => {
		clearTimeout( timeoutId );
		window.removeEventListener( 'load', showNotice );
	};
}

/**
 * Puts the Stripe.js notice back, silently, in boxes still waiting for
 * Stripe.js. Checkout errors clear every `.woocommerce-error` on the page,
 * this one included, and a replaced payment fragment brings back empty
 * boxes, while the method stays blocked.
 *
 * @param {Function} getComponents Returns a UPE element's components entry.
 */
export function restoreStripeJsSlowNotices( getComponents ) {
	for ( const domElement of document.querySelectorAll(
		'.wcpay-upe-element'
	) ) {
		const components = getComponents( domElement );
		if (
			! components?.loadErrorMessage ||
			! needsStripeJsNotice( domElement, components )
		) {
			continue;
		}

		renderStripeJsSlowNotice( domElement );
	}
}

/**
 * Removes the Stripe.js notice when the fields mount, unblocks the method
 * and resets the box.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {Object}      components The method's components entry.
 */
export function clearStripeJsSlowNotice( domElement, components ) {
	// Only follow up what screen readers heard: the notice or a refused submit.
	if ( isBlockageAnnounced ) {
		isBlockageAnnounced = false;
		speak( getPaymentFormLoadedMessage(), 'polite' );
	}

	const wasBlocked = !! components.loadErrorMessage;
	const notice = domElement.querySelector( `.${ STRIPE_JS_NOTICE_CLASS }` );
	if ( ! wasBlocked && ! notice ) {
		return;
	}

	delete components.loadErrorMessage;

	// The box is reset whenever it was blocked or still shows the notice.
	// WooCommerce's coupon and update_order_review handlers remove every
	// .woocommerce-error but leave the box's styling behind.
	const noticeHadFocus = !! notice?.contains(
		notice.ownerDocument.activeElement
	);
	notice?.remove();
	domElement.style.padding = '';
	setSavePaymentMethodVisible( domElement, true );
	linkStripeJsNoticeToRadio( domElement, false );

	// The notice takes focus when the radio is hidden; removing it would
	// drop that focus to the page body.
	if ( noticeHadFocus ) {
		[
			getMethodRadio( domElement ),
			getSavePaymentMethodWrapper( domElement )?.querySelector( 'input' ),
		]
			.find( isRendered )
			?.focus();
	}
}
