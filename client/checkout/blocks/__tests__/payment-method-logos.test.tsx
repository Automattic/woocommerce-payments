/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { setupUserWithFakeTimers } from 'jest-utils/user-event-timers';
import { PaymentMethodsLogos } from '../payment-methods-logos';

const mockPaymentMethods = [
	{ name: 'Visa', component: 'visa.png' },
	{ name: 'MasterCard', component: 'mastercard.png' },
	{ name: 'PayPal', component: 'paypal.png' },
	{ name: 'Amex', component: 'amex.png' },
	{ name: 'Discover', component: 'discover.png' },
];

function renderLogos( maxElements: number ) {
	render(
		<>
			<input id="payment-method" type="radio" tabIndex={ -1 } />
			<label htmlFor="payment-method" style={ { paddingRight: '8px' } }>
				<PaymentMethodsLogos
					maxElements={ maxElements }
					paymentMethods={ mockPaymentMethods }
				/>
			</label>
		</>
	);
}

describe( 'PaymentMethodsLogos', () => {
	beforeEach( () => {
		jest.replaceProperty( window, 'innerWidth', 1024 );
	} );

	afterEach( () => {
		jest.restoreAllMocks();
	} );

	it( 'displays the first three logos when there is overflow', () => {
		renderLogos( 3 );

		expect(
			screen
				.getAllByRole( 'img' )
				.map( ( logo ) => logo.getAttribute( 'alt' ) )
		).toStrictEqual( [ 'Visa', 'MasterCard', 'PayPal' ] );
	} );

	it( 'shows the number of hidden brands in the closed overflow control', () => {
		renderLogos( 3 );

		expect(
			screen.getByRole( 'button', {
				name: 'Visa MasterCard PayPal + 2',
				expanded: false,
			} )
		).toBeVisible();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	describe( 'overflow interaction', () => {
		afterEach( () => {
			jest.useRealTimers();
		} );

		it.each( [ 'click', 'keyboard' ] )(
			'opens the visible overflow dialog with %s',
			async ( interaction ) => {
				const user = setupUserWithFakeTimers();
				renderLogos( 3 );
				const button = screen.getByRole( 'button', {
					name: 'Visa MasterCard PayPal + 2',
				} );

				if ( interaction === 'click' ) {
					await user.click( button );
				} else {
					await user.tab();

					expect( button ).toHaveFocus();
					await user.keyboard( '{Enter}' );
				}
				act( () => jest.advanceTimersToNextFrame() );

				const dialog = screen.getByRole( 'dialog', {
					name: 'Supported Credit Card Brands',
				} );
				expect( dialog ).toBeVisible();
				expect( button ).toHaveAttribute( 'aria-expanded', 'true' );
				expect(
					within( dialog )
						.getAllByRole( 'img' )
						.map( ( logo ) => logo.getAttribute( 'alt' ) )
				).toStrictEqual( [ 'Amex', 'Discover' ] );
			}
		);
	} );

	it( 'shows all five brands when there is enough room', () => {
		renderLogos( 10 );

		expect( screen.queryByRole( 'button' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( /^\+\s*\d+$/ ) ).not.toBeInTheDocument();
		expect(
			screen
				.getAllByRole( 'img' )
				.map( ( logo ) => logo.getAttribute( 'alt' ) )
		).toStrictEqual( [
			'Visa',
			'MasterCard',
			'PayPal',
			'Amex',
			'Discover',
		] );
	} );

	it( 'keeps the popover closed when a logo is clicked and all brands fit', async () => {
		renderLogos( 10 );

		await userEvent.click( screen.getByRole( 'img', { name: 'Visa' } ) );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );
} );
