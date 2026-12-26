/** @format */

/**
 * External dependencies
 */
import { dispatch, select } from '@wordpress/data';
import { apiFetch } from '@wordpress/data-controls';
import directApiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import ACTION_TYPES from './action-types';
import { NAMESPACE } from '../constants';
import { SETTINGS_STORE_NAME as STORE_NAME } from '../store-names';

function updateSettingsValues( payload ) {
	return {
		type: ACTION_TYPES.SET_SETTINGS_VALUES,
		payload,
	};
}

export function updateIsSavedCardsEnabled( isEnabled ) {
	return updateSettingsValues( { is_saved_cards_enabled: isEnabled } );
}

export function updateIsCardPresentEligible( isEnabled ) {
	return updateSettingsValues( { is_card_present_eligible: isEnabled } );
}

export function updatePaymentRequestButtonType( type ) {
	return updateSettingsValues( { payment_request_button_type: type } );
}

export function updatePaymentRequestButtonSize( size ) {
	return updateSettingsValues( { payment_request_button_size: size } );
}

export function updatePaymentRequestButtonTheme( theme ) {
	return updateSettingsValues( { payment_request_button_theme: theme } );
}

export function updatePaymentRequestButtonBorderRadius( radius ) {
	return updateSettingsValues( {
		payment_request_button_border_radius: radius,
	} );
}

export function updateSettings( data ) {
	return {
		type: ACTION_TYPES.SET_SETTINGS,
		data,
	};
}

export function updateIsWCPayEnabled( isEnabled ) {
	return updateSettingsValues( { is_wcpay_enabled: isEnabled } );
}

export function updateIsPaymentRequestEnabled( isEnabled ) {
	return updateSettingsValues( { is_payment_request_enabled: isEnabled } );
}

export function updateIsExpressCheckoutInPaymentMethodsEnabled( isEnabled ) {
	return updateSettingsValues( {
		is_express_checkout_in_payment_methods_enabled: isEnabled,
	} );
}

export function updateEnabledPaymentMethodIds( methodIds ) {
	return updateSettingsValues( {
		enabled_payment_method_ids: [ ...methodIds ],
	} );
}

export function updateIsSavingSettings( isSaving, error ) {
	return {
		type: ACTION_TYPES.SET_IS_SAVING_SETTINGS,
		isSaving,
		error,
	};
}

export function updateSelectedPaymentMethod( id ) {
	return {
		type: ACTION_TYPES.SET_SELECTED_PAYMENT_METHOD,
		id,
	};
}

export function updateUnselectedPaymentMethod( id ) {
	return {
		type: ACTION_TYPES.SET_UNSELECTED_PAYMENT_METHOD,
		id,
	};
}

export function updateIsManualCaptureEnabled( isEnabled ) {
	return updateSettingsValues( { is_manual_capture_enabled: isEnabled } );
}

export function updateIsTestModeEnabled( isEnabled ) {
	return updateSettingsValues( { is_test_mode_enabled: isEnabled } );
}

export function updateIsDebugLogEnabled( isEnabled ) {
	return updateSettingsValues( { is_debug_log_enabled: isEnabled } );
}

export function updateIsMultiCurrencyEnabled( isEnabled ) {
	return updateSettingsValues( { is_multi_currency_enabled: isEnabled } );
}

/**
 * Does nothing: the setting no longer exists. It returns an action no reducer handles, so the store, its saved
 * settings and its dirty flag stay as they are.
 *
 * @deprecated 11.5.0 WooPayments no longer includes a subscriptions feature, and the server ignores this setting.
 *
 * @return {Object} An action that changes nothing.
 */
export function updateIsWCPaySubscriptionsEnabled() {
	return { type: 'DEPRECATED_UPDATE_IS_WCPAY_SUBSCRIPTIONS_ENABLED' };
}

export function updateAccountStatementDescriptor( accountStatementDescriptor ) {
	return updateSettingsValues( {
		account_statement_descriptor: accountStatementDescriptor,
	} );
}

export function updateAccountStatementDescriptorKanji(
	accountStatementDescriptorKanji
) {
	return updateSettingsValues( {
		account_statement_descriptor_kanji: accountStatementDescriptorKanji,
	} );
}

export function updateAccountStatementDescriptorKana(
	accountStatementDescriptorKana
) {
	return updateSettingsValues( {
		account_statement_descriptor_kana: accountStatementDescriptorKana,
	} );
}

export function updateAccountBusinessSupportEmail(
	accountBusinessSupportEmail
) {
	return updateSettingsValues( {
		account_business_support_email: accountBusinessSupportEmail,
	} );
}

export function updateAccountBusinessSupportPhone(
	accountBusinessSupportPhone
) {
	return updateSettingsValues( {
		account_business_support_phone: accountBusinessSupportPhone,
	} );
}

