/**
 * External dependencies
 */
import React from 'react';
import InlineNotice from '../inline-notice';

/**
 * Internal dependencies
 */
import {
	getDuplicateNoticeMessage,
	PaymentMethodToPluginsMap,
	useDuplicateNotice,
} from 'wcpay/settings/payment-methods-list/payment-method-data';

export type { PaymentMethodToPluginsMap };

interface DuplicateNoticeProps {
	paymentMethod: string;
	gatewaysEnablingPaymentMethod: string[];
	dismissedNotices: PaymentMethodToPluginsMap;
	setDismissedDuplicateNotices: (
		notices: PaymentMethodToPluginsMap
	) => void;
}

function DuplicateNotice( {
	paymentMethod,
	gatewaysEnablingPaymentMethod,
	dismissedNotices,
	setDismissedDuplicateNotices,
}: DuplicateNoticeProps ): JSX.Element | null {
	const { isDismissed, handleDismiss } = useDuplicateNotice(
		paymentMethod,
		gatewaysEnablingPaymentMethod,
		dismissedNotices,
		setDismissedDuplicateNotices
	);

	if ( isDismissed ) {
		return null;
	}

	return (
		<InlineNotice
			status="warning"
			icon={ false }
			isDismissible={ true }
			onRemove={ handleDismiss }
		>
			{ getDuplicateNoticeMessage( ( href ) => (
				// eslint-disable-next-line jsx-a11y/anchor-has-content
				<a href={ href } />
			) ) }
		</InlineNotice>
	);
}

export default DuplicateNotice;
