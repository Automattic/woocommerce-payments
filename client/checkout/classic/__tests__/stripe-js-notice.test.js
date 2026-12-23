/**
 * External dependencies
 */
import $ from 'jquery';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { getFingerprint } from 'wcpay/checkout/utils/fingerprint';
import showErrorCheckout from 'wcpay/checkout/utils/show-error-checkout';
import {
	appendFraudPreventionTokenInputToForm,
	getSelectedUPEGatewayPaymentMethod,
	isUsingSavedPaymentMethod,
} from '../upe-utils';
import { stripeJsSlowLoadMs } from 'wcpay/checkout/utils/stripe-js-load';

// The notice module is driven through payment processing, which owns the
// payment methods' state and calls it on mount, submit and checkout events.

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '../../upe-styles' );
jest.mock( 'wcpay/utils/appearance-cache' );

jest.mock( '../upe-utils', () => ( {
	...jest.createMockFromModule( '../upe-utils' ),
	getUpeSettings: jest.fn( () => ( {} ) ),
} ) );

jest.mock( 'wcpay/checkout/utils/upe' );

jest.mock( 'wcpay/utils/checkout', () => ( {
	getUPEConfig: jest.fn( ( argument ) => {
		if ( argument === 'paymentMethodsConfig' ) {
			return {
				card: {
					label: 'Card',
					forceNetworkSavedCards: true,
				},
				giropay: {
					label: 'Giropay',
					forceNetworkSavedCards: false,
				},
				ideal: {
					label: 'iDEAL | Wero',
					forceNetworkSavedCards: false,
				},
				sepa: {
					label: 'SEPA',
					forceNetworkSavedCards: false,
				},
			};
		}

		if ( argument === 'currency' ) {
			return 'eur';
		}
	} ),
	getConfig: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/fingerprint', () => ( {
	getFingerprint: jest.fn(),
	appendFingerprintInputToForm: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/show-error-checkout', () => jest.fn() );

const mockUpdateFunction = jest.fn( () => Promise.resolve() );

const mockMountFunction = jest.fn();

let eventHandlersFromElementsCreate = {};
const mockCreateFunction = jest.fn( () => ( {
	mount: mockMountFunction,
	update: mockUpdateFunction,
	on: ( event, handler ) => {
		if ( ! eventHandlersFromElementsCreate[ event ] ) {
			eventHandlersFromElementsCreate[ event ] = [];
		}
		eventHandlersFromElementsCreate[ event ].push( handler );
	},
} ) );

const mockSubmit = jest.fn( () => ( {
	then: jest.fn(),
} ) );

const mockElements = jest.fn( () => ( {
	create: mockCreateFunction,
	submit: mockSubmit,
} ) );

const mockCreatePaymentMethod = jest.fn().mockResolvedValue( {
	paymentMethod: {
		id: 'paymentMethodId',
	},
} );

const apiMock = {
	getStripeForUPE: jest.fn( () =>
		Promise.resolve( {
			elements: mockElements,
			createPaymentMethod: mockCreatePaymentMethod,
		} )
	),
	setupIntent: jest.fn().mockResolvedValue( {} ),
};

describe( 'Stripe.js slow to load', () => {
	// The notice copy is a placeholder pending review, so these tests check
	// where the notice shows and that submits carry it, not its wording.
	const checkoutForm = {
		submit: jest.fn(),
		addClass: jest.fn( () => ( { block: jest.fn() } ) ),
		removeClass: jest.fn( () => ( {
			unblock: jest.fn(),
			submit: checkoutForm.submit,
		} ) ),
		attr: jest.fn().mockReturnValue( 'checkout' ),
	};
	let mountStripePaymentElement;
	let mountStripePaymentElements;
	let processPayment;
	let processPaymentIfNotUsingSavedMethod;
	let restoreStripeJsSlowNotices;
	let startStripeJsSlowNotice;
	let markStripeJsWaitError;
	let cardElement;
	let idealElement;

	const createUpeElement = ( paymentMethodType ) => {
		const element = document.createElement( 'div' );
		element.classList.add( 'wcpay-upe-element' );
		element.dataset.paymentMethodType = paymentMethodType;
		// jsdom lays nothing out, so mark the box as shown.
		element.getClientRects = () => [ {} ];
		document.body.appendChild( element );
		return element;
	};

	const getNotice = ( element ) =>
		element.querySelector( '.wcpay-stripe-js-unavailable' );

	// Starts the slow-load timer for the boxes and lets it fire.
	const showSlowNotice = ( ...elements ) => {
		startStripeJsSlowNotice( elements );
		jest.advanceTimersByTime( stripeJsSlowLoadMs );
	};

	// WooCommerce replaces the payment fragment when the order total
	// changes. Returns the removed card box.
	const replaceCardBox = () => {
		const replacedElement = cardElement;
		replacedElement.remove();
		cardElement = createUpeElement( 'card' );
		return replacedElement;
	};

	const removeAllErrorNotices = () =>
		document
			.querySelectorAll( '.woocommerce-error' )
			.forEach( ( notice ) => notice.remove() );

	// The markup WooCommerce renders around the card method: its radio, then
	// its box with the fields and the "save payment method" checkbox.
	// Returns the card's UPE element.
	let listItem;
	const createCardListItem = () => {
		listItem = document.createElement( 'li' );
		listItem.innerHTML = `
			<input type="radio" name="payment_method" aria-describedby="wcpay-test-description" />
			<div class="payment_box">
				<div class="wcpay-upe-element" data-payment-method-type="card"></div>
				<p class="woocommerce-SavedPaymentMethods-saveNew"></p>
			</div>`;
		document.body.appendChild( listItem );
		return listItem.querySelector( '.wcpay-upe-element' );
	};

	// Stripe.js as getStripe() sees it once it's ready: `window.Stripe`
	// defined and the Stripe.js tag carrying its `src`.
	const loadStripeJs = ( { withSrc = true } = {} ) => {
		window.Stripe = jest.fn();
		const tag = document.createElement( 'script' );
		tag.id = 'stripe-js';
		if ( withSrc ) {
			tag.setAttribute( 'src', 'https://js.stripe.com/v3/' );
		}
		document.head.appendChild( tag );
	};

	beforeEach( () => {
		jest.useFakeTimers();
		jest.isolateModules( () => {
			( {
				mountStripePaymentElement,
				mountStripePaymentElements,
				processPayment,
				processPaymentIfNotUsingSavedMethod,
				restoreStripeJsSlowNotices,
				startStripeJsSlowNotice,
			} = jest.requireActual( '../payment-processing' ) );
			( { markStripeJsWaitError } = jest.requireActual(
				'wcpay/checkout/utils/stripe-js-load'
			) );
		} );
		eventHandlersFromElementsCreate = {};
		getFingerprint.mockImplementation( () => 'fingerprint' );
		cardElement = createUpeElement( 'card' );
		idealElement = createUpeElement( 'ideal' );
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.Stripe;
		delete window.wcpayStripeJsOriginCheckDisabled;
		document.querySelector( 'script#stripe-js' )?.remove();
		cardElement.remove();
		idealElement.remove();
		listItem?.remove();
		listItem = undefined;
		jest.clearAllMocks();
	} );

	test( 'shows the notice on every unmounted method after 5 s', () => {
		startStripeJsSlowNotice( [ cardElement, idealElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		expect( getNotice( idealElement ) ).not.toBeEmptyDOMElement();
	} );

	test( 'skips a method whose fields already mounted', async () => {
		await mountStripePaymentElement( apiMock, cardElement );
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	test( 'shows no notice when Stripe.js has loaded but mounting is slow', async () => {
		loadStripeJs();
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );
		const noticeBeforeMount = getNotice( cardElement );
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( noticeBeforeMount ).toBeNull();
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
	} );

	test( 'shows no notice without a Stripe.js tag when the origin check is off', () => {
		// The wcpay_enforce_stripe_js_origin filter lets getStripe() go on
		// without the tag, so the method isn't blocked either.
		window.Stripe = jest.fn();
		window.wcpayStripeJsOriginCheckDisabled = true;
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	test( 'shows the notice while the Stripe.js tag waits for its src', () => {
		// Another tag defined window.Stripe, but getStripe() keeps waiting
		// until a script optimizer restores the Stripe.js src.
		loadStripeJs( { withSrc: false } );
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
	} );

	test( 'overlapping timers show a single notice per method', () => {
		startStripeJsSlowNotice( [ cardElement ] );
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect(
			cardElement.querySelectorAll( '.wcpay-stripe-js-unavailable' )
		).toHaveLength( 1 );
	} );

	test( 'cancelling before 5 s prevents the notice', () => {
		const cancel = startStripeJsSlowNotice( [ cardElement ] );

		cancel();
		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	describe( 'while an async Stripe.js is still downloading', () => {
		let readyState;

		// The download holds back the window's load event.
		beforeEach( () => {
			const tag = document.createElement( 'script' );
			tag.id = 'stripe-js';
			tag.async = true;
			tag.setAttribute( 'src', 'https://js.stripe.com/v3/' );
			document.head.appendChild( tag );
			readyState = jest
				.spyOn( document, 'readyState', 'get' )
				.mockReturnValue( 'loading' );
		} );

		afterEach( () => {
			readyState.mockRestore();
		} );

		const finishPageLoad = () => {
			readyState.mockReturnValue( 'complete' );
			window.dispatchEvent( new Event( 'load' ) );
		};

		test( 'waits for the page to load before showing the notice', async () => {
			startStripeJsSlowNotice( [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );
			jest.useRealTimers();
			await processPayment( apiMock, checkoutForm, 'card' );
			await new Promise( ( resolve ) => setImmediate( resolve ) );

			expect( getNotice( cardElement ) ).toBeNull();
			expect( speak ).not.toHaveBeenCalled();
			expect( showErrorCheckout ).toHaveBeenCalledWith(
				'The payment details are still loading. Please try again in a moment.'
			);

			finishPageLoad();

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
			expect( speak ).toHaveBeenCalledWith(
				getNotice( cardElement ).textContent,
				'assertive'
			);
		} );

		test( 'shows no notice when Stripe.js arrives before the page loads', () => {
			startStripeJsSlowNotice( [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			window.Stripe = jest.fn();
			finishPageLoad();

			expect( getNotice( cardElement ) ).toBeNull();
		} );

		test( 'shows the notice 10 s after page load when the page is still loading', () => {
			// Starting late tells the cap apart from a second 5 s wait.
			jest.advanceTimersByTime( 2000 );
			startStripeJsSlowNotice( [ cardElement ] );

			jest.advanceTimersByTime( 7999 );
			expect( getNotice( cardElement ) ).toBeNull();

			jest.advanceTimersByTime( 1 );
			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		} );

		test( 'cancelling while waiting for the page to load prevents the notice', () => {
			const cancel = startStripeJsSlowNotice( [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			cancel();
			jest.advanceTimersByTime( stripeJsSlowLoadMs );
			finishPageLoad();

			expect( getNotice( cardElement ) ).toBeNull();
		} );

		test( 'shows the notice after 5 s when the tag is blocking', () => {
			document.querySelector( 'script#stripe-js' ).async = false;

			showSlowNotice( cardElement );

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		} );

		test( 'shows the notice after 5 s when the page has already loaded', () => {
			finishPageLoad();

			showSlowNotice( cardElement );

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		} );
	} );

	test( 'clears the notice when the element mounts late', async () => {
		showSlowNotice( cardElement );

		await mountStripePaymentElement( apiMock, cardElement );

		expect(
			cardElement.querySelector( '.wcpay-stripe-js-unavailable' )
		).toBeNull();
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
	} );

	test( 'submitting the method while the notice shows explains why', async () => {
		showSlowNotice( cardElement );
		const noticeText = getNotice( cardElement ).textContent;
		jest.useRealTimers();

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith( noticeText );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	test( 'a saved card still pays while the notice blocks the method', async () => {
		showSlowNotice( cardElement );
		getSelectedUPEGatewayPaymentMethod.mockReturnValueOnce( 'card' );
		isUsingSavedPaymentMethod.mockReturnValueOnce( true );
		jest.useRealTimers();

		const result = processPaymentIfNotUsingSavedMethod(
			apiMock,
			checkoutForm
		);
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		// Returning nothing lets WooCommerce submit the form.
		expect( result ).toBeUndefined();
		expect( showErrorCheckout ).not.toHaveBeenCalled();
		expect( appendFraudPreventionTokenInputToForm ).toHaveBeenCalledWith(
			checkoutForm
		);
	} );

	test( 'submitting works again once the element mounts late', async () => {
		showSlowNotice( cardElement );
		const noticeText = getNotice( cardElement ).textContent;
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).not.toHaveBeenCalledWith( noticeText );
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
		expect( checkoutForm.submit ).toHaveBeenCalled();
	} );

	test( 'submitting works again after a late mount even if the notice was removed first', async () => {
		showSlowNotice( cardElement );
		// WooCommerce's coupon handlers remove every .woocommerce-error
		// without firing checkout_error.
		removeAllErrorNotices();
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
		expect( checkoutForm.submit ).toHaveBeenCalled();
	} );

	test( 'a late mount after the notice was removed restores the box', async () => {
		const element = createCardListItem();
		const saveNew = listItem.querySelector(
			'.woocommerce-SavedPaymentMethods-saveNew'
		);
		showSlowNotice( element );
		expect( saveNew ).toHaveClass( 'wcpay-save-new-hidden' );
		removeAllErrorNotices();

		await mountStripePaymentElement( apiMock, element );

		expect( element.style.padding ).toBe( '' );
		expect( saveNew ).not.toHaveClass( 'wcpay-save-new-hidden' );
	} );

	test( 'keeps the save checkbox hidden when WooCommerce shows it again', () => {
		const element = createCardListItem();
		const saveNew = listItem.querySelector(
			'.woocommerce-SavedPaymentMethods-saveNew'
		);
		showSlowNotice( element );

		// What WooCommerce's tokenization form does on a token change or
		// updated_checkout.
		$( saveNew ).show();
		restoreStripeJsSlowNotices();

		expect( saveNew ).toHaveClass( 'wcpay-save-new-hidden' );
	} );

	test( "leaves WooCommerce's own hiding of the save checkbox when the fields load", async () => {
		const element = createCardListItem();
		const saveNew = listItem.querySelector(
			'.woocommerce-SavedPaymentMethods-saveNew'
		);
		showSlowNotice( element );
		// The shopper picks a saved card, so WooCommerce hides the checkbox.
		$( saveNew ).hide();

		await mountStripePaymentElement( apiMock, element );

		expect( saveNew.style.display ).toBe( 'none' );
	} );

	test( 'a Stripe load error keeps the method blocked through a remount', async () => {
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );
		eventHandlersFromElementsCreate.loaderror.forEach( ( handler ) =>
			handler( { error: { message: 'Invalid configuration' } } )
		);
		// Remounting the same box returns early, so remount where it really
		// happens: into the box WooCommerce puts in place of the old one.
		replaceCardBox();

		await mountStripePaymentElement( apiMock, cardElement );
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith(
			'Invalid or missing payment details. Please ensure the provided payment method is correctly entered.'
		);
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	// The copy is a placeholder, so these check the announcements, not their
	// words: the notice is assertive, the recovery polite.
	test( 'tells screen readers when the fields load after the notice', async () => {
		showSlowNotice( cardElement );

		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).toHaveBeenCalledWith( expect.any( String ), 'polite' );
	} );

	test( 'tells screen readers once when several methods load after the notice', async () => {
		showSlowNotice( cardElement, idealElement );

		await mountStripePaymentElement( apiMock, cardElement );
		await mountStripePaymentElement( apiMock, idealElement );

		expect( speak ).toHaveBeenCalledTimes( 2 );
		expect( speak ).toHaveBeenLastCalledWith(
			expect.any( String ),
			'polite'
		);
	} );

	test( 'tells screen readers again after a new blockage and recovery', async () => {
		showSlowNotice( cardElement );
		await mountStripePaymentElement( apiMock, cardElement );
		replaceCardBox();

		showSlowNotice( cardElement );
		await mountStripePaymentElement( apiMock, cardElement );

		expect(
			speak.mock.calls.map( ( [ , politeness ] ) => politeness )
		).toEqual( [ 'assertive', 'polite', 'assertive', 'polite' ] );
	} );

	test( 'says nothing when the fields load without a notice', async () => {
		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).not.toHaveBeenCalled();
	} );

	test( 'tells screen readers when the fields load after a submit was refused for them', async () => {
		jest.useRealTimers();
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );
		expect( showErrorCheckout ).toHaveBeenCalledWith(
			'The payment details are still loading. Please try again in a moment.'
		);

		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).toHaveBeenCalledTimes( 1 );
		expect( speak ).toHaveBeenCalledWith( expect.any( String ), 'polite' );
	} );

	test( 'announces the notice to screen readers without a live role', () => {
		showSlowNotice( cardElement );

		expect( speak ).toHaveBeenCalledWith(
			getNotice( cardElement ).textContent,
			'assertive'
		);
		expect( getNotice( cardElement ) ).not.toHaveAttribute( 'role' );
	} );

	test( 'announces several methods blocked at once a single time', () => {
		showSlowNotice( cardElement, idealElement );

		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'leaves a notice in a hidden box and its recovery unannounced', async () => {
		cardElement.getClientRects = () => [];
		showSlowNotice( cardElement );

		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).not.toHaveBeenCalled();
	} );

	test( 'announces a method only once when its box is replaced', () => {
		showSlowNotice( cardElement );
		replaceCardBox();

		showSlowNotice( cardElement );

		expect( getNotice( cardElement ) ).not.toBeNull();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a timer for a replaced box leaves the announcement for the live one', () => {
		startStripeJsSlowNotice( [ cardElement ] );
		const replacedElement = replaceCardBox();
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( replacedElement ) ).toBeNull();
		expect( getNotice( cardElement ) ).not.toBeNull();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a late mount clears the live box when a replaced box mounted first', async () => {
		showSlowNotice( cardElement );
		// WooCommerce replaces the payment fragment while Stripe.js is
		// pending, and updated_checkout puts the notice in the new box.
		const replacedElement = replaceCardBox();
		restoreStripeJsSlowNotices();

		// Both mount loops resume once Stripe.js arrives, the old one first.
		await mountStripePaymentElement( apiMock, replacedElement );
		await mountStripePaymentElement( apiMock, cardElement );

		expect( getNotice( cardElement ) ).toBeNull();
		expect( cardElement.style.padding ).toBe( '' );
	} );

	test( 'a replaced box mounting first keeps the method blocked until the live box mounts', async () => {
		showSlowNotice( cardElement );
		const noticeText = getNotice( cardElement ).textContent;
		const replacedElement = replaceCardBox();
		restoreStripeJsSlowNotices();
		jest.useRealTimers();

		await mountStripePaymentElement( apiMock, replacedElement );
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith( noticeText );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	test( 'a replaced box waking last leaves the fields in the live box', async () => {
		showSlowNotice( cardElement );
		const replacedElement = replaceCardBox();
		restoreStripeJsSlowNotices();

		// The new mount loop wakes first, then the one for the replaced box.
		await mountStripePaymentElement( apiMock, cardElement );
		await mountStripePaymentElement( apiMock, replacedElement );

		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
	} );

	test( 'a second mount loop on the same box leaves the mounted element alone', async () => {
		let resolveFirstStripe;
		const firstAskedForStripe = new Promise( ( asked ) => {
			apiMock.getStripeForUPE.mockImplementationOnce( () => {
				asked();
				return new Promise( ( resolve ) => {
					resolveFirstStripe = resolve;
				} );
			} );
		} );
		// A second updated_checkout that keeps the box starts another loop.
		const firstMount = mountStripePaymentElement( apiMock, cardElement );
		await firstAskedForStripe;
		await mountStripePaymentElement( apiMock, cardElement );

		resolveFirstStripe( {
			elements: mockElements,
			createPaymentMethod: mockCreatePaymentMethod,
		} );
		await firstMount;

		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a replaced box getting Stripe.js last reuses the live element', async () => {
		let resolveReplacedStripe;
		const replacedAskedForStripe = new Promise( ( asked ) => {
			apiMock.getStripeForUPE.mockImplementationOnce( () => {
				asked();
				return new Promise( ( resolve ) => {
					resolveReplacedStripe = resolve;
				} );
			} );
		} );
		const replacedElement = cardElement;
		const replacedMount = mountStripePaymentElement(
			apiMock,
			replacedElement
		);
		await replacedAskedForStripe;
		// WooCommerce replaces the box, and the new loop gets Stripe.js first.
		replaceCardBox();
		await mountStripePaymentElement( apiMock, cardElement );

		resolveReplacedStripe( {
			elements: mockElements,
			createPaymentMethod: mockCreatePaymentMethod,
		} );
		await replacedMount;

		expect( mockCreateFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
	} );

	test( 'points the method radio at the notice while it shows', async () => {
		const element = createCardListItem();
		const radio = listItem.querySelector( 'input[name="payment_method"]' );
		showSlowNotice( element );

		expect( radio ).toHaveAttribute(
			'aria-describedby',
			`wcpay-test-description ${ getNotice( element ).id }`
		);

		await mountStripePaymentElement( apiMock, element );

		expect( radio ).toHaveAttribute(
			'aria-describedby',
			'wcpay-test-description'
		);
	} );

	test( 'with saved methods listed, points the new payment method radio at the notice', () => {
		const element = createCardListItem();
		// WooCommerce lists saved methods first, ending with a "new
		// payment method" radio that reveals the fields.
		listItem
			.querySelector( '.payment_box' )
			.insertAdjacentHTML(
				'afterbegin',
				'<input type="radio" name="wc-woocommerce_payments-payment-token" value="new" />'
			);
		startStripeJsSlowNotice( [ element ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect(
			listItem.querySelector( 'input[value="new"]' )
		).toHaveAttribute( 'aria-describedby', getNotice( element ).id );
		expect(
			listItem.querySelector( 'input[name="payment_method"]' )
		).toHaveAttribute( 'aria-describedby', 'wcpay-test-description' );
	} );

	test( 'points the method radio at the notice when a theme wraps the box', () => {
		const element = createCardListItem();
		const paymentBox = listItem.querySelector( '.payment_box' );
		const wrapper = document.createElement( 'div' );
		paymentBox.replaceWith( wrapper );
		wrapper.appendChild( paymentBox );
		listItem.classList.add( 'wc_payment_method' );
		startStripeJsSlowNotice( [ element ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect(
			listItem.querySelector( 'input[name="payment_method"]' )
		).toHaveAttribute(
			'aria-describedby',
			`wcpay-test-description ${ getNotice( element ).id }`
		);
	} );

	describe( 'focus on the "save payment method" checkbox', () => {
		let checkbox;
		let radio;
		let element;

		beforeEach( () => {
			element = createCardListItem();
			listItem.querySelector(
				'.woocommerce-SavedPaymentMethods-saveNew'
			).innerHTML = '<input type="checkbox" />';
			checkbox = listItem.querySelector( 'input[type="checkbox"]' );
			radio = listItem.querySelector( 'input[name="payment_method"]' );
			// jsdom lays nothing out, so mark the radio as rendered.
			radio.getClientRects = () => [ {} ];
		} );

		test( 'moves to the notice when WooCommerce hides the only radio', () => {
			// With a single gateway, WooCommerce hides its radio.
			radio.getClientRects = () => [];
			checkbox.focus();
			startStripeJsSlowNotice( [ element ] );

			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( checkbox.ownerDocument.activeElement ).toBe(
				getNotice( element )
			);
			expect( getNotice( element ) ).toHaveAttribute( 'tabindex', '-1' );
		} );

		test( 'goes back to the checkbox when a late mount removes the focused notice', async () => {
			radio.getClientRects = () => [];
			checkbox.getClientRects = () => [ {} ];
			checkbox.focus();
			showSlowNotice( element );

			await mountStripePaymentElement( apiMock, element );

			expect( checkbox.ownerDocument.activeElement ).toBe( checkbox );
		} );

		test( 'moves to a filled notice after a Stripe load error', async () => {
			radio.getClientRects = () => [];
			await mountStripePaymentElement( apiMock, element );
			let textOnFocus;
			element.addEventListener( 'focusin', ( event ) => {
				textOnFocus = event.target.textContent;
			} );
			checkbox.focus();

			eventHandlersFromElementsCreate.loaderror.forEach( ( handler ) =>
				handler( { error: { message: 'Invalid configuration' } } )
			);

			expect( textOnFocus ).toBe( 'Invalid configuration' );
		} );

		test( 'moves to the method radio when the notice hides the checkbox', () => {
			checkbox.focus();
			startStripeJsSlowNotice( [ element ] );

			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( checkbox.ownerDocument.activeElement ).toBe(
				listItem.querySelector( 'input[name="payment_method"]' )
			);
		} );

		test( 'lands on a radio that already describes the filled notice', () => {
			let stateOnFocus;
			radio.addEventListener( 'focus', () => {
				const notice = getNotice( element );
				stateOnFocus = {
					describedBy: radio.getAttribute( 'aria-describedby' ),
					noticeId: notice?.id,
					noticeText: notice?.textContent,
				};
			} );
			checkbox.focus();
			startStripeJsSlowNotice( [ element ] );

			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( stateOnFocus ).toEqual( {
				describedBy: `wcpay-test-description ${ getNotice( element ).id }`,
				noticeId: getNotice( element ).id,
				noticeText: getNotice( element ).textContent,
			} );
		} );

		describe( 'when the shopper is elsewhere', () => {
			let elsewhere;

			beforeEach( () => {
				elsewhere = document.createElement( 'input' );
				document.body.appendChild( elsewhere );
			} );

			afterEach( () => {
				elsewhere.remove();
			} );

			test( 'stays put', () => {
				elsewhere.focus();
				startStripeJsSlowNotice( [ element ] );

				jest.advanceTimersByTime( stripeJsSlowLoadMs );

				expect( checkbox.ownerDocument.activeElement ).toBe(
					elsewhere
				);
			} );
		} );
	} );

	test( 'puts the notice back after a checkout error removes it', () => {
		showSlowNotice( cardElement );
		removeAllErrorNotices();

		restoreStripeJsSlowNotices();

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'does not put the notice back once the element has mounted', async () => {
		showSlowNotice( cardElement );
		await mountStripePaymentElement( apiMock, cardElement );

		restoreStripeJsSlowNotices();

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	describe( 'mounting every method', () => {
		test( 'mounts each method and cancels the notice', async () => {
			await mountStripePaymentElements(
				apiMock,
				[ cardElement, idealElement ],
				'shortcode_checkout'
			);
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
			expect( mockMountFunction ).toHaveBeenCalledWith( idealElement );
			expect( getNotice( cardElement ) ).toBeNull();
			expect( getNotice( idealElement ) ).toBeNull();
		} );

		test( 'an early Stripe.js wait failure without Stripe.js still shows the notice after 5 s', async () => {
			const waitError = markStripeJsWaitError(
				new Error( 'Stripe.js provenance check failed' )
			);
			apiMock.getStripeForUPE.mockRejectedValueOnce( waitError );

			await mountStripePaymentElements( apiMock, [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
			expect( console ).toHaveWarnedWith(
				'WooPayments: the payment fields could not be mounted because Stripe.js did not load.',
				waitError
			);
		} );

		test( 'a failure that is not the Stripe.js wait rejects and shows no notice, even without Stripe.js', async () => {
			apiMock.getStripeForUPE.mockRejectedValueOnce(
				new TypeError(
					"Cannot read properties of undefined (reading 'card')"
				)
			);

			await expect(
				mountStripePaymentElements( apiMock, [ cardElement ] )
			).rejects.toThrow( "reading 'card'" );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( getNotice( cardElement ) ).toBeNull();
		} );

		test.each( [
			'Something else broke',
			// A foreign Stripe.js is an integrity failure, not a blocked
			// one, so the ad blocker notice would mislead.
			'Stripe.js provenance check failed',
		] )(
			'a failure with Stripe.js loaded rejects and shows no notice: %s',
			async ( message ) => {
				loadStripeJs();
				apiMock.getStripeForUPE.mockRejectedValueOnce(
					new Error( message )
				);

				await expect(
					mountStripePaymentElements( apiMock, [ cardElement ] )
				).rejects.toThrow( message );
				// Without Stripe.js the timer's own guard would let the
				// notice through, so only a cancelled timer keeps it away.
				delete window.Stripe;
				jest.advanceTimersByTime( stripeJsSlowLoadMs );

				expect( getNotice( cardElement ) ).toBeNull();
			}
		);

		test( 'a failure while the Stripe.js tag waits for its src keeps the notice', async () => {
			loadStripeJs( { withSrc: false } );
			const waitError = markStripeJsWaitError(
				new Error( 'Stripe object not found' )
			);
			apiMock.getStripeForUPE.mockRejectedValueOnce( waitError );

			await mountStripePaymentElements( apiMock, [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
			expect( console ).toHaveWarnedWith(
				'WooPayments: the payment fields could not be mounted because Stripe.js did not load.',
				waitError
			);
		} );
	} );

	test( 'a failed mount of one method keeps its notice and rejects', async () => {
		apiMock.getStripeForUPE.mockRejectedValueOnce(
			new Error( 'Stripe object not found' )
		);
		showSlowNotice( cardElement );

		await expect(
			mountStripePaymentElement( apiMock, cardElement )
		).rejects.toThrow( 'Stripe object not found' );

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
	} );
} );
