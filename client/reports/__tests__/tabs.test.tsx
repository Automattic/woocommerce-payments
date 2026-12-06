/** @format */

/**
 * External dependencies
 */
import React from 'react';
import {
	act,
	cleanup,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { recordEvent } from 'tracks';

/**
 * Internal dependencies
 */
import { ReportsPage } from '..';
import { REPORTS_STORE_NAME as WCPAY_STORE_NAME } from 'wcpay/data/store-names';
import { getQuery, updateQueryString } from '@woocommerce/navigation';
import { useDispatch } from '@wordpress/data';
import { overrideWindowMethod } from 'jest-utils/browser-state';

jest.mock( 'tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

const recordEventMock = recordEvent as jest.MockedFunction<
	typeof recordEvent
>;

jest.mock( '../fees', () => ( {
	FeesReport: ( { onReload }: { onReload?: () => void } ) => (
		<div>
			<div>Fees ledger table</div>
			<button onClick={ onReload }>Reload</button>
		</div>
	),
} ) );

// Stub the Fees + Balance summary hooks so the Export / Print actions in the
// Reports header render without exercising the real @wordpress/data
// selectors (this test only cares about tab navigation behavior).
jest.mock( 'wcpay/data/reports', () => ( {
	// The reload hook dispatches against this store descriptor; expose its name
	// so `useDispatch` is keyed on the value the assertions compare against.
	// (Literal, not the imported constant — jest.mock factories can't close over
	// out-of-scope variables.)
	store: 'wc/payments/reports',
	useReportsFeesSummary: () => ( {
		feesSummary: { count: 0 },
		isLoading: false,
	} ),
	useReportsBalanceSummary: () => ( {
		summary: {},
		error: {},
		isLoading: false,
	} ),
} ) );

jest.mock( 'wcpay/data/reports/hooks', () => ( {
	useReportsFeesSummary: () => ( {
		feesSummary: { count: 0 },
		isLoading: false,
	} ),
} ) );

// BalanceActions reads the Date filter via its own hook.
jest.mock( '../balance/use-balance-date-filter', () => ( {
	BalanceDateFilterNowContext: jest
		.requireActual( 'react' )
		.createContext( undefined ),
	useBalanceDateFilter: () => ( {
		value: undefined,
		period: { start: '', end: '' },
		hasDateFilterValue: false,
		setValue: jest.fn(),
	} ),
} ) );

const activeBalancePeriod = {
	start: '2026-05-01T00:00:00.000Z',
	end: '2026-05-20T23:59:59.999Z',
};

jest.mock( '../balance', () => ( {
	BalanceReport: ( {
		onReload,
	}: {
		onReload?: ( period?: typeof activeBalancePeriod ) => void;
	} ) => (
		<div>
			<div>Balance summary table</div>
			<button onClick={ () => onReload?.( activeBalancePeriod ) }>
				Reload
			</button>
		</div>
	),
} ) );

jest.mock( '@woocommerce/navigation', () => ( {
	getPersistedQuery: () => ( {} ),
	getQuery: jest.fn(),
	updateQueryString: jest.fn(),
} ) );

// Explicit, narrow mock of @wordpress/data. We only rely on `useDispatch` in
// this test, but stub the other commonly-imported helpers so that components
// elsewhere in the render tree fail visibly (rather than silently receiving
// `undefined`) if they grow a new dependency on the data module.
jest.mock( '@wordpress/data', () => ( {
	useDispatch: jest.fn(),
	useSelect: jest.fn( ( mapSelect: ( fn: () => unknown ) => unknown ) =>
		typeof mapSelect === 'function' ? mapSelect( () => ( {} ) ) : undefined
	),
	select: jest.fn( () => ( {} ) ),
	dispatch: jest.fn( () => ( {} ) ),
	withSelect:
		( mapSelect: unknown ) =>
		( Component: React.ComponentType< unknown > ) => {
			void mapSelect;
			return Component;
		},
	withDispatch:
		( mapDispatch: unknown ) =>
		( Component: React.ComponentType< unknown > ) => {
			void mapDispatch;
			return Component;
		},
	register: jest.fn(),
	combineReducers: ( reducers: Record< string, unknown > ) => reducers,
	createReduxStore: jest.fn(),
} ) );

const mockGetQuery = getQuery as jest.Mock;
const mockUpdateQueryString = updateQueryString as jest.Mock;
const mockUseDispatch = useDispatch as jest.Mock;

declare const global: {
	wcpaySettings: {
		accountDefaultCurrency?: string;
		featureFlags: Record< string, boolean >;
		fraudServices: unknown[];
	};
};

const reportPanel = ( name: 'Balance' | 'Fees' ) =>
	within( screen.getByRole( 'tabpanel', { name } ) );

const reloadReport = async ( name: 'Balance' | 'Fees' ) => {
	await userEvent.click(
		await reportPanel( name ).findByRole( 'button', { name: 'Reload' } )
	);
};

describe( 'Reports page tabs', () => {
	const invalidateResolution = jest.fn();
	const invalidateResolutionForStoreSelector = jest.fn();
	let restoreSettings: () => void;

	const renderReportsPage = async ( props = {} ) => {
		const result = render( <ReportsPage { ...props } /> );

		await waitFor( () => {
			expect(
				screen.getByRole( 'tab', { name: 'Balance' } )
			).toBeInTheDocument();
		} );

		return result;
	};

	beforeEach( () => {
		restoreSettings = overrideWindowMethod( 'wcpaySettings', {
			accountDefaultCurrency: 'USD',
			featureFlags: {},
			fraudServices: [],
		} );
		mockGetQuery.mockReset().mockReturnValue( {} );
		mockUseDispatch.mockImplementation( ( storeName ) => {
			if ( WCPAY_STORE_NAME === storeName ) {
				return {
					invalidateResolution,
					invalidateResolutionForStoreSelector,
				};
			}
			return {};
		} );
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restoreSettings();
		}
	} );

	it( 'defaults to the Balance tab and renders Balance before Fees', async () => {
		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		const tabs = screen.getAllByRole( 'tab' );

		expect( tabs.map( ( tab ) => tab.textContent ) ).toEqual( [
			'Balance',
			'Fees',
		] );
		expect(
			screen.getByRole( 'tab', { name: 'Balance' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		expect(
			screen.getByText( /reconciliation reports/i )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'Reports', level: 1 } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'navigation', { name: 'Breadcrumb' } )
		).not.toBeInTheDocument();
	} );

	it( 'uses the tab query parameter for direct Fees navigation', async () => {
		mockGetQuery.mockReturnValue( { tab: 'fees' } );

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		expect( screen.getByRole( 'tab', { name: 'Fees' } ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);
		expect(
			screen.queryByRole( 'navigation', { name: 'Breadcrumb' } )
		).not.toBeInTheDocument();
	} );

	it( 'syncs the active tab from browser history changes', async () => {
		mockGetQuery.mockReturnValue( { tab: 'fees' } );

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		expect( screen.getByRole( 'tab', { name: 'Fees' } ) ).toHaveAttribute(
			'aria-selected',
			'true'
		);

		mockGetQuery.mockReturnValue( { tab: 'balance' } );
		await act( async () => {
			window.dispatchEvent( new Event( 'popstate' ) );
		} );

		await waitFor( () => {
			expect(
				screen.getByRole( 'tab', { name: 'Balance' } )
			).toHaveAttribute( 'aria-selected', 'true' );
		} );
	} );

	it( 'updates the query string when switching tabs', async () => {
		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		// TabPanel schedules an internal Ariakit tab update outside userEvent's
		// act boundary, so this click needs a narrow wrapper.
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'tab', { name: 'Fees' } )
			);
		} );

		await waitFor( () => {
			expect( mockUpdateQueryString ).toHaveBeenCalledWith(
				{ tab: 'fees' },
				'/payments/reports'
			);
		} );
		expect( mockUpdateQueryString ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'tab', { name: 'Fees' } ) ).toHaveFocus();
	} );

	it( 'emits page_view on mount with the resolved tab', async () => {
		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		expect( recordEventMock ).toHaveBeenCalledWith( 'page_view', {
			path: 'payments_reports',
			tab: 'balance',
		} );
	} );

	it( 'reflects ?tab=fees in the mount page_view event', async () => {
		mockGetQuery.mockReturnValue( { tab: 'fees' } );

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		expect( recordEventMock ).toHaveBeenCalledWith( 'page_view', {
			path: 'payments_reports',
			tab: 'fees',
		} );
	} );

	it( 'emits wcpay_reports_tab_change when the user switches tabs', async () => {
		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'tab', { name: 'Fees' } )
			);
		} );

		expect( recordEventMock ).toHaveBeenCalledWith(
			'wcpay_reports_tab_change',
			{ from_tab: 'balance', to_tab: 'fees' }
		);
	} );

	it( 'does not emit wcpay_reports_tab_change when the same tab is re-selected', async () => {
		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'tab', { name: 'Balance' } )
			);
		} );

		expect(
			recordEventMock.mock.calls.map( ( [ event ] ) => event )
		).not.toContain( 'wcpay_reports_tab_change' );
	} );

	it( 'reloads the Balance tab in place by invalidating the active Balance period', async () => {
		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		await reloadReport( 'Balance' );

		expect( invalidateResolution ).toHaveBeenCalledWith(
			'getReportsBalanceSummary',
			[
				{
					dateStart: '2026-05-01T00:00:00.000Z',
					dateEnd: '2026-05-20T23:59:59.999Z',
					currency: 'usd',
				},
			]
		);
	} );

	it( 'reloads the Balance tab with the configured EUR currency', async () => {
		global.wcpaySettings.accountDefaultCurrency = 'EUR';

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		await reloadReport( 'Balance' );

		expect( invalidateResolution ).toHaveBeenCalledWith(
			'getReportsBalanceSummary',
			[
				{
					dateStart: '2026-05-01T00:00:00.000Z',
					dateEnd: '2026-05-20T23:59:59.999Z',
					currency: 'eur',
				},
			]
		);
	} );

	it( 'does not crash the Reports page when the account default currency is missing', async () => {
		global.wcpaySettings.accountDefaultCurrency = undefined;

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		await reloadReport( 'Balance' );

		expect( invalidateResolution ).toHaveBeenCalledWith(
			'getReportsBalanceSummary',
			[
				{
					dateStart: '2026-05-01T00:00:00.000Z',
					dateEnd: '2026-05-20T23:59:59.999Z',
					currency: '',
				},
			]
		);
	} );

	it( 'reloads the Fees tab by invalidating all Fees selector resolutions', async () => {
		mockGetQuery.mockReturnValue( { tab: 'fees' } );

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		await reloadReport( 'Fees' );

		expect( invalidateResolutionForStoreSelector ).toHaveBeenCalledWith(
			'getReportsFees'
		);
		expect( invalidateResolutionForStoreSelector ).toHaveBeenCalledWith(
			'getReportsFeesSummary'
		);
	} );

	it( 'renders the Fees report when Fees tab is active', async () => {
		mockGetQuery.mockReturnValue( { tab: 'fees' } );

		await renderReportsPage( {
			now: new Date( '2026-05-06T12:00:00Z' ),
		} );

		expect(
			await reportPanel( 'Fees' ).findByText( 'Fees ledger table' )
		).toBeInTheDocument();
	} );
} );
