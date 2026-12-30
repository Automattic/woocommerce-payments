/** @format */

/**
 * External dependencies
 */
import { act, render, screen, waitFor } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { dispatch, select } from '@wordpress/data';
import React from 'react';

/**
 * Internal dependencies
 */
import PaymentDetailsPage from '..';
import { store } from 'wcpay/data/charges/store';
import { overrideProperty } from 'jest-utils/browser-state';
import { registerFakeNoticesStore } from 'jest-utils/fake-notices-store';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockApiFetch = jest.mocked( apiFetch );

// What the API gives for money that the platform transferred to the merchant.
const transfer = {
	id: 'py_transfer',
	amount: 123,
	amount_captured: 123,
	amount_refunded: 0,
	application_fee_amount: null,
	balance_transaction: { amount: 123, currency: 'usd', fee: 0 },
	billing_details: { name: null, email: null, formatted_address: '' },
	captured: true,
	created: 1798617136,
	currency: 'usd',
	dispute: null,
	disputed: false,
	order: [],
	outcome: null,
	paid: true,
	payment_intent: null,
	payment_method: null,
	payment_method_details: { type: 'stripe_account', stripe_account: [] },
	refunded: false,
	refunds: { data: [] },
	status: 'succeeded',
};

const getPaths = () =>
	mockApiFetch.mock.calls.map( ( [ options ] ) => options.path );

// WordPress has this store on the page. The resolvers tell it of a failure.
registerFakeNoticesStore();

let restoreSettings: () => void;

beforeEach( () => {
	restoreSettings = overrideProperty( window, 'wcpaySettings', {
		accountStatus: { country: 'US' },
		connect: { country: 'US' },
		dateFormat: 'M j, Y',
		featureFlags: { paymentTimeline: true },
		isSubscriptionsActive: true,
		timeFormat: 'g:ia',
		zeroDecimalCurrencies: [],
	} );
} );

afterEach( () => {
	restoreSettings();
	mockApiFetch.mockReset();
} );

test( 'a transfer from the platform shows its details, and nothing of a shopper', async () => {
	mockApiFetch.mockResolvedValue( transfer );
	render( <PaymentDetailsPage query={ { id: 'py_transfer' } } /> );

	expect( await screen.findByText( 'py_transfer' ) ).toBeInTheDocument();
	expect( screen.getByText( 'Net: $1.23' ) ).toBeInTheDocument();
	expect(
		screen.getAllByRole( 'listitem' ).map( ( item ) => item.textContent )
	).toEqual( [ expect.stringMatching( /^DateDec 30, 2026/ ) ] );
	// A refund would send the money back to the platform.
	expect(
		screen.queryByRole( 'button', { name: 'Transaction actions' } )
	).not.toBeInTheDocument();
	// The timeline is the payment intent's.
	expect( getPaths() ).toEqual( [ '/wc/v3/payments/charges/py_transfer' ] );
} );

test.each( [
	[ 'charge', 'ch_failed' ],
	[ 'payment intent', 'pi_failed' ],
	[ 'order', '404' ],
] )(
	'says that the payment is not loaded when the request for the %s fails',
	async ( name, id ) => {
		// A failed request does not give an instance of Error.
		mockApiFetch.mockRejectedValue( {
			code: 'wcpay_get_charge',
			message: 'No such charge',
			data: null,
		} );
		render( <PaymentDetailsPage query={ { id } } /> );

		expect(
			await screen.findByText( 'Payment details not loaded' )
		).toBeInTheDocument();
		expect( screen.queryByText( /Net/ ) ).not.toBeInTheDocument();
	}
);

test( 'a payment stays on the page when loading it again fails', async () => {
	mockApiFetch.mockResolvedValue( { ...transfer, id: 'py_again' } );
	render( <PaymentDetailsPage query={ { id: 'py_again' } } /> );
	await screen.findByText( 'py_again' );

	mockApiFetch.mockRejectedValue( { code: 'fetch_error' } );
	act( () => {
		dispatch( store ).invalidateResolution( 'getCharge', [ 'py_again' ] );
	} );
	await waitFor( () =>
		expect( select( store ).getChargeError( 'py_again' ) ).toEqual( {
			code: 'fetch_error',
		} )
	);

	expect( await screen.findByText( 'py_again' ) ).toBeInTheDocument();
} );

test( 'says that the timeline is not loaded when only its request fails', async () => {
	mockApiFetch.mockImplementation( async ( { path } ) => {
		if ( path === '/wc/v3/payments/charges/order/77' ) {
			return { ...transfer, id: '77' };
		}
		throw { code: 'wcpay_get_timeline' };
	} );
	render( <PaymentDetailsPage query={ { id: '77' } } /> );

	expect(
		await screen.findByText( 'Error while loading timeline' )
	).toBeInTheDocument();
	expect( screen.getByText( 'Net: $1.23' ) ).toBeInTheDocument();
} );

test( 'says that the readers of a fee are not loaded when their request fails', async () => {
	mockApiFetch.mockRejectedValue( { code: 'wcpay_get_summary' } );
	render(
		<PaymentDetailsPage
			query={ {
				id: 'ch_reader',
				transaction_id: 'txn_reader',
				transaction_type: 'card_reader_fee',
			} }
		/>
	);

	expect(
		await screen.findByText( 'Readers details not loaded' )
	).toBeInTheDocument();
} );
