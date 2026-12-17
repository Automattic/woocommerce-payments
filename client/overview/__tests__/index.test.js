/** @format */

/**
 * External dependencies
 */
import { cleanup, render, screen, within } from '@testing-library/react';
import { getHistory } from '@woocommerce/navigation';
import { createMemoryHistory } from 'history';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import OverviewPage from '../';
import { overrideProperty } from 'jest-utils/browser-state';
import preserveWordPressAnnouncements from 'jest-utils/preserve-wordpress-announcements';

const settingsMock = {
	enabled_payment_method_ids: [ 'foo', 'bar' ],
	is_wcpay_enabled: true,
};

jest.mock( 'wcpay/embedded-components', () => {
	return {
		EmbeddedConnectNotificationBanner: () => (
			<div className="embedded-connec-notification-banner"></div>
		),
	};
} );
jest.mock( '../inbox-notifications', () =>
	jest.fn().mockImplementation( () => '[inbox-notifications]' )
);
jest.mock( '@woocommerce/navigation', () => ( {
	...jest.requireActual( '@woocommerce/navigation' ),
	getQuery: ( ...args ) => mockInputs.getQuery( ...args ),
	getHistory: () => mockInputs.history,
} ) );

jest.mock( '@wordpress/data', () => ( {
	// Slice stores self-register on import; stub the registration APIs.
	createReduxStore: jest.fn(),
	register: jest.fn(),
	registerStore: jest.fn(),
	combineReducers: jest.fn(),
	useDispatch: jest.fn( () => ( { updateOptions: jest.fn() } ) ),
	dispatch: jest.fn( () => ( {
		setIsMatching: jest.fn(),
		onLoad: jest.fn(),
	} ) ),
	withDispatch: jest.fn( () => jest.fn() ),
	createRegistryControl: jest.fn(),
	select: () => ( { getSettings: () => settingsMock } ),
	withSelect: jest.fn( () => jest.fn() ),
	useSelect: jest.fn( () => ( { getNotices: jest.fn() } ) ),
} ) );
jest.mock( '@wordpress/data-controls' );
jest.mock( 'wcpay/data/capital', () => ( {
	useActiveLoanSummary: jest.fn().mockReturnValue( { isLoading: true } ),
} ) );
jest.mock( 'wcpay/data/deposits', () => ( {
	useDeposits: jest
		.fn()
		.mockReturnValue( { deposits: [], isLoading: false } ),
	useAllDepositsOverviews: () => mockInputs.balances,
} ) );
jest.mock( 'wcpay/data/disputes', () => ( {
	useDisputes: ( ...args ) => mockInputs.useDisputes( ...args ),
	useDisputesSummary: ( ...args ) => mockInputs.useDisputesSummary( ...args ),
} ) );
jest.mock( 'wcpay/data/early-fraud-warnings', () => ( {
	useActiveEarlyFraudWarnings: () => mockInputs.fraudWarnings,
} ) );
jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: jest
		.fn()
		.mockReturnValue( { pmPromotions: [], isLoading: false } ),
	usePmPromotionActions: jest.fn().mockReturnValue( {
		activatePmPromotion: jest.fn(),
		dismissPmPromotion: jest.fn(),
	} ),
} ) );
jest.mock( 'wcpay/data/settings', () => ( {
	useGetSettings: () => mockInputs.settings,
	useSettings: () => ( {} ),
} ) );

let mockInputs;
const fraudWarning = {
	order_id: 42,
	charge_id: 'ch_flagged',
	created: 1719800000,
};
const fraudTaskTitle = 'Review order #42 flagged for potential fraud';

const loanOfferErrorText =
	'There was a problem redirecting you to the loan offer. Please check that it is not expired and try again.';

const serverLinkErrorText =
	'There was a problem redirecting you to the requested link. Please check that it is valid and try again.';

// Skip transparent wrappers when locating and measuring the layout panels.
const layoutAncestors = ( element ) => {
	const ancestors = [];
	for (
		let parent = element.parentElement;
		parent;
		parent = parent.parentElement
	) {
		if ( getComputedStyle( parent ).display !== 'contents' ) {
			ancestors.push( parent );
		}
	}
	return ancestors;
};

const layoutChildren = ( element ) =>
	Array.from( element.children ).flatMap( ( child ) => {
		const { display } = getComputedStyle( child );
		if ( display === 'contents' ) {
			return layoutChildren( child );
		}
		return display === 'none' ? [] : [ child ];
	} );

