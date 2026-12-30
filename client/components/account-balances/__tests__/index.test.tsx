/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AccountBalances from '..';
import {
	useAllDepositsOverviews,
	useInstantDeposit,
} from 'wcpay/data/deposits';
import { useSelectedCurrency } from 'wcpay/overview/hooks';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';
import type * as AccountOverview from 'wcpay/types/account-overview';

const mockAccount: AccountOverview.Account = {
	default_currency: 'USD',
	deposits_blocked: false,
	deposits_disabled: false,
	deposits_schedule: {
		delay_days: 17,
		interval: 'weekly',
		weekly_anchor: 'Monday',
		monthly_anchor: 1,
	},
	default_external_accounts: [],
};

// Mock the wcpaySettings localized variables needed by these tests.
declare const global: {
	wcpaySettings: {
		accountDefaultCurrency: string;
		zeroDecimalCurrencies: string[];
		currencyData: Record< string, any >;
		connect: {
			country: string;
		};
		instantDepositsPreviouslyEligible: boolean;
		dateFormat: string;
		timeFormat: string;
	};
};
const mockWcPaySettings = {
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
	},
	instantDepositsPreviouslyEligible: false,
	dateFormat: 'M j, Y',
	timeFormat: 'g:iA',
};

jest.mock( 'wcpay/data/deposits', () => ( {
	useAllDepositsOverviews: jest.fn(),
	useInstantDeposit: jest.fn(),
} ) );

jest.mock( 'wcpay/overview/hooks', () => ( {
	useSelectedCurrency: jest.fn(),
} ) );

const mockUseAllDepositsOverviews =
	useAllDepositsOverviews as jest.MockedFunction<
		typeof useAllDepositsOverviews
	>;
const mockUseSelectedCurrency = useSelectedCurrency as jest.MockedFunction<
	typeof useSelectedCurrency
>;

// Mocks the DepositsOverviews hook to return the given currencies.
const mockOverviews = (
	currencies: AccountOverview.Overview[],
	account: Partial< AccountOverview.Account > = {}
) => {
	mockUseAllDepositsOverviews.mockReturnValue( {
		overviews: {
			currencies: currencies,
			account: { ...mockAccount, ...account },
		},
		isLoading: currencies === null || ! currencies.length,
	} );
};

// Mocks the useSelectedCurrency hook to return no previously selected currency.
const mockSetSelectedCurrency = jest.fn();

const mockUseInstantDeposit = useInstantDeposit as jest.MockedFunction<
	typeof useInstantDeposit
>;
mockUseInstantDeposit.mockReturnValue( {
	deposit: undefined,
	inProgress: false,
	// eslint-disable-next-line @typescript-eslint/no-empty-function
	submit: () => {},
} );

// Creates a mock Overview object for the given currency code and balance amounts.
const createMockOverview = (
	currencyCode: string,
	pendingAmount: number,
	availableAmount: number,
	instantAmount: number
): AccountOverview.Overview => {
	return {
		currency: currencyCode,
		pending: {
			amount: pendingAmount,
			currency: currencyCode,
			source_types: [],
		},
		available: {
			amount: availableAmount,
			currency: currencyCode,
			source_types: [],
		},
		lastPaid: {
			id: '123',
			type: 'deposit',
			amount: 0,
			automatic: false,
			currency: null,
			bankAccount: null,
			created: 1577987162000,
			date: 1577987162000,
			fee: 0,
			fee_percentage: 0,
			status: 'paid',
		},
		instant: {
			currency: currencyCode,
			amount: instantAmount,
			fee: 0,
			net: 0,
			fee_percentage: 0,
		},
	};
};

