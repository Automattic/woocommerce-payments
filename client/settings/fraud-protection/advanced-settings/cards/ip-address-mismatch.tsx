/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard, { renderClassicLink } from '../rule-card';
import FraudProtectionRuleDescription from '../rule-description';
import FraudProtectionRuleToggle from '../rule-toggle';
import { getIpAddressMismatchCopy } from '../rule-data';

const IPAddressMismatchRuleCard: React.FC = () => {
	const copy = getIpAddressMismatchCopy( renderClassicLink );

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			<FraudProtectionRuleToggle
				setting="ip_address_mismatch"
				label={ copy.toggleLabel }
				description={ copy.description }
			/>

			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
		</FraudProtectionRuleCard>
	);
};

export default IPAddressMismatchRuleCard;
