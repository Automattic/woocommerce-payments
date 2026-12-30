/** @format */

/**
 * External dependencies
 */
import { render, screen, within } from '@testing-library/react';
import React from 'react';

/**
 * Internal dependencies
 */
import type { CachedDeposit } from 'types/deposits';
import { useDeposit } from 'wcpay/data/deposits';
import { DepositOverview, DepositDetails } from '../';

jest.mock( 'wcpay/data/deposits', () => ( {
	useDeposit: jest.fn(),
} ) );

jest.mock( 'transactions/list', () => () => (
	<div data-testid="transactions-list" />
) );

jest.mock( 'components/test-mode-notice', () => ( {
	TestModeNotice: () => null,
} ) );

const mockUseDeposit = useDeposit as jest.MockedFunction< typeof useDeposit >;

const mockDeposit = {
	id: 'po_mock',
	date: '2020-01-02 00:00:00',
	type: 'deposit',
	amount: 2000,
	status: 'paid',
	bankAccount: 'MOCK BANK •••• 1234 (USD)',
	automatic: true,
	fee: 30,
	fee_percentage: 1.5,
	currency: 'USD',
} as CachedDeposit;

const mockWithdrawal = {
	id: 'po_mock',
	date: '2020-01-02 00:00:00',
	type: 'withdrawal',
	amount: -2000,
	status: 'paid',
	bankAccount: 'MOCK BANK •••• 1234 (USD)',
	automatic: true,
	fee: 30,
	fee_percentage: 1.5,
	currency: 'USD',
} as CachedDeposit;

const mockManualDeposit = {
	...mockDeposit,
	automatic: false,
	fee: 0,
	fee_percentage: 0,
} as CachedDeposit;

const mockInstantDeposit = {
	...mockDeposit,
	date: '2020-01-03 02:46:02',
	automatic: false,
} as CachedDeposit;

declare const global: {
	wcpaySettings: {
		zeroDecimalCurrencies: string[];
		currencyData: Record< string, any >;
		connect: {
			country: string;
		};
		dateFormat: string;
	};
	wcSettings: { countries: Record< string, string > };
};

let incomingSettings: typeof global.wcpaySettings;

beforeEach( () => {
	incomingSettings = global.wcpaySettings;
	global.wcpaySettings = {
		...incomingSettings,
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
		dateFormat: 'M j, Y',
	};
} );

afterEach( () => {
	global.wcpaySettings = incomingSettings;
} );

function expectBankDetails() {
	expect(
		screen.getByRole( 'heading', { name: 'Bank account' } )
	).toBeVisible();
	expect( screen.getByText( 'MOCK BANK •••• 1234 (USD)' ) ).toBeVisible();
	expect(
		screen.getByRole( 'heading', { name: 'Bank reference ID' } )
	).toBeVisible();
	expect( screen.getByText( 'Not available' ) ).toBeVisible();
	expect(
		screen.queryByRole( 'button', {
			name: 'Copy bank reference ID to clipboard',
		} )
	).not.toBeInTheDocument();
}

