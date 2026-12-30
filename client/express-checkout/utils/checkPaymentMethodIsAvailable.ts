/**
 * External dependencies
 */
import { applyFilters } from '@wordpress/hooks';
import { dispatch } from '@wordpress/data';
import type {
	Stripe,
	AvailablePaymentMethods,
	StripeExpressCheckoutElement,
} from '@stripe/stripe-js';

/**
 * Internal dependencies
 */
import { recordUserEvent } from 'tracks';
import type WCPayAPI from 'wcpay/checkout/api';
import {
	settleTimeout,
	stripeJsSlowLoadMs,
	settleWithin,
} from 'wcpay/checkout/utils/stripe-js-load';
import type { SetupFutureUsage } from '.';
import { resolveSetupFutureUsage } from './subscriptions';
import {
	WALLETS,
	forgetAvailability,
	getCheckSettings,
	getRememberedAvailabilityContext,
	readRememberedAvailability,
	rememberAvailability,
	type WalletAvailability,
} from './remembered-wallet-availability';
import { transformPrice } from '../transformers/wc-to-stripe';

interface CartTotals {
	total_price: string;
	currency_code: string;
	currency_minor_unit: number;
}

interface Cart {
	extensions: unknown;
	cartItems: unknown;
	cartTotals: CartTotals;
}

type PaymentMethod = keyof AvailablePaymentMethods;

/**
 * A hidden element check. `abandon()` removes the element when its answer is
 * no longer wanted. `hasFailedToLoad()` tells an element that could not load
 * from a device that offers no wallet: both report no payment method.
 */
type AvailabilityProbe = Promise< Partial< AvailablePaymentMethods > > & {
	abandon: () => void;
	hasFailedToLoad: () => boolean;
};

/**
 * Gets the effective total price for Stripe initialization.
 * Uses the wcpay.express-checkout.total-amount filter to allow modifications
 * (e.g., for trial subscriptions with $0 initial payment).
 */
const getEffectiveTotalPrice = ( cart: Cart ): string => {
	const filteredTotal = applyFilters(
		'wcpay.express-checkout.total-amount',
		transformPrice(
			parseInt( cart.cartTotals.total_price, 10 ),
			cart.cartTotals
		),
		{
			totals: cart.cartTotals,
			items: cart.cartItems,
			extensions: cart.extensions,
		}
	) as number;

	return String( filteredTotal );
};

/**
 * Stripe requires each type to be listed explicitly to report its availability,
 * and fails the whole check when one type doesn't support the cart's currency.
 */
function getPaymentMethodTypes( enabledMethods: string[] ): string[] {
	return [
		enabledMethods.includes( 'payment_request' ) && 'card',
		enabledMethods.includes( 'amazon_pay' ) && 'amazon_pay',
	].filter( Boolean ) as string[];
}

/**
 * Mounts a hidden Stripe Express Checkout Element to detect which express
 * payment methods are available on the current device/browser.
 */
