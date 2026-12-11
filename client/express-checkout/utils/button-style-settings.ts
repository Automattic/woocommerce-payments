/**
 * Internal dependencies
 */
import { getExpressCheckoutData } from './express-checkout-data';

/**
 * Layout for an Express Checkout Element that shows several wallets.
 *
 * One button per row: with auto columns, a wallet that wraps onto its own
 * row keeps the column width instead of filling the row. Shared with the
 * settings preview so it shows what the store renders.
 *
 * Callers spread it into a new object: the options go to Stripe, so a change
 * Stripe makes to them can't leak into this shared constant.
 */
export const expressCheckoutButtonLayout = {
	maxColumns: 1,
	overflow: 'never',
} as const;

/**
 * Returns the style settings for the Express Checkout buttons.
 */
export const getExpressCheckoutButtonStyleSettings = () => {
	const buttonSettings = getExpressCheckoutData( 'button' );
	const enabledMethods = getExpressCheckoutData( 'enabled_methods' ) ?? [];

	const mapWooPaymentsThemeToButtonTheme = (
		buttonType: string,
		theme: string
	) => {
		switch ( theme ) {
			case 'dark':
				return 'black';
			case 'light':
				return 'white';
			case 'light-outline':
				if ( buttonType === 'googlePay' ) {
					return 'white';
				}

				return 'white-outline';
			default:
				return 'black';
		}
	};

	const googlePayType =
		buttonSettings?.type === 'default'
			? 'plain'
			: ( buttonSettings?.type ?? 'buy' );

	const applePayType =
		buttonSettings?.type === 'default'
			? 'plain'
			: ( buttonSettings?.type ?? 'plain' );

	const isGoogleApplePayEnabled =
		enabledMethods.includes( 'payment_request' );

	return {
		paymentMethods: {
			applePay: isGoogleApplePayEnabled ? 'always' : 'never',
			googlePay: isGoogleApplePayEnabled ? 'always' : 'never',
			amazonPay: enabledMethods.includes( 'amazon_pay' )
				? 'auto'
				: 'never',
			link: 'never',
			paypal: 'never',
			klarna: 'never',
		},
		layout: { ...expressCheckoutButtonLayout },
		buttonTheme: {
			googlePay: mapWooPaymentsThemeToButtonTheme(
				'googlePay',
				buttonSettings?.theme ?? 'black'
			),
			applePay: mapWooPaymentsThemeToButtonTheme(
				'applePay',
				buttonSettings?.theme ?? 'black'
			),
		},
		buttonType: {
			googlePay: googlePayType,
			applePay: applePayType,
		},
		// Allowed height must be 40px to 55px.
		buttonHeight: Math.min(
			Math.max( parseInt( buttonSettings?.height ?? '48', 10 ), 40 ),
			55
		),
	};
};
