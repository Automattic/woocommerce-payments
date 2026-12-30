/**
 * External dependencies
 */
import React, { useContext, useMemo } from 'react';
import { TextControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard from '../rule-card';
import FraudProtectionRuleToggle from '../rule-toggle';
import FraudProtectionRuleCardNotice from '../rule-card-notice';
import FraudProtectionRuleDescription from '../rule-description';
import FraudPreventionSettingsContext from '../context';
import {
	getOrderItemsThresholdState,
	OrderItemsThresholdValidation,
} from '../utils';
import { getOrderItemsThresholdCopy } from '../rule-data';
import { FraudPreventionOrderItemsThresholdSetting } from '../../interfaces';

export { OrderItemsThresholdValidation };

interface OrderItemsThresholdCustomFormProps {
	setting: string;
}

const OrderItemsThresholdCustomForm: React.FC<
	OrderItemsThresholdCustomFormProps
> = ( { setting } ) => {
	const { protectionSettingsUI, setProtectionSettingsUI, setIsDirty } =
		useContext( FraudPreventionSettingsContext );

	const settingUI = useMemo(
		() =>
			protectionSettingsUI[
				setting
			] as FraudPreventionOrderItemsThresholdSetting,
		[ protectionSettingsUI, setting ]
	);

	const {
		minItemsCount,
		maxItemsCount,
		isItemRangeEmpty,
		isMinGreaterThanMax,
	} = getOrderItemsThresholdState( settingUI );
	const copy = getOrderItemsThresholdCopy();

	const handleInputChange = ( name: string ) => ( val: string ) => {
		setProtectionSettingsUI( ( settings ) => ( {
			...settings,
			[ setting ]: {
				...settings[ setting ],
				[ name ]: val ? parseInt( val + '', 10 ) : val,
			},
		} ) );
		setIsDirty( true );
	};

	const rangeNoticeId = 'fraud-protection-order-items-range-notice';

	return (
		<div className="fraud-protection-rule-toggle-children-container">
			<strong>{ copy.limitsLabel }</strong>
			<div className="fraud-protection-rule-toggle-children-horizontal-form">
				<div className="fraud-protection-rule-toggle-children-vertical-form">
					<TextControl
						label={ copy.minLabel }
						id="fraud-protection-order-items-minimum"
						placeholder="0"
						value={ minItemsCount }
						type="number"
						onChange={ handleInputChange( 'min_items' ) }
						onKeyDown={ ( e ) =>
							/^[+-.,e]$/m.test( e.key ) && e.preventDefault()
						}
						help={ copy.blankHelp }
						{ ...( isItemRangeEmpty
							? {
									'aria-describedby': `fraud-protection-order-items-minimum__help ${ rangeNoticeId }`,
								}
							: {} ) }
						min="1"
						step="1"
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</div>
				<div className="fraud-protection-rule-toggle-children-vertical-form">
					<TextControl
						label={ copy.maxLabel }
						id="fraud-protection-order-items-maximum"
						placeholder="0"
						type="number"
						value={ maxItemsCount }
						onChange={ handleInputChange( 'max_items' ) }
						onKeyDown={ ( e ) =>
							/^[+-.,e]$/m.test( e.key ) && e.preventDefault()
						}
						help={ copy.blankHelp }
						{ ...( isItemRangeEmpty
							? {
									'aria-describedby': `fraud-protection-order-items-maximum__help ${ rangeNoticeId }`,
								}
							: {} ) }
						min="1"
						step="1"
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</div>
			</div>
			{ isItemRangeEmpty && (
				<div
					id={ rangeNoticeId }
					className="fraud-protection-rule-toggle-children-notice"
				>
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

const OrderItemsThresholdRuleCard: React.FC = () => {
	const copy = getOrderItemsThresholdCopy();

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			<FraudProtectionRuleToggle
				setting="order_items_threshold"
				label={ copy.toggleLabel }
				description={ copy.description }
			>
				<OrderItemsThresholdCustomForm setting="order_items_threshold" />
			</FraudProtectionRuleToggle>

			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
		</FraudProtectionRuleCard>
	);
};

export default OrderItemsThresholdRuleCard;
