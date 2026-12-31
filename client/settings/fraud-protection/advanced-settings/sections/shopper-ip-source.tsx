/**
 * External dependencies
 */
import React, { useContext } from 'react';
import { RadioControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard from '../rule-card';
import FraudPreventionSettingsContext from '../context';
import { getShopperIpSourceCopy } from '../rule-data';
import './shopper-ip-source.scss';

const ShopperIPSourceSection: React.FC = () => {
	const {
		proxySupportUI,
		setProxySupportUI,
		proxySupportDisabled,
		setIsDirty,
	} = useContext( FraudPreventionSettingsContext );
	const copy = getShopperIpSourceCopy();

	const handleChange = ( value: string ) => {
		setProxySupportUI( value === 'proxy' );
		setIsDirty( true );
	};

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			{ copy.descriptions.map( ( description, index ) => (
				<p key={ index } className="shopper-ip-source__description">
					{ description }
				</p>
			) ) }
			<fieldset
				className="shopper-ip-source__fieldset"
				disabled={ proxySupportDisabled }
			>
				<RadioControl
					className="shopper-ip-source__radio"
					selected={ proxySupportUI ? 'proxy' : 'strict' }
					options={ copy.options }
					onChange={ handleChange }
				/>
			</fieldset>
		</FraudProtectionRuleCard>
	);
};

export default ShopperIPSourceSection;
