/* global $ */
/**
 * External dependencies
 */
import { fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import WooPayDirectCheckout from 'wcpay/checkout/woopay/direct-checkout/woopay-direct-checkout';

// Must match the debounce waits and the pending-item polling in index.js.
const CART_SETTLE_DELAY_MS = 400;
const PENDING_POLL_INTERVAL_MS = 100;
const PENDING_POLL_ATTEMPTS = 60;
const CART_ITEM_KEY = 'cart-item-key';
const OTHER_ITEM_KEY = 'another-cart-item';
const CART_ITEM = { product: { key: CART_ITEM_KEY } };

const wpHookCallbacks = {};

jest.mock( '@wordpress/hooks', () => ( {
	addAction: ( _hookName, _namespace, callback ) => {
		wpHookCallbacks[ _hookName ] = callback;
	},
} ) );

const mockPendingQuantity = new Set();
const mockPendingRemoval = new Set();
const mockUpdatePending = ( pending, key, value ) => {
	if ( value ) {
		pending.add( key );
	} else {
		pending.delete( key );
	}
};
// Direct Checkout reads the cart store from the `wp.data` global, which the Cart block pages load.
window.wp = {
	...window.wp,
	data: {
		select: ( store ) =>
			store === 'wc/store/cart'
				? {
						isItemPendingDelete: ( key ) =>
							mockPendingRemoval.has( key ),
						isItemPendingQuantity: ( key ) =>
							mockPendingQuantity.has( key ),
					}
				: {},
		dispatch: ( store ) =>
			store === 'wc/store/cart'
				? {
						itemIsPendingDelete: ( key, value ) =>
							mockUpdatePending( mockPendingRemoval, key, value ),
						itemIsPendingQuantity: ( key, value ) =>
							mockUpdatePending(
								mockPendingQuantity,
								key,
								value
							),
					}
				: {},
	},
};

jest.mock(
	'wcpay/checkout/woopay/direct-checkout/woopay-direct-checkout',
	() => ( {
		init: jest.fn(),
		isWooPayThirdPartyCookiesEnabled: jest.fn(),
		initPostMessageTimeout: jest.fn(),
		isUserLoggedIn: jest.fn(),
		maybePrefetchEncryptedSessionData: jest.fn(),
		addRedirectToWooPayEventListener: jest.fn(),
		setEncryptedSessionDataAsNotPrefetched: jest.fn(),
	} )
);

let updatedCartTotalsCallback;
const cartJQuery = () => ( {
	on: ( event, callback ) => {
		if ( event === 'updated_cart_totals' ) {
			updatedCartTotalsCallback = callback;
		}
	},
	trigger: ( event ) => {
		if ( event === 'updated_cart_totals' && updatedCartTotalsCallback ) {
			return updatedCartTotalsCallback();
		}
	},
} );
const jQueryCallbacks = {};
const jQuery = ( selectorOrReadyCallback ) => {
	if ( typeof selectorOrReadyCallback === 'function' ) {
		return selectorOrReadyCallback( cartJQuery );
	}

	return {
		on: ( events, callback ) => {
			events.split( ' ' ).forEach( ( event ) => {
				jQueryCallbacks[ event ] = callback;
			} );
		},
	};
};

const flushPromises = () => jest.advanceTimersByTimeAsync( 0 );
const advanceTimersAndFlush = ( milliseconds ) =>
	jest.advanceTimersByTimeAsync( milliseconds );
const settleCart = () => advanceTimersAndFlush( CART_SETTLE_DELAY_MS );

let listenerOwners;
let originalGlobals;
beforeEach( () => {
	jest.useFakeTimers();
	jest.resetAllMocks();

	originalGlobals = [ '$', 'jQuery' ].map( ( key ) => [
		key,
		Object.getOwnPropertyDescriptor( window, key ),
	] );
	window.$ = cartJQuery;
	window.jQuery = jQuery;

	listenerOwners = [
		[ window, 'load', 'wc-blocks_store_sync_required' ],
		[ document.body, 'wc-blocks_added_to_cart' ],
	].map( ( [ target, ...types ] ) => {
		const listeners = [];
		const addEventListener = target.addEventListener;
		const add = jest
			.spyOn( target, 'addEventListener' )
			.mockImplementation( ( type, listener, options ) => {
				if ( types.includes( type ) ) {
					listeners.push( [ type, listener ] );
				}
				return addEventListener.call( target, type, listener, options );
			} );
		return { target, listeners, add };
	} );

	jest.isolateModules( () => {
		require( '../index.js' );
	} );
} );

afterEach( async () => {
	try {
		mockPendingQuantity.clear();
		mockPendingRemoval.clear();
		await jest.runAllTimersAsync();
	} finally {
		jest.useRealTimers();
		for ( const { target, listeners, add } of listenerOwners ) {
			for ( const [ type, listener ] of listeners ) {
				target.removeEventListener( type, listener );
			}
			add.mockRestore();
		}
		for ( const [ key, descriptor ] of originalGlobals ) {
			if ( descriptor ) {
				Object.defineProperty( window, key, descriptor );
			} else {
				delete window[ key ];
			}
		}
		updatedCartTotalsCallback = undefined;
		for ( const key of Object.keys( jQueryCallbacks ) ) {
			delete jQueryCallbacks[ key ];
		}
		for ( const key of Object.keys( wpHookCallbacks ) ) {
			delete wpHookCallbacks[ key ];
		}
	}
} );

describe( 'WooPay direct checkout window "load" event listener', () => {
	it( 'prefetches and enables the logged-in redirect if third-party cookies are enabled and user is logged-in', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );

		await flushPromises();

		expect( WooPayDirectCheckout.init ).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled
		).toHaveBeenCalled();
		expect( WooPayDirectCheckout.isUserLoggedIn ).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.addRedirectToWooPayEventListener
		).toHaveBeenCalledWith( true );
	} );

	it( 'enables the "checkout_redirect" redirect if third-party cookies are disabled', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			false
		);

		fireEvent.load( window );

		await flushPromises();

		expect( WooPayDirectCheckout.init ).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled
		).toHaveBeenCalled();
		expect( WooPayDirectCheckout.isUserLoggedIn ).not.toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.addRedirectToWooPayEventListener
		).toHaveBeenCalledWith( false );
	} );
} );

