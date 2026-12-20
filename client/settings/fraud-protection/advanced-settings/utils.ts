/**
 * External dependencies
 */
import type { Dispatch, SetStateAction } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	avsSupportedCountries,
	CheckOperators,
	Checks,
	Outcomes,
	Rules,
} from './constants';
import {
	ProtectionSettingsUI,
	FraudPreventionSetting,
	FraudPreventionSettings,
	FraudProtectionRule,
	FraudProtectionSettingsSingleCheck,
	FraudProtectionSettingsCheck,
	isFraudProtectionSettingsSingleCheck,
	isOrderItemsThresholdSetting,
	isPurchasePriceThresholdSetting,
} from '../interfaces';

export const getSupportedCountriesType = (): string => {
	return wcSettings.admin.preloadSettings.general
		.woocommerce_allowed_countries;
};
export const getSettingCountries = (): string[] => {
	const supportedCountriesType = getSupportedCountriesType();
	switch ( supportedCountriesType ) {
		case 'all':
			return [];
		case 'all_except':
			return wcSettings.admin.preloadSettings.general
				.woocommerce_all_except_countries;
		case 'specific':
			return wcSettings.admin.preloadSettings.general
				.woocommerce_specific_allowed_countries;
		default:
			return [];
	}
};

// Whether the store's selling locations include any country where AVS post
// code checks are commonly supported. The AVS Mismatch filter relies on the
// card issuer returning a post code result, so when none of the store's
// selling locations support AVS the filter effectively does nothing.
export const isSellingToAvsSupportedLocations = (): boolean => {
	const supportedCountriesType = getSupportedCountriesType();
	const settingCountries = getSettingCountries();

	switch ( supportedCountriesType ) {
		case 'all':
			// Selling to every country includes the AVS-supported ones.
			return true;
		case 'specific':
			return avsSupportedCountries.some( ( country ) =>
				settingCountries.includes( country )
			);
		case 'all_except':
			// Useful unless every AVS-supported country is excluded.
			return ! avsSupportedCountries.every( ( country ) =>
				settingCountries.includes( country )
			);
		default:
			return true;
	}
};

const buildFormattedRulePrice = ( price: string ): string => {
	const priceFloat = parseFloat( price );

	if ( isNaN( priceFloat ) ) return '';

	const convertedPrice = parseInt( ( priceFloat * 100 ).toString(), 10 );
	const defaultCurrency = wcpaySettings.storeCurrency || 'usd';

	return [ convertedPrice, defaultCurrency ].join( '|' );
};

const readFormattedRulePrice = ( value: number ) => {
	if ( ! value ) return '';

	const [ amount ] = value.toString().split( '|' );

	return Number( amount ) / 100;
};

const getRuleBase = (
	setting: string,
	block: boolean
): FraudProtectionRule => {
	return {
		key: setting,
		outcome: block ? Outcomes.BLOCK : Outcomes.REVIEW,
		check: null,
	};
};