function checkAvailablePaymentMethods(
	stripe: Stripe,
	amount: number,
	currency: string,
	mode: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[]
): AvailabilityProbe {
	const { useConfirmationToken, isManualCaptureEnabled } = getCheckSettings();

	let container: HTMLDivElement | null = null;
	let eceButton: StripeExpressCheckoutElement | null = null;
	// Stripe can still deliver an event queued before the element was removed.
	let isAbandoned = false;
	// The first of `ready` and `loaderror` decides; Stripe could send both.
	let isSettled = false;
	let hasFailedToLoad = false;

	const probe = new Promise< Partial< AvailablePaymentMethods > >(
		( resolve ) => {
			try {
				container = document.createElement( 'div' );
				container.style.position = 'absolute';
				container.style.left = '-9999px';
				container.style.top = '-9999px';
				document.body.appendChild( container );

				// A page setting used here belongs in getCheckSettings(), so
				// the stored answer's key changes with it.
				const elements = stripe.elements( {
					mode: mode as 'payment' | 'subscription',
					amount: Math.max( amount, 1 ),
					currency,
					...( useConfirmationToken
						? { paymentMethodTypes }
						: { paymentMethodCreation: 'manual' } ),
					...( useConfirmationToken && isManualCaptureEnabled
						? { captureMethod: 'manual' }
						: {} ),
					...( useConfirmationToken && setupFutureUsage
						? { setupFutureUsage }
						: {} ),
				} );

				eceButton = elements.create( 'expressCheckout', {
					buttonType: { applePay: 'plain', googlePay: 'plain' },
					paymentMethods: {
						applePay: 'always',
						googlePay: 'always',
						amazonPay: 'auto',
						link: 'never',
						paypal: 'never',
						klarna: 'never',
					},
				} );

				const settle = (
					availablePaymentMethods: Partial< AvailablePaymentMethods >,
					failedToLoad = false
				) => {
					if ( isAbandoned || isSettled ) {
						return;
					}
					isSettled = true;
					hasFailedToLoad = failedToLoad;
					eceButton?.unmount();
					container?.remove();
					resolve( availablePaymentMethods );
				};

				eceButton.on( 'ready', ( { availablePaymentMethods } ) =>
					settle( availablePaymentMethods || {} )
				);
				eceButton.on( 'loaderror', () => settle( {}, true ) );

				eceButton.mount( container );
			} catch {
				container?.remove();
				isSettled = true;
				hasFailedToLoad = true;
				resolve( {} );
			}
		}
	);

	// Leaves the promise pending: nothing should act on an abandoned check.
	const abandon = () => {
		isAbandoned = true;
		try {
			eceButton?.unmount();
		} catch {
			// Already unmounted or destroyed by Stripe.
		}
		container?.remove();
	};

	return Object.assign( probe, {
		abandon,
		hasFailedToLoad: () => hasFailedToLoad,
	} );
}

// Module-level cache for the Stripe promise and the hidden element checks.
let cachedStripePromise: Promise< Stripe > | null = null;
// When the express checks stop waiting for `cachedStripePromise`.
let stripeWaitDeadline = 0;
// Each hidden element check, by probe key, with the cart total it ran for
// and when the express checks stop waiting for it.
let probes = new Map<
	string,
	{ probe: AvailabilityProbe; amount: number; deadline: number }
>();
// The last check that ran out of time and is still waiting for its element,
// with the cart totals whose checks waited for it.
let timedOutProbe: {
	key: string;
	probe: AvailabilityProbe;
	amounts: Set< number >;
} | null = null;
// The Stripe promise a re-check is already waiting on.
let recheckPendingFor: Promise< Stripe > | null = null;

/**
 * The wallets a device offers don't depend on the cart total, so the key
 * leaves it out: Blocks asks again after every quantity, coupon or shipping
 * change, and each new total would otherwise mount another hidden element.
 * An empty cart keeps its own key, so a cart that gets its first product is
 * checked again.
 */
const getProbeKey = (
	amount: number,
	currency: string,
	mode: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[]
): string =>
	`${
		amount > 0 ? 'priced' : 'empty'
	}-${ currency }-${ mode }-${ setupFutureUsage }-${ paymentMethodTypes.join(
		','
	) }`;

// What the express checks already warned about stopping waiting for.
const warnedWaits = new Set< string >();

/**
 * Express buttons that time out just stay hidden, with nothing on the page to
 * say why, so say so where it can be diagnosed. Once per page load: every
 * cart change mounts a new element that times out the same way.
 */
function warnWaitTimedOut( waitedFor: string, deadline: number ) {
	if ( warnedWaits.has( waitedFor ) ) {
		return;
	}
	warnedWaits.add( waitedFor );
	const waitedMs = Date.now() - ( deadline - stripeJsSlowLoadMs );
	// eslint-disable-next-line no-console
	console.warn(
		`WooPayments: stopped waiting for ${ waitedFor } after ${ waitedMs } ms (timeout: ${ stripeJsSlowLoadMs } ms). ` +
			'Express payment methods stay hidden until it responds.'
	);
}

/**
 * Asks Blocks to run canMakePayment again. The action is internal to
 * WooCommerce Blocks: without it, express buttons hidden after a wait just
 * stay hidden until the next cart change.
 */
