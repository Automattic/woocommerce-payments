/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import { Button } from '@wordpress/components';
import InlineNotice from 'wcpay/components/inline-notice';
import { LinkWooPayConflictNotice } from '../settings-warnings/incompatibility-notice';
import methodsConfiguration from 'wcpay/payment-methods-map';
import PaymentMethodItem from 'wcpay/components/payment-method-item';
import {
	getLinkCopy,
	renderClassicExternalLink,
	useLinkExpressCheckout,
} from './express-checkout-data';

const LinkExpressCheckoutItem = (): React.ReactElement | null => {
	const {
		displayLinkPaymentMethod,
		isWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		isCheckboxDisabled,
		updateStripeLinkCheckout,
	} = useLinkExpressCheckout();

	if ( ! displayLinkPaymentMethod ) {
		return null;
	}

	const { icon: LinkIcon } = methodsConfiguration.link;
	const copy = getLinkCopy( isStripeLinkEnabled, renderClassicExternalLink );

	return (
		<PaymentMethodItem
			className="express-checkout"
			id="express-checkouts-link"
		>
			<PaymentMethodItem.Checkbox
				label={ methodsConfiguration.link.label }
				disabled={ isCheckboxDisabled }
				checked={ isStripeLinkEnabled }
				onChange={ updateStripeLinkCheckout }
			/>
			<PaymentMethodItem.Body>
				<div>
					<PaymentMethodItem.Subgroup
						Icon={ LinkIcon }
						label={ methodsConfiguration.link.label }
					>
						{ copy.description }
					</PaymentMethodItem.Subgroup>
				</div>
				<PaymentMethodItem.Action>
					<Button
						target="_blank"
						rel="noreferrer"
						href={ copy.readMoreUrl }
						isSecondary
					>
						{ copy.readMoreLabel }
					</Button>
				</PaymentMethodItem.Action>
			</PaymentMethodItem.Body>
			{ isConflicting && <LinkWooPayConflictNotice /> }
			{ isWooPayEnabled && ! isConflicting && (
				<InlineNotice status="warning" isDismissible={ false }>
					{ copy.disableWooPayNotice }
				</InlineNotice>
			) }
		</PaymentMethodItem>
	);
};

export default LinkExpressCheckoutItem;
