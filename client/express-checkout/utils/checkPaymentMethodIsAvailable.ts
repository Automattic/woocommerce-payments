/**
 * External dependencies
 */
import { memoize } from 'lodash';
import type { MemoizedFunction } from 'lodash';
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
import type WCPayAPI from 'wcpay/checkout/api';
import { getExpressCheckoutData, type SetupFutureUsage } from '.';
import { resolveSetupFutureUsage } from './subscriptions';
import { transformPrice } from '../transformers/wc-to-stripe';
import {
	settleTimeout,
	stripeJsSlowLoadMs,
	settleWithin,
} from 'wcpay/checkout/utils/stripe-js-load';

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
 * no longer wanted.
 */
type AvailabilityProbe = Promise< Partial< AvailablePaymentMethods > > & {
	abandon: () => void;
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
	const useConfirmationToken =
		getExpressCheckoutData( 'flags' )?.isEceUsingConfirmationTokens ?? true;
	const isManualCaptureEnabled =
		getExpressCheckoutData( 'is_manual_capture' ) ?? false;

	let container: HTMLDivElement | null = null;
	let eceButton: StripeExpressCheckoutElement | null = null;
	// Stripe can still deliver an event queued before the element was removed.
	let isAbandoned = false;

	const probe = new Promise< Partial< AvailablePaymentMethods > >(
		( resolve ) => {
			try {
				container = document.createElement( 'div' );
				container.style.position = 'absolute';
				container.style.left = '-9999px';
				container.style.top = '-9999px';
				document.body.appendChild( container );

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
					availablePaymentMethods: Partial< AvailablePaymentMethods >
				) => {
					if ( isAbandoned ) {
						return;
					}
					eceButton?.unmount();
					container?.remove();
					resolve( availablePaymentMethods );
				};

				eceButton.on( 'ready', ( { availablePaymentMethods } ) =>
					settle( availablePaymentMethods || {} )
				);
				eceButton.on( 'loaderror', () => settle( {} ) );

				eceButton.mount( container );
			} catch {
				container?.remove();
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

	return Object.assign( probe, { abandon } );
}

// Module-level cache for the Stripe promise and memoized check.
let cachedStripePromise: Promise< Stripe > | null = null;
// When the express checks stop waiting for `cachedStripePromise`.
let stripeWaitDeadline = 0;
let memoizedCheck:
	| ( ( (
			_amount: number,
			_currency: string,
			_mode: string,
			_setupFutureUsage: SetupFutureUsage,
			_paymentMethodTypes: string[]
	  ) => AvailabilityProbe ) &
			MemoizedFunction )
	| null = null;
// When the express checks stop waiting for each hidden element, by memo key.
let probeWaitDeadlines = new Map< string, number >();
// The last check that ran out of time and is still waiting for its element.
let timedOutProbe: { key: string; probe: AvailabilityProbe } | null = null;
// The Stripe promise a re-check is already waiting on.
let recheckPendingFor: Promise< Stripe > | null = null;
// Hidden element checks a re-check is already waiting on.
const recheckPendingForProbes = new WeakSet< AvailabilityProbe >();

const getProbeKey = (
	amount: number,
	currency: string,
	mode: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[]
): string =>
	`${ amount }-${ currency }-${ mode }-${ setupFutureUsage }-${ paymentMethodTypes.join(
		','
	) }`;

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
	if ( recheckPendingForProbes.has( probe ) ) {
		return;
	}
	recheckPendingForProbes.add( probe );

	probe.then( ( availablePaymentMethods ) => {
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
function abandonTimedOutProbeUnless( currentKey: string ) {
	if ( ! timedOutProbe || timedOutProbe.key === currentKey ) {
		return;
	}
	timedOutProbe.probe.abandon();
	memoizedCheck?.cache.delete( timedOutProbe.key );
	probeWaitDeadlines.delete( timedOutProbe.key );
	timedOutProbe = null;
}

/**
 * Checks which express payment methods are available on the current device/browser.
 */
async function checkAllExpressMethodsAvailability(
	api: WCPayAPI,
	amount: number,
	currency: string,
	setupFutureUsage: SetupFutureUsage,
	paymentMethodTypes: string[],
	mode = 'payment'
): Promise< Partial< AvailablePaymentMethods > > {
	if ( ! cachedStripePromise ) {
		cachedStripePromise = api.loadStripeForExpressCheckout();
		stripeWaitDeadline = Date.now() + stripeJsSlowLoadMs;
	}

	let stripe: Stripe | typeof settleTimeout;
	try {
		// Blocks checks the express methods one after another, so they share
		// a single wait rather than each adding their own.
		stripe = await settleWithin(
			cachedStripePromise,
			Math.max( 0, stripeWaitDeadline - Date.now() )
		);
	} catch {
		cachedStripePromise = null;
		memoizedCheck = null;
		probeWaitDeadlines = new Map();
		return {};
	}

	// Block checkout lists no payment method at all until every express
	// method's canMakePayment settles, so stop waiting. The cached promise is
	// kept: a later check (with no wait left) still picks up a Stripe that
	// has arrived since.
	if ( stripe === settleTimeout ) {
		recheckWhenStripeArrives( cachedStripePromise );
		return {};
	}

	if ( ( stripe as unknown as { error: unknown } )?.error ) {
		cachedStripePromise = null;
		memoizedCheck = null;
		probeWaitDeadlines = new Map();
		return {};
	}

	if ( ! memoizedCheck ) {
		memoizedCheck = memoize(
			(
				// eslint-disable-next-line @typescript-eslint/naming-convention
				_amount: number,
				// eslint-disable-next-line @typescript-eslint/naming-convention
				_currency: string,
				// eslint-disable-next-line @typescript-eslint/naming-convention
				_mode: string,
				// eslint-disable-next-line @typescript-eslint/naming-convention
				_setupFutureUsage: SetupFutureUsage,
				// eslint-disable-next-line @typescript-eslint/naming-convention
				_paymentMethodTypes: string[]
			) =>
				checkAvailablePaymentMethods(
					stripe,
					_amount,
					_currency,
					_mode,
					_setupFutureUsage,
					_paymentMethodTypes
				),
			getProbeKey
		);
	}

	const probeKey = getProbeKey(
		amount,
		currency,
		mode,
		setupFutureUsage,
		paymentMethodTypes
	);
	abandonTimedOutProbeUnless( probeKey );
	if ( ! probeWaitDeadlines.has( probeKey ) ) {
		probeWaitDeadlines.set( probeKey, Date.now() + stripeJsSlowLoadMs );
	}

	const probe = memoizedCheck(
		amount,
		currency,
		mode,
		setupFutureUsage,
		paymentMethodTypes
	);

	// The hidden element reports neither `ready` nor `loaderror` when Stripe's
	// frames can't load (a `frame-src` CSP, or the frame pages failing). Stop
	// waiting for the same reason as for Stripe.js above; the checks for one
	// cart share the wait.
	const availablePaymentMethods = await settleWithin(
		probe,
		Math.max(
			0,
			( probeWaitDeadlines.get( probeKey ) as number ) - Date.now()
		)
	);

	// An overlapping run for another cart may have timed out meanwhile.
	abandonTimedOutProbeUnless( probeKey );

	if ( availablePaymentMethods === settleTimeout ) {
		timedOutProbe = { key: probeKey, probe };
		recheckWhenProbeSettles( probe );
		return {};
	}

	return availablePaymentMethods;
}

/**
 * Checks if a specific express payment method is available.
 * Delegates to checkAllExpressMethodsAvailability for the actual Stripe probe.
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
