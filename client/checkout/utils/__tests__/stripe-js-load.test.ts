/**
 * Internal dependencies
 */
import {
	settleTimeout,
	stripeJsSlowLoadMs,
	getStripeJsUnavailableMessage,
	settleWithin,
} from '../stripe-js-load';

const waitMs = 5000;

describe( 'settleWithin', () => {
	beforeEach( () => {
		jest.useFakeTimers();
	} );

	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'resolves with the value when the promise settles first', async () => {
		const stripeValue = { version: 3 };

		const result = settleWithin( Promise.resolve( stripeValue ), waitMs );

		await expect( result ).resolves.toBe( stripeValue );
	} );

	it( 'resolves with settleTimeout when the time runs out first', async () => {
		const neverSettles = new Promise( () => undefined );

		const result = settleWithin( neverSettles, waitMs );
		let isSettled = false;
		result.then( () => {
			isSettled = true;
		} );

		// Still pending just before the time runs out.
		await jest.advanceTimersByTimeAsync( waitMs - 1 );
		expect( isSettled ).toBe( false );
		await jest.advanceTimersByTimeAsync( 1 );

		await expect( result ).resolves.toBe( settleTimeout );
	} );

	it( 'rejects with the original error when the promise rejects first', async () => {
		const loadError = new Error( 'Stripe object not found' );

		const result = settleWithin( Promise.reject( loadError ), waitMs );

		await expect( result ).rejects.toBe( loadError );
	} );

	it( 'with no time left, resolves with an already settled value', async () => {
		const stripeValue = { version: 3 };
		const settled = Promise.resolve( stripeValue );
		await settled;

		const result = settleWithin( settled, 0 );

		await expect( result ).resolves.toBe( stripeValue );
	} );

	it( 'with no time left, resolves settleTimeout for a pending promise without a timer', async () => {
		const neverSettles = new Promise( () => undefined );

		const result = settleWithin( neverSettles, 0 );

		expect( jest.getTimerCount() ).toBe( 0 );
		await expect( result ).resolves.toBe( settleTimeout );
	} );

	it( 'leaves no timer behind once the promise settles', async () => {
		await settleWithin( Promise.resolve( 'done' ), waitMs );

		expect( jest.getTimerCount() ).toBe( 0 );
	} );
} );

describe( 'Stripe.js load constants', () => {
	it( 'waits five seconds before treating Stripe.js as slow', () => {
		expect( stripeJsSlowLoadMs ).toBe( 5000 );
	} );

	it( 'explains why the payment form is missing', () => {
		expect( getStripeJsUnavailableMessage() ).toBe(
			"This payment method isn't available right now. The payment form couldn't load, which can happen when an ad blocker or privacy extension is active. Please choose another payment method or refresh the page."
		);
	} );
} );