describe( 'WooPay direct checkout "updated_cart_totals" jQuery event listener', () => {
	it( 'drops the prefetched session at once and prefetches again after the classic cart settles', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );
		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		$( document.body ).trigger( 'updated_cart_totals' );

		expect(
			WooPayDirectCheckout.setEncryptedSessionDataAsNotPrefetched
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
		expect(
			WooPayDirectCheckout.addRedirectToWooPayEventListener
		).toHaveBeenCalledWith( true );
	} );

	it( 'keeps the "checkout_redirect" redirect without checking the login if third-party cookies are disabled', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			false
		);
		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		$( document.body ).trigger( 'updated_cart_totals' );
		await settleCart();

		expect( WooPayDirectCheckout.isUserLoggedIn ).not.toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.addRedirectToWooPayEventListener
		).toHaveBeenCalledWith( false );
	} );
} );

describe( 'WooPay direct checkout cart item listeners', () => {
	it( 'should not prefetch encrypted session data on add item if third-party cookies are not enabled', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			false
		);

		fireEvent.load( window );
		await flushPromises();

		await wpHookCallbacks[
			'experimental__woocommerce_blocks-cart-add-item'
		]();
		await settleCart();

		expect(
			WooPayDirectCheckout.setEncryptedSessionDataAsNotPrefetched
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();
	} );

	it( 'should prefetch encrypted session data on add item if third-party cookies are enabled and user is logged-in', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		await wpHookCallbacks[
			'experimental__woocommerce_blocks-cart-add-item'
		]();
		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'prefetches once when the remove-item hook and the store sync event report the same removal', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		const removal =
			wpHookCallbacks[
				'experimental__woocommerce_blocks-cart-remove-item'
			]( CART_ITEM );
		await flushPromises();
		mockPendingRemoval.delete( CART_ITEM_KEY );
		await advanceTimersAndFlush( PENDING_POLL_INTERVAL_MS );
		await removal;
		window.dispatchEvent(
			new CustomEvent( 'wc-blocks_store_sync_required', {
				detail: { type: 'from_@wordpress/data' },
			} )
		);
		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'prefetches after the cart settles when a quantity changes on a page without wp.data', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );
		const wpData = window.wp.data;
		delete window.wp.data;

		try {
			fireEvent.load( window );
			await flushPromises();
			jest.clearAllMocks();

			wpHookCallbacks[
				'experimental__woocommerce_blocks-cart-set-item-quantity'
			]( CART_ITEM );
			await settleCart();
			await settleCart();

			expect(
				WooPayDirectCheckout.maybePrefetchEncryptedSessionData
			).toHaveBeenCalledTimes( 1 );
		} finally {
			window.wp.data = wpData;
		}
	} );

	it( 'drops the prefetched session while a quantity change is in flight and prefetches once it is done', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		wpHookCallbacks[
			'experimental__woocommerce_blocks-cart-set-item-quantity'
		]( CART_ITEM );
		mockPendingQuantity.add( OTHER_ITEM_KEY );
		await settleCart();
		await settleCart();

		expect(
			WooPayDirectCheckout.setEncryptedSessionDataAsNotPrefetched
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		mockPendingQuantity.delete( OTHER_ITEM_KEY );
		await settleCart();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		mockPendingQuantity.delete( CART_ITEM_KEY );
		await advanceTimersAndFlush( PENDING_POLL_INTERVAL_MS );
		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not prefetch when a quantity change is still pending after the last poll', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		wpHookCallbacks[
			'experimental__woocommerce_blocks-cart-set-item-quantity'
		]( CART_ITEM );
		await settleCart();
		for ( let i = 1; i < PENDING_POLL_ATTEMPTS; i++ ) {
			await advanceTimersAndFlush( PENDING_POLL_INTERVAL_MS );
		}
		// The initial check already counted as one attempt. Finishing
		// during the wait after the last attempt must leave prefetch idle.
		mockPendingQuantity.delete( CART_ITEM_KEY );
		await advanceTimersAndFlush( PENDING_POLL_INTERVAL_MS );
		await settleCart();

		expect(
			WooPayDirectCheckout.setEncryptedSessionDataAsNotPrefetched
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();
	} );

	it( 'drops the prefetched session while a removal is in flight and prefetches once it is done', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		const removal =
			wpHookCallbacks[
				'experimental__woocommerce_blocks-cart-remove-item'
			]( CART_ITEM );
		mockPendingRemoval.add( OTHER_ITEM_KEY );
		await settleCart();

		expect(
			WooPayDirectCheckout.setEncryptedSessionDataAsNotPrefetched
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		mockPendingRemoval.delete( OTHER_ITEM_KEY );
		await settleCart();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		mockPendingRemoval.delete( CART_ITEM_KEY );
		await advanceTimersAndFlush( PENDING_POLL_INTERVAL_MS );
		await removal;
		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'WooPay direct checkout cart change listeners', () => {
	const loadAsLoggedInShopper = async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			true
		);
		WooPayDirectCheckout.isUserLoggedIn.mockResolvedValue( true );

		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();
	};

	it( 'drops the prefetched session at once and prefetches again after the cart settles', async () => {
		await loadAsLoggedInShopper();

		document.body.dispatchEvent(
			new CustomEvent( 'wc-blocks_added_to_cart' )
		);

		expect(
			WooPayDirectCheckout.setEncryptedSessionDataAsNotPrefetched
		).toHaveBeenCalled();
		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [ 'from_iAPI', 'from_@wordpress/data' ] )(
		'prefetches again after a store sync event %s',
		async ( type ) => {
			await loadAsLoggedInShopper();

			window.dispatchEvent(
				new CustomEvent( 'wc-blocks_store_sync_required', {
					detail: { type },
				} )
			);
			await settleCart();

			expect(
				WooPayDirectCheckout.maybePrefetchEncryptedSessionData
			).toHaveBeenCalledTimes( 1 );
		}
	);

	it.each( [ 'added_to_cart', 'removed_from_cart' ] )(
		'prefetches again after the classic %s event',
		async ( event ) => {
			await loadAsLoggedInShopper();

			jQueryCallbacks[ event ]();
			await settleCart();

			expect(
				WooPayDirectCheckout.maybePrefetchEncryptedSessionData
			).toHaveBeenCalledTimes( 1 );
		}
	);

	it( 'prefetches once, after the events about a change stop for the settle delay', async () => {
		await loadAsLoggedInShopper();

		jQueryCallbacks.added_to_cart();
		await advanceTimersAndFlush( CART_SETTLE_DELAY_MS - 1 );
		document.body.dispatchEvent(
			new CustomEvent( 'wc-blocks_added_to_cart' )
		);
		await advanceTimersAndFlush( CART_SETTLE_DELAY_MS - 1 );

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();

		await advanceTimersAndFlush( 1 );

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).toHaveBeenCalledTimes( 1 );
	} );

	it( 'enables the redirect with the login state checked after a cart change', async () => {
		await loadAsLoggedInShopper();

		document.body.dispatchEvent(
			new CustomEvent( 'wc-blocks_added_to_cart' )
		);
		await settleCart();

		expect( WooPayDirectCheckout.isUserLoggedIn ).toHaveBeenCalledTimes(
			1
		);
		expect(
			WooPayDirectCheckout.addRedirectToWooPayEventListener
		).toHaveBeenCalledWith( true );
	} );

	it( 'does not prefetch after a cart change when third-party cookies are disabled', async () => {
		WooPayDirectCheckout.isWooPayThirdPartyCookiesEnabled.mockResolvedValue(
			false
		);
		fireEvent.load( window );
		await flushPromises();
		jest.clearAllMocks();

		document.body.dispatchEvent(
			new CustomEvent( 'wc-blocks_added_to_cart' )
		);
		await settleCart();

		expect(
			WooPayDirectCheckout.maybePrefetchEncryptedSessionData
		).not.toHaveBeenCalled();
	} );
} );
