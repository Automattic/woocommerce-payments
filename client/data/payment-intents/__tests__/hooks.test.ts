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
import { usePaymentIntentWithChargeFallback } from '../hooks';
import { store as paymentIntentsStore } from '../store';
import { store as chargesStore } from '../../charges/store';
import { store as timelineStore } from '../../timeline/store';
import { store as warningsStore } from '../../early-fraud-warnings/store';
import { chargeId, paymentIntentId, paymentIntentMock } from '../__fixtures__';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockApiFetch = jest.mocked( apiFetch );

describe( 'usePaymentIntentWithChargeFallback', () => {
	let registry: ReturnType< typeof createRegistry > & {
		register: ( descriptor: typeof paymentIntentsStore ) => void;
	};

	beforeEach( () => {
		registry = createRegistry() as typeof registry;
		[
			chargesStore,
			paymentIntentsStore,
			timelineStore,
			warningsStore,
		].forEach( ( store ) => registry.register( store ) );
		// WP admin supplies this store. The hook test observes the request;
		// the action tests verify the resulting notice.
		registry.registerStore( 'core/notices', {
			reducer: ( state = {} ) => state,
			actions: {
				createSuccessNotice: () => ( {
					type: 'CREATE_SUCCESS_NOTICE',
				} ),
				createErrorNotice: () => ( { type: 'CREATE_ERROR_NOTICE' } ),
			},
		} );
	} );

	afterEach( () => {
		mockApiFetch.mockReset();
	} );

	const renderPayment = ( id: string ) =>
		renderHook( () => usePaymentIntentWithChargeFallback( id ), {
			wrapper: ( { children }: PropsWithChildren ) =>
				createElement( RegistryProvider, {
					value: registry,
					children,
				} ),
		} );

	it( 'uses the charge store when given a charge ID', async () => {
		mockApiFetch.mockResolvedValueOnce( paymentIntentMock.charge );

		const { result } = renderPayment( chargeId );

		await waitFor( () =>
			expect( result.current ).toStrictEqual( {
				data: paymentIntentMock.charge,
				doRefund: expect.any( Function ),
				error: {},
				isLoading: false,
			} )
		);
		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[ { path: '/wc/v3/payments/charges/ch_mock' } ],
		] );
	} );

	it( 'uses the intent store for an intent ID and forwards the refund', async () => {
		mockApiFetch
			.mockResolvedValueOnce( paymentIntentMock )
			.mockResolvedValueOnce( { id: 501, amount: '89.03' } );
		const { result, unmount } = renderPayment( paymentIntentId );

		await waitFor( () =>
			expect( result.current ).toStrictEqual( {
				data: paymentIntentMock,
				doRefund: expect.any( Function ),
				error: {},
				isLoading: false,
			} )
		);

		const { doRefund } = result.current;
		unmount();
		await expect(
			doRefund(
				{ ...paymentIntentMock.charge, amount_refunded: 0 },
				'Item returned'
			)
		).resolves.toBeUndefined();
		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[ { path: '/wc/v3/payments/payment_intents/pi_mock' } ],
			[
				{
					path: '/wc/v3/payments/refund/',
					method: 'post',
					data: {
						charge_id: 'ch_mock',
						order_id: 123,
						amount: 8903,
						reason: 'Item returned',
					},
				},
			],
		] );
	} );

	it( 'returns empty data and stays loading before resolution starts', async () => {
		let resolvePayment!: ( value: typeof paymentIntentMock ) => void;
		const response = new Promise< typeof paymentIntentMock >(
			( resolve ) => {
				resolvePayment = resolve;
			}
		);
		mockApiFetch.mockReturnValueOnce( response );
		const { result } = renderPayment( paymentIntentId );

		try {
			expect( result.current ).toStrictEqual( {
				data: {},
				doRefund: expect.any( Function ),
				error: {},
				isLoading: true,
			} );
		} finally {
			resolvePayment( paymentIntentMock );
			await waitFor( () =>
				expect( result.current.isLoading ).toBe( false )
			);
		}
	} );
} );
