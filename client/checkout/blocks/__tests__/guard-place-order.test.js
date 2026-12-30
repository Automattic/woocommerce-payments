/**
 * External dependencies
 */
import { useEffect } from 'react';
import { render } from '@testing-library/react';
import {
	createReduxStore,
	dispatch,
	register,
	select,
	subscribe,
} from '@wordpress/data';
import { speak } from '@wordpress/a11y';
import { registerFakeNoticesStore } from 'jest-utils/fake-notices-store';
import { createFakePaymentEvents } from 'jest-utils/fake-payment-events';

/**
 * Internal dependencies
 */
import {
	guardPlaceOrderUntilPaymentMethodsLoad,
	registerPlaceOrderCheck,
	startPlaceOrderGuardOnCheckoutBlock,
} from '../guard-place-order';
import { usePlaceOrderCheck } from '../use-place-order-check';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );

const WCPAY_GATEWAY_IDS = [
	'woocommerce_payments',
	'woocommerce_payments_alipay',
];
const ERROR_ID = 'wcpay-payment-methods-loading';
const NOTICE_CONTEXT = 'wc/checkout';

// Minimal stand-ins for the WooCommerce Blocks and notices stores the guard
// reads and writes. Blocks owns the real ones; only their public selectors and
// actions are modelled here.
const registerFakeStores = () => {
	register(
		createReduxStore( 'wc/store/payment', {
			reducer: (
				state = { initialized: false, active: '', savedToken: '' },
				action
			) => {
				switch ( action.type ) {
					case 'SET_INITIALIZED':
						return { ...state, initialized: action.value };
					case 'SET_ACTIVE':
						return { ...state, active: action.value };
					case 'SET_SAVED_TOKEN':
						return { ...state, savedToken: action.value };
					default:
						return state;
				}
			},
			actions: {
				setInitialized: ( value ) => ( {
					type: 'SET_INITIALIZED',
					value,
				} ),
				setActive: ( value ) => ( { type: 'SET_ACTIVE', value } ),
				setSavedToken: ( value ) => ( {
					type: 'SET_SAVED_TOKEN',
					value,
				} ),
			},
			selectors: {
				paymentMethodsInitialized: ( state ) => state.initialized,
				getActivePaymentMethod: ( state ) => state.active,
				getActiveSavedToken: ( state ) => state.savedToken,
			},
		} )
	);
	register(
		createReduxStore( 'wc/store/cart', {
			reducer: ( state = { needsPayment: true }, action ) =>
				action.type === 'SET_NEEDS_PAYMENT'
					? { needsPayment: action.value }
					: state,
			actions: {
				setNeedsPayment: ( value ) => ( {
					type: 'SET_NEEDS_PAYMENT',
					value,
				} ),
			},
			selectors: {
				getCartData: ( state ) => state,
			},
		} )
	);
	register(
		createReduxStore( 'wc/store/checkout', {
			reducer: ( state = { status: 'idle' }, action ) =>
				action.type === 'SET_STATUS' ? { status: action.value } : state,
			actions: {
				setStatus: ( value ) => ( { type: 'SET_STATUS', value } ),
			},
			selectors: {
				isBeforeProcessing: ( state ) =>
					state.status === 'before_processing',
			},
		} )
	);
	register(
		createReduxStore( 'wc/store/validation', {
			reducer: ( state = {}, action ) => {
				switch ( action.type ) {
					case 'SET_ERRORS':
						return { ...state, ...action.errors };
					case 'CLEAR_ERROR': {
						const { [ action.id ]: removed, ...rest } = state;
						return rest;
					}
					default:
						return state;
				}
			},
			actions: {
				setValidationErrors: ( errors ) => ( {
					type: 'SET_ERRORS',
					errors,
				} ),
				clearValidationError: ( id ) => ( { type: 'CLEAR_ERROR', id } ),
			},
			selectors: {
				getValidationError: ( state, id ) => state[ id ],
			},
		} )
	);
	registerFakeNoticesStore();
};

