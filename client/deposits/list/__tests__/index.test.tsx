/** @format */

/**
 * External dependencies
 */
import React, { act } from 'react';
import { render, screen, within } from '@testing-library/react';
import { getHistory } from '@woocommerce/navigation';
import user from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { useUserPreferences } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { DepositsList } from '../';
import { filters } from '../../filters/config';
import { overrideWindowMethod } from 'jest-utils/browser-state';
import { useDeposits, useDepositsSummary } from 'wcpay/data/deposits';
import {
	CachedDeposit,
	CachedDeposits,
	DepositsSummary,
} from 'wcpay/types/deposits';

jest.mock( 'wcpay/data/deposits', () => ( {
	useDeposits: jest.fn(),
	useDepositsSummary: jest.fn(),
} ) );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( '@woocommerce/data', () => {
	const actualModule = jest.requireActual( '@woocommerce/data' );

	return {
		...actualModule,
		useUserPreferences: jest.fn(),
	};
} );

const mockDeposits = [
	{
		id: 'po_mock1',
		date: '2020-01-02 17:46:02',
		type: 'deposit',
		amount: 2000,
		status: 'paid',
		bankAccount: 'MOCK BANK •••• 1234 (USD)',
		currency: 'USD',
		bank_reference_key: 'mock_reference_key',
	} as CachedDeposit,
	{
		id: 'po_mock2',
		date: '2020-01-03 17:46:02',
		type: 'withdrawal',
		amount: 3000,
		status: 'pending',
		bankAccount: 'MOCK BANK •••• 1234 (USD)',
		currency: 'USD',
		bank_reference_key: 'mock_reference_key',
	} as CachedDeposit,
	{
		id: 'po_mock3',
		date: '2020-01-04 17:46:02',
		type: 'withdrawal',
		amount: 4000,
		status: 'paid',
		bankAccount: 'MOCK BANK •••• 1234 (USD)',
		currency: 'USD',
		bank_reference_key: 'mock_reference_key',
	} as CachedDeposit,
];

declare const global: {
	wcpaySettings: {
		zeroDecimalCurrencies: string[];
		currentUserEmail: string;
		currencyData: Record< string, any >;
		connect: {
			country: string;
		};
		dateFormat: string;
	};
};

// Workaround for mocking @wordpress/data.
// See https://github.com/WordPress/gutenberg/issues/15031
jest.mock( '@wordpress/data', () => ( {
	createRegistryControl: jest.fn(),
	dispatch: jest.fn( () => ( {
		setIsMatching: jest.fn(),
		onLoad: jest.fn(),
		onHistoryChange: jest.fn(),
	} ) ),
	registerStore: jest.fn(),
	select: jest.fn(),
	useDispatch: jest.fn( () => ( { createNotice: jest.fn() } ) ),
	withDispatch: jest.fn( () => jest.fn() ),
	withSelect: jest.fn( () => jest.fn() ),
} ) );

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;

const mockUseDeposits = useDeposits as jest.MockedFunction<
	typeof useDeposits
>;

const mockUseDepositsSummary = useDepositsSummary as jest.MockedFunction<
	typeof useDepositsSummary
>;

const mockUseUserPreferences = useUserPreferences as jest.MockedFunction<
	typeof useUserPreferences
>;

function expectPayoutRow(
	table: HTMLElement,
	date: string,
	amount: string,
	id: string,
	status: string,
	type: string
) {
	const row = within( table ).getByRole< HTMLTableRowElement >( 'row', {
		name: new RegExp( date ),
	} );
	const href = `admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=${ id }`;
	const details = within( row ).getByRole( 'rowheader' );
	expect( within( details ).getByRole( 'link' ) ).toHaveAttribute(
		'href',
		href
	);
	for ( const [ heading, name ] of [
		[ 'Date', date ],
		[ 'Amount', amount ],
		[ 'Status', status ],
		[ 'Type', type ],
		[ 'Bank account', 'MOCK BANK •••• 1234 (USD)' ],
		[ 'Bank reference ID', 'mock_reference_key' ],
	] ) {
		const column = within( table ).getByRole< HTMLTableCellElement >(
			'columnheader',
			{ name: new RegExp( `^${ heading }(?:\\s|$)` ) }
		);
		const link = within( row.cells[ column.cellIndex ] ).getByRole(
			'link',
			{ name }
		);
		expect( link ).toHaveAttribute( 'href', href );
		expect( link ).toBeVisible();
	}
}

