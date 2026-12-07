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
import { useCharge, useChargeFromOrder } from '../hooks';
import { store } from '../store';
import { chargeId, chargeMock } from '../../payment-intents/__fixtures__';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockApiFetch = jest.mocked( apiFetch );
const orderId = '123';
const lookups = [
	{
		lookup: 'a charge ID',
		hook: useCharge,
		id: chargeId,
		path: '/wc/v3/payments/charges/ch_mock',
	},
	{
		lookup: 'an order ID',
		hook: useChargeFromOrder,
		id: orderId,
		path: '/wc/v3/payments/charges/order/123',
	},
];

describe( 'Charges data hooks', () => {
	let registry: ReturnType< typeof createRegistry > & {
		register: ( descriptor: typeof store ) => void;
	};

	beforeEach( () => {
		registry = createRegistry() as typeof registry;
		registry.register( store );
		// WP admin supplies core/notices. The observable result here is the
		// error published by the charge store after the API rejects.
		registry.registerStore( 'core/notices', {
			reducer: ( state = {} ) => state,
			actions: {
				createErrorNotice: () => ( { type: 'CREATE_ERROR_NOTICE' } ),
			},
		} );
	} );

	afterEach( () => {
		mockApiFetch.mockReset();
	} );

	const renderCharge = ( hook: typeof useCharge, id: string ) =>
		renderHook( () => hook( id ), {
			wrapper: ( { children }: PropsWithChildren ) =>
				createElement( RegistryProvider, {
					value: registry,
					children,
				} ),
		} );

	it.each( lookups )(
		'loads the charge for $lookup',
		async ( { hook, id, path } ) => {
			mockApiFetch.mockResolvedValueOnce( chargeMock );

			const { result } = renderCharge( hook, id );
			const initial = result.current;

			await waitFor( () =>
				expect( result.current ).toStrictEqual( {
					data: chargeMock,
					error: {},
					isLoading: false,
				} )
			);
			expect( initial.isLoading ).toBe( true );
			expect( mockApiFetch.mock.calls ).toStrictEqual( [ [ { path } ] ] );
		}
	);

	it.each( lookups )(
		'returns the lookup error for $lookup',
		async ( { hook, id, path } ) => {
			const error = {
				code: 'charge_missing',
				message: 'Charge not found',
				data: { status: 404 },
			};
			mockApiFetch.mockRejectedValueOnce( error );

			const { result } = renderCharge( hook, id );

			await waitFor( () =>
				expect( result.current ).toStrictEqual( {
					data: {},
					error,
					isLoading: false,
				} )
			);
			expect( mockApiFetch.mock.calls ).toStrictEqual( [ [ { path } ] ] );
		}
	);
} );
