/* eslint-disable testing-library/no-unnecessary-act */
/**
 * External dependencies
 */
import { renderHook, act, waitFor } from '@testing-library/react';
import { dispatch, select } from '@wordpress/data';
import { registerFakeNoticesStore } from 'jest-utils/fake-notices-store';

/**
 * Internal dependencies
 */
import {
	usePaymentFailHandler,
	useFingerprint,
	useIsStripeJsSlow,
	useStripeJsLoadGuard,
} from '../hooks';
import { useStripeForUPE } from 'wcpay/hooks/use-stripe-async';
import * as fingerprintModule from '../../utils/fingerprint';
// import { act } from '@testing-library/react';

describe( 'usePaymentFailHandler', () => {
	let mockOnCheckoutFail;
	let mockEmitResponse;

	beforeEach( () => {
		mockOnCheckoutFail = jest.fn();
		mockEmitResponse = {
			noticeContexts: {
				PAYMENTS: 'payments_context',
			},
		};
	} );

	it( 'should return the correct failure response checkout processor payment failure', () => {
		const errorMessage = 'Your card was declined.';
		const paymentDetails = {
			errorMessage: errorMessage,
		};

		renderHook( () =>
			usePaymentFailHandler( mockOnCheckoutFail, mockEmitResponse )
		);

		expect( mockOnCheckoutFail ).toHaveBeenCalled();
		const failureResponse = mockOnCheckoutFail.mock.calls[ 0 ][ 0 ]( {
			processingResponse: { paymentDetails },
		} );

		expect( failureResponse ).toEqual( {
			type: 'failure',
			message: errorMessage,
			messageContext: 'payments_context',
		} );
	} );

	it.each( [
		[ 'an empty error message', { paymentDetails: { errorMessage: '' } } ],
		[
			'a blank error message',
			{ paymentDetails: { errorMessage: '   ' } },
		],
		[
			'a non-string error message',
			{ paymentDetails: { errorMessage: 42 } },
		],
		[ 'no error message', { paymentDetails: {} } ],
		[ 'empty payment details', { paymentDetails: [] } ],
		[ 'no payment details', {} ],
		[ 'no processing response', null ],
	] )(
		'should fall back to the default Blocks notice when there is %s',
		( _, processingResponse ) => {
			renderHook( () =>
				usePaymentFailHandler( mockOnCheckoutFail, mockEmitResponse )
			);

			const failHandler = mockOnCheckoutFail.mock.calls[ 0 ][ 0 ];

			expect( failHandler( { processingResponse } ) ).toBe( true );
		}
	);

	it( 'should remove the observer on unmount', () => {
		const unsubscribe = jest.fn();
		mockOnCheckoutFail.mockReturnValue( unsubscribe );

		const { unmount } = renderHook( () =>
			usePaymentFailHandler( mockOnCheckoutFail, mockEmitResponse )
		);
		unmount();

		expect( unsubscribe ).toHaveBeenCalledTimes( 1 );
	} );
} );

describe( 'useFingerprint', () => {
	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'should return fingerprint', async () => {
		const mockVisitorId = 'test-visitor-id';
		const mockGetFingerprint = jest
			.fn()
			.mockResolvedValue( { visitorId: mockVisitorId } );

		jest.spyOn( fingerprintModule, 'getFingerprint' ).mockImplementation(
			mockGetFingerprint
		);

		let hook;

		await act( async () => {
			hook = renderHook( () => useFingerprint() );
		} );

		const [ fingerprint, error ] = hook.result.current;

		expect( mockGetFingerprint ).toHaveBeenCalledTimes( 1 );
		expect( fingerprint ).toBe( mockVisitorId );
		expect( error ).toBeNull();
	} );

	it( 'should handle errors when getting fingerprint fails', async () => {
		const mockError = new Error( 'Test error' );
		const mockGetFingerprint = jest.fn().mockRejectedValue( mockError );

		jest.spyOn( fingerprintModule, 'getFingerprint' ).mockImplementation(
			mockGetFingerprint
		);

		let hook;

		await act( async () => {
			hook = renderHook( () => useFingerprint() );
		} );

		const [ fingerprint, error ] = hook.result.current;

		expect( mockGetFingerprint ).toHaveBeenCalledTimes( 1 );
		expect( fingerprint ).toBe( '' );
		expect( error ).toBe( mockError.message );
	} );

	it( 'should use generic error message when error has no message', async () => {
		const mockGetFingerprint = jest.fn().mockRejectedValue( {} );

		jest.spyOn( fingerprintModule, 'getFingerprint' ).mockImplementation(
			mockGetFingerprint
		);

		let hook;

		await act( async () => {
			hook = renderHook( () => useFingerprint() );
		} );

		const [ fingerprint, error ] = hook.result.current;

		expect( mockGetFingerprint ).toHaveBeenCalledTimes( 1 );
		expect( fingerprint ).toBe( '' );
		expect( error ).toBe(
			'An error was encountered when preparing the payment form. Please try again later.'
		);
	} );
} );

