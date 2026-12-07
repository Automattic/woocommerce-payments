/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { getUPEConfig } from 'wcpay/utils/checkout';
import { getAppearance, getFontRulesFromPage } from '../upe-styles';
import {
	getCachedAppearance,
	setCachedAppearance,
	dispatchAppearanceEvent,
	isAppearanceValid,
} from 'wcpay/utils/appearance-cache';
import showErrorCheckout from 'wcpay/checkout/utils/show-error-checkout';
import {
	appendFingerprintInputToForm,
	getFingerprint,
} from 'wcpay/checkout/utils/fingerprint';
import {
	getLinkEmail,
	getPaymentMethodTypes,
	getTerms,
	isLinkEnabled,
} from 'wcpay/checkout/utils/upe';
import { validateElements } from 'wcpay/checkout/utils/validate-elements';
import {
	appendFraudPreventionTokenInputToForm,
	appendPaymentMethodIdToForm,
	appendPaymentMethodErrorDataToForm,
	getSelectedUPEGatewayPaymentMethod,
	getUpeSettings,
	isUsingSavedPaymentMethod,
} from './upe-utils';
import { PAYMENT_METHOD_ERROR } from 'wcpay/checkout/constants';
import { SHORTCODE_BILLING_ADDRESS_FIELDS } from './constants';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import {
	getStripeJsUnavailableMessage,
	isStripeJsWaitError,
	stripeJsSlowLoadMs,
} from 'wcpay/checkout/utils/stripe-js-load';
import { isStripeJsReady } from 'wcpay/checkout/utils/verify-stripe-origin';

// It looks like on file import there are some side effects. Should probably be fixed.
const gatewayUPEComponents = {};
let fingerprint = null;

for ( const paymentMethodType in getUPEConfig( 'paymentMethodsConfig' ) ) {
	gatewayUPEComponents[ paymentMethodType ] = {
		elements: null,
		upeElement: null,
		hasLoadError: false,
	};
}

/**
 * Initializes the appearance of the payment element by computing it from the DOM.
 *
 * @param {string} elementsLocation The location of the UPE elements.
 * @return {Object} The appearance object for the UPE.
 */
function initializeAppearance( elementsLocation ) {
	const version = getUPEConfig( 'stylesCacheVersion' );
	const cached = getCachedAppearance( elementsLocation, version );
	if ( cached ) {
		return cached;
	}

	const appearance = getAppearance( elementsLocation );
	dispatchAppearanceEvent( appearance, elementsLocation );

	// Only cache if extraction produced meaningful rules.
	// Empty results (e.g. non-standard theme markup) should not be cached
	// so the next page load can retry extraction.
	if ( isAppearanceValid( appearance ) ) {
		setCachedAppearance( elementsLocation, version, appearance );
	}

	return appearance;
}

/**
 * Block the UI to indicate processing and avoid duplicate submission.
 *
 * @param {Object} $form The jQuery object for the form.
 */
export async function blockUI( $form ) {
	await $form.addClass( 'processing' ).block( {
		message: null,
		overlayCSS: {
			background: '#fff',
			opacity: 0.6,
		},
	} );
}

/**
 * Unblocks the UI to allow payment processing.
 *
 * @param {Object} $form The jQuery object for the form.
 */
export function unblockUI( $form ) {
	$form.removeClass( 'processing' ).unblock();
}

/**
 * Submits the provided jQuery form and removes the 'processing' class from it.
 *
 * @param {Object} jQueryForm The jQuery object for the form being submitted.
 */
function submitForm( jQueryForm ) {
	jQueryForm.removeClass( 'processing' ).submit();
}

/**
 * Validates the contents of the address fields based on the requirements from BNPL payment methods.
 *
 * FLAG: PAYMENT_METHODS_LIST
 * This is specifically looking for Afterpay and Affirm payment methods - not all BNPL methods.
 *
 * @param {Object} params            The parameters to be sent to `createPaymentMethod`.
 * @param {string} paymentMethodType The type of Stripe payment method to create.
 * @return {boolean} True, if there are missing address fields. False, if the validation passes or is not applicable.
 */
