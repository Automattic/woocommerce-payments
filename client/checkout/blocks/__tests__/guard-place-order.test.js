/**
 * External dependencies
 */
import { createReduxStore, dispatch, register, select } from '@wordpress/data';
import { speak } from '@wordpress/a11y';
import { registerFakeNoticesStore } from 'jest-utils/fake-notices-store';

/**
 * Internal dependencies
 */
import { guardPlaceOrderUntilPaymentMethodsLoad } from '../guard-place-order';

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
			reducer: ( state = { initialized: false, active: '' }, action ) => {
				switch ( action.type ) {
					case 'SET_INITIALIZED':
						return { ...state, initialized: action.value };
					case 'SET_ACTIVE':
						return { ...state, active: action.value };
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
			},
			selectors: {
				paymentMethodsInitialized: ( state ) => state.initialized,
				getActivePaymentMethod: ( state ) => state.active,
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

	beforeEach( () => {
		jest.useFakeTimers();
		registerFakeStores();
		unsubscribe =
			guardPlaceOrderUntilPaymentMethodsLoad( WCPAY_GATEWAY_IDS );
	} );

	afterEach( () => {
		unsubscribe();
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

	it( "keeps blocking when the cart can't say whether it needs payment", () => {
		register(
			createReduxStore( 'wc/store/cart', { reducer: () => ( {} ) } )
		);

		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toEqual( {
			message:
				'The payment details are still loading. Please try again in a moment.',
			hidden: true,
		} );
	} );

	it( 'stops blocking once the payment methods have loaded', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setInitialized( true );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'stops listening once the payment methods have loaded', () => {
		dispatch( 'wc/store/payment' ).setInitialized( true );

		// Blocks never resets this, so the guard has nothing left to do.
		dispatch( 'wc/store/payment' ).setInitialized( false );
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		expect(
			select( 'wc/store/validation' ).getValidationError( ERROR_ID )
		).toBeUndefined();
	} );

	it( 'keeps holding a press that is still being validated when the payment methods load', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		dispatch( 'wc/store/payment' ).setInitialized( true );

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
		dispatch( 'wc/store/payment' ).setInitialized( true );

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

		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[
				{
					status: 'error',
					content:
						'The payment details are still loading. Please try again in a moment.',
					id: ERROR_ID,
					context: 'wc/checkout',
					isDismissible: false,
				},
			]
		);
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

	it( 'removes its notice once the payment methods have loaded', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );
		dispatch( 'wc/store/checkout' ).setStatus( 'idle' );

		dispatch( 'wc/store/payment' ).setInitialized( true );

		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'shows no notice when Place Order is pressed after the payment methods load', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setInitialized( true );
		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect( select( 'core/notices' ).getNotices( NOTICE_CONTEXT ) ).toEqual(
			[]
		);
	} );

	it( 'logs a warning when payment methods are still loading 10 s after page load', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );

		jest.advanceTimersByTime( 10000 );

		expect( console ).toHaveWarnedWith(
			'WooPayments: Place Order is on hold because WooCommerce has not finished loading the payment methods. ' +
				'A payment method may never have answered canMakePayment.'
		);
	} );

	it( 'logs nothing when the payment methods load in time', () => {
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		dispatch( 'wc/store/payment' ).setInitialized( true );

		jest.advanceTimersByTime( 10000 );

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
		jest.advanceTimersByTime( 10000 );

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
		expect( console ).toHaveWarned();
	} );

	it( 'keeps asking the shopper to wait after the wait when Stripe.js is there', () => {
		window.Stripe = jest.fn();
		dispatch( 'wc/store/payment' ).setActive( 'woocommerce_payments' );
		jest.advanceTimersByTime( 10000 );

		dispatch( 'wc/store/checkout' ).setStatus( 'before_processing' );

		expect(
			select( 'core/notices' ).getNotices( NOTICE_CONTEXT )[ 0 ].content
		).toBe(
			'The payment details are still loading. Please try again in a moment.'
		);
		expect( console ).toHaveWarned();
	} );
} );
