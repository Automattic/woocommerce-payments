/**
 * External dependencies
 */
import React, { useContext } from 'react';

/**
 * Internal dependencies
 */
import FraudPreventionSettingsContext from './context';
import FraudProtectionRuleCardNotice from './rule-card-notice';
import { getAllowedCountriesNoticeData } from './rule-data';

interface AllowedCountriesNoticeProps {
	setting: string;
}

const AllowedCountriesNotice: React.FC< AllowedCountriesNoticeProps > = ( {
	setting,
} ) => {
	const { protectionSettingsUI } = useContext(
		FraudPreventionSettingsContext
	);
	const isBlocking = protectionSettingsUI[ setting ]?.block ?? false;
	const { prefix, countryNames } =
		getAllowedCountriesNoticeData( isBlocking );

	return (
		<FraudProtectionRuleCardNotice type="info">
			{ prefix }
			<strong>{ countryNames }</strong>
		</FraudProtectionRuleCardNotice>
	);
};

export default AllowedCountriesNotice;
