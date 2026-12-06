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
import { TransactionsFilters } from '../';
import { getAdvancedFilters } from '../config';
import { installScopedTimeouts } from 'jest-utils/browser-state';
import { Transaction } from 'wcpay/data/transactions';
import PAYMENT_METHOD_IDS, {
	PAYMENT_METHOD_BRANDS,
} from 'wcpay/constants/payment-method';

// TODO: this is a bit of a hack as we're mocking an old version of WC, we should relook at this.
jest.mock( 'wcpay/utils/wc-settings', () => ( {
	getSetting: jest.fn( ( key ) => ( key === 'wcVersion' ? 7.8 : '' ) ),
} ) );

jest.mock( 'tracks', () => ( {
	recordEvent: jest.fn(),
	events: {
		PAGE_VIEW: 'page_view',
	},
} ) );

async function addAdvancedFilter( filter: string ) {
	await user.click( screen.getByRole( 'button', { name: /Add a Filter/i } ) );
	const timeouts = installScopedTimeouts();
	try {
		await user.click( screen.getByRole( 'button', { name: filter } ) );
		act( () => timeouts.advanceBy( 0 ) );
	} finally {
		timeouts.restore();
	}
}

const storeCurrencies = [ 'eur', 'usd' ];
const customerCurrencies = [ 'eur', 'usd', 'gbp' ];
const transactionSources: Transaction[ 'source' ][] = [
	PAYMENT_METHOD_BRANDS.VISA,
	PAYMENT_METHOD_BRANDS.MASTERCARD,
	PAYMENT_METHOD_IDS.SOFORT,
];

declare const global: {
	wcSettings: { countries: Record< string, string > };
	wooPaymentsPaymentMethodsConfig: Record< string, { title: string } >;
};

function getOptions( select: HTMLElement ) {
	return within( select )
		.getAllByRole< HTMLOptionElement >( 'option' )
		.map( ( option ) => [ option.value, option.textContent ] );
}

