/**
 * External dependencies
 */
import { renderHook, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useStripeForUPE } from '../use-stripe-async';

describe( 'useStripeForUPE', () => {
	const PAYMENT_METHOD_ID = 'card';

	afterEach( () => {
		delete window.Stripe;
	} );

	it( 'returns the Stripe instance once it loads', async () => {
		const STRIPE = { elements: jest.fn() };
		const api = { getStripeForUPE: jest.fn().mockResolvedValue( STRIPE ) };

		const { result } = renderHook( () =>
			useStripeForUPE( api, PAYMENT_METHOD_ID )
		);

		await waitFor( () => expect( result.current ).toBe( STRIPE ) );
	} );

	it( 'stays null and logs when Stripe.js never loads', async () => {
		const timeoutError = new Error( 'Stripe object not found' );
		const api = {
			getStripeForUPE: jest.fn().mockRejectedValue( timeoutError ),
		};

		const { result } = renderHook( () =>
			useStripeForUPE( api, PAYMENT_METHOD_ID )
		);
		await waitFor( () =>
			expect( api.getStripeForUPE ).toHaveBeenCalledTimes( 1 )
		);
		// Waits one real tick so that a rejection nobody handled reaches Jest,
		// which fails this test, while the test is still running.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( result.current ).toBeNull();
		expect( console ).toHaveErroredWith( timeoutError );
	} );

	it( 'logs other errors while Stripe.js is still loading', async () => {
		const configError = new TypeError( 'Missing payment method config' );
		const api = {
			getStripeForUPE: jest.fn().mockRejectedValue( configError ),
		};

		const { result } = renderHook( () =>
			useStripeForUPE( api, PAYMENT_METHOD_ID )
		);
		await waitFor( () =>
			expect( console ).toHaveErroredWith( configError )
		);

		expect( result.current ).toBeNull();
	} );
} );
