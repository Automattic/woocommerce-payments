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
import DepositsOverview from '..';
import RecentDepositsList from '../recent-deposits-list';
import DepositSchedule from '../deposit-schedule';
import {
	SuspendedDepositNotice,
	DepositFailureNotice,
} from '../deposit-notices';
import { useSelectedCurrencyOverview } from 'wcpay/overview/hooks';
import { useDeposits } from 'wcpay/data/deposits';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';
import type { CachedDeposit } from 'wcpay/types/deposits';
import type * as AccountOverview from 'wcpay/types/account-overview';

jest.mock( 'wcpay/data/deposits', () => ( {
	useDeposits: jest.fn(),
} ) );

jest.mock( 'wcpay/overview/hooks', () => ( {
	useSelectedCurrencyOverview: jest.fn(),
} ) );

const createAccount = (): AccountOverview.Account => ( {
	default_currency: 'USD',
	deposits_blocked: false,
	deposits_disabled: false,
	deposits_schedule: {
		delay_days: 0,
		interval: 'weekly',
		weekly_anchor: 'Monday',
		monthly_anchor: 1,
	},
	default_external_accounts: [],
} );

declare const global: {
	wcpaySettings: {
		accountStatus: {
			deposits: {
				restrictions: string;
				completed_waiting_period: boolean;
				minimum_scheduled_deposit_amounts: {
					[ currencyCode: string ]: number;
				};
			};
		};
		accountDefaultCurrency: string;
		zeroDecimalCurrencies: string[];
		currencyData: Record< string, any >;
		connect: {
			country: string;
		};
		dateFormat: string;
	};
};

const mockDeposits = [
	{
		id: 'po_mock1',
		date: '2020-01-02 17:46:02',
		type: 'deposit',
		amount: 2000,
		status: 'paid',
		bankAccount: 'MOCK BANK •••• 1234 (USD)',
		currency: 'USD',
	} as CachedDeposit,
	{
		id: 'po_mock2',
		date: '2020-01-03 17:46:02',
		type: 'withdrawal',
		amount: 3000,
		status: 'pending',
		bankAccount: 'MOCK BANK •••• 1234 (USD)',
		currency: 'USD',
	} as CachedDeposit,
	{
		id: 'po_mock3',
		date: '2020-01-04 17:46:02',
		type: 'withdrawal',
		amount: 4000,
		status: 'paid',
		bankAccount: 'MOCK BANK •••• 1234 (USD)',
		currency: 'USD',
	} as CachedDeposit,
];

const createOverview = (
	currency: string,
	pendingAmount = 0,
	availableAmount = 0
): AccountOverview.Overview => ( {
	currency,
	pending: { amount: pendingAmount, currency, source_types: [] },
	available: { amount: availableAmount, currency, source_types: [] },
	lastPaid: undefined,
	instant: undefined,
} );

const mockUseSelectedCurrencyOverview = jest.mocked(
	useSelectedCurrencyOverview
);
const mockUseDeposits = jest.mocked( useDeposits );

let account: AccountOverview.Account;
const originalSettings = global.wcpaySettings;
let restoreAnnouncements: () => void;

const mockOverview = ( overview: AccountOverview.Overview ) =>
	mockUseSelectedCurrencyOverview.mockReturnValue( {
		account,
		overview,
		isLoading: false,
	} );

beforeEach( () => {
	restoreAnnouncements = preserveWordPressAnnouncements();
	account = createAccount();
	mockOverview( createOverview( 'usd' ) );
	mockUseDeposits.mockReturnValue( {
		depositsCount: 0,
		deposits: [],
		isLoading: false,
	} );
	global.wcpaySettings = {
		...originalSettings,
		accountStatus: {
			deposits: {
				restrictions: 'deposits_unrestricted',
				completed_waiting_period: true,
				minimum_scheduled_deposit_amounts: {
					eur: 500,
					usd: 500,
				},
			},
		},
		accountDefaultCurrency: 'USD',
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
			EU: {
				code: 'EUR',
				symbol: '€',
				symbolPosition: 'left',
				thousandSeparator: '.',
				decimalSeparator: ',',
				precision: 2,
			},
		},
		dateFormat: 'F j, Y',
	};
} );

