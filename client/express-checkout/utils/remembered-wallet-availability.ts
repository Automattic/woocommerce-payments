/**
 * Internal dependencies
 */
import { getExpressCheckoutData } from '.';

/**
 * Which express checkout wallets a device offered on an earlier page view, so
 * that the Cart and Checkout blocks can answer at once on the next one.
 * Stored: three booleans and when they were checked, keyed by the store's
 * Stripe account (publishable key and account ID) and the settings the check
 * depends on: currency, enabled methods, whether the cart saves the payment
 * method, whether it is empty or priced, and the capture and confirmation settings.
 * Nothing about the shopper.
 */
export type WalletAvailability = {
	applePay: boolean;
	googlePay: boolean;
	amazonPay: boolean;
};

export const WALLETS = [ 'applePay', 'googlePay', 'amazonPay' ] as const;

const storageKey = 'wcpay_express_wallet_availability';

// A shopper can add or remove a wallet on the device at any time.
const maxAgeMs = 24 * 60 * 60 * 1000;

type StoredEntry = { at: number; methods: WalletAvailability };

// What this page view wrote, by context, so an unchanged answer is not
// written again after every cart change.
const writtenThisView = new Map< string, string >();

/**
 * The key for the stored answer, or `null` when the store turned remembering
 * off or the page lacks the account it belongs to.
 */
export function getRememberedAvailabilityContext(
	checkKey: string
): string | null {
	if (
		getExpressCheckoutData( 'flags' )?.isWalletAvailabilityRemembered !==
		true
	) {
		return null;
	}
	const stripe = getExpressCheckoutData( 'stripe' );
	const publishableKey = stripe?.publishableKey;
	const accountId = stripe?.accountId;
	if (
		typeof publishableKey !== 'string' ||
		! publishableKey ||
		typeof accountId !== 'string' ||
		! accountId
	) {
		return null;
	}
	// Both change the options Stripe gets, so they are part of the check.
	const useConfirmationToken =
		getExpressCheckoutData( 'flags' )?.isEceUsingConfirmationTokens ?? true;
	const isManualCaptureEnabled =
		getExpressCheckoutData( 'is_manual_capture' ) ?? false;
	return `${ publishableKey }|${ accountId }|${ checkKey }|${
		useConfirmationToken ? 'confirmation-tokens' : 'manual-creation'
	}|${ isManualCaptureEnabled ? 'manual-capture' : 'automatic-capture' }`;
}

// A blocked, full or corrupt storage means nothing is remembered.
function readAll(): Record< string, unknown > {
	try {
		const parsed = JSON.parse(
			window.localStorage.getItem( storageKey ) ?? 'null'
		);
		return parsed && typeof parsed === 'object' && ! Array.isArray( parsed )
			? parsed
			: {};
	} catch {
		return {};
	}
}

function isFreshEntry( entry: unknown ): entry is StoredEntry {
	if ( ! entry || typeof entry !== 'object' ) {
		return false;
	}
	const { at, methods } = entry as Partial< StoredEntry >;
	if ( typeof at !== 'number' ) {
		return false;
	}
	const age = Date.now() - at;
	if ( age < 0 || age > maxAgeMs ) {
		return false;
	}
	return (
		!! methods &&
		typeof methods === 'object' &&
		WALLETS.every( ( wallet ) => typeof methods[ wallet ] === 'boolean' )
	);
}

export function readRememberedAvailability(
	context: string
): WalletAvailability | null {
	const entry = readAll()[ context ];
	if ( ! isFreshEntry( entry ) ) {
		return null;
	}
	return {
		applePay: entry.methods.applePay,
		googlePay: entry.methods.googlePay,
		amazonPay: entry.methods.amazonPay,
	};
}

/**
 * Stores the answer for this context, keeping the other contexts' fresh
 * entries, such as another tab's cart in another currency.
 */
export function rememberAvailability(
	context: string,
	available: Partial< Record< string, boolean > >
): void {
	const methods: WalletAvailability = {
		applePay: available.applePay === true,
		googlePay: available.googlePay === true,
		amazonPay: available.amazonPay === true,
	};
	const serialized = JSON.stringify( methods );
	if ( writtenThisView.get( context ) === serialized ) {
		return;
	}

	const entries = readAll();
	for ( const key of Object.keys( entries ) ) {
		if ( key !== context && ! isFreshEntry( entries[ key ] ) ) {
			delete entries[ key ];
		}
	}
	entries[ context ] = { at: Date.now(), methods };

	try {
		window.localStorage.setItem( storageKey, JSON.stringify( entries ) );
		writtenThisView.set( context, serialized );
	} catch {
		// Nothing remembered: the next page view checks as before.
	}
}
