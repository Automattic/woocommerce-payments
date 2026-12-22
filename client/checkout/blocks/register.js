/**
 * External dependencies
 */
// Handled as an external dependency: see '/webpack.config.js:83'
import {
	registerPaymentMethod,
	registerExpressPaymentMethod,
	// eslint-disable-next-line import/no-unresolved
} from '@woocommerce/blocks-registry';
// eslint-disable-next-line import/no-unresolved
import { registerCheckoutFilters } from '@woocommerce/blocks-checkout';

/**
 * Internal dependencies
 */
import { getUPEConfig, getConfig } from 'utils/checkout';
import { isLinkEnabled } from '../utils/upe';
import WCPayAPI from '../api';
import PaymentMethodLabel from './payment-method-label';
import request from '../utils/request';
import {
	expressCheckoutElementApplePay,
	expressCheckoutElementGooglePay,
	expressCheckoutElementAmazonPay,
} from 'wcpay/express-checkout/block-buttons';
import wooPayExpressCheckoutPaymentMethod from '../woopay/express-button/woopay-express-checkout-payment-method';
import '../utils/copy-test-number';

export const enabledPaymentMethodsConfig = getUPEConfig(
	'paymentMethodsConfig'
);
const isStripeLinkEnabled = isLinkEnabled( enabledPaymentMethodsConfig );

// Create an API object, which will be used throughout the checkout.
export const api = new WCPayAPI(
	{
		publishableKey: getUPEConfig( 'publishableKey' ),
		accountId: getUPEConfig( 'accountId' ),
		forceNetworkSavedCards: getUPEConfig( 'forceNetworkSavedCards' ),
		locale: getUPEConfig( 'locale' ),
		isStripeLinkEnabled,
	},
	request
);

export const registerPaymentMethods = ( getFields, SavedTokenHandler ) => {
	Object.entries( enabledPaymentMethodsConfig )
		.filter( ( [ upeName ] ) => upeName !== 'link' )
		.forEach( ( [ upeName, upeConfig ] ) => {
			// Label component renders the payment method title using the standard
			// PaymentMethodLabel from WooCommerce Blocks, with icons as a sibling
			// element for proper flexbox layout.
			const Label = ( props ) => (
				<PaymentMethodLabel
					{ ...props }
					title={ upeConfig.title }
					paymentMethodId={ upeName }
					icon={ upeConfig.icon }
					darkIcon={ upeConfig.darkIcon }
				/>
			);

			const content = getFields(
				upeName,
				enabledPaymentMethodsConfig,
				api,
				upeConfig.testingInstructions
			);

			// Blocks validates both elements, but only renders one per entry point.
			registerPaymentMethod( {
				name: upeConfig.gatewayId,
				content,
				edit: content,
				savedTokenComponent: SavedTokenHandler && (
					<SavedTokenHandler
						api={ api }
						gatewayId={ upeConfig.gatewayId }
					/>
				),
				canMakePayment: ( cartData ) => {
					const billingCountry = cartData.billingAddress.country;
					const needsPayment = cartData.cart.cartNeedsPayment;
					const isRestrictedInAnyCountry =
						!! upeConfig.countries.length;
					const isAvailableInTheCountry =
						! isRestrictedInAnyCountry ||
						upeConfig.countries.includes( billingCountry );
					// We used to check if stripe was loaded with `getStripeForUPE`, but we can't guarantee it will be loaded synchronously.
					return needsPayment && isAvailableInTheCountry;
				},
				paymentMethodId: upeConfig.gatewayId,
				label: <Label />,
				ariaLabel: 'WooPayments',
				supports: {
					showSavedCards:
						getUPEConfig( 'isSavedCardsEnabled' ) ?? false,
					showSaveOption: upeConfig.showSaveOption ?? false,
					features: getUPEConfig( 'features' ),
				},
			} );
		} );
};

export const registerExpressMethodsAndFilters = () => {
	if (
		getUPEConfig( 'isWooPayEnabled' ) &&
		getUPEConfig( 'shouldShowWooPayButton' )
	) {
		registerExpressPaymentMethod( wooPayExpressCheckoutPaymentMethod() );
	}

	// When express checkout methods are displayed in the payment methods list,
	// don't register them as separate express payment buttons.
	if (
		getUPEConfig( 'isPaymentRequestEnabled' ) &&
		! getUPEConfig( 'isExpressCheckoutInPaymentMethodsEnabled' )
	) {
		registerExpressPaymentMethod( expressCheckoutElementApplePay( api ) );
		registerExpressPaymentMethod( expressCheckoutElementGooglePay( api ) );
	}

	if (
		getUPEConfig( 'isAmazonPayEnabled' ) &&
		! getUPEConfig( 'isExpressCheckoutInPaymentMethodsEnabled' )
	) {
		registerExpressPaymentMethod( expressCheckoutElementAmazonPay( api ) );
	}

	// If multi-currency is enabled, add currency code to total amount in cart and checkout blocks.
	if ( getConfig( 'isMultiCurrencyEnabled' ) ) {
		const modifyTotalsPrice = ( defaultValue, extensions, args ) => {
			const { cart } = args;

			if ( cart?.cartTotals?.currency_code ) {
				return `<price/> ${ cart.cartTotals.currency_code }`;
			}

			return defaultValue;
		};

		registerCheckoutFilters( 'woocommerce-payments', {
			totalValue: modifyTotalsPrice,
		} );
	}
};
