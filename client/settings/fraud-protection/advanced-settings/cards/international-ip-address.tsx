/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard, { renderClassicLink } from '../rule-card';
import FraudProtectionRuleDescription from '../rule-description';
import FraudProtectionRuleCardNotice from '../rule-card-notice';
import FraudProtectionRuleToggle from '../rule-toggle';
import AllowedCountriesNotice from '../allow-countries-notice';
import { getInternationalIpAddressCopy } from '../rule-data';
import { getSupportedCountriesType } from '../utils';

const InternationalIPAddressRuleCard: React.FC = () => {
	const supportsAllCountries = getSupportedCountriesType() === 'all';
	const copy = getInternationalIpAddressCopy( renderClassicLink );

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			{ supportsAllCountries && (
				<FraudProtectionRuleCardNotice type="warning">
					{ copy.disabledAllCountriesNotice }
				</FraudProtectionRuleCardNotice>
			) }
			{ ! supportsAllCountries && (
				<FraudProtectionRuleToggle
					setting="international_ip_address"
					label={ copy.toggleLabel }
					description={ copy.description }
				/>
			) }
			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
			{ ! supportsAllCountries && (
				<AllowedCountriesNotice setting="international_ip_address" />
			) }
		</FraudProtectionRuleCard>
	);
};

export default InternationalIPAddressRuleCard;
