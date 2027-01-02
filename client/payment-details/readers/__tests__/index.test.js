/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { getHistory } from '@woocommerce/navigation';

/**
 * Internal dependencies
 */
import PaymentCardReaderChargeDetails from '../';
import {
	installScopedBrowserClock,
	overrideProperty,
} from 'jest-utils/browser-state';

jest.mock( 'wcpay/data/card-readers', () => ( {
	useCardReaderStats: jest.fn(),
} ) );

jest.mock( '@woocommerce/csv-export', () => {
	const actualModule = jest.requireActual( '@woocommerce/csv-export' );

	return {
		...actualModule,
		downloadCSVFile: jest.fn(),
	};
} );

const readerStore = jest.requireMock( 'wcpay/data/card-readers' );
const csvExport = jest.requireMock( '@woocommerce/csv-export' );
const mockUseCardReaderStats = jest.fn();
const activeReader = {
	reader_id: 1,
	count: 3,
	status: 'active',
	fee: { amount: 300, currency: 'usd' },
};
const inactiveReader = {
	reader_id: 2,
	count: 1,
	status: 'inactive',
	fee: { amount: 0, currency: 'usd' },
};
const reportSearch = '?page=wc-admin&path=%2Fpayments%2Freaders&per_page=25';
const exportDate = new Date( '2026-01-16T00:30:00Z' );

function renderReaderReport( readers ) {
	mockUseCardReaderStats.mockReturnValue( {
		readers,
		chargeError: false,
		isLoading: false,
	} );

	render(
		<PaymentCardReaderChargeDetails
			chargeId="mock_charge_id"
			transactionId="mock_transaction_id"
		/>
	);
}

function expectNamedReaderTable() {
	expect(
		screen.getByRole( 'heading', { name: 'Card readers' } )
	).toBeVisible();
	const columnMenu = screen.getByRole( 'button', {
		name: 'Choose which values to display',
	} );
	expect( columnMenu ).toBeVisible();
	expect( columnMenu ).toBeEnabled();
	expect( columnMenu ).toHaveAttribute( 'aria-expanded', 'false' );

	const report = screen.getByRole( 'group', { name: 'Card readers' } );
	const table = within( report ).getByRole( 'table', {
		name: 'Card readers',
	} );
	expect( table ).toBeVisible();
	expect( table.caption ).toBeInTheDocument();
	const labelIds = ( report.getAttribute( 'aria-labelledby' ) ?? '' ).split(
		/\s+/
	);
	expect( labelIds.map( ( id ) => document.getElementById( id ) ) ).toContain(
		table.caption
	);

	const headers = within( table ).getAllByRole( 'columnheader' );
	const expectedHeaders = [ 'Reader id', 'Status', 'Transactions', 'Fee' ];
	expect(
		headers.map( ( header ) => header.textContent.trim() )
	).toStrictEqual( expectedHeaders );
	headers.forEach( ( header, index ) => {
		expect( header ).toHaveAttribute( 'scope', 'col' );
		expect( header ).toHaveAccessibleName( expectedHeaders[ index ] );
	} );
	return table;
}

function expectReaderRows( table ) {
	const readerRows = within( table ).getAllByRole( 'row' ).slice( 1 );
	expect(
		readerRows.map( ( row ) => {
			const cells = within( row );
			return [
				cells.getByRole( 'rowheader' ).textContent.trim(),
				...cells
					.getAllByRole( 'cell' )
					.map( ( cell ) => cell.textContent.trim() ),
			];
		} )
	).toStrictEqual( [
		[ '1', 'active', '3', '$3.00' ],
		[ '2', 'inactive', '1', '$0.00' ],
	] );
	expect( readerRows[ 0 ] ).toHaveAccessibleName( '1 active 3 $3.00' );
	expect( readerRows[ 1 ] ).toHaveAccessibleName( '2 inactive 1 $0.00' );
}

describe( 'RenderPaymentCardReaderChargeDetails', () => {
	let restoreSettings;
	let restoreReaderStats;

	beforeEach( () => {
		restoreReaderStats = overrideProperty(
			readerStore,
			'useCardReaderStats',
			mockUseCardReaderStats
		);
		restoreSettings = overrideProperty( window, 'wcpaySettings', {
			zeroDecimalCurrencies: [],
			connect: {
				country: 'US',
			},
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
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
		restoreReaderStats();
		mockUseCardReaderStats.mockReset();
	} );

	test( 'renders without reader charges', () => {
		renderReaderReport( [] );

		const table = within( expectNamedReaderTable() );
		const emptyCell = table.getByRole( 'cell', {
			name: 'No data to display',
		} );
		expect( emptyCell ).toBeVisible();
		expect( emptyCell ).toHaveAttribute( 'colspan', '4' );
		expect( table.getAllByRole( 'row' ) ).toHaveLength( 2 );
		expect( table.queryByRole( 'rowheader' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Export' } )
		).not.toBeInTheDocument();
	} );

	test( 'renders reader charges', () => {
		renderReaderReport( [ activeReader, inactiveReader ] );

		const table = expectNamedReaderTable();
		expectReaderRows( table );
		expect( table.closest( '.woocommerce-payments-page' ) ).toHaveStyle( {
			maxWidth: '1032px',
		} );
		const exportButton = screen.getByRole( 'button', { name: 'Export' } );
		expect( exportButton ).toBeVisible();
		expect( exportButton ).toBeEnabled();
	} );

	test( 'renders loading state', () => {
		mockUseCardReaderStats.mockReturnValue( {
			readers: [],
			chargeError: false,
			isLoading: true,
		} );
		render(
			<PaymentCardReaderChargeDetails
				chargeId={ 'mock_charge_id' }
				transactionId={ 'mock_transaction_id' }
			/>
		);

		expect(
			screen.getByText( 'Your requested data is loading' )
		).toBeInTheDocument();
	} );

	test( 'loading error', () => {
		mockUseCardReaderStats.mockReturnValue( {
			readers: [],
			chargeError: new Error( 'test' ),
			isLoading: false,
		} );
		render(
			<PaymentCardReaderChargeDetails
				chargeId={ 'mock_charge_id' }
				transactionId={ 'mock_transaction_id' }
			/>
		);

		expect(
			screen.getByText( 'Readers details not loaded' )
		).toBeInTheDocument();
	} );

	test( 'exports every displayed reader with the report columns in CSV', async () => {
		const mockDownloadCSVFile = jest.fn();
		const restoreDownload = overrideProperty(
			csvExport,
			'downloadCSVFile',
			mockDownloadCSVFile
		);
		const clock = installScopedBrowserClock( {
			now: exportDate.getTime(),
			dateOnly: true,
		} );
		const history = getHistory();
		const restoreLocation = overrideProperty( history, 'location', {
			...history.location,
			search: reportSearch,
		} );
		try {
			renderReaderReport( [ activeReader, inactiveReader ] );
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Export' } )
			);

			expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );
			const [ filename, csv ] = mockDownloadCSVFile.mock.lastCall;
			expect( filename ).toBe(
				'card-readers_2026-01-16_per-page-25.csv'
			);
			expect( csv.split( /\r?\n/ ) ).toStrictEqual( [
				'"Reader id",Status,Transactions,Fee',
				'1,active,3,3',
				'2,inactive,1,0',
			] );
			expectReaderRows(
				screen.getByRole( 'table', { name: 'Card readers' } )
			);
		} finally {
			restoreLocation();
			clock.restore();
			restoreDownload();
		}
	} );
} );
