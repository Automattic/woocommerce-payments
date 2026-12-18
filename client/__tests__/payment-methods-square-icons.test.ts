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
		[
			PAYMENT_METHOD_IDS.AFFIRM,
			'assets/images/payment-methods/40x40/affirm.svg',
		],
		[
			PAYMENT_METHOD_IDS.ALIPAY,
			'assets/images/payment-methods/40x40/alipay.svg',
		],
		[
			PAYMENT_METHOD_IDS.AMAZON_PAY,
			'assets/images/payment-methods/40x40/amazon-pay.svg',
		],
		[
			PAYMENT_METHOD_IDS.APPLE_PAY,
			'assets/images/payment-methods/40x40/apple-pay.svg',
		],
		[
			PAYMENT_METHOD_IDS.AU_BECS_DEBIT,
			'assets/images/payment-methods/40x40/becs.svg',
		],
		[
			PAYMENT_METHOD_IDS.BANCONTACT,
			'assets/images/payment-methods/40x40/bancontact.svg',
		],
		[
			PAYMENT_METHOD_IDS.CARD,
			'assets/images/payment-methods/40x40/card.svg',
		],
		[
			PAYMENT_METHOD_IDS.EPS,
			'assets/images/payment-methods/40x40/eps.svg',
		],
		[
			PAYMENT_METHOD_IDS.GOOGLE_PAY,
			'assets/images/payment-methods/40x40/google-pay.svg',
		],
		[
			PAYMENT_METHOD_IDS.GRABPAY,
			'assets/images/payment-methods/40x40/grabpay.svg',
		],
		[
			PAYMENT_METHOD_IDS.IDEAL,
			'assets/images/payment-methods/40x40/ideal.svg',
		],
		[ 'jcb', 'assets/images/payment-methods/40x40/jcb.svg' ],
		[
			PAYMENT_METHOD_IDS.KLARNA,
			'assets/images/payment-methods/40x40/klarna.svg',
		],
		[
			PAYMENT_METHOD_IDS.LINK,
			'assets/images/payment-methods/40x40/link.svg',
		],
		[
			PAYMENT_METHOD_IDS.MULTIBANCO,
			'assets/images/payment-methods/40x40/multibanco.svg',
		],
		[
			PAYMENT_METHOD_IDS.P24,
			'assets/images/payment-methods/40x40/p24.svg',
		],
		[
			PAYMENT_METHOD_IDS.SEPA_DEBIT,
			'assets/images/payment-methods/40x40/sepa.svg',
		],
		[
			PAYMENT_METHOD_IDS.WECHAT_PAY,
			'assets/images/payment-methods/40x40/wechat-pay.svg',
		],
	] )( 'returns the 40x40 square icon for %s', ( methodId, expected ) => {
		expect( getSquarePaymentMethodIconAsset( methodId ) ).toBe( expected );
	} );

	it( 'returns the Cash App Afterpay square icon when US Afterpay is configured', () => {
		expect(
			getSquarePaymentMethodIconAsset(
				PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
				usAfterpayIconUrl
			)
		).toBe( 'assets/images/payment-methods/40x40/afterpay-cashapp.svg' );
	} );

	it( 'returns the standard Afterpay square icon for Clearpay and non-US Afterpay', () => {
		expect(
			getSquarePaymentMethodIconAsset(
				PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
				ukClearpayIconUrl
			)
		).toBe( 'assets/images/payment-methods/40x40/afterpay.svg' );
		expect(
			getSquarePaymentMethodIconAsset(
				PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY,
				auAfterpayIconUrl
			)
		).toBe( 'assets/images/payment-methods/40x40/afterpay.svg' );
	} );

	it( 'returns undefined for an unknown payment method', () => {
		expect(
			getSquarePaymentMethodIconAsset( 'unknown_method' )
		).toBeUndefined();
	} );
} );
