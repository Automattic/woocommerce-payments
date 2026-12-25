/** @format */

/**
 * External dependencies
 */
import React, { act } from 'react';
import { render, screen, within } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import {
	getHistory,
	getQuery,
	updateQueryString,
} from '@woocommerce/navigation';
import { useUserPreferences } from '@woocommerce/data';
import { PAYMENT_METHOD_BRANDS } from 'wcpay/constants/payment-method';

/**
 * Internal dependencies
 */
import {
	setupUserWithFakeTimers,
	cleanupUserWithFakeTimers,
} from 'jest-utils/user-event-timers';
import { TransactionsList } from '..';
import {
	useTransactions,
	useTransactionsSummary,
} from 'wcpay/data/transactions';
import type { Transaction } from 'wcpay/data/transactions/hooks';
import { overrideWindowMethod } from 'jest-utils/browser-state';

jest.mock( '@woocommerce/data', () => {
	const actualModule = jest.requireActual( '@woocommerce/data' );

	return {
		...actualModule,
		useUserPreferences: jest.fn(),
	};
} );

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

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

jest.mock( 'wcpay/data/transactions', () => ( {
	useTransactions: jest.fn(),
	useTransactionsSummary: jest.fn(),
} ) );

// Mock dateI18n
jest.mock( '@wordpress/date', () => ( {
	dateI18n: jest.fn( ( format, date ) => {
		return jest
			.requireActual( '@wordpress/date' )
			.dateI18n( format, date, 'UTC' ); // Ensure UTC is used
	} ),
} ) );

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;

const mockUseTransactions = useTransactions as jest.MockedFunction<
	typeof useTransactions
>;

const mockUseTransactionsSummary =
	useTransactionsSummary as jest.MockedFunction<
		typeof useTransactionsSummary
	>;

const mockUseUserPreferences = useUserPreferences as jest.MockedFunction<
	typeof useUserPreferences
>;

function expectTransactionCell(
	table: HTMLElement,
	row: HTMLTableRowElement,
	heading: RegExp,
	value: string
) {
	const header = within( table ).getByRole< HTMLTableCellElement >(
		'columnheader',
		{
			name: heading,
		}
	);
	const cell = within( row ).getByRole( 'cell', { name: value } );
	expect( cell ).toBe( row.cells[ header.cellIndex ] );
	expect( cell ).toBeVisible();
	return cell;
}

declare const global: {
	wcpaySettings: {
		accountStatus: {
			country: string;
		};
		isSubscriptionsActive: boolean;
		featureFlags: {
			customSearch: boolean;
		};
		zeroDecimalCurrencies: string[];
		currentUserEmail: string;
		connect: {
			country: string;
		};
		currencyData: {
			[ key: string ]: {
				code: string;
				symbol: string;
				symbolPosition: string;
				thousandSeparator: string;
				decimalSeparator: string;
				precision: number;
			};
		};
	};
	wooPaymentsPaymentMethodsConfig: Record< string, { title: string } >;
};