function isMissingRequiredAddressFieldsForBNPL( params, paymentMethodType ) {
	if (
		! [
			PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
			PAYMENT_METHOD_IDS.AFFIRM,
		].includes( paymentMethodType )
	) {
		return false;
	}
	const address = params?.billing_details?.address;

	if ( ! address ) {
		return false;
	}

	const requiredAddressFields =
		paymentMethodType === PAYMENT_METHOD_IDS.AFFIRM
			? [ 'line1', 'state', 'city', 'postal_code', 'country' ] // Line2 is not required.
			: [ 'line1', 'postal_code', 'country' ]; // City and State are not required in Afterpay.

	for ( const field of requiredAddressFields ) {
		if (
			address[ field ] === '' ||
			address[ field ] === null ||
			typeof address[ field ] === 'undefined'
		) {
			return true;
		}
	}

	if (
		paymentMethodType === PAYMENT_METHOD_IDS.AFFIRM &&
		! params.billing_details?.name
	) {
		// Name is required for Affirm.
		return true;
	}

	return false;
}

/**
 * Creates a Stripe payment method by calling the Stripe API's createPaymentMethod with the provided elements
 * and billing details. The billing details are obtained from various form elements on the page.
 *
 * @param {Object} api               The API object used to call the Stripe API's createPaymentMethod method.
 * @param {Object} elements          The Stripe elements object used to create a Stripe payment method.
 * @param {Object} jQueryForm        The jQuery object for the form being submitted.
 * @param {string} paymentMethodType The type of Stripe payment method to create.
 * @return {Promise<Object>} A promise that resolves with the created Stripe payment method.
 */
async function createStripePaymentMethod(
	api,
	elements,
	jQueryForm,
	paymentMethodType
) {
	/* global wcpayCustomerData */
	let params = {};
	if ( window.wcpayCustomerData ) {
		params = {
			billing_details: {
				name: wcpayCustomerData.name || undefined,
				email: wcpayCustomerData.email,
				address: wcpayCustomerData.address || {
					country: wcpayCustomerData.billing_country,
				},
			},
		};
	}

	if ( jQueryForm.attr( 'name' ) === 'checkout' ) {
		params = {
			billing_details: {
				...params.billing_details,
				name:
					`${
						document.querySelector(
							`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.first_name }`
						)?.value || ''
					} ${
						document.querySelector(
							`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.last_name }`
						)?.value || ''
					}`.trim() || undefined,
				email: document.querySelector( '#billing_email' )?.value,
				phone: document.querySelector( '#billing_phone' )?.value,
				address: {
					...params.billing_details?.address,
					city: document.querySelector(
						`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.city }`
					)?.value,
					country: document.querySelector(
						`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.country }`
					)?.value,
					line1: document.querySelector(
						`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.address_1 }`
					)?.value,
					line2: document.querySelector(
						`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.address_2 }`
					)?.value,
					// Trim to avoid Stripe AVS mismatches on leading/trailing whitespace.
					postal_code: document
						.querySelector(
							`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.postcode }`
						)
						?.value?.trim(),
					state: document.querySelector(
						`#${ SHORTCODE_BILLING_ADDRESS_FIELDS.state }`
					)?.value,
				},
			},
		};
	}

	if (
		getUPEConfig( 'isOrderPay' ) &&
		isMissingRequiredAddressFieldsForBNPL( params, paymentMethodType )
	) {
		// These payment methods don't accept an address object with partial information, so we just remove the object entirely.
		delete params.billing_details.address;
	}

	const stripe = await api.getStripeForUPE( paymentMethodType );

	return stripe.createPaymentMethod( { elements, params: params } );
}