afterEach( () => {
	global.wcpaySettings = originalSettings;
	restoreAnnouncements();
} );

describe( 'Deposits Overview information', () => {
	test( 'shows the payout schedule and recent details and opens the full history', async () => {
		mockUseDeposits.mockReturnValue( {
			depositsCount: 3,
			deposits: mockDeposits,
			isLoading: false,
		} );

		const { container } = render( <DepositsOverview /> );
		const overview = within( container );
		expect( overview.getByText( 'Payouts' ) ).toBeVisible();
		expect( overview.getByText( 'every Monday' ) ).toBeVisible();
		expect(
			overview.getByRole( 'button', { name: 'Payout schedule tooltip' } )
		).toBeVisible();
		expect( overview.getByText( 'Payout history' ) ).toBeVisible();
		expect( overview.getByText( 'Dispatch date' ) ).toBeVisible();
		expect( overview.getByText( 'Status' ) ).toBeVisible();
		expect( overview.getByText( 'Amount' ) ).toBeVisible();
		expect(
			overview
				.getAllByRole( 'link', { name: /^January / } )
				.map( ( link ) => [
					link.textContent,
					link.getAttribute( 'href' ),
				] )
		).toEqual( [
			[
				'January 2, 2020',
				'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_mock1',
			],
			[
				'January 3, 2020',
				'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_mock2',
			],
			[
				'January 4, 2020',
				'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_mock3',
			],
		] );
		expect( container ).toHaveTextContent(
			'January 2, 2020Completed (paid)$20.00' +
				'January 3, 2020Pending$30.00' +
				'January 4, 2020Completed (deducted)$40.00'
		);
		expect(
			overview.getByRole( 'link', { name: 'Change payout schedule' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments#payout-schedule'
		);

		const originalUrl = window.location.href;
		const originalState = window.history.state;
		const originalLength = window.history.length;
		const history = getHistory();
		// Browser history initializes its index by updating the current entry.
		if ( window.history.state !== originalState ) {
			window.history.replaceState( originalState, '' );
		}
		const destinations: {
			action: string;
			origin: string;
			pathname: string;
			query: [ string, string ][];
		}[] = [];
		const unblock = history.block( ( { action, location } ) => {
			const url = new URL( history.createHref( location ), originalUrl );
			url.searchParams.sort();
			destinations.push( {
				action,
				origin: url.origin,
				pathname: url.pathname,
				query: Array.from( url.searchParams ),
			} );
		} );
		try {
			await userEvent.click(
				overview.getByRole( 'button', {
					name: 'View full payout history',
				} )
			);
		} finally {
			unblock();
		}
		expect( destinations ).toEqual( [
			{
				action: 'PUSH',
				origin: window.location.origin,
				pathname: '/admin.php',
				query: [
					[ 'page', 'wc-admin' ],
					[ 'path', '/payments/payouts' ],
				],
			},
		] );
		expect( window.location.href ).toBe( originalUrl );
		expect( window.history.state ).toEqual( originalState );
		expect( window.history.length ).toBe( originalLength );
	} );

	test( 'does not render the icon when loading', () => {
		mockUseSelectedCurrencyOverview.mockReturnValue( {
			account,
			overview: createOverview( 'usd' ),
			isLoading: true,
		} );
		mockUseDeposits.mockReturnValue( {
			depositsCount: 0,
			deposits: [],
			isLoading: true,
		} );

		const { container } = render( <DepositsOverview /> );

		const placeholders = container.querySelectorAll(
			'.is-loadable-placeholder'
		);

		expect( placeholders.length ).toBeGreaterThan( 0 );

		// no help icon (or any SVG) inside the loading state
		placeholders.forEach( ( placeholder ) => {
			expect(
				placeholder.querySelector( 'svg' )
			).not.toBeInTheDocument();
		} );
	} );

	test( `Component doesn't render for new accounts with no pending funds`, () => {
		global.wcpaySettings.accountStatus.deposits.completed_waiting_period = false;
		mockOverview( createOverview( 'eur' ) );
		const { container } = render( <DepositsOverview /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	test( `Component renders for new accounts with pending funds but no available funds`, () => {
		global.wcpaySettings.accountStatus.deposits.completed_waiting_period = false;
		mockOverview( createOverview( 'eur', 5000, 0 ) );
		const { container } = render( <DepositsOverview /> );
		const { getByText, queryByText } = within( container );
		getByText(
			/Payout scheduling becomes available after the standard 7-day waiting period for new accounts is complete/
		);
		expect( queryByText( 'Change payout schedule' ) ).toBeFalsy();
		expect( queryByText( 'View full payout history' ) ).toBeFalsy();
	} );

	test( 'Confirm notice renders if deposits blocked', () => {
		account.deposits_blocked = true;
		mockOverview( createOverview( 'usd' ) );
		mockUseDeposits.mockReturnValue( {
			depositsCount: 0,
			deposits: mockDeposits,
			isLoading: false,
		} );

		const { container } = render( <DepositsOverview /> );
		const { getByText, queryByText } = within( container );

		expect( getByText( /^Your payouts are/ ) ).toHaveTextContent(
			'Your payouts are temporarily suspended.'
		);
		expect(
			screen.getByText(
				/^Your payouts are temporarily suspended\s*\. Learn more$/,
				{
					selector: '[aria-live="polite"]',
				}
			)
		).toBeInTheDocument();

		// Check that the buttons are rendered as expected.
		getByText( 'View full payout history' );
		// This one is not rendered when deposits are blocked.
		expect( queryByText( 'Change payout schedule' ) ).toBeFalsy();
	} );

	test( 'Confirm recent deposits renders ', () => {
		const { getByText } = render(
			<RecentDepositsList deposits={ mockDeposits } />
		);
		getByText( 'January 2, 2020' );
	} );

	test( 'Confirm recent deposits does not render when no deposits', () => {
		const { container } = render( <RecentDepositsList deposits={ [] } /> );

		expect( container ).toBeEmptyDOMElement();
	} );

	test( 'Confirm new account waiting period notice does not show if outside waiting period', () => {
		global.wcpaySettings.accountStatus.deposits.completed_waiting_period = true;
		const accountOverview = createOverview( 'eur', 12300, 45600 );
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect(
			queryByText(
				/Payout scheduling becomes available after the standard 7-day waiting period for new accounts is complete/
			)
		).toBeFalsy();
	} );

	test( 'Confirm new account waiting period notice shows if within waiting period', () => {
		global.wcpaySettings.accountStatus.deposits.completed_waiting_period = false;
		const accountOverview = createOverview( 'eur', 12300, 45600 );
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { getByText, getByRole } = within( container );
		getByText(
			/Payout scheduling becomes available after the standard 7-day waiting period for new accounts is complete/
		);
		expect( getByRole( 'link', { name: /Learn more/ } ) ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/payout-schedule/#new-accounts'
		);
	} );
} );

describe( 'Deposit Schedule renders', () => {
	test( 'with a weekly schedule', () => {
		const { container } = render(
			<DepositSchedule depositsSchedule={ account.deposits_schedule } />
		);
		const descriptionText = container.textContent;

		expect( descriptionText ).toContain( 'every Monday' );
	} );
	test( 'with a monthly schedule on the 14th', () => {
		account.deposits_schedule.interval = 'monthly';
		account.deposits_schedule.monthly_anchor = 14;

		const { container } = render(
			<DepositSchedule depositsSchedule={ account.deposits_schedule } />
		);
		const descriptionText = container.textContent;

		expect( descriptionText ).toContain( 'on the 14th of every month' );
	} );
	test( 'with a monthly schedule on the last day', () => {
		account.deposits_schedule.interval = 'monthly';
		account.deposits_schedule.monthly_anchor = 31;

		const { container } = render(
			<DepositSchedule depositsSchedule={ account.deposits_schedule } />
		);
		const descriptionText = container.textContent;

		expect( descriptionText ).toContain( 'on the last day of every month' );
	} );
	test( 'with a monthly schedule on the 2nd', () => {
		account.deposits_schedule.interval = 'monthly';
		account.deposits_schedule.monthly_anchor = 2;

		const { container } = render(
			<DepositSchedule depositsSchedule={ account.deposits_schedule } />
		);
		const descriptionText = container.textContent;

		expect( descriptionText ).toContain( 'on the 2nd of every month' );
	} );
	test( 'with a daily schedule', () => {
		account.deposits_schedule.interval = 'daily';

		const { container } = render(
			<DepositSchedule depositsSchedule={ account.deposits_schedule } />
		);
		const descriptionText = container.textContent;

		expect( descriptionText ).toContain( 'every day' );
	} );
	test( 'with a manual schedule', () => {
		account.deposits_schedule.interval = 'manual';

		const { container } = render(
			<DepositSchedule depositsSchedule={ account.deposits_schedule } />
		);

		// Check that a manual schedule is not rendered.
		expect( container ).toBeEmptyDOMElement();
	} );
} );

describe( 'Suspended Deposit Notice Renders', () => {
	test( 'Component Renders', () => {
		const { container } = render( <SuspendedDepositNotice /> );
		expect( container ).toMatchSnapshot();
	} );
} );

describe( 'DepositFailureNotice Renders', () => {
	test( 'Renders DepositFailureNotice component correctly', () => {
		const { container } = render(
			<DepositFailureNotice updateAccountLink="https://example.com" />
		);
		expect( container ).toMatchSnapshot();
	} );

	test( 'Renders DepositFailureNotice when there is an errored external account', () => {
		account.default_external_accounts = [
			{
				currency: 'eur',
				status: 'new',
			},
			{
				currency: 'chf',
				status: 'errored',
			},
		];
		mockOverview( createOverview( 'chf', 12300, 45600 ) );
		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect(
			queryByText(
				/Payouts are currently paused because a recent payout failed./
			)
		).toBeInTheDocument();
	} );

	test( 'Does not render DepositFailureNotice when there is no errored external account', () => {
		account.default_external_accounts = [
			{
				currency: 'eur',
				status: 'new',
			},
			{
				currency: 'chf',
				status: 'new',
			},
		];
		mockOverview( createOverview( 'eur', 12300, 45600 ) );
		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect(
			queryByText(
				/Payouts are currently paused because a recent payout failed./
			)
		).toBeFalsy();
	} );

	test( 'Does not render DepositFailureNotice if the selected currency does not have errored external account', () => {
		account.default_external_accounts = [
			{
				currency: 'eur',
				status: 'errored',
			},
			{
				currency: 'chf',
				status: 'new',
			},
		];
		mockOverview( createOverview( 'chf', 12300, 45600 ) );
		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect(
			queryByText(
				/Payouts are currently paused because a recent payout failed./
			)
		).toBeFalsy();
	} );
} );

describe( 'Paused Deposit notice Renders', () => {
	test( 'When total balance is negative', () => {
		const accountOverview = createOverview(
			'usd',
			50, // Pending and available balance total to -50
			-100
		);
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { getByText } = within( container );
		getByText( /Payouts may be interrupted/ );
	} );
	test( 'When available balance is positive', () => {
		const accountOverview = createOverview(
			'usd',
			100,
			100 // Positive 100 available balance
		);
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect( queryByText( /Payouts may be interrupted/ ) ).toBeFalsy();
	} );
	test( 'When available balance is negative', () => {
		const accountOverview = createOverview(
			'usd',
			100,
			-100 // Negative 100 available balance
		);
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect( queryByText( /Payouts may be interrupted/ ) ).toBeFalsy();
	} );
} );

describe( 'Minimum Deposit Amount Notice', () => {
	test( 'When available balance is below the minimum threshold', () => {
		const accountOverview = createOverview( 'eur', 100, 100 );
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { getByText } = within( container );
		getByText(
			/Payouts are paused while your available funds balance remains below €5.00/
		);
	} );

	test( 'When available balance equals the minimum threshold', () => {
		const accountOverview = createOverview( 'eur', 100, 500 );
		mockOverview( accountOverview );

		const { container } = render( <DepositsOverview /> );
		const { queryByText } = within( container );
		expect(
			queryByText(
				/Payouts are paused while your available funds balance remains below/
			)
		).toBeFalsy();
	} );
} );
