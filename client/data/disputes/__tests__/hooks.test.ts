/** @format */

/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { act, renderHook, waitFor } from '@testing-library/react';
import { createElement, PropsWithChildren } from 'react';

/**
 * Internal dependencies
 */
import { useDisputes } from '../hooks';
import { store } from '../store';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockApiFetch = jest.mocked( apiFetch );
const query = { filter: 'awaiting_response', per_page: '1' };
const dispute = { dispute_id: 'dp_awaiting', status: 'needs_response' };
const apiResponse = { data: [ dispute ] };

describe( 'Dispute data hooks', () => {
	let registry: ReturnType< typeof createRegistry > & {
		register: ( descriptor: typeof store ) => void;
	};

	beforeEach( () => {
		registry = createRegistry() as typeof registry;
		registry.register( store );
	} );

	afterEach( () => {
		mockApiFetch.mockReset();
	} );

	const renderDisputes = ( shouldLoad?: boolean ) =>
		renderHook( () => useDisputes( query, shouldLoad ), {
			wrapper: ( { children }: PropsWithChildren ) =>
				createElement( RegistryProvider, {
					value: registry,
					children,
				} ),
		} );

	it( 'does not resolve dispute rows when loading is disabled', async () => {
		jest.useFakeTimers();
		mockApiFetch.mockResolvedValueOnce( apiResponse );
		try {
			const { result } = renderDisputes( false );
			await act( () => jest.runOnlyPendingTimersAsync() );

			expect( result.current ).toStrictEqual( {
				disputes: [],
				isLoading: false,
			} );
			expect( mockApiFetch ).not.toHaveBeenCalled();
		} finally {
			jest.clearAllTimers();
			jest.useRealTimers();
		}
	} );

	it.each( [
		{ shouldLoad: undefined, initialLoading: false, mode: 'omitted' },
		{ shouldLoad: true, initialLoading: true, mode: 'explicitly enabled' },
	] )(
		'loads the awaiting-response query when loading is $mode',
		async ( { shouldLoad, initialLoading } ) => {
			let respond!: ( value: typeof apiResponse ) => void;
			const response = new Promise< typeof apiResponse >( ( resolve ) => {
				respond = resolve;
			} );
			mockApiFetch.mockReturnValueOnce( response );
			const { result } = renderDisputes( shouldLoad );
			const initial = result.current;

			try {
				await waitFor( () =>
					expect( mockApiFetch ).toHaveBeenCalledTimes( 1 )
				);
				expect( result.current ).toStrictEqual( {
					disputes: [],
					isLoading: true,
				} );
			} finally {
				respond( apiResponse );
				await waitFor( () =>
					expect( result.current ).toStrictEqual( {
						disputes: [ dispute ],
						isLoading: false,
					} )
				);
			}

			expect( initial ).toStrictEqual( {
				disputes: [],
				isLoading: initialLoading,
			} );
			const url = new URL(
				mockApiFetch.mock.calls[ 0 ][ 0 ].path ?? '',
				'https://store.example.com'
			);
			expect( url.pathname ).toBe( '/wc/v3/payments/disputes' );
			const entries = [ ...url.searchParams.entries() ];
			expect( entries ).toHaveLength( 6 );
			expect( entries ).toEqual(
				expect.arrayContaining( [
					[ 'direction', 'desc' ],
					[ 'page', '1' ],
					[ 'pagesize', '1' ],
					[ 'search[0]', 'needs_response' ],
					[ 'search[1]', 'warning_needs_response' ],
					[ 'sort', 'created' ],
				] )
			);
		}
	);
} );