/**
 * Creates a Stripe payment element with the specified payment method type and options. The function
 * retrieves the necessary data from the UPE configuration and initializes the appearance. It then creates the
 * Stripe elements and the Stripe payment element, which is attached to the gatewayUPEComponents object afterward.
 *
 * @param {Object} api               The API object used to create the Stripe payment element.
 * @param {string} paymentMethodType The type of Stripe payment method to create.
 * @param {string} elementsLocation  The location of the UPE elements.
 * @return {Object} A promise that resolves with the Stripe payment element: the one another mount loop
 *                  stored while Stripe.js loaded, if any, else a new one.
 */
async function createStripePaymentElement(
	api,
	paymentMethodType,
	elementsLocation
) {
	// Nothing is charged when adding a payment method, so the cart total
	// must not switch the element to payment mode or count towards
	// Stripe's amount limits.
	const amount =
		elementsLocation === 'add_payment_method'
			? 0
			: Number( getUPEConfig( 'cartTotal' ) );
	const paymentMethodTypes = getPaymentMethodTypes( paymentMethodType );
	const appearance = initializeAppearance( elementsLocation );
	document
		.querySelector(
			`.wcpay-upe-element[data-payment-method-type="${ paymentMethodType }"]`
		)
		?.closest( '.wc_payment_method' )
		?.classList.add( `theme--${ appearance.theme || 'stripe' }` );
	const options = {
		mode: amount < 1 ? 'setup' : 'payment',
		currency: getUPEConfig( 'currency' ).toLowerCase(),
		amount: amount,
		paymentMethodCreation: 'manual',
		paymentMethodTypes: paymentMethodTypes,
		appearance,
		fonts: getFontRulesFromPage(),
	};

	const stripe = await api.getStripeForUPE( paymentMethodType );

	// When WooCommerce replaces the payment boxes while Stripe.js loads, the
	// mount loops for the old and new boxes both wait here. Creating a second
	// element would replace the one already mounted in the live box with one
	// that is never mounted, so reuse it.
	const existingElement =
		gatewayUPEComponents[ paymentMethodType ].upeElement;
	if ( existingElement ) {
		return existingElement;
	}

	const elements = stripe.elements( options );
	const upeSettings = getUpeSettings( paymentMethodType );
	const createdStripePaymentElement = elements.create( 'payment', {
		...upeSettings,
		layout: 'tabs',
		wallets: {
			applePay: 'never',
			googlePay: 'never',
			link:
				isLinkEnabled( getUPEConfig( 'paymentMethodsConfig' ) ) &&
				elementsLocation !== 'add_payment_method'
					? 'auto'
					: 'never',
		},
	} );

	gatewayUPEComponents[ paymentMethodType ].elements = elements;
	gatewayUPEComponents[ paymentMethodType ].upeElement =
		createdStripePaymentElement;
	gatewayUPEComponents[ paymentMethodType ].linkEmail =
		upeSettings.defaultValues?.billingDetails?.email;
	return createdStripePaymentElement;
}

/**
 * Appends a hidden input field with the confirmed setup intent ID to the provided form.
 *
 * @param {HTMLElement} $form           The HTML form element to which the input field will be appended.
 * @param {Object}      confirmedIntent The confirmed setup intent object containing the ID to be stored in the input field.
 */