describe( 'AccountBalances', () => {
	const originalSettings = global.wcpaySettings;
	let restoreAnnouncements: () => void;

	beforeEach( () => {
		restoreAnnouncements = preserveWordPressAnnouncements();
		global.wcpaySettings = { ...originalSettings, ...mockWcPaySettings };
		mockUseSelectedCurrency.mockReturnValue( {
			selectedCurrency: undefined,
			setSelectedCurrency: mockSetSelectedCurrency,
		} );
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
		restoreAnnouncements();
	} );

	test( 'renders the first currency when no currency was selected', () => {
		mockOverviews( [
			createMockOverview( 'usd', 10000, 20000, 0 ),
			createMockOverview( 'jpy', 2000, 9000, 0 ),
		] );

		// Use a query method returned by the render function: (you could also use `container` which will represent `document`)
		const { getByText, getByLabelText } = render( <AccountBalances /> );

		getByText( 'Total balance' );
		getByText( 'Available funds' );

		const totalAmount = getByLabelText( 'Total balance' );
		const availableAmount = getByLabelText( 'Available funds' );

		// Check the total and available amounts are rendered correctly.
		expect( totalAmount ).toHaveTextContent( '$300.00' );
		expect( availableAmount ).toHaveTextContent( '$200.00' );
	} );

	test( 'renders JPY currency correctly', () => {
		mockOverviews( [ createMockOverview( 'jpy', 12300, 4560, 0 ) ] );

		const { getByText, getByLabelText } = render( <AccountBalances /> );

		getByText( 'Total balance' );
		getByText( 'Available funds' );

		const totalAmount = getByLabelText( 'Total balance' );
		const availableAmount = getByLabelText( 'Available funds' );

		// Check the total and available amounts are rendered correctly.
		expect( totalAmount ).toHaveTextContent( '¥169' );
		expect( availableAmount ).toHaveTextContent( '¥46' );
	} );

	test( 'renders with selected currency correctly when multiple deposit currencies exist', () => {
		mockOverviews( [
			createMockOverview( 'eur', 7660, 2739, 0 ),
			createMockOverview( 'usd', 84875, 47941, 0 ),
			createMockOverview( 'jpy', 2000, 9000, 0 ),
		] );
		mockUseSelectedCurrency.mockReturnValue( {
			selectedCurrency: 'jpy',
			setSelectedCurrency: mockSetSelectedCurrency,
		} );

		const { getByLabelText } = render( <AccountBalances /> );

		const totalAmount = getByLabelText( 'Total balance' );
		const availableAmount = getByLabelText( 'Available funds' );

		// Check the total and available amounts are rendered correctly.
		expect( totalAmount ).toHaveTextContent( '¥110' );
		expect( availableAmount ).toHaveTextContent( '¥90' );
	} );

	test( 'renders default currency when invalid selected currency', () => {
		mockOverviews( [
			createMockOverview( 'eur', 7660, 2739, 0 ),
			createMockOverview( 'usd', 84875, 47941, 0 ),
			createMockOverview( 'jpy', 2000, 9000, 0 ),
		] );
		mockUseSelectedCurrency.mockReturnValue( {
			// Invalid currency code.
			selectedCurrency: '1234',
			setSelectedCurrency: mockSetSelectedCurrency,
		} );

		const { getByLabelText } = render( <AccountBalances /> );

		const totalAmount = getByLabelText( 'Total balance' );
		const availableAmount = getByLabelText( 'Available funds' );

		// Check the total and available amounts are rendered correctly.
		expect( totalAmount ).toHaveTextContent( '€103.99' );
		expect( availableAmount ).toHaveTextContent( '€27.39' );
	} );

	test( 'renders the correct tooltip text for the available balance', () => {
		mockOverviews( [ createMockOverview( 'usd', 10000, 20000, 0 ) ] );
		render( <AccountBalances /> );

		// Check the tooltips are rendered correctly.
		const tooltipButton = screen.getByRole( 'button', {
			name: 'Available funds tooltip',
		} );
		fireEvent.click( tooltipButton );
		const tooltip = screen.getByRole( 'tooltip', {
			name: /Available funds have completed processing and are ready to be dispatched to your bank account./,
		} );
		expect( within( tooltip ).getByRole( 'link' ) ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/payout-schedule/'
		);
	} );

	test( 'renders the correct tooltip text for a negative available balance', () => {
		mockOverviews( [ createMockOverview( 'usd', 10000, -20000, 0 ) ] );
		render( <AccountBalances /> );

		// Check the tooltips are rendered correctly.
		const tooltipButton = screen.getByRole( 'button', {
			name: 'Available funds tooltip',
		} );
		fireEvent.click( tooltipButton );
		const tooltip = screen.getByRole( 'tooltip', {
			// Regex optional group for `(opens in a new tab)`.
			name: /Negative account balance\? .*Discover why\./,
		} );
		expect( within( tooltip ).getAllByRole( 'link' )[ 1 ] ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/fees/account-showing-negative-balance/'
		);
	} );

	test( 'renders the correct tooltip text for a negative total balance', () => {
		mockOverviews( [ createMockOverview( 'usd', -30000, 20000, 0 ) ] );
		render( <AccountBalances /> );

		// Check the tooltips are rendered correctly.
		const tooltipButton = screen.getByRole( 'button', {
			name: 'Total balance tooltip',
		} );
		fireEvent.click( tooltipButton );
		const tooltip = screen.getByRole( 'tooltip', {
			// Regex optional group for `(opens in a new tab)`.
			name: /Negative account balance\? .*Discover why\./,
		} );
		expect( within( tooltip ).getAllByRole( 'link' )[ 1 ] ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/fees/account-showing-negative-balance/'
		);
	} );

	test( 'renders the correct tooltip text for the total balance', () => {
		mockOverviews( [ createMockOverview( 'usd', 10000, 20000, 0 ) ] );

		const { container } = render( <AccountBalances /> );
		expect( container ).toMatchSnapshot();

		// Check the tooltips are rendered correctly.
		const tooltipButton = screen.getByRole( 'button', {
			name: 'Total balance tooltip',
		} );
		fireEvent.click( tooltipButton );
		const tooltip = screen.getByRole( 'tooltip', {
			name: /Total balance combines both pending funds \(transactions under processing\) and available funds \(ready for payout\)\./,
		} );
		expect( within( tooltip ).getByRole( 'link' ) ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/payout-schedule/'
		);
	} );

	test( 'renders instant deposit button correctly', () => {
		mockOverviews( [ createMockOverview( 'usd', 10000, 20000, 30000 ) ] );
		render( <AccountBalances /> );

		screen.getByRole( 'button', {
			name: 'Get $300.00 now',
		} );
	} );

	test( 'does not render instant deposit button when instant amount is 0', () => {
		mockOverviews( [ createMockOverview( 'usd', 10000, 20000, 0 ) ] );
		render( <AccountBalances /> );

		expect(
			screen.queryByRole( 'button', { name: /^Get .* now$/ } )
		).not.toBeInTheDocument();
	} );

	test( 'does not render instant deposit button when instant is undefined', () => {
		const mockOverview = createMockOverview( 'usd', 10000, 20000, 0 );
		mockOverview.instant = undefined;
		mockOverviews( [ mockOverview ] );
		render( <AccountBalances /> );

		expect(
			screen.queryByRole( 'button', { name: /^Get .* now$/ } )
		).not.toBeInTheDocument();
	} );

	test( 'does not render ineligibility notice when not previously eligible', () => {
		const mockOverview = createMockOverview( 'usd', 10000, 20000, 0 );
		mockOverview.instant = undefined;
		mockOverviews( [ mockOverview ] );
		const { container } = render( <AccountBalances /> );

		expect(
			within( container ).queryByText(
				/Instant payouts are currently unavailable/
			)
		).not.toBeInTheDocument();
	} );

	describe( 'when instant payouts were possible before and there is none now', () => {
		beforeEach( () => {
			global.wcpaySettings.instantDepositsPreviouslyEligible = true;
			jest.spyOn( Date, 'now' ).mockReturnValue(
				Date.parse( '2026-12-29T10:00:00Z' )
			);
		} );
		afterEach( () => jest.mocked( Date.now ).mockRestore() );

		const getOverview = (
			currencyCode: string,
			instant?: Partial< AccountOverview.InstantBalance >,
			{ pending = 0, available = 0 } = {}
		) => {
			const overview = createMockOverview(
				currencyCode,
				pending,
				available,
				0
			);
			return {
				...overview,
				instant:
					instant &&
					( {
						...overview.instant,
						...instant,
					} as AccountOverview.InstantBalance ),
			};
		};
		const documentation =
			'https://woocommerce.com/document/woopayments/payouts/';
		const unavailable = {
			status: 'is-warning',
			text: /Instant payouts are currently unavailable for your account\. Learn about eligibility requirements/,
			link: `${ documentation }instant-payouts/`,
		};
		const limits = {
			status: 'is-info',
			text: /An instant payout isn't possible right now\. Learn about payout limits/,
			link: `${ documentation }instant-payouts/#payout-limits`,
		};
		const nextAllowedAt = { next_allowed_at: '2026-12-30 00:05:00' };

		test.each( [
			[
				'the account is not eligible',
				[ getOverview( 'usd' ) ],
				{},
				unavailable,
			],
			[
				'only another currency has funds for one',
				[
					getOverview( 'eur' ),
					getOverview( 'usd', { amount: 5000 } ),
				],
				{},
				unavailable,
			],
			[
				'the whole balance is not above zero',
				[
					getOverview(
						'usd',
						{},
						{ pending: 3000, available: -5000 }
					),
				],
				{},
				{
					status: 'is-info',
					text: 'No funds are available for an instant payout right now.',
				},
			],
			[
				'the available funds are not enough',
				[ getOverview( 'usd', {}, { available: 3000 } ) ],
				{},
				limits,
			],
			[
				'the pending funds are not enough',
				[ getOverview( 'usd', {}, { pending: 3000 } ) ],
				{},
				limits,
			],
			[
				'there was one in the last 24 hours, and another currency is shown',
				[
					getOverview( 'eur' ),
					getOverview( 'usd', nextAllowedAt, { available: 3000 } ),
				],
				{},
				{
					status: 'is-info',
					// In the store's timezone, which is New York's here.
					text: 'You can get one instant payout every 24 hours. The next one is possible from Dec 29, 2026, 7:05PM EST.',
				},
			],
			[
				'payouts are paused',
				[ getOverview( 'usd', nextAllowedAt ) ],
				{ deposits_blocked: true },
				{
					status: 'is-warning',
					text: /Payouts are paused\. See why/,
					link: `${ documentation }why-payouts-suspended/`,
				},
			],
		] )( 'says why: %s', ( name, currencies, account, expected ) => {
			mockOverviews( currencies, account );
			const { container } = render( <AccountBalances /> );

			const notice = container.querySelector( '.wcpay-inline-notice' );
			expect( notice ).toHaveClass( expected.status );
			expect( notice ).toHaveTextContent( expected.text );
			expect(
				within( notice as HTMLElement )
					.queryAllByRole( 'link' )
					.map( ( link ) => link.getAttribute( 'href' ) )
			).toEqual( 'link' in expected ? [ expected.link ] : [] );
		} );
	} );

	test( 'does not render ineligibility notice when eligible with funds', () => {
		global.wcpaySettings.instantDepositsPreviouslyEligible = true;
		mockOverviews( [ createMockOverview( 'usd', 10000, 20000, 30000 ) ] );
		const { container } = render( <AccountBalances /> );

		// The button should be shown, not the ineligibility notice.
		expect(
			screen.getByRole( 'button', { name: 'Get $300.00 now' } )
		).toBeInTheDocument();
		expect(
			within( container ).queryByText(
				/Instant payouts are currently unavailable/
			)
		).not.toBeInTheDocument();
	} );
} );
