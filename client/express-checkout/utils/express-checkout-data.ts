interface MyWindow extends Window {
	wcpayExpressCheckoutParams: WCPayExpressCheckoutParams;
}

declare let window: MyWindow;

/**
 * Stripe setupFutureUsage for express checkout ConfirmationTokens.
 */
export type SetupFutureUsage = 'off_session' | null;

/**
 * An /incomplete/ representation of the data that is loaded into the frontend for the Express Checkout.
 */
export interface WCPayExpressCheckoutParams {
	ajax_url: string;

	/**
	 * Express Checkout Button style configuration.
	 */
	button: {
		type: string;
		theme: string;
		height: string;
		locale: string;
		branded_type: string;
		radius: number;
	};

	/**
	 * Indicates in which context the button is being displayed.
	 */
	button_context: 'checkout' | 'cart' | 'product' | 'pay_for_order';
	checkout: {
		country_code: string;
		currency_code: string;
		needs_payer_phone: boolean;
		needs_shipping: boolean;
		currency_decimals: number;
		stripe_minor_unit: number;
	};

	has_subscription?: boolean;

	/**
	 * The `setup_future_usage` the ConfirmationToken must be minted with, computed
	 * server-side. Used on the product page (no Store API cart yet) and pay-for-order
	 * (order API, which does not carry the cart `wcpay` extension). Cart and checkout
	 * read it from the live cart response instead.
	 */
	setup_future_usage?: SetupFutureUsage;

	/**
	 * The cart total the cart or checkout page was rendered with, in Stripe's
	 * minor units. `wp_localize_script()` prints it as a string, and as `null`
	 * on other pages.
	 */
	cart_total?: string | null;

	is_manual_capture?: boolean;

	/**
	 * Indicates whether the page has a Cart or Checkout Block on it.
	 */
	has_block: boolean;

	nonce: {
		add_to_cart: string;
		checkout: string;
		empty_cart: string;
		get_cart_details: string;
		get_selected_product_data: string;
		pay_for_order: string;
		platform_tracker: string;
		shipping: string;
		update_shipping: string;
		tokenized_cart_nonce: string;
		tokenized_cart_session_nonce: string;
		store_api_nonce: string;
	};

	/**
	 * Product specific options.
	 */
	product: {
		needs_shipping: boolean;
		currency: string;
		product_type: string;
		shippingOptions: {
			id: string;
			label: string;
			detail: string;
			amount: number;
		};
	};

	/**
	 * Settings for the user authentication dialog and redirection.
	 */
	login_confirmation: { message: string; redirect_url: string } | false;

	stripe: {
		accountId: string;
		locale: string;
		publishableKey: string;
	};
	total_label: string;
	wc_ajax_url: string;

	/**
	 * The available express checkout methods for the current page context.
	 * Filtered by location, the merchant's settings, and the currency at the
	 * time the page was rendered — so it can go stale if the currency changes.
	 */
	enabled_methods: Array< 'payment_request' | 'amazon_pay' >;

	/**
	 * The methods the merchant enabled at the current page's location, straight
	 * from the location settings — no currency or availability gating. Used to
	 * re-apply location gating to the location-blind cart Store API method list.
	 */
	methods_enabled_at_location: Array< 'payment_request' | 'amazon_pay' >;
	flags: {
		isEceUsingConfirmationTokens: boolean;
		isWalletAvailabilityRemembered?: boolean;
	};
}

declare global {
	interface Window {
		wcpayExpressCheckoutParams?: WCPayExpressCheckoutParams;
	}
}

export const getExpressCheckoutData = <
	K extends keyof WCPayExpressCheckoutParams,
>(
	key: K
) => {
	if ( typeof window.wcpayExpressCheckoutParams !== 'undefined' ) {
		return window.wcpayExpressCheckoutParams[ key ] ?? null;
	}

	if ( typeof window.wc?.wcSettings !== 'undefined' ) {
		return window.wc.wcSettings.getSetting( 'ece_data' )?.[ key ] ?? null;
	}

	return null;
};

/**
 * Re-applies location gating to the cart's express method list.
 *
 * The cart Store API extension is currency-fresh but location-blind, so on its
 * own it can surface a method the merchant disabled on the current page.
 * Intersecting with the raw, currency-independent location allow-list keeps
 * location gating intact without falling back on the currency-stale
 * `enabled_methods`.
 *
 * @param cartMethods Methods from the cart Store API extension.
 * @return The methods enabled at the current location.
 */
export const filterCartMethodsByLocation = (
	cartMethods: string[]
): string[] => {
	const locationAllowed: string[] =
		getExpressCheckoutData( 'methods_enabled_at_location' ) ?? [];

	return cartMethods.filter( ( method ) =>
		locationAllowed.includes( method )
	);
};