function requestAvailabilityRecheck() {
	try {
		const paymentStore = dispatch( 'wc/store/payment' ) as
			| {
					// WooCommerce Blocks owns this name.
					// eslint-disable-next-line @typescript-eslint/naming-convention
					__internalUpdateAvailablePaymentMethods?: () => void;
			  }
			| undefined;
		paymentStore?.__internalUpdateAvailablePaymentMethods?.();
	} catch {
		// Same outcome as a missing action: wait for the next cart change.
	}
}

/**
 * Blocks re-runs canMakePayment only when the cart changes, so express
 * buttons hidden after the wait would stay hidden even once a consent banner
 * or script optimizer releases Stripe.js. When it arrives, ask Blocks to check
 * again.
 */
function recheckWhenStripeArrives( stripePromise: Promise< Stripe > ) {
	if ( recheckPendingFor === stripePromise ) {
		return;
	}
	recheckPendingFor = stripePromise;
	warnWaitTimedOut( 'Stripe.js', stripeWaitDeadline );

	stripePromise.then(
		( stripe ) => {
			if ( ( stripe as unknown as { error: unknown } )?.error ) {
				return;
			}
			requestAvailabilityRecheck();
		},
		() => undefined
	);
}

/**
 * Same as above for a hidden element that reports after the wait, such as
 * when its frames load slowly. It is left mounted so it still can.
 */
function recheckWhenProbeSettles( probe: AvailabilityProbe ) {
	void probe.then( ( availablePaymentMethods ) => {
		if ( timedOutProbe?.probe === probe ) {
			timedOutProbe = null;
		}
		if ( Object.values( availablePaymentMethods ).some( Boolean ) ) {
			requestAvailabilityRecheck();
		}
	} );
}

/**
 * A timed-out check answers for a cart the shopper has since changed, so
 * remove its element instead of keeping one per cart change. Forgetting the
 * check means going back to that cart checks again.
 */
function abandonTimedOutProbeUnless( currentProbe?: AvailabilityProbe ) {
	if ( ! timedOutProbe || timedOutProbe.probe === currentProbe ) {
		return;
	}
	timedOutProbe.probe.abandon();
	if ( probes.get( timedOutProbe.key )?.probe === timedOutProbe.probe ) {
		probes.delete( timedOutProbe.key );
	}
	timedOutProbe = null;
}

/**
 * Runs the hidden element check for this cart, or joins the one already
 * running, and waits for it until the cart's deadline.
 *
 * The hidden element reports neither `ready` nor `loaderror` when Stripe's
 * frames can't load (a `frame-src` CSP, or the frame pages failing). Stop
 * waiting for the same reason as for Stripe.js; the checks for one cart
 * share the wait.
 *
 * Resolves `null` when the element failed to load or ran out of time: that
 * says nothing about the device.
 */
async function awaitProbeWithinDeadline(
	stripe: Stripe,
	probeKey: string,
	amount: number,
	currency: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[]
): Promise< Partial< AvailablePaymentMethods > | null > {
	let entry = probes.get( probeKey );
	// An element that failed to load or ran out of time says nothing about
	// the device, so a new total tries again. The other express methods
	// checked for the same total still share it. A total whose check already
	// waited out the element keeps it too: a new element would make the rest
	// of that run wait again, and drop the slow element's late answer.
	const isReplacingProbe =
		!! entry &&
		( entry.probe.hasFailedToLoad()
			? entry.amount !== amount
			: timedOutProbe?.probe === entry.probe &&
				! timedOutProbe.amounts.has( amount ) );
	if ( isReplacingProbe ) {
		entry = undefined;
	}
	abandonTimedOutProbeUnless( entry?.probe );

	if ( ! entry ) {
		entry = {
			probe: checkAvailablePaymentMethods(
				stripe,
				amount,
				currency,
				'payment',
				setupFutureUsage,
				paymentMethodTypes
			),
			amount,
			deadline: Date.now() + stripeJsSlowLoadMs,
		};
		probes.set( probeKey, entry );
	}
	const { probe, deadline } = entry;

	const availablePaymentMethods = await settleWithin(
		probe,
		Math.max( 0, deadline - Date.now() )
	);

	// An overlapping run for another cart may have timed out meanwhile.
	abandonTimedOutProbeUnless( probe );

	if ( availablePaymentMethods === settleTimeout ) {
		// The express methods checked after the first find this probe here
		// already, with its re-check in place.
		if ( timedOutProbe?.probe !== probe ) {
			timedOutProbe = { key: probeKey, probe, amounts: new Set() };
			warnWaitTimedOut(
				"Stripe's hidden Express Checkout Element",
				deadline
			);
			recheckWhenProbeSettles( probe );
		}
		timedOutProbe.amounts.add( amount );
		return null;
	}

	// The replaced element may have answered the express methods checked
	// earlier in this run, which now stay hidden; Blocks won't ask about
	// them again on its own. A replacement that runs out of time gets its
	// re-check above.
	if (
		isReplacingProbe &&
		Object.values( availablePaymentMethods ).some( Boolean )
	) {
		requestAvailabilityRecheck();
	}

	return probe.hasFailedToLoad() ? null : availablePaymentMethods;
}

