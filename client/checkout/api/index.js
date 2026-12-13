/* global Stripe */

/**
 * Internal dependencies
 */
import { getConfig, getUPEConfig } from 'wcpay/utils/checkout';
import {
	getExpressCheckoutConfig,
	buildAjaxURL,
} from 'wcpay/utils/express-checkout';
import {
	assertStripeJsOrigin,
	isStripeJsReady,
} from '../utils/verify-stripe-origin';
import { markStripeJsWaitError } from '../utils/stripe-js-load';

/**
 * Handles generic connections to the server and Stripe.
 */
export default class WCPayAPI {
	/**
	 * Prepares the API.
	 *
	 * @param {Object}   options Options for the initialization.
	 * @param {Function} request A function to use for AJAX requests.
	 */
	constructor( options, request ) {
		this.options = options;
		this.stripe = null;
		this.stripePlatform = null;
		this.request = request;
	}

	createStripe( publishableKey, locale, accountId = '', betas = [] ) {
		// Every `new Stripe()` goes through here, including callers that skip getStripe().
		assertStripeJsOrigin();

		const options = {
			locale,
			developerTools: { assistant: { enabled: false } },
		};

		if ( accountId ) {
			options.stripeAccount = accountId;
		}
		if ( betas ) {
			options.betas = betas;
		}

		return new Stripe( publishableKey, options );
	}

	/**
	 * Overloaded method to get the Stripe object for UPE. Leverages the original getStripe method but before doing
	 * so, sets the forceNetworkSavedCards option to the proper value for the payment method type.
	 * forceNetworkSavedCards is currently the flag that among others determines whether or not to use the Stripe Platform on the checkout.
	 *
	 * @param {string} paymentMethodType The payment method type.
	 * @return {Object} The Stripe Object.
	 */
	async getStripeForUPE( paymentMethodType ) {
		this.options.forceNetworkSavedCards = getUPEConfig(
			'paymentMethodsConfig'
		)[ paymentMethodType ].forceNetworkSavedCards;
		return this.getStripe();
	}

	async getStripe( forceAccountRequest = false ) {
		await this.waitForStripe();
		return this.__getStripe( forceAccountRequest );
	}

	/**
	 * Resolves once Stripe.js has defined `window.Stripe`. The Stripe.js tag can be `async`
	 * (or delayed by an optimizer), so this bundle may run before it.
	 *
	 * @return {Promise<void>} Resolves when `window.Stripe` can be used.
	 */
	async waitForStripe() {
		try {
			// Fail now on a foreign `src` rather than wait for a `window.Stripe` that may
			// never load. A missing `src` is waited for: an optimizer may restore it.
			assertStripeJsOrigin( { allowNoSrc: true } );

			const maxWaitTime = 600 * 1000; // 600 seconds
			const waitInterval = 100;
			let currentWaitTime = 0;
			while ( ! isStripeJsReady() ) {
				await new Promise( ( resolve ) =>
					setTimeout( resolve, waitInterval )
				);
				currentWaitTime += waitInterval;
				if ( currentWaitTime > maxWaitTime ) {
					assertStripeJsOrigin();
					throw new Error( 'Stripe object not found' );
				}
			}
		} catch ( error ) {
			throw markStripeJsWaitError( error );
		}
	}

	/**
	 * Returns the Stripe instance for the current options, shared with the other
	 * WooPayments scripts on the page (see getSharedStripe()).
	 *
	 * @param {boolean} forceAccountRequest True to instantiate the Stripe object with the merchant's account key.
	 * @return {Object} The Stripe Object.
	 */
	__getStripe( forceAccountRequest = false ) {
		const {
			publishableKey,
			accountId,
			forceNetworkSavedCards,
			locale,
			isStripeLinkEnabled,
		} = this.options;

		if ( forceNetworkSavedCards && ! forceAccountRequest ) {
			if ( ! this.stripePlatform ) {
				this.stripePlatform = this.getSharedStripe(
					publishableKey,
					locale
				);
			}
			return this.stripePlatform;
		}

		if ( ! this.stripe ) {
			let betas = [ 'card_country_event_beta_1' ];
			// Nothing calls `linkAutofillModal()`, so the beta does nothing. On a dated
			// release (Dahlia, or Clover from WC Stripe), Stripe.js would send it as an
			// extra version header we haven't tested. Read the loaded release rather than
			// our flag: WC Stripe can register the `stripe` handle first and load its own.
			const isStripeJsV3 = window.Stripe.version === 3;
			if ( isStripeLinkEnabled && isStripeJsV3 ) {
				// https://stripe.com/docs/payments/link/autofill-modal
				betas = betas.concat( [ 'link_autofill_modal_beta_1' ] );
			}

			this.stripe = this.getSharedStripe(
				publishableKey,
				locale,
				accountId,
				betas
			);
		}
		return this.stripe;
	}

