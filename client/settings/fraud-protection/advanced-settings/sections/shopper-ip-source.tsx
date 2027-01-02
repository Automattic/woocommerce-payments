/**
 * External dependencies
 */
import React, { useContext } from 'react';
import { __ } from '@wordpress/i18n';
import { RadioControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard from '../rule-card';
import FraudPreventionSettingsContext from '../context';
import './shopper-ip-source.scss';

const options = [
	{
		label: __(
			'Trust forwarded proxy headers (recommended for sites behind a CDN or reverse proxy)',
			'woocommerce-payments'
		),
		value: 'proxy',
	},
	{
		label: __(
			'Use the direct connection IP only (choose this when your site is not behind a proxy)',
			'woocommerce-payments'
		),
		value: 'strict',
	},
];

const ShopperIPSourceSection: React.FC = () => {
	const {
		proxySupportUI,
		setProxySupportUI,
		proxySupportDisabled,
		setIsDirty,
	} = useContext( FraudPreventionSettingsContext );

	const handleChange = ( value: string ) => {
		setProxySupportUI( value === 'proxy' );
		setIsDirty( true );
	};

	return (
		<FraudProtectionRuleCard
			title={ __( 'Shopper IP source', 'woocommerce-payments' ) }
			id="shopper-ip-source"
		>
			<p className="shopper-ip-source__description">
				{ __(
					'IP-based fraud filters use the shopper\u2019s IP address. If your site sits behind a CDN or reverse proxy, WooPayments reads forwarded headers to find the shopper\u2019s real IP. Otherwise, choose the direct connection IP.',
					'woocommerce-payments'
				) }
			</p>
			<p className="shopper-ip-source__description">
				{ __(
					'If your site uses a CDN or proxy, choosing the direct connection IP may cause multiple shoppers to share the same IP address and legitimate payments to be blocked.',
					'woocommerce-payments'
				) }
			</p>
			<fieldset
				className="shopper-ip-source__fieldset"
				disabled={ proxySupportDisabled }
			>
				<RadioControl
					className="shopper-ip-source__radio"
					selected={ proxySupportUI ? 'proxy' : 'strict' }
					options={ options }
					onChange={ handleChange }
				/>
			</fieldset>
		</FraudProtectionRuleCard>
	);
};

export default ShopperIPSourceSection;
