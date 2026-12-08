/**
 * External dependencies
 */
import { memoize } from 'lodash';
import { applyFilters } from '@wordpress/hooks';
import { dispatch } from '@wordpress/data';
import type { Stripe, AvailablePaymentMethods } from '@stripe/stripe-js';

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
): Promise< Partial< AvailablePaymentMethods > > {
	const useConfirmationToken =
		getExpressCheckoutData( 'flags' )?.isEceUsingConfirmationTokens ?? true;
	const isManualCaptureEnabled =
		getExpressCheckoutData( 'is_manual_capture' ) ?? false;

	let container: HTMLDivElement | null = null;

	return new Promise( ( resolve ) => {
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

			const eceButton = elements.create( 'expressCheckout', {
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

			eceButton.on( 'ready', ( { availablePaymentMethods } ) => {
				eceButton.unmount();
				container?.remove();
				resolve( availablePaymentMethods || {} );
			} );

			eceButton.on( 'loaderror', () => {
				eceButton.unmount();
				container?.remove();
				resolve( {} );
			} );

			eceButton.mount( container );
		} catch {
			container?.remove();
			resolve( {} );
		}
	} );
}

// Module-level cache for the Stripe promise and memoized check.
let cachedStripePromise: Promise< Stripe > | null = null;
// When the express checks stop waiting for `cachedStripePromise`.
let stripeWaitDeadline = 0;
let memoizedCheck:
	| ( (
			_amount: number,
			_currency: string,
			_mode: string,
			_setupFutureUsage: SetupFutureUsage,
			_paymentMethodTypes: string[]
	  ) => Promise< Partial< AvailablePaymentMethods > > )
	| null = null;
// The Stripe promise a re-check is already waiting on.
let recheckPendingFor: Promise< Stripe > | null = null;

/**
 * Blocks re-runs canMakePayment only when the cart changes, so express
 * buttons hidden after the wait would stay hidden even once a consent banner
 * or script optimizer releases Stripe.js. When it arrives, ask Blocks to check
 * again. The action is internal to WooCommerce Blocks: without it the buttons
 * just stay hidden until the next cart change.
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
			const paymentStore = dispatch( 'wc/store/payment' ) as
				| {
						// WooCommerce Blocks owns this name.
						// eslint-disable-next-line @typescript-eslint/naming-convention
						__internalUpdateAvailablePaymentMethods?: () => void;
				  }
				| undefined;
			paymentStore?.__internalUpdateAvailablePaymentMethods?.();
		},
		() => undefined
	);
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
				`${ _amount }-${ _currency }-${ _mode }-${ _setupFutureUsage }-${ _paymentMethodTypes.join(
					','
				) }`
		);
	}

	return memoizedCheck(
		amount,
		currency,
		mode,
		setupFutureUsage,
		paymentMethodTypes
	);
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

/**
 * Resets module-level caches. Only for testing.
 */
// eslint-disable-next-line @typescript-eslint/naming-convention
export function _resetForTesting(): void {
	cachedStripePromise = null;
	memoizedCheck = null;
	recheckPendingFor = null;
}
