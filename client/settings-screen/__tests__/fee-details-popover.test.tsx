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

// DataViews 20 loads `@wordpress/components` 42, which cannot unlock the older
// `@wordpress/rich-text` that the Jest config maps every import to. On the page,
// WordPress provides one copy of each. This stand-in renders the columns the view
// asks for through `DataViews.Layout`, and only for a layout the view enables, as
// DataViews does, so the tests still check the table the popover configures.
let mockTableFailsToLoad = false;
jest.mock( 'dataviews-settings-screen', () => {
	const { createContext, useContext } = jest.requireActual( 'react' );
	type Props = {
		data: Record< string, string >[];
		fields: { id: string; label: string }[];
		view: { type: string; fields: string[] };
		defaultLayouts: Record< string, unknown >;
		children: React.ReactNode;
	};
	const Context = createContext( null );

	const MockDataViews = ( props: Props ) => {
		if ( mockTableFailsToLoad ) {
			throw new Error(
				'Loading chunk settings-screen-fee-details failed.'
			);
		}
		return (
			<Context.Provider value={ props }>
				{ props.children }
			</Context.Provider>
		);
	};

	const MockLayout = () => {
		const { data, fields, view, defaultLayouts } = useContext(
			Context
		) as Props;
		if ( view.type !== 'table' || ! ( view.type in defaultLayouts ) ) {
			return null;
		}
		return (
			<table>
				<thead>
					<tr>
						{ view.fields.map( ( id ) => (
							<th key={ id }>
								{
									fields.find( ( field ) => field.id === id )
										?.label
								}
							</th>
						) ) }
					</tr>
				</thead>
				<tbody>
					{ data.map( ( item ) => (
						<tr key={ item.id }>
							{ view.fields.map( ( id ) => (
								<td key={ id }>{ item[ id ] }</td>
							) ) }
						</tr>
					) ) }
				</tbody>
			</table>
		);
	};
	MockDataViews.Layout = MockLayout;
	return { DataViews: MockDataViews };
} );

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

	afterEach( () => {
		restoreSettings();
		mockTableFailsToLoad = false;
	} );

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
		expect( popover ).toHaveAccessibleDescription(
			'Base fee: 2.9% + $0.30 per transaction'
		);
		const table = await within( popover ).findByRole( 'table' );
		expect(
			within( table )
				.getAllByRole( 'row' )
				.map( ( row ) => row.textContent )
		).toEqual( [
			'FeeRate',
			'International payment method fee1.5%',
			'Currency conversion fee1%',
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
			'Base fee: 0.7% + £0.10 per transaction',
		],
		[
			'a discount entry that repeats the base fee',
			{
				base: baseFee,
				discount: [ { ...baseFee, discount: 0.5 } ],
			},
			'From 1.45% + $0.15',
			'Base fee: 1.45% + $0.15 per transaction',
		],
	] )(
		'shows the same base fee as the fee text for %s',
		async ( scenario, fees, feeText, description ) => {
			renderPopover( {
				...mockFees(),
				...( fees as Partial< FeeStructure > ),
			} as FeeStructure );

			expect( screen.getByText( feeText ) ).toBeInTheDocument();

			await user.click( getTrigger() );

			expect(
				await screen.findByRole( 'dialog', { name: 'Bancontact fees' } )
			).toHaveAccessibleDescription( description );
		}
	);

	it( 'lists only the additional fees that apply', async () => {
		renderPopover( mockFees( { fx: fxFee } ) );

		await user.click( getTrigger() );

		const rows = within( await screen.findByRole( 'table' ) ).getAllByRole(
			'row'
		);
		expect( rows.map( ( row ) => row.textContent ) ).toEqual( [
			'FeeRate',
			'Currency conversion fee1%',
		] );
	} );

	it( 'lists the additional fees as text when the table fails to load', async () => {
		mockTableFailsToLoad = true;
		renderPopover(
			mockFees( { additional: internationalFee, fx: fxFee } )
		);

		await user.click( getTrigger() );

		const popover = await screen.findByRole( 'dialog' );
		// The same text shows while the table loads, so wait for the failure first.
		await waitFor( () => expect( console ).toHaveErrored() );
		expect(
			within( popover ).getByText(
				'International payment method fee: 1.5%'
			)
		).toBeInTheDocument();
		expect(
			within( popover ).getByText( 'Currency conversion fee: 1%' )
		).toBeInTheDocument();
		expect(
			within( popover ).queryByRole( 'table' )
		).not.toBeInTheDocument();
	} );

	it( 'leaves out the additional fees section when only the base fee applies', async () => {
		renderPopover( mockFees() );

		await user.click( getTrigger() );

		const popover = await screen.findByRole( 'dialog' );
		expect(
			within( popover ).queryByText( 'Additional fees that may apply' )
		).not.toBeInTheDocument();
		expect(
			within( popover ).queryByRole( 'table' )
		).not.toBeInTheDocument();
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
