/**
 * Internal dependencies
 */
import { Charge } from 'wcpay/types/charges';
import { PaymentIntent } from 'wcpay/types/payment-intents';

/**
 * What a payment intent without a charge says of its payment, in the shape of a charge. A voucher that was not paid yet
 * has none, nor does a payment that was canceled before it was authorized.
 */
export const getUnchargedPayment = ( {
	id,
	amount,
	created,
	currency,
	metadata,
	order,
}: PaymentIntent ) =>
	( {
		amount,
		billing_details: {
			email: metadata.customer_email,
			name: metadata.customer_name?.trim(),
		},
		created,
		currency,
		order,
		payment_intent: id,
	} ) as Charge;