function appendSetupIntentToForm( $form, confirmedIntent ) {
	const input = document.createElement( 'input' );
	input.type = 'hidden';
	input.id = 'wcpay-setup-intent';
	input.name = 'wcpay-setup-intent';
	input.value = confirmedIntent.id;

	$form.append( input );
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
 * Shows or hides the payment method's "save payment method" box.
 *
 * @param {HTMLElement} domElement The payment method's UPE element.
 * @param {boolean}     isVisible  Whether to show the box.
 * @param {HTMLElement} [notice]   Takes focus when the radio can't.
 */
function setSavePaymentMethodVisible( domElement, isVisible, notice ) {
	const savePaymentMethodWrapper = domElement
		.closest( '.payment_box' )
		?.querySelector( '.woocommerce-SavedPaymentMethods-saveNew' );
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
	savePaymentMethodWrapper.style.display = isVisible ? '' : 'none';
}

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

const STRIPE_JS_NOTICE_CLASS = 'wcpay-stripe-js-unavailable';
const STRIPE_JS_STATUS_ID = 'wcpay-stripe-js-status';

/**
 * Returns the visually hidden status region that tells screen readers when
 * the payment form loads after the notice. It is added with the first
 * notice, since screen readers only announce changes to a region that
 * already exists.
 *
 * @return {HTMLElement} The status region.
 */
function getStripeJsStatusRegion() {
	let region = document.getElementById( STRIPE_JS_STATUS_ID );
	if ( ! region ) {
		region = document.createElement( 'div' );
		region.id = STRIPE_JS_STATUS_ID;
		region.setAttribute( 'role', 'status' );
		Object.assign( region.style, {
			position: 'absolute',
			width: '1px',
			height: '1px',
			margin: '-1px',
			overflow: 'hidden',
			clip: 'rect(0 0 0 0)',
			whiteSpace: 'nowrap',
		} );
		document.body.appendChild( region );
	}
	return region;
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
 * @param {Object}      components The method's entry in gatewayUPEComponents.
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
 * After a few seconds without Stripe.js, explains in each payment method's
 * box that hasn't mounted yet why its fields are missing, and stops that
 * method from being submitted until it mounts.
 *
 * @param {HTMLElement[]} domElements The UPE elements waiting to mount.
 * @return {Function} Cancels the notice if everything mounts in time.
 */
export function startStripeJsSlowNotice( domElements ) {
	const timeoutId = setTimeout( () => {
		// Stripe.js is here, so the fields are only slow to mount. The ad
		// blocker notice would mislead, and blocking the method could stop a
		// payment that is about to work.
		if ( isStripeJsReady() ) {
			return;
		}

		for ( const domElement of domElements ) {
			const components =
				gatewayUPEComponents[ domElement.dataset.paymentMethodType ];
			if ( ! needsStripeJsNotice( domElement, components ) ) {
				continue;
			}

			// Announce only the first notice for a method. WooCommerce
			// replaces the payment boxes whenever the order total changes,
			// and repeating the alert each time would interrupt the shopper
			// with news they already have.
			const isFirstNotice = ! components.loadErrorMessage;
			components.loadErrorMessage = getStripeJsUnavailableMessage();
			renderStripeJsSlowNotice( domElement, isFirstNotice );
			getStripeJsStatusRegion();
		}
	}, stripeJsSlowLoadMs );

	return () => clearTimeout( timeoutId );
}

/**
 * Adds the Stripe.js notice. It is filled, linked and given its role before
 * it reaches the page and before focus can move to the radio, so screen
 * readers find it complete.
 *
 * @param {HTMLElement} domElement    The payment method's UPE element.
 * @param {boolean}     [isAnnounced] Whether to announce it as an alert.
 */
function renderStripeJsSlowNotice( domElement, isAnnounced = false ) {
	linkStripeJsNoticeToRadio( domElement, true );
	renderLoadErrorNotice( domElement, ( notice ) => {
		notice.classList.add( STRIPE_JS_NOTICE_CLASS );
		notice.id = getStripeJsNoticeId( domElement );
		notice.textContent = getStripeJsUnavailableMessage();
		if ( isAnnounced ) {
			notice.setAttribute( 'role', 'alert' );
		}
	} );
}

/**
 * Puts the Stripe.js notice back, silently, in boxes still waiting for
 * Stripe.js. Checkout errors clear every `.woocommerce-error` on the page,
 * this one included, and a replaced payment fragment brings back empty
 * boxes, while the method stays blocked.
 */
export function restoreStripeJsSlowNotices() {
	for ( const domElement of document.querySelectorAll(
		'.wcpay-upe-element'
	) ) {
		const components =
			gatewayUPEComponents[ domElement.dataset.paymentMethodType ];
		if (
			! components?.loadErrorMessage ||
			! needsStripeJsNotice( domElement, components )
		) {
			continue;
		}

		renderStripeJsSlowNotice( domElement );
	}
}

function clearStripeJsSlowNotice( domElement ) {
	const components =
		gatewayUPEComponents[ domElement.dataset.paymentMethodType ];
	const wasBlocked = !! components?.loadErrorMessage;
	const notice = domElement.querySelector( `.${ STRIPE_JS_NOTICE_CLASS }` );
	if ( ! wasBlocked && ! notice ) {
		return;
	}

	if ( wasBlocked ) {
		delete components.loadErrorMessage;
		// The notice was announced, so say the method works again.
		getStripeJsStatusRegion().textContent = __(
			'The payment form has loaded.',
			'woocommerce-payments'
		);
	}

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
			domElement
				.closest( '.payment_box' )
				?.querySelector(
					'.woocommerce-SavedPaymentMethods-saveNew input'
				),
		]
			.find( isRendered )
			?.focus();
	}
}

