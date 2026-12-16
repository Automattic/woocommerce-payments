/** @format */

/**
 * External dependencies
 */
import type { APIFetchOptions } from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import {
	PAYMENT_INTENTS_STORE_NAME,
	EARLY_FRAUD_WARNINGS_STORE_NAME,
} from '../../store-names';
import { Charge } from 'wcpay/types/charges';

type DataRegistry = typeof import( '@wordpress/data' );
type Notice = { status: 'success' | 'error'; content: string };

// WP admin supplies core/notices, which isn't installed as a test dependency.
const registerNotices = ( { registerStore }: DataRegistry ) =>
	registerStore( 'core/notices', {
		reducer: (
			state: Notice[] = [],
			action: { type: string; notice?: Notice }
		) =>
			action.type === 'CREATE_NOTICE' && action.notice
				? [ ...state, action.notice ]
				: state,
		selectors: {
			getNotices: ( state: Notice[] ) => state,
		},
		actions: {
			createSuccessNotice: ( content: string ) => ( {
				type: 'CREATE_NOTICE',
				notice: { status: 'success', content },
			} ),
			createErrorNotice: ( content: string ) => ( {
				type: 'CREATE_NOTICE',
				notice: { status: 'error', content },
			} ),
		},
	} );

const charge = {
	id: 'ch_flagged',
	amount: 2500,
	payment_intent: 'pi_1',
	order: { id: 42 },
} as Charge;

