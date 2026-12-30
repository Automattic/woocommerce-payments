/**
 * External dependencies
 */
import React, { useState } from 'react';
import { useSelect } from '@wordpress/data';
import { Notice } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import FormBusyState from 'wcpay/components/form-busy-state';
import { recordEvent } from 'wcpay/tracks';
import { getCurrentEntityName, getEntityTuple } from './settings-registry';
import RuleCardInfoNoticesContext from '../settings/fraud-protection/advanced-settings/rule-card-notice-context';
import FraudPreventionSettingsContext from '../settings/fraud-protection/advanced-settings/context';
import ShopperIPSourceSection from '../settings/fraud-protection/advanced-settings/sections/shopper-ip-source';
import AVSMismatchRuleCard from '../settings/fraud-protection/advanced-settings/cards/avs-mismatch';
import CVCVerificationRuleCard from '../settings/fraud-protection/advanced-settings/cards/cvc-verification';
import InternationalIPAddressRuleCard from '../settings/fraud-protection/advanced-settings/cards/international-ip-address';
import IPAddressMismatchRuleCard from '../settings/fraud-protection/advanced-settings/cards/ip-address-mismatch';
import AddressMismatchRuleCard from '../settings/fraud-protection/advanced-settings/cards/address-mismatch';
import PurchasePriceThresholdRuleCard, {
	PurchasePriceThresholdValidation,
} from '../settings/fraud-protection/advanced-settings/cards/purchase-price-threshold';
import OrderItemsThresholdRuleCard, {
	OrderItemsThresholdValidation,
} from '../settings/fraud-protection/advanced-settings/cards/order-items-threshold';
import {
	Outcomes,
	ProtectionLevel,
	Rules,
} from '../settings/fraud-protection/advanced-settings/constants';
import {
	readRuleset,
	syncAvsFailureFlag,
	writeRuleset,
} from '../settings/fraud-protection/advanced-settings/utils';
import {
	FraudProtectionRule,
	ProtectionSettingsUI,
} from '../settings/fraud-protection/interfaces';
import { EditProps, Settings } from './shared';

const invalidDraftRuleKey = '__wcpay_invalid_draft__';

type InvalidDraftRule = {
	key: typeof invalidDraftRuleKey;
	outcome: string;
	check: null;
	uiSettings?: ProtectionSettingsUI;
};

type RulesetEntry = FraudProtectionRule | InvalidDraftRule;
type Ruleset = RulesetEntry[] | string;

const isInvalidDraftRule = ( rule: RulesetEntry ): rule is InvalidDraftRule =>
	rule.key === invalidDraftRuleKey;

const getRuleset = ( item: Settings ) =>
	item.advanced_fraud_protection_settings as Ruleset;

const getDeclineOnAVSFailure = (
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

const serializeRuleset = ( ruleset: Ruleset ): string => {
	if ( ! Array.isArray( ruleset ) ) {
		return JSON.stringify( ruleset );
	}
	return JSON.stringify(
		[ ...ruleset ].sort( ( a, b ) => a.key.localeCompare( b.key ) )
	);
};

const useFraudSubPageRecord = (): {
	savedRecord: Settings | undefined;
	isSaving: boolean;
} =>
	useSelect( ( select ) => {
		const core = select( 'core' ) as
			| {
					getEntityRecord?: (
						...args: string[]
					) => Settings | undefined;
					isSavingEntityRecord?: ( ...args: string[] ) => boolean;
			  }
			| undefined;
		const tuple = getEntityTuple( getCurrentEntityName() );
		return {
			savedRecord: core?.getEntityRecord?.( ...tuple ),
			isSaving: Boolean( core?.isSavingEntityRecord?.( ...tuple ) ),
		};
	}, [] );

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

const serializeNormalizedRuleset = (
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
): string | null => {
	let error: string | null = null;
	const setError = ( message: React.SetStateAction< string | null > ) => {
		error = typeof message === 'function' ? message( error ) : message;
	};
	if (
		! PurchasePriceThresholdValidation(
			settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ],
			setError
		)
	) {
		return error;
	}
	OrderItemsThresholdValidation(
		settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ],
		setError
	);
	return error;
};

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

/** The existing Shopper IP source section, editing `fraud_prevention_proxy_support` independently of the ruleset. */
export const ShopperIPSource = ( { data, onChange }: EditProps ) => {
	const { isSaving } = useFraudSubPageRecord();
	const proxySupportUI = data.fraud_prevention_proxy_support !== false;
	const proxySupportDisabled =
		data.advanced_fraud_protection_settings === 'error' || isSaving;

	return (
		<FraudPreventionSettingsContext.Provider
			value={ {
				protectionSettingsUI: {},
				setProtectionSettingsUI: () => null,
				proxySupportUI,
				setProxySupportUI: ( action ) => {
					if ( isSaving ) {
						return;
					}
					const next =
						typeof action === 'function'
							? action( proxySupportUI )
							: action;
					onChange( { fraud_prevention_proxy_support: next } );
				},
				proxySupportDisabled,
				setIsDirty: () => null,
			} }
		>
			<div className="wcpay-settings-screen__fraud-rules">
				<ShopperIPSourceSection />
			</div>
		</FraudPreventionSettingsContext.Provider>
	);
};

