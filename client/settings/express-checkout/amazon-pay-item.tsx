/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import { Button } from '@wordpress/components';
import methodsConfiguration from '../../payment-methods-map';
import { useAmazonPayEnabledSettings } from 'wcpay/data/settings';
import usePaymentMethodAvailability from 'wcpay/settings/payment-methods-list/use-payment-method-availability';
import InlineNotice from 'wcpay/components/inline-notice';
import PaymentMethodItem from 'wcpay/components/payment-method-item';
import {
	getAmazonPayCopy,
	renderClassicExternalLink,
} from './express-checkout-data';

const AmazonPayExpressCheckoutItem = (): React.ReactElement => {
	const [ isAmazonPayEnabled, updateIsAmazonPayEnabled ] =
		useAmazonPayEnabledSettings();

	const { icon: AmazonPayIcon, label } = methodsConfiguration.amazon_pay;
	const copy = getAmazonPayCopy( renderClassicExternalLink );

	const {
		isActionable,
		notice,
		noticeType = 'warning' as const,
	} = usePaymentMethodAvailability( 'amazon_pay' );

	return (
		<PaymentMethodItem
			className="express-checkout"
			id="express-checkouts-amazon-pay"
		>
			<PaymentMethodItem.Checkbox
				label={ label }
				checked={ isAmazonPayEnabled }
				disabled={ ! isActionable }
				onChange={ updateIsAmazonPayEnabled }
			/>
			<PaymentMethodItem.Body>
				<div>
					<PaymentMethodItem.Subgroup
						Icon={ AmazonPayIcon }
						label={ label }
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
			{ notice && (
				<InlineNotice status={ noticeType } isDismissible={ false }>
					{ notice }
				</InlineNotice>
			) }
		</PaymentMethodItem>
	);
};

export default AmazonPayExpressCheckoutItem;