	/**
	 * Returns the page's Stripe instance for these options, creating it on first use.
	 *
	 * Every WooPayments bundle on a page (classic or blocks checkout, express checkout,
	 * BNPL messaging) builds its own `WCPayAPI`. Each Stripe instance boots its own
	 * controller iframe, so instances with identical options are shared through a
	 * registry on `window`, which all bundles see.
	 *
	 * @param {string} publishableKey The publishable key.
	 * @param {string} locale         The locale.
	 * @param {string} accountId      The connected account ID, if any.
	 * @param {Array}  betas          The Stripe.js betas.
	 * @return {Object} The Stripe object.
	 */
	getSharedStripe( publishableKey, locale, accountId = '', betas = [] ) {
		// Not `??=`: a value of another shape, left by a cached bundle of another
		// WooPayments version or by another script, would make `.get()` throw.
		if ( ! ( window.wcpayStripeInstances instanceof Map ) ) {
			window.wcpayStripeInstances = new Map();
		}
		const key = JSON.stringify( [
			publishableKey,
			locale,
			accountId,
			betas,
		] );
		const shared = window.wcpayStripeInstances.get( key );
		// An instance made by an earlier `window.Stripe` (replaced by another Stripe.js) is not reused.
		if ( shared && shared.StripeConstructor === window.Stripe ) {
			assertStripeJsOrigin();
			return shared.instance;
		}

		// createStripe() runs the same origin check before constructing.
		const instance = this.createStripe(
			publishableKey,
			locale,
			accountId,
			betas
		);
		window.wcpayStripeInstances.set( key, {
			StripeConstructor: window.Stripe,
			instance,
		} );
		return instance;
	}

	/**
	 * Load Stripe for Express Checkout with the merchant’s connected account.
	 *
	 * @return {Promise} Promise with the Stripe object or an error.
	 */
	async loadStripeForExpressCheckout() {
		// Force Stripe to be loaded with the connected account.
		try {
			// `await` so getStripe()'s async rejection (e.g. the window.Stripe
			// timeout) is caught here and returned as `{ error }`.
			return await this.getStripe( true );
		} catch ( error ) {
			// In order to avoid showing console error publicly to users,
			// we resolve instead of rejecting when there is an error.
			return { error };
		}
	}

