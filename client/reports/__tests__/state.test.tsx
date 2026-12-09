/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { ReportsTabPanel } from '../tabs';

jest.mock( '../fees', () => ( {
	FeesReport: () => <div>Fees ledger table</div>,
} ) );

jest.mock( '../balance', () => ( {
	BalanceReport: () => <div>Balance summary table</div>,
} ) );

describe( 'Reports tab states', () => {
	it( 'shows a loading status while the Fees report chunk loads and renders Fees without a group wrapper', async () => {
		render( <ReportsTabPanel tab="fees" onReload={ jest.fn() } /> );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Loading report'
		);
		expect(
			await screen.findByText( 'Fees ledger table' )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'group' ) ).not.toBeInTheDocument();
	} );

	it( 'renders the Balance report without wrapping it in a group', async () => {
		render( <ReportsTabPanel tab="balance" onReload={ jest.fn() } /> );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Loading report'
		);
		expect(
			await screen.findByText( 'Balance summary table' )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		expect( screen.queryByRole( 'group' ) ).not.toBeInTheDocument();
	} );
} );
