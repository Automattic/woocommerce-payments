/**
 * External dependencies
 */
import React from 'react';
import { ExternalLink } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { getPaymentMethodsSectionCopy } from '../payment-methods-list/payment-method-data';

const ExpressCheckoutDescription = () => {
	const copy = getPaymentMethodsSectionCopy();

	return (
		<>
			<h2>{ copy.expressCheckoutsTitle }</h2>
			<p>{ copy.expressCheckoutsDescription }</p>
			<ExternalLink href={ copy.expressCheckoutsDocsUrl }>
				{ copy.learnMoreLabel }
			</ExternalLink>
		</>
	);
};

export default ExpressCheckoutDescription;
