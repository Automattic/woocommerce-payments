// eslint-disable-next-line wpcalypso/import-docblock
import { Charge } from './charges';
import { BalanceTransaction } from './balance-transactions';
import { TableCardColumn } from '@woocommerce/components';

interface Evidence {
	[ key: string ]:
		string | Record< string, boolean > | Record< string, string >;
}

interface EvidenceDetails {
	/**
	 * Whether evidence has been staged for this dispute.
	 */
	has_evidence: boolean;
	/**
	 * Date by which evidence must be submitted in order to successfully challenge dispute.
	 */
	due_by: number;
	/**
	 * Whether the last evidence submission was submitted past the due date. Defaults to false if no evidence submissions have occurred. If true, then delivery of the latest evidence is not guaranteed.
	 */
	past_due: boolean;
	/**
	 * The number of times evidence has been submitted. Typically, the merchant may only submit evidence once.
	 */
	submission_count: number;
}

/**
 * See https://stripe.com/docs/api/disputes/object#dispute_object-issuer_evidence
 */
interface IssuerEvidence {
	/**
	 * Type of issuer evidence supplied.
	 */
	evidence_type: 'retrieval' | 'chargeback' | 'response';
	/**
	 * List of up to 5 (ID of a file upload) File-based issuer evidence.
	 */
	file_evidence: string[];
	/**
	 * Free-form, text-based issuer evidence.
	 */
	text_evidence: string | null;
}

/**
 * Payment-method-specific dispute details, passed through from Stripe.
 *
 * See https://docs.stripe.com/api/disputes/object#dispute_object-payment_method_details
 */
interface DisputePaymentMethodDetails {
	type?: string;
	klarna?: {
		/**
		 * Why Klarna decided against the merchant, mapped by Stripe from Klarna's
		 * own loss reason. Only populated once Klarna has closed a chargeback, and
		 * Klarna doesn't always supply one — the documented codes include
		 * `reason_unspecified`.
		 *
		 * See https://docs.stripe.com/payments/klarna/disputes#klarna-chargeback-loss-reason-code
		 */
		chargeback_loss_reason_code?: string | null;
	};
}

export type DisputeReason =
	| 'bank_cannot_process'
	| 'check_returned'
	| 'credit_not_processed'
	| 'customer_initiated'
	| 'debit_not_authorized'
	| 'duplicate'
	| 'fraudulent'
	| 'general'
	| 'incorrect_account_details'
	| 'insufficient_funds'
	| 'product_not_received'
	| 'product_unacceptable'
	| 'subscription_canceled'
	| 'noncompliant'
	| 'unrecognized';

export type ProductType =
	| 'physical_product'
	| 'digital_product_or_service'
	| 'offline_service'
	| 'event'
	| 'booking_reservation'
	| 'multiple'
	| 'other';

export type DisputeStatus =
	| 'warning_needs_response'
	| 'warning_under_review'
	| 'warning_closed'
	| 'needs_response'
	| 'under_review'
	| 'charge_refunded'
	| 'won'
	| 'lost';

export interface Dispute {
	status: DisputeStatus;
	id: string;
	evidence_details: EvidenceDetails;
	metadata: {
		/* eslint-disable @typescript-eslint/naming-convention -- required to allow underscores in keys */
		/**
		 * '1' if the dispute was closed/accepted by the merchant, '0' if the dispute was closed by Stripe.
		 */
		__closed_by_merchant?: '1' | '0';
		/**
		 * Unix timestamp of when the dispute was closed.
		 */
		__dispute_closed_at?: string;
		/**
		 * Unix timestamp of when dispute evidence was submitted.
		 */
		__evidence_submitted_at?: string;
		/** Product type the merchant selected via the response wizard. */
		__product_type?: string;
		/** Refund status the merchant selected via the response wizard, for credit not processed disputes. */
		__refund_status?: string;
		/** Duplicate status the merchant selected via the response wizard, for duplicate disputes. */
		__duplicate_status?: string;
		/* eslint-enable @typescript-eslint/naming-convention */
	};
	order: null | OrderDetails;
	evidence: Evidence;
	issuer_evidence: IssuerEvidence[] | null;
	fileSize?: Record< string, number >;
	reason: DisputeReason;
	charge: Charge;
	amount: number;
	currency: string;
	created: number;
	/**
	 * List of zero, one, or two balance transactions that show funds withdrawn and reinstated to the Stripe account as a result of this dispute.
	 * One balance transaction with `reporting_category: 'dispute'` will be present if funds have been withdrawn from the account.
	 * A second balance transaction with the `reporting_category: 'dispute_reversal'` will be present if funds have been reinstated to the account.
	 */
	balance_transactions: BalanceTransaction[];
	/**
	 * Server-computed dispute fee after accounting for reversals.
	 * - `null` → the dispute fee was reversed (or never charged).
	 * - `{ amount, currency }` → the effective fee the merchant paid.
	 * - `undefined` → older server that hasn't annotated this field;
	 *   callers should fall back to scanning `balance_transactions`.
	 *
	 * Prefer reading this over re-implementing the reversal rule
	 * client-side.
	 */
	effective_fee?: { amount: number; currency: string } | null;
	payment_intent: string;
	enhanced_eligibility_types?: string[];
	/**
	 * Absent on payloads that don't come straight from Stripe, e.g. the cached
	 * disputes list. Callers must treat every field as optional.
	 */
	payment_method_details?: DisputePaymentMethodDetails;
}

export interface CachedDispute {
	wcpay_disputes_cache_id: number;
	stripe_account_id: string;
	dispute_id: string;
	charge_id: string;
	amount: number;
	currency: string;
	reason: DisputeReason;
	source: string;
	order_number: number;
	order: null | OrderDetails;
	customer_name: string;
	customer_email: string;
	customer_country: string;
	status: DisputeStatus;
	created: string;
	due_by: string;
}

export interface DisputesSummaryData {
	count?: number;
	currencies?: string[];
	amount_by_currency?: Record< string, number > | [];
	earliest_due_by?: string | null;
}

export interface DisputesSummary {
	disputesSummary: DisputesSummaryData;
	isLoading: boolean;
}

export interface Disputes {
	disputes: Dispute[];
	isLoading: boolean;
}

export interface CachedDisputes {
	disputes: CachedDispute[];
	isLoading: boolean;
}

export interface DisputesTableHeader extends TableCardColumn {
	key:
		| 'details'
		| 'amount'
		| 'currency'
		| 'status'
		| 'reason'
		| 'source'
		| 'order'
		| 'orderId'
		| 'customerName'
		| 'customerEmail'
		| 'customerCountry'
		| 'created'
		| 'dueBy'
		| 'action';
	cellClassName?: string;
	visible?: boolean;
}