export function updateDepositScheduleInterval( depositScheduleInterval ) {
	return updateSettingsValues( {
		deposit_schedule_interval: depositScheduleInterval,
	} );
}
export function updateDepositScheduleWeeklyAnchor(
	depositScheduleWeeklyAnchor
) {
	return updateSettingsValues( {
		deposit_schedule_weekly_anchor: depositScheduleWeeklyAnchor,
	} );
}
export function updateDepositScheduleMonthlyAnchor(
	depositScheduleMonthlyAnchor
) {
	return updateSettingsValues( {
		deposit_schedule_monthly_anchor:
			depositScheduleMonthlyAnchor === ''
				? null
				: parseInt( depositScheduleMonthlyAnchor, 10 ),
	} );
}

export function* saveSettings( keys ) {
	let error = null;
	try {
		const settings = select( STORE_NAME ).getSettings();
		const data =
			Array.isArray( keys ) && keys.length > 0
				? Object.fromEntries(
						keys
							.filter( ( key ) => key in settings )
							.map( ( key ) => [ key, settings[ key ] ] )
					)
				: settings;

		yield updateIsSavingSettings( true, null );

		const response = yield apiFetch( {
			path: `${ NAMESPACE }/settings`,
			method: 'post',
			data,
		} );

		// otherwise mid-save edits linger in the store with `isDirty` falsely false
		yield updateSettings( {
			...settings,
			payment_method_statuses: response.data.payment_method_statuses,
		} );

		yield dispatch( 'core/notices' ).createSuccessNotice(
			__( 'Settings saved.', 'woocommerce-payments' )
		);
	} catch ( e ) {
		error = e;
		yield dispatch( 'core/notices' ).createErrorNotice(
			__( 'Error saving settings.', 'woocommerce-payments' )
		);

		// Surface the error reason as a second notice only when we can't show it
		// inline next to a specific field (i.e. the response has no per-field details).
		const errorDetail = error.server_error || error.message;
		if ( errorDetail && ! error.data?.details ) {
			yield dispatch( 'core/notices' ).createErrorNotice( errorDetail );
		}
	} finally {
		yield updateIsSavingSettings( false, error );
	}

	return error === null;
}

export function updateIsWooPayEnabled( isEnabled ) {
	return updateSettingsValues( { is_woopay_enabled: isEnabled } );
}

export function updateIsWooPayGlobalThemeSupportEnabled( isEnabled ) {
	return updateSettingsValues( {
		is_woopay_global_theme_support_enabled: isEnabled,
	} );
}

export function updateWooPayCustomMessage( message ) {
	return updateSettingsValues( {
		woopay_custom_message: message,
	} );
}

export function updateWooPayStoreLogo( storeLogo ) {
	return updateSettingsValues( {
		woopay_store_logo: storeLogo,
	} );
}

export function updateProtectionLevel( level ) {
	return updateSettingsValues( { current_protection_level: level } );
}

export function updateAdvancedFraudProtectionSettings( settings ) {
	return updateSettingsValues( {
		advanced_fraud_protection_settings: settings,
	} );
}

export function updateFraudPreventionProxySupport( enabled ) {
	return updateSettingsValues( {
		fraud_prevention_proxy_support: enabled,
	} );
}

export function updateIsStripeBillingEnabled( isEnabled ) {
	return updateSettingsValues( { is_stripe_billing_enabled: isEnabled } );
}

export function updateAccountCommunicationsEmail( email ) {
	return updateSettingsValues( { account_communications_email: email } );
}

export function updateExpressCheckoutProductMethods( methods ) {
	return updateSettingsValues( {
		express_checkout_product_methods: [ ...methods ],
	} );
}

export function updateExpressCheckoutCartMethods( methods ) {
	return updateSettingsValues( {
		express_checkout_cart_methods: [ ...methods ],
	} );
}

export function updateExpressCheckoutCheckoutMethods( methods ) {
	return updateSettingsValues( {
		express_checkout_checkout_methods: [ ...methods ],
	} );
}

export function* submitStripeBillingSubscriptionMigration() {
	try {
		yield dispatch( STORE_NAME ).startResolution(
			'scheduleStripeBillingMigration'
		);

		yield apiFetch( {
			path: `${ NAMESPACE }/settings/schedule-stripe-billing-migration`,
			method: 'post',
		} );
	} catch ( e ) {
		yield dispatch( 'core/notices' ).createErrorNotice(
			__(
				'Error starting the Stripe Billing migration.',
				'woocommerce-payments'
			)
		);
	}

	yield dispatch( STORE_NAME ).finishResolution(
		'scheduleStripeBillingMigration'
	);
}

export function saveOption( optionName, value ) {
	return directApiFetch( {
		path: `${ NAMESPACE }/settings/${ optionName }`,
		method: 'post',
		data: { value },
	} ).catch( () => {
		dispatch( 'core/notices' ).createErrorNotice(
			__( 'Error saving option', 'woocommerce-payments' )
		);
	} );
}
