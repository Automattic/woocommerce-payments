/**
 * Internal dependencies
 */
import { updateIsExpressCheckoutInPaymentMethodsEnabled } from '../actions';
import { SETTINGS_STORE_NAME } from '../../store-names';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';

const savedResponse = {
	data: {
		payment_method_statuses: {
			card_payments: { status: 'active', requirements: [] },
		},
	},
};

describe( 'Settings actions tests', () => {
	describe( 'saveSettings()', () => {
		let actions;
		let selectors;
		let mockApiFetch;
		let createSuccessNotice;
		let createErrorNotice;

		beforeEach( async () => {
			const request = jest.fn().mockResolvedValue( savedResponse );
			const recordSuccessNotice = jest.fn();
			const recordErrorNotice = jest.fn();
			mockApiFetch = request;
			createSuccessNotice = recordSuccessNotice;
			createErrorNotice = recordErrorNotice;
			// saveSettings uses the default registry for settings and notices.
			// Give each case its own registry and the two WP admin notice actions.
			jest.isolateModules( () => {
				// This middleware belongs to the API module instance inside the case.
				const { default: apiFetch } = jest.requireActual(
					'@wordpress/api-fetch'
				);
				apiFetch.use( ( options ) => request( options ) );
				const { dispatch, registerStore, select } =
					jest.requireActual( '@wordpress/data' );
				jest.requireActual( '../store' );
				registerStore( 'core/notices', {
					reducer: ( state = {} ) => state,
					actions: {
						createSuccessNotice: ( content ) => {
							recordSuccessNotice( content );
							return { type: 'CREATE_SUCCESS_NOTICE' };
						},
						createErrorNotice: ( content ) => {
							recordErrorNotice( content );
							return { type: 'CREATE_ERROR_NOTICE' };
						},
					},
				} );
				actions = dispatch( SETTINGS_STORE_NAME );
				selectors = select( SETTINGS_STORE_NAME );
			} );
			await actions.finishResolution( 'getSettings', [] );
		} );

		afterEach( () => {
			mockApiFetch.mockReset();
			createSuccessNotice.mockReset();
			createErrorNotice.mockReset();
		} );

		const startSave = () => {
			const requestStarted = Promise.withResolvers();
			const response = Promise.withResolvers();
			mockApiFetch.mockImplementationOnce( () => {
				requestStarted.resolve();
				return response.promise;
			} );
			const result = actions.saveSettings();
			return {
				reachedRequest: Promise.race( [
					requestStarted.promise,
					result,
				] ),
				result,
				respond: response.resolve,
			};
		};

		test( 'posts the current settings and persists the server statuses', async () => {
			await actions.updateSettings( {
				enabled_payment_method_ids: [ 'card', 'bancontact' ],
				is_wcpay_enabled: true,
			} );

			await expect( actions.saveSettings() ).resolves.toBe( true );

			expect( mockApiFetch.mock.calls ).toStrictEqual( [
				[
					{
						method: 'post',
						path: '/wc/v3/payments/settings',
						data: {
							enabled_payment_method_ids: [
								'card',
								'bancontact',
							],
							is_wcpay_enabled: true,
						},
					},
				],
			] );
			expect( selectors.getPaymentMethodStatuses() ).toStrictEqual( {
				card_payments: { status: 'active', requirements: [] },
			} );
		} );

		test( 'does not restore incompatible methods after saving manual capture', async () => {
			const supported = [
				PAYMENT_METHOD_IDS.CARD,
				PAYMENT_METHOD_IDS.KLARNA,
			];
			await actions.updateEnabledPaymentMethodIds( [
				...supported,
				PAYMENT_METHOD_IDS.BANCONTACT,
			] );
			await actions.updateIsManualCaptureEnabled( true );
			mockApiFetch.mockResolvedValueOnce( {
				data: {
					...savedResponse.data,
					enabled_payment_method_ids: supported,
				},
			} );

			await expect( actions.saveSettings() ).resolves.toBe( true );

			await actions.updateIsManualCaptureEnabled( false );

			expect( selectors.getEnabledPaymentMethodIds() ).toStrictEqual( [
				'card',
				'klarna',
			] );
		} );

		test( 'marks settings as saving until the request settles', async () => {
			const save = startSave();

			try {
				await save.reachedRequest;
				expect( selectors.isSavingSettings() ).toBe( true );
				expect( selectors.getSavingError() ).toBeNull();
			} finally {
				save.respond( savedResponse );
				await save.result;
			}

			await expect( save.result ).resolves.toBe( true );
			expect( selectors.isSavingSettings() ).toBe( false );
			expect( selectors.getSavingError() ).toBeNull();
		} );

		test( 'restores the saved snapshot after an edit during the request', async () => {
			await actions.updateSettings( {
				enabled_payment_method_ids: [ 'card' ],
				is_wcpay_enabled: true,
			} );
			const save = startSave();

			try {
				await save.reachedRequest;
				expect( mockApiFetch ).toHaveBeenCalledWith( {
					method: 'post',
					path: '/wc/v3/payments/settings',
					data: {
						enabled_payment_method_ids: [ 'card' ],
						is_wcpay_enabled: true,
					},
				} );
				await actions.updateEnabledPaymentMethodIds( [ 'bancontact' ] );
				expect( selectors.getEnabledPaymentMethodIds() ).toStrictEqual(
					[ 'bancontact' ]
				);
			} finally {
				save.respond( savedResponse );
				await save.result;
			}

			expect( selectors.getSettings() ).toStrictEqual( {
				enabled_payment_method_ids: [ 'card' ],
				is_wcpay_enabled: true,
				payment_method_statuses: {
					card_payments: { status: 'active', requirements: [] },
				},
			} );
			expect( selectors.isDirty() ).toBe( false );
		} );

		test( 'displays the success notice after saving', async () => {
			await expect( actions.saveSettings() ).resolves.toBe( true );

			expect( createSuccessNotice.mock.calls ).toStrictEqual( [
				[ 'Settings saved.' ],
			] );
			expect( createErrorNotice ).not.toHaveBeenCalled();
		} );

		test( 'displays an error notice after the save request is rejected', async () => {
			mockApiFetch.mockRejectedValueOnce( {
				code: 'wcpay_settings_save_error',
				message: 'Settings rejected',
				data: { status: 400 },
			} );

			await expect( actions.saveSettings() ).resolves.toBe( false );

			expect( createErrorNotice.mock.calls ).toStrictEqual( [
				[ 'Error saving settings.' ],
			] );
			expect( createSuccessNotice ).not.toHaveBeenCalled();
		} );

		test( 'clears saving and retains the rejection and unsaved edits', async () => {
			const error = {
				code: 'wcpay_settings_save_error',
				message: 'Settings rejected',
				data: { status: 400 },
			};
			await actions.updateEnabledPaymentMethodIds( [ 'card' ] );
			mockApiFetch.mockRejectedValueOnce( error );

			await expect( actions.saveSettings() ).resolves.toBe( false );

			expect( selectors.isSavingSettings() ).toBe( false );
			expect( selectors.getSavingError() ).toBe( error );
			expect( selectors.isDirty() ).toBe( true );
			expect( selectors.getEnabledPaymentMethodIds() ).toStrictEqual( [
				'card',
			] );
			expect( createErrorNotice ).toHaveBeenCalledWith(
				'Error saving settings.'
			);
		} );

		test( 'displays server_error as a second notice only when no inline details are provided', async () => {
			mockApiFetch.mockRejectedValueOnce( {
				server_error: 'Stripe rejected this',
			} );

			await expect( actions.saveSettings() ).resolves.toBe( false );

			expect( createErrorNotice.mock.calls ).toStrictEqual( [
				[ 'Error saving settings.' ],
				[ 'Stripe rejected this' ],
			] );
		} );

		test( 'skips the duplicate server_error notice when inline details are present', async () => {
			mockApiFetch.mockRejectedValueOnce( {
				server_error: 'Stripe rejected this',
				data: {
					details: {
						account_business_support_phone: {
							code: 'wcpay_failed_to_update_stripe_account',
							message: 'Stripe rejected this',
							data: null,
						},
					},
				},
			} );

			await expect( actions.saveSettings() ).resolves.toBe( false );

			expect( createErrorNotice.mock.calls ).toStrictEqual( [
				[ 'Error saving settings.' ],
			] );
		} );
	} );

	describe( 'updateIsExpressCheckoutInPaymentMethodsEnabled()', () => {
		test( 'returns action with correct payload for enabled state', () => {
			const action =
				updateIsExpressCheckoutInPaymentMethodsEnabled( true );

			expect( action ).toEqual( {
				type: 'SET_SETTINGS_VALUES',
				payload: {
					is_express_checkout_in_payment_methods_enabled: true,
				},
			} );
		} );

		test( 'returns action with correct payload for disabled state', () => {
			const action =
				updateIsExpressCheckoutInPaymentMethodsEnabled( false );

			expect( action ).toEqual( {
				type: 'SET_SETTINGS_VALUES',
				payload: {
					is_express_checkout_in_payment_methods_enabled: false,
				},
			} );
		} );
	} );
} );