const getMockTransactions: () => Transaction[] = () => [
	{
		available_on: '',
		transaction_id: 'txn_j23jda9JJa',
		date: '2020-01-02 17:46:02',
		type: 'refund',
		source: PAYMENT_METHOD_BRANDS.VISA,
		order: {
			id: 123,
			number: 'custom-123',
			url: 'https://example.com/order/123',
			// eslint-disable-next-line camelcase
			customer_url: 'https://example.com/customer/my-name',
			customer_name: '',
			customer_email: '',
			ip_address: '127.0.0.1',
		},
		channel: 'online',
		source_identifier: '1234',
		customer_name: 'Another customer',
		customer_email: 'another@customer.com',
		customer_country: 'US',
		charge_id: 'ch_j23w39dsajda',
		amount: 1000,
		fees: 50,
		net: 950,
		currency: 'usd',
		customer_amount: 1000,
		customer_currency: 'usd',
		risk_level: 0,
		deposit_id: undefined,
		loan_id: undefined,
		payment_intent_id: 'pi_mock',
	},
	{
		transaction_id: 'txn_oa9kaKaa8',
		date: '2020-01-05 04:22:59',
		available_on: '2020-01-07 00:00:00',
		type: 'charge',
		source: PAYMENT_METHOD_BRANDS.MASTERCARD,
		order: {
			id: 123,
			number: 'custom-125',
			url: 'https://example.com/order/125',
			// eslint-disable-next-line camelcase
			customer_url: 'https://example.com/customer/my-name',
			customer_name: '',
			customer_email: '',
			ip_address: '127.0.0.1',
		},
		channel: 'online',
		source_identifier: '1234',
		customer_name: 'My name',
		customer_email: 'a@b.com',
		customer_country: 'US',
		charge_id: 'ch_j239jda',
		amount: 1500,
		fees: 50,
		net: 1450,
		currency: 'usd',
		customer_amount: 3000,
		customer_currency: 'mok',
		risk_level: 2,
		deposit_id: 'po_mock',
		loan_id: 'flxln_mock',
		payment_intent_id: 'pi_mock',
	},
	{
		available_on: '',
		transaction_id: 'txn_mmtr89gjh5',
		date: '2020-01-02 19:55:05',
		type: 'charge',
		source: PAYMENT_METHOD_BRANDS.VISA,
		order: {
			id: 123,
			number: 'custom-335',
			url: 'https://example.com/order/335',
			// eslint-disable-next-line camelcase
			customer_url: 'https://example.com/customer/my-name',
			customer_name: '',
			customer_email: '',
			ip_address: '127.0.0.1',
		},
		channel: 'in_person',
		source_identifier: '1234',
		source_device: 'ios',
		customer_name: 'Best customer',
		customer_email: 'best@customer.com',
		customer_country: 'US',
		charge_id: 'ch_rskkmpe46yu',
		amount: 2000,
		fees: 75,
		net: 1925,
		currency: 'usd',
		customer_amount: 2000,
		customer_currency: 'usd',
		risk_level: 0,
		deposit_id: undefined,
		loan_id: undefined,
	},
];

let user: ReturnType< typeof setupUserWithFakeTimers >;

async function sortBy(
	field: string,
	rerender: ( ui: React.ReactElement ) => void
) {
	await user.click( screen.getByRole( 'button', { name: field } ) );
	rerender( <TransactionsList /> );
}