const buildRuleset = (
	ruleKey: string,
	shouldBlock: boolean,
	ruleConfiguration = {} as FraudPreventionSetting
): FraudProtectionRule => {
	const ruleBase = getRuleBase( ruleKey, shouldBlock );

	switch ( ruleKey ) {
		case Rules.RULE_AVS_VERIFICATION:
			ruleBase.check = {
				key: Checks.CHECK_AVS_MISMATCH,
				operator: CheckOperators.OPERATOR_EQUALS,
				value: true,
			};
			break;
		case Rules.RULE_ADDRESS_MISMATCH:
			ruleBase.check = {
				key: Checks.CHECK_BILLING_SHIPPING_ADDRESS_SAME,
				operator: CheckOperators.OPERATOR_EQUALS,
				value: false,
			};
			break;
		case Rules.RULE_INTERNATIONAL_IP_ADDRESS:
			ruleBase.check = {
				key: Checks.CHECK_IP_COUNTRY,
				operator:
					// Need to use a reversed operator because we'll be matching the failure here.
					// Example; if a country is in a ban list, block, or if a country isn't in a allow list, block.
					getSupportedCountriesType() === 'specific'
						? CheckOperators.OPERATOR_NOT_IN
						: CheckOperators.OPERATOR_IN,
				value: getSettingCountries().join( '|' ).toLowerCase(),
			};
			break;
		case Rules.RULE_IP_ADDRESS_MISMATCH:
			ruleBase.check = {
				key: Checks.CHECK_IP_BILLING_COUNTRY_SAME,
				operator: CheckOperators.OPERATOR_EQUALS,
				value: false,
			};
			break;
		case Rules.RULE_ORDER_ITEMS_THRESHOLD:
			if ( isOrderItemsThresholdSetting( ruleConfiguration ) ) {
				const minItems = ruleConfiguration?.min_items + '';
				const maxItems = ruleConfiguration?.max_items + '';

				if ( parseInt( minItems, 10 ) && parseInt( maxItems, 10 ) ) {
					ruleBase.check = {
						operator: CheckOperators.LIST_OPERATOR_OR,
						checks: [
							{
								key: Checks.CHECK_ITEM_COUNT,
								operator: CheckOperators.OPERATOR_LT,
								value: parseInt( minItems, 10 ) ?? null,
							},
							{
								key: Checks.CHECK_ITEM_COUNT,
								operator: CheckOperators.OPERATOR_GT,
								value: parseInt( maxItems, 10 ) ?? null,
							},
						],
					};
				} else if (
					parseInt( minItems, 10 ) ||
					parseInt( maxItems, 10 )
				) {
					ruleBase.check = parseInt( minItems, 10 )
						? {
								key: Checks.CHECK_ITEM_COUNT,
								operator: CheckOperators.OPERATOR_LT,
								value: parseInt( minItems, 10 ) ?? null,
							}
						: {
								key: Checks.CHECK_ITEM_COUNT,
								operator: CheckOperators.OPERATOR_GT,
								value: parseInt( maxItems, 10 ) ?? null,
							};
				}
			}
			break;
		case Rules.RULE_PURCHASE_PRICE_THRESHOLD:
			if ( isPurchasePriceThresholdSetting( ruleConfiguration ) ) {
				const minAmount = ruleConfiguration?.min_amount + '';
				const maxAmount = ruleConfiguration?.max_amount + '';

				if ( parseFloat( minAmount ) && parseFloat( maxAmount ) ) {
					ruleBase.check = {
						operator: CheckOperators.LIST_OPERATOR_OR,
						checks: [
							{
								key: Checks.CHECK_ORDER_TOTAL,
								operator: CheckOperators.OPERATOR_LT,
								value: buildFormattedRulePrice( minAmount ),
							},
							{
								key: Checks.CHECK_ORDER_TOTAL,
								operator: CheckOperators.OPERATOR_GT,
								value: buildFormattedRulePrice( maxAmount ),
							},
						],
					};
				} else if (
					parseFloat( minAmount ) ||
					parseFloat( maxAmount )
				) {
					ruleBase.check = parseFloat( minAmount )
						? {
								key: Checks.CHECK_ORDER_TOTAL,
								operator: CheckOperators.OPERATOR_LT,
								value: buildFormattedRulePrice( minAmount ),
							}
						: {
								key: Checks.CHECK_ORDER_TOTAL,
								operator: CheckOperators.OPERATOR_GT,
								value: buildFormattedRulePrice( maxAmount ),
							};
				}
			}

			break;
	}

	return ruleBase;
};

const findCheck = (
	current: FraudProtectionSettingsCheck,
	checkKey: string,
	operator: string
): FraudProtectionSettingsCheck | boolean => {
	if (
		isFraudProtectionSettingsSingleCheck( current ) &&
		checkKey === current.key &&
		operator === current.operator
	) {
		return current;
	}

	if (
		! isFraudProtectionSettingsSingleCheck( current ) &&
		current?.checks
	) {
		for ( const i in current.checks ) {
			const check = current.checks[ i ];
			const result = findCheck( check, checkKey, operator );

			if ( result !== false ) {
				return result;
			}
		}
	}

	return false;
};

export const writeRuleset = (
	config: ProtectionSettingsUI
): FraudProtectionRule[] => {
	const rulesetConfig = [];
	for ( const key in config ) {
		if ( config[ key ].enabled ) {
			rulesetConfig.push(
				buildRuleset( key, config[ key ].block, config[ key ] )
			);
		}
	}

	return rulesetConfig.filter( ( rule ) => rule );
};

const getRuleBlockStatus = ( outcome: string ) => {
	const { isFRTReviewFeatureActive } = wcpaySettings.featureFlags;

	if ( ! isFRTReviewFeatureActive ) {
		return true;
	}

	return outcome === Outcomes.BLOCK;
};

