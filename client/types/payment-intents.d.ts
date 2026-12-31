/**
 * Internal dependencies
 */
import { Charge } from './charges';

export interface PaymentIntent {
	id: string;
	amount: number;
	charge: null | Charge;
	created: number;
	currency: string;
	customer: string;
	metadata: Record< string, any >;
	payment_method: string;
	payment_method_types?: string[];
	status: string;
	order?: null | OrderDetails;
}
