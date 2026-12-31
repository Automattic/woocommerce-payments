/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { recordEvent } from 'wcpay/tracks';
import {
	Outcomes,
	ProtectionLevel,
	Rules,
} from '../settings/fraud-protection/advanced-settings/constants';
import {
	getOrderItemsThresholdError,
	getPurchasePriceThresholdError,
	readRuleset,
	syncAvsFailureFlag,
	writeRuleset,
} from '../settings/fraud-protection/advanced-settings/utils';
import {
	FraudProtectionRule,
	ProtectionSettingsUI,
} from '../settings/fraud-protection/interfaces';
import { Settings } from './shared';

export const invalidDraftRuleKey = '__wcpay_invalid_draft__';

export type InvalidDraftRule = {
	key: typeof invalidDraftRuleKey;
	outcome: string;
	check: null;
	uiSettings?: ProtectionSettingsUI;
};

export type RulesetEntry = FraudProtectionRule | InvalidDraftRule;
export type Ruleset = RulesetEntry[] | string;

export const isInvalidDraftRule = (
	rule: RulesetEntry
): rule is InvalidDraftRule => rule.key === invalidDraftRuleKey;

export const getRuleset = ( item: Settings ): Ruleset =>
	item.advanced_fraud_protection_settings as Ruleset;

export const getDeclineOnAVSFailure = (
	savedRecord?: Settings,
	editedData?: Settings
): boolean => {
	if ( typeof savedRecord?.decline_on_avs_failure === 'boolean' ) {
		return savedRecord.decline_on_avs_failure;
	}
	if ( typeof editedData?.decline_on_avs_failure === 'boolean' ) {
		return editedData.decline_on_avs_failure;
	}
	return Boolean(
		wcpaySettings?.accountStatus?.fraudProtection?.declineOnAVSFailure
	);
};

export const serializeRuleset = ( ruleset: Ruleset ): string => {
	if ( ! Array.isArray( ruleset ) ) {
		return JSON.stringify( ruleset );
	}
	return JSON.stringify(
		[ ...ruleset ].sort( ( a, b ) => a.key.localeCompare( b.key ) )
	);
};

/**
 * Reads the rules being edited, which can include a threshold rule without limits yet.
 * The existing reader expects every rule to have a check, as only valid rules are saved.
 */
export const readEditedRuleset = (
	ruleset: Ruleset,
	declineOnAVSFailure?: boolean
): ProtectionSettingsUI => {
	if ( ! Array.isArray( ruleset ) ) {
		return readRuleset( ruleset, declineOnAVSFailure );
	}
	const invalidDraft = ruleset.find( isInvalidDraftRule );
	if ( invalidDraft?.uiSettings ) {
		return invalidDraft.uiSettings;
	}
	const rules = ruleset.filter(
		( rule ): rule is FraudProtectionRule => ! isInvalidDraftRule( rule )
	);
	const settings = readRuleset(
		rules.filter( ( rule ) => rule.check !== null ),
		declineOnAVSFailure
	);
	rules
		.filter( ( rule ) => rule.check === null )
		.forEach( ( rule ) => {
			settings[ rule.key ] = {
				...settings[ rule.key ],
				enabled: true,
				block:
					! wcpaySettings.featureFlags.isFRTReviewFeatureActive ||
					rule.outcome === Outcomes.BLOCK,
			};
		} );
	return settings;
};

export const serializeNormalizedRuleset = (
	ruleset: Ruleset,
	declineOnAVSFailure = false
): string =>
	Array.isArray( ruleset )
		? serializeRuleset(
				writeRuleset(
					readEditedRuleset( ruleset, declineOnAVSFailure )
				)
			)
		: JSON.stringify( ruleset );

/** Validates the live UI draft before `writeRuleset()` converts or truncates values. */
export const validateProtectionSettingsUI = (
	settings: ProtectionSettingsUI
): string | null =>
	getPurchasePriceThresholdError(
		settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ]
	) ??
	getOrderItemsThresholdError( settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ] );

/** Turns the edited rules into settings edits, setting the protection level the way the existing page saves it. */
export const getRulesEdits = ( settings: ProtectionSettingsUI ): Settings => {
	const ruleset = writeRuleset( settings );

	return {
		advanced_fraud_protection_settings: ruleset,
		current_protection_level:
			ruleset.length > 0
				? ProtectionLevel.ADVANCED
				: ProtectionLevel.BASIC,
	};
};

/** The first validation error of the edited rules, using the existing page's validators. */
export const getRulesError = ( item: Settings ): string | null => {
	const ruleset = getRuleset( item );
	if ( ruleset === 'error' ) {
		return __(
			'There was an error retrieving your fraud protection settings.',
			'woocommerce-payments'
		);
	}
	if ( Array.isArray( ruleset ) ) {
		const invalidDraft = ruleset.find( isInvalidDraftRule );
		if ( invalidDraft ) {
			return invalidDraft.outcome;
		}
	}
	return validateProtectionSettingsUI( readEditedRuleset( ruleset ) );
};

/**
 * Syncs the cached AVS failure flag before saving fraud rules so the post-save record reload
 * reads the new flag, and returns a rollback handler in case saving fails.
 * Skips syncing when only Shopper IP source was edited.
 */
export const beforeSaveFraudRules = (
	data: Settings,
	edits: Settings
): ( () => void ) | undefined => {
	if ( ! ( 'advanced_fraud_protection_settings' in edits ) ) {
		return undefined;
	}
	const savedRules = data.advanced_fraud_protection_settings;
	if ( ! Array.isArray( savedRules ) ) {
		return undefined;
	}
	const fraudProtection = wcpaySettings?.accountStatus?.fraudProtection;
	const previousDeclineOnAVSFailure = fraudProtection?.declineOnAVSFailure;
	syncAvsFailureFlag( savedRules as FraudProtectionRule[] );
	return () => {
		if (
			fraudProtection &&
			typeof previousDeclineOnAVSFailure === 'boolean'
		) {
			fraudProtection.declineOnAVSFailure = previousDeclineOnAVSFailure;
		}
	};
};

/** Records the classic fraud protection Tracks events after a save succeeds. */
export const afterSaveFraudRules = (
	data: Settings,
	edits: Settings
): void => {
	if (
		'advanced_fraud_protection_settings' in edits &&
		Array.isArray( data.advanced_fraud_protection_settings )
	) {
		recordEvent( 'wcpay_fraud_protection_advanced_settings_saved', {
			settings: JSON.stringify( data.advanced_fraud_protection_settings ),
		} );
	}
	if ( 'fraud_prevention_proxy_support' in edits ) {
		recordEvent( 'wcpay_fraud_protection_shopper_ip_source_changed', {
			enabled: data.fraud_prevention_proxy_support !== false,
		} );
	}
};
