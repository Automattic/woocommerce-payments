/* eslint-disable testing-library/no-unnecessary-act */
/**
 * External dependencies
 */
import { renderHook, act } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { usePaymentFailHandler, useFingerprint } from '../hooks';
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
