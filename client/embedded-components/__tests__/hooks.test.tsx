/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import { createKycAccountSession } from '../hooks';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;

describe( 'embedded component hooks', () => {
	let originalUrl: string;
	let originalState: unknown;

	beforeEach( () => {
		originalUrl = window.location.href;
		originalState = window.history.state;
		mockApiFetch.mockResolvedValue( {
			clientSecret: 'test-secret',
			publishableKey: 'test-key',
			locale: 'en_US',
		} );
	} );

	afterEach( () => {
		window.history.replaceState( originalState, '', originalUrl );
		mockApiFetch.mockReset();
	} );

	it.each( [
		{ mode: 'live', query: '' },
		{ mode: 'test', query: '&test_drive=true' },
	] )(
		'requests a $mode KYC session and omits unset company structure',
		async ( { mode, query } ) => {
			window.history.replaceState(
				{},
				'',
				`/?capabilities=card_payments,transfers${ query }`
			);
			await createKycAccountSession( {
				country: 'JP',
				business_type: 'company',
				'company.structure': undefined,
				mcc: 'software_services',
			} );

			expect( mockApiFetch.mock.calls ).toStrictEqual( [
				[
					{
						path: '/wc/v3/payments/onboarding/kyc/session',
						method: 'POST',
						data: {
							self_assessment: {
								country: 'JP',
								business_type: 'company',
								mcc: 'software_services',
							},
							capabilities: 'card_payments,transfers',
							mode,
						},
					},
				],
			] );
		}
	);
} );
