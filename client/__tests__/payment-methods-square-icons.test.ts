/**
 * Internal dependencies
 */
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import { getSquarePaymentMethodIconAsset } from '../payment-methods-square-icons';

describe( 'getSquarePaymentMethodIconAsset', () => {
	const usAfterpayIconUrl =
		'https://example.com/assets/images/payment-methods/afterpay-cashapp-badge.svg';
	const ukClearpayIconUrl =
		'https://example.com/assets/images/payment-methods/clearpay.svg';
	const auAfterpayIconUrl =
		'https://example.com/assets/images/payment-methods/afterpay-logo.svg';

	it.each( [
		{
			label: 'US Cash App Afterpay',
			iconUrl: usAfterpayIconUrl,
			expectedAsset:
				'assets/images/payment-methods-square/afterpay-cashapp.svg',
		},
		{
			label: 'UK Clearpay',
			iconUrl: ukClearpayIconUrl,
			expectedAsset: 'assets/images/payment-methods-square/afterpay.svg',
		},
		{
			label: 'AU Afterpay',
			iconUrl: auAfterpayIconUrl,
			expectedAsset: 'assets/images/payment-methods-square/afterpay.svg',
		},
	] )(
		'returns the expected square icon for $label',
		( { iconUrl, expectedAsset } ) => {
			expect(
				getSquarePaymentMethodIconAsset(
					PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
					iconUrl
				)
			).toBe( expectedAsset );
		}
	);
} );
