/**
 * External dependencies
 */
import React, { useContext } from 'react';
import { Button } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { usePaymentRequestEnabledSettings } from 'wcpay/data/settings';
import DuplicateNotice from 'wcpay/components/duplicate-notice';
import DuplicatedPaymentMethodsContext from '../settings-manager/duplicated-payment-methods-context';
import methodsConfiguration from '../../payment-methods-map';
import PaymentMethodItem from 'wcpay/components/payment-method-item';
import {
	getAppleGooglePayCopy,
	renderClassicExternalLink,
} from './express-checkout-data';

const AppleGooglePayExpressCheckoutItem = (): React.ReactElement => {
	const id = 'apple_pay_google_pay';

	const [ isPaymentRequestEnabled, updateIsPaymentRequestEnabled ] =
		usePaymentRequestEnabledSettings();

	const {
		duplicates,
		dismissedDuplicateNotices,
		setDismissedDuplicateNotices,
	} = useContext( DuplicatedPaymentMethodsContext );
	const isDuplicate = Object.keys( duplicates ).includes( id );

	const { icon: ApplePayIcon } = methodsConfiguration.apple_pay;
	const { icon: GooglePayIcon } = methodsConfiguration.google_pay;
	const copy = getAppleGooglePayCopy(
		isPaymentRequestEnabled,
		renderClassicExternalLink
	);

	return (
		<PaymentMethodItem
			className="express-checkout"
			id="express-checkouts-apple-google-pay"
		>
			<PaymentMethodItem.Checkbox
				label={ copy.checkboxLabel }
				checked={ isPaymentRequestEnabled }
				onChange={ updateIsPaymentRequestEnabled }
			/>
			<PaymentMethodItem.Body>
				<div>
					<PaymentMethodItem.Subgroup
						Icon={ ApplePayIcon }
						label={ methodsConfiguration.apple_pay.label }
					>
						{ copy.applePayDescription }
					</PaymentMethodItem.Subgroup>
					<PaymentMethodItem.Subgroup
						Icon={ GooglePayIcon }
						label={ methodsConfiguration.google_pay.label }
					>
						{ copy.googlePayDescription }
					</PaymentMethodItem.Subgroup>
				</div>
				<PaymentMethodItem.Action>
					<Button href={ copy.settingsUrl } isSecondary>
						{ copy.customizeLabel }
					</Button>
				</PaymentMethodItem.Action>
			</PaymentMethodItem.Body>
			{ isDuplicate && (
				<DuplicateNotice
					paymentMethod={ id }
					gatewaysEnablingPaymentMethod={ duplicates[ id ] }
					dismissedNotices={ dismissedDuplicateNotices }
					setDismissedDuplicateNotices={
						setDismissedDuplicateNotices
					}
				/>
			) }
		</PaymentMethodItem>
	);
};

export default AppleGooglePayExpressCheckoutItem;
