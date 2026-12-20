/**
 * External dependencies
 */
import React from 'react';
import { useContext } from '@wordpress/element';

/**
 * Internal dependencies
 */
import { Button } from '@wordpress/components';
import WCPaySettingsContext from '../wcpay-settings-context';
import {
	LinkWooPayConflictNotice,
	WooPayIncompatibilityNotice,
} from '../settings-warnings/incompatibility-notice';
import { WooIcon } from 'wcpay/payment-methods-icons';
import InlineNotice from 'wcpay/components/inline-notice';
import PaymentMethodItem from 'wcpay/components/payment-method-item';
import {
	getWooPayCopy,
	renderClassicExternalLink,
	useWooPayExpressCheckout,
} from './express-checkout-data';

const WooPayExpressCheckoutItem = (): React.ReactElement | null => {
	const {
		isWooPayEnabled,
		updateIsWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		isCheckboxDisabled,
		showIncompatibilityNotice,
	} = useWooPayExpressCheckout();

	const {
		featureFlags: { woopay: isWooPayFeatureFlagEnabled },
	} = useContext( WCPaySettingsContext );

	if ( ! isWooPayFeatureFlagEnabled ) {
		return null;
	}

	const copy = getWooPayCopy( isWooPayEnabled, renderClassicExternalLink );

	return (
		<PaymentMethodItem
			className="express-checkout"
			id="express-checkouts-woopay"
		>
			<PaymentMethodItem.Checkbox
				label={ copy.label }
				checked={ isWooPayEnabled }
				disabled={ isCheckboxDisabled }
				onChange={ updateIsWooPayEnabled }
				data-testid="woopay-toggle"
			/>
			<PaymentMethodItem.Body>
				<div>
					<PaymentMethodItem.Subgroup
						Icon={ WooIcon }
						label={ copy.label }
					>
						{ copy.description }
					</PaymentMethodItem.Subgroup>
				</div>
				<PaymentMethodItem.Action>
					<Button href={ copy.settingsUrl } isSecondary>
						{ copy.customizeLabel }
					</Button>
				</PaymentMethodItem.Action>
			</PaymentMethodItem.Body>
			{ isConflicting && <LinkWooPayConflictNotice /> }
			{ isStripeLinkEnabled && ! isConflicting && (
				<InlineNotice status="warning" isDismissible={ false }>
					{ copy.disableLinkNotice }
				</InlineNotice>
			) }
			{ showIncompatibilityNotice && <WooPayIncompatibilityNotice /> }
		</PaymentMethodItem>
	);
};

export default WooPayExpressCheckoutItem;