describe( 'Transactions filters', () => {
	let incomingPath: string;
	let incomingState: ReturnType< typeof getHistory >[ 'location' ][ 'state' ];
	let incomingSettings: typeof global.wcSettings;
	let incomingConfig: PropertyDescriptor | undefined;

	beforeEach( async () => {
		incomingPath =
			window.location.pathname +
			window.location.search +
			window.location.hash;
		incomingState = getHistory().location.state;
		getHistory().replace( '/wp-admin/admin.php?page=wc-admin' );

		incomingSettings = global.wcSettings;
		incomingConfig = Object.getOwnPropertyDescriptor(
			window,
			'wooPaymentsPaymentMethodsConfig'
		);
		global.wcSettings = {
			...incomingSettings,
			countries: {
				US: 'United States of America',
				CA: 'Canada',
				UK: 'United Kingdom',
			},
		};
		global.wooPaymentsPaymentMethodsConfig = {
			sofort: { title: 'Sofort' },
		};

		const { rerender } = render(
			<TransactionsFilters
				storeCurrencies={ storeCurrencies }
				customerCurrencies={ customerCurrencies }
				transactionSources={ transactionSources }
			/>
		);

		// select advanced filter view
		await user.click(
			screen.getByRole( 'button', { name: /All transactions/i } )
		);
		await user.click(
			screen.getByRole( 'button', { name: /Advanced filters/i } )
		);
		rerender(
			<TransactionsFilters
				storeCurrencies={ storeCurrencies }
				customerCurrencies={ customerCurrencies }
				transactionSources={ transactionSources }
			/>
		);
	} );

	// Waiting for the microtask queue to be flushed to prevent "TypeError: Cannot read properties of null (reading 'documentElement')"
	// See https://github.com/floating-ui/floating-ui/issues/1908 and https://floating-ui.com/docs/react#testing
	afterEach( async () => {
		try {
			// eslint-disable-next-line @typescript-eslint/no-empty-function
			await act( async () => {} );
		} finally {
			global.wcSettings = incomingSettings;
			if ( incomingConfig ) {
				Object.defineProperty(
					window,
					'wooPaymentsPaymentMethodsConfig',
					incomingConfig
				);
			} else {
				delete window.wooPaymentsPaymentMethodsConfig;
			}
			getHistory().replace( incomingPath, incomingState );
		}
	} );

	describe( 'when filtering by date', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Date' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /transaction date filter/i,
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
				name: /transaction type filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /transaction type$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'charge', 'Charge' ],
				[ 'payment', 'Payment' ],
				[ 'payment_failure_refund', 'Payment failure refund' ],
				[ 'payment_refund', 'Payment refund' ],
				[ 'refund', 'Refund' ],
				[ 'refund_failure', 'Refund failure' ],
				[ 'partial_capture_reversal', 'Uncaptured amount released' ],
				[ 'dispute', 'Dispute' ],
				[ 'dispute_reversal', 'Dispute reversal' ],
				[ 'card_reader_fee', 'Reader fee' ],
				[ 'financing_payout', 'Loan disbursement' ],
				[ 'financing_paydown', 'Loan repayment' ],
				[ 'fee_refund', 'Fee refund' ],
				[ 'network_costs', 'Network costs' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', { name: /transaction type$/i } ),
				'charge'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().type_is ).toEqual( 'charge' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', { name: /transaction type$/i } ),
				'dispute'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().type_is_not ).toEqual( 'dispute' );
		} );

		test( 'should filter by refund', async () => {
			await user.selectOptions( ruleSelector, 'is' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', { name: /transaction type$/i } ),
				'refund'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().type_is ).toEqual( 'refund' );
		} );
	} );

	describe( 'when filtering by customer currency', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Customer currency' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /transaction customer currency filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /customer currency$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'eur', 'Euro' ],
				[ 'usd', 'United States (US) dollar' ],
				[ 'gbp', 'Pound sterling' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /Select a customer currency/i,
				} ),
				'eur'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().customer_currency_is ).toEqual( 'eur' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /Select a customer currency/i,
				} ),
				'eur'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().customer_currency_is_not ).toEqual( 'eur' );
		} );
	} );

	describe( 'when filtering by payment method', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Payment method' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /payment method filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /payment method$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'visa', 'Visa' ],
				[ 'mastercard', 'Mastercard' ],
				[ 'sofort', 'Sofort' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /Select a payment method$/i,
				} ),
				'visa'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().source_is ).toEqual( 'visa' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /Select a payment method$/i,
				} ),
				'visa'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().source_is_not ).toEqual( 'visa' );
		} );
	} );

	describe( 'when filtering by source device', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Device Type' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /transaction device type filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /transaction device type$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'android', 'Android' ],
				[ 'ios', 'iPhone' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction device type$/i,
				} ),
				'ios'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().source_device_is ).toEqual( 'ios' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction device type$/i,
				} ),
				'android'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().source_device_is_not ).toEqual( 'android' );
		} );
	} );

	describe( 'when filtering by channel', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Sales channel' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /transaction sales channel filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /transaction sales channel$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'online', 'Online store' ],
				[ 'in_person', 'In-Person' ],
				[ 'in_person_pos', 'In-Person (POS)' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction sales channel$/i,
				} ),
				'online'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().channel_is ).toEqual( 'online' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction sales channel$/i,
				} ),
				'in_person'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().channel_is_not ).toEqual( 'in_person' );
		} );
	} );

	describe( 'when filtering by customer country', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Customer Country' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /transaction customer country filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /transaction customer country$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ 'US', 'United States of America' ],
				[ 'CA', 'Canada' ],
				[ 'UK', 'United Kingdom' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction customer country$/i,
				} ),
				'US'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().customer_country_is ).toEqual( 'US' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction customer country$/i,
				} ),
				'CA'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().customer_country_is_not ).toEqual( 'CA' );
		} );
	} );

	describe( 'when filtering by risk level', () => {
		let ruleSelector: HTMLElement;

		beforeEach( async () => {
			await addAdvancedFilter( 'Risk Level' );
			ruleSelector = screen.getByRole( 'combobox', {
				name: /transaction Risk level filter/i,
			} );
		} );

		test( 'should filter by is', async () => {
			const select = screen.getByRole( 'combobox', {
				name: /transaction Risk level$/i,
			} );
			expect( getOptions( select ) ).toStrictEqual( [
				[ '0', 'Normal' ],
				[ '1', 'Elevated' ],
				[ '2', 'Highest' ],
			] );

			await user.selectOptions( ruleSelector, 'is' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction Risk level$/i,
				} ),
				'0'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().risk_level_is ).toEqual( '0' );
		} );

		test( 'should filter by is_not', async () => {
			await user.selectOptions( ruleSelector, 'is_not' );

			// need to include $ in name, otherwise "Select a transaction type filter" is also matched.
			await user.selectOptions(
				screen.getByRole( 'combobox', {
					name: /transaction Risk level$/i,
				} ),
				'1'
			);
			await user.click( screen.getByRole( 'link', { name: /Filter/ } ) );

			expect( getQuery().risk_level_is_not ).toEqual( '1' );
		} );
	} );
} );

describe( 'Transactions filters', () => {
	describe( 'loan filter visibility', () => {
		test( 'should not show Loan filter when no loans are available', () => {
			const g = global as any;
			const originalLoans = g.wcpaySettings.accountLoans.loans;
			g.wcpaySettings.accountLoans.loans = [];
			try {
				const filters = getAdvancedFilters();
				expect( filters.filters.loan_id_is ).toBeUndefined();
			} finally {
				g.wcpaySettings.accountLoans.loans = originalLoans;
			}
		} );

		test( 'should show Loan filter when loans are available', () => {
			const g = global as any;
			const originalLoans = g.wcpaySettings.accountLoans.loans;
			g.wcpaySettings.accountLoans.loans = [ 'flxln_123456|active' ];
			try {
				const filters = getAdvancedFilters();
				expect(
					filters.filters.loan_id_is?.input.options
				).toStrictEqual( [
					{
						label: 'ID: flxln_123456 | In Progress',
						value: 'flxln_123456',
					},
				] );
			} finally {
				g.wcpaySettings.accountLoans.loans = originalLoans;
			}
		} );
	} );
} );
