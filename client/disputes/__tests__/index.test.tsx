/** @format */
/**
 * External dependencies
 */
import { render, screen, within } from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';
import { useUserPreferences } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import {
	setupUserWithFakeTimers,
	cleanupUserWithFakeTimers,
} from 'jest-utils/user-event-timers';
import DisputesList from '..';
import { useDisputes, useDisputesSummary } from 'wcpay/data/disputes';
import { useSettings } from 'wcpay/data/settings';
import {
	overrideProperty,
	overrideWindowMethod,
} from 'jest-utils/browser-state';
import React, { act } from 'react';
import {
	CachedDispute,
	DisputeReason,
	DisputeStatus,
} from 'wcpay/types/disputes';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

// Workaround for mocking @wordpress/data.
// See https://github.com/WordPress/gutenberg/issues/15031
jest.mock( '@wordpress/data', () => ( {
	// Slice stores self-register on import; stub the registration APIs.
	createReduxStore: jest.fn(),
	register: jest.fn(),
	combineReducers: jest.fn(),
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

jest.mock( 'wcpay/data/disputes', () => ( {
	useDisputes: jest.fn(),
	useDisputesSummary: jest.fn(),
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
	useSettings: jest.fn(),
} ) );

jest.mock( '@woocommerce/data', () => {
	const actualModule = jest.requireActual( '@woocommerce/data' );

	return {
		...actualModule,
		useUserPreferences: jest.fn(),
	};
} );

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;

const mockUseDisputes = useDisputes as jest.MockedFunction<
	typeof useDisputes
>;

const mockUseDisputesSummary = useDisputesSummary as jest.MockedFunction<
	typeof useDisputesSummary
>;

const mockUseSettings = useSettings as jest.MockedFunction<
	typeof useSettings
>;

const mockUseUserPreferences = useUserPreferences as jest.MockedFunction<
	typeof useUserPreferences
>;

declare const global: {
	wcpaySettings: {
		zeroDecimalCurrencies: string[];
		connect: {
			country: string;
		};
		currentUserEmail: string;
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
		dateFormat?: string;
		timeFormat?: string;
	};
};

const mockDisputes = [
	{
		wcpay_disputes_cache_id: 4,
		stripe_account_id: 'acct_test',
		dispute_id: 'dp_asdfghjkl',
		charge_id: 'ch_mock',
		amount: 1000,
		currency: 'usd',
		reason: 'fraudulent' as DisputeReason,
		source: 'visa',
		order_number: 1,
		customer_name: 'Mock customer',
		customer_email: 'mock@customer.net',
		customer_country: 'US',
		status: 'needs_response' as DisputeStatus,
		created: '2019-11-01 23:59:59',
		due_by: '2019-11-10 02:46:00',
		order: {
			id: 101,
			number: '1',
			customer_url: 'https://shop.local',
			url: 'http://test.local/order/1',
		} as any,
	} as CachedDispute,
	{
		// dispute without order or charge information
		wcpay_disputes_cache_id: 5,
		stripe_account_id: 'acct_test',
		dispute_id: 'dp_zxcvbnm',
		charge_id: 'ch_mock',
		amount: 1050,
		currency: 'usd',
		reason: 'general' as DisputeReason,
		order_number: 2,
		status: 'under_review' as DisputeStatus,
		created: '2019-10-30 09:14:33',
		due_by: '2019-11-06 23:00:59',
	} as CachedDispute,
	{
		wcpay_disputes_cache_id: 6,
		stripe_account_id: 'acct_test',
		dispute_id: 'dp_rstyuoi',
		charge_id: 'ch_mock',
		amount: 2000,
		currency: 'usd',
		reason: 'general' as DisputeReason,
		source: 'visa',
		order_number: 1,
		customer_name: 'Mock customer',
		customer_email: 'mock@customer.net',
		customer_country: 'US',
		status: 'needs_response' as DisputeStatus,
		created: '2019-11-01 23:59:59',
		due_by: '2019-11-08 02:46:00',
		order: {
			id: 103,
			number: '3',
			url: 'http://test.local/order/3',
		} as any,
	} as CachedDispute,
];

describe( 'Disputes list', () => {
	let restoreDateNow: () => void;
	let restoreSettings: () => void;

	beforeEach( () => {
		restoreDateNow = overrideProperty( Date, 'now', () =>
			Date.parse( '2019-11-07T12:33:37.000Z' )
		);
		mockApiFetch.mockReset();
		mockUseDisputes.mockReturnValue( {
			isLoading: false,
			disputes: mockDisputes,
		} );
		mockUseDisputesSummary.mockReturnValue( {
			isLoading: false,
			disputesSummary: { count: mockDisputes.length },
		} );

		mockUseSettings.mockReturnValue( {
			isLoading: false,
			isSaving: false,
			saveSettings: () => Promise.resolve( true ),
			isDirty: false,
		} );

		mockUseUserPreferences.mockReturnValue( {
			updateUserPreferences: jest.fn(),
			wc_payments_disputes_hidden_columns: '',
			isRequesting: false,
		} as any );

		restoreSettings = overrideProperty( global, 'wcpaySettings', {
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
			dateFormat: 'Y-m-d',
			timeFormat: 'g:iA',
		} );
	} );

	afterEach( () => {
		restoreSettings();
		restoreDateNow();
	} );

	test( 'renders correctly', () => {
		mockUseDisputesSummary.mockReturnValue( {
			isLoading: false,
			disputesSummary: {
				count: 25,
			},
		} );

		const { container: list } = render( <DisputesList /> );
		expect( list ).toMatchSnapshot();
	} );

	const getRespondByCell = () => {
		const column = screen
			.getAllByRole( 'columnheader' )
			.findIndex( ( header ) =>
				header.textContent?.includes( 'Respond by' )
			);
		const [ , firstRow ] = screen.getAllByRole( 'row' );
		return firstRow.children[ column ].firstElementChild as HTMLElement;
	};

	const renderRespondByCell = (
		overrides: Partial< CachedDispute > = {}
	) => {
		mockUseDisputes.mockReturnValue( {
			isLoading: false,
			disputes: [ { ...mockDisputes[ 0 ], ...overrides } ],
		} );

		render( <DisputesList /> );

		return getRespondByCell();
	};

	// The mocked current time is 2019-11-07 12:33:37 UTC.
	test.each( [
		[ 'needs_response', '2019-11-08 02:46:00', 'Last day today' ],
		[ 'needs_response', '2019-11-08 12:33:37', 'Last day today' ],
		[ 'needs_response', '2019-11-08 13:33:37', '1 day left' ],
		[ 'needs_response', '2019-11-08 22:00:00', '1 day left' ],
		[ 'needs_response', '2019-11-10 02:46:00', '2 days left' ],
		[ 'needs_response', '2019-11-10 12:33:37', '3 days left' ],
		[ 'needs_response', '2019-11-06 23:00:59', null ],
		[ 'under_review', '2019-11-08 02:46:00', null ],
	] )(
		'renders the respond-by chip for a %s dispute due %s',
		( status, dueBy, expectedChip ) => {
			const respondByCell = renderRespondByCell( {
				status: status as DisputeStatus,
				due_by: dueBy,
			} );

			if ( expectedChip ) {
				expect(
					within( respondByCell ).getByText( expectedChip )
				).toHaveClass( 'chip-alert' );
			} else {
				expect( respondByCell ).toBeEmptyDOMElement();
			}
		}
	);

	test.each( [
		[ '2019-11-10 13:33:37', '2019-11-10 / 8:33AM' ],
		[ '2019-11-10 22:00:00', '2019-11-10 / 5:00PM' ],
	] )(
		'renders the respond-by date when the dispute due %s is more than 72 hours away',
		( dueBy, expectedDate ) => {
			const respondByCell = renderRespondByCell( { due_by: dueBy } );

			expect( respondByCell ).toHaveTextContent( expectedDate );
		}
	);

	test( 'renders columns hidden as per user preferences', () => {
		mockUseDisputesSummary.mockReturnValue( {
			isLoading: false,
			disputesSummary: {
				count: 25,
			},
		} );

		mockUseUserPreferences.mockReturnValue( {
			wc_payments_disputes_hidden_columns: [ 'customerEmail' ],
		} as any );

		const { getByRole, queryByRole } = render( <DisputesList /> );

		// Email column should not be visible, as it is hidden in user preferences.
		expect(
			queryByRole( 'columnheader', {
				name: /Email/i,
			} )
		).not.toBeInTheDocument();

		// Country column should be visible, as it is not hidden in user preferences.
		expect(
			getByRole( 'columnheader', {
				name: /Country/i,
			} )
		).toBeInTheDocument();
	} );

	describe( 'Order ID column', () => {
		const mockHiddenColumns = ( hiddenColumns: string | string[] ) => {
			mockUseUserPreferences.mockReturnValue( {
				updateUserPreferences: jest.fn(),
				isRequesting: false,
				wc_payments_disputes_hidden_columns: hiddenColumns,
			} as any );
		};

		const getOrderIdCell = ( rowIndex: number ) => {
			const header = screen.getByRole< HTMLTableCellElement >(
				'columnheader',
				{ name: /^Order ID$/ }
			);
			const rows = screen.getAllByRole< HTMLTableRowElement >( 'row' );
			return rows[ rowIndex ].cells[ header.cellIndex ];
		};

		test( 'hides the Order ID column by default', () => {
			mockHiddenColumns( '' );

			render( <DisputesList /> );

			expect(
				screen.queryByRole( 'columnheader', { name: /Order ID/i } )
			).not.toBeInTheDocument();
		} );

		test( 'shows the order ID when the Order ID column is turned on', () => {
			mockHiddenColumns( [] );

			render( <DisputesList /> );

			const orderIdCell = getOrderIdCell( 1 );
			expect(
				within( orderIdCell ).getByRole( 'link', { name: '101' } )
			).toHaveAttribute( 'href', 'http://test.local/order/1' );
			expect(
				within( screen.getAllByRole( 'row' )[ 1 ] ).getByRole( 'link', {
					name: '1',
				} )
			).toBeInTheDocument();
		} );

		test( 'shows the Order ID column for merchants with saved preferences', () => {
			mockHiddenColumns( [ 'customerEmail' ] );

			render( <DisputesList /> );

			expect(
				screen.getByRole( 'columnheader', { name: /Order ID/i } )
			).toBeInTheDocument();
		} );

		test.each( [
			[ 'the exported order ID', 945, /^945$/ ],
			[ 'a dash', null, /^–$/ ],
		] )(
			'shows %s in the Order ID column when the order is not found on the store',
			( description, exportedOrderId, expectedText ) => {
				mockHiddenColumns( [] );
				mockUseDisputes.mockReturnValue( {
					isLoading: false,
					disputes: [
						{
							...mockDisputes[ 1 ],
							order_number: exportedOrderId as number,
						},
					],
				} );

				render( <DisputesList /> );

				const orderIdCell = getOrderIdCell( 1 );
				expect( orderIdCell ).toHaveTextContent( expectedText );
				expect(
					within( orderIdCell ).queryByRole( 'link' )
				).not.toBeInTheDocument();
			}
		);
	} );

	describe( 'Download button', () => {
		test( 'renders when there are one or more disputes', () => {
			const { getByRole } = render( <DisputesList /> );
			expect( getByRole( 'button', { name: 'Export' } ) ).toBeEnabled();
		} );

		test( 'does not render when there are no disputes', () => {
			mockUseDisputes.mockReturnValue( {
				disputes: [],
				isLoading: false,
			} );
			mockUseDisputesSummary.mockReturnValue( {
				disputesSummary: { count: 0 },
				isLoading: false,
			} );

			const { queryByRole } = render( <DisputesList /> );
			const button = queryByRole( 'button', { name: 'Export' } );

			expect( button ).toBeNull();
		} );
	} );

	describe( 'CSV download', () => {
		test( 'should fetch export after confirmation when download button is selected for unfiltered exports larger than 1000.', async () => {
			const confirm = jest.fn( () => true );
			const restoreConfirm = overrideWindowMethod( 'confirm', confirm );
			const user = setupUserWithFakeTimers();
			mockUseDisputesSummary.mockReturnValue( {
				disputesSummary: {
					count: 1100,
				},
				isLoading: false,
			} );
			mockApiFetch
				.mockResolvedValueOnce( { export_id: 'disputes-export' } )
				.mockResolvedValue( { status: 'pending' } );

			try {
				const { getByRole, getByText, unmount } = render(
					<DisputesList />
				);
				expect( getByText( 'Page 1 of 44' ) ).toBeInTheDocument();
				expect(
					getByRole( 'button', { name: 'Next Page' } )
				).toBeEnabled();

				await user.click( getByRole( 'button', { name: 'Export' } ) );

				expect( confirm ).toHaveBeenCalledTimes( 1 );
				expect( confirm ).toHaveBeenCalledWith(
					"You are about to export 1100 disputes. If you'd like to reduce the size of your export, you can use one or more filters. Would you like to continue?"
				);
				expect( mockApiFetch.mock.calls ).toStrictEqual( [
					[
						{
							method: 'POST',
							path: '/wc/v3/payments/disputes/download?user_email=mock%40example.com&locale=en_US',
						},
					],
				] );

				await act( () => jest.advanceTimersByTimeAsync( 1000 ) );
				expect( mockApiFetch ).toHaveBeenNthCalledWith( 2, {
					method: 'GET',
					path: '/wc/v3/payments/disputes/download/disputes-export',
				} );

				unmount();
				await act( () => jest.advanceTimersByTimeAsync( 1000 ) );
				expect( mockApiFetch ).toHaveBeenCalledTimes( 2 );
			} finally {
				await cleanupUserWithFakeTimers( restoreConfirm );
			}
		} );
	} );
} );
