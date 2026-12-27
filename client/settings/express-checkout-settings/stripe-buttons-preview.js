/** @format */
/**
 * External dependencies
 */
import React from 'react';
import { loadStripe } from '@stripe/stripe-js/pure';

/**
 * Internal dependencies
 */
import { ExpressCheckoutPreviewComponent } from 'wcpay/express-checkout/block-buttons/components/express-checkout-preview';
import { getExpressCheckoutConfig } from 'utils/express-checkout';
import { ensureStripeJsScript } from 'wcpay/utils/stripe-js';

let stripePromise = null;

// Stripe is loaded once per page, the first time this preview renders. A failed
// load is forgotten, so the next render tries again.
const getStripePromise = () => {
	if ( ! stripePromise ) {
		const stripeSettings = getExpressCheckoutConfig( 'stripe' );
		// Add the flag's Stripe.js tag first, so `loadStripe()` reuses it
		// instead of adding the release `@stripe/stripe-js` is pinned to.
		ensureStripeJsScript();
		stripePromise = loadStripe( stripeSettings.publishableKey, {
			stripeAccount: stripeSettings.accountId,
			locale: stripeSettings.locale,
			developerTools: { assistant: { enabled: false } },
		} ).catch( ( error ) => {
			stripePromise = null;
			throw error;
		} );
	}

	return stripePromise;
};

/**
 * The Apple Pay / Google Pay preview: Stripe's real Express Checkout Element.
 */
const StripeButtonsPreview = ( { buttonType, theme, height, radius } ) => (
	<ExpressCheckoutPreviewComponent
		stripe={ getStripePromise() }
		buttonType={ buttonType }
		theme={ theme }
		height={ height }
		radius={ radius }
	/>
);

export default StripeButtonsPreview;
