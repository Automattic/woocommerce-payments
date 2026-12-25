/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';
import { apiFetch } from '@wordpress/data-controls';

/**
 * Internal dependencies
 */
import { getSettings } from '../resolvers';

jest.mock( '@wordpress/data' );

const request = apiFetch( { path: '/wc/v3/payments/settings' } );

describe( 'getSettings()', () => {
	const createErrorNotice = jest.fn();

	beforeEach( () => {
		dispatch.mockImplementation( ( storeName ) =>
			storeName === 'core/notices' ? { createErrorNotice } : {}
		);
	} );

	afterEach( () => {
		dispatch.mockReset();
		createErrorNotice.mockReset();
	} );

	test( 'makes the settings GET request and completes without an error notice', () => {
		const generator = getSettings();

		expect( generator.next() ).toStrictEqual( {
			done: false,
			value: request,
		} );
		generator.next( { is_wcpay_enabled: true } );

		expect( generator.next().done ).toBe( true );
		expect( createErrorNotice ).not.toHaveBeenCalled();
	} );

	test( 'stores the settings returned by the GET request', () => {
		const generator = getSettings();

		expect( generator.next().value ).toStrictEqual( request );
		expect(
			generator.next( {
				enabled_payment_method_ids: [ 'card' ],
				is_wcpay_enabled: true,
			} )
		).toStrictEqual( {
			done: false,
			value: {
				type: 'SET_SETTINGS',
				data: {
					enabled_payment_method_ids: [ 'card' ],
					is_wcpay_enabled: true,
				},
			},
		} );
		expect( generator.next().done ).toBe( true );
	} );

	test( 'reports a rejected GET request without updating settings', () => {
		const generator = getSettings();
		const error = {
			code: 'rest_forbidden',
			message: 'Settings unavailable',
			data: { status: 403 },
		};

		expect( generator.next().value ).toStrictEqual( request );
		expect( generator.throw( error ) ).toStrictEqual( {
			done: false,
			value: undefined,
		} );
		expect( generator.next().done ).toBe( true );
		expect( createErrorNotice.mock.calls ).toStrictEqual( [
			[ 'Error retrieving settings.' ],
		] );
	} );
} );