const isRendered = ( element ) => !! element?.getClientRects().length;

/**
 * Mounts the existing Stripe Payment Element to the DOM element.
 * Creates the Stipe Payment Element instance if it doesn't exist and mounts it to the DOM element.
 *
 * @param {Object} api              The API object.
 * @param {string} domElement       The selector of the DOM element of particular payment method to mount the UPE element to.
 * @param {string} elementsLocation Thhe location of the UPE element.
 */
export async function mountStripePaymentElement(
	api,
	domElement,
	elementsLocation
) {
	try {
		if ( ! fingerprint ) {
			const { visitorId } = await getFingerprint();
			fingerprint = visitorId;
		}
	} catch ( error ) {
		showErrorCheckout( error.message );
		return;
	}

	/*
	 * Trigger this event to ensure the tokenization-form.js init
	 * is executed.
	 *
	 * This script handles the radio input interaction when toggling
	 * between the user's saved card / entering new card details.
	 *
	 * Ref: https://github.com/woocommerce/woocommerce/blob/2429498/assets/js/frontend/tokenization-form.js#L109
	 */
	const event = new Event( 'wc-credit-card-form-init' );
	document.body.dispatchEvent( event );

	const paymentMethodType = domElement.dataset.paymentMethodType;
	if ( ! gatewayUPEComponents[ paymentMethodType ] ) {
		return;
	}

	const upeElement =
		gatewayUPEComponents[ paymentMethodType ].upeElement ||
		( await createStripePaymentElement(
			api,
			paymentMethodType,
			elementsLocation
		) );
	// WooCommerce can replace the payment boxes while Stripe.js loads, and
	// the mount loop for the old box can wake after the live box mounted.
	// Mounting the shared element into the removed box would take the
	// fields off the page. Another update that keeps the box can start a
	// second loop on it, which must not mount the element a second time.
	const components = gatewayUPEComponents[ paymentMethodType ];
	if ( ! domElement.isConnected || components.mountedIn === domElement ) {
		return;
	}
	clearStripeJsSlowNotice( domElement );
	upeElement.mount( domElement );
	components.mountedIn = domElement;
	upeElement.on( 'loaderror', ( e ) => {
		// setting the flag to true to prevent the form from being submitted.
		gatewayUPEComponents[ paymentMethodType ].hasLoadError = true;
		renderLoadErrorNotice( domElement, ( notice ) => {
			notice.innerHTML = e.error.message;
		} );
	} );
}

/**
 * Mounts each payment method's element in turn. If Stripe.js hasn't loaded
 * after a few seconds, the boxes still waiting explain why.
 *
 * @param {Object}        api              The API object.
 * @param {HTMLElement[]} domElements      The UPE elements to mount.
 * @param {string}        elementsLocation The location of the UPE elements.
 * @param {Function}      onMounted        Called with each element after its mount
 *                                         attempt, including boxes that were
 *                                         skipped.
 */
