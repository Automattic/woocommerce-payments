/**
 * Internal dependencies
 */
import { getConfig } from 'wcpay/utils/checkout';
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';
import { recordEvent, recordUserEvent } from '..';

// The tracks module is mocked globally in `tests/js/jest-test-file-setup.js`.
jest.unmock( '..' );
jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );
jest.mock( 'wcpay/utils/express-checkout', () => ( {
	getExpressCheckoutConfig: jest.fn(),
} ) );

const mockAjaxUrl = 'https://example.com/wp-admin/admin-ajax.php';
const mockNonce = 'tracks-nonce';

const mockConfig = ( isShopperTrackingEnabled: boolean ) => {
	( getConfig as jest.Mock ).mockImplementation(
		( key: string ) =>
			(
				( {
					isShopperTrackingEnabled,
					platformTrackerNonce: mockNonce,
					ajaxUrl: mockAjaxUrl,
				} ) as Record< string, unknown >
			 )[ key ]
	);
};

const getSentEvents = ( body: FormData ) =>
	JSON.parse( body.get( 'tracksEvents' ) as string );

const setVisibility = ( visibilityState: DocumentVisibilityState ) => {
	Object.defineProperty( document, 'visibilityState', {
		value: visibilityState,
		configurable: true,
	} );
	document.dispatchEvent( new Event( 'visibilitychange' ) );
};

const restoreProperty = (
	owner: object,
	property: string,
	descriptor: PropertyDescriptor | undefined
) => {
	if ( descriptor ) {
		Object.defineProperty( owner, property, descriptor );
	} else {
		Reflect.deleteProperty( owner, property );
	}
};

const captureListenerCleanup = ( target: EventTarget, name: string ) => {
	const descriptor = Object.getOwnPropertyDescriptor(
		target,
		'addEventListener'
	);
	const add = target.addEventListener;
	const owned: [
		EventListenerOrEventListenerObject,
		boolean | AddEventListenerOptions | undefined,
	][] = [];

	target.addEventListener = ( type, listener, options ) => {
		add.call( target, type, listener, options );
		if ( type === name && listener ) {
			owned.push( [ listener, options ] );
		}
	};

	return () => {
		for ( const [ listener, options ] of owned ) {
			target.removeEventListener( name, listener, options );
		}
		restoreProperty( target, 'addEventListener', descriptor );
	};
};

describe( 'recordEvent', () => {
	it( 'marks events with the runtime on pages without the WooPayments settings', () => {
		const record = jest.fn();
		const restores = [
			overrideProperty( window, 'wcpaySettings', undefined ),
			overrideProperty( window, 'wcpayTracksRuntime', 'extension' ),
			overrideProperty( window, 'wc', {
				tracks: { recordEvent: record },
			} ),
		];

		try {
			recordEvent( 'wcpay_view_submitted_evidence_clicked', {
				source: 'test',
			} );
		} finally {
			restores.forEach( ( restore ) => restore() );
		}

		expect( record ).toHaveBeenCalledWith(
			'wcpay_view_submitted_evidence_clicked',
			{ source: 'test', wcpay_runtime: 'extension' }
		);
	} );
} );