describe( 'Overview page', () => {
	let restoreCase;
	beforeEach( () => {
		const previousInputs = mockInputs;
		const restoreAnnouncements = preserveWordPressAnnouncements();
		const restoreSettings = overrideProperty( global, 'wcpaySettings', {
			zeroDecimalCurrencies: [],
			connect: { country: 'US' },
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
			overviewTasksVisibility: {
				deletedTodoTasks: [],
				dismissedTodoTasks: [],
				remindMeLaterTodoTasks: {},
			},
			accountStatus: {
				status: 'complete',
				paymentsEnabled: 1,
				deposits: {
					status: 'enabled',
					interval: 'weekly',
				},
			},
			accountFees: {
				base: {
					currency: 'EUR',
					percentage_rate: 0.029,
					fixed_rate: 0.3,
				},
				discount: [],
			},
			featureFlags: {},
			accountLoans: {},
			accountDetails: {
				account_status: {
					text: 'Complete',
					background_color: 'green',
				},
				payout_status: {
					text: 'Enabled',
					background_color: 'green',
				},
				banner: null,
			},
		} );
		mockInputs = {
			getQuery: jest.fn().mockReturnValue( {} ),
			history: createMemoryHistory(),
			settings: { enabled_payment_method_ids: [ 'foo', 'bar' ] },
			balances: { overviews: { currencies: [] } },
			useDisputes: jest
				.fn()
				.mockReturnValue( { disputes: [], isLoading: false } ),
			useDisputesSummary: jest
				.fn()
				.mockReturnValue( { disputesSummary: {}, isLoading: false } ),
			fraudWarnings: { activeEarlyFraudWarnings: [], hasLoaded: true },
		};
		restoreCase = () => {
			mockInputs = previousInputs;
			restoreSettings();
			restoreAnnouncements();
		};
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restoreCase();
		}
	} );

	it( 'does not load dispute rows before the summary finds one dispute', () => {
		render( <OverviewPage /> );

		expect( mockInputs.useDisputesSummary ).toHaveBeenCalledWith( {
			filter: 'awaiting_response',
		} );
		expect( mockInputs.useDisputes ).toHaveBeenCalledWith(
			{
				filter: 'awaiting_response',
				per_page: 1,
			},
			false
		);
	} );

	it( 'shows the specific dispute action only after the single row has loaded', async () => {
		const activeDispute = { dispute_id: 'dp_1', charge_id: 'ch_1' };
		const activeDisputesSummary = {
			count: 1,
			amount_by_currency: { usd: 1000 },
			earliest_due_by: '2000-02-01 23:59:59',
		};
		mockInputs.useDisputes.mockReturnValue( {
			disputes: [ activeDispute ],
			isLoading: true,
		} );
		mockInputs.useDisputesSummary.mockReturnValue( {
			disputesSummary: activeDisputesSummary,
			isLoading: false,
		} );

		const { rerender } = render( <OverviewPage /> );

		expect( mockInputs.useDisputes ).toHaveBeenCalledWith(
			{ filter: 'awaiting_response', per_page: 1 },
			true
		);
		expect(
			screen.queryByText( 'Respond to a dispute for $10.00' )
		).not.toBeInTheDocument();

		mockInputs.useDisputes.mockReturnValue( {
			disputes: [ activeDispute ],
			isLoading: false,
		} );
		rerender( <OverviewPage /> );

		expect(
			screen.getByText( 'Respond to a dispute for $10.00' )
		).toBeVisible();
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Respond now' } )
		);
		const destination = new URLSearchParams( getHistory().location.search );
		expect( destination.get( 'id' ) ).toBe( 'ch_1' );
		expect( destination.get( 'path' ) ).toBe(
			'/payments/transactions/details'
		);
	} );

	it( 'Renders even when the settings request has failed', () => {
		mockInputs.settings = {};

		expect( () => render( <OverviewPage /> ) ).not.toThrow();
	} );

	it( 'shows the task section only when the merchant has a task', () => {
		mockInputs.balances = {
			overviews: {
				account: null,
				currencies: [
					{ currency: 'USD', available: { amount: 12500 } },
				],
			},
		};
		global.wcpaySettings.wpcomReconnectUrl =
			'https://example.test/reconnect';
		const { container, rerender } = render( <OverviewPage /> );

		const page = within( container );
		const reconnect = page.getByRole( 'button', { name: 'Reconnect' } );
		expect( reconnect ).toBeEnabled();
		const expectVisibleBalance = () => {
			const heading = page.getByText( 'Balance' );
			const funds = page.getByLabelText( 'Available funds' );
			expect( heading ).toBeVisible();
			expect( funds ).toBeVisible();
			expect( funds ).toHaveTextContent( /^\$125\.00$/ );
			return heading;
		};
		const populatedLayout = layoutAncestors( expectVisibleBalance() );
		const sharedLevel = populatedLayout.findIndex( ( parent ) =>
			parent.contains( reconnect )
		);
		const populatedPanels = layoutChildren(
			populatedLayout[ sharedLevel ]
		);
		global.wcpaySettings.wpcomReconnectUrl = undefined;
		rerender( <OverviewPage /> );

		expect(
			page.queryByRole( 'button', { name: 'Reconnect' } )
		).not.toBeInTheDocument();
		const remainingLayout = layoutAncestors( expectVisibleBalance() );
		expect( layoutChildren( remainingLayout[ sharedLevel ] ) ).toHaveLength(
			populatedPanels.length - 1
		);
	} );

	it( 'Displays the login error for query param wcpay-login-error=1', () => {
		mockInputs.getQuery.mockReturnValue( { 'wcpay-login-error': '1' } );

		const { container } = render( <OverviewPage /> );

		expect(
			container.querySelector(
				'.wcpay-banner-notice.is-error.wcpay-login-error'
			)
		).toBeVisible();
	} );

	it( 'Displays the notice for Jetpack Identity Crisis', () => {
		global.wcpaySettings = {
			...global.wcpaySettings,
			isJetpackIdcActive: 1,
		};

		const { container } = render( <OverviewPage /> );

		expect(
			container.querySelector( '.wcpay-jetpack-idc-notice' )
		).toBeVisible();
	} );

	it( 'Displays the server link redirection error message for query param wcpay-server-link-error=1', () => {
		mockInputs.getQuery.mockReturnValue( {
			'wcpay-server-link-error': '1',
		} );

		render( <OverviewPage /> );

		expect(
			screen.queryByText( ( content, element ) => {
				return (
					serverLinkErrorText === content &&
					! element.classList.contains( 'a11y-speak-region' )
				);
			} )
		).toBeVisible();
	} );

	it( 'Does not display the server link redirection error message when there the query parameter is not present', () => {
		render( <OverviewPage /> );

		expect(
			screen.queryByText( ( content, element ) => {
				return (
					serverLinkErrorText === content &&
					! element.classList.contains( 'a11y-speak-region' )
				);
			} )
		).toBeNull();
	} );

	it( 'Displays the view loan error message for query param wcpay-loan-offer-error=1', () => {
		mockInputs.getQuery.mockReturnValue( {
			'wcpay-loan-offer-error': '1',
		} );

		render( <OverviewPage /> );

		expect(
			screen.queryByText( ( content, element ) => {
				return (
					loanOfferErrorText === content &&
					! element.classList.contains( 'a11y-speak-region' )
				);
			} )
		).toBeVisible();
	} );

	it( 'Does not display the view loan error message when there the query parameter is not present', () => {
		render( <OverviewPage /> );

		expect(
			screen.queryByText( ( content, element ) => {
				return (
					loanOfferErrorText === content &&
					! element.classList.contains( 'a11y-speak-region' )
				);
			} )
		).toBeNull();
	} );

	it( 'Does not display loan summary when there is no loan', () => {
		global.wcpaySettings = {
			...global.wcpaySettings,
			accountLoans: {
				has_active_loan: false,
			},
		};

		const { container } = render( <OverviewPage /> );

		expect(
			container.querySelector( '.wcpay-loan-summary-header' )
		).toBeNull();
	} );

	it( 'Displays loan summary when there is a loan', () => {
		global.wcpaySettings = {
			...global.wcpaySettings,
			accountLoans: {
				has_active_loan: true,
			},
		};

		const { container } = render( <OverviewPage /> );

		expect(
			container.querySelector( '.wcpay-loan-summary-header' )
		).toBeVisible();
	} );

	it( 'displays ConnectionSuccessModal', () => {
		mockInputs.getQuery.mockReturnValue( {
			'wcpay-connection-success': '1',
		} );

		global.wcpaySettings.testModeOnboarding = false;

		render( <OverviewPage /> );

		expect(
			screen.getByText( "You're ready to accept payments!" )
		).toBeInTheDocument();
	} );

	it( 'does not displays ConnectionSuccessModal when no query param', () => {
		const query = () =>
			screen.queryByText( "You're ready to accept payments!" );

		global.wcpaySettings.testModeOnboarding = false;

		render( <OverviewPage /> );

		expect( query() ).not.toBeInTheDocument();
	} );

	it( 'does not displays ConnectionSuccessModal when testModeOnboarding', () => {
		const query = () =>
			screen.queryByText( "You're ready to accept payments!" );
		mockInputs.getQuery.mockReturnValue( {
			'wcpay-connection-success': '1',
		} );

		global.wcpaySettings.testModeOnboarding = true;

		render( <OverviewPage /> );

		expect( query() ).not.toBeInTheDocument();
	} );
	it( 'withholds early fraud warnings from the task list until they have loaded', () => {
		mockInputs.fraudWarnings = {
			activeEarlyFraudWarnings: [ fraudWarning ],
			hasLoaded: false,
		};

		render( <OverviewPage /> );

		expect( screen.queryByText( fraudTaskTitle ) ).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Review payment' } )
		).not.toBeInTheDocument();
	} );

	it( 'shows early fraud warnings once their details have loaded', () => {
		mockInputs.fraudWarnings = {
			activeEarlyFraudWarnings: [ fraudWarning ],
			hasLoaded: true,
		};

		render( <OverviewPage /> );

		expect( screen.getByText( fraudTaskTitle ) ).toBeVisible();
		expect(
			screen.getByRole( 'button', { name: 'Review payment' } )
		).toBeEnabled();
	} );
} );
