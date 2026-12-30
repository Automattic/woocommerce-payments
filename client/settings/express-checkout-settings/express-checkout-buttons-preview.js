/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { __ } from '@wordpress/i18n';
import { BaseControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import InlineNotice from 'components/inline-notice';
import { WoopayExpressCheckoutButton } from 'wcpay/checkout/woopay/express-button/woopay-express-checkout-button';
import usePreferredCard from 'wcpay/checkout/woopay/express-button/use-preferred-card';
import {
	usePaymentRequestButtonSize,
	usePaymentRequestButtonTheme,
	usePaymentRequestButtonType,
	usePaymentRequestButtonBorderRadius,
	usePaymentRequestEnabledSettings,
	useWooPayEnabledSettings,
	useAmazonPayEnabledSettings,
} from 'wcpay/data/settings';
import LazyAmazonPayPreview from 'wcpay/express-checkout/block-buttons/components/lazy-amazon-pay-preview';
import StripeButtonsPreview from './stripe-buttons-preview';
import './payment-request-button-preview.scss';

const buttonSizeToPxMap = {
	small: 40,
	medium: 48,
	large: 55,
};

const WooPayButtonPreview = ( {
	size,
	buttonHeight,
	buttonType,
	theme,
	radius,
} ) => {
	const preferredCard = usePreferredCard();

	return (
		<WoopayExpressCheckoutButton
			isPreview={ true }
			buttonSettings={ {
				type: buttonType,
				text: 'Buy',
				theme: theme,
				height: `${ buttonHeight }px`,
				size,
			} }
			buttonAttributes={ {
				height: buttonHeight,
				borderRadius: radius,
			} }
			preferredCard={ preferredCard }
		/>
	);
};

const PreviewRequirementsNotice = () => (
	<InlineNotice icon status="info" isDismissible={ false }>
		{ __(
			'To preview the express checkout buttons, ' +
				'ensure your store uses HTTPS on a publicly available domain, ' +
				"and you're viewing this page in a Safari or Chrome browser. " +
				'Your device must be configured to use Apple Pay or Google Pay.',
			'woocommerce-payments'
		) }
	</InlineNotice>
);

const PreviewButtons = () => {
	const [ buttonType ] = usePaymentRequestButtonType();
	const [ size ] = usePaymentRequestButtonSize();
	const [ theme ] = usePaymentRequestButtonTheme();
	const [ radius ] = usePaymentRequestButtonBorderRadius();
	const [ isWooPayEnabled ] = useWooPayEnabledSettings();
	const [ isPaymentRequestEnabled ] = usePaymentRequestEnabledSettings();
	const [ isAmazonPayEnabled ] = useAmazonPayEnabledSettings();
	const buttonHeight = buttonSizeToPxMap[ size ] || buttonSizeToPxMap.medium;

	if (
		! isWooPayEnabled &&
		! isPaymentRequestEnabled &&
		! isAmazonPayEnabled
	) {
		return (
			<InlineNotice icon status="info" isDismissible={ false }>
				{ __(
					'To preview the express checkout buttons, ' +
						'activate at least one express checkout.',
					'woocommerce-payments'
				) }
			</InlineNotice>
		);
	}

	// Stripe only renders Apple Pay / Google Pay on HTTPS, so Stripe isn't
	// loaded at all on other pages.
	const isHttpsEnabled = window.location.protocol === 'https:';

	return (
		<div className="payment-method-settings__preview" data-theme={ theme }>
			{ isWooPayEnabled && (
				<WooPayButtonPreview
					size={ size }
					buttonHeight={ buttonHeight }
					buttonType={ buttonType }
					theme={ theme }
					radius={ radius }
				/>
			) }
			{ isPaymentRequestEnabled &&
				( isHttpsEnabled ? (
					<StripeButtonsPreview
						buttonType={ buttonType }
						theme={ theme }
						height={ buttonHeight }
						radius={ radius }
					/>
				) : (
					<PreviewRequirementsNotice />
				) ) }
			{ /* Stripe's Express Checkout Element has no way to force-render
			Amazon Pay outside a shopper context, so we draw the same placeholder
			the site editor uses instead. */ }
			{ isAmazonPayEnabled && (
				<LazyAmazonPayPreview
					fallbackHeight={ buttonHeight }
					buttonAttributes={ {
						height: buttonHeight,
						borderRadius: radius,
					} }
				/>
			) }
		</div>
	);
};

/**
 * The "Preview" field shared by the express checkout settings pages: shows
 * every enabled express checkout button with the current button settings.
 */
const ExpressCheckoutButtonsPreview = () => (
	// eslint-disable-next-line @wordpress/no-base-control-with-label-without-id
	<BaseControl
		label={ __( 'Preview', 'woocommerce-payments' ) }
		__next40pxDefaultSize
		__nextHasNoMarginBottom
	>
		<div className="payment-method-settings__option-help-text">
			{ __(
				'See the preview of enabled express payment buttons. ' +
					'The button layout on your store may differ.',
				'woocommerce-payments'
			) }
		</div>
		<PreviewButtons />
	</BaseControl>
);

export default ExpressCheckoutButtonsPreview;