describe( 'refundCharge', () => {
	let registry: DataRegistry;
	let mockApiFetch: jest.Mock< Promise< unknown >, [ APIFetchOptions ] >;

	const refundCharge = ( target: Charge, reason: string | null ) =>
		(
			registry.dispatch( PAYMENT_INTENTS_STORE_NAME ) as {
				refundCharge: (
					value: Charge,
					refundReason: string | null
				) => Promise< void >;
			}
		 ).refundCharge( target, reason );

	const getNotices = () =>
		(
			registry.select( 'core/notices' ) as {
				getNotices: () => Notice[];
			}
		 ).getNotices();

	beforeEach( () => {
		const request = jest
			.fn< Promise< unknown >, [ APIFetchOptions ] >()
			.mockResolvedValue( { id: 501, amount: '25.00' } );
		mockApiFetch = request;
		// Isolate the default registry, including resolution metadata and notices.
		// Import only the entry store, as on a fresh payment details page.
		jest.isolateModules( () => {
			// This middleware belongs to the API module instance inside the case.
			const { default: apiFetch } = jest.requireActual(
				'@wordpress/api-fetch'
			) as typeof import( '@wordpress/api-fetch' );
			apiFetch.use( ( options ) => request( options ) );
			registry = jest.requireActual( '@wordpress/data' );
			jest.requireActual( '../store' );
			registerNotices( registry );
		} );
	} );

	afterEach( () => {
		mockApiFetch.mockReset();
	} );

	// Every store refundCharge invalidates has to be registered by its own import graph.
	// Miss one and the dispatch throws past the action's own catch, leaving the refund
	// modal spinning on a refund that already went through.
	it( 'settles after a successful refund', async () => {
		await expect( refundCharge( charge, null ) ).resolves.toBeUndefined();

		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/refund/',
					method: 'post',
					data: {
						charge_id: 'ch_flagged',
						order_id: 42,
						amount: 2500,
						reason: null,
					},
				},
			],
		] );
		expect( getNotices() ).toStrictEqual( [
			{ status: 'success', content: 'Refunded payment #pi_1.' },
		] );
	} );

	it( 'refunds the captured amount of a partially captured charge', async () => {
		mockApiFetch.mockResolvedValueOnce( { id: 502, amount: '10.00' } );

		await refundCharge(
			{
				...charge,
				amount_captured: 1000,
				amount_refunded: 1500,
				captured: true,
			},
			'Item returned'
		);

		expect( mockApiFetch.mock.calls ).toStrictEqual( [
			[
				{
					path: '/wc/v3/payments/refund/',
					method: 'post',
					data: {
						charge_id: 'ch_flagged',
						order_id: 42,
						amount: 1000,
						reason: 'Item returned',
					},
				},
			],
		] );
		expect( getNotices() ).toStrictEqual( [
			{ status: 'success', content: 'Refunded payment #pi_1.' },
		] );
	} );

	it( 'refunds an orderless charge for what is left after an earlier refund', async () => {
		mockApiFetch.mockResolvedValueOnce( {
			id: 're_orderless',
			amount: 700,
			status: 'succeeded',
		} );

		await refundCharge(
			{
				...charge,
				amount_captured: 1000,
				amount_refunded: 1800,
				captured: true,
				order: null,
			},
			null
		);

		// apiFetch serializes data as JSON, which omits undefined properties.
		expect(
			mockApiFetch.mock.calls.map( ( [ { data, ...request } ] ) => ( {
				...request,
				data: JSON.parse( JSON.stringify( data ) ),
			} ) )
		).toStrictEqual( [
			{
				path: '/wc/v3/payments/refund/',
				method: 'post',
				data: {
					charge_id: 'ch_flagged',
					amount: 700,
					reason: null,
				},
			},
		] );
		expect( getNotices() ).toStrictEqual( [
			{ status: 'success', content: 'Refunded payment #pi_1.' },
		] );
	} );

	it( 'settles after a failed refund', async () => {
		mockApiFetch.mockRejectedValue( new Error( 'nope' ) );

		await expect( refundCharge( charge, null ) ).resolves.toBeUndefined();

		expect( getNotices() ).toStrictEqual( [
			{
				status: 'error',
				content:
					'There has been an error refunding the payment #pi_1. nope',
			},
		] );
	} );

	it( 'tells the merchant why the refund failed', async () => {
		mockApiFetch.mockRejectedValue( {
			code: 'wcpay_refund_exceeds_order_remaining',
			message:
				'Order #42 already has $25.00 refunded in WooCommerce, which leaves $0.00 to refund.',
		} );

		await refundCharge( charge, null );

		expect( getNotices() ).toStrictEqual( [
			{
				status: 'error',
				content:
					'There has been an error refunding the payment #pi_1. Order #42 already has $25.00 refunded in WooCommerce, which leaves $0.00 to refund.',
			},
		] );
	} );

	it( 'shows an HTML-escaped reason as plain text', async () => {
		mockApiFetch.mockRejectedValue( {
			code: 'wcpay_refund_payment',
			message: 'This charge can&#039;t be refunded right now.',
		} );

		await refundCharge( charge, null );

		expect( getNotices() ).toStrictEqual( [
			{
				status: 'error',
				content:
					"There has been an error refunding the payment #pi_1. This charge can't be refunded right now.",
			},
		] );
	} );

	it( 'asks to try again later only when the failure has no reason', async () => {
		mockApiFetch.mockRejectedValue( {} );

		await refundCharge( charge, null );

		expect( getNotices() ).toStrictEqual( [
			{
				status: 'error',
				content:
					'There has been an error refunding the payment #pi_1. Please try again later.',
			},
		] );
	} );

	it( 'invalidates the active early fraud warnings so the Overview task stops showing a refunded payment', async () => {
		const warnings = registry.select( EARLY_FRAUD_WARNINGS_STORE_NAME );
		const resolveWarnings = () =>
			registry
				.resolveSelect( EARLY_FRAUD_WARNINGS_STORE_NAME )
				.getActiveEarlyFraudWarnings();
		mockApiFetch.mockResolvedValueOnce( [
			{ order_id: 42, charge_id: 'ch_flagged', created: 1719800000 },
		] );
		await expect( resolveWarnings() ).resolves.toStrictEqual( [
			{ order_id: 42, charge_id: 'ch_flagged', created: 1719800000 },
		] );
		expect(
			warnings.hasFinishedResolution( 'getActiveEarlyFraudWarnings' )
		).toBe( true );

		await refundCharge( charge, null );

		expect(
			warnings.hasFinishedResolution( 'getActiveEarlyFraudWarnings' )
		).toBe( false );
		mockApiFetch.mockResolvedValueOnce( [] );
		await expect( resolveWarnings() ).resolves.toStrictEqual( [] );
		expect(
			mockApiFetch.mock.calls.map( ( [ options ] ) => options.path )
		).toStrictEqual( [
			'/wc/v3/payments/early_fraud_warnings/active',
			'/wc/v3/payments/refund/',
			'/wc/v3/payments/early_fraud_warnings/active',
		] );
	} );
} );
