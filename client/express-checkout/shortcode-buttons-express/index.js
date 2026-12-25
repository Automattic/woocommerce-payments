/* global jQuery, wcpayExpressCheckoutParams */
/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { speak } from '@wordpress/a11y';
import {
	addAction,
	removeAction,
	applyFilters,
	doAction,
	didAction,
} from '@wordpress/hooks';

/**
 * Internal dependencies
 */
import WCPayAPI from '../../checkout/api';
import './express-checkout-buttons.scss';
import './compatibility/wc-deposits';
import '../compatibility/wc-order-attribution';
import './compatibility/wc-product-page';
import './compatibility/wc-product-bundles';
import '../compatibility/wc-subscriptions';
import '../compatibility/wcpbc-currency';
import '../compatibility/mccy-async-currency';
import {
	getExpressCheckoutButtonAppearance,
	getExpressCheckoutButtonStyleSettings,
	getExpressCheckoutData,
	displayLoginConfirmation,
	filterCartMethodsByLocation,
} from '../utils';
import { splitAmazonPayFromWallets } from '../utils/payment-method-overrides';
import { resolveExpressCheckoutCurrency } from '../utils/resolve-currency';
import { getResolvedCurrency } from '../utils/resolved-currency-cache';
import { rememberElementCurrency } from '../utils/element-currency-cache';
import {
	resolveSetupFutureUsage,
	getLocalizedSetupFutureUsage,
} from '../utils/subscriptions';
import {
	onAbortPaymentHandler,
	onCancelHandler,
	onClickHandler,
	onCompletePaymentHandler,
	onConfirmHandler,
	onReadyHandler,
	shippingAddressChangeHandler,
	shippingRateChangeHandler,
	setCartApiHandler,
	getCartApiHandler,
} from '../event-handlers';
import ExpressCheckoutOrderApi from '../order-api';
import ExpressCheckoutCartApi from '../cart-api';
import { getConfig } from 'wcpay/utils/checkout';
import expressCheckoutButtonUi from './button-ui';
import debounce from './debounce';
import {
	transformCartDataForDisplayItems,
	transformCartDataForShippingRates,
	transformPrice,
} from '../transformers/wc-to-stripe';
import {
	isAddToCartBlocked,
	isVariationUnavailable,
} from 'wcpay/utils/wc-product-page-selectors';

let cachedCartData = null;
// Forced refreshes are numbered so that a slower, superseded one never publishes
// its cart data, remounts Elements, or lifts the overlay over a newer one.
let latestForcedRefreshId = 0;

// The overlay says nothing to screen-reader users, so a rejected tap is announced.
// Leading-edge debounce: one announcement per burst of taps.
const announceRefreshInProgress = debounce(
	1000,
	() =>
		speak(
			__(
				'Updating payment details. Please try again in a moment.',
				'woocommerce-payments'
			),
			'assertive'
		),
	true
);

const fetchNewCartData = async () => {
	if ( getExpressCheckoutData( 'button_context' ) !== 'product' ) {
		return await getCartApiHandler().getCart();
	}

	// creating a new cart and clearing it afterward,
	// to avoid scenarios where the stock for a product with limited (or low) availability is added to the cart,
	// preventing other customers from purchasing.
	const temporaryCart = new ExpressCheckoutCartApi();
	temporaryCart.useSeparateCart();
	temporaryCart.deleteAfterRequest();

	return await temporaryCart.addProductToCart();
};

const getTotalAmount = () => {
	if ( cachedCartData ) {
		// Apply filter to allow modifications (e.g., for trial subscriptions)
		return applyFilters(
			'wcpay.express-checkout.total-amount',
			transformPrice(
				parseInt( cachedCartData.totals.total_price, 10 ) -
					parseInt( cachedCartData.totals.total_refund || 0, 10 ),
				cachedCartData.totals
			),
			cachedCartData
		);
	}

	if (
		getExpressCheckoutData( 'button_context' ) === 'product' &&
		getExpressCheckoutData( 'product' )
	) {
		return getExpressCheckoutData( 'product' )?.total.amount;
	}
};

const hasOnClickOptions = () =>
	Boolean(
		cachedCartData ||
		( getExpressCheckoutData( 'button_context' ) === 'product' &&
			getExpressCheckoutData( 'product' ) )
	);

const getOnClickOptions = () => {
	if ( ! hasOnClickOptions() ) {
		return;
	}

	if ( cachedCartData ) {
		return {
			// pay-for-order should never display the shipping selection.
			shippingAddressRequired:
				getExpressCheckoutData( 'button_context' ) !==
					'pay_for_order' && cachedCartData.needs_shipping,
			shippingRates: transformCartDataForShippingRates( cachedCartData ),
			phoneNumberRequired:
				getExpressCheckoutData( 'checkout' )?.needs_payer_phone ??
				false,
			lineItems: transformCartDataForDisplayItems( cachedCartData ),
		};
	}

	const product = getExpressCheckoutData( 'product' );
	return {
		shippingAddressRequired: product.needs_shipping ?? false,
		phoneNumberRequired:
			getExpressCheckoutData( 'checkout' )?.needs_payer_phone ?? false,
		lineItems: ( product.displayItems ?? [] ).map(
			( { label, amount } ) => ( {
				name: label,
				amount,
			} )
		),
	};
};

