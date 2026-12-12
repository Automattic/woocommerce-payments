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
	showAuthenticationModalIfRequired: jest.fn(),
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

const CONFIRMATION_HASH = '#wcpay-confirm-pi:123:pi_secret:nonce';

describe( 'classic checkout forms and payment confirmation', () => {
	const originalJQuery = global.jQuery;
	let blockUI;
	let unblockUI;
	let finishConfirmation;

	// Loads the script on its own jQuery, so its handlers stay off the
	// shared document body, and waits for jQuery's ready callbacks.
	const loadEventHandlers = async () => {
		let isolatedJQuery;
		jest.isolateModules( () => {
			isolatedJQuery = require( 'jquery' );
			global.jQuery = isolatedJQuery;
			require( 'wcpay/utils/checkout' ).getUPEConfig.mockImplementation(
				( key ) =>
					key === 'publishableKey' ? 'pk_test_123' : undefined
			);
			( { blockUI, unblockUI } = require( '../payment-processing' ) );
			require( '../3ds-flow-handling' ).showAuthenticationModalIfRequired.mockReturnValue(
				new Promise( ( resolve ) => {
					finishConfirmation = resolve;
				} )
			);
			require( '../event-handlers' );
		} );
		await new Promise( ( resolve ) => isolatedJQuery( resolve ) );
	};

	beforeEach( () => {
		document.body.innerHTML = '<form class="checkout"></form>';
		jest.spyOn( window, 'addEventListener' );
	} );

	afterEach( () => {
		// Each load adds a hashchange listener, which a later test's hashchange would also run.
		for ( const [ type, listener ] of window.addEventListener.mock.calls ) {
			window.removeEventListener( type, listener );
		}
		window.addEventListener.mockRestore();
		window.history.replaceState( null, '', '/' );
		global.jQuery = originalJQuery;
		document.body.innerHTML = '';
	} );

	test( 'stay usable when there is no payment to confirm', async () => {
		await loadEventHandlers();

		expect( blockUI ).not.toHaveBeenCalled();
	} );

	test( 'are blocked until a payment to confirm has been confirmed', async () => {
		window.history.replaceState( null, '', '/' + CONFIRMATION_HASH );

		await loadEventHandlers();

		expect( blockUI ).toHaveBeenCalledTimes( 1 );
		expect( blockUI.mock.calls[ 0 ][ 0 ].is( 'form.checkout' ) ).toBe(
			true
		);
		expect( unblockUI ).not.toHaveBeenCalled();

		finishConfirmation();
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		expect( unblockUI ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'are blocked when a payment to confirm arrives after the page has loaded', async () => {
		await loadEventHandlers();

		window.history.replaceState( null, '', '/' + CONFIRMATION_HASH );
		window.dispatchEvent( new Event( 'hashchange' ) );

		expect( blockUI ).toHaveBeenCalledTimes( 1 );
	} );
} );
