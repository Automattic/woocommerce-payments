/**
 * External dependencies
 */
import React, { useContext, useMemo } from 'react';
import AmountInput from 'wcpay/components/amount-input';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard from '../rule-card';
import FraudProtectionRuleToggle from '../rule-toggle';
import FraudProtectionRuleDescription from '../rule-description';
import FraudProtectionRuleCardNotice from '../rule-card-notice';
import FraudPreventionSettingsContext from '../context';
import {
	getPurchasePriceThresholdState,
	PurchasePriceThresholdValidation,
} from '../utils';
import {
	getFraudRuleCurrencySymbol,
	getPurchasePriceThresholdCopy,
} from '../rule-data';
import { FraudPreventionPurchasePriceThresholdSetting } from '../../interfaces';

export { PurchasePriceThresholdValidation };

interface PurchasePriceThresholdCustomFormProps {
	setting: string;
}

const PurchasePriceThresholdCustomForm: React.FC<
	PurchasePriceThresholdCustomFormProps
> = ( { setting } ) => {
	const { protectionSettingsUI, setProtectionSettingsUI, setIsDirty } =
		useContext( FraudPreventionSettingsContext );

	const settingUI = useMemo(
		() =>
			protectionSettingsUI[
				setting
			] as FraudPreventionPurchasePriceThresholdSetting,
		[ protectionSettingsUI, setting ]
	);

	const { minAmount, maxAmount, areInputsEmpty, isMinGreaterThanMax } =
		getPurchasePriceThresholdState( settingUI );
	const currencySymbol = getFraudRuleCurrencySymbol();
	const copy = getPurchasePriceThresholdCopy();

	const handleAmountInputChange = ( name: string ) => ( val: string ) => {
		setProtectionSettingsUI( ( settings ) => ( {
			...settings,
			[ setting ]: {
				...settings[ setting ],
				[ name ]: val ? parseFloat( val + '' ) : null,
			},
		} ) );
		setIsDirty( true );
	};

	return (
		<div className="fraud-protection-rule-toggle-children-container">
			<strong>{ copy.limitsLabel }</strong>
			<div className="fraud-protection-rule-toggle-children-horizontal-form">
				<div className="fraud-protection-rule-toggle-children-vertical-form">
					<AmountInput
						id="fraud-protection-purchase-price-minimum"
						label={ copy.minLabel }
						prefix={ currencySymbol }
						placeholder="0.00"
						value={ minAmount.toString() }
						onChange={ handleAmountInputChange( 'min_amount' ) }
						help={ copy.blankHelp }
					/>
				</div>
				<div className="fraud-protection-rule-toggle-children-vertical-form">
					<AmountInput
						id="fraud-protection-purchase-price-maximum"
						label={ copy.maxLabel }
						prefix={ currencySymbol }
						placeholder="0.00"
						value={ maxAmount.toString() }
						onChange={ handleAmountInputChange( 'max_amount' ) }
						help={ copy.blankHelp }
					/>
				</div>
			</div>
			{ areInputsEmpty && (
				<div className="fraud-protection-rule-toggle-children-notice">
					<FraudProtectionRuleCardNotice type="warning">
						{ copy.emptyRangeNotice }
					</FraudProtectionRuleCardNotice>
				</div>
			) }
			{ isMinGreaterThanMax ? (
				<div className="fraud-protection-rule-toggle-children-notice">
					<FraudProtectionRuleCardNotice type="error">
						{ copy.minGreaterThanMaxNotice }
					</FraudProtectionRuleCardNotice>
				</div>
			) : null }
		</div>
	);
};

const PurchasePriceThresholdRuleCard: React.FC = () => {
	const copy = getPurchasePriceThresholdCopy();

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			<FraudProtectionRuleToggle
				setting="purchase_price_threshold"
				label={ copy.toggleLabel }
				description={ copy.description }
			>
				<PurchasePriceThresholdCustomForm setting="purchase_price_threshold" />
			</FraudProtectionRuleToggle>

			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
		</FraudProtectionRuleCard>
	);
};

export default PurchasePriceThresholdRuleCard;