export const readRuleset = (
	rulesetConfig: FraudProtectionRule[] | string
): ProtectionSettingsUI => {
	const { isFRTReviewFeatureActive } = wcpaySettings.featureFlags;
	const isAVSChecksEnabled =
		wcpaySettings?.accountStatus?.fraudProtection?.declineOnAVSFailure ||
		false;

	const defaultEnableConfig = {
		enabled: false,
		block: ! isFRTReviewFeatureActive,
	};

	const defaultUIConfig = {
		[ Rules.RULE_AVS_VERIFICATION ]: {
			enabled: isAVSChecksEnabled,
			block: isAVSChecksEnabled,
		},
		[ Rules.RULE_ADDRESS_MISMATCH ]: { ...defaultEnableConfig },
		[ Rules.RULE_INTERNATIONAL_IP_ADDRESS ]: { ...defaultEnableConfig },
		[ Rules.RULE_IP_ADDRESS_MISMATCH ]: { ...defaultEnableConfig },
		[ Rules.RULE_ORDER_ITEMS_THRESHOLD ]: {
			...defaultEnableConfig,
			min_items: null,
			max_items: null,
		},
		[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ]: {
			...defaultEnableConfig,
			min_amount: null,
			max_amount: null,
		},
	};
	const parsedUIConfig = {} as ProtectionSettingsUI;

	if ( typeof rulesetConfig !== 'string' ) {
		for ( const id in rulesetConfig ) {
			const rule = rulesetConfig[ id ];

			switch ( rule.key ) {
				case Rules.RULE_AVS_VERIFICATION:
					parsedUIConfig[ rule.key ] = {
						enabled: true,
						block: getRuleBlockStatus( rule.outcome ),
					};
					break;
				case Rules.RULE_ADDRESS_MISMATCH:
					parsedUIConfig[ rule.key ] = {
						enabled: true,
						block: getRuleBlockStatus( rule.outcome ),
					};
					break;
				case Rules.RULE_INTERNATIONAL_IP_ADDRESS:
					parsedUIConfig[ rule.key ] = {
						enabled: true,
						block: getRuleBlockStatus( rule.outcome ),
					};
					break;
				case Rules.RULE_IP_ADDRESS_MISMATCH:
					parsedUIConfig[ rule.key ] = {
						enabled: true,
						block: getRuleBlockStatus( rule.outcome ),
					};
					break;
				case Rules.RULE_ORDER_ITEMS_THRESHOLD:
					const minItemsCheck = findCheck(
						rule.check,
						Checks.CHECK_ITEM_COUNT,
						CheckOperators.OPERATOR_LT
					) as FraudProtectionSettingsSingleCheck;
					const maxItemsCheck = findCheck(
						rule.check,
						Checks.CHECK_ITEM_COUNT,
						CheckOperators.OPERATOR_GT
					) as FraudProtectionSettingsSingleCheck;
					parsedUIConfig[ rule.key ] = {
						enabled: true,
						block: getRuleBlockStatus( rule.outcome ),
						min_items: minItemsCheck.value ?? '',
						max_items: maxItemsCheck.value ?? '',
					};
					break;
				case Rules.RULE_PURCHASE_PRICE_THRESHOLD:
					const minAmountCheck = findCheck(
						rule.check,
						Checks.CHECK_ORDER_TOTAL,
						CheckOperators.OPERATOR_LT
					) as FraudProtectionSettingsSingleCheck;
					const maxAmountCheck = findCheck(
						rule.check,
						Checks.CHECK_ORDER_TOTAL,
						CheckOperators.OPERATOR_GT
					) as FraudProtectionSettingsSingleCheck;
					parsedUIConfig[ rule.key ] = {
						enabled: true,
						block: getRuleBlockStatus( rule.outcome ),
						min_amount: readFormattedRulePrice(
							minAmountCheck.value
						),
						max_amount: readFormattedRulePrice(
							maxAmountCheck.value
						),
					};
					break;
			}
		}
	}

	return Object.assign( {}, defaultUIConfig, parsedUIConfig );
};

export const getFloatValue = ( value: string ): number => {
	return value === '' || value === '0' ? 0 : parseFloat( value );
};

export const PurchasePriceThresholdValidation = (
	setting: FraudPreventionSettings,
	setValidationError: Dispatch< SetStateAction< string | null > >
): boolean => {
	if ( setting.enabled && isPurchasePriceThresholdSetting( setting ) ) {
		const { min_amount: minAmount, max_amount: maxAmount } = setting;

		const minAmountFloat = getFloatValue( minAmount + '' );
		const maxAmountFloat = getFloatValue( maxAmount + '' );

		if ( ! minAmountFloat && ! maxAmountFloat ) {
			setValidationError(
				__(
					'A price range must be set for the "Purchase Price threshold" filter.',
					'woocommerce-payments'
				)
			);
			return false;
		}

		if ( minAmount && maxAmount && minAmountFloat > maxAmountFloat ) {
			setValidationError(
				__(
					'Maximum purchase price must be greater than the minimum purchase price.',
					'woocommerce-payments'
				)
			);
			return false;
		}
	}
	return true;
};

export const OrderItemsThresholdValidation = (
	setting: FraudPreventionSettings,
	setValidationError: Dispatch< SetStateAction< string | null > >
): boolean => {
	if ( setting.enabled && isOrderItemsThresholdSetting( setting ) ) {
		const { min_items: minItems, max_items: maxItems } = setting;

		if (
			! parseInt( minItems + '', 10 ) &&
			! parseInt( maxItems + '', 10 )
		) {
			setValidationError(
				__(
					'An item range must be set for the "Order Item Threshold" filter.',
					'woocommerce-payments'
				)
			);
			return false;
		}
		if ( parseInt( minItems + '', 10 ) > parseInt( maxItems + '', 10 ) ) {
			setValidationError(
				__(
					'Maximum item count must be greater than the minimum item count on the "Order Item Threshold" rule.',
					'woocommerce-payments'
				)
			);
			return false;
		}
	}
	return true;
};