// One Stripe Elements instance per mounted Express Checkout Element.
let mountedElements = [];
let destroyMountedElement = null;
// The mounted button, kept so a cart refresh that changes only the amount
// updates it instead of building new Elements groups, Elements and wallet
// iframes (a new `elements/sessions` call, the Amazon Pay button, ~30
// requests on every classic checkout address change).
let mountedButton = null;
// The button in the row. Unlike `mountedButton` it is kept when a refresh may no
// longer reuse it: it is still the one a product page change shows again.
let latestButton = null;
// The classic cart or checkout button being mounted from the cart total the page
// was rendered with. `init()` waits for it, so the first build from cart data
// updates the button in place and the page's total never lands after the cart's.
let earlyMount = null;
// How long an in-place amount update may take before the button is rebuilt
// instead, so a missing `update-end` can't hold the button's overlay forever.
const AMOUNT_UPDATE_TIMEOUT_MS = 10000;

/**
 * Updates the amount of one Elements group and waits until Stripe applied it.
 *
 * @param {Object} group  The group: its Elements and its `update-end` callback.
 * @param {number} amount The new amount.
 * @return {Promise} Resolves once Stripe applied the amount, rejects when it failed.
 */
const updateGroupAmount = ( group, amount ) =>
	new Promise( ( resolve, reject ) => {
		const update = group.elements.update( { amount } );
		if ( typeof update?.then !== 'function' ) {
			// Stripe.js v3 returns nothing and reports `update-end` on the
			// group (subscribed when the group was built).
			group.onUpdateEnd = resolve;
			return;
		}
		// `dahlia` returns a promise, and resolves it with the error when the
		// update fails. It reports `update-end` too, which is left out: the
		// event of one update could arrive during the next.
		update.then(
			( result ) => ( result?.error ? reject() : resolve() ),
			reject
		);
	} );

/**
 * Updates the amount of every Elements group of a mounted button and waits until Stripe applied it.
 *
 * Only one update runs per button: callers wait for `button.pendingUpdate` first.
 * The amount is recorded once Stripe applied it to every group, so a refresh
 * that compares against it never skips an update that is still in flight.
 *
 * @param {Object} button The mounted button.
 * @param {number} amount The new amount.
 * @return {Promise<boolean>} Whether Stripe applied the amount; never rejects.
 */
const updateMountedAmount = ( button, amount ) => {
	let timeoutId;
	button.pendingUpdate = new Promise( ( resolve, reject ) => {
		timeoutId = setTimeout( reject, AMOUNT_UPDATE_TIMEOUT_MS );
		Promise.all(
			button.groups.map( ( group ) => updateGroupAmount( group, amount ) )
		).then( resolve, reject );
	} )
		.then(
			() => {
				button.amount = amount;
				return true;
			},
			() => {
				// Its late completion could carry any amount asked of the groups,
				// so no later refresh may reuse it.
				if ( mountedButton === button ) {
					mountedButton = null;
				}
				return false;
			}
		)
		.finally( () => {
			clearTimeout( timeoutId );
			button.groups.forEach( ( group ) => {
				group.onUpdateEnd = null;
			} );
			button.pendingUpdate = null;
		} );

	return button.pendingUpdate;
};

/**
 * Shows a button once Stripe found a wallet for it and, when it waits for cart
 * data, that data stands behind its amount: whichever comes last.
 *
 * @param {?Object} button The button, if the row has one.
 */
const showButtonIfReady = ( button ) => {
	if ( ! button?.hasPaymentMethods || button.awaitsCartData ) {
		return;
	}

	expressCheckoutButtonUi.showContainer();
	expressCheckoutButtonUi.getButtonSeparator().show();

	// The button load is recorded when the shopper first sees the button, so
	// never for one an ineligible cart or a failed cart fetch keeps hidden.
	// One event per Elements group, each with its own wallets.
	button.pendingReadyParams.splice( 0 ).forEach( onReadyHandler );
};

/**
 * Closes the row once Stripe has no wallet for its button, or could not load
 * it. Shown for the button before, the row would stay open and empty at the
 * button's height.
 *
 * @param {Object} button The button Stripe reported on.
 */
const closeRowWithoutWallet = ( button ) => {
	// A late report from a replaced button says nothing about the one in the row.
	if ( latestButton !== button ) {
		return;
	}

	expressCheckoutButtonUi.hideContainer();

	// The WooPay button keeps its separator.
	if ( ! document.getElementById( 'wcpay-woopay-button' ) ) {
		expressCheckoutButtonUi.getButtonSeparator().hide();
	}
};