describe( 'Deposits list', () => {
	let incomingLocation: ReturnType< typeof getHistory >[ 'location' ];
	let incomingUrl: string;
	let incomingSettings: typeof global.wcpaySettings;

	let incomingCurrencyFilter: ( typeof filters )[ number ];

	beforeEach( () => {
		incomingUrl =
			window.location.pathname +
			window.location.search +
			window.location.hash;
		incomingLocation = getHistory().location;
		getHistory().replace( '/wp-admin/admin.php?page=wc-admin' );
		incomingSettings = global.wcpaySettings;
		incomingCurrencyFilter = { ...filters[ 0 ] };

		mockUseDeposits.mockReturnValue( {
			deposits: [ mockDeposits[ 0 ] ],
			depositsCount: 1,
			isLoading: false,
		} );
		mockUseDepositsSummary.mockReturnValue( {
			depositsSummary: {
				count: 1,
				total: 2000,
				store_currencies: [ 'usd' ],
				currency: 'usd',
			} as DepositsSummary,
			isLoading: false,
		} );

		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: jest.fn(),
			wc_payments_payouts_hidden_columns: '',
			isRequesting: false,
		} as any );

		global.wcpaySettings = {
			...incomingSettings,
			zeroDecimalCurrencies: [],
			connect: {
				country: 'US',
			},
			currentUserEmail: 'mock@example.com',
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
			dateFormat: 'M j Y',
		};
	} );

	afterEach( () => {
		global.wcpaySettings = incomingSettings;
		getHistory().replace( incomingUrl, incomingLocation.state );
		Object.assign( filters[ 0 ], incomingCurrencyFilter );
	} );

	test( 'renders correctly with multiple currencies', () => {
		mockUseDeposits.mockReturnValue( {
			deposits: mockDeposits,
			depositsCount: 3,
			isLoading: false,
		} );

		mockUseDepositsSummary.mockReturnValue( {
			depositsSummary: {
				count: 3,
				total: 9000,
				store_currencies: [ 'usd', 'eur' ],
				currency: 'usd',
			} as DepositsSummary,
			isLoading: false,
		} );

		render( <DepositsList /> );

		expect( screen.getByText( /Payout currency/ ) ).toBeVisible();
		expect( screen.getByRole( 'button', { name: 'All' } ) ).toBeVisible();
		const table = screen.getByRole( 'table', { name: 'Payout history' } );
		const dates = within( table )
			.getAllByRole( 'row' )
			.slice( 1 )
			.map(
				( row ) =>
					within( row ).getByRole( 'link', { name: /^Jan / } )
						.textContent
			);
		expect( dates ).toStrictEqual( [
			'Jan 2 2020',
			'Jan 3 2020',
			'Jan 4 2020',
		] );
		expectPayoutRow(
			table,
			'Jan 2 2020',
			'$20.00',
			'po_mock1',
			'Completed (paid)',
			'Payout'
		);
		expectPayoutRow(
			table,
			'Jan 3 2020',
			'$30.00',
			'po_mock2',
			'Pending',
			'Withdrawal'
		);
		expectPayoutRow(
			table,
			'Jan 4 2020',
			'$40.00',
			'po_mock3',
			'Completed (deducted)',
			'Withdrawal'
		);
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^3\s*payouts$/
		);
	} );

	test( 'renders correctly a single deposit', () => {
		render( <DepositsList /> );

		expect(
			screen.getByRole( 'button', {
				name: 'Choose which values to display',
			} )
		).toBeVisible();
		expect(
			screen.getByRole( 'heading', { name: 'Payout history' } )
		).toBeVisible();
		expect(
			screen.queryByText( /Payout currency/ )
		).not.toBeInTheDocument();
		const table = screen.getByRole( 'table', { name: 'Payout history' } );
		expect( within( table ).getAllByRole( 'row' ) ).toHaveLength( 2 );
		expectPayoutRow(
			table,
			'Jan 2 2020',
			'$20.00',
			'po_mock1',
			'Completed (paid)',
			'Payout'
		);
		expect(
			within( table ).getByRole( 'button', { name: 'Date' } )
		).toHaveAccessibleDescription( 'Sort by Date in ascending order' );
		expect(
			within( table ).getByRole( 'button', { name: 'Amount' } )
		).toHaveAccessibleDescription( 'Sort by Amount in descending order' );
		for ( const name of [
			'Type',
			'Status',
			'Bank account',
			'Bank reference ID',
		] ) {
			expect(
				within( table ).getByRole( 'columnheader', { name } )
			).toBeVisible();
		}
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^1\s*payout\s*\$20\.00\s*total$/
		);
	} );

	test( 'renders table summary only when the deposits summary data is available', () => {
		const depositsSummary = {
			count: 1,
			total: 2000,
			currency: 'usd',
		} as DepositsSummary;
		mockUseDepositsSummary.mockReturnValue( {
			depositsSummary: { count: 1 } as DepositsSummary,
			isLoading: false,
		} );

		const { rerender } = render( <DepositsList /> );
		expect( screen.queryByRole( 'complementary' ) ).not.toBeInTheDocument();

		mockUseDepositsSummary.mockReturnValue( {
			depositsSummary,
			isLoading: true,
		} );
		rerender( <DepositsList /> );
		expect( screen.queryByRole( 'complementary' ) ).not.toBeInTheDocument();

		mockUseDepositsSummary.mockReturnValue( {
			depositsSummary,
			isLoading: false,
		} );
		rerender( <DepositsList /> );

		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^1\s*payout\s*\$20\.00\s*total$/
		);
	} );

	describe( 'Export button', () => {
		test( 'renders when there are one or more deposits', () => {
			render( <DepositsList /> );
			expect(
				screen.getByRole( 'button', { name: 'Export' } )
			).toBeEnabled();
		} );

		test( 'does not render when there are no deposits', () => {
			mockUseDeposits.mockReturnValue( {
				deposits: [],
				isLoading: false,
				depositsCount: 0,
			} as CachedDeposits );

			mockUseDepositsSummary.mockReturnValue( {
				depositsSummary: {
					count: 0,
					total: 0,
					currency: 'usd',
				} as DepositsSummary,
				isLoading: false,
			} );
			render( <DepositsList /> );
			expect(
				screen.queryByRole( 'button', { name: 'Export' } )
			).not.toBeInTheDocument();
		} );
	} );

	describe( 'CSV download', () => {
		let confirmExport: jest.MockedFunction< typeof window.confirm >;
		let restoreConfirm: () => void;
		beforeEach( () => {
			confirmExport = jest.fn();
			restoreConfirm = overrideWindowMethod( 'confirm', confirmExport );
			mockApiFetch.mockReset();
			mockUseDepositsSummary.mockReturnValue( {
				depositsSummary: {
					count: 1100,
					total: 50000,
					currency: 'usd',
				} as DepositsSummary,
				isLoading: false,
			} );
		} );

		afterEach( () => {
			restoreConfirm();
			mockApiFetch.mockReset();
		} );

		test( 'should fetch export after confirmation when download button is selected for unfiltered exports larger than 1000.', async () => {
			confirmExport.mockReturnValue( true );
			mockApiFetch.mockResolvedValueOnce( {
				export_id: 'payout-export',
			} );

			const { getByRole } = render( <DepositsList /> );
			await act( async () => {
				await user.click( getByRole( 'button', { name: 'Export' } ) );
			} );

			expect( confirmExport ).toHaveBeenCalledTimes( 1 );
			expect( confirmExport ).toHaveBeenCalledWith(
				"You are about to export 1100 deposits. If you'd like to reduce the size of your export, you can use one or more filters. Would you like to continue?"
			);

			expect( mockApiFetch.mock.calls ).toStrictEqual( [
				[
					{
						method: 'POST',
						path: '/wc/v3/payments/deposits/download?user_email=mock%40example.com&locale=en_US',
					},
				],
			] );
		} );

		test( 'should not fetch export after cancel when download button is selected for unfiltered exports larger than 1000.', async () => {
			confirmExport.mockReturnValue( false );

			const { getByRole } = render( <DepositsList /> );

			await user.click( getByRole( 'button', { name: 'Export' } ) );

			expect( confirmExport ).toHaveBeenCalledTimes( 1 );
			expect( confirmExport ).toHaveBeenCalledWith(
				"You are about to export 1100 deposits. If you'd like to reduce the size of your export, you can use one or more filters. Would you like to continue?"
			);

			expect( mockApiFetch ).not.toHaveBeenCalled();
		} );
	} );
} );