export async function mountStripePaymentElements(
	api,
	domElements,
	elementsLocation,
	onMounted = () => {}
) {
	const cancelSlowNotice = startStripeJsSlowNotice( domElements );
	try {
		for ( const domElement of domElements ) {
			await mountStripePaymentElement(
				api,
				domElement,
				elementsLocation
			);
			onMounted( domElement );
		}
	} catch ( error ) {
		// Only a failed wait for a Stripe.js that isn't ready is what the
		// notice explains: the timer keeps running so the boxes still get
		// it, and the loop stops because every remaining method waits on the
		// same Stripe.js. Anything else, such as missing checkout config or
		// a foreign Stripe.js that did load, isn't an ad blocker, so the
		// notice would mislead: the error surfaces as it did before this loop.
		if ( isStripeJsReady() || ! isStripeJsWaitError( error ) ) {
			cancelSlowNotice();
			throw error;
		}
		// The notice tells the shopper; this keeps the cause for whoever
		// debugs the empty box.
		// eslint-disable-next-line no-console
		console.warn(
			'WooPayments: the payment fields could not be mounted because Stripe.js did not load.',
			error
		);
		return;
	}
	cancelSlowNotice();
}

/**
 * Creates and confirms a setup intent using the provided ID, then appends the confirmed setup intent to the given jQuery form.
 *
 * @param {Object} id    Payment method object ID.
 * @param {Object} $form The jQuery object for the form to which the confirmed setup intent will be appended.
 * @param {Object} api   The API object with the setupIntent method to create and confirm the setup intent.
 *
 * @return {Promise} A promise that resolves when the setup intent is confirmed and appended to the form.
 */
export const createAndConfirmSetupIntent = ( { id }, $form, api ) => {
	return api
		.setupIntent( id, fingerprint ?? '' )
		.then( function ( confirmedSetupIntent ) {
			appendSetupIntentToForm( $form, confirmedSetupIntent );
		} );
};

/**
 * Updates the terms parameter in the Payment Element based on the "save payment information" checkbox.
 *
 * @param {Event} event The change event that triggers the function.
 */
export async function renderTerms( event ) {
	const isChecked = event.target.checked;
	const value = isChecked ? 'always' : 'never';
	const paymentMethodType = getSelectedUPEGatewayPaymentMethod();
	if ( ! paymentMethodType ) {
		return;
	}
	const upeElement = gatewayUPEComponents[ paymentMethodType ].upeElement;
	if ( upeElement ) {
		await upeElement.update( {
			terms: getTerms( getUPEConfig( 'paymentMethodsConfig' ), value ),
		} );
	}
}

/**
 * Passes the checkout email to the card Payment Element so Link can recognize returning customers.
 *
 * @param {string} email The email entered at checkout.
 */
export async function updateLinkEmail( email ) {
	const cardComponents = gatewayUPEComponents.card;
	const linkEmail = getLinkEmail( email );
	if (
		! cardComponents?.upeElement ||
		! linkEmail ||
		linkEmail === cardComponents.linkEmail ||
		! isLinkEnabled( getUPEConfig( 'paymentMethodsConfig' ) )
	) {
		return;
	}

	cardComponents.linkEmail = linkEmail;
	await cardComponents.upeElement.update( {
		defaultValues: getUpeSettings( 'card' ).defaultValues,
	} );
}

export const processPaymentIfNotUsingSavedMethod = ( api, $form ) => {
	const paymentMethodType = getSelectedUPEGatewayPaymentMethod();
	if ( ! isUsingSavedPaymentMethod( paymentMethodType ) ) {
		return processPayment( api, $form, paymentMethodType );
	}

	appendFraudPreventionTokenInputToForm( $form );
};