describe( 'guardPlaceOrderUntilPaymentMethodsLoad', () => {
	let unsubscribe;
	let unmountFields;

	// What Blocks does once the skeleton is gone: our payment fields mount.
	const mountFields = ( gatewayId = 'woocommerce_payments' ) => {
		unmountFields.push( registerPlaceOrderCheck( gatewayId ) );
	};
	const loadPaymentMethods = () => {
		dispatch( 'wc/store/payment' ).setInitialized( true );
		mountFields();
	};

	beforeEach( () => {
		jest.useFakeTimers();
		registerFakeStores();
		unmountFields = [];
		unsubscribe =
			guardPlaceOrderUntilPaymentMethodsLoad( WCPAY_GATEWAY_IDS );
	} );

	afterEach( () => {
		unsubscribe();
		unmountFields.forEach( ( unmount ) => unmount() );
		jest.useRealTimers();
		jest.clearAllMocks();
		delete window.Stripe;
	} );

	it( 'blocks Place Order while payment methods load and a WooPayments method is active', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toEqual( {
			message:
				'The payment details are still loading. Please try again in a moment.',
			hidden: true,
		} );
	} );

	it( 'blocks right away when a WooPayments method is already active as it starts', () => {
		unsubscribe();
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		unsubscribe =
			guardPlaceOrderUntilPaymentMethodsLoad( WCPAY_GATEWAY_IDS );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toEqual( {
			message:
				'The payment details are still loading. Please try again in a moment.',
			hidden: true,
		} );
	} );

	it( 'leaves Place Order alone while another payment method is active', () => {
		dispatch( 'wc/store/payment' ).setActive( 'cheque' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'leaves Place Order alone when the cart needs no payment', () => {
		dispatch( 'wc/store/cart' ).setNeedsPayment( false );
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'stops blocking once the payment methods have loaded and the fields have mounted', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		loadPaymentMethods();

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'keeps blocking after the payment methods load until the fields mount', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		// Blocks keeps the methods behind its skeleton for a while longer.
		dispatch( 'wc/store/payment' ).setInitialized( true );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toMatchObject( { hidden: true } );
	} );

	it( 'keeps blocking when another WooPayments method has fields mounted', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setInitialized( true );

		mountFields( 'woocommerce_payments_alipay' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toMatchObject( { hidden: true } );
	} );

	it( 'keeps blocking a saved card after the payment methods load until its handler mounts', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setSavedToken( '7' );

		// SavedTokenHandler, which adds the fraud prevention token, is still
		// behind Blocks' skeleton.
		dispatch( 'wc/store/payment' ).setInitialized( true );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toMatchObject( { hidden: true } );
	} );

	it( 'stops blocking a saved card once its handler mounts', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setSavedToken( '7' );

		loadPaymentMethods();

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'blocks when Blocks switches to a WooPayments method after the payment methods load', () => {
		dispatch( 'wc/store/payment' ).setInitialized( true );

		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toMatchObject( { hidden: true } );
	} );

	it( 'stops listening once the fields have mounted', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		loadPaymentMethods();

		// The new method's fields bring their own checks from here on.
		dispatch( 'wc/store/payment' ).setActive(
			'woocommerce_payments_alipay'
		);

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'keeps holding a press that is still being validated when the fields mount', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		loadPaymentMethods();

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toEqual( {
			message:
				'The payment details are still loading. Please try again in a moment.',
			hidden: true,
		} );
	} );

	it( 'releases once Blocks has rejected the held press', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		loadPaymentMethods();

		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'stops blocking when the shopper switches to another payment method', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		dispatch( 'wc/store/payment' ).setActive( 'cheque' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'tells the shopper to wait when they press Place Order too early', () => {
		dispatch( 'wc/store/payment' ).setActive(
			'woocommerce_payments_alipay'
		);
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		const notices = select( 'core/notices' ).getNotices( NOTICE_CONTEXT );
		expect( notices ).toHaveLength( 1 );
		expect( notices[ 0 ] ).toMatchObject( {
			content:
				'The payment details are still loading. Please try again in a moment.',
			id: ERROR_ID,
			context: 'wc/checkout',
			isDismissible: false,
		} );
	} );

	it( 'leaves the first press to the notice and announces nothing extra', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'announces the message again when Place Order is pressed again', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect( speak ).toHaveBeenCalledWith(
			'The payment details are still loading. Please try again in a moment.',
			'assertive'
		);
		expect(
			select( 'core/notices' ).getNotices( NOTICE_CONTEXT )
		).toHaveLength( 1 );
	} );

	it( 'removes its notice once the fields have mounted', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		loadPaymentMethods();

		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'tells screen reader users the form loaded once a held press can go through', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		loadPaymentMethods();

		expect( speak ).toHaveBeenCalledWith(
			'The payment form has loaded.',
			'polite'
		);
	} );

	it( 'lets Place Order go only once Blocks takes up the observer of a check registered with usePlaceOrderCheck', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setInitialized( true );
		const { PaymentEvents, getCommittedObservers } =
			createFakePaymentEvents();
		let committedObserversAtRelease;
		const stopWatching = subscribe( () => {
			const isHeld = select( 'wc/store/validation' ).getValidationError(
				ERROR_ID
			);
			if ( ! isHeld && committedObserversAtRelease === undefined ) {
				committedObserversAtRelease = getCommittedObservers().length;
			}
		} );
		const Fields = ( { onPaymentSetup } ) => {
			const markObserverRegistered = usePlaceOrderCheck(
				'woocommerce_payments'
			);
			useEffect( () => {
				const removeObserver = onPaymentSetup( () => true );
				markObserverRegistered();
				return removeObserver;
			}, [ onPaymentSetup, markObserverRegistered ] );
			return null;
		};

		try {
			render(
				<PaymentEvents>
					{ ( onPaymentSetup ) => (
						<Fields onPaymentSetup={ onPaymentSetup } />
					) }
				</PaymentEvents>
			).unmount();
		} finally {
			stopWatching();
		}

		expect( committedObserversAtRelease ).toBe( 1 );
	} );

	it( 'announces nothing when only the Stripe.js wait check takes over a held press', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		dispatch( 'wc/store/payment' ).setInitialized( true );
		unmountFields.push(
			registerPlaceOrderCheck( 'woocommerce_payments', {
				waitsForStripeJs: true,
			} )
		);

		expect( speak ).not.toHaveBeenCalled();
		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'announces nothing when the fields mount without a held press', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		loadPaymentMethods();

		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'announces nothing when the shopper switches to another method after a held press', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		dispatch( 'wc/store/payment' ).setActive( 'cheque' );

		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'announces nothing when the cart stops needing payment after a held press', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		dispatch( 'wc/store/cart' ).setNeedsPayment( false );

		expect( speak ).not.toHaveBeenCalled();
	} );

	it( 'shows no notice when Place Order is pressed after the fields mount', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		loadPaymentMethods();
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'logs a warning when payment methods are still loading 15 s after page load', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		jest.advanceTimersByTime( 14999 );
		expect( console ).not.toHaveWarned();
		jest.advanceTimersByTime( 1 );

		expect( console ).toHaveWarnedWith(
			'WooPayments: Place Order is on hold because WooCommerce has not finished loading the payment methods. ' +
				'A payment method may never have answered canMakePayment.'
		);
	} );

	it( 'logs nothing when the payment methods load in time', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		loadPaymentMethods();

		jest.advanceTimersByTime( 15000 );

		expect( console ).not.toHaveWarned();
	} );

	it( 'lifts its hold and notice when unsubscribed while holding', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		unsubscribe();

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'logs nothing after the guard is unsubscribed', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		unsubscribe();
		jest.advanceTimersByTime( 15000 );

		expect( console ).not.toHaveWarned();
	} );

	it( 'explains that the payment form could not load once the wait is over without Stripe.js', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		jest.advanceTimersByTime( 10000 );

		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect(
			select( 'core/notices' ).getNotices( NOTICE_CONTEXT )[ 0 ].content
		).toBe(
			"This payment method isn't available right now. " +
				"The payment form couldn't load, which can happen when an ad blocker or privacy extension is active. " +
				'Please choose another payment method or refresh the page.'
		);
	} );

	it( 'asks the shopper to refresh when the payment methods never finish loading', () => {
		window.Stripe = jest.fn();
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		jest.advanceTimersByTime( 15000 );

		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect(
			select( 'core/notices' ).getNotices( NOTICE_CONTEXT )[ 0 ].content
		).toBe(
			"Checkout couldn't finish loading the payment options. Please refresh the page or contact the store."
		);
		expect( console ).toHaveWarned();
	} );

	it( 'keeps asking the shopper to wait until 15 s after page load, while the express checks may still be waiting', () => {
		window.Stripe = jest.fn();
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		jest.advanceTimersByTime( 14999 );

		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect(
			select( 'core/notices' ).getNotices( NOTICE_CONTEXT )[ 0 ].content
		).toBe(
			'The payment details are still loading. Please try again in a moment.'
		);
	} );

	it( 'keeps asking the shopper to wait after 15 s when only the fields are left to mount', () => {
		window.Stripe = jest.fn();
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setInitialized( true );
		jest.advanceTimersByTime( 15000 );

		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect(
			select( 'core/notices' ).getNotices( NOTICE_CONTEXT )[ 0 ].content
		).toBe(
			'The payment details are still loading. Please try again in a moment.'
		);
		expect( console ).toHaveWarned();
	} );
} );

describe( 'startPlaceOrderGuardOnCheckoutBlock', () => {
	const PAYMENT_METHODS_CONFIG = {
		card: { gatewayId: 'woocommerce_payments' },
		alipay: { gatewayId: 'woocommerce_payments_alipay' },
	};
	let stop;

	beforeEach( () => {
		jest.useFakeTimers();
		registerFakeStores();
	} );

	afterEach( () => {
		stop?.();
		stop = null;
		document.body.innerHTML = '';
		jest.useRealTimers();
	} );

	it( 'guards every configured WooPayments method on the Checkout block', () => {
		document.body.innerHTML =
			'<div data-block-name="woocommerce/checkout"></div>';

		stop = startPlaceOrderGuardOnCheckoutBlock( PAYMENT_METHODS_CONFIG );
		dispatch( 'wc/store/payment' ).setActive(
			'woocommerce_payments_alipay'
		);

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toMatchObject( { hidden: true } );
	} );

	it( 'does not start without the Checkout block', () => {
		document.body.innerHTML =
			'<div data-block-name="woocommerce/cart"></div>';

		stop = startPlaceOrderGuardOnCheckoutBlock( PAYMENT_METHODS_CONFIG );
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		expect( stop ).toBeNull();
		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );
} );
