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
import { getAvsMismatchCopy } from '../rule-data';
import { isSellingToAvsSupportedLocations } from '../utils';

const AVSMismatchRuleCard: React.FC = () => {
	const isSellingToSupportedLocations = isSellingToAvsSupportedLocations();
	const copy = getAvsMismatchCopy( renderClassicLink );

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			{ ! isSellingToSupportedLocations && (
				<FraudProtectionRuleCardNotice type="warning">
					{ copy.unsupportedLocationsNotice }
				</FraudProtectionRuleCardNotice>
			) }
			<FraudProtectionRuleToggle
				setting="avs_verification"
				label={ copy.toggleLabel }
				description={ copy.description }
			/>

			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
		</FraudProtectionRuleCard>
	);
};

export default AVSMismatchRuleCard;
