/**
 * External dependencies
 */
import $ from 'jquery';

/**
 * Internal dependencies
 */
import { getUPEConfig } from 'wcpay/utils/checkout';
import { getCardBrands } from 'wcpay/utils/card-brands';
import {
	mountStripePaymentElements,
	restoreStripeJsSlowNotices,
} from '../payment-processing';
import {
	hasPaymentMethodCountryRestrictions,
	togglePaymentMethodForCountry,
} from '../upe-utils';

jest.mock( 'wcpay/utils/checkout', () => ( { getUPEConfig: jest.fn() } ) );
jest.mock( '../payment-processing', () => ( {
	processPayment: jest.fn(),
	processPaymentIfNotUsingSavedMethod: jest.fn(),
	mountStripePaymentElements: jest.fn(),
	restoreStripeJsSlowNotices: jest.fn(),
	renderTerms: jest.fn(),
	updateLinkEmail: jest.fn(),
	createAndConfirmSetupIntent: jest.fn(),
	blockUI: jest.fn(),
	unblockUI: jest.fn(),
} ) );
jest.mock( '../upe-utils', () => ( {
	generateCheckoutEventNames: jest.fn( () => 'checkout_place_order' ),
	getSelectedUPEGatewayPaymentMethod: jest.fn(),
	hasPaymentMethodCountryRestrictions: jest.fn(),
	togglePaymentMethodForCountry: jest.fn(),
	isBillingInformationMissing: jest.fn(),
} ) );
jest.mock( '../3ds-flow-handling', () => ( {
	showAuthenticationModalIfRequired: jest.fn( () => Promise.resolve() ),
} ) );
jest.mock( '../swap-dark-icons', () => ( { swapDarkIcons: jest.fn() } ) );
jest.mock( '../../utils/upe', () => ( { isLinkEnabled: jest.fn() } ) );
jest.mock( 'fraud-scripts', () => jest.fn() );
jest.mock( 'wcpay/checkout/api', () => jest.fn() );
jest.mock( 'wcpay/checkout/woopay/email-input-iframe', () => ( {
	handleWooPayEmailInput: jest.fn(),
} ) );
jest.mock( 'wcpay/checkout/preview', () => ( { isPreviewing: jest.fn() } ) );
jest.mock( 'wcpay/checkout/woopay/appearance/persist-admin', () => ( {
	maybePersistAdminWoopayAppearance: jest.fn(),
} ) );
jest.mock( 'tracks', () => ( { recordUserEvent: jest.fn() } ) );
jest.mock( 'wcpay/utils/card-brands', () => ( { getCardBrands: jest.fn() } ) );