/** The existing rule cards, editing the ruleset in the settings entity. */
export const FraudRules = ( { data, onChange }: EditProps ) => {
	const { savedRecord, isSaving } = useFraudSubPageRecord();
	const ruleset = getRuleset( data );
	const declineOnAVSFailure = getDeclineOnAVSFailure( savedRecord, data );
	const [ fallbackBaseline ] = useState( () => ( {
		ruleset,
		level: data.current_protection_level,
	} ) );
	const baselineRuleset =
		( savedRecord?.advanced_fraud_protection_settings as
			Ruleset | undefined ) ?? fallbackBaseline.ruleset;
	const baselineLevel =
		savedRecord?.current_protection_level ?? fallbackBaseline.level;
	const baselineSerialized = serializeNormalizedRuleset(
		baselineRuleset,
		false
	);

	const [ settings, setSettings ] = useState( () =>
		readEditedRuleset( ruleset, declineOnAVSFailure )
	);
	const [ resetCount, setResetCount ] = useState( 0 );

	// Keeps the edits as typed while our own `onChange` propagates, and resets only when the
	// incoming `ruleset` prop or saved AVS flag changes externally (such as on Discard or Save).
	const [ prevPropRuleset, setPrevPropRuleset ] = useState( ruleset );
	const [ prevDeclineOnAvs, setPrevDeclineOnAvs ] =
		useState( declineOnAVSFailure );
	const [ emittedRuleset, setEmittedRuleset ] = useState( ruleset );
	const hasExternalRulesetChange =
		ruleset !== prevPropRuleset && ruleset !== emittedRuleset;
	const hasExternalAvsChange =
		declineOnAVSFailure !== prevDeclineOnAvs && ruleset === baselineRuleset;
	if ( ruleset !== prevPropRuleset ) {
		setPrevPropRuleset( ruleset );
	}
	if ( declineOnAVSFailure !== prevDeclineOnAvs ) {
		setPrevDeclineOnAvs( declineOnAVSFailure );
	}
	if ( hasExternalRulesetChange || hasExternalAvsChange ) {
		const rulesChangedContent =
			serializeNormalizedRuleset( ruleset, false ) !==
			serializeNormalizedRuleset( emittedRuleset, false );
		setEmittedRuleset( ruleset );
		setSettings( readEditedRuleset( ruleset, declineOnAVSFailure ) );
		if ( hasExternalRulesetChange && rulesChangedContent ) {
			setResetCount( ( count ) => count + 1 );
		}
	}

	if ( ruleset === 'error' ) {
		return (
			<Notice.Root intent="error">
				<Notice.Description>
					{ __(
						'There was an error retrieving your fraud protection settings.' +
							' Please refresh the page to try again.',
						'woocommerce-payments'
					) }
				</Notice.Description>
			</Notice.Root>
		);
	}

	const isAccountLevelAvsOnly =
		declineOnAVSFailure &&
		Array.isArray( baselineRuleset ) &&
		! baselineRuleset.some(
			( rule ) => rule.key === Rules.RULE_AVS_VERIFICATION
		);

	const setProtectionSettingsUI = (
		action: React.SetStateAction< ProtectionSettingsUI >
	) => {
		if ( isSaving ) {
			return;
		}
		const next = typeof action === 'function' ? action( settings ) : action;
		const draftError = validateProtectionSettingsUI( next );
		let edits = getRulesEdits( next );
		const nextRuleset = edits.advanced_fraud_protection_settings as Ruleset;

		// Preserve the saved ruleset reference and protection level when a valid edit returns
		// to the saved rules (e.g. toggling a rule on then off on an empty Advanced or preset store).
		if (
			draftError === null &&
			Array.isArray( baselineRuleset ) &&
			serializeRuleset( nextRuleset ) === baselineSerialized
		) {
			edits = {
				advanced_fraud_protection_settings: baselineRuleset,
				current_protection_level: baselineLevel,
			};
		} else if ( draftError !== null && Array.isArray( nextRuleset ) ) {
			// Embed the pre-conversion error and UI draft in the un-saveable draft so `useFormValidity`'s
			// cloning still sees the invalid state and remounts restore the invalid input values.
			edits = {
				...edits,
				advanced_fraud_protection_settings: [
					...nextRuleset,
					{
						key: invalidDraftRuleKey,
						outcome: draftError,
						check: null,
						uiSettings: next,
					},
				],
			};
		}

		setEmittedRuleset(
			edits.advanced_fraud_protection_settings as Ruleset
		);
		setSettings( next );
		onChange( edits );
	};

	return (
		<FraudPreventionSettingsContext.Provider
			value={ {
				protectionSettingsUI: settings,
				setProtectionSettingsUI,
				proxySupportUI: data.fraud_prevention_proxy_support !== false,
				setProxySupportUI: () => null,
				proxySupportDisabled: false,
				setIsDirty: () => null,
			} }
		>
			<RuleCardInfoNoticesContext.Provider value={ true }>
				<FormBusyState isBusy={ isSaving }>
					<div className="wcpay-settings-screen__fraud-rules">
						{ isAccountLevelAvsOnly && (
							<Notice.Root
								intent="info"
								className="wcpay-settings-screen__account-avs-notice"
							>
								<Notice.Description>
									{ __(
										'AVS Mismatch protection is currently enabled at the account level. Save an Advanced protection rule change to manage it here.',
										'woocommerce-payments'
									) }
								</Notice.Description>
							</Notice.Root>
						) }
						<AVSMismatchRuleCard />
						<InternationalIPAddressRuleCard />
						<IPAddressMismatchRuleCard />
						<AddressMismatchRuleCard />
						<PurchasePriceThresholdRuleCard key={ resetCount } />
						<OrderItemsThresholdRuleCard />
						<CVCVerificationRuleCard />
					</div>
				</FormBusyState>
			</RuleCardInfoNoticesContext.Provider>
		</FraudPreventionSettingsContext.Provider>
	);
};
