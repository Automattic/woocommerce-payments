/** @format */

import React from 'react';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { downloadCSVFile } from '@woocommerce/csv-export';
import { recordEvent } from 'tracks';

const mockCreateNotice = jest.fn();
const mockUseReportsBalanceSummary = jest.fn();
const mockUseBalanceDateFilter = jest.fn();
let restoreConsoleError: ( () => void ) | undefined;
let restorePrint: ( () => void ) | undefined;

jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useDispatch: () => ( {
			createNotice: mockCreateNotice,
		} ),
	} )
);

jest.mock( '@woocommerce/csv-export', () => {
	const actual = jest.requireActual( '@woocommerce/csv-export' );
	return {
		...actual,
		downloadCSVFile: jest.fn(),
	};
} );

jest.mock( 'wcpay/data/reports', () => ( {
	useReportsBalanceSummary: ( period: unknown, currency?: string ) =>
		mockUseReportsBalanceSummary( period, currency ),
} ) );

jest.mock( 'tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

const mockRecordEvent = recordEvent as jest.MockedFunction<
	typeof recordEvent
>;

jest.mock( '../use-balance-date-filter', () => {
	const actual = jest.requireActual( '../use-balance-date-filter' );
	return {
		...actual,
		useBalanceDateFilter: ( now?: Date ) => mockUseBalanceDateFilter( now ),
	};
} );

// Mirror the existing Balance report tests so Balance amount formatting remains
// deterministic when CSV generation touches row labels/values.
jest.mock( 'multi-currency/interface/functions', () => ( {
	formatExplicitCurrency: ( amount: number, currency: string ) =>
		`${ amount < 0 ? '-' : '' }$${ Math.abs( amount / 100 ).toFixed(
			2
		) } ${ currency.toUpperCase() }`,
	formatExportAmount: ( amount: number ) => amount / 100,
} ) );

jest.mock( 'wcpay/utils/date-time', () => ( {
	formatDateTimeFromString: ( value: string ) =>
		`formatted ${ value.slice( 0, 10 ) }`,
} ) );

/**
 * Internal dependencies
 */
import balanceSummaryFixture from 'wcpay/data/reports/fixtures/balance-summary';
import { BalanceActions } from '../actions';
import {
	captureExpectedConsoleError,
	overrideWindowMethod,
} from 'jest-utils/browser-state';

const mockDownloadCSVFile = downloadCSVFile as jest.MockedFunction<
	typeof downloadCSVFile
>;

const period = {
	start: '2026-04-01T00:00:00.000Z',
	end: '2026-04-30T23:59:59.999Z',
};

const dateFilterValue = {
	operator: 'between',
	value: [ '2026-04-01', '2026-04-30' ],
};

const expectedPayload = {
	currency: 'usd',
	visible_row_count: 18,
	range_days: 31,
};

const renderBalanceActions = () => render( <BalanceActions /> );

beforeEach( () => {
	mockCreateNotice.mockReset();
	mockDownloadCSVFile.mockReset();
	mockUseReportsBalanceSummary.mockReset();
	mockUseBalanceDateFilter.mockReset();
	mockRecordEvent.mockReset();
	mockUseBalanceDateFilter.mockReturnValue( {
		value: dateFilterValue,
		period,
		hasDateFilterValue: true,
		setValue: jest.fn(),
	} );
	mockUseReportsBalanceSummary.mockReturnValue( {
		summary: balanceSummaryFixture,
		error: {},
		isLoading: false,
	} );
} );

afterEach( () => {
	try {
		cleanup();
	} finally {
		restoreConsoleError?.();
		restoreConsoleError = undefined;
		restorePrint?.();
		restorePrint = undefined;
	}
} );

describe( 'BalanceActions Tracks', () => {
	it( 'records export click and success events with the visible Balance context', async () => {
		renderBalanceActions();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Export' } )
		);

		await waitFor( () =>
			expect( mockRecordEvent ).toHaveBeenCalledTimes( 2 )
		);
		expect( mockRecordEvent ).toHaveBeenNthCalledWith(
			1,
			'wcpay_reports_balance_export_click',
			expectedPayload
		);
		expect( mockRecordEvent ).toHaveBeenNthCalledWith(
			2,
			'wcpay_reports_balance_export_success',
			expectedPayload
		);
		expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );

		// The export path runs `getBalanceCSV`, which rescales minor units to
		// major units via `formatExportAmount`. Assert the exported cell so the
		// stub earns its place instead of only proving that a download fired.
		const csv = mockDownloadCSVFile.mock.calls[ 0 ][ 1 ] as string;
		expect( csv ).toContain( ',"Total charges captured",1626.72,' );
	} );

	it( 'records export errors with the failure message and preserves notice behavior', async () => {
		const error = new Error( 'download failed' );
		const diagnostic = captureExpectedConsoleError(
			'Balance CSV export failed:',
			error
		);
		restoreConsoleError = diagnostic.restore;
		mockDownloadCSVFile.mockImplementationOnce( () => {
			throw error;
		} );

		renderBalanceActions();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Export' } )
		);

		await waitFor( () =>
			expect( mockRecordEvent ).toHaveBeenCalledTimes( 2 )
		);
		expect( mockRecordEvent ).toHaveBeenNthCalledWith(
			1,
			'wcpay_reports_balance_export_click',
			expectedPayload
		);
		expect( mockRecordEvent ).toHaveBeenNthCalledWith(
			2,
			'wcpay_reports_balance_export_error',
			{
				...expectedPayload,
				error_message: 'download failed',
			}
		);
		expect( mockCreateNotice ).toHaveBeenCalledWith(
			'error',
			'There was a problem generating your export.'
		);
		expect( diagnostic.calls ).toStrictEqual( [
			[ 'Balance CSV export failed:', error ],
		] );
	} );

	it( 'records print clicks before invoking the browser print preview', async () => {
		const print = jest.fn();
		restorePrint = overrideWindowMethod( 'print', print );

		renderBalanceActions();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Print' } )
		);

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			'wcpay_reports_balance_print_click',
			expectedPayload
		);
		expect( print ).toHaveBeenCalledTimes( 1 );
		expect( mockRecordEvent.mock.invocationCallOrder[ 0 ] ).toBeLessThan(
			print.mock.invocationCallOrder[ 0 ]
		);
	} );

	it( 'does not record action events when Balance actions are disabled', async () => {
		mockUseBalanceDateFilter.mockReturnValue( {
			value: undefined,
			period,
			hasDateFilterValue: false,
			setValue: jest.fn(),
		} );
		const print = jest.fn();
		restorePrint = overrideWindowMethod( 'print', print );

		renderBalanceActions();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Export' } )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Print' } )
		);

		expect( mockRecordEvent ).not.toHaveBeenCalled();
		expect( mockDownloadCSVFile ).not.toHaveBeenCalled();
		expect( print ).not.toHaveBeenCalled();
	} );
} );
