/**
 * External dependencies
 */
import React from 'react';
import { ButtonLink, Link, Stack } from '@wordpress/ui';

/**
 * Internal dependencies
 */
import {
	useAmazonPayEnabledSettings,
	usePaymentRequestEnabledSettings,
} from 'wcpay/data/settings';
import methodsConfiguration from 'wcpay/payment-methods-map';
import { WooSquareIcon } from 'wcpay/payment-methods-icons';
import usePaymentMethodAvailability from 'wcpay/settings/payment-methods-list/use-payment-method-availability';
import {
	ExternalLinkRenderer,
	getAmazonPayCopy,
	getAppleGooglePayCopy,
	getLinkCopy,
	getLinkWooPayConflictMessage,
	getWooPayCopy,
	getWooPayIncompatibilityMessage,
	useLinkExpressCheckout,
	useWooPayExpressCheckout,
} from 'wcpay/settings/express-checkout/express-checkout-data';
import {
	PaymentMethodRow,
	StatusNotice,
	useDuplicatePaymentMethodNotice,
} from './payment-method-row';

const renderWpdsExternalLink: ExternalLinkRenderer = ( href ) => (
	<Link href={ href } openInNewTab />
);

export const WooPayRow = () => {
	const {
		isWooPayEnabled,
		updateIsWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		isCheckboxDisabled,
		showIncompatibilityNotice,
	} = useWooPayExpressCheckout();

	if ( ! wcpaySettings?.featureFlags?.woopay ) {
		return null;
	}

	const copy = getWooPayCopy( isWooPayEnabled, renderWpdsExternalLink );

	const notices =
		isConflicting || isStripeLinkEnabled || showIncompatibilityNotice ? (
			<Stack direction="column" gap="sm">
				{ isConflicting && (
					<StatusNotice>
						{ getLinkWooPayConflictMessage() }
					</StatusNotice>
				) }
				{ isStripeLinkEnabled && ! isConflicting && (
					<StatusNotice>{ copy.disableLinkNotice }</StatusNotice>
				) }
				{ showIncompatibilityNotice && (
					<StatusNotice>
						{ getWooPayIncompatibilityMessage(
							renderWpdsExternalLink
						) }
					</StatusNotice>
				) }
			</Stack>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-woopay"
			checked={ isWooPayEnabled }
			disabled={ isCheckboxDisabled }
			onChange={ updateIsWooPayEnabled }
			testId="woopay-toggle"
			items={ [
				{
					label: copy.label,
					description: copy.description,
					icon: WooSquareIcon,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={ notices }
		/>
	);
};

export const AppleGooglePayRow = () => {
	const [ isPaymentRequestEnabled, updateIsPaymentRequestEnabled ] =
		usePaymentRequestEnabledSettings();
	const duplicateNotice = useDuplicatePaymentMethodNotice(
		'apple_pay_google_pay'
	);
	const copy = getAppleGooglePayCopy(
		isPaymentRequestEnabled,
		renderWpdsExternalLink
	);

	return (
		<PaymentMethodRow
			id="express-checkouts-apple-google-pay"
			toggleLabel={ copy.checkboxLabel }
			checked={ isPaymentRequestEnabled }
			onChange={ updateIsPaymentRequestEnabled }
			items={ [
				{
					label: methodsConfiguration.apple_pay.label,
					icon:
						methodsConfiguration.apple_pay.squareIcon ??
						methodsConfiguration.apple_pay.icon,
					description: copy.applePayDescription,
				},
				{
					label: methodsConfiguration.google_pay.label,
					icon:
						methodsConfiguration.google_pay.squareIcon ??
						methodsConfiguration.google_pay.icon,
					description: copy.googlePayDescription,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={ duplicateNotice }
		/>
	);
};

export const LinkRow = () => {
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

	const copy = getLinkCopy( isStripeLinkEnabled, renderWpdsExternalLink );
	const notices =
		isConflicting || isWooPayEnabled ? (
			<StatusNotice>
				{ isConflicting
					? getLinkWooPayConflictMessage()
					: copy.disableWooPayNotice }
			</StatusNotice>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-link"
			checked={ isStripeLinkEnabled }
			disabled={ isCheckboxDisabled }
			onChange={ updateStripeLinkCheckout }
			items={ [
				{
					label: methodsConfiguration.link.label,
					icon:
						methodsConfiguration.link.squareIcon ??
						methodsConfiguration.link.icon,
					description: copy.description,
				},
			] }
			action={
				<ButtonLink
					variant="outline"
					href={ copy.readMoreUrl }
					openInNewTab
				>
					{ copy.readMoreLabel }
				</ButtonLink>
			}
			notices={ notices }
		/>
	);
};

export const AmazonPayRow = () => {
	const [ isAmazonPayEnabled, updateIsAmazonPayEnabled ] =
		useAmazonPayEnabledSettings();
	const {
		icon: AmazonPayIcon,
		squareIcon: AmazonPaySquareIcon,
		label,
	} = methodsConfiguration.amazon_pay;
	const {
		isActionable,
		notice,
		noticeType = 'warning',
	} = usePaymentMethodAvailability( 'amazon_pay' );
	const copy = getAmazonPayCopy( renderWpdsExternalLink );

	return (
		<PaymentMethodRow
			id="express-checkouts-amazon-pay"
			checked={ isAmazonPayEnabled }
			disabled={ ! isActionable }
			onChange={ updateIsAmazonPayEnabled }
			items={ [
				{
					label,
					icon: AmazonPaySquareIcon ?? AmazonPayIcon,
					description: copy.description,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={
				notice ? (
					<StatusNotice
						intent={ noticeType === 'error' ? 'error' : 'warning' }
					>
						{ notice }
					</StatusNotice>
				) : undefined
			}
		/>
	);
};
