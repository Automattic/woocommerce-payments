/** @format */

/**
 * External dependencies
 */
import { React, lazy, Suspense, useMemo } from 'react';
import { __ } from '@wordpress/i18n';
import { useStripe } from '@stripe/react-stripe-js';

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
import { ExpressCheckoutPreviewComponent } from 'wcpay/express-checkout/block-buttons/components/express-checkout-preview';

// Loaded on demand, like the site editor does, so merchants without Amazon Pay
// don't download its logo with the settings bundle.
const AmazonPayPreview = lazy(
	() =>
		import(
			/* webpackChunkName: "express-checkout-previews" */ 'wcpay/express-checkout/block-buttons/components/amazon-pay-preview'
		)
);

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

const ButtonPreviewWrapper = ( { theme, children } ) => (
	<>
		<div className="payment-method-settings__preview" data-theme={ theme }>
			{ children }
		</div>
	</>
);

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

const PaymentRequestButtonPreview = () => {
	const stripe = useStripe();
	const [ buttonType ] = usePaymentRequestButtonType();
	const [ size ] = usePaymentRequestButtonSize();
	const [ theme ] = usePaymentRequestButtonTheme();
	const [ radius ] = usePaymentRequestButtonBorderRadius();
	const [ isWooPayEnabled ] = useWooPayEnabledSettings();
	const [ isPaymentRequestEnabled ] = usePaymentRequestEnabledSettings();
	const [ isAmazonPayEnabled ] = useAmazonPayEnabledSettings();
	const buttonHeight = buttonSizeToPxMap[ size ] || buttonSizeToPxMap.medium;
	const amazonPayButtonAttributes = useMemo(
		() => ( { height: buttonHeight, borderRadius: radius } ),
		[ buttonHeight, radius ]
	);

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

	/**
	 * If stripe is loading, then display nothing.
	 * If stripe finished loading but payment request button failed to load (null), display info section.
	 * If stripe finished loading and payment request button loads, display the button.
	 */

	const woopayPreview = isWooPayEnabled ? (
		<WooPayButtonPreview
			size={ size }
			buttonHeight={ buttonHeight }
			buttonType={ buttonType }
			theme={ theme }
			radius={ radius }
		/>
	) : null;

	const isHttpsEnabled = window.location.protocol === 'https:';

	const expressCheckoutButtonPreview = isPaymentRequestEnabled
		? ( isHttpsEnabled && (
				<ExpressCheckoutPreviewComponent
					stripe={ stripe }
					buttonType={ buttonType }
					theme={ theme }
					height={ buttonHeight }
					radius={ radius }
				/>
			) ) || <PreviewRequirementsNotice />
		: null;

	// Stripe's Express Checkout Element has no way to force-render Amazon Pay
	// outside a shopper context, so it never shows here. We draw the same
	// placeholder the site editor uses instead.
	const amazonPayPreview = isAmazonPayEnabled ? (
		<Suspense
			fallback={ <div style={ { minHeight: `${ buttonHeight }px` } } /> }
		>
			<AmazonPayPreview buttonAttributes={ amazonPayButtonAttributes } />
		</Suspense>
	) : null;

	// At least one method is enabled past the early return, so there is always
	// something to show here.
	return (
		<ButtonPreviewWrapper theme={ theme }>
			{ woopayPreview }
			{ expressCheckoutButtonPreview }
			{ amazonPayPreview }
		</ButtonPreviewWrapper>
	);
};

export default PaymentRequestButtonPreview;
