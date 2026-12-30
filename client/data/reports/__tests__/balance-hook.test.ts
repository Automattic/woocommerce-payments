/** @format */

/**
 * External dependencies
 */
import { renderHook } from '@testing-library/react';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { useReportsBalanceSummary } from '../hooks';
import { STORE_NAME } from '../store';
import balanceSummaryFixture from '../fixtures/balance-summary';

jest.mock( '@wordpress/data', () => ( {
	useSelect: jest.fn(),
	// The reports store self-registers on import; stub the registration APIs so
	// loading it under this partial mock doesn't blow up.
	createReduxStore: jest.fn( ( name ) => ( { name } ) ),
	register: jest.fn(),
	combineReducers: jest.fn(),
} ) );

const mockUseSelect = useSelect as jest.Mock;
const getReportsBalanceSummary = jest.fn();
const getReportsBalanceSummaryError = jest.fn();
const isResolving = jest.fn();

declare const global: {
	wcpaySettings: {
		accountDefaultCurrency?: string;
	};
};

const period = {
	start: '2024-03-01T00:00:00',
	end: '2024-03-31T23:59:59',
};

const renderBalanceHook = ( currency?: string ) =>
	renderHook( () => useReportsBalanceSummary( period, currency ) );

const renderSkippedBalanceHook = () =>
	renderHook( () => useReportsBalanceSummary( undefined ) );

describe( 'useReportsBalanceSummary', () => {
	let settings: jest.ReplaceProperty< typeof global.wcpaySettings >;

	beforeEach( () => {
		settings = jest.replaceProperty( global, 'wcpaySettings', {
			accountDefaultCurrency: 'USD',
		} );
		mockUseSelect.mockImplementation( ( mapSelect ) =>
			mapSelect( ( store: { name: string } ) =>
				store.name === STORE_NAME
					? {
							getReportsBalanceSummary,
							getReportsBalanceSummaryError,
							isResolving,
						}
					: {}
			)
		);
	} );

	afterEach( () => {
		settings.restore();
		getReportsBalanceSummary.mockReset();
		getReportsBalanceSummaryError.mockReset();
		isResolving.mockReset();
		mockUseSelect.mockReset();
	} );

	it( 'returns loading state while the Balance summary is resolving', () => {
		getReportsBalanceSummary.mockReturnValue( {} );
		getReportsBalanceSummaryError.mockReturnValue( {} );
		isResolving.mockReturnValue( true );

		const { result } = renderBalanceHook();

		expect( result.current ).toEqual( {
			summary: {},
			error: {},
			isLoading: true,
		} );
	} );

	it( 'returns resolved Balance summary data', () => {
		getReportsBalanceSummary.mockReturnValue( balanceSummaryFixture );
		getReportsBalanceSummaryError.mockReturnValue( {} );
		isResolving.mockReturnValue( false );

		const { result } = renderBalanceHook();

		expect( result.current ).toEqual( {
			summary: balanceSummaryFixture,
			error: {},
			isLoading: false,
		} );
	} );

	it( 'returns Balance summary errors from the store', () => {
		const error = { code: 'rest_failure' };
		getReportsBalanceSummary.mockReturnValue( {} );
		getReportsBalanceSummaryError.mockReturnValue( error );
		isResolving.mockReturnValue( false );

		const { result } = renderBalanceHook();

		expect( result.current ).toEqual( {
			summary: {},
			error,
			isLoading: false,
		} );
	} );

	it( 'uses the caller-supplied currency in the resolver query', () => {
		getReportsBalanceSummary.mockReturnValue( balanceSummaryFixture );
		getReportsBalanceSummaryError.mockReturnValue( {} );
		isResolving.mockReturnValue( false );

		renderBalanceHook( 'EUR' );

		const expectedQuery = {
			dateStart: '2024-03-01T00:00:00',
			dateEnd: '2024-03-31T23:59:59',
			currency: 'eur',
		};
		expect( getReportsBalanceSummary ).toHaveBeenCalledWith(
			expectedQuery
		);
		expect( getReportsBalanceSummaryError ).toHaveBeenCalledWith(
			expectedQuery
		);
		expect( isResolving ).toHaveBeenCalledWith(
			'getReportsBalanceSummary',
			[ expectedQuery ]
		);
	} );

	it( 'falls back to the account default currency when none is supplied', () => {
		getReportsBalanceSummary.mockReturnValue( balanceSummaryFixture );
		getReportsBalanceSummaryError.mockReturnValue( {} );
		isResolving.mockReturnValue( false );

		renderBalanceHook();

		const expectedQuery = {
			dateStart: '2024-03-01T00:00:00',
			dateEnd: '2024-03-31T23:59:59',
			currency: 'usd',
		};
		expect( getReportsBalanceSummary ).toHaveBeenCalledWith(
			expectedQuery
		);
	} );

	it( 'queries with an empty currency when the account default is missing', () => {
		settings.replaceValue( {} );
		getReportsBalanceSummary.mockReturnValue( balanceSummaryFixture );
		getReportsBalanceSummaryError.mockReturnValue( {} );
		isResolving.mockReturnValue( false );

		renderBalanceHook();

		expect( getReportsBalanceSummary ).toHaveBeenCalledWith( {
			dateStart: '2024-03-01T00:00:00',
			dateEnd: '2024-03-31T23:59:59',
			currency: '',
		} );
	} );

	it( 'skips Balance summary resolution when no period is active', () => {
		const { result } = renderSkippedBalanceHook();

		expect( result.current ).toEqual( {
			summary: {},
			error: {},
			isLoading: false,
		} );
		expect( getReportsBalanceSummary ).not.toHaveBeenCalled();
		expect( getReportsBalanceSummaryError ).not.toHaveBeenCalled();
		expect( isResolving ).not.toHaveBeenCalled();
	} );
} );