describe( 'useIsStripeJsSlow', () => {
	const STRIPE = { elements: jest.fn() };

	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'is false while Stripe has been missing for under 5 s', () => {
		const { result } = renderHook( () => useIsStripeJsSlow( null ) );

		act( () => {
			jest.advanceTimersByTime( 4999 );
		} );

		expect( result.current ).toBe( false );
	} );

	it( 'turns true once Stripe has been missing for 5 s', () => {
		const { result } = renderHook( () => useIsStripeJsSlow( null ) );

		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		expect( result.current ).toBe( true );
	} );

	it( 'turns false again when Stripe arrives late', () => {
		const { result, rerender } = renderHook(
			( { stripe } ) => useIsStripeJsSlow( stripe ),
			{ initialProps: { stripe: null } }
		);
		act( () => {
			jest.advanceTimersByTime( 5000 );
		} );

		rerender( { stripe: STRIPE } );

		expect( result.current ).toBe( false );
	} );

	it( 'counts the 5 s from page load, not from when the fields mount', () => {
		// Blocks can take seconds to list the payment methods.
		jest.advanceTimersByTime( 4000 );
		const { result } = renderHook( () => useIsStripeJsSlow( null ) );

		act( () => {
			jest.advanceTimersByTime( 1000 );
		} );

		expect( result.current ).toBe( true );
	} );

	it( 'turns true right away when the fields mount after 5 s', () => {
		jest.advanceTimersByTime( 6000 );
		const { result } = renderHook( () => useIsStripeJsSlow( null ) );

		act( () => {
			jest.advanceTimersByTime( 0 );
		} );

		expect( result.current ).toBe( true );
	} );

	it( 'never turns true when Stripe is there from the start', () => {
		const { result } = renderHook( () => useIsStripeJsSlow( STRIPE ) );

		act( () => {
			jest.advanceTimersByTime( 10000 );
		} );

		expect( result.current ).toBe( false );
	} );
} );

describe( 'useStripeJsLoadGuard with the real useStripeForUPE', () => {
	const PAYMENT_ERROR = {
		id: 'wc-payment-error',
		context: 'wc/checkout/payments',
	};

	beforeEach( () => {
		registerFakeNoticesStore();
		dispatch( 'core/notices' ).createErrorNotice(
			'The payment details are still loading. Please try again in a moment.',
			PAYMENT_ERROR
		);
	} );

	// useStripeForUPE always starts without Stripe, so every mount goes from
	// missing to loaded. With no refused press, that clears nothing.
	it( 'leaves the payment error alone when an active method mounts after Stripe.js loaded', async () => {
		const api = { getStripeForUPE: jest.fn().mockResolvedValue( {} ) };

		renderHook( () =>
			useStripeJsLoadGuard( useStripeForUPE( api, 'card' ), {
				isActive: true,
				onPaymentSetup: jest.fn( () => jest.fn() ),
			} )
		);

		await waitFor( () => expect( api.getStripeForUPE ).toHaveBeenCalled() );
		await act( async () => {} );
		expect(
			select( 'core/notices' ).getNotices( 'wc/checkout/payments' )
		).toHaveLength( 1 );
	} );

	it( 'lets Place Order through for an inactive method while Stripe.js loads', () => {
		const api = {
			getStripeForUPE: jest.fn( () => new Promise( () => {} ) ),
		};
		let paymentSetupObserver;
		const onPaymentSetup = jest.fn( ( observer ) => {
			paymentSetupObserver = observer;
			return jest.fn();
		} );

		renderHook( () =>
			useStripeJsLoadGuard( useStripeForUPE( api, 'card' ), {
				isActive: false,
				onPaymentSetup,
			} )
		);

		expect( paymentSetupObserver() ).toBeUndefined();
	} );
} );