/**
 * Handles the checkout process for the provided jQuery form and Stripe payment method type. The function blocks the
 * form UI to prevent duplicate submission and validates the Stripe elements. It then creates a Stripe payment method
 * object and appends the necessary data to the form for checkout completion. Finally, it submits the form and prevents
 * the default form submission from WC Core.
 *
 * @param {Object} api               The API object used to create the Stripe payment method.
 * @param {Object} jQueryForm        The jQuery object for the form being submitted.
 * @param {string} paymentMethodType The type of Stripe payment method being used.
 * @return {boolean} return false to prevent the default form submission from WC Core.
 */
let hasCheckoutCompleted;
export const processPayment = (
	api,
	$form,
	paymentMethodType,
	additionalActionsHandler = () => Promise.resolve()
) => {
	if ( hasCheckoutCompleted ) {
		hasCheckoutCompleted = false;
		return;
	}

	( async () => {
		try {
			await blockUI( $form );

			const { elements, hasLoadError, loadErrorMessage } =
				gatewayUPEComponents[ paymentMethodType ];

			// hasLoadError is Stripe's loaderror; loadErrorMessage is the
			// notice shown while Stripe.js hasn't loaded.
			if ( hasLoadError || loadErrorMessage ) {
				throw new Error(
					loadErrorMessage ??
						__(
							'Invalid or missing payment details. Please ensure the provided payment method is correctly entered.',
							'woocommerce-payments'
						)
				);
			}

			await validateElements( elements );
			const paymentMethodObject = await createStripePaymentMethod(
				api,
				elements,
				$form,
				paymentMethodType
			);

			// There is no order on the add payment method page, so a submission
			// has nothing to record: show the error without leaving the page.
			if (
				paymentMethodObject.error &&
				$form.attr( 'id' ) === 'add_payment_method'
			) {
				throw paymentMethodObject.error;
			}

			if ( paymentMethodObject.error ) {
				appendPaymentMethodIdToForm( $form, PAYMENT_METHOD_ERROR );
				appendPaymentMethodErrorDataToForm(
					$form,
					paymentMethodObject.error
				);
			} else {
				appendPaymentMethodIdToForm(
					$form,
					paymentMethodObject.paymentMethod.id
				);
			}
			appendFingerprintInputToForm( $form, fingerprint );
			appendFraudPreventionTokenInputToForm( $form );
			await additionalActionsHandler(
				paymentMethodObject.paymentMethod,
				$form,
				api
			);
			hasCheckoutCompleted = true;
			submitForm( $form );
		} catch ( err ) {
			hasCheckoutCompleted = false;
			unblockUI( $form );
			showErrorCheckout( err.message );
		}
	} )();

	// Prevent WC Core default form submission (see woocommerce/assets/js/frontend/checkout.js) from happening.
	return false;
};

/**
 * Used only for testing, resets the hasCheckoutCompleted value.
 *
 * @return {void}
 */
export function __resetHasCheckoutCompleted() {
	hasCheckoutCompleted = false;
}

/**
 * Used only for testing, resets the gatewayUPEComponents internal cache of elements for a given property.
 *
 * @param {string} paymentMethodType The paymentMethodType we want to remove the upeElement from.
 * @return {void}
 */
export function __resetGatewayUPEComponentsElement( paymentMethodType ) {
	if ( gatewayUPEComponents[ paymentMethodType ]?.upeElement ) {
		delete gatewayUPEComponents[ paymentMethodType ].upeElement;
		delete gatewayUPEComponents[ paymentMethodType ].linkEmail;
		delete gatewayUPEComponents[ paymentMethodType ].mountedIn;
	}
	if ( gatewayUPEComponents[ paymentMethodType ] ) {
		gatewayUPEComponents[ paymentMethodType ].hasLoadError = false;
		delete gatewayUPEComponents[ paymentMethodType ].loadErrorMessage;
	}
}

export { isMissingRequiredAddressFieldsForBNPL };