describe( 'classic checkout event handlers and Stripe.js loading', () => {
	const originalJQuery = global.jQuery;
	let upeElement;

	beforeAll( async () => {
		global.jQuery = $;
		getUPEConfig.mockImplementation( ( key ) =>
			key === 'publishableKey' ? 'pk_test_123' : undefined
		);
		require( '../event-handlers' );
		// jQuery runs ready callbacks asynchronously.
		await new Promise( ( resolve ) => $( resolve ) );
	} );

	afterAll( () => {
		global.jQuery = originalJQuery;
	} );

	beforeEach( () => {
		document.body.innerHTML =
			'<div class="wcpay-upe-form"><div class="wcpay-upe-element" data-payment-method-type="card"></div></div>';
		upeElement = document.querySelector( '.wcpay-upe-element' );
	} );

	afterEach( () => {
		global.jQuery = $;
		document.body.innerHTML = '';
		jest.clearAllMocks();
	} );

	// The handlers' effects are covered in payment-processing.test.js; these
	// tests check that the events are wired to them.
	test( 'wiring: checkout errors put the Stripe.js notices back', () => {
		$( document.body ).trigger( 'checkout_error', [ 'Some error' ] );

		expect( restoreStripeJsSlowNotices ).toHaveBeenCalled();
	} );

	test( 'checkout updates still mount a replaced box the notice would fill', () => {
		// Putting the notice back fills the box, and the mount check only
		// mounts into empty boxes.
		restoreStripeJsSlowNotices.mockImplementationOnce( () => {
			upeElement.appendChild( document.createElement( 'div' ) );
		} );

		$( document.body ).trigger( 'updated_checkout' );

		expect( restoreStripeJsSlowNotices ).toHaveBeenCalled();
		expect( mountStripePaymentElements ).toHaveBeenCalledWith(
			expect.anything(),
			[ upeElement ],
			'shortcode_checkout',
			expect.any( Function )
		);
	} );

	test.each( [
		[ 'add payment method', 'add_payment_method', 'add_payment_method' ],
		[ 'pay for order', 'order_review', 'shortcode_checkout' ],
	] )(
		'wiring: mounts the payment methods on the %s page',
		async ( _, formId, elementsLocation ) => {
			document.body.innerHTML = `
				<form id="${ formId }">
					<div class="wcpay-upe-form">
						<div class="wcpay-upe-element" data-payment-method-type="card"></div>
					</div>
				</form>`;
			let isolatedMount;
			let isolatedJQuery;
			jest.isolateModules( () => {
				// A jQuery of its own keeps this copy's handlers off the
				// shared document body the other tests trigger events on.
				isolatedJQuery = require( 'jquery' );
				global.jQuery = isolatedJQuery;
				require( 'wcpay/utils/checkout' ).getUPEConfig.mockImplementation(
					( key ) =>
						key === 'publishableKey' ? 'pk_test_123' : undefined
				);
				isolatedMount =
					require( '../payment-processing' ).mountStripePaymentElements;
				require( '../event-handlers' );
			} );
			// A store script registered after ours: its ready callback runs before the fields are mounted.
			let wasMountedBeforeLaterReadyCallback;
			isolatedJQuery( () => {
				wasMountedBeforeLaterReadyCallback =
					isolatedMount.mock.calls.length > 0;
			} );
			// jQuery runs each ready callback in a task of its own, and the mount takes one more.
			await new Promise( ( resolve ) => isolatedJQuery( resolve ) );
			await new Promise( ( resolve ) => setTimeout( resolve ) );

			expect( wasMountedBeforeLaterReadyCallback ).toBe( false );
			expect( isolatedMount ).toHaveBeenCalledWith(
				expect.anything(),
				[ document.querySelector( '.wcpay-upe-element' ) ],
				elementsLocation,
				expect.any( Function )
			);
		}
	);

	test( 'wiring: restricts each mounted method to the billing country', () => {
		hasPaymentMethodCountryRestrictions.mockReturnValueOnce( true );

		$( document.body ).trigger( 'updated_checkout' );

		const onMounted = mountStripePaymentElements.mock.calls[ 0 ][ 3 ];
		onMounted( upeElement );
		expect( togglePaymentMethodForCountry ).toHaveBeenCalledWith(
			upeElement
		);
	} );

	test( 'keeps one resize listener for the card brand logos when the payment section is replaced', () => {
		const TABLET_WIDTH = 800;
		const originalWidth = window.innerWidth;
		getCardBrands.mockReturnValue(
			[ 'visa', 'mastercard', 'amex', 'discover', 'jcb' ].map(
				( name ) => ( { name, component: `/${ name }.svg` } )
			)
		);
		const addSpy = jest.spyOn( window, 'addEventListener' );
		const removeSpy = jest.spyOn( window, 'removeEventListener' );
		const resizeListeners = ( spy ) =>
			spy.mock.calls
				.filter( ( [ type ] ) => type === 'resize' )
				.map( ( [ , listener ] ) => listener );

		try {
			for ( let replacement = 0; replacement < 3; replacement++ ) {
				document.body.innerHTML =
					'<label for="payment_method_woocommerce_payments">Card <img src="/card.svg" alt="" /></label>';
				$( document.body ).trigger( 'updated_checkout' );
			}

			const removed = resizeListeners( removeSpy );
			expect(
				resizeListeners( addSpy ).filter(
					( listener ) => ! removed.includes( listener )
				)
			).toHaveLength( 1 );

			// The listener that is left belongs to the label on the page.
			window.innerWidth = TABLET_WIDTH;
			window.dispatchEvent( new Event( 'resize' ) );

			expect(
				document.querySelectorAll(
					'[data-testid="payment-methods-logos"] img'
				)
			).toHaveLength( 1 );
		} finally {
			resizeListeners( addSpy ).forEach( ( listener ) =>
				window.removeEventListener( 'resize', listener )
			);
			addSpy.mockRestore();
			removeSpy.mockRestore();
			window.innerWidth = originalWidth;
		}
	} );

	test( 'keeps the card brand logos responsive when the payment section stays in place', () => {
		const TABLET_WIDTH = 800;
		const originalWidth = window.innerWidth;
		getCardBrands.mockReturnValue(
			[ 'visa', 'mastercard', 'amex', 'discover', 'jcb' ].map(
				( name ) => ( { name, component: `/${ name }.svg` } )
			)
		);
		const addSpy = jest.spyOn( window, 'addEventListener' );

		try {
			document.body.innerHTML =
				'<label for="payment_method_woocommerce_payments">Card <img src="/card.svg" alt="" /></label>';
			$( document.body ).trigger( 'updated_checkout' );
			$( document.body ).trigger( 'updated_checkout' );

			window.innerWidth = TABLET_WIDTH;
			window.dispatchEvent( new Event( 'resize' ) );

			expect(
				document.querySelectorAll(
					'[data-testid="payment-methods-logos"] img'
				)
			).toHaveLength( 1 );
			expect(
				document.querySelector( '.payment-methods--logos-count' )
					.textContent
			).toBe( '+ 4' );
		} finally {
			addSpy.mock.calls
				.filter( ( [ type ] ) => type === 'resize' )
				.forEach( ( [ , listener ] ) =>
					window.removeEventListener( 'resize', listener )
				);
			addSpy.mockRestore();
			window.innerWidth = originalWidth;
		}
	} );
} );
