/**
 * External dependencies
 */
import React, { useState } from 'react';
import { render } from '@testing-library/react';

/**
 * Internal dependencies
 */
import FraudPreventionSettingsContext from 'wcpay/settings/fraud-protection/advanced-settings/context';

export function renderRule( card, initialSettings ) {
	function RuleSettings( { children } ) {
		const [ protectionSettingsUI, setProtectionSettingsUI ] =
			useState( initialSettings );
		const [ , setIsDirty ] = useState( false );

		return (
			<FraudPreventionSettingsContext.Provider
				value={ {
					protectionSettingsUI,
					setProtectionSettingsUI,
					setIsDirty,
				} }
			>
				{ children }
			</FraudPreventionSettingsContext.Provider>
		);
	}

	return render( card, { wrapper: RuleSettings } );
}

export function sellingLocations( mode, countryCodes = [] ) {
	return {
		admin: {
			preloadSettings: {
				general: {
					woocommerce_allowed_countries: mode,
					woocommerce_all_except_countries:
						mode === 'all_except' ? countryCodes : [],
					woocommerce_specific_allowed_countries:
						mode === 'specific' ? countryCodes : [],
				},
			},
		},
		countries: {
			CA: 'Canada',
			US: 'United States',
			ST: 'S&atilde;o Tom&eacute; and Pr&iacute;ncipe',
		},
	};
}