describe( 'Transactions list', () => {
	let incomingLocation: ReturnType< typeof getHistory >[ 'location' ];
	let incomingUrl: string;
	let incomingSettings: typeof global.wcpaySettings;
	let incomingPaymentMethods: PropertyDescriptor | undefined;

	beforeEach( () => {
		user = setupUserWithFakeTimers();
		incomingUrl =
			window.location.pathname +
			window.location.search +
			window.location.hash;
		incomingLocation = getHistory().location;
		getHistory().replace( '/wp-admin/admin.php?page=wc-admin' );
		incomingSettings = global.wcpaySettings;
		incomingPaymentMethods = Object.getOwnPropertyDescriptor(
			window,
			'wooPaymentsPaymentMethodsConfig'
		);

		mockUseTransactions.mockReturnValue( {
			transactions: getMockTransactions(),
			isLoading: false,
			transactionsError: undefined,
		} );
		mockUseTransactionsSummary.mockReturnValue( {
			transactionsSummary: {
				count: 10,
				currency: 'usd',
				store_currencies: [ 'usd' ],
				fees: 100,
				total: 1000,
				net: 900,
			},
			isLoading: false,
		} );

		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: jest.fn(),
			wc_payments_transactions_hidden_columns: '',
			isRequesting: false,
		} as any );

		global.wcpaySettings = {
			...incomingSettings,
			accountStatus: {
				country: 'US',
			},
			featureFlags: {
				customSearch: true,
			},
			isSubscriptionsActive: false,
			zeroDecimalCurrencies: [],
			currentUserEmail: 'mock@example.com',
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
		};

		global.wooPaymentsPaymentMethodsConfig = {};

		window.wcpaySettings.dateFormat = 'M j, Y';
		window.wcpaySettings.timeFormat = 'g:iA';
	} );

	afterEach( () =>
		cleanupUserWithFakeTimers( () => {
			global.wcpaySettings = incomingSettings;
			if ( incomingPaymentMethods ) {
				Object.defineProperty(
					window,
					'wooPaymentsPaymentMethodsConfig',
					incomingPaymentMethods
				);
			} else {
				delete window.wooPaymentsPaymentMethodsConfig;
			}
			getHistory().replace( incomingUrl, incomingLocation.state );
		} )
	);

	test( 'renders correctly when filtered by payout', async () => {
		mockUseTransactions.mockReturnValue( {
			transactions: getMockTransactions().filter(
				( txn: Transaction ) => txn.deposit_id === 'po_mock'
			),
			transactionsError: undefined,
			isLoading: false,
		} );

		mockUseTransactionsSummary.mockReturnValue( {
			transactionsSummary: {
				count: 1,
				currency: 'usd',
				store_currencies: [ 'usd' ],
				fees: 50,
				total: 1500,
				net: 1450,
			},
			isLoading: false,
		} );

		render( <TransactionsList depositId="po_mock" /> );

		expect(
			screen.getByRole( 'heading', { name: 'Transactions' } )
		).toBeVisible();
		const payoutTable = screen.getByRole( 'table', {
			name: 'Transactions',
		} );
		const table = within( payoutTable );
		const payoutRow = table.getByRole< HTMLTableRowElement >( 'row', {
			name: /custom-125/,
		} );
		const row = within( payoutRow );
		expect( table.getAllByRole( 'row' ) ).toHaveLength( 2 );
		expect(
			row.getByRole( 'link', { name: 'Jan 5, 2020 / 4:22AM' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock&transaction_id=txn_oa9kaKaa8&transaction_type=charge'
		);
		expect(
			row.getByRole( 'link', { name: 'custom-125' } )
		).toHaveAttribute( 'href', 'https://example.com/order/125' );
		const amount = expectTransactionCell(
			payoutTable,
			payoutRow,
			/^Amount in Payout Currency/,
			'$15.00'
		);
		expectTransactionCell( payoutTable, payoutRow, /^Fees/, '-$0.50' );
		expectTransactionCell( payoutTable, payoutRow, /^Net/, '$14.50' );
		expect(
			table.queryByRole( 'columnheader', { name: 'Payout date' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'All transactions' } )
		).not.toBeInTheDocument();
		expect( screen.getByRole( 'combobox' ) ).toHaveAttribute(
			'aria-autocomplete',
			'list'
		);
		expect(
			screen.getByRole( 'button', { name: 'Export' } )
		).toBeEnabled();
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^1\s*transaction\s*\$15\.00\s*total\s*\$0\.50\s*fees\s*\$14\.50\s*net$/
		);
		expect( mockUseTransactions ).toHaveBeenLastCalledWith(
			expect.any( Object ),
			'po_mock'
		);
		expect( mockUseTransactionsSummary ).toHaveBeenLastCalledWith(
			expect.any( Object ),
			'po_mock'
		);

		// The conversion control is a focusable span without an accessible name.
		const indicator = within( amount ).getByTestId(
			'conversion-indicator'
		);
		await user.hover( indicator );
		await act( async () => {
			jest.advanceTimersByTime( 700 );
		} );
		expect( screen.getByRole( 'tooltip' ) ).toHaveTextContent(
			/^Converted from MOK 30\.00$/
		);
	} );

	describe( 'when not filtered by payout', () => {
		function expectSortingToBe( field: string, direction: string ) {
			expect( getQuery().orderby ).toEqual( field );
			expect( getQuery().order ).toEqual( direction );
			const useTransactionsCall =
				mockUseTransactions.mock.calls[
					mockUseTransactions.mock.calls.length - 1
				];
			expect( useTransactionsCall[ 0 ].orderby ).toEqual( field );
			expect( useTransactionsCall[ 0 ].order ).toEqual( direction );
		}

		test( 'renders correctly', () => {
			render( <TransactionsList /> );

			expect(
				screen.getByRole( 'button', { name: 'All transactions' } )
			).toBeVisible();
			expect( screen.getByRole( 'combobox' ) ).toHaveAttribute(
				'aria-autocomplete',
				'list'
			);
			expect(
				screen.getByRole( 'button', { name: 'Export' } )
			).toBeEnabled();
			expect(
				screen.queryByRole( 'button', { name: 'All currencies' } )
			).not.toBeInTheDocument();
			const transactionsTable = screen.getByRole( 'table', {
				name: 'Transactions',
			} );
			const table = within( transactionsTable );
			expect(
				table
					.getAllByRole( 'rowheader' )
					.map( ( cell ) => cell.textContent )
			).toStrictEqual( [
				'Jan 2, 2020 / 5:46PM',
				'Jan 5, 2020 / 4:22AM',
				'Jan 2, 2020 / 7:55PM',
			] );
			expect(
				table.getByRole( 'button', { name: 'Date and time' } )
			).toHaveAccessibleDescription(
				'Sort by Date and time in ascending order'
			);
			for ( const name of [
				'Amount in Payout Currency',
				'Fees',
				'Net',
			] ) {
				expect(
					table.getByRole( 'button', { name } )
				).toHaveAccessibleDescription(
					`Sort by ${ name } in descending order`
				);
			}
			for ( const name of [
				'Type',
				'Sales channel',
				'Order number',
				'Payment Method',
				'Customer',
				'Payout date',
			] ) {
				expect(
					table.getByRole( 'columnheader', { name } )
				).toBeVisible();
			}
			expect(
				table.queryByRole( 'columnheader', {
					name: 'Subscription number',
				} )
			).not.toBeInTheDocument();

			const refundRow = table.getByRole< HTMLTableRowElement >( 'row', {
				name: /custom-123/,
			} );
			const refund = within( refundRow );
			expect(
				refund.getByRole( 'link', { name: 'Jan 2, 2020 / 5:46PM' } )
			).toHaveAttribute(
				'href',
				'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock&transaction_id=txn_j23jda9JJa&transaction_type=refund'
			);
			const orderCell = expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Order number$/,
				'custom-123'
			);
			expect( within( orderCell ).getByRole( 'link' ) ).toHaveAttribute(
				'href',
				'https://example.com/order/123'
			);
			const customerCell = expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Customer$/,
				'Another customer'
			);
			expect(
				within( customerCell ).getByRole( 'link' )
			).toHaveAttribute( 'href', 'https://example.com/customer/my-name' );
			expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Type$/,
				'Refund'
			);
			expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Sales channel$/,
				'Online store'
			);
			expect(
				refund.getByRole( 'cell', { name: /Future payout/ } )
			).toBeVisible();
			expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Amount in Payout Currency/,
				'$10.00'
			);
			expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Fees/,
				'-$0.50'
			);
			expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Net/,
				'$9.50'
			);
			expect( refund.getByLabelText( 'Visa' ) ).toBeVisible();
			expect( refund.getByText( /1234/ ) ).toBeVisible();

			const paid = within(
				table.getByRole( 'row', { name: /custom-125/ } )
			);
			expect(
				paid.getByRole( 'link', { name: 'Jan 7, 2020' } )
			).toHaveAttribute(
				'href',
				'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_mock'
			);
			expect( paid.getByLabelText( 'Mastercard' ) ).toBeVisible();
			const inPersonRow = table.getByRole< HTMLTableRowElement >( 'row', {
				name: /custom-335/,
			} );
			const inPerson = within( inPersonRow );
			expect(
				inPerson.getByRole( 'cell', { name: /In-Person/ } )
			).toBeVisible();
			expectTransactionCell(
				transactionsTable,
				inPersonRow,
				/^Amount in Payout Currency/,
				'$20.00'
			);
			expectTransactionCell(
				transactionsTable,
				inPersonRow,
				/^Fees/,
				'-$0.75'
			);
			expectTransactionCell(
				transactionsTable,
				inPersonRow,
				/^Net/,
				'$19.25'
			);
			expect(
				inPerson.getByRole( 'link', { name: 'Jan 2, 2020 / 7:55PM' } )
			).toHaveAttribute(
				'href',
				'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=ch_rskkmpe46yu&transaction_id=txn_mmtr89gjh5&transaction_type=charge'
			);
			expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
				/^10\s*transactions\s*\$10\.00\s*total\s*\$1\.00\s*fees\s*\$9\.00\s*net$/
			);
		} );

		test( 'sorts by default field date', async () => {
			const { rerender } = render( <TransactionsList /> );
			await sortBy( 'Date and time', rerender );
			expectSortingToBe( 'date', 'asc' );

			await sortBy( 'Date and time', rerender );
			expectSortingToBe( 'date', 'desc' );
		} );

		test( 'sorts by amount', async () => {
			const { rerender } = render( <TransactionsList /> );
			await sortBy( 'Amount in Payout Currency', rerender );
			expectSortingToBe( 'amount', 'desc' );

			await sortBy( 'Amount in Payout Currency', rerender );
			expectSortingToBe( 'amount', 'asc' );
		} );

		test( 'sorts by fees', async () => {
			const { rerender } = render( <TransactionsList /> );
			await sortBy( 'Fees', rerender );
			expectSortingToBe( 'fees', 'desc' );

			await sortBy( 'Fees', rerender );
			expectSortingToBe( 'fees', 'asc' );
		} );

		test( 'sorts by net', async () => {
			const { rerender } = render( <TransactionsList /> );
			await sortBy( 'Net', rerender );
			expectSortingToBe( 'net', 'desc' );

			await sortBy( 'Net', rerender );
			expectSortingToBe( 'net', 'asc' );
		} );

		test.each( [
			{
				suffix: '',
				count: 10,
				total: 1000,
				fees: 100,
				net: 900,
				text: /^10\s*transactions\s*\$10\.00\s*total\s*\$1\.00\s*fees\s*\$9\.00\s*net$/,
			},
			{
				suffix: ' with a single transaction',
				count: 1,
				total: 1500,
				fees: 50,
				net: 1450,
				text: /^1\s*transaction\s*\$15\.00\s*total\s*\$0\.50\s*fees\s*\$14\.50\s*net$/,
			},
		] )(
			'renders table summary only when the transactions summary data is available$suffix',
			( { count, total, fees, net, text } ) => {
				if ( count === 1 ) {
					mockUseTransactions.mockReturnValue( {
						transactions: [ getMockTransactions()[ 1 ] ],
						isLoading: false,
						transactionsError: undefined,
					} );
				}
				const transactionsSummary = {
					count,
					currency: 'usd',
					store_currencies: [ 'usd' ],
					fees,
					total,
					net,
				};
				mockUseTransactionsSummary.mockReturnValue( {
					transactionsSummary: { count },
					isLoading: false,
				} );

				const { rerender } = render( <TransactionsList /> );
				expect(
					screen.queryByRole( 'complementary' )
				).not.toBeInTheDocument();

				mockUseTransactionsSummary.mockReturnValue( {
					transactionsSummary,
					isLoading: true,
				} );
				rerender( <TransactionsList /> );
				expect(
					screen.queryByRole( 'complementary' )
				).not.toBeInTheDocument();

				mockUseTransactionsSummary.mockReturnValue( {
					transactionsSummary,
					isLoading: false,
				} );
				rerender( <TransactionsList /> );
				expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
					text
				);
			}
		);

		test( 'renders table with a TTP source device', () => {
			const { container } = render( <TransactionsList /> );
			const ttpLogo = container.querySelectorAll(
				'.woocommerce-taptopay__icon'
			);

			expect( ttpLogo ).toHaveLength( 1 );
		} );
	} );

	test( 'subscription column renders correctly', () => {
		global.wcpaySettings.isSubscriptionsActive = true;

		const mockTransactions = getMockTransactions();
		mockTransactions[ 0 ].order.subscriptions = [
			{
				number: 'custom-246',
				url: 'https://example.com/subscription/246',
			},
		];
		mockTransactions[ 1 ].order.subscriptions = [];

		mockUseTransactions.mockReturnValue( {
			transactions: mockTransactions,
			isLoading: false,
			transactionsError: undefined,
		} );

		mockUseTransactionsSummary.mockReturnValue( {
			transactionsSummary: {
				count: 10,
				currency: 'usd',
				store_currencies: [ 'usd' ],
				fees: 100,
				total: 1000,
				net: 900,
			},
			isLoading: false,
		} );

		render( <TransactionsList /> );

		const table = within(
			screen.getByRole( 'table', { name: 'Transactions' } )
		);
		expect(
			table.getByRole( 'columnheader', { name: /Subscription/ } )
		).toBeVisible();
		const subscribed = within(
			table.getByRole( 'row', { name: /custom-123/ } )
		);
		expect(
			subscribed.getByRole( 'link', { name: 'custom-246' } )
		).toHaveAttribute( 'href', 'https://example.com/subscription/246' );
		expect(
			table.getAllByRole( 'link', { name: 'custom-246' } )
		).toHaveLength( 1 );
	} );

	test( 'renders correctly when can filter by several currencies', async () => {
		mockUseTransactionsSummary.mockReturnValue( {
			transactionsSummary: {
				count: 10,
				currency: 'usd',
				store_currencies: [ 'eur', 'usd' ],
				fees: 100,
				total: 1000,
				net: 900,
			},
			isLoading: false,
		} );

		const { rerender } = render( <TransactionsList /> );
		expect(
			screen.getByRole( 'table', { name: 'Transactions' } )
		).toBeVisible();
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^10\s*transactions$/
		);
		expect( screen.getByText( /Deposit currency/ ) ).toBeVisible();
		await user.click(
			screen.getByRole( 'button', { name: 'All currencies' } )
		);

		expect(
			screen.getByRole( 'button', { name: 'Euro' } )
		).toBeInTheDocument();
		await user.click(
			screen.getByRole( 'button', { name: 'United States (US) dollar' } )
		);
		rerender( <TransactionsList /> );
		expect( getQuery().store_currency_is ).toBe( 'usd' );
		expect( mockUseTransactions ).toHaveBeenLastCalledWith(
			expect.objectContaining( { store_currency_is: 'usd' } ),
			''
		);
		expect(
			screen.getByRole( 'button', { name: 'United States (US) dollar' } )
		).toBeVisible();
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^10\s*transactions\s*\$10\.00\s*total\s*\$1\.00\s*fees\s*\$9\.00\s*net$/
		);
	} );

	test( 'renders correctly when filtered by currency', () => {
		updateQueryString( { store_currency_is: 'usd' }, '/', {} );

		render( <TransactionsList /> );
		expect(
			screen.getByRole( 'table', { name: 'Transactions' } )
		).toBeVisible();
		expect(
			screen.queryByText( /Deposit currency/ )
		).not.toBeInTheDocument();
		expect( mockUseTransactions ).toHaveBeenLastCalledWith(
			expect.objectContaining( { store_currency_is: 'usd' } ),
			''
		);
		expect( mockUseTransactionsSummary ).toHaveBeenLastCalledWith(
			expect.objectContaining( { store_currency_is: 'usd' } ),
			''
		);
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^10\s*transactions\s*\$10\.00\s*total\s*\$1\.00\s*fees\s*\$9\.00\s*net$/
		);
	} );

	test( 'renders columns hidden as per user preferences', () => {
		mockUseTransactions.mockReturnValue( {
			transactions: getMockTransactions(),
			isLoading: false,
			transactionsError: undefined,
		} );

		mockUseTransactionsSummary.mockReturnValue( {
			transactionsSummary: {
				count: 10,
				currency: 'usd',
				store_currencies: [ 'usd' ],
				fees: 100,
				total: 1000,
				net: 900,
			},
			isLoading: false,
		} );

		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: jest.fn(),
			isRequesting: false,
			wc_payments_transactions_hidden_columns: [ 'fees' ],
		} as any );

		const { getByRole, queryByRole } = render( <TransactionsList /> );

		// Fees column should not be visible, as it is hidden in user preferences.
		expect(
			queryByRole( 'columnheader', {
				name: /Fees/i,
			} )
		).not.toBeInTheDocument();

		// Channel column should be visible, as it is not hidden in user preferences.
		expect(
			getByRole( 'columnheader', {
				name: /Channel/i,
			} )
		).toBeInTheDocument();
	} );

	describe( 'Order ID column', () => {
		function mockHiddenColumns( hiddenColumns: string | string[] ) {
			mockUseUserPreferences.mockReturnValue( {
				updateUserPreferences: jest.fn(),
				isRequesting: false,
				wc_payments_transactions_hidden_columns: hiddenColumns,
			} as any );
		}

		test( 'hides the Order ID column by default', () => {
			mockHiddenColumns( '' );

			render( <TransactionsList /> );

			expect(
				screen.queryByRole( 'columnheader', { name: /Order ID/i } )
			).not.toBeInTheDocument();
		} );

		test( 'shows the order ID when the Order ID column is turned on', () => {
			mockHiddenColumns( [] );

			render( <TransactionsList /> );

			const transactionsTable = screen.getByRole( 'table', {
				name: 'Transactions',
			} );
			const refundRow = within(
				transactionsTable
			).getByRole< HTMLTableRowElement >( 'row', {
				name: /custom-123/,
			} );
			const orderIdCell = expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Order ID$/,
				'123'
			);
			expect( within( orderIdCell ).getByRole( 'link' ) ).toHaveAttribute(
				'href',
				'https://example.com/order/123'
			);
			expectTransactionCell(
				transactionsTable,
				refundRow,
				/^Order number$/,
				'custom-123'
			);
		} );

		test( 'shows the Order ID column for merchants with saved preferences', () => {
			mockHiddenColumns( [ 'fees' ] );

			render( <TransactionsList /> );

			expect(
				screen.getByRole( 'columnheader', { name: /Order ID/i } )
			).toBeInTheDocument();
		} );

		test.each( [
			[ 'the exported order ID', 945, /^945$/ ],
			[ 'N/A', null, /^N\/A$/ ],
		] )(
			'shows %s in the Order ID column when the order is not found on the store',
			( description, exportedOrderId, expectedText ) => {
				mockHiddenColumns( [] );
				mockUseTransactions.mockReturnValue( {
					transactions: [
						{
							...getMockTransactions()[ 2 ],
							order: null as unknown as OrderDetails,
							order_id: exportedOrderId,
						},
					],
					isLoading: false,
					transactionsError: undefined,
				} );

				render( <TransactionsList /> );

				const transactionsTable = screen.getByRole( 'table', {
					name: 'Transactions',
				} );
				const row = within(
					transactionsTable
				).getByRole< HTMLTableRowElement >( 'row', {
					name: /Best customer/,
				} );
				const orderIdHeader = within(
					transactionsTable
				).getByRole< HTMLTableCellElement >( 'columnheader', {
					name: /^Order ID$/,
				} );
				const orderIdCell = row.cells[ orderIdHeader.cellIndex ];
				expect( orderIdCell ).toHaveTextContent( expectedText );
				expect(
					within( orderIdCell ).queryByRole( 'link' )
				).not.toBeInTheDocument();
			}
		);
	} );

	describe( 'CSV download', () => {
		let confirmExport: jest.MockedFunction< typeof window.confirm >;
		let restoreConfirm: () => void;
		beforeEach( () => {
			confirmExport = jest.fn();
			restoreConfirm = overrideWindowMethod( 'confirm', confirmExport );
			mockApiFetch.mockReset();
		} );

		afterEach( () => {
			restoreConfirm();
			mockApiFetch.mockReset();
		} );

		// Test also makes sure that the currentUserEmail is included in the path in the API call.
		test( 'should fetch export after confirmation when download button is selected for unfiltered exports larger than 10000.', async () => {
			confirmExport.mockReturnValue( true );
			mockApiFetch.mockResolvedValueOnce( {
				export_id: 'transaction-export',
			} );
			mockUseTransactionsSummary.mockReturnValue( {
				transactionsSummary: {
					count: 11000,
				},
				isLoading: false,
			} );

			const { getByRole } = render( <TransactionsList /> );

			await user.click( getByRole( 'button', { name: 'Export' } ) );

			expect( confirmExport ).toHaveBeenCalledTimes( 1 );
			expect( confirmExport ).toHaveBeenCalledWith(
				"You are about to export 11000 transactions. If you'd like to reduce the size of your export, you can use one or more filters. Would you like to continue?"
			);

			expect( mockApiFetch.mock.calls ).toStrictEqual( [
				[
					{
						method: 'POST',
						path: '/wc/v3/payments/transactions/download?user_email=mock%40example.com&locale=en_US',
					},
				],
			] );
		} );

		test( 'should not fetch export after cancel when download button is selected for unfiltered exports larger than 10000.', async () => {
			confirmExport.mockReturnValue( false );
			mockUseTransactionsSummary.mockReturnValue( {
				transactionsSummary: {
					count: 11000,
				},
				isLoading: false,
			} );

			const { getByRole } = render( <TransactionsList /> );

			await user.click( getByRole( 'button', { name: 'Export' } ) );

			expect( confirmExport ).toHaveBeenCalledTimes( 1 );
			expect( confirmExport ).toHaveBeenCalledWith(
				"You are about to export 11000 transactions. If you'd like to reduce the size of your export, you can use one or more filters. Would you like to continue?"
			);

			expect( mockApiFetch ).not.toHaveBeenCalled();
		} );

		// Test also makes sure that the currentUserEmail is included in the path in the API call.
		test( 'should fetch export with deposit_id if payouts transactions page', async () => {
			confirmExport.mockReturnValue( true );
			mockApiFetch.mockResolvedValueOnce( {
				export_id: 'transaction-export',
			} );

			mockUseTransactionsSummary.mockReturnValue( {
				transactionsSummary: {
					count: 101,
					currency: 'usd',
					store_currencies: [ 'usd' ],
					fees: 30,
					total: 300,
					net: 270,
				},
				isLoading: false,
			} );

			const { getByRole } = render(
				<TransactionsList depositId="po_mock" />
			);

			await user.click( getByRole( 'button', { name: 'Export' } ) );

			expect( mockApiFetch.mock.calls ).toStrictEqual( [
				[
					{
						method: 'POST',
						path: '/wc/v3/payments/transactions/download?user_email=mock%40example.com&deposit_id=po_mock&locale=en_US',
					},
				],
			] );
			expect( confirmExport ).not.toHaveBeenCalled();
		} );
	} );

	describe( 'early fraud warning pill', () => {
		beforeEach( () => {
			mockUseTransactionsSummary.mockReturnValue( {
				transactionsSummary: {
					count: 1,
					currency: 'usd',
					store_currencies: [ 'usd' ],
					fees: 30,
					total: 300,
					net: 270,
				},
				isLoading: false,
			} );
		} );

		function renderWithEarlyFraudWarning(
			earlyFraudWarning: Transaction[ 'early_fraud_warning' ],
			type: Transaction[ 'type' ] = 'charge'
		) {
			mockUseTransactions.mockReturnValue( {
				transactions: [
					{
						...getMockTransactions()[ 1 ],
						type,
						early_fraud_warning: earlyFraudWarning,
					},
				],
				transactionsError: undefined,
				isLoading: false,
			} );
			return render( <TransactionsList /> );
		}

		test( 'renders the pill for a charge with an actionable warning', () => {
			renderWithEarlyFraudWarning( {
				actionable: true,
				fraud_type: 'made_with_stolen_card',
			} );

			expect( screen.getByText( 'Fraud warning' ) ).toBeInTheDocument();
		} );

		test( 'renders no pill when the warning is no longer actionable', () => {
			renderWithEarlyFraudWarning( {
				actionable: false,
				fraud_type: 'made_with_stolen_card',
			} );

			expect(
				screen.queryByText( 'Fraud warning' )
			).not.toBeInTheDocument();
		} );

		test( 'renders the pill on payment rows, which carry the charge too', () => {
			renderWithEarlyFraudWarning(
				{ actionable: true, fraud_type: 'made_with_stolen_card' },
				'payment'
			);

			expect( screen.getByText( 'Fraud warning' ) ).toBeInTheDocument();
		} );

		test( 'renders no pill on the refund row sharing the charge', () => {
			renderWithEarlyFraudWarning(
				{ actionable: true, fraud_type: 'made_with_stolen_card' },
				'refund'
			);

			expect(
				screen.queryByText( 'Fraud warning' )
			).not.toBeInTheDocument();
		} );
	} );

	test( 'labels the released remainder of a partial capture', () => {
		mockUseTransactions.mockReturnValue( {
			transactions: [
				{
					...getMockTransactions()[ 0 ],
					type: 'partial_capture_reversal',
				},
			],
			transactionsError: undefined,
			isLoading: false,
		} );

		render( <TransactionsList /> );

		expect(
			screen.getByText( 'Uncaptured amount released' )
		).toBeInTheDocument();
	} );
} );
