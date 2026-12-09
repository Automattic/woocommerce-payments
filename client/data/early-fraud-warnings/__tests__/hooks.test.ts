/** @format */

/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { renderHook, waitFor } from '@testing-library/react';
import { createElement, PropsWithChildren } from 'react';

/**
 * Internal dependencies
 */
import { useActiveEarlyFraudWarnings } from '../hooks';
import { store } from '../store';
import { ActiveEarlyFraudWarning } from '../types';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockApiFetch = jest.mocked( apiFetch );

describe( 'Early fraud warning data hooks', () => {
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

	const renderWarnings = () =>
		renderHook( useActiveEarlyFraudWarnings, {
			wrapper: ( { children }: PropsWithChildren ) =>
				createElement( RegistryProvider, {
					value: registry,
					children,
				} ),
		} );

	it( 'returns the stored warnings once the resolver has settled', async () => {
		const warnings: ActiveEarlyFraudWarning[] = [
			{ order_id: 12, charge_id: 'ch_efw_1', created: 1719800000 },
		];
		mockApiFetch.mockResolvedValueOnce( warnings );

		const { result } = renderWarnings();

		await waitFor( () => expect( result.current.hasLoaded ).toBe( true ) );
		expect( result.current.activeEarlyFraudWarnings ).toBe( warnings );
		expect( result.current.activeEarlyFraudWarningsError ).toBeUndefined();
		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[ { path: '/wc/v3/payments/early_fraud_warnings/active' } ],
		] );
	} );

	it( 'reuses one empty array while the warnings are unresolved', async () => {
		let respond!: ( value: ActiveEarlyFraudWarning[] ) => void;
		const response = new Promise< ActiveEarlyFraudWarning[] >(
			( resolve ) => {
				respond = resolve;
			}
		);
		mockApiFetch.mockReturnValueOnce( response );
		const first = renderWarnings();
		const second = renderWarnings();

		try {
			expect(
				first.result.current.activeEarlyFraudWarnings
			).toStrictEqual( [] );
			expect( first.result.current.activeEarlyFraudWarnings ).toBe(
				second.result.current.activeEarlyFraudWarnings
			);
			expect( first.result.current.hasLoaded ).toBe( false );
			expect( second.result.current.hasLoaded ).toBe( false );
			expect(
				first.result.current.activeEarlyFraudWarningsError
			).toBeUndefined();
		} finally {
			respond( [] );
			await waitFor( () =>
				expect( first.result.current.hasLoaded ).toBe( true )
			);
		}
	} );

	it( 'passes the resolver error through', async () => {
		const error = {
			code: 'rest_failure',
			message: 'Warnings unavailable',
			data: { status: 503 },
		};
		mockApiFetch.mockRejectedValueOnce( error );

		const { result } = renderWarnings();

		await waitFor( () => expect( result.current.hasLoaded ).toBe( true ) );
		expect( result.current.activeEarlyFraudWarningsError ).toBe( error );
		expect( result.current.activeEarlyFraudWarnings ).toStrictEqual( [] );
	} );
} );
