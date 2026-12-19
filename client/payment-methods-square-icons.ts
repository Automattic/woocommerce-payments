/**
 * Internal dependencies
 */
import AffirmSquareAsset from 'assets/images/payment-methods-square/affirm.svg?asset';
import AfterpayCashAppSquareAsset from 'assets/images/payment-methods-square/afterpay-cashapp.svg?asset';
import AfterpaySquareAsset from 'assets/images/payment-methods-square/afterpay.svg?asset';
import AlipaySquareAsset from 'assets/images/payment-methods-square/alipay.svg?asset';
import AmazonPaySquareAsset from 'assets/images/payment-methods-square/amazon-pay.svg?asset';
import ApplePaySquareAsset from 'assets/images/payment-methods-square/apple-pay.svg?asset';
import BancontactSquareAsset from 'assets/images/payment-methods-square/bancontact.svg?asset';
import BecsSquareAsset from 'assets/images/payment-methods-square/becs.svg?asset';
import CardSquareAsset from 'assets/images/payment-methods-square/card.svg?asset';
import EpsSquareAsset from 'assets/images/payment-methods-square/eps.svg?asset';
import GooglePaySquareAsset from 'assets/images/payment-methods-square/google-pay.svg?asset';
import GrabPaySquareAsset from 'assets/images/payment-methods-square/grabpay.svg?asset';
import IdealSquareAsset from 'assets/images/payment-methods-square/ideal.svg?asset';
import JcbSquareAsset from 'assets/images/payment-methods-square/jcb.svg?asset';
import KlarnaSquareAsset from 'assets/images/payment-methods-square/klarna.svg?asset';
import LinkSquareAsset from 'assets/images/payment-methods-square/link.svg?asset';
import MultibancoSquareAsset from 'assets/images/payment-methods-square/multibanco.svg?asset';
import P24SquareAsset from 'assets/images/payment-methods-square/p24.svg?asset';
import SepaSquareAsset from 'assets/images/payment-methods-square/sepa.svg?asset';
import WeChatPaySquareAsset from 'assets/images/payment-methods-square/wechat-pay.svg?asset';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';

const squareIconAssets: Record< string, string > = {
	[ PAYMENT_METHOD_IDS.AFFIRM ]: AffirmSquareAsset,
	[ PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY ]: AfterpaySquareAsset,
	[ PAYMENT_METHOD_IDS.ALIPAY ]: AlipaySquareAsset,
	[ PAYMENT_METHOD_IDS.AMAZON_PAY ]: AmazonPaySquareAsset,
	[ PAYMENT_METHOD_IDS.APPLE_PAY ]: ApplePaySquareAsset,
	[ PAYMENT_METHOD_IDS.AU_BECS_DEBIT ]: BecsSquareAsset,
	[ PAYMENT_METHOD_IDS.BANCONTACT ]: BancontactSquareAsset,
	[ PAYMENT_METHOD_IDS.CARD ]: CardSquareAsset,
	[ PAYMENT_METHOD_IDS.EPS ]: EpsSquareAsset,
	[ PAYMENT_METHOD_IDS.GOOGLE_PAY ]: GooglePaySquareAsset,
	[ PAYMENT_METHOD_IDS.GRABPAY ]: GrabPaySquareAsset,
	[ PAYMENT_METHOD_IDS.IDEAL ]: IdealSquareAsset,
	jcb: JcbSquareAsset,
	[ PAYMENT_METHOD_IDS.KLARNA ]: KlarnaSquareAsset,
	[ PAYMENT_METHOD_IDS.LINK ]: LinkSquareAsset,
	[ PAYMENT_METHOD_IDS.MULTIBANCO ]: MultibancoSquareAsset,
	[ PAYMENT_METHOD_IDS.P24 ]: P24SquareAsset,
	[ PAYMENT_METHOD_IDS.SEPA_DEBIT ]: SepaSquareAsset,
	[ PAYMENT_METHOD_IDS.WECHAT_PAY ]: WeChatPaySquareAsset,
};

export const getSquarePaymentMethodIconAsset = (
	id: string,
	settingsIconUrl?: string
): string | undefined => {
	if (
		id === PAYMENT_METHOD_IDS.AFTERPAY_CLEARPAY &&
		settingsIconUrl?.includes( 'afterpay-cashapp' )
	) {
		return AfterpayCashAppSquareAsset;
	}

	return squareIconAssets[ id ];
};
