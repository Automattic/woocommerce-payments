/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import user from '@testing-library/user-event';
import { useUserPreferences } from '@woocommerce/data';
/**
 * Internal dependencies
 */
import { useActiveLoanSummary, useLoans } from 'wcpay/data/capital';
import CapitalPage from '..';

// Mock the useLoans hook
jest.mock( 'wcpay/data/capital', () => ( {
	useLoans: jest.fn(),
	useActiveLoanSummary: jest.fn(),
} ) );

jest.mock( '@woocommerce/data', () => {
	const actualModule = jest.requireActual( '@woocommerce/data' );

	return {
		...actualModule,
		useUserPreferences: jest.fn(),
	};
} );

const mockUseUserPreferences = useUserPreferences as jest.MockedFunction<
	typeof useUserPreferences
>;

const mockLoans = [
	{
		wcpay_capital_loan_id: 1,
		stripe_account_id: 'acct_1QD3WwR45o7u2iE3',
		stripe_offer_id: 'financingoffer_1QEpQ2J5cIRIG92xWoVJJE3S',
		stripe_loan_id: 'financingoffer_1QEpQ2J5cIRIG92xWoVJJE3S',
		amount: 100000,
		currency: 'usd',
		fee_amount: 10000,
		withhold_rate: 0.15,
		accepted_at: '2024-10-28 10:10:50',
		paid_out_at: '2024-10-28 10:11:40',
		first_paydown_at: null,
		fully_paid_at: null,
		deleted_at: null,
	},
];

const activeLoanSummary = {
	details: {
		advance_amount: 100000,
		advance_paid_out_at: 1729505500.7316985,
		currency: 'usd',
		current_repayment_interval: {
			due_at: 1735294500,
			paid_amount: 0,
			remaining_amount: 12223,
		},
		fee_amount: 10000,
		paid_amount: 0,
		remaining_amount: 110000,
		repayments_begin_at: 1730110500,
		withhold_rate: 0.15,
	},
};

declare const global: {
	wcpaySettings: {
		zeroDecimalCurrencies: string[];
		testMode: boolean;
		connect: {
			country: string;
		};
		accountLoans: {
			has_active_loan: boolean;
		};
		dateFormat: string;
	};
};

describe( 'CapitalPage', () => {
	let originalSettings: typeof global.wcpaySettings;

	beforeEach( () => {
		originalSettings = global.wcpaySettings;
		global.wcpaySettings = {
			zeroDecimalCurrencies: [],
			connect: {
				country: 'US',
			},
			accountLoans: { has_active_loan: true },
			testMode: true,
			dateFormat: 'M j, Y',
		};

		( useLoans as jest.Mock ).mockReturnValue( {
			loans: mockLoans,
			isLoading: false,
		} );
		( useActiveLoanSummary as jest.Mock ).mockReturnValue( {
			summary: activeLoanSummary,
			isLoading: false,
		} );
		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: jest.fn(),
			wc_payments_capital_loans_hidden_columns: '',
			isRequesting: false,
		} as any );
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
		jest.mocked( useLoans ).mockReset();
		jest.mocked( useActiveLoanSummary ).mockReset();
		mockUseUserPreferences.mockReset();
	} );

	it( 'renders the TableCard component with loan data', () => {
		const { container } = render( <CapitalPage /> );

		expect(
			within( container ).getByText( /Viewing test loans\./ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'All loans' } )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Active loan overview' )
		).toBeInTheDocument();

		const [ , loanRow ] = screen.getAllByRole( 'row' );
		expect(
			Array.from( loanRow.children, ( cell ) => cell.textContent )
		).toEqual( [
			'Oct 28, 2024',
			'Active',
			'$1,000.00',
			'$100.00',
			'15%',
			'-',
		] );
		expect( within( loanRow ).getByText( 'Active' ) ).toHaveClass(
			'chip-warning'
		);
		expect(
			within( loanRow ).getByRole( 'link', { name: 'Oct 28, 2024' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions&type=charge&filter=advanced&loan_id_is=financingoffer_1QEpQ2J5cIRIG92xWoVJJE3S'
		);
		expect(
			Array.from(
				container.querySelectorAll(
					'.woocommerce-table__summary-item'
				),
				( item ) => item.textContent
			)
		).toEqual( [ '1loan', '$1,000.00total', '$100.00fixed fees' ] );
	} );

	it( 'shows loading state when loans are being fetched', () => {
		( useLoans as jest.Mock ).mockReturnValue( {
			loans: [],
			isLoading: true,
		} );
		( useActiveLoanSummary as jest.Mock ).mockReturnValue( {
			summary: undefined,
			isLoading: true,
		} );

		render( <CapitalPage /> );

		expect(
			screen.getByText( 'Your requested data is loading' )
		).toBeInTheDocument();
	} );

	it( 'hides the columns saved as hidden in user preferences', () => {
		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: jest.fn(),
			wc_payments_capital_loans_hidden_columns: [ 'fee_amount' ],
			isRequesting: false,
		} as any );

		render( <CapitalPage /> );

		expect( screen.getByText( 'Active loan overview' ) ).toBeVisible();
		expect( screen.getByText( 'Total repaid' ) ).toBeVisible();
		expect(
			screen.queryByRole( 'columnheader', { name: /Fixed fee/ } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'columnheader', { name: /Withhold rate/ } )
		).toBeInTheDocument();
		const table = within( screen.getByRole( 'table' ) );
		expect( table.queryByText( '$100.00' ) ).not.toBeInTheDocument();
		expect( table.getByText( '15%' ) ).toBeInTheDocument();
	} );

	it( 'saves hidden columns to user preferences when a column is toggled', async () => {
		const updateUserPreferences = jest.fn();
		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences,
			wc_payments_capital_loans_hidden_columns: '',
			isRequesting: false,
		} as any );

		render( <CapitalPage /> );

		expect( screen.getByText( 'Total repaid' ) ).toBeVisible();
		await user.click(
			screen.getByRole( 'button', {
				name: 'Choose which values to display',
			} )
		);
		await user.click(
			screen.getByRole( 'menuitemcheckbox', { name: 'Fixed fee' } )
		);

		expect( updateUserPreferences ).toHaveBeenCalledWith( {
			wc_payments_capital_loans_hidden_columns: [ 'fee_amount' ],
		} );
		expect(
			screen.queryByRole( 'menuitemcheckbox', { name: 'Disbursed' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'menuitemcheckbox', { name: 'Amount' } )
		).not.toBeInTheDocument();
	} );
} );
