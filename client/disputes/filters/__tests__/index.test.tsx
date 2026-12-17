/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen } from '@testing-library/react';
import { getHistory, getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { DisputesFilters } from '..';
import { filters } from '../config';
import { installScopedBrowserClock } from 'jest-utils/browser-state';
import { userEvent as user } from 'jest-utils/user-event-timers';
import { formatCurrencyName } from 'multi-currency/interface/functions';

// TODO: this is a bit of a hack as we're mocking an old version of WC, we should relook at this.
jest.mock( 'wcpay/utils/wc-settings', () => ( {
	getSetting: jest.fn( ( key ) => ( key === 'wcVersion' ? 7.8 : '' ) ),
} ) );

async function addCurrencyFilter( filter: string ) {
	await user.click(
		screen.getByRole( 'button', { name: /All currencies/i } )
	);
	await user.click( screen.getByRole( 'button', { name: filter } ) );
}

describe( 'Dispute filters', () => {
	let browserClock: ReturnType< typeof installScopedBrowserClock >;
	let incomingPath: string;
	let incomingState: ReturnType< typeof getHistory >[ 'location' ][ 'state' ];
	let incomingCurrencyFilter: ( typeof filters )[ 0 ];

	beforeEach( () => {
		browserClock = installScopedBrowserClock();
		incomingPath =
			window.location.pathname +
			window.location.search +
			window.location.hash;
		incomingState = getHistory().location.state;
		incomingCurrencyFilter = { ...filters[ 0 ] };
		getHistory().replace( '/wp-admin/admin.php?page=wc-admin' );
	} );

	afterEach( () =>
		browserClock.finish( () => {
			Object.assign( filters[ 0 ], incomingCurrencyFilter );
			getHistory().replace( incomingPath, incomingState );
		} )
	);

	async function addAdvancedFilter( filter: string ) {
		await user.click(
			screen.getByRole( 'button', { name: /Add a Filter/i } )
		);
		await user.click( screen.getByRole( 'button', { name: filter } ) );
		// AdvancedFilters schedules focus on the new fieldset.
		act( () => browserClock.advanceBy( 0 ) );
		expect( screen.getByRole( 'group', { name: filter } ) ).toHaveFocus();
	}

	describe( 'Needs response', () => {
		test( 'selecting the Needs response filter adds query param', async () => {
			render( <DisputesFilters /> );
			expect( getQuery().filter ).toEqual( undefined );

			// Select the Needs response filter.
			await user.click(
				screen.getByRole( 'button', { name: /All disputes/i } )
			);
			await user.click(
				screen.getByRole( 'button', { name: /Needs response/i } )
			);
			expect( getQuery().filter ).toEqual( 'awaiting_response' );
		} );

		test( 'when filter query param is awaiting_response, the Needs response filter option is selected', () => {
			getHistory().replace(
				'/wp-admin/admin.php?page=wc-admin&filter=awaiting_response'
			);
			render( <DisputesFilters /> );

			// All disputes filter option should not be selected.
			expect(
				screen.queryByRole( 'button', { name: /All disputes/i } )
			).toBeNull();

			// Needs response filter option should be selected.
			expect(
				screen.getByRole( 'button', { name: /Needs response/i } )
			).toBeInTheDocument();
		} );
	} );

	describe( 'Advanced', () => {
		beforeEach( async () => {
			const { rerender } = render( <DisputesFilters /> );

			await user.click(
				screen.getByRole( 'button', { name: /All disputes/i } )
			);
			await user.click(
				screen.getByRole( 'button', { name: /Advanced filters/i } )
			);
			rerender(
				<DisputesFilters storeCurrencies={ [ 'eur', 'usd' ] } />
			);
		} );

		describe( 'when filtering by date', () => {
			let ruleSelector: HTMLElement;

			beforeEach( async () => {
				await addAdvancedFilter( 'Disputed on date' );
				ruleSelector = screen.getByRole( 'combobox', {
					name: /dispute date filter/i,
				} );
			} );

			test( 'should filter by before', async () => {
				await user.selectOptions( ruleSelector, 'before' );

				await user.type(
					screen.getByRole( 'textbox', { name: /Choose a date/i } ),
					'04/29/2020'
				);
				await user.click(
					screen.getByRole( 'link', { name: /Filter/ } )
				);

				expect( getQuery().date_before ).toEqual( '2020-04-29' );
			} );

			test( 'should filter by after', async () => {
				await user.selectOptions( ruleSelector, 'after' );

				await user.type(
					screen.getByRole( 'textbox', { name: /Choose a date/i } ),
					'04/29/2020'
				);
				await user.click(
					screen.getByRole( 'link', { name: /Filter/ } )
				);

				expect( getQuery().date_after ).toEqual( '2020-04-29' );
			} );

			test( 'should filter by between', async () => {
				await user.selectOptions( ruleSelector, 'between' );

				const dateInputs = screen.getAllByRole( 'textbox', {
					name: /Choose a date/i,
				} );
				await user.type( dateInputs[ 0 ], '04/19/2020' );
				await user.type( dateInputs[ 1 ], '04/29/2020' );
				await user.click(
					screen.getByRole( 'link', { name: /Filter/ } )
				);

				expect( getQuery().date_between ).toEqual( [
					'2020-04-19',
					'2020-04-29',
				] );
			} );
		} );

		describe( 'when filtering by status', () => {
			let ruleSelector: HTMLElement;

			beforeEach( async () => {
				await addAdvancedFilter( 'Status' );
				ruleSelector = screen.getByRole( 'combobox', {
					name: /dispute status filter/i,
				} );
			} );

			test( 'should render all statuses', () => {
				const statusSelect = screen.getByRole( 'combobox', {
					name: /dispute status$/i,
				} ) as HTMLSelectElement;
				expect( statusSelect.options ).toMatchSnapshot();
			} );

			test( 'should filter by is', async () => {
				await user.selectOptions( ruleSelector, 'is' );

				// need to include $ in the name, otherwise "Select a dispute status filter" is also matched.
				await user.selectOptions(
					screen.getByRole( 'combobox', {
						name: /dispute status$/i,
					} ),
					'warning_needs_response'
				);
				await user.click(
					screen.getByRole( 'link', { name: /Filter/ } )
				);

				expect( getQuery().status_is ).toEqual(
					'warning_needs_response'
				);
			} );

			test( 'should filter by is_not', async () => {
				await user.selectOptions( ruleSelector, 'is_not' );

				// need to include $ in the name, otherwise "Select a dispute status filter" is also matched.
				await user.selectOptions(
					screen.getByRole( 'combobox', {
						name: /dispute status$/i,
					} ),
					'lost'
				);
				await user.click(
					screen.getByRole( 'link', { name: /Filter/ } )
				);

				expect( getQuery().status_is_not ).toEqual( 'lost' );
			} );
		} );

		describe( 'when filtering by currency', () => {
			test( 'by default, no currency filter is applied', () => {
				expect( getQuery().store_currency_is ).toEqual( undefined );
			} );

			test.each( [ 'usd', 'eur' ] )(
				'should filter by %s',
				async ( currency ) => {
					await addCurrencyFilter( formatCurrencyName( currency ) );

					expect( getQuery().store_currency_is ).toEqual( currency );
				}
			);
		} );
	} );
} );
