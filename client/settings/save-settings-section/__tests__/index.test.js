/** @format **/

/**
 * External dependencies
 */
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, register, select } from '@wordpress/data';
import { rest } from 'msw';

/**
 * Internal dependencies
 */
import SaveSettingsSection from '..';
import { store } from 'wcpay/data/settings';
import { server } from 'jest-utils/msw-server';

// WordPress normally registers this store for the admin page.
const { store: noticesStore } = require(
	require.resolve( '@wordpress/notices', {
		paths: [ require.resolve( '@wordpress/core-data' ) ],
	} )
);
register( noticesStore );

const saveButton = () => screen.getByRole( 'button', { name: 'Save changes' } );

describe( 'SaveSettingsSection', () => {
	const settings = dispatch( store );
	const ENDPOINT = '/wc/v3/payments/settings';
	const ORIGINAL_PHONE = '+12025550123';
	const INVALID_PHONE = '+1202555';
	const CORRECTED_PHONE = '+12025550124';
	const INITIAL_SETTINGS = {
		account_business_support_phone: ORIGINAL_PHONE,
		is_payment_request_enabled: false,
		is_woopay_enabled: false,
	};
	let incomingNoticeIds;

	const getCaseNotices = () =>
		select( noticesStore )
			.getNotices()
			.filter( ( { id } ) => ! incomingNoticeIds.has( id ) );

	beforeEach( () => {
		incomingNoticeIds = new Set(
			select( noticesStore )
				.getNotices()
				.map( ( { id } ) => id )
		);
		settings.updateSettings( INITIAL_SETTINGS );
		settings.finishResolution( 'getSettings', [] );
	} );

	afterEach( () => {
		cleanup();
		settings.updateSettings( {} );
		settings.updateIsSavingSettings( false, null );
		settings.invalidateResolution( 'getSettings', [] );

		for ( const { id } of getCaseNotices() ) {
			dispatch( noticesStore ).removeNotice( id );
		}
	} );

	it( 'disables the button when loading data', () => {
		settings.updateAccountBusinessSupportPhone( CORRECTED_PHONE );
		settings.startResolution( 'getSettings', [] );

		render( <SaveSettingsSection /> );

		expect( saveButton() ).toBeDisabled();
	} );

	it( 'disables the button by default', () => {
		render( <SaveSettingsSection /> );

		expect( saveButton() ).toBeDisabled();
	} );

	it( 'disables the button when saving data', () => {
		settings.updateAccountBusinessSupportPhone( CORRECTED_PHONE );
		settings.updateIsSavingSettings( true, null );

		render( <SaveSettingsSection /> );

		expect( saveButton() ).toBeDisabled();
	} );

	it( 'focuses the rejected phone field and saves the corrected setting on retry', async () => {
		const submissions = [];
		server.use(
			rest.post( ENDPOINT, async ( request, response, context ) => {
				const body = await request.json();
				submissions.push( body );
				if ( body.account_business_support_phone === INVALID_PHONE ) {
					return response(
						context.status( 400 ),
						context.json( {
							code: 'wcpay_server_error',
							message:
								'Invalid parameter(s): account_business_support_phone',
							data: {
								status: 400,
								params: {
									account_business_support_phone:
										'Invalid phone number.',
								},
								details: {
									account_business_support_phone: {
										code: 'wcpay_failed_to_update_stripe_account',
										message: 'Invalid phone number.',
										data: null,
									},
								},
							},
						} )
					);
				}
				return response(
					context.json( { data: { payment_method_statuses: {} } } )
				);
			} )
		);
		settings.updateAccountBusinessSupportPhone( INVALID_PHONE );

		render(
			<>
				<label htmlFor="account-business-support-phone-input">
					Support phone
				</label>
				<input id="account-business-support-phone-input" type="tel" />
				<SaveSettingsSection />
			</>
		);
		const phoneInput = screen.getByRole( 'textbox', {
			name: 'Support phone',
		} );
		phoneInput.scrollIntoView = jest.fn();

		expect( submissions ).toHaveLength( 0 );
		expect( saveButton() ).toBeEnabled();
		await userEvent.click( saveButton() );

		await waitFor( () => expect( phoneInput ).toHaveFocus() );
		expect( phoneInput.scrollIntoView ).toHaveBeenCalledTimes( 1 );
		expect( phoneInput.scrollIntoView ).toHaveBeenCalledWith( {
			behavior: 'smooth',
			block: 'center',
		} );
		expect( getCaseNotices() ).toEqual( [
			expect.objectContaining( {
				status: 'error',
				content: 'Error saving settings.',
			} ),
		] );
		expect( saveButton() ).toBeEnabled();

		act( () => {
			settings.updateAccountBusinessSupportPhone( CORRECTED_PHONE );
		} );
		await userEvent.click( saveButton() );

		await waitFor( () => {
			expect( getCaseNotices() ).toContainEqual(
				expect.objectContaining( {
					status: 'success',
					content: 'Settings saved.',
				} )
			);
		} );
		await waitFor( () =>
			expect( select( store ).isSavingSettings() ).toBe( false )
		);
		expect( saveButton() ).toBeDisabled();
		expect( submissions ).toStrictEqual( [
			{
				account_business_support_phone: '+1202555',
				is_payment_request_enabled: false,
				is_woopay_enabled: false,
			},
			{
				account_business_support_phone: '+12025550124',
				is_payment_request_enabled: false,
				is_woopay_enabled: false,
			},
		] );
	} );
} );
