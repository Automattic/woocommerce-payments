/**
 * External dependencies
 */
import $ from 'jquery';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getUPEConfig: jest.fn( ( key ) => {
		if ( key === 'publishableKey' ) {
			return 'pk_test_123';
		}
		if ( key === 'paymentMethodsConfig' ) {
			return { card: {} };
		}
		return null;
	} ),
	getConfig: jest.fn(),
} ) );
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
jest.mock( 'fraud-scripts', () => jest.fn() );
jest.mock( 'wcpay/checkout/woopay/email-input-iframe', () => ( {
	handleWooPayEmailInput: jest.fn(),
} ) );
jest.mock( 'wcpay/checkout/woopay/appearance/persist-admin', () => ( {
	maybePersistAdminWoopayAppearance: jest.fn(),
} ) );
jest.mock( 'tracks', () => ( { recordUserEvent: jest.fn() } ) );
jest.mock( '../swap-dark-icons', () => ( { swapDarkIcons: jest.fn() } ) );
jest.mock( 'wcpay/utils/card-brands', () => ( {
	getCardBrands: () =>
		[ 'visa', 'mastercard', 'amex', 'discover', 'jcb' ].map( ( name ) => ( {
			name,
			component: `/${ name }.svg`,
		} ) ),
} ) );
jest.mock( 'wcpay/utils/navigation', () => ( { redirectTo: jest.fn() } ) );

// `true` from confirmIntent() means the page has no intent to confirm.
jest.mock(
	'wcpay/checkout/api',
	() =>
		class {
			confirmIntent() {
				return true;
			}
		}
);

const UPDATES = 3;
const TABLET_WIDTH = 800;
const DESKTOP_WIDTH = 1280;

const renderPaymentFragment = () => {
	document.body.innerHTML = `
		<form class="checkout">
			<ul class="wc_payment_methods">
				<li class="wc_payment_method">
					<label for="payment_method_woocommerce_payments">Card <img src="/card.svg" alt="" /></label>
				</li>
			</ul>
		</form>`;
};

// The production entry registers its handlers on jQuery's DOM ready.
const loadEventHandlers = async () => {
	jest.isolateModules( () => {
		require( '../event-handlers' );
	} );
	for (
		let tick = 0;
		tick < 10 && ! $._data( document.body, 'events' )?.updated_checkout;
		tick++
	) {
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	}
};

describe( 'classic checkout event handlers', () => {
	let liveResizeListeners;
	let addSpy;
	let removeSpy;

	beforeAll( () => {
		global.jQuery = $;
	} );

	beforeEach( () => {
		window.history.replaceState( null, '', '/checkout/' );
		window.innerWidth = DESKTOP_WIDTH;
		liveResizeListeners = new Set();
		const originalAdd = window.addEventListener.bind( window );
		const originalRemove = window.removeEventListener.bind( window );
		addSpy = jest
			.spyOn( window, 'addEventListener' )
			.mockImplementation( ( type, listener, options ) => {
				if ( type === 'resize' ) {
					liveResizeListeners.add( listener );
				}
				return originalAdd( type, listener, options );
			} );
		removeSpy = jest
			.spyOn( window, 'removeEventListener' )
			.mockImplementation( ( type, listener, options ) => {
				if ( type === 'resize' ) {
					liveResizeListeners.delete( listener );
				}
				return originalRemove( type, listener, options );
			} );
		renderPaymentFragment();
	} );

	afterEach( () => {
		liveResizeListeners.forEach( ( listener ) =>
			window.removeEventListener( 'resize', listener )
		);
		addSpy.mockRestore();
		removeSpy.mockRestore();
		$( document.body ).off();
		document.body.innerHTML = '';
		jest.clearAllMocks();
	} );

	describe( 'card brand logos', () => {
		test( 'keep one resize listener across payment fragment replacements', async () => {
			await loadEventHandlers();

			for ( let i = 0; i < UPDATES; i++ ) {
				renderPaymentFragment();
				$( document.body ).trigger( 'updated_checkout' );
			}

			expect(
				document.querySelectorAll( '.payment-methods--logos' )
			).toHaveLength( 1 );
			expect( liveResizeListeners.size ).toBe( 1 );
		} );

		test( 'resize updates the logos of the label currently on the page', async () => {
			await loadEventHandlers();
			for ( let i = 0; i < UPDATES; i++ ) {
				renderPaymentFragment();
				$( document.body ).trigger( 'updated_checkout' );
			}
			const logos = () =>
				document.querySelector(
					'[data-testid="payment-methods-logos"]'
				);
			expect( logos().querySelectorAll( 'img' ) ).toHaveLength( 3 );

			window.innerWidth = TABLET_WIDTH;
			window.dispatchEvent( new Event( 'resize' ) );

			expect( logos().querySelectorAll( 'img' ) ).toHaveLength( 1 );
			expect(
				logos().querySelector( '.payment-methods--logos-count' )
					.textContent
			).toBe( '+ 4' );
		} );
	} );
} );