describe( 'Deposit overview', () => {
	test( 'renders automatic payout correctly', () => {
		render( <DepositOverview deposit={ mockDeposit } /> );

		expect( screen.getByText( 'Payout date: Jan 2, 2020' ) ).toBeVisible();
		expect( screen.getByText( 'Completed (paid)' ) ).toBeVisible();
		expect( screen.getByText( '$20.00' ) ).toBeVisible();
		expect( screen.getByText( 'Payout details' ) ).toBeVisible();
		expect( screen.queryByText( /service fee/ ) ).not.toBeInTheDocument();
		expectBankDetails();
	} );

	test( 'renders automatic withdrawal correctly', () => {
		render( <DepositOverview deposit={ mockWithdrawal } /> );

		expect(
			screen.getByText( 'Withdrawal date: Jan 2, 2020' )
		).toBeVisible();
		expect( screen.getByText( 'Completed (deducted)' ) ).toBeVisible();
		expect( screen.getByText( '-$20.00' ) ).toBeVisible();
		expect( screen.getByText( 'Withdrawal details' ) ).toBeVisible();
		expect( screen.queryByText( /service fee/ ) ).not.toBeInTheDocument();
		expectBankDetails();
	} );

	test( 'renders instant deposit correctly', () => {
		render( <DepositOverview deposit={ mockInstantDeposit } /> );

		const overview = screen.getByRole( 'menu', {
			name: 'Payout overview',
		} );
		expect( overview ).toHaveAccessibleDescription(
			'List of data points available for filtering. Use arrow keys to cycle through the list. Click a data point for a detailed report.'
		);
		const [ dateAndStatus, amount, fee, net ] =
			within( overview ).getAllByRole( 'listitem' );
		expect( dateAndStatus ).toHaveTextContent(
			/^Instant payout date: Jan 2, 2020\s*Completed \(paid\)$/
		);
		expect( amount ).toHaveTextContent( /^Payout amount\s*\$20\.30$/ );
		expect( fee ).toHaveTextContent( /^1\.5% service fee\s*\$0\.30$/ );
		expect( net ).toHaveTextContent( /^Net payout amount\s*\$20\.00$/ );
		expect( screen.getByText( 'Payout details' ) ).toBeVisible();
		expectBankDetails();
	} );

	test( 'renders manual payout date label for a manual payout', () => {
		const { getByText, queryByText } = render(
			<DepositOverview deposit={ mockManualDeposit } />
		);
		expect( getByText( /Manual payout date:/ ) ).toBeInTheDocument();
		expect( queryByText( /Instant payout date:/ ) ).not.toBeInTheDocument();
	} );

	test( 'renders notice when deposit data is not found', () => {
		render( <DepositOverview deposit={ undefined } /> );

		expect( screen.getByText( 'Error notice' ) ).toBeInTheDocument();
		expect(
			screen.getByText(
				'The deposit you are looking for cannot be found.',
				{ selector: ':not([aria-live])' }
			)
		).toBeVisible();
		expect(
			screen.queryByRole( 'heading', { name: 'Bank account' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: /Dismiss/ } )
		).not.toBeInTheDocument();
	} );

	test( 'renders failure reason when deposit has a known failure code', () => {
		const failedDeposit = {
			...mockDeposit,
			status: 'failed',
			failure_code: 'insufficient_funds',
		} as CachedDeposit;

		const { getByText } = render(
			<DepositOverview deposit={ failedDeposit } />
		);

		expect( getByText( 'Failure reason:' ) ).toBeInTheDocument();
		expect(
			getByText(
				'Your account has insufficient funds to cover your negative balance.'
			)
		).toBeInTheDocument();
	} );

	test( 'renders failure_message when failure_code is new and not included in our mapping', () => {
		// @ts-expect-error Testing invalid failure code scenario
		const failedDeposit = {
			...mockDeposit,
			status: 'failed',
			failure_code: 'unknown_failure_code',
			failure_message:
				'Failure error message originally captured from the Stripe Payout object',
		} as CachedDeposit;

		const { getByText } = render(
			<DepositOverview deposit={ failedDeposit } />
		);

		expect( getByText( 'Failure reason:' ) ).toBeInTheDocument();
		expect(
			getByText(
				'Failure error message originally captured from the Stripe Payout object'
			)
		).toBeInTheDocument();
	} );

	test( 'renders failure_message when no failure_code exists', () => {
		const failedDeposit = {
			...mockDeposit,
			status: 'failed',
			failure_message:
				'Failure error message originally captured from the Stripe Payout object',
		} as CachedDeposit;

		const { getByText } = render(
			<DepositOverview deposit={ failedDeposit } />
		);

		expect( getByText( 'Failure reason:' ) ).toBeInTheDocument();
		expect(
			getByText(
				'Failure error message originally captured from the Stripe Payout object'
			)
		).toBeInTheDocument();
	} );

	test( 'renders Unknown when no failure_code nor failure_message exist - edge case', () => {
		const failedDeposit = {
			...mockDeposit,
			status: 'failed',
		} as CachedDeposit;

		const { getByText } = render(
			<DepositOverview deposit={ failedDeposit } />
		);

		expect( getByText( 'Failure reason:' ) ).toBeInTheDocument();
		expect( getByText( 'Unknown' ) ).toBeInTheDocument();
	} );
} );

describe( 'Deposit details', () => {
	const renderDetails = ( deposit: CachedDeposit ) => {
		mockUseDeposit.mockReturnValue( { deposit, isLoading: false } );
		return render( <DepositDetails query={ { id: deposit.id } } /> );
	};

	beforeEach( () => {
		jest.clearAllMocks();
	} );

	test( 'shows the transactions list for an automatic payout', () => {
		const { getByTestId, queryByText } = renderDetails( mockDeposit );
		expect( getByTestId( 'transactions-list' ) ).toBeInTheDocument();
		expect(
			queryByText( /unable to show transaction history/ )
		).not.toBeInTheDocument();
	} );

	test( 'shows a notice instead of the transactions list for an instant payout', () => {
		const { getByText, queryByText, queryByTestId } =
			renderDetails( mockInstantDeposit );
		expect(
			getByText( /unable to show transaction history on instant payouts/ )
		).toBeInTheDocument();
		expect( getByText( 'Learn more' ) ).toBeInTheDocument();
		expect(
			queryByText( /transaction history on manual payouts/ )
		).not.toBeInTheDocument();
		expect( queryByTestId( 'transactions-list' ) ).not.toBeInTheDocument();
	} );

	test( 'shows a notice instead of the transactions list for a manual payout', () => {
		const { getByText, queryByText, queryByTestId } =
			renderDetails( mockManualDeposit );
		expect( getByText( /Manual payout date:/ ) ).toBeInTheDocument();
		expect(
			getByText( /unable to show transaction history on manual payouts/ )
		).toBeInTheDocument();
		expect(
			queryByText( /transaction history on instant payouts/ )
		).not.toBeInTheDocument();
		expect( queryByText( 'Learn more' ) ).not.toBeInTheDocument();
		expect( queryByTestId( 'transactions-list' ) ).not.toBeInTheDocument();
	} );
} );
