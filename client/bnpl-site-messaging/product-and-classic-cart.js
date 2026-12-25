/* global jQuery */
// global wcpayStripeSiteMessaging

/**
 * Internal dependencies
 */
import { initializeBnplSiteMessaging } from './stripe-element';
import request from 'wcpay/checkout/utils/request';
import { buildAjaxURL } from 'wcpay/utils/express-checkout';

jQuery( function ( $ ) {
	/**
	 * Check for the existence of the `wcpayStripeSiteMessaging` variable on the window object.
	 * This variable holds the configuration for Stripe site messaging and contains the following keys:
	 *  - productId: The ID of the product.
	 *  - productVariations: Variations of the product.
	 *  - country: The country of the customer. Defaults to the store's country.
	 *  - publishableKey: The key used for Stripe's API calls.
	 *  - paymentMethods: Enabled BNPL payment methods.
	 *
	 * If this variable is not set, the script will exit early to prevent further execution.
	 */
	if (
		! window.wcpayStripeSiteMessaging ||
		window.wcpayStripeSiteMessaging.isCartBlock
	) {
		return;
	}

	const { shouldInitializePMME } = window.wcpayStripeSiteMessaging;

	if ( ! shouldInitializePMME ) {
		const paymentMessageContainer = document.getElementById(
			'payment-method-message'
		);
		paymentMessageContainer.style.setProperty( 'display', 'none' );
		return;
	}

	const { productVariations, productId, isCart } =
		window.wcpayStripeSiteMessaging;

	let baseProductAmount;
	let productCurrency;

	if ( ! isCart ) {
		const { amount, currency } = productVariations[ productId ];

		baseProductAmount = amount || 0;
		productCurrency = currency;
	}

	const QUANTITY_INPUT_SELECTOR = '.quantity input[type=number]';
	const SINGLE_VARIATION_SELECTOR = '.single_variation_wrap';
	const VARIATIONS_SELECTOR = '.variations';
	const RESET_VARIATIONS_SELECTOR = '.reset_variations';
	const VARIATION_ID_SELECTOR = 'input[name="variation_id"]';

	const quantityInput = $( QUANTITY_INPUT_SELECTOR );
	// Stripe.js may arrive after WooCommerce's first events (the default variation, an early cart update), so
	// the listeners below don't wait for the message. Until it exists, this stand-in keeps the last update
	// asked for, which the message gets when it arrives.
	let pendingMessageUpdate = null;
	let bnplPaymentMessageElement = {
		update: ( options ) => {
			pendingMessageUpdate = options;
		},
	};
	initializeBnplSiteMessaging().then( ( paymentMessageElement ) => {
		bnplPaymentMessageElement = paymentMessageElement;
		if ( pendingMessageUpdate ) {
			paymentMessageElement?.update( pendingMessageUpdate );
		}
	} );
	const hasVariations = Object.keys( productVariations ).length > 1;

	/**
	 * Safely parses a given value to an integer number.
	 * If the parsed value is NaN, the function returns 0.
	 *
	 * @param {string|number} value - The value to be parsed to integer number.
	 * @return {number} The parsed number, or 0 if the parsed value is NaN.
	 */
	const parseIntOrReturnZero = ( value ) => {
		const result = parseInt( value, 10 );
		return isNaN( result ) ? 0 : result;
	};

	// The last amount and currency sent to the message. WooCommerce reports a variation change twice (the
	// quantity `change` and `show_variation`), and each update makes Stripe fetch the message again.
	let lastMessageUpdate = null;

	/**
	 * Updates the BNPL payment message displayed on the page.
	 * The function takes an amount, a currency, and an optional quantity.
	 * If the amount is less than or equal to zero, or if the currency is not provided,
	 * the function will exit early without making updates.
	 *
	 * @param {number} amount       - The total amount for the BNPL message.
	 * @param {string} currency     - The currency code (e.g., 'USD', 'EUR') for the BNPL message.
	 * @param {number} [quantity=1] - The quantity of the product being purchased. Defaults to 1.
	 */
	const updateBnplPaymentMessage = async (
		amount,
		currency,
		quantity = 1
	) => {
		const totalAmount =
			parseIntOrReturnZero( amount ) * parseIntOrReturnZero( quantity );
		if ( totalAmount <= 0 || ! currency ) {
			return;
		}
		if (
			lastMessageUpdate?.amount === totalAmount &&
			lastMessageUpdate?.currency === currency
		) {
			return;
		}
		bnplPaymentMessageElement?.update( {
			amount: totalAmount,
			currency,
		} );
		// Set after the call, so an amount whose update failed is sent again, and without waiting in between:
		// "Clear" asks for the same amount several times in a row.
		lastMessageUpdate = { amount: totalAmount, currency };
	};

	/**
	 * Resets the BNPL payment message displayed on the page.
	 * The function updates the BNPL message using the global `baseProductAmount` and the current value
	 * from `quantityInput` by calling `updateBnplPaymentMessage`.
	 */
	const resetBnplPaymentMessage = () => {
		updateBnplPaymentMessage(
			baseProductAmount,
			productCurrency,
			quantityInput.val()
		);
	};

	const bnplGetCartTotal = () => {
		return request(
			buildAjaxURL(
				window.wcpayStripeSiteMessaging.wcAjaxUrl,
				'get_cart_total'
			),
			{
				security: window.wcpayStripeSiteMessaging.nonce.get_cart_total,
			}
		);
	};

	/**
	 * Whether any BNPL method accepts the price, answered from the amount ranges the page carries.
	 * It is the check `wcpay_check_bnpl_availability` runs, without a round trip per change.
	 *
	 * @param {number} price The price, in the smallest currency unit.
	 * @return {boolean|null} The answer, or null when the page carries no ranges (e.g. HTML cached before
	 *                        they were added), so the server has to answer.
	 */
	const isBnplAvailableFromRanges = ( price ) => {
		const { bnplAmountRanges } = window.wcpayStripeSiteMessaging;
		if ( ! Array.isArray( bnplAmountRanges ) ) {
			return null;
		}

		return bnplAmountRanges.some(
			( { min, max } ) => price >= min && price <= max
		);
	};

	const toggleBnplPaymentMessage = ( isAvailable ) => {
		if ( isAvailable ) {
			$( '#payment-method-message' ).slideDown();
		} else {
			$( '#payment-method-message' ).slideUp();
		}
	};

	const isBnplAvailable = ( price, currency, country ) => {
		return request(
			buildAjaxURL(
				window.wcpayStripeSiteMessaging.wcAjaxUrl,
				'check_bnpl_availability'
			),
			{
				security:
					window.wcpayStripeSiteMessaging.nonce.is_bnpl_available,
				price: price,
				currency: currency,
				country: country,
			}
		);
	};

	// Update BNPL message based on the quantity change
	quantityInput.on( 'change', async ( event ) => {
		// The cart's quantity inputs match the selector too, but there is no product amount to work with there.
		// The cart updates its message on `updated_cart_totals`.
		if ( isCart ) {
			return;
		}

		let amount = baseProductAmount;
		const variationId = $( VARIATION_ID_SELECTOR ).val();

		// If the product has variations, get the amount from the selected variation.
		if (
			hasVariations &&
			productVariations.hasOwnProperty( variationId )
		) {
			amount = productVariations[ variationId ]?.amount;
		}

		updateBnplPaymentMessage( amount, productCurrency, event.target.value );

		// Check if changes in quantity/price affect BNPL availability and show/hide BNPL messaging accordingly.
		const price = amount * event.target.value;
		const isAvailable = isBnplAvailableFromRanges( price );
		if ( isAvailable !== null ) {
			toggleBnplPaymentMessage( isAvailable );
			return;
		}

		try {
			const response = await isBnplAvailable(
				price,
				productCurrency,
				window.wcpayStripeSiteMessaging.country
			);
			toggleBnplPaymentMessage(
				response.success && response.data.is_available
			);
		} catch {
			// Do nothing.
		}
	} );

	// WooCommerce re-renders the message container with the cart totals, and the server puts the total on it.
	// The same container as last time means the totals were not re-rendered, so its total may be out of date.
	let cartTotalContainer = document.getElementById(
		'payment-method-message'
	);
	let latestCartUpdateId = 0;

	$( document.body ).on( 'updated_cart_totals', async () => {
		const updateId = ++latestCartUpdateId;
		const container = document.getElementById( 'payment-method-message' );
		const isRerendered = container !== cartTotalContainer;
		cartTotalContainer = container;
		const renderedCartTotal = isRerendered && container?.dataset.cartTotal;

		$( '#payment-method-message' ).before(
			'<div class="pmme-loading"></div>'
		);
		$( '#payment-method-message' ).hide();
		const cartTotal =
			renderedCartTotal || ( await bnplGetCartTotal() ).total;
		if ( updateId !== latestCartUpdateId ) {
			return;
		}

		// Emptying the cart removes the container without firing `updated_cart_totals`.
		if ( ! container?.isConnected ) {
			return;
		}

		window.wcpayStripeSiteMessaging.cartTotal = cartTotal;
		initializeBnplSiteMessaging().then( () => {
			setTimeout( () => {
				if ( updateId !== latestCartUpdateId ) {
					return;
				}

				$( '.pmme-loading' ).remove();
				$( '#payment-method-message' ).show();
				$( '#payment-method-message' ).addClass( 'pmme-updated' );
			}, 1000 );
		} );
	} );

	// Handle BNPL messaging for variable products.
	if ( hasVariations ) {
		// Update BNPL message based on product variation
		$( SINGLE_VARIATION_SELECTOR ).on(
			'show_variation',
			( event, variation ) => {
				if ( ! productVariations[ variation.variation_id ] ) {
					return;
				}

				updateBnplPaymentMessage(
					productVariations[ variation.variation_id ].amount,
					productCurrency,
					quantityInput.val()
				);
			}
		);

		// Reset BNPL message if variation is changed back to default
		$( VARIATIONS_SELECTOR ).on( 'change', ( event ) => {
			if ( event.target.value === '' ) {
				resetBnplPaymentMessage();
			}
		} );

		// Reset BNPL message on variations reset
		$( RESET_VARIATIONS_SELECTOR ).on( 'click', resetBnplPaymentMessage );
	}
} );
