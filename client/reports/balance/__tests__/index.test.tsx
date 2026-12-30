/**
 * @format
 * @jest-environment ./tests/js/jest-environment-dataviews.js
 */

import React from 'react';
import { act, cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { downloadCSVFile } from '@woocommerce/csv-export';
import { recordEvent } from 'tracks';

import {
	captureExpectedConsoleError,
	installScopedBrowserClock,
	overrideWindowMethod,
} from 'jest-utils/browser-state';

const mockCreateNotice = jest.fn();
const mockSpeak = jest.fn();
const mockUseReportsBalanceSummary = jest.fn();
const mockUseBalanceDateFilter = jest.fn();
const mockSetBalanceDateFilterValue = jest.fn();
const mockDateFilterProps = jest.fn();
const mockAppliedDateFilterValue = {
	operator: 'between',
	value: [ '2026-04-01', '2026-04-30' ],
};
const mockClickTimeAppliedDateFilterValue = {
	operator: 'between',
	value: [ '2026-05-01', '2026-05-31' ],
};

declare const global: {
	wcpaySettings?: typeof wcpaySettings;
};

let restoreSettings: () => void;
let restorePrintClasses: () => void;
let restorePrint: ( () => void ) | undefined;
let restoreConsoleError: ( () => void ) | undefined;
let browserClock: ReturnType< typeof installScopedBrowserClock > | undefined;

const startBrowserClock = (
	options?: Parameters< typeof installScopedBrowserClock >[ 0 ]
) => {
	browserClock = installScopedBrowserClock( options );
	return browserClock;
};

jest.mock( '@wordpress/a11y', () => ( {
	speak: ( message: string, politeness?: string ) =>
		mockSpeak( message, politeness ),
} ) );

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

jest.mock( '../../feedback-survey', () => () => (
	<div data-testid="report-feedback-survey" />
) );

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

// The date filter lives inside BalanceDataView (the native DataViews filter).
// Wrap the real component so render assertions still exercise the actual
// DataViews table, while test-only buttons surface the onDateChange seam for
// focused report-level assertions.
jest.mock( '../balance-dataview', () => {
	const actual = jest.requireActual( '../balance-dataview' ) as Record<
		string,
		unknown
	>;
	const ActualBalanceDataView = actual.BalanceDataView as React.ComponentType<
		Record< string, unknown >
	>;
	return {
		...actual,
		BalanceDataView: (
			props: Record< string, unknown > & {
				dateValue?: unknown;
				onDateChange: ( next: unknown, referenceDate?: Date ) => void;
			}
		) => {
			mockDateFilterProps( { value: props.dateValue } );
			return (
				<>
					<ActualBalanceDataView { ...props } />
					<button
						type="button"
						onClick={ () =>
							props.onDateChange( mockAppliedDateFilterValue )
						}
					>
						Apply custom date
					</button>
					<button
						type="button"
						onClick={ () =>
							props.onDateChange(
								mockClickTimeAppliedDateFilterValue,
								new Date( '2026-06-15T12:00:00.000Z' )
							)
						}
					>
						Apply click-time date
					</button>
					<button
						type="button"
						onClick={ () => props.onDateChange( undefined ) }
					>
						Clear Date filter
					</button>
				</>
			);
		},
	};
} );

// Stand-ins for the production helpers, which both take minor units and are
// covered by their own tests. They mirror the real contracts closely enough to
// pin `formatBalanceAmount`'s sign handling and the CSV's major-unit scale:
// `formatExplicitCurrency` renders `-$80.00 USD` (symbol first, ISO code last,
// sign outside the symbol) and `formatExportAmount` converts to major units.
// Thousands separators are omitted — they belong to the currency utility.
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

jest.mock( 'wcpay/utils', () => ( {
	getAdminUrl: ( args: Record< string, unknown > ) => {
		const params = new URLSearchParams();
		Object.entries( args ).forEach( ( [ key, value ] ) => {
			if ( Array.isArray( value ) ) {
				value.forEach( ( item, index ) =>
					params.append( `${ key }[${ index }]`, String( item ) )
				);
				return;
			}
			if ( value !== undefined ) {
				params.append( key, String( value ) );
			}
		} );
		return `admin.php?${ params.toString() }`;
	},
} ) );

/**
 * Internal dependencies
 */
import balanceSummaryFixture from 'wcpay/data/reports/fixtures/balance-summary';
import { expectPresetButtonBefore } from '../../test-helpers';
import { BalanceReport } from '../index';
import { BalanceActions } from '../actions';
import { BalanceDateFilterNowContext } from '../context';

const mockDownloadCSVFile = downloadCSVFile as jest.MockedFunction<
	typeof downloadCSVFile
>;

const legalPrintBusinessDetails = [
	'WooPayments',
	'Automattic Inc.',
	'60 29th Street #343',
	'San Francisco, CA, 94110, US',
];

const period = {
	start: '2026-05-01T00:00:00.000Z',
	end: '2026-05-14T23:59:59.999Z',
};

const previousPeriod = {
	start: '2026-04-01T00:00:00.000Z',
	end: '2026-04-30T23:59:59.999Z',
};

type BalanceSummaryState = {
	summary: unknown;
	error: Record< string, unknown >;
	isLoading: boolean;
};

type BalanceDateFilterState = {
	value: unknown;
	period: typeof period | typeof previousPeriod | undefined;
	hasDateFilterValue: boolean;
	setValue: jest.Mock;
};

const buildBalanceSummaryState = (
	overrides: Partial< BalanceSummaryState > = {}
): BalanceSummaryState => ( {
	summary: balanceSummaryFixture,
	error: {},
	isLoading: false,
	...overrides,
} );

const mockBalanceSummaryState = (
	overrides: Partial< BalanceSummaryState > = {}
) => {
	mockUseReportsBalanceSummary.mockReturnValue(
		buildBalanceSummaryState( overrides )
	);
};

const buildBalanceDateFilterState = (
	overrides: Partial< BalanceDateFilterState > = {}
): BalanceDateFilterState => ( {
	value: undefined,
	period,
	hasDateFilterValue: true,
	setValue: mockSetBalanceDateFilterValue,
	...overrides,
} );

const mockBalanceDateFilterState = (
	overrides: Partial< BalanceDateFilterState > = {}
) => {
	mockUseBalanceDateFilter.mockReturnValue(
		buildBalanceDateFilterState( overrides )
	);
};

// In production, the Print/Export actions live in the page header so they
// stay visible across loading / error / empty states without re-rendering
// the body. Tests render them as siblings to make the same buttons
// queryable from a single test render — both components subscribe to the
// same date-filter + summary mocks, so behaviour matches production.
const balanceReportTree = (
	props: Parameters< typeof BalanceReport >[ 0 ] = {}
) => (
	<>
		<BalanceActions />
		<BalanceReport { ...props } />
	</>
);

const renderBalanceReport = (
	props: Parameters< typeof BalanceReport >[ 0 ] = {}
) => render( balanceReportTree( props ) );

const rerenderBalanceReport = (
	rerender: ReturnType< typeof render >[ 'rerender' ],
	props: Parameters< typeof BalanceReport >[ 0 ] = {}
) => rerender( balanceReportTree( props ) );

const renderBalanceReportWithDateFilterNow = (
	now: Date,
	props: Parameters< typeof BalanceReport >[ 0 ] = {}
) =>
	render(
		<BalanceDateFilterNowContext.Provider value={ now }>
			<BalanceReport { ...props } />
		</BalanceDateFilterNowContext.Provider>
	);

const setBalanceReportIdentitySettings = ( {
	businessName = global.wcpaySettings?.accountStatus?.businessName ?? '',
	accountId = global.wcpaySettings?.accountStatus?.accountId ?? '',
	storeName = global.wcpaySettings?.storeName ?? '',
}: Partial< {
	businessName: string;
	accountId: string;
	storeName: string;
} > ) => {
	global.wcpaySettings = {
		...( global.wcpaySettings ?? {} ),
		accountStatus: {
			...( global.wcpaySettings?.accountStatus ?? {} ),
			businessName,
			accountId,
		},
		storeName,
	} as typeof wcpaySettings;
};

const downloadBalanceCSV = async (): Promise< string > => {
	await userEvent.click( screen.getByRole( 'button', { name: 'Export' } ) );

	return mockDownloadCSVFile.mock.calls[ 0 ]?.[ 1 ] as string;
};

const getPrintReport = ( container: HTMLElement ): HTMLElement =>
	container.querySelector( '.wcpay-reports-balance-print' ) as HTMLElement;

const getPrintBusinessLines = ( printReport: HTMLElement ): string[] => {
	const businessBlock = within( printReport ).getByTestId(
		'balance-report-business'
	);

	return within( businessBlock )
		.getAllByTestId( 'balance-report-business-line' )
		.map( ( line ) => line.textContent ?? '' );
};

const zeroSummary = {
	currency: 'usd',
	period,
	starting_balance: { amount: 0 },
	total_charges_captured: { amount: 0, count: 0 },
	fees: { amount: 0 },
	charge_fees: { amount: 0 },
	payout_fees: { amount: 0 },
	reader_fees: { amount: 0 },
	dispute_fees: { amount: 0 },
	fee_refunds: { amount: 0 },
	refunds: { amount: 0, count: 0 },
	refund_failure: { amount: 0, count: 0 },
	disputes: { amount: 0, count: 0 },
	financing_payout: { amount: 0, count: 0 },
	financing_paydown: { amount: 0, count: 0 },
	network_costs: { amount: 0, count: 0 },
	other_adjustments: { amount: 0, count: 0 },
	net_balance_change_in_the_period: { amount: 0 },
	payouts: { amount: 0, count: 0 },
	ending_balance: { amount: 0 },
};

// The summary renders through DataViews; the table has no accessible name of
// its own, so resolve it through the labelled card group — this also keeps
// the query unambiguous against the (aria-hidden) print-report table.
const getVisibleBalanceTable = () =>
	within(
		screen.getByRole( 'group', { name: 'Balance summary' } )
	).getByRole( 'table' );

const expectBalanceText = ( text: string ) =>
	expect(
		within( getVisibleBalanceTable() ).getByText( text )
	).toBeInTheDocument();

const expectActionButtonUnavailable = ( name: string ) => {
	const button = screen.getByRole( 'button', { name } );

	expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
	expect( button ).not.toBeDisabled();
	act( () => {
		button.focus();
	} );
	expect( button ).toHaveFocus();
};

const expectRecordedTracksEvent = (
	eventName: string,
	properties: Record< string, unknown >,
	callNumber?: number
) => {
	const expectedProperties = expect.objectContaining( properties );

	if ( callNumber === undefined ) {
		expect( mockRecordEvent ).toHaveBeenCalledWith(
			eventName,
			expectedProperties
		);
		return;
	}

	expect( mockRecordEvent ).toHaveBeenNthCalledWith(
		callNumber,
		eventName,
		expectedProperties
	);
};

beforeEach( () => {
	restoreSettings = overrideWindowMethod( 'wcpaySettings', {
		...( global.wcpaySettings ?? {} ),
		accountDefaultCurrency: 'USD',
		accountStatus: {
			...( global.wcpaySettings?.accountStatus ?? {} ),
		},
		storeName: 'Aperture Store',
	} );
	const printClassAttributes = [
		document.body,
		document.documentElement,
	].map( ( element ) => {
		const classNames = element.getAttribute( 'class' );
		return () =>
			classNames === null
				? element.removeAttribute( 'class' )
				: element.setAttribute( 'class', classNames );
	} );
	restorePrintClasses = () =>
		printClassAttributes.forEach( ( restore ) => restore() );
	setBalanceReportIdentitySettings( {
		businessName: 'Aperture Science LLC',
		accountId: 'acct_wcpay_123',
		storeName: 'Aperture Store',
	} );
	mockCreateNotice.mockReset();
	mockSpeak.mockReset();
	mockDownloadCSVFile.mockReset();
	mockUseReportsBalanceSummary.mockReset();
	mockSetBalanceDateFilterValue.mockReset();
	mockRecordEvent.mockReset();
	mockDateFilterProps.mockReset();
	mockBalanceDateFilterState();
	mockBalanceSummaryState();
} );

afterEach( () => {
	try {
		cleanup();
	} finally {
		browserClock?.restore();
		browserClock = undefined;
		restoreConsoleError?.();
		restoreConsoleError = undefined;
		restorePrint?.();
		restorePrint = undefined;
		restorePrintClasses();
		restoreSettings();
	}
} );

describe( 'BalanceReport', () => {
	it( 'requests Balance summary data for the active date-filter period', () => {
		renderBalanceReport( { onReload: jest.fn() } );

		expect( mockUseReportsBalanceSummary ).toHaveBeenCalledWith(
			period,
			expect.any( String )
		);
	} );

	it( 'does not move focus to the error heading when focus is outside the report', () => {
		mockBalanceSummaryState();

		const { rerender } = render(
			<>
				<button type="button">Outside report</button>
				<BalanceReport onReload={ jest.fn() } />
			</>
		);
		screen.getByRole( 'button', { name: 'Outside report' } ).focus();

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		rerender(
			<>
				<button type="button">Outside report</button>
				<BalanceReport onReload={ jest.fn() } />
			</>
		);

		expect(
			screen.getByRole( 'button', { name: 'Outside report' } )
		).toHaveFocus();
	} );

	it( 'renders the loading state with disabled export and print actions', () => {
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Loading balance report'
		);
		expectActionButtonUnavailable( 'Export' );
		expectActionButtonUnavailable( 'Print' );
		expect(
			screen.queryByTestId( 'report-feedback-survey' )
		).not.toBeInTheDocument();
	} );

	it( 'renders the error state with a reload action', async () => {
		const onReload = jest.fn();
		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		renderBalanceReport( { onReload } );

		const alert = screen.getByRole( 'alert' );

		expect( alert ).toContainElement(
			screen.getByRole( 'heading', { name: 'Balance unavailable' } )
		);
		expect( alert ).toHaveTextContent(
			/We couldn't load your balance data\.\s*Try again in a few minutes\./
		);
		expectActionButtonUnavailable( 'Export' );
		expectActionButtonUnavailable( 'Print' );
		expect(
			screen.queryByTestId( 'report-feedback-survey' )
		).not.toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Reload report' } )
		);

		expect( onReload ).toHaveBeenCalledWith( period );
	} );

	it( 'treats Balance summaries missing required metadata as unavailable', async () => {
		const onReload = jest.fn();
		mockBalanceSummaryState( {
			summary: {
				...balanceSummaryFixture,
				currency: undefined,
			},
		} );

		renderBalanceReport( { onReload } );

		expect(
			screen.getByRole( 'heading', { name: 'Balance unavailable' } )
		).toBeInTheDocument();
		expectActionButtonUnavailable( 'Export' );
		expect(
			screen.queryByTestId( 'report-feedback-survey' )
		).not.toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Export' } )
		);

		expect( mockDownloadCSVFile ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Reload report' } )
		);

		expect( onReload ).toHaveBeenCalledWith( period );
	} );

	it( 'moves focus to the loading heading after Reload starts a refresh', async () => {
		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );
		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Reload report' } )
		);

		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );
		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect(
			screen.getByRole( 'heading', { name: 'Loading balance report' } )
		).toHaveFocus();
	} );

	it( 'moves focus to the error heading when a requested reload fails', async () => {
		// Full production flow: error → Reload (focus moves to the loading
		// heading) → the refresh fails again. The loading heading unmounts
		// with the skeleton, so the pending-reload intent — not the live
		// focus position — must drive the move to the error heading.
		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );
		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Reload report' } )
		);

		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );
		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect(
			screen.getByRole( 'heading', { name: 'Loading balance report' } )
		).toHaveFocus();

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );
		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect(
			screen.getByRole( 'heading', { name: 'Balance unavailable' } )
		).toHaveFocus();
	} );

	it( 'announces when Balance data finishes loading', () => {
		const clock = startBrowserClock();
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		expect( mockSpeak ).not.toHaveBeenCalled();

		mockBalanceSummaryState();

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockSpeak ).not.toHaveBeenCalled();

		act( () => {
			clock.advanceBy( 500 );
		} );

		expect( mockSpeak ).toHaveBeenCalledWith(
			'Balance report loaded.',
			undefined
		);
	} );

	it( 'does not announce a stale Balance load when the Date filter is cleared while loading', () => {
		const clock = startBrowserClock();
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		mockBalanceDateFilterState( {
			hasDateFilterValue: false,
		} );
		mockBalanceSummaryState( {
			summary: {},
		} );

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		act( () => {
			clock.advanceBy( 500 );
		} );

		expect( mockSpeak ).not.toHaveBeenCalled();
	} );

	it( 'does not duplicate the alert announcement when Balance data fails to load', () => {
		const clock = startBrowserClock();
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockSpeak ).not.toHaveBeenCalled();

		act( () => {
			clock.advanceBy( 500 );
		} );

		expect( mockSpeak ).not.toHaveBeenCalled();
	} );

	it( 'scopes print styles while Balance actions are available', () => {
		const { unmount } = renderBalanceReport( { onReload: jest.fn() } );

		expect( document.body ).toHaveClass(
			'wcpay-reports-balance-print-context'
		);
		expect( document.documentElement ).toHaveClass(
			'wcpay-reports-balance-print-context'
		);

		unmount();

		expect( document.body ).not.toHaveClass(
			'wcpay-reports-balance-print-context'
		);
		expect( document.documentElement ).not.toHaveClass(
			'wcpay-reports-balance-print-context'
		);
	} );

	it( 'does not scope print styles while Balance actions are unavailable', () => {
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		expect( document.body ).not.toHaveClass(
			'wcpay-reports-balance-print-context'
		);
		expect( document.documentElement ).not.toHaveClass(
			'wcpay-reports-balance-print-context'
		);
	} );

	it( 'renders the empty state when every row is zero', () => {
		mockBalanceSummaryState( {
			summary: zeroSummary,
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		expect(
			screen.getByRole( 'heading', { name: 'No balance activity' } )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				"Your Balance summary will appear here once there's enough data to display."
			)
		).toBeInTheDocument();
		expectActionButtonUnavailable( 'Export' );
		expectActionButtonUnavailable( 'Print' );
		expect(
			screen.queryByTestId( 'report-feedback-survey' )
		).not.toBeInTheDocument();
	} );

	it( 'renders the empty state without requesting data when the Date filter is inactive', () => {
		mockBalanceDateFilterState( {
			hasDateFilterValue: false,
			setValue: jest.fn(),
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		expect( mockUseReportsBalanceSummary ).toHaveBeenCalledWith(
			undefined,
			expect.any( String )
		);
		expect(
			screen.getByRole( 'heading', { name: 'No balance activity' } )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'table' ) ).not.toBeInTheDocument();
		// With no active filter the chip is gone, but the funnel toggle stays
		// mounted so the Date filter can be re-added from the empty state.
		expect(
			screen.getByRole( 'button', { name: /add filter/i } )
		).toBeInTheDocument();
		expectActionButtonUnavailable( 'Export' );
		expectActionButtonUnavailable( 'Print' );
		expect(
			screen.queryByTestId( 'report-feedback-survey' )
		).not.toBeInTheDocument();
	} );

	it( 'renders the canonical Balance summary rows', () => {
		// Provide an actual date-filter value (the default mock leaves it
		// undefined) so the active Date chip renders alongside the rows.
		mockBalanceDateFilterState( {
			value: {
				operator: 'between',
				value: [ '2026-05-01', '2026-05-14' ],
			},
		} );

		const { container } = renderBalanceReport( { onReload: jest.fn() } );

		// "Balance summary" renders as the card heading above the DataViews
		// table (the bespoke <caption> is gone); the print report repeats the
		// text in its own table header, so scope the query to the DataViews
		// container.
		expect( getVisibleBalanceTable() ).toBeInTheDocument();
		const dataView = container.querySelector(
			'.wcpay-reports-balance-dv'
		) as HTMLElement;
		expect(
			within( dataView ).getByText( 'Balance summary' )
		).toBeInTheDocument();
		// The active Date chip is expanded by default — the mount effect opens
		// the chips row DataViews keeps collapsed for non-primary filters.
		// The chip renders as a focusable summary, not a role-queryable
		// control, so this pins the DataViews class name on purpose (it
		// pairs with the openFiltersRowWorkaround selector coupling).
		expect(
			dataView.querySelector( '.dataviews-filters__summary-chip' )
		).toBeInTheDocument();
		// Table semantics preserved for screen readers: the visually-hidden
		// column headers stay in the accessibility tree as plain text (no
		// focusable menu buttons), and the card is a labelled group standing
		// in for the bespoke table's <caption>.
		expect(
			within( getVisibleBalanceTable() ).getByRole( 'columnheader', {
				name: 'Balance row',
			} )
		).toBeInTheDocument();
		expect(
			within( getVisibleBalanceTable() ).getByRole( 'columnheader', {
				name: 'Amount',
			} )
		).toBeInTheDocument();
		expect(
			within( getVisibleBalanceTable() ).queryByRole( 'button' )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'group', { name: 'Balance summary' } )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'report-feedback-survey' )
		).toBeInTheDocument();
		expectBalanceText( 'Starting balance - formatted 2024-03-01 UTC' );
		expectBalanceText( 'Ending balance - formatted 2024-03-31 UTC' );

		for ( const label of [
			'Total charges captured',
			'Fees',
			'Charge fees',
			'Payout fees',
			'Reader costs',
			'Dispute fees',
			'Fee refunds',
			'Refunds',
			'Refund failures',
			'Disputes',
			'Financing payout',
			'Financing paydown',
			'Network costs',
			'Other adjustments',
			'Net balance change in the period',
			'Payouts',
		] ) {
			expectBalanceText( label );
		}

		// formatBalanceAmount renders the standard WooPayments explicit currency
		// format, with a `+` marking inflows.
		expect(
			within( getVisibleBalanceTable() ).getByText( '+$1626.72 USD' )
		).toBeInTheDocument();
		expect(
			within( getVisibleBalanceTable() ).getByText( '-$60.64 USD' )
		).toBeInTheDocument();
		// Payouts is forced negative even when the raw value is positive.
		expect(
			within( getVisibleBalanceTable() ).getByText( '-$11026.08 USD' )
		).toBeInTheDocument();
		const chargesRow = screen.getByRole( 'row', {
			name: /Total charges captured/,
		} );
		// Reproduce the positioning from WordPress admin's common.css so
		// jsdom keeps the label and screen-reader count separated.
		const screenReaderStyles = document.createElement( 'style' );
		screenReaderStyles.textContent =
			'.screen-reader-text { position: absolute; }';
		document.head.append( screenReaderStyles );
		try {
			expect( chargesRow ).toHaveAccessibleName(
				/Total charges captured 8 items/
			);
		} finally {
			screenReaderStyles.remove();
		}
		expect( within( chargesRow ).getByText( '8' ) ).toHaveAttribute(
			'aria-hidden',
			'true'
		);
		expect(
			within( chargesRow ).queryByRole( 'generic', { name: '8' } )
		).not.toBeInTheDocument();
		expect(
			within( chargesRow ).getByText( '8 items' )
		).toBeInTheDocument();
	} );

	it( 'downloads a machine-readable CSV for the selected UTC range', async () => {
		mockBalanceSummaryState( {
			summary: {
				...balanceSummaryFixture,
				period,
			},
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Export' } )
		);

		expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );
		expect( mockDownloadCSVFile ).toHaveBeenCalledWith(
			'wcpay-balance-2026-05-01_2026-05-14.csv',
			expect.any( String )
		);

		const csv = mockDownloadCSVFile.mock.calls[ 0 ][ 1 ] as string;
		expect( csv ).toMatch(
			/^business_name,woopayments_account_id,row_key,label,amount,count,currency,period_start,period_end\n/
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,starting_balance,"Starting balance - formatted 2026-05-01 UTC",10,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,total_charges_captured,"Total charges captured",1626.72,8,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,fees,Fees,-60.64,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,charge_fees,"Charge fees",-59.58,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,dispute_fees,"Dispute fees",-15,,usd,2026-05-01,2026-05-14'
		);
		// `fee_refunds` is positive in the fixture — pins the sign convention
		// for the one sub-row that diverges from the negative fee siblings.
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,fee_refunds,"Fee refunds",16.44,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,payout_fees,"Payout fees",-1,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,reader_fees,"Reader costs",-1.5,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,refunds,Refunds,-215,3,usd,2026-05-01,2026-05-14'
		);
		// `payouts` is the only `displayNegative` row: the fixture stores it
		// positive (1102608) but the screen and the CSV both show it negative.
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,payouts,Payouts,-11026.08,3,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).toContain(
			'"Aperture Science LLC",acct_wcpay_123,ending_balance,"Ending balance - formatted 2026-05-14 UTC",0,,usd,2026-05-01,2026-05-14'
		);
		expect( csv ).not.toContain(
			'This report is provided for informational reconciliation purposes only.'
		);
	} );

	it( 'surfaces a notice when CSV generation fails', async () => {
		const error = new Error( 'download failed' );
		const diagnostic = captureExpectedConsoleError(
			'Balance CSV export failed:',
			error
		);
		restoreConsoleError = diagnostic.restore;
		mockDownloadCSVFile.mockImplementationOnce( () => {
			throw error;
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Export' } )
		);

		expect( mockCreateNotice ).toHaveBeenCalledWith(
			'error',
			'There was a problem generating your export.'
		);
		expect( diagnostic.calls ).toStrictEqual( [
			[ 'Balance CSV export failed:', error ],
		] );
	} );

	it( 'invokes the browser print preview from the Print button', async () => {
		const print = jest.fn();
		restorePrint = overrideWindowMethod( 'print', print );

		renderBalanceReport( { onReload: jest.fn() } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Print' } )
		);

		expect( print ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'renders print-only Balance report content outside the screen layout', () => {
		const { container } = render(
			<BalanceReport onReload={ jest.fn() } />
		);

		const printReport = container.querySelector(
			'.wcpay-reports-balance-print'
		) as HTMLElement;

		expect( printReport ).toBeInTheDocument();
		expect( printReport ).toHaveAttribute( 'aria-hidden', 'true' );
		expect(
			printReport.querySelector( 'img[alt="WooPayments"]' )
		).toBeInTheDocument();
		expect( printReport ).toHaveTextContent( 'Aperture Science LLC' );
		expect( printReport ).toHaveTextContent( 'acct_wcpay_123' );
		expect( printReport ).not.toHaveTextContent(
			'WooPayments account ID:'
		);
		expect( printReport ).toHaveTextContent( 'Automattic Inc.' );
		expect( printReport ).toHaveTextContent( '60 29th Street #343' );
		expect( printReport ).toHaveTextContent(
			'San Francisco, CA, 94110, US'
		);
		expect( printReport ).toHaveTextContent(
			'This report is provided for informational reconciliation purposes only.'
		);
		expect( printReport ).toHaveTextContent(
			'It is not an IRS form, tax statement, bank statement, legal document, or formal financial statement.'
		);
		const table = printReport.querySelector(
			'.wcpay-reports-balance-print__table'
		) as HTMLElement;
		expect( table ).toBeInTheDocument();
		expect(
			within( table ).getByRole( 'columnheader', {
				name: 'Balance summary',
				hidden: true,
			} )
		).toHaveAttribute( 'colspan', '2' );
		expect(
			within( table ).queryByRole( 'columnheader', {
				name: 'Balance row',
				hidden: true,
			} )
		).not.toBeInTheDocument();
	} );

	describe( 'getBalanceReportIdentity fallback behavior', () => {
		it( 'uses the store name in CSV and print output when the account business name is empty', async () => {
			setBalanceReportIdentitySettings( {
				businessName: '',
				storeName: 'Aperture Store',
			} );
			const { container } = renderBalanceReport( {
				onReload: jest.fn(),
			} );

			const csv = await downloadBalanceCSV();

			expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );
			expect( csv ).toContain(
				'"Aperture Store",acct_wcpay_123,starting_balance,"Starting balance - formatted 2024-03-01 UTC",10,,usd,2024-03-01,2024-03-31'
			);
			expect(
				getPrintBusinessLines( getPrintReport( container ) )
			).toEqual( [
				'Aperture Store',
				'acct_wcpay_123',
				...legalPrintBusinessDetails,
			] );
		} );

		it( 'leaves CSV identity fields empty and suppresses optional print lines when identity data is unavailable', async () => {
			setBalanceReportIdentitySettings( {
				businessName: '',
				accountId: '',
				storeName: '',
			} );
			const { container } = renderBalanceReport( {
				onReload: jest.fn(),
			} );

			const csv = await downloadBalanceCSV();

			expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );
			expect( csv ).toContain(
				'\n,,starting_balance,"Starting balance - formatted 2024-03-01 UTC",10,,usd,2024-03-01,2024-03-31'
			);
			expect(
				getPrintBusinessLines( getPrintReport( container ) )
			).toEqual( legalPrintBusinessDetails );
		} );

		it( 'leaves the CSV account column empty and suppresses the print account ID line when account ID is empty', async () => {
			setBalanceReportIdentitySettings( {
				accountId: '',
			} );
			const { container } = renderBalanceReport( {
				onReload: jest.fn(),
			} );

			const csv = await downloadBalanceCSV();

			expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );
			expect( csv ).toContain(
				'"Aperture Science LLC",,starting_balance,"Starting balance - formatted 2024-03-01 UTC",10,,usd,2024-03-01,2024-03-31'
			);
			expect(
				getPrintBusinessLines( getPrintReport( container ) )
			).toEqual( [
				'Aperture Science LLC',
				...legalPrintBusinessDetails,
			] );
		} );

		it( 'quotes comma-containing business names in CSV output', async () => {
			setBalanceReportIdentitySettings( {
				businessName: 'Smith, Jones & Associates',
			} );
			renderBalanceReport( { onReload: jest.fn() } );

			const csv = await downloadBalanceCSV();

			expect( mockDownloadCSVFile ).toHaveBeenCalledTimes( 1 );
			expect( csv ).toContain(
				'"Smith, Jones & Associates",acct_wcpay_123,starting_balance,"Starting balance - formatted 2024-03-01 UTC",10,,usd,2024-03-01,2024-03-31'
			);
		} );
	} );

	it( 'hides optional rows when their amount and count are zero', () => {
		mockBalanceSummaryState( {
			summary: {
				...balanceSummaryFixture,
				network_costs: { amount: 0, count: 0 },
				other_adjustments: { amount: 0, count: 0 },
			},
		} );

		renderBalanceReport( { onReload: jest.fn() } );

		expect( screen.queryByText( 'Network costs' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByText( 'Other adjustments' )
		).not.toBeInTheDocument();
		expectBalanceText( 'Starting balance - formatted 2024-03-01 UTC' );
	} );
} );

