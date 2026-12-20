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
import { getCvcVerificationCopy } from '../rule-data';

const CVCVerificationRuleCard: React.FC = () => {
	const declineOnCVCFailure =
		wcpaySettings?.accountStatus?.fraudProtection?.declineOnCVCFailure ??
		true;
	const copy = getCvcVerificationCopy(
		declineOnCVCFailure,
		renderClassicLink
	);

	return (
		<FraudProtectionRuleCard title={ copy.title } id={ copy.id }>
			<FraudProtectionRuleCardNotice type="warning">
				{ copy.notice }
			</FraudProtectionRuleCardNotice>
			<FraudProtectionRuleDescription>
				{ copy.howItProtects }
			</FraudProtectionRuleDescription>
		</FraudProtectionRuleCard>
	);
};

export default CVCVerificationRuleCard;
