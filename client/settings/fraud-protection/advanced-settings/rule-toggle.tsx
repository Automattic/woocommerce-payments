/**
 * External dependencies
 */
import React, { useContext } from 'react';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import './rule-toggle.scss';
import { ToggleControl, RadioControl } from '@wordpress/components';
import FraudPreventionSettingsContext from './context';
import {
	filterActions,
	getFilterAction,
	getFilterActionOptions,
} from './rule-data';

export { filterActions };

interface FraudProtectionRuleToggleProps {
	setting: string;
	label: string;
	description: React.ReactNode;
}

const FraudProtectionRuleToggle: React.FC<
	React.PropsWithChildren< FraudProtectionRuleToggleProps >
> = ( { setting, label, description, children } ) => {
	const { protectionSettingsUI, setProtectionSettingsUI, setIsDirty } =
		useContext( FraudPreventionSettingsContext );

	const { isFRTReviewFeatureActive } = wcpaySettings.featureFlags;

	const settingUI = protectionSettingsUI?.[ setting ];
	const filterAction = getFilterAction(
		settingUI,
		Boolean( isFRTReviewFeatureActive )
	);

	const handleToggleChange = ( field: string, value: boolean ) => {
		setProtectionSettingsUI( ( settings ) => ( {
			...settings,
			[ setting ]: {
				...settings[ setting ],
				[ field ]: value,
			},
		} ) );
		setIsDirty( true );
	};

	const handleEnableToggleChange = ( value: boolean ) => {
		handleToggleChange( 'enabled', value );
	};

	const handleBlockToggleChange = ( value: string ) => {
		handleToggleChange( 'block', filterActions.BLOCK === value );
	};

	if ( ! protectionSettingsUI ) {
		return null;
	}

	// Render view.
	return (
		<>
			<div className="fraud-protection-rule-toggle">
				<ToggleControl
					label={ label }
					key={ setting }
					checked={ settingUI?.enabled }
					help={ description }
					onChange={ handleEnableToggleChange }
					__nextHasNoMarginBottom
				/>
			</div>

			{ settingUI?.enabled && (
				<>
					{ children }
					{ Boolean( isFRTReviewFeatureActive ) && (
						<div>
							<strong>
								{ __(
									'Filter action',
									'woocommerce-payments'
								) }
							</strong>

							<RadioControl
								options={ getFilterActionOptions() }
								selected={ filterAction }
								onChange={ handleBlockToggleChange }
							/>
						</div>
					) }
				</>
			) }
		</>
	);
};

export default FraudProtectionRuleToggle;
