/**
 * Internal dependencies
 */
import { getExpressCheckoutData } from './express-checkout-data';

/**
 * Returns the merchant's button height, within the 40px to 55px Stripe allows.
 */
export const getExpressCheckoutButtonHeight = (): number =>
	Math.min(
		Math.max(
			parseInt( getExpressCheckoutData( 'button' )?.height ?? '48', 10 ),
			40
		),
		55
	);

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
		layout: { overflow: 'never' },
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
		buttonHeight: getExpressCheckoutButtonHeight(),
	};
};