/**
 * Checks which express payment methods are available on the current
 * device/browser. Resolves `null` when Stripe.js or the hidden element gave
 * no answer.
 */
async function runAvailabilityCheck(
	api: WCPayAPI,
	probeKey: string,
	amount: number,
	currency: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[]
): Promise< Partial< AvailablePaymentMethods > | null > {
	if ( ! cachedStripePromise ) {
		cachedStripePromise = api.loadStripeForExpressCheckout();
		stripeWaitDeadline = Date.now() + stripeJsSlowLoadMs;
	}
	// Another check may clear the cache while this one waits.
	const stripePromise = cachedStripePromise;

	let stripe: Stripe | typeof settleTimeout;
	try {
		// Blocks checks the express methods one after another, so they share
		// a single wait rather than each adding their own.
		stripe = await settleWithin(
			stripePromise,
			Math.max( 0, stripeWaitDeadline - Date.now() )
		);
	} catch {
		cachedStripePromise = null;
		probes = new Map();
		return null;
	}

	// Block checkout lists no payment method at all until every express
	// method's canMakePayment settles, so stop waiting. The cached promise is
	// kept: a later check (with no wait left) still picks up a Stripe that
	// has arrived since.
	if ( stripe === settleTimeout ) {
		recheckWhenStripeArrives( stripePromise );
		return null;
	}

	if ( ( stripe as unknown as { error: unknown } )?.error ) {
		cachedStripePromise = null;
		probes = new Map();
		return null;
	}

	return awaitProbeWithinDeadline(
		stripe,
		probeKey,
		amount,
		currency,
		setupFutureUsage,
		paymentMethodTypes
	);
}

type AvailabilityCheck =
	() => Promise< Partial< AvailablePaymentMethods > | null >;

// The contexts whose real check has answered or given up on this page view.
const realCheckRanFor = new Set< string >();
// The contexts whose real check is already waiting for the page to load.
const verificationScheduledFor = new Set< string >();

// A slow image or third-party script can hold `load` back. A wrong stored
// answer stays on the page no longer than this.
const verifyAtLatestMs = 4000;

function whenPageHasLoadedAndIdle( callback: () => void ) {
	let hasRun = false;
	const runOnce = () => {
		if ( ! hasRun ) {
			hasRun = true;
			callback();
		}
	};
	setTimeout( runOnce, verifyAtLatestMs );
	const afterIdle = () => {
		if ( typeof window.requestIdleCallback === 'function' ) {
			window.requestIdleCallback( runOnce, { timeout: 2000 } );
		} else {
			setTimeout( runOnce, 1 );
		}
	};
	if ( document.readyState === 'complete' ) {
		afterIdle();
	} else {
		window.addEventListener( 'load', afterIdle, { once: true } );
	}
}

