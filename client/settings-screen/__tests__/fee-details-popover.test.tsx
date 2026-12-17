/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import user from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import FeeDetailsPopover from '../fee-details-popover';
import type { BaseFee, FeeStructure } from 'wcpay/types/fees';
import { overrideProperty } from 'jest-utils/browser-state';

const baseFee: BaseFee = {
	percentage_rate: 0.029,
	fixed_rate: 30,
	currency: 'USD',
};
const internationalFee: BaseFee = {
	percentage_rate: 0.015,
	fixed_rate: 0,
	currency: 'USD',
};
const fxFee: BaseFee = {
	percentage_rate: 0.01,
	fixed_rate: 0,
	currency: 'USD',
};
const noFee: BaseFee = { percentage_rate: 0, fixed_rate: 0, currency: 'USD' };

const mockFees = ( {
	additional = noFee,
	fx = noFee,
}: Partial< FeeStructure > = {} ): FeeStructure => ( {
	base: baseFee,
	discount: [],
	additional,
	fx,
} );

const renderPopover = ( fees: FeeStructure ) =>
	render( <FeeDetailsPopover fees={ fees } methodLabel="Bancontact" /> );

const getTrigger = () =>
	screen.getByRole( 'button', { name: 'Fee details for Bancontact' } );

/** Each fee in the popover as "name: amount", in order. */
const getFeeRows = ( popover: HTMLElement ) => {
	const amounts = within( popover ).getAllByRole( 'definition' );
	return within( popover )
		.getAllByRole( 'term' )
		.map(
			( term, index ) =>
				`${ term.textContent }: ${ amounts[ index ].textContent }`
		);
};

describe( 'FeeDetailsPopover', () => {
	let restoreSettings: () => void;

	beforeEach( () => {
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			accountStatus: { country: 'US' },
			connect: { country: 'US' },
			zeroDecimalCurrencies: [],
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
				GB: {
					code: 'GBP',
					symbol: '£',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
		} );
	} );

	afterEach( () => restoreSettings() );

	it( 'shows the base fee next to a button that names the payment method', () => {
		renderPopover( mockFees() );

		expect( screen.getByText( 'From 2.9% + $0.30' ) ).toBeInTheDocument();
		expect( getTrigger() ).toBeInTheDocument();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'opens the fee breakdown on click', async () => {
		renderPopover(
			mockFees( { additional: internationalFee, fx: fxFee } )
		);

		await user.click( getTrigger() );

		const popover = await screen.findByRole( 'dialog', {
			name: 'Bancontact fees',
		} );
		expect( getFeeRows( popover ) ).toEqual( [
			'Base fee: 2.9% + $0.30',
			'International payment method fee: 1.5%',
			'Currency conversion fee: 1%',
		] );
		expect(
			within( popover ).getByRole( 'heading', {
				name: 'Additional fees that may apply',
			} )
		).toBeInTheDocument();
		expect(
			within( popover ).getByRole( 'link', { name: /Learn more/ } )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/fees/#united-states'
		);
	} );

	it.each( [
		[
			'custom pricing in another currency',
			{
				base: {
					percentage_rate: 0.014,
					fixed_rate: 20,
					currency: 'gbp',
				},
				discount: [ { percentage_rate: 0.007, fixed_rate: 10 } ],
			},
			'From 0.7% + £0.10',
			'Base fee: 0.7% + £0.10',
		],
		[
			'a discount entry that repeats the base fee',
			{
				base: baseFee,
				discount: [ { ...baseFee, discount: 0.5 } ],
			},
			'From 1.45% + $0.15',
			'Base fee: 1.45% + $0.15',
		],
	] )(
		'shows the same base fee as the fee text for %s',
		async ( scenario, fees, feeText, baseFeeRow ) => {
			renderPopover( {
				...mockFees(),
				...( fees as Partial< FeeStructure > ),
			} as FeeStructure );

			expect( screen.getByText( feeText ) ).toBeInTheDocument();

			await user.click( getTrigger() );

			expect(
				getFeeRows(
					await screen.findByRole( 'dialog', {
						name: 'Bancontact fees',
					} )
				)[ 0 ]
			).toBe( baseFeeRow );
		}
	);

	it( 'lists only the additional fees that apply', async () => {
		renderPopover( mockFees( { fx: fxFee } ) );

		await user.click( getTrigger() );

		expect( getFeeRows( await screen.findByRole( 'dialog' ) ) ).toEqual( [
			'Base fee: 2.9% + $0.30',
			'Currency conversion fee: 1%',
		] );
	} );

	it( 'leaves out the additional fees section when only the base fee applies', async () => {
		renderPopover( mockFees() );

		await user.click( getTrigger() );

		const popover = await screen.findByRole( 'dialog' );
		expect(
			within( popover ).queryByText( 'Additional fees that may apply' )
		).not.toBeInTheDocument();
		expect( getFeeRows( popover ) ).toEqual( [ 'Base fee: 2.9% + $0.30' ] );
	} );

	// Where focus lands on open is checked in a browser, not here: jsdom never finishes Base UI's
	// open transition, so focus stays on the button even when the popover moves it.
	it.each( [ 'Enter', ' ' ] )(
		'opens with the keyboard (%p), closes with Escape and returns focus to the button',
		async ( key ) => {
			renderPopover( mockFees( { fx: fxFee } ) );

			await user.tab();
			expect( getTrigger() ).toHaveFocus();
			await user.keyboard( key === ' ' ? '[Space]' : `{${ key }}` );

			const popover = await screen.findByRole( 'dialog', {
				name: 'Bancontact fees',
			} );
			// Move focus into the popover, so the check below proves Escape returns it.
			const link = within( popover ).getByRole( 'link', {
				name: /Learn more/,
			} );
			act( () => link.focus() );
			expect( link ).toHaveFocus();

			// Focus moving back to the button updates its tooltip, and user-event 13 does not wrap
			// its events in act().
			act( () => user.keyboard( '{Escape}' ) );

			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
			await waitFor( () => expect( getTrigger() ).toHaveFocus() );
		}
	);
} );
