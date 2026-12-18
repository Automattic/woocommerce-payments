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

	it( 'returns the Cash App Afterpay square icon when US Afterpay is configured', () => {
		expect(
			getSquarePaymentMethodIconAsset(
				PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
				usAfterpayIconUrl
			)
		).toBe( 'assets/images/payment-methods-square/afterpay-cashapp.svg' );
	} );

	it( 'returns the standard Afterpay square icon for Clearpay and non-US Afterpay', () => {
		expect(
			getSquarePaymentMethodIconAsset(
				PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
				ukClearpayIconUrl
			)
		).toBe( 'assets/images/payment-methods-square/afterpay.svg' );
		expect(
			getSquarePaymentMethodIconAsset(
				PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
				auAfterpayIconUrl
			)
		).toBe( 'assets/images/payment-methods-square/afterpay.svg' );
	} );
} );