/**
 * Runs the real check for a context answered from storage, once per page
 * view, after `load` or 4 s at the latest. After `load` the visible buttons'
 * Stripe frames are in the HTTP cache, so the check costs nothing on the way
 * to the payment form. When its answer differs, Blocks asks again and gets it.
 */
/**
 * Records the real check's answer for this page view: stored when there is
 * one, dropped when the check gave none (Stripe may be blocked on this device).
 */
function settleRealAnswer(
	context: string,
	answer: Partial< AvailablePaymentMethods > | null
) {
	realCheckRanFor.add( context );
	if ( answer ) {
		rememberAvailability( context, answer );
	} else {
		forgetAvailability( context );
	}
}

function verifyAfterPageLoad(
	context: string,
	remembered: WalletAvailability,
	run: AvailabilityCheck
) {
	if ( verificationScheduledFor.has( context ) ) {
		return;
	}
	verificationScheduledFor.add( context );

	whenPageHasLoadedAndIdle( async () => {
		const answer = await run().catch( () => null );
		settleRealAnswer( context, answer );
		const current = answer ?? {};
		if (
			WALLETS.some(
				( wallet ) =>
					Boolean( current[ wallet ] ) !== remembered[ wallet ]
			)
		) {
			// Tells how often a stored answer is wrong once it ships.
			recordUserEvent( 'express_remembered_wallets_mismatch', {
				reason: answer ? 'different' : 'no_answer',
			} );
			requestAvailabilityRecheck();
		}
	} );
}

/**
 * Answers from the answer an earlier page view stored, when there is a fresh
 * one for this context, and checks again after the page has loaded.
 *
 * Invariant: once the real check has answered or given up on this page view,
 * every later answer comes from `runAvailabilityCheck()`, unchanged. The
 * stored answer only changes what happens before that.
 */
async function checkAllExpressMethodsAvailability(
	api: WCPayAPI,
	amount: number,
	currency: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[]
): Promise< Partial< AvailablePaymentMethods > > {
	const probeKey = getProbeKey(
		amount,
		currency,
		'payment',
		setupFutureUsage,
		paymentMethodTypes
	);
	const run: AvailabilityCheck = () =>
		runAvailabilityCheck(
			api,
			probeKey,
			amount,
			currency,
			setupFutureUsage,
			paymentMethodTypes
		);
	const context = getRememberedAvailabilityContext( probeKey );
	if ( ! context ) {
		return ( await run() ) ?? {};
	}

	if ( ! realCheckRanFor.has( context ) ) {
		const remembered = readRememberedAvailability( context );
		if ( remembered ) {
			verifyAfterPageLoad( context, remembered, run );
			return remembered;
		}
	}

	const answer = await run();
	settleRealAnswer( context, answer );
	return answer ?? {};
}

/**
 * Checks if a specific express payment method is available.
 *
 * `enabledMethods` must come from the live cart, same as the button: the
 * page-load list can still hold a method the cart's current currency doesn't
 * support, which fails the whole check.
 */
export async function checkPaymentMethodIsAvailable(
	paymentMethod: PaymentMethod,
	cart: Cart,
	api: WCPayAPI,
	enabledMethods: string[]
): Promise< boolean > {
	// Guard against empty currency code during WooCommerce Blocks store
	// hydration. The cart store initialises with currency_code: '' before
	// server-side preloaded data is applied. Passing an empty string to
	// Stripe Elements throws. Returning false here lets WC Blocks
	// re-evaluate once the cart data (and currency) is properly loaded.
	if ( ! cart.cartTotals.currency_code ) {
		return false;
	}

	const totalPrice = getEffectiveTotalPrice( cart );

	// Use the live cart extension, same as the button. Page-load params can go
	// stale after the cart changes.
	const setupFutureUsage = resolveSetupFutureUsage( {
		extensions: cart.extensions,
	} );

	const availablePaymentMethods = await checkAllExpressMethodsAvailability(
		api,
		Number( totalPrice ),
		cart.cartTotals.currency_code.toLowerCase(),
		setupFutureUsage,
		getPaymentMethodTypes( enabledMethods )
	);

	return Boolean( availablePaymentMethods[ paymentMethod ] );
}
