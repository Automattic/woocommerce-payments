/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen, within } from '@testing-library/react';
import { userEvent as user } from 'jest-utils/user-event-timers';
import { getHistory, getQuery } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import { DocumentsFilters } from '../';
import { installScopedTimeouts } from 'jest-utils/browser-state';

// TODO: this is a bit of a hack as we're mocking an old version of WC, we should relook at this.
jest.mock( 'wcpay/utils/wc-settings', () => ( {
	getSetting: jest.fn( ( key ) => ( key === 'wcVersion' ? 7.8 : '' ) ),
} ) );

async function addAdvancedFilter( filter: string ) {
	await user.click( screen.getByRole( 'button', { name: /Add a Filter/i } ) );
	const timeouts = installScopedTimeouts();
	try {
		await user.click( screen.getByRole( 'button', { name: filter } ) );
		// AdvancedFilters schedules focus on the new fieldset with a zero-delay timer.
		act( () => timeouts.advanceBy( 0 ) );
		expect( screen.getByRole( 'group', { name: filter } ) ).toHaveFocus();
	} finally {
		timeouts.restore();
	}
}

function getOptions( select: HTMLElement ) {
	return within( select )
		.getAllByRole< HTMLOptionElement >( 'option' )
		.map( ( option ) => [ option.value, option.textContent ] );
}

describe( 'Documents filters', () => {
	let incomingPath: string;
	let incomingState: ReturnType< typeof getHistory >[ 'location' ][ 'state' ];

	beforeEach( async () => {
		incomingPath =
			window.location.pathname +
			window.location.search +
			window.location.hash;
		incomingState = getHistory().location.state;
		getHistory().replace( '/wp-admin/admin.php?page=wc-admin' );

		const { rerender } = render( <DocumentsFilters /> );

		// select advanced filter view
		await user.click(
			screen.getByRole( 'button', { name: /All documents/i } )
		);
		await user.click(
			screen.getByRole( 'button', { name: /Advanced filters/i } )
		);
		rerender( <DocumentsFilters /> );
	} );

	// Waiting for the microtask queue to be flushed to prevent "TypeError: Cannot read properties of null (reading 'documentElement')"
	// See https://github.com/floating-ui/floating-ui/issues/1908 and https://floating-ui.com/docs/react#testing
	afterEach( async () => {
		try {
			// eslint-disable-next-line @typescript-eslint/no-empty-function
			await act( async () => {} );
		} finally {
			getHistory().replace( incomingPath, incomingState );
		}
	} );

	describe( 'when filtering by date', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Date' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /document date filter/i,
			} );
		} );

		test( 'should filter by before', async () => {
			await user.selectOptions( ruleSelector, 'before' );

			await user.type(
				screen.getByRole( 'textbox', { name: /Choose a date/i } ),
				'04/29/2020'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().date_before ).toEqual( '2020-04-29' );
		} );

		test( 'should filter by after', async () => {
			await user.selectOptions( ruleSelector, 'after' );

			await user.type(
				screen.getByRole( 'textbox', { name: /Choose a date/i } ),
				'04/29/2020'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().date_after ).toEqual( '2020-04-29' );
		} );

		test( 'should filter by between', async () => {
			await user.selectOptions( ruleSelector, 'between' );

			const dateInputs = screen.getAllByRole( 'textbox', {
				name: /Choose a date/i,
			} );
			await user.type( dateInputs[ 0 ], '04/19/2020' );
			await user.type( dateInputs[ 1 ], '04/29/2020' );
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().date_between ).toEqual( [
				'2020-04-19',
				'2020-04-29',
			] );
		} );
	} );

	describe( 'when filtering by type', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Type' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /document type filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /document type$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'vat_invoice', 'Tax Invoice' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			// need to include $ in name, otherwise "Select a document type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', { name: /document type$/i } ),
				'vat_invoice'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().type_is ).toEqual( 'vat_invoice' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			// need to include $ in name, otherwise "Select a document type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', { name: /document type$/i } ),
				'vat_invoice'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().type_is_not ).toEqual( 'vat_invoice' );
		} );
	} );
} );