describe( 'BalanceReport Tracks', () => {
	it( 'records load success when Balance summary data finishes loading', () => {
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();

		mockBalanceSummaryState();

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent( 'wcpay_reports_balance_load_success', {
			currency: 'usd',
			has_activity: true,
			visible_row_count: expect.any( Number ),
			range_days: 31,
		} );
	} );

	it( 'does not record load success when the Date filter is cleared while Balance data is loading', () => {
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();

		mockBalanceDateFilterState( {
			hasDateFilterValue: false,
		} );
		mockBalanceSummaryState( {
			summary: {},
		} );

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();
	} );

	it( 'does not record load success when a different Balance period is active after loading', () => {
		mockBalanceDateFilterState( {
			period: previousPeriod,
		} );
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();

		mockBalanceDateFilterState();
		mockBalanceSummaryState();

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();
	} );

	it( 'records load error when Balance summary data resolves with a store error', () => {
		mockBalanceSummaryState( {
			summary: {},
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent( 'wcpay_reports_balance_load_error', {
			error_type: 'store',
			range_days: 14,
		} );
	} );

	it( 'records reload clicks from the Balance summary error state', async () => {
		const onReload = jest.fn();
		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		renderBalanceReport( { onReload } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Reload report' } )
		);

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent( 'wcpay_reports_balance_reload_click', {
			range_days: 14,
		} );
		expect( onReload ).toHaveBeenCalledWith( period );
	} );

	it( 'records load error when a reload finishes in the cached error state', async () => {
		const onReload = jest.fn();
		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		const { rerender } = renderBalanceReport( { onReload } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Reload report' } )
		);

		expect( onReload ).toHaveBeenCalledWith( period );
		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent(
			'wcpay_reports_balance_reload_click',
			{
				range_days: 14,
			},
			1
		);

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
			isLoading: true,
		} );

		rerenderBalanceReport( rerender, { onReload } );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		rerenderBalanceReport( rerender, { onReload } );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 2 );
		expectRecordedTracksEvent(
			'wcpay_reports_balance_load_error',
			{
				error_type: 'store',
				range_days: 14,
			},
			2
		);
	} );

	it( 'does not record load error while cached errors are still loading', () => {
		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
			isLoading: true,
		} );

		const { rerender } = renderBalanceReport( { onReload: jest.fn() } );

		expect( mockRecordEvent ).not.toHaveBeenCalled();

		mockBalanceSummaryState( {
			summary: {},
			error: { code: 'server_error' },
		} );

		rerenderBalanceReport( rerender, { onReload: jest.fn() } );

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent( 'wcpay_reports_balance_load_error', {
			error_type: 'store',
			range_days: 14,
		} );
	} );

	it.each( [
		{
			name: 'initial date filter applies',
			hasDateFilterValue: false,
			isInitialApply: true,
		},
		{
			name: 'subsequent date filter applies',
			hasDateFilterValue: true,
			isInitialApply: false,
		},
	] )(
		'records $name with the stable Balance date-filter reference date',
		async ( { hasDateFilterValue, isInitialApply } ) => {
			startBrowserClock( {
				dateOnly: true,
				now: Date.parse( '2026-06-15T12:00:00.000Z' ),
			} );
			const stableNow = new Date( '2026-05-15T12:00:00.000Z' );
			mockBalanceDateFilterState( {
				hasDateFilterValue,
			} );

			renderBalanceReportWithDateFilterNow( stableNow, {
				onReload: jest.fn(),
			} );

			await userEvent.click(
				screen.getByRole( 'button', { name: 'Apply custom date' } )
			);

			expect( mockUseBalanceDateFilter ).toHaveBeenCalledWith(
				stableNow
			);
			expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
			expectRecordedTracksEvent(
				'wcpay_reports_balance_date_filter_change',
				{
					preset: 'last_month',
					range_days: 30,
					is_initial_apply: isInitialApply,
				}
			);
			expect( mockSetBalanceDateFilterValue ).toHaveBeenCalledWith(
				mockAppliedDateFilterValue
			);
		}
	);

	it( 'records date preset changes against the provided reference date', async () => {
		const stableNow = new Date( '2026-05-15T12:00:00.000Z' );
		mockBalanceDateFilterState( {
			hasDateFilterValue: false,
		} );

		renderBalanceReportWithDateFilterNow( stableNow, {
			onReload: jest.fn(),
		} );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Apply click-time date' } )
		);

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent( 'wcpay_reports_balance_date_filter_change', {
			preset: 'last_month',
			range_days: 31,
			is_initial_apply: true,
		} );
		expect( mockSetBalanceDateFilterValue ).toHaveBeenCalledWith(
			mockClickTimeAppliedDateFilterValue
		);
	} );

	it.each( [
		{
			label: 'Previous month',
			expectedValue: {
				operator: 'between',
				value: [ '2026-04-01', '2026-04-30' ],
			},
			expectedTracking: {
				preset: 'last_month',
				range_days: 30,
				is_initial_apply: false,
			},
		},
		{
			label: 'Previous year',
			expectedValue: {
				operator: 'between',
				value: [ '2025-01-01', '2025-12-31' ],
			},
			expectedTracking: {
				preset: 'last_year',
				range_days: 365,
				is_initial_apply: false,
			},
		},
	] )(
		'applies the $label preset from the between date filter as a complete calendar range',
		async ( { label, expectedValue, expectedTracking } ) => {
			mockBalanceDateFilterState( {
				value: {
					operator: 'between',
					value: [ '2026-05-01', '2026-05-14' ],
				},
			} );

			renderBalanceReportWithDateFilterNow(
				new Date( '2026-05-15T12:00:00.000Z' ),
				{ onReload: jest.fn() }
			);

			expect(
				screen.queryByRole( 'button', { name: label } )
			).not.toBeInTheDocument();

			await userEvent.click(
				screen.getByRole( 'button', {
					name: /Date between \(inc\):/,
				} )
			);
			const filterPopover = await screen.findByRole( 'dialog' );
			const presetButton = await within( filterPopover ).findByRole(
				'button',
				{ name: label, pressed: false }
			);

			expectPresetButtonBefore(
				filterPopover,
				'Previous month',
				'Last 7 days'
			);
			expectPresetButtonBefore(
				filterPopover,
				'Previous year',
				'Last 7 days'
			);

			const clock = installScopedBrowserClock( {
				dateOnly: true,
				now: Date.parse( '2026-05-15T12:00:00.000Z' ),
			} );
			try {
				act( () => {
					presetButton.click();
				} );
			} finally {
				clock.restore();
			}

			expect( mockSetBalanceDateFilterValue ).toHaveBeenCalledWith(
				expectedValue
			);
			expectRecordedTracksEvent(
				'wcpay_reports_balance_date_filter_change',
				expectedTracking
			);
		}
	);

	it.each( [
		{
			label: 'Previous month',
			value: {
				operator: 'between',
				value: [ '2026-04-01', '2026-04-30' ],
			},
		},
		{
			label: 'Previous year',
			value: {
				operator: 'between',
				value: [ '2025-01-01', '2025-12-31' ],
			},
		},
	] )(
		'shows the $label preset as selected instead of Custom when the between date filter matches it',
		async ( { label, value } ) => {
			mockBalanceDateFilterState( { value } );

			renderBalanceReportWithDateFilterNow(
				new Date( '2026-05-15T12:00:00.000Z' ),
				{ onReload: jest.fn() }
			);

			await userEvent.click(
				screen.getByRole( 'button', {
					name: /Date between \(inc\):/,
				} )
			);
			const filterPopover = await screen.findByRole( 'dialog' );
			const presetButton = await within( filterPopover ).findByRole(
				'button',
				{ name: label, pressed: true }
			);

			expect( presetButton ).toHaveAttribute( 'aria-pressed', 'true' );
			expect(
				within( filterPopover ).getByRole( 'button', {
					name: 'Custom',
				} )
			).toHaveAttribute( 'aria-pressed', 'false' );
			expect(
				within( filterPopover ).getByRole( 'button', {
					name: 'Custom',
				} )
			).not.toHaveAttribute( 'aria-disabled' );
		}
	);

	it( 'applies a range picked in the calendar only once both ends are picked', async () => {
		mockBalanceDateFilterState( {
			value: {
				operator: 'between',
				value: [ '2026-04-01', '2026-04-30' ],
			},
		} );
		renderBalanceReportWithDateFilterNow(
			new Date( '2026-05-15T12:00:00.000Z' ),
			{ onReload: jest.fn() }
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: /Date between \(inc\):/ } )
		);
		const filterPopover = await screen.findByRole( 'dialog' );

		await userEvent.click(
			within( filterPopover ).getByRole( 'button', {
				name: /April 5, 2026/,
			} )
		);

		expect( mockSetBalanceDateFilterValue ).not.toHaveBeenCalled();
		expect(
			within( filterPopover ).queryByRole( 'button', {
				name: 'Previous month',
				pressed: true,
			} )
		).not.toBeInTheDocument();

		await userEvent.click(
			within( filterPopover ).getByRole( 'button', {
				name: /April 9, 2026/,
			} )
		);

		expect( mockSetBalanceDateFilterValue ).toHaveBeenCalledWith( {
			operator: 'between',
			value: [ '2026-04-05', '2026-04-09' ],
		} );
	} );

	it( 'does not mark Custom disabled as the selected range changes', async () => {
		const now = new Date( '2026-05-15T12:00:00.000Z' );
		const onReload = jest.fn();
		mockBalanceDateFilterState( {
			value: {
				operator: 'between',
				value: [ '2025-01-01', '2025-12-31' ],
			},
		} );

		const { rerender } = renderBalanceReportWithDateFilterNow( now, {
			onReload,
		} );

		await userEvent.click(
			screen.getByRole( 'button', {
				name: /Date between \(inc\):/,
			} )
		);
		let filterPopover = await screen.findByRole( 'dialog' );
		expect(
			within( filterPopover ).getByRole( 'button', {
				name: 'Custom',
			} )
		).not.toHaveAttribute( 'aria-disabled' );

		mockBalanceDateFilterState( {
			value: {
				operator: 'between',
				value: [ '2026-05-01', '2026-05-14' ],
			},
		} );
		rerender(
			<BalanceDateFilterNowContext.Provider value={ now }>
				<BalanceReport onReload={ onReload } />
			</BalanceDateFilterNowContext.Provider>
		);
		filterPopover = await screen.findByRole( 'dialog' );

		expect(
			within( filterPopover ).getByRole( 'button', {
				name: 'Custom',
			} )
		).not.toHaveAttribute( 'aria-disabled' );
	} );

	it.each( [
		{
			nativeLabel: 'Month to date',
			customLabel: 'Previous month',
			customValue: {
				operator: 'between',
				value: [ '2026-04-01', '2026-04-30' ],
			},
		},
		{
			nativeLabel: 'Last year',
			customLabel: 'Previous year',
			customValue: {
				operator: 'between',
				value: [ '2025-01-01', '2025-12-31' ],
			},
		},
	] )(
		'unselects the native $nativeLabel preset when $customLabel is selected',
		async ( { nativeLabel, customLabel, customValue } ) => {
			const now = new Date( '2026-05-15T12:00:00.000Z' );
			const onReload = jest.fn();
			mockBalanceDateFilterState( {
				value: {
					operator: 'between',
					value: [ '2026-05-01', '2026-05-14' ],
				},
			} );

			const { rerender } = renderBalanceReportWithDateFilterNow( now, {
				onReload,
			} );

			await userEvent.click(
				screen.getByRole( 'button', {
					name: /Date between \(inc\):/,
				} )
			);
			const filterPopover = await screen.findByRole( 'dialog' );
			const nativePreset = within( filterPopover ).getByRole( 'button', {
				name: nativeLabel,
			} );
			const customPreset = await within( filterPopover ).findByRole(
				'button',
				{ name: customLabel, pressed: false }
			);

			await userEvent.click( nativePreset );

			expect( nativePreset ).toHaveAttribute( 'aria-pressed', 'true' );

			const clock = installScopedBrowserClock( {
				dateOnly: true,
				now: now.getTime(),
			} );
			try {
				act( () => {
					customPreset.click();
				} );
			} finally {
				clock.restore();
			}

			mockBalanceDateFilterState( { value: customValue } );
			rerender(
				<BalanceDateFilterNowContext.Provider value={ now }>
					<BalanceReport onReload={ onReload } />
				</BalanceDateFilterNowContext.Provider>
			);

			const rerenderedPopover = await screen.findByRole( 'dialog' );
			expect(
				await within( rerenderedPopover ).findByRole( 'button', {
					name: customLabel,
					pressed: true,
				} )
			).toHaveAttribute( 'aria-pressed', 'true' );
			expect(
				within( rerenderedPopover ).getByRole( 'button', {
					name: nativeLabel,
				} )
			).toHaveAttribute( 'aria-pressed', 'false' );
		}
	);

	it( 'records reset date filter changes when the native date filter is cleared', async () => {
		renderBalanceReport( { onReload: jest.fn() } );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Clear Date filter' } )
		);

		expect( mockRecordEvent ).toHaveBeenCalledTimes( 1 );
		expectRecordedTracksEvent( 'wcpay_reports_balance_date_filter_change', {
			preset: 'reset',
			range_days: null,
			is_initial_apply: false,
		} );
		expect( mockSetBalanceDateFilterValue ).toHaveBeenCalledWith(
			undefined
		);
	} );
} );