describe( 'recordUserEvent', () => {
	let fetchMock: jest.Mock;
	let restoreState: () => void;
	let clock: ReturnType< typeof installScopedBrowserClock >;

	beforeEach( () => {
		const beacon = Object.getOwnPropertyDescriptor(
			navigator,
			'sendBeacon'
		);
		const visibility = Object.getOwnPropertyDescriptor(
			document,
			'visibilityState'
		);
		const cleanupPageHide = captureListenerCleanup( window, 'pagehide' );
		const cleanupVisibilityChange = captureListenerCleanup(
			document,
			'visibilitychange'
		);

		clock = installScopedBrowserClock();
		const restoreQueue = overrideProperty(
			window,
			'wcpayShopperEventsQueue',
			{
				events: [],
			}
		);
		fetchMock = jest.fn( () => Promise.resolve() );
		const restoreFetch = overrideProperty( window, 'fetch', fetchMock );
		mockConfig( true );

		restoreState = () => {
			try {
				cleanupPageHide();
				cleanupVisibilityChange();
				restoreQueue();
				restoreFetch();
				restoreProperty( navigator, 'sendBeacon', beacon );
				restoreProperty( document, 'visibilityState', visibility );
			} finally {
				clock.restore();
			}
		};
	} );

	afterEach( () => {
		restoreState();
	} );

	it( 'sends events recorded close together in a single request', () => {
		recordUserEvent( 'product_page_view', { source: 'product' } );
		clock.advanceBy( 1999 );
		recordUserEvent( 'gpay_button_load', { source: 'product' } );
		recordUserEvent( 'applepay_button_load', { source: 'product' } );

		clock.advanceBy( 1999 );
		expect( fetchMock ).not.toHaveBeenCalled();
		clock.advanceBy( 1 );

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		const [ url, options ] = fetchMock.mock.calls[ 0 ];
		expect( url ).toBe( 'https://example.com/wp-admin/admin-ajax.php' );
		expect( options.body.get( 'action' ) ).toBe( 'platform_tracks' );
		expect( options.body.get( 'tracksNonce' ) ).toBe( 'tracks-nonce' );
		expect( getSentEvents( options.body ) ).toEqual( [
			{ name: 'product_page_view', properties: { source: 'product' } },
			{ name: 'gpay_button_load', properties: { source: 'product' } },
			{ name: 'applepay_button_load', properties: { source: 'product' } },
		] );
	} );

	it( 'does not hold events for longer than the max wait', () => {
		recordUserEvent( 'product_page_view' );
		for ( let elapsed = 0; elapsed < 4000; elapsed += 1000 ) {
			clock.advanceBy( 1000 );
			recordUserEvent( 'gpay_button_load' );
		}

		clock.advanceBy( 999 );
		expect( fetchMock ).not.toHaveBeenCalled();
		clock.advanceBy( 1 );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect(
			getSentEvents( fetchMock.mock.calls[ 0 ][ 1 ].body )
		).toHaveLength( 5 );
	} );

	it( 'sends the queue right away when it is full', () => {
		for ( let i = 0; i < 19; i++ ) {
			recordUserEvent( 'cart_page_view' );
		}

		expect( fetchMock ).not.toHaveBeenCalled();
		recordUserEvent( 'cart_page_view' );
		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect(
			getSentEvents( fetchMock.mock.calls[ 0 ][ 1 ].body )
		).toHaveLength( 20 );
	} );

	it( 'sends the place order click right away, with the events queued before it', () => {
		recordUserEvent( 'checkout_page_view' );
		recordUserEvent( 'checkout_place_order_button_click' );

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( getSentEvents( fetchMock.mock.calls[ 0 ][ 1 ].body ) ).toEqual(
			[
				{ name: 'checkout_page_view', properties: {} },
				{ name: 'checkout_place_order_button_click', properties: {} },
			]
		);
	} );

	it( 'sends queued events with a beacon when the page is hidden', () => {
		const sendBeacon = jest.fn< boolean, [ string, FormData ] >(
			() => true
		);
		Object.defineProperty( navigator, 'sendBeacon', {
			value: sendBeacon,
			configurable: true,
		} );
		recordUserEvent( 'cart_page_view' );

		window.dispatchEvent( new Event( 'pagehide' ) );

		expect( sendBeacon ).toHaveBeenCalledTimes( 1 );
		expect( fetchMock ).not.toHaveBeenCalled();
		expect( getSentEvents( sendBeacon.mock.calls[ 0 ][ 1 ] ) ).toEqual( [
			{ name: 'cart_page_view', properties: {} },
		] );
	} );

	it( 'sends queued events with fetch when the beacon is not queued', () => {
		Object.defineProperty( navigator, 'sendBeacon', {
			value: jest.fn( () => false ),
			configurable: true,
		} );
		recordUserEvent( 'cart_page_view' );

		window.dispatchEvent( new Event( 'pagehide' ) );

		expect( fetchMock ).toHaveBeenCalledTimes( 1 );
		expect( fetchMock.mock.calls[ 0 ][ 1 ].keepalive ).toBe( true );
		expect( getSentEvents( fetchMock.mock.calls[ 0 ][ 1 ].body ) ).toEqual(
			[ { name: 'cart_page_view', properties: {} } ]
		);
	} );

	it( 'sends queued events when the page becomes hidden', () => {
		const sendBeacon = jest.fn< boolean, [ string, FormData ] >(
			() => true
		);
		Object.defineProperty( navigator, 'sendBeacon', {
			value: sendBeacon,
			configurable: true,
		} );
		recordUserEvent( 'cart_page_view', { source: 'cart' } );

		setVisibility( 'visible' );
		expect( sendBeacon ).not.toHaveBeenCalled();

		setVisibility( 'hidden' );

		expect( sendBeacon ).toHaveBeenCalledTimes( 1 );
		const [ url, body ] = sendBeacon.mock.calls[ 0 ];
		expect( url ).toBe( 'https://example.com/wp-admin/admin-ajax.php' );
		expect( body.get( 'action' ) ).toBe( 'platform_tracks' );
		expect( body.get( 'tracksNonce' ) ).toBe( 'tracks-nonce' );
		expect( getSentEvents( body ) ).toStrictEqual( [
			{ name: 'cart_page_view', properties: { source: 'cart' } },
		] );
		expect( fetchMock ).not.toHaveBeenCalled();
	} );

	it( 'does not queue events when shopper tracking is disabled', () => {
		mockConfig( false );

		recordUserEvent( 'product_page_view' );
		clock.advanceBy( 5000 );

		expect( fetchMock ).not.toHaveBeenCalled();
	} );
} );
