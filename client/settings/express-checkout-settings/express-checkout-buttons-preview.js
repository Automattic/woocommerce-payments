/** @format */
/**
 * External dependencies
 */
import React, { useMemo } from 'react';
import { __ } from '@wordpress/i18n';
import { Elements } from '@stripe/react-stripe-js';
import { loadStripe } from '@stripe/stripe-js/pure';
import { BaseControl } from '@wordpress/components';

/**
 * Internal dependencies
 */
import PaymentRequestButtonPreview from './payment-request-button-preview';
import { getExpressCheckoutConfig } from 'utils/express-checkout';
import { ensureStripeJsScript } from 'wcpay/utils/stripe-js';

/**
 * The "Preview" field shared by the express checkout settings pages: shows
 * every enabled express checkout button with the current button settings.
 */
const ExpressCheckoutButtonsPreview = () => {
	const stripePromise = useMemo( () => {
		const stripeSettings = getExpressCheckoutConfig( 'stripe' );
		// Add the flag's Stripe.js tag first, so `loadStripe()` reuses it
		// instead of adding the release `@stripe/stripe-js` is pinned to.
		ensureStripeJsScript();
		return loadStripe( stripeSettings.publishableKey, {
			stripeAccount: stripeSettings.accountId,
			locale: stripeSettings.locale,
			developerTools: { assistant: { enabled: false } },
		} );
	}, [] );

	return (
		// eslint-disable-next-line @wordpress/no-base-control-with-label-without-id
		<BaseControl
			label={ __( 'Preview', 'woocommerce-payments' ) }
			__next40pxDefaultSize
			__nextHasNoMarginBottom
		>
			<div className="payment-method-settings__option-help-text">
				{ __(
					'See the preview of enabled express payment buttons.',
					'woocommerce-payments'
				) }
			</div>
			<Elements stripe={ stripePromise }>
				<PaymentRequestButtonPreview />
			</Elements>
		</BaseControl>
	);
};

export default ExpressCheckoutButtonsPreview;
