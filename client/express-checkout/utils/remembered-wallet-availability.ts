/**
 * Internal dependencies
 */
import { getExpressCheckoutData, shouldUseConfirmationTokens } from '.';

/**
 * Which express checkout wallets a device offered on an earlier page view, so
 * that the Cart and Checkout blocks can answer at once on the next one.
 * Stored: three booleans and when they were checked, keyed by the store's
 * Stripe account (publishable key and account ID) and the settings the check
 * depends on: currency, enabled methods, whether the cart saves the payment
 * method, whether it is empty or priced, and the capture and confirmation settings.
 * Nothing about the shopper.
 */
export const WALLETS = [ 'applePay', 'googlePay', 'amazonPay' ] as const;

export type WalletAvailability = Record<
	( typeof WALLETS )[ number ],
	boolean
>;

const storageKey = 'wcpay_express_wallet_availability';

// A shopper can add or remove a wallet on the device at any time.
const maxAgeMs = 24 * 60 * 60 * 1000;

type StoredEntry = { at: number; methods: WalletAvailability };

// What this page view wrote, by context, so an unchanged answer is not
// written again after every cart change.
const writtenThisView = new Map< string, string >();

/**
 * The page settings the hidden element is built with, besides the cart's.
 * The stored answer's key includes all of them, so a stored answer is never
 * served for an element built with other settings.
 */
export function getCheckSettings() {
	return {
		useConfirmationToken: shouldUseConfirmationTokens(),
		// wp_localize_script() sends PHP's false as an empty string.
		isManualCaptureEnabled: Boolean(
			getExpressCheckoutData( 'is_manual_capture' )
		),
	};
}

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
	if ( ! publishableKey || ! accountId ) {
		return null;
	}
	return `${ publishableKey }|${ accountId }|${ checkKey }|${ JSON.stringify(
		getCheckSettings()
	) }`;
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

// Returns false when storage refused the write: nothing changes, and the
// stored entries expire within a day anyway.
function writeAll( entries: Record< string, unknown > ): boolean {
	try {
		window.localStorage.setItem( storageKey, JSON.stringify( entries ) );
		return true;
	} catch {
		return false;
	}
}

export function readRememberedAvailability(
	context: string
): WalletAvailability | null {
	const entry = readAll()[ context ];
	return isFreshEntry( entry ) ? entry.methods : null;
}

/**
 * Stores the answer for this context, keeping the other contexts' fresh
 * entries, such as another tab's cart in another currency.
 */
export function rememberAvailability(
	context: string,
	available: Partial< Record< string, boolean > >
): void {
	const methods = Object.fromEntries(
		WALLETS.map( ( wallet ) => [ wallet, available[ wallet ] === true ] )
	) as WalletAvailability;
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
	if ( writeAll( entries ) ) {
		writtenThisView.set( context, serialized );
	}
}

/**
 * Drops the stored answer for this context, after a check that gave no answer:
 * Stripe may be blocked on this device, so the next page view checks as if
 * nothing was stored.
 */
export function forgetAvailability( context: string ): void {
	writtenThisView.delete( context );
	const entries = readAll();
	if ( ! ( context in entries ) ) {
		return;
	}
	delete entries[ context ];
	writeAll( entries );
}