	/**
	 * Extracts the details about a payment intent from the redirect URL,
	 * and displays the intent confirmation modal (if needed).
	 *
	 * @param {string}  redirectUrl             The redirect URL, returned from the server.
	 * @param {boolean} shouldSavePaymentMethod Whether the payment method should be saved.
	 * @param {boolean} usedIsolatedCart        Whether the order used a separate product-page cart.
	 * @return {Promise<string>|boolean} A redirect URL on success, or `true` if no confirmation is needed.
	 */
	confirmIntent(
		redirectUrl,
		shouldSavePaymentMethod = false,
		usedIsolatedCart = false
	) {
		// The `confirmationToken` group is optional, it's needed for `SetupIntent`s through the ECE.
		// Format: #wcpay-confirm-{si|pi}:{orderId}:{clientSecret}:{nonce}[:{confirmationToken}]
		const partials = redirectUrl.match(
			/#wcpay-confirm-(pi|si):([^:]+):([^:]+):([^:]+)(?::(.+))?$/
		);

		if ( ! partials ) {
			return true;
		}

		const isSetupIntent = partials[ 1 ] === 'si';
		const orderId = partials[ 2 ];
		const clientSecret = partials[ 3 ];
		const nonce = partials[ 4 ];
		const confirmationToken = partials[ 5 ] || null;

		const confirmPaymentOrSetup = async () => {
			const { locale, publishableKey } = this.options;
			const accountIdForIntentConfirmation = getConfig(
				'accountIdForIntentConfirmation'
			);

			if ( isSetupIntent ) {
				// Setup intents are created on the connected account, so we need to use
				// the connected account Stripe instance to handle the next action.
				const stripeForSetupIntent = await this.getStripe( true );

				// For `SetupIntent`s with a confirmation token, use confirmSetup()
				// to confirm the intent with the token. This is required because
				// `SetupIntent`s created without a payment method need the confirmation
				// token passed during the `confirm` step.
				if ( confirmationToken ) {
					return stripeForSetupIntent.confirmSetup( {
						clientSecret: clientSecret,
						confirmParams: {
							confirmation_token: confirmationToken,
						},
						redirect: 'if_required',
					} );
				}

				// For regular `SetupIntent`s (already confirmed), just handle any next action.
				return stripeForSetupIntent.handleNextAction( {
					clientSecret: clientSecret,
				} );
			}

			// For woopay we need the capability to switch up the account ID specifically for
			// the intent confirmation step, that's why we create a new instance of the Stripe JS here.
			if ( accountIdForIntentConfirmation ) {
				// This instance skips getStripe(), so wait for Stripe.js here.
				await this.waitForStripe();
				return this.createStripe(
					publishableKey,
					locale,
					accountIdForIntentConfirmation
				).confirmCardPayment( clientSecret );
			}

			// When not dealing with a setup intent or woopay we need to force an account
			// specific request in Stripe.
			const stripeWithForcedAccountRequest = await this.getStripe( true );
			return stripeWithForcedAccountRequest.handleNextAction( {
				clientSecret: clientSecret,
			} );
		};

		return (
			confirmPaymentOrSetup()
				// ToDo: Switch to an async function once it works with webpack.
				.then( ( result ) => {
					let paymentError = null;
					if ( result.paymentIntent?.last_payment_error ) {
						paymentError = {
							message:
								result.paymentIntent.last_payment_error.message,
						};
					}
					// If a wallet iframe is closed, Stripe doesn't throw an error, but the intent status will be requires_action.
					if ( result.paymentIntent?.status === 'requires_action' ) {
						paymentError = {
							message: 'Payment requires additional action.',
						};
					}

					const intentId =
						( result.paymentIntent && result.paymentIntent.id ) ||
						( result.setupIntent && result.setupIntent.id ) ||
						( result.error &&
							result.error.payment_intent &&
							result.error.payment_intent.id ) ||
						( result.error.setup_intent &&
							result.error.setup_intent.id );

					// In case this is being called via payment request button from a product page,
					// the getConfig function won't work, so fallback to getExpressCheckoutConfig.
					const ajaxUrl =
						getExpressCheckoutConfig( 'ajax_url' ) ??
						getConfig( 'ajaxUrl' );

					const isChangingPayment = getConfig( 'isChangingPayment' );

					const ajaxCall = this.request( ajaxUrl, {
						action: 'update_order_status',
						order_id: orderId,
						// Update the current order status nonce with the new one to ensure that the update
						// order status call works when a guest user creates an account during checkout.
						_ajax_nonce: nonce,
						intent_id: intentId,
						...( usedIsolatedCart && { wcpay_isolated_cart: '1' } ),
						should_save_payment_method: shouldSavePaymentMethod
							? 'true'
							: 'false',
						is_changing_payment: isChangingPayment
							? 'true'
							: 'false',
					} );

					return [ ajaxCall, paymentError, result.error ];
				} )
				.then( ( [ verificationCall, paymentError, resultError ] ) => {
					if ( resultError ) {
						throw resultError;
					}

					return verificationCall.then( ( response ) => {
						const result =
							typeof response === 'string'
								? JSON.parse( response )
								: response;

						if ( result.error ) {
							throw result.error;
						}

						if ( paymentError ) {
							throw paymentError;
						}

						return result.return_url;
					} );
				} )
		);
	}

	/**
	 * Sets up an intent based on a payment method.
	 *
	 * @param {string} paymentMethodId The ID of the payment method.
	 * @param {string} fingerprint     User fingerprint for fraud prevention.
	 * @return {Promise} The final promise for the request to the server.
	 */
	async setupIntent( paymentMethodId, fingerprint = '' ) {
		const response = await this.request( getConfig( 'ajaxUrl' ), {
			action: 'create_setup_intent',
			'wcpay-payment-method': paymentMethodId,
			_ajax_nonce: getConfig( 'createSetupIntentNonce' ),
			'wcpay-fraud-prevention-token':
				window.wcpayFraudPreventionToken ?? '',
			'wcpay-fingerprint': fingerprint,
		} );

		if ( ! response.success ) {
			throw response.data.error;
		}

		if ( response.data.status === 'succeeded' ) {
			// No need for further authentication.
			return response.data;
		}

		const stripe = await this.getStripe();

		const confirmedSetupIntent = await stripe.confirmCardSetup(
			response.data.client_secret
		);

		const { setupIntent, error } = confirmedSetupIntent;
		if ( error ) {
			throw error;
		}

		return setupIntent;
	}

	expressCheckoutAddToCart( productData ) {
		const wcAjaxUrl = getConfig( 'wcAjaxUrl' );
		const addToCartNonce = getConfig( 'addToCartNonce' );

		return this.request( buildAjaxURL( wcAjaxUrl, 'add_to_cart' ), {
			security: addToCartNonce,
			...productData,
		} );
	}
}