jQuery( ( $ ) => {
	// Don't load if blocks checkout is being loaded.
	if (
		getExpressCheckoutData( 'has_block' ) &&
		getExpressCheckoutData( 'button_context' ) !== 'pay_for_order'
	) {
		return;
	}

	const publishableKey = getExpressCheckoutData( 'stripe' ).publishableKey;

	if ( ! publishableKey ) {
		// If no configuration is present, probably this is not the checkout page.
		return;
	}

	const api = new WCPayAPI(
		{
			publishableKey,
			accountId: getExpressCheckoutData( 'stripe' ).accountId,
			locale: getExpressCheckoutData( 'stripe' ).locale,
		},
		// A promise-based interface to jQuery.post.
		( url, args ) => {
			return new Promise( ( resolve, reject ) => {
				jQuery.post( url, args ).then( resolve ).fail( reject );
			} );
		}
	);

	if ( getExpressCheckoutData( 'button_context' ) === 'pay_for_order' ) {
		setCartApiHandler(
			new ExpressCheckoutOrderApi( {
				orderId: getConfig( 'order_id' ),
				key: getConfig( 'key' ),
				billingEmail: getConfig( 'billing_email' ),
			} )
		);
	}

	expressCheckoutButtonUi.init( {
		elementId: '#wcpay-express-checkout-element',
		$separator: jQuery( '#wcpay-express-checkout-button-separator' ),
	} );

	/**
	 * Object to handle Stripe payment forms.
	 */
	const wcpayECE = {
		/**
		 * Abort the payment and display error messages.
		 *
		 * @param {string} message Error message to display.
		 */
		abortPayment: ( message ) => {
			onAbortPaymentHandler();

			$( '.woocommerce-error' ).remove();

			const $container = $( '.woocommerce-notices-wrapper' ).first();

			if ( $container.length ) {
				$container.append(
					$( '<div class="woocommerce-error" />' ).text( message )
				);

				$( 'html, body' ).animate(
					{
						scrollTop: $container
							.find( '.woocommerce-error' )
							.offset().top,
					},
					600
				);
			}
		},

		/**
		 * Complete payment.
		 *
		 * @param {string} url Order thank you page URL.
		 */
		completePayment: ( url ) => {
			onCompletePaymentHandler();
			window.location = url;
		},

		/**
		 * Starts the Express Checkout Element
		 *
		 * @param {Object} creationOptions ECE initialization options.
		 */
		startExpressCheckoutElement: async ( creationOptions ) => {
			const { isSuperseded = () => false, awaitsCartData = false } =
				creationOptions;
			const stripe = await api.getStripe();

			if ( isSuperseded() ) {
				return;
			}

			const useConfirmationToken =
				getExpressCheckoutData( 'flags' )
					?.isEceUsingConfirmationTokens ?? true;
			const isManualCaptureEnabled =
				getExpressCheckoutData( 'is_manual_capture' ) ?? false;
			const { setupFutureUsage } = creationOptions;

			// Build the payment method types array based on enabled methods.
			// This array is sent to the server to ensure PaymentIntent uses matching types.
			// `creationOptions.enabledMethods` overrides the localized list
			// when the init flow re-evaluated against the resolved currency.
			const enabledMethods =
				creationOptions.enabledMethods ??
				getExpressCheckoutData( 'enabled_methods' ) ??
				[];
			const paymentMethodTypes = [
				enabledMethods.includes( 'payment_request' ) && 'card',
				enabledMethods.includes( 'amazon_pay' ) && 'amazon_pay',
			].filter( Boolean );

			// The cart options a kept button doesn't follow by updating its
			// amount. `elements.update()` could change them, but the wallets
			// are chosen when the button mounts, so a change to the currency,
			// the payment method types or the saved-payment-method need still
			// gets new groups. The other options (confirmation tokens, capture
			// method, appearance, locale, button style) are fixed until the
			// page reloads.
			const elementsKey = JSON.stringify( [
				creationOptions.currency,
				paymentMethodTypes,
				setupFutureUsage ?? null,
			] );

			if (
				await wcpayECE.updateMountedButton(
					elementsKey,
					creationOptions.total,
					isSuperseded
				)
			) {
				return;
			}

			if ( isSuperseded() ) {
				return;
			}

			destroyMountedElement?.();

			// https://docs.stripe.com/js/elements_object/create_without_intent
			const elementsOptions = {
				mode: 'payment',
				amount: creationOptions.total,
				currency: rememberElementCurrency( creationOptions.currency ),
				...( useConfirmationToken
					? { paymentMethodTypes }
					: { paymentMethodCreation: 'manual' } ),
				...( useConfirmationToken && isManualCaptureEnabled
					? { captureMethod: 'manual' }
					: {} ),
				...( useConfirmationToken && setupFutureUsage
					? { setupFutureUsage }
					: {} ),
				appearance: getExpressCheckoutButtonAppearance(),
				locale: getExpressCheckoutData( 'stripe' )?.locale ?? 'en',
			};
			const abortReplacedPayment = () =>
				wcpayECE.abortPayment(
					__(
						'Please reopen the payment window and try again.',
						'woocommerce-payments'
					)
				);

			const buttonStyleSettings = getExpressCheckoutButtonStyleSettings();
			// The style settings read the localized methods, which can still
			// list Amazon Pay after the resolved currency dropped it.
			const walletGroups = enabledMethods.includes( 'amazon_pay' )
				? splitAmazonPayFromWallets(
						buttonStyleSettings.paymentMethods
					)
				: [ buttonStyleSettings.paymentMethods ];
			const groupContainers =
				walletGroups.length > 1
					? expressCheckoutButtonUi.createGroupContainers(
							walletGroups.length
						)
					: [];
			mountedElements = [];

			const thisButton = {
				key: elementsKey,
				// One entry per Elements group: its Elements, its `update-end`
				// callback and whether its wallet sheet is open.
				groups: [],
				container: expressCheckoutButtonUi.getContainer(),
				// The amount Stripe last applied from a cart refresh.
				amount: creationOptions.total,
				pendingUpdate: null,
				// Unknown until a group's `ready` reports the wallets this browser can use.
				hasPaymentMethods: null,
				// What each group's `ready` reported, until its load is recorded.
				pendingReadyParams: [],
				// Built from the page's cart total, or hidden by a refresh: not
				// shown, and closed to clicks, until eligible cart data stands
				// behind its amount.
				awaitsCartData,
				isWalletOpen: () =>
					thisButton.groups.some( ( group ) => group.isWalletOpen() ),
			};
			const forgetThisButton = () => {
				if ( mountedButton === thisButton ) {
					mountedButton = null;
				}
			};

			// A group with no wallet to show, or that failed to load, says so
			// here. The row closes only once no group has a wallet left to show.
			const reportGroupWithoutWallet = ( thisGroup, groupContainer ) => {
				thisGroup.hasPaymentMethods = false;

				if ( groupContainer ) {
					// No gap next to the other group.
					groupContainer.hidden = true;
				}

				if (
					thisButton.groups.every(
						( group ) => group.hasPaymentMethods === false
					)
				) {
					// No product change may show the row again for this button.
					thisButton.hasPaymentMethods = false;
					closeRowWithoutWallet( thisButton );
				}
			};

			const mountWalletGroup = ( paymentMethods, groupContainer ) => {
				let addToCartErrorMessage = '';
				let addToCartPromise = Promise.resolve();
				let isWalletOpen = false;
				const buttonElements = stripe.elements( elementsOptions );
				mountedElements.push( buttonElements );
				// Apple Pay keeps its sheet open after the button is replaced.
				// Stripe checks that sheet against the old Elements, so its events can't use the new one.
				const isReplaced = () =>
					! mountedElements.includes( buttonElements );

				const thisGroup = {
					elements: buttonElements,
					onUpdateEnd: null,
					// Unknown until its `ready` reports the wallets this browser can use.
					hasPaymentMethods: null,
					isWalletOpen: () => isWalletOpen,
				};
				thisButton.groups.push( thisGroup );
				buttonElements.on?.( 'update-end', () =>
					thisGroup.onUpdateEnd?.()
				);

				const eceButton = buttonElements.create( 'expressCheckout', {
					...buttonStyleSettings,
					paymentMethods,
				} );

				if ( groupContainer ) {
					eceButton.mount( groupContainer );
				} else {
					expressCheckoutButtonUi.renderButton( eceButton );
				}

				eceButton.on( 'loaderror', () => {
					// Stripe destroys the Element after `loaderror`: build new ones next time.
					forgetThisButton();
					reportGroupWithoutWallet( thisGroup, groupContainer );
				} );

				eceButton.on( 'click', function ( event ) {
					addToCartErrorMessage = '';
					// If login is required for checkout, display redirect confirmation dialog.
					if ( getExpressCheckoutData( 'login_confirmation' ) ) {
						displayLoginConfirmation( event.expressPaymentType );
						return;
					}

					// The Element mounted before a refresh stays clickable throughout it.
					// The overlay alone is not enough: an element-level blockUI block
					// intercepts pointers, not keyboard or assistive-tech activation.
					if ( expressCheckoutButtonUi.isBlocked() ) {
						event.reject();
						announceRefreshInProgress();
						return;
					}

					// Computed first so its filters run on every tap, as before.
					const options = getOnClickOptions();

					// The prompt needs no cart data, so it also shows after a failed
					// refetch left no click options.
					if (
						getExpressCheckoutData( 'button_context' ) ===
							'product' &&
						isAddToCartBlocked()
					) {
						window.alert(
							isVariationUnavailable()
								? window?.wc_add_to_cart_variation_params
										?.i18n_unavailable_text ||
										__(
											'Sorry, this product is unavailable. Please choose a different combination.',
											'woocommerce-payments'
										)
								: __(
										'Please select your product options before proceeding.',
										'woocommerce-payments'
									)
						);
						return;
					}

					// No cart data stands behind the button's amount yet.
					if ( thisButton.awaitsCartData ) {
						event.reject();
						announceRefreshInProgress();
						return;
					}

					if ( ! options ) {
						event.reject();
						return;
					}

					if (
						getExpressCheckoutData( 'button_context' ) === 'product'
					) {
						// on product pages, we need to interact with an anonymous cart to check out the product,
						// so that we don't affect the products in the main cart.
						// On cart, checkout, place order pages we instead use the cart itself.
						getCartApiHandler().useSeparateCart();

						// Add products to the cart if everything is right.
						// we are storing the promise to ensure that the "add to cart" call is completed,
						// before the `shippingaddresschange` is triggered when the dialog is opened.
						// Otherwise, it might happen that the `shippingaddresschange` is triggered before the "add to cart" call is done,
						// which can cause errors.
						addToCartPromise =
							getCartApiHandler().addProductToCart();
						addToCartPromise
							.catch( () => {
								addToCartErrorMessage = __(
									'There was an error processing the product with this payment method. ' +
										'Please add the product to the cart, instead.',
									'woocommerce-payments'
								);
								// if the product has not been added to the cart due to a server-side error,
								// but after the customer clicked on the button, we need to completely remove the ECE element.
								// I am displaying a generic error message.
								// Technically, the error message could be parsed from the cart response. But it's not always useful.
								getCartApiHandler().emptyCart();

								// the following instructions might not consistently work on all browsers
								// We'll keep them here for the browsers they work with,
								// but the fallback mechanism is on the `confirm` handler.
								// Only this group's button: the click proves it is
								// still mounted. The next init destroys the rest,
								// which stay hidden until then so that showing the
								// container can't bring back a button that no longer works.
								eceButton.unmount();
								groupContainers.forEach( ( container ) => {
									container.hidden = true;
								} );
								mountedElements = [];
								latestButton = null;
								forgetThisButton();
								wcpayECE.abortPayment( addToCartErrorMessage );
								expressCheckoutButtonUi.hideContainer();
								expressCheckoutButtonUi
									.getButtonSeparator()
									.hide();
							} )
							.finally( () => {
								addToCartPromise = Promise.resolve();
							} );
					}

					const shippingOptionsWithFallback =
						// server-side data on the product page initialization doesn't provide any shipping rates.
						! options.shippingRates ||
						// but it can also happen that there are no rates in the array.
						options.shippingRates.length === 0
							? [
									// fallback for initialization (and initialization _only_), before an address is provided by the ECE.
									{
										id: 'pending',
										displayName: __(
											'Pending',
											'woocommerce-payments'
										),
										amount: 0,
									},
								]
							: options.shippingRates;

					onClickHandler( event );
					isWalletOpen = true;
					event.resolve( {
						// `options.displayItems`, `options.shippingAddressRequired`, `options.requestPhone`, `options.shippingRates`,
						// are all coming from prior of the initialization.
						// The "real" values will be updated once the button loads.
						// They are preemptively initialized because the `event.resolve({})`
						// needs to be called within 1 second of the `click` event.
						business: {
							name: getExpressCheckoutData( 'store_name' ),
						},
						emailRequired: true,
						...options,
						shippingRates: options.shippingAddressRequired
							? shippingOptionsWithFallback
							: undefined,
						allowedShippingCountries:
							getExpressCheckoutData( 'checkout' )
								.allowed_shipping_countries,
					} );
				} );

				eceButton.on( 'shippingaddresschange', async ( event ) => {
					await addToCartPromise;

					if ( addToCartErrorMessage ) {
						// pretending like everything is fine - the payment will not be confirmed in the `confirm` method, later.
						// this will prevent showing the "Invalid shipping address" message on the payment sheet, which can be misleading.
						// Unfortunately, we don't have the ability to show an error message on the payment sheet.
						return event.resolve();
					}

					if ( isReplaced() ) {
						abortReplacedPayment();
						return event.reject();
					}

					// The handler writes the sheet's amount to the group, which the
					// order review doesn't follow if the shopper cancels.
					// Its response can arrive after a refresh, so the next one rebuilds.
					forgetThisButton();

					return shippingAddressChangeHandler(
						event,
						buttonElements,
						wcpayECE.abortPayment
					);
				} );

				eceButton.on( 'shippingratechange', async ( event ) => {
					if ( isReplaced() ) {
						abortReplacedPayment();
						return event.reject();
					}

					forgetThisButton();

					return shippingRateChangeHandler(
						event,
						buttonElements,
						cachedCartData,
						wcpayECE.abortPayment
					);
				} );

				eceButton.on( 'confirm', async ( event ) => {
					isWalletOpen = false;

					if ( addToCartErrorMessage ) {
						// the message should have already been displayed earlier, but this will also remove any additional overlays.
						wcpayECE.abortPayment( addToCartErrorMessage );
						return;
					}

					if ( isReplaced() ) {
						abortReplacedPayment();
						event.paymentFailed();
						return;
					}

					return onConfirmHandler(
						api,
						stripe,
						buttonElements,
						wcpayECE.completePayment,
						wcpayECE.abortPayment,
						event,
						paymentMethodTypes
					);
				} );

				const handleWalletCancel = () => {
					isWalletOpen = false;

					if (
						getExpressCheckoutData( 'button_context' ) === 'product'
					) {
						// waiting for the "add to cart" promise to complete, before we remove the products.
						// otherwise there's the risk that the promise hasn't completed yet and the cart isn't emptied.
						addToCartPromise.finally( () => {
							// clearing the cart to avoid issues with products with low or limited availability
							// being held hostage by customers cancelling the ECE.
							getCartApiHandler().emptyCart();
						} );
					}

					onCancelHandler();
				};

				eceButton.on( 'cancel', handleWalletCancel );

				// Mounting another Element over this one would close its open wallet
				// sheet but leave Stripe's page overlay behind. Destroying it removes
				// the overlay, but Stripe sends no `cancel`, so cancel ourselves.
				const destroyWalletGroup = () => {
					try {
						eceButton.destroy();
					} catch ( e ) {
						// Stripe destroys the Element itself after `loaderror`.
					}

					if ( isWalletOpen ) {
						handleWalletCancel();
					}
				};

				eceButton.on( 'ready', ( onReadyParams ) => {
					// After adding to the cart failed, the other group can still
					// report `ready`. Its buttons stay hidden, so showing the
					// container would leave an empty row on the page.
					if ( isReplaced() ) {
						return;
					}

					if (
						onReadyParams?.availablePaymentMethods &&
						Object.values(
							onReadyParams.availablePaymentMethods
						).filter( Boolean ).length
					) {
						// Recorded once the row is shown. Kept apart from the
						// other group's: each map lists the other group's
						// wallets as unavailable.
						thisButton.pendingReadyParams.push( onReadyParams );
						thisGroup.hasPaymentMethods = true;
						thisButton.hasPaymentMethods = true;
						groupContainer?.classList.add( 'is-ready' );

						// After a failed refetch a tap would be rejected, so stay
						// hidden until a later one succeeds and shows the button.
						if ( hasOnClickOptions() ) {
							showButtonIfReady( thisButton );
						}
					} else {
						reportGroupWithoutWallet( thisGroup, groupContainer );
					}
				} );

				return destroyWalletGroup;
			};

			// Set before mounting, so a group that fails to mount still leaves
			// the groups before it and the containers with a cleanup.
			const destroyWalletGroups = [];
			destroyMountedElement = () => {
				destroyMountedElement = null;
				forgetThisButton();
				destroyWalletGroups.forEach( ( destroyWalletGroup ) =>
					destroyWalletGroup()
				);
				groupContainers.forEach( ( groupContainer ) =>
					groupContainer.remove()
				);
			};

			walletGroups.forEach( ( paymentMethods, index ) => {
				destroyWalletGroups.push(
					mountWalletGroup( paymentMethods, groupContainers[ index ] )
				);
			} );

			// Only once every group mounted: a group that failed to mount
			// leaves no button a later refresh could keep.
			mountedButton = thisButton;
			latestButton = thisButton;
		},

		/**
		 * Brings the mounted button up to date in place, when only its amount changed.
		 *
		 * @param {string}   elementsKey  The options the button would be built from, except the amount.
		 * @param {number}   total        The new amount.
		 * @param {Function} isSuperseded Whether a newer refresh has started.
		 * @return {Promise<boolean>} Whether the mounted button was kept or a newer refresh took over; false means build a new one.
		 */
		updateMountedButton: async ( elementsKey, total, isSuperseded ) => {
			// Anything else that leaves the button unusable (`loaderror`, a
			// wallet callback writing its own amount, a failed update, a
			// failed add to cart) forgets it.
			const button = mountedButton;
			const canKeepButton = () =>
				button &&
				mountedButton === button &&
				button.key === elementsKey &&
				// Replacing the button is what ends a wallet sheet left open on it.
				! button.isWalletOpen() &&
				// WooCommerce re-rendered the container (classic cart totals).
				button.container?.isConnected;

			if ( ! canKeepButton() ) {
				return false;
			}

			// Wait for an update still in flight before comparing, so the amount
			// compared is one Stripe applied. The caller's overlay stays up
			// meanwhile.
			while ( button.pendingUpdate || button.amount !== total ) {
				const isApplied = await ( button.pendingUpdate ??
					updateMountedAmount( button, total ) );

				if ( isSuperseded() ) {
					return true;
				}

				if ( ! isApplied || ! canKeepButton() ) {
					return false;
				}
			}

			// The button now carries the cart's amount. It was hidden until now,
			// or a free cart hid it without taking it down.
			button.awaitsCartData = false;
			showButtonIfReady( button );

			return true;
		},

		/**
		 * Initialize event handlers and UI state
		 */
		init: async ( { refreshId = null } = {} ) => {
			const isForcedRefresh = refreshId !== null;
			// A call with no number of its own, like the one on page load,
			// yields to any refresh that starts after it.
			const startRefreshId = refreshId ?? latestForcedRefreshId;
			const isSuperseded = () => startRefreshId !== latestForcedRefreshId;

			removeAction(
				'wcpay.express-checkout.update-button-data',
				'automattic/wcpay/express-checkout'
			);
			// Until the handler is added back below, a dispatch reaches nothing.
			const updatesBeforeInit = didAction(
				'wcpay.express-checkout.update-button-data'
			);

			const isProductContext =
				getExpressCheckoutData( 'button_context' ) === 'product';
			const initialCurrency = (
				getExpressCheckoutData( 'product' )?.currency ||
				getExpressCheckoutData( 'checkout' )?.currency_code ||
				''
			).toLowerCase();

			// On product pages, the localized currency can be stale (country-
			// pricing plugins, cache-optimized multi-currency). Resolve
			// before any Store API call so requests carry the right value.
			if ( isProductContext ) {
				await resolveExpressCheckoutCurrency( initialCurrency, {
					buttonContext: 'product',
				} );
			}

			// server-side data for bundled products is not reliable.
			if (
				isProductContext &&
				getExpressCheckoutData( 'product' )?.product_type === 'bundle'
			) {
				wcpayExpressCheckoutParams.product = undefined;
			}

			// If the resolver settled on a different currency, the localized
			// `enabled_methods` was filtered at the wrong one. Re-fetch the
			// cart to pick up the right list from the Store API extension.
			const needsMethodsReevaluation =
				isProductContext &&
				getResolvedCurrency( initialCurrency ) !== initialCurrency;

			if (
				( isForcedRefresh || ! cachedCartData ) &&
				( ! getExpressCheckoutData( 'product' ) ||
					needsMethodsReevaluation )
			) {
				try {
					const freshCartData = await fetchNewCartData();

					if ( isSuperseded() ) {
						return;
					}

					cachedCartData = freshCartData;
				} catch ( e ) {
					if ( isSuperseded() ) {
						return;
					}

					// Nothing trustworthy is left, so hide the button and reject
					// clicks until a later refresh succeeds, rather than keep
					// the pre-refresh snapshot.
					cachedCartData = null;
				}
			}

			// Nothing is read from the cart before this wait, since a refresh may
			// publish its own cart during it. One that starts during it takes
			// over the button.
			if ( earlyMount ) {
				const refreshIdBeforeWait = latestForcedRefreshId;
				await earlyMount;

				if ( refreshIdBeforeWait !== latestForcedRefreshId ) {
					return;
				}
			}

			// once (and if) cart data has been fetched, we can safely clear product data from the backend.
			if ( cachedCartData ) {
				wcpayExpressCheckoutParams.product = undefined;
			}

			const total = getTotalAmount();
			// Check if cart is eligible for ECE (filter allows extensions to override)
			const isCartEligible = applyFilters(
				'wcpay.express-checkout.is-cart-eligible',
				total > 0,
				cachedCartData
			);

			// If the resolver settled on a different currency, the localized
			// `enabled_methods` was filtered at the wrong one. When the
			// cart re-fetch fails (or the response is missing our extension),
			// fall back to currency-agnostic methods so we don't trip Stripe's
			// currency-mismatch rejection.
			const enabledMethodsFromCart =
				cachedCartData?.extensions?.wcpay?.express_checkout_methods;
			let enabledMethodsOverride;
			if ( Array.isArray( enabledMethodsFromCart ) ) {
				// The cart list is currency-fresh but location-blind; re-apply
				// location gating so a method disabled on this page can't surface.
				enabledMethodsOverride = filterCartMethodsByLocation(
					enabledMethodsFromCart
				);
			} else if ( needsMethodsReevaluation ) {
				// Cart re-fetch failed or lacked our extension, so we can't
				// confirm which methods the resolved currency supports. Keep
				// payment_request only if the merchant had it enabled — never
				// turn on a method that was off in the localized config.
				const localizedMethods =
					getExpressCheckoutData( 'enabled_methods' ) ?? [];
				enabledMethodsOverride = localizedMethods.includes(
					'payment_request'
				)
					? [ 'payment_request' ]
					: [];
			}

			// With no determinable method for the resolved currency (re-fetch
			// failed and payment_request isn't available), there's nothing safe
			// to offer — hide ECE rather than guess at a method.
			const cannotDetermineMethods =
				needsMethodsReevaluation &&
				Array.isArray( enabledMethodsOverride ) &&
				enabledMethodsOverride.length === 0;

			// A button kept in the hidden row waits for eligible cart data again,
			// so a wallet Stripe reports late (Amazon Pay often loads after the
			// other wallets) can't show it, or open a sheet, with the amount
			// it had. On product pages a variation or quantity change clears
			// that once a refresh brought eligible cart data, elsewhere
			// `updateMountedButton()` does.
			const awaitCartData = () => {
				// The button in the row, even when a refresh may no longer
				// reuse it: Stripe can still report its wallet.
				if ( latestButton ) {
					latestButton.awaitsCartData = true;
				}
			};
			const hideButton = () => {
				expressCheckoutButtonUi.hideContainer();
				expressCheckoutButtonUi.getButtonSeparator().hide();
				awaitCartData();
			};

			if ( ! isCartEligible || cannotDetermineMethods ) {
				hideButton();
			} else if ( cachedCartData ) {
				// If this is the cart page, or checkout page, or pay-for-order page, we need to request the cart details.
				// but if the data is not available, we can't render the button.
				// The cart was fetched with `?currency=<resolved>`, so its
				// reported currency is the source of truth here.
				await wcpayECE.startExpressCheckoutElement( {
					total,
					currency: cachedCartData.totals.currency_code.toLowerCase(),
					enabledMethods: enabledMethodsOverride,
					setupFutureUsage: resolveSetupFutureUsage( cachedCartData ),
					isSuperseded,
				} );
			} else if (
				isProductContext &&
				getExpressCheckoutData( 'product' )
			) {
				await wcpayECE.startExpressCheckoutElement( {
					total,
					currency: getResolvedCurrency( initialCurrency ),
					enabledMethods: enabledMethodsOverride,
					setupFutureUsage: getLocalizedSetupFutureUsage(),
					isSuperseded,
				} );
			} else {
				hideButton();
			}

			addAction(
				'wcpay.express-checkout.update-button-data',
				'automattic/wcpay/express-checkout',
				async () => {
					// Numbered off the same counter as the forced refreshes, so
					// two variation or quantity changes in a row can't let the
					// slower one publish over the newer one.
					const refetchId = ++latestForcedRefreshId;
					const isSupersededRefetch = () =>
						refetchId !== latestForcedRefreshId;

					// A blocked product (no variation selected, out of stock…) would
					// fail the cart fetch, so skip the refresh.
					if (
						getExpressCheckoutData( 'button_context' ) ===
							'product' &&
						isAddToCartBlocked()
					) {
						expressCheckoutButtonUi.unblock();
						// A click on a blocked product only asks for a valid
						// selection, so no amount needs cart data behind it.
						if ( latestButton ) {
							latestButton.awaitsCartData = false;
						}
						showButtonIfReady( latestButton );
						return;
					}

					// any previously added notices can be removed.
					$( '.woocommerce-error' ).remove();

					try {
						expressCheckoutButtonUi.blockButton();

						const prevTotal = getTotalAmount();

						const freshCartData = await fetchNewCartData();

						if ( isSupersededRefetch() ) {
							return;
						}

						cachedCartData = freshCartData;

						// We need to re init the payment request button to ensure the shipping options & taxes are re-fetched.
						// The cachedCartData from the Store API will be used from now on,
						// instead of the `product` attributes.
						wcpayExpressCheckoutParams.product = null;

						expressCheckoutButtonUi.unblock();

						// since the "total" is part of the initialization of the Stripe elements (and not part of the ECE button),
						// if the totals change, we might need to update it on the element itself.
						const newTotal = getTotalAmount();
						const useConfirmationToken =
							getExpressCheckoutData( 'flags' )
								?.isEceUsingConfirmationTokens ?? true;
						const elementsUpdateOptions = {
							...( useConfirmationToken
								? {
										setupFutureUsage:
											resolveSetupFutureUsage(
												cachedCartData
											),
									}
								: {} ),
							...( newTotal !== prevTotal && newTotal > 0
								? { amount: newTotal }
								: {} ),
						};
						if ( ! mountedElements.length ) {
							wcpayECE.init();
						} else if (
							Object.keys( elementsUpdateOptions ).length
						) {
							// The kept button's record no longer matches its
							// groups, so a later refresh builds a new one.
							mountedButton = null;
							await Promise.all(
								mountedElements.map( ( elements ) =>
									elements.update( elementsUpdateOptions )
								)
							);
						}

						// Check if cart is eligible (filter allows extensions to override)
						const isNewCartEligible = applyFilters(
							'wcpay.express-checkout.is-cart-eligible',
							newTotal > 0,
							cachedCartData
						);

						if ( ! isNewCartEligible ) {
							// Stripe keeps the previous amount for a free cart.
							hideButton();
						} else {
							// Every group carries the fetched cart's amount now.
							// Elsewhere only the order review refresh confirms
							// the amount, through `updateMountedButton()`.
							if ( latestButton && isProductContext ) {
								latestButton.awaitsCartData = false;
							}
							showButtonIfReady( latestButton );
						}
					} catch ( e ) {
						if ( isSupersededRefetch() ) {
							return;
						}

						// Nothing trustworthy is left, so hide the button and
						// reject clicks until a later refetch succeeds, rather
						// than keep the pre-refetch snapshot. That includes the
						// page's product data, which a first refetch may not
						// have replaced yet.
						cachedCartData = null;
						wcpayExpressCheckoutParams.product = null;
						expressCheckoutButtonUi.hideContainer();
						// The product data still holds the previous amount, so
						// a group that reports `ready` now can't reopen the row.
						awaitCartData();
						// A lingering block would make `blockButton()` a no-op
						// for the rest of the page life.
						expressCheckoutButtonUi.unblock();
					}
				}
			);

			// A change during init dispatched to no handler, so replay it now
			// that one is registered. The classic form and the quantity field
			// block the button first; the Add to Cart with Options block and
			// the deposit options only dispatch, so those are counted.
			if (
				isProductContext &&
				! isForcedRefresh &&
				( expressCheckoutButtonUi.isBlocked() ||
					didAction( 'wcpay.express-checkout.update-button-data' ) >
						updatesBeforeInit )
			) {
				doAction( 'wcpay.express-checkout.update-button-data' );
			}
		},
	};

	const refreshExpressCheckoutElement = async () => {
		const refreshId = ++latestForcedRefreshId;

		expressCheckoutButtonUi.blockButton();

		try {
			await wcpayECE.init( { refreshId } );
		} finally {
			if ( refreshId === latestForcedRefreshId ) {
				expressCheckoutButtonUi.unblock();
			}
		}
	};

	// The classic cart and checkout buttons start from the cart total the page
	// was rendered with, so Stripe builds them while the cart data is fetched
	// (on checkout, after WooCommerce's first order review refresh). The button
	// stays hidden until that cart data stands behind its amount. A failed
	// mount leaves the build to the cart data, and so does a template without
	// the button's slot: a group built for it could not be reused.
	const pageCartTotal = Number( getExpressCheckoutData( 'cart_total' ) );
	if ( pageCartTotal > 0 && expressCheckoutButtonUi.getContainer() ) {
		earlyMount = wcpayECE
			.startExpressCheckoutElement( {
				total: pageCartTotal,
				currency: getExpressCheckoutData( 'checkout' ).currency_code,
				setupFutureUsage: getLocalizedSetupFutureUsage(),
				awaitsCartData: true,
			} )
			.catch( () => {} );
	}

	// We don't need to initialize ECE on the checkout page now because it will be initialized by updated_checkout event.
	if (
		getExpressCheckoutData( 'button_context' ) !== 'checkout' ||
		getExpressCheckoutData( 'button_context' ) === 'pay_for_order'
	) {
		wcpayECE.init();
	}

	// We need to refresh ECE data when total is updated.
	$( document.body ).on( 'updated_cart_totals', () => {
		// we can't rely on the previous cart data, need to get fresh one.
		refreshExpressCheckoutElement();
	} );

	// We need to refresh ECE data when total is updated.
	$( document.body ).on( 'updated_checkout', () => {
		// we can't rely on the previous cart data, need to get fresh one.
		refreshExpressCheckoutElement();
	} );
} );
