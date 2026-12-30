/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import FraudProtectionRuleCard from '../rule-card';
import FraudProtectionRuleDescription from '../rule-description';
import FraudProtectionRuleToggle from '../rule-toggle';
import { getAddressMismatchCopy } from '../rule-data';

const AddressMismatchRuleCard: React.FC = () => {
	const copy = getAddressMismatchCopy();

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			<FraudProtectionRuleToggle
				setting="address_mismatch"
				label={ copy.toggleLabel }
				description={ copy.description }
			/>

			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
		</FraudProtectionRuleCard>
	);
};

export default AddressMismatchRuleCard;
