/**
 * External dependencies
 */
import { Page, expect } from '@playwright/test';
/**
 * Internal dependencies
 */
import * as navigation from './shopper-navigation';
import { config, CustomerAddress, Product } from '../config/default';
import { isUIUnblocked } from './helpers';

const placeOrderButtonSelector =
	'#place_order, button[name="woocommerce_change_payment"]';

/**
 * Waits for WooCommerce to finish refreshing the checkout order review.
 *
 * WC triggers an update_order_review AJAX call after billing field changes
 * (debounced by 1s). We wait for that response rather than using a fixed timeout.
 * Falls back to a short delay if no AJAX fires (e.g. when no fields changed).
 */
export const waitForUiRefresh = async ( page: Page ) => {
	try {
		await page.waitForResponse(
			( resp ) =>
				resp.url().includes( 'wc-ajax=update_order_review' ) &&
				resp.status() === 200,
			{ timeout: 5000 }
		);
	} catch {
		// No order review update fired — fields may not have changed.
		await page.waitForTimeout( 500 );
	}
};

/**
 * Takes off the focus out of the Stripe elements to let Stripe logic
 * wrap up and make sure the Place Order button is clickable.
 */
export const focusPlaceOrderButton = async ( page: Page ) => {
	await page.locator( placeOrderButtonSelector ).first().focus();
	await waitForUiRefresh( page );
};

export const fillBillingAddress = async (
	page: Page,
	billingAddress: CustomerAddress
) => {
	await page
		.locator( '#billing_first_name' )
		.fill( billingAddress.firstname );
	await page.locator( '#billing_last_name' ).fill( billingAddress.lastname );
	await page.locator( '#billing_company' ).fill( billingAddress.company );
	await page
		.locator( '#billing_country' )
		.selectOption( billingAddress.country );
	await page
		.locator( '#billing_address_1' )
		.fill( billingAddress.addressfirstline );
	await page
		.locator( '#billing_address_2' )
		.fill( billingAddress.addresssecondline );
	await page.locator( '#billing_city' ).fill( billingAddress.city );
	if ( billingAddress.state ) {
		// Setting the state is optional, relative to the selected country. E.g Selecting Belgium hides the state input.
		await page
			.locator( '#billing_state' )
			.selectOption( billingAddress.state );
	}
	await page.locator( '#billing_postcode' ).fill( billingAddress.postcode );
	await page.locator( '#billing_phone' ).fill( billingAddress.phone );
	await page.locator( '#billing_email' ).fill( billingAddress.email );
};

export const fillBillingAddressWCB = async (
	page: Page,
	billingAddress: CustomerAddress
) => {
	const editBillingAddressButton = page.getByLabel( 'Edit billing address' );
	if ( await editBillingAddressButton.isVisible() ) {
		await editBillingAddressButton.click();
	}
	const billingAddressForm = page.getByRole( 'group', {
		name: 'Billing address',
	} );

	const countryField = billingAddressForm.getByLabel( 'Country/Region' );

	try {
		await countryField.selectOption( billingAddress.country );
	} catch ( error ) {
		// Fallback for WC 7.7.0.
		await countryField.focus();
		await countryField.fill( billingAddress.country );

		await page
			.locator( '.components-form-token-field__suggestion' )
			.first()
			.click();
	}

	await billingAddressForm
		.getByLabel( 'First Name' )
		.fill( billingAddress.firstname );
	await billingAddressForm
		.getByLabel( 'Last Name' )
		.fill( billingAddress.lastname );
	await billingAddressForm
		.getByLabel( 'Company (optional)' )
		.fill( billingAddress.company );
	await billingAddressForm
		.getByLabel( 'Address', { exact: true } )
		.fill( billingAddress.addressfirstline );
	const addSecondLineButton = page.getByRole( 'button', {
		name: '+ Add apartment, suite, etc.',
	} );
	if ( ( await addSecondLineButton.count() ) > 0 ) {
		await addSecondLineButton.click();
	}
	await billingAddressForm
		.getByLabel( 'Apartment, suite, etc. (optional)' )
		.fill( billingAddress.addresssecondline );
	await billingAddressForm.getByLabel( 'City' ).fill( billingAddress.city );

	const stateInput = billingAddressForm.getByLabel( 'State', {
		exact: true,
	} );
	if ( billingAddress.state ) {
		try {
			await stateInput.selectOption( billingAddress.state );
		} catch ( error ) {
			// Fallback for WC 7.7.0.
			await stateInput.fill( billingAddress.state );
		}
	}
	await billingAddressForm
		.getByLabel( 'ZIP Code' )
		.fill( billingAddress.postcode );
	await billingAddressForm
		.getByLabel( 'Phone (optional)' )
		.fill( billingAddress.phone );
};

// WC's checkout AJAX finishes a submission with a `window.location` change
// (order-received, an off-site BNPL page, or the #wcpay-confirm- hash for 3DS),
// which can tear the page down mid-click. Playwright reports that as an error,
// but it just means the click worked.
const navigationTeardownErrorPattern =
	/execution context was destroyed|target closed|target page, context or browser has been closed|frame was detached|navigating frame was detached/i;

const placeOrderTerminalStateTimeout = 15000;

export const placeOrder = async ( page: Page, maxAttempts = 3 ) => {
	const button = page.locator( placeOrderButtonSelector ).first();
	const errorNotice = page.locator( '.woocommerce-error' ).first();
	const checkoutUrl = page.url();

	for ( let attempt = 1; attempt <= maxAttempts; attempt++ ) {
		// A previous attempt's click can land even if its wait timed out.
		// If the URL already moved on, the submission is under way and
		// clicking again would just chase a button that no longer exists.
		if ( page.url() !== checkoutUrl ) {
			return;
		}

		// A leftover error banner from an earlier attempt on the same page
		// (e.g. the retry-after-decline specs) shouldn't count as a result
		// of this click.
		const hadStaleErrorNotice = await errorNotice.isVisible();

		try {
			// Without a timeout, a click blocked by the processing overlay
			// can outlive the page and hang until the test-level timeout.
			await button.click( {
				timeout: placeOrderTerminalStateTimeout,
			} );

			const terminalStateWaits = [
				// jQuery blockUI renders a hidden placeholder before the
				// visible overlay, and the first .blockUI match can be the
				// hidden one - waiting for presence avoids that.
				page.locator( '.blockUI' ).first().waitFor( {
					state: 'attached',
					timeout: placeOrderTerminalStateTimeout,
				} ),
				page.waitForURL( ( url ) => url.toString() !== checkoutUrl, {
					timeout: placeOrderTerminalStateTimeout,
				} ),
			];

			if ( ! hadStaleErrorNotice ) {
				terminalStateWaits.push(
					errorNotice.waitFor( {
						state: 'visible',
						timeout: placeOrderTerminalStateTimeout,
					} )
				);
			}

			// The waits that lose the race eventually reject, and Playwright
			// fails tests on unhandled rejections. The no-op handler marks
			// them as handled; the race itself still rejects if every wait
			// fails.
			terminalStateWaits.forEach( ( wait ) =>
				wait.catch( () => undefined )
			);

			await Promise.race( terminalStateWaits );

			return;
		} catch ( error ) {
			if (
				navigationTeardownErrorPattern.test(
					( error as Error ).message
				)
			) {
				return;
			}

			if ( attempt === maxAttempts ) {
				throw error;
			}

			// The Stripe element can swallow the first click, so give the
			// page a beat before trying again.
			await page.waitForTimeout( 1000 );
		}
	}
};

const placeOrderWCBMaxAttempts = 3;
const placeOrderWCBSubmissionTimeout = 5000;

export const placeOrderWCB = async (
	page: Page,
	confirmOrderReceived = true
) => {
	const placeOrderButton = page.getByRole( 'button', {
		name: 'Place Order',
	} );
	// The block checkout disables Place Order as soon as a submission starts
	// and keeps it disabled while it processes and redirects.
	const busyPlaceOrderButton = page.locator(
		'.wc-block-components-checkout-place-order-button:is(:disabled, [aria-disabled="true"])'
	);
	const errorNotice = page
		.locator(
			'.wc-block-components-notice-banner.is-error, .woocommerce-error'
		)
		.first();
	const checkoutUrl = page.url();

	// Payment methods without fields (e.g. Alipay) give the test nothing to
	// wait on, so it can click before Stripe's Payment Element is ready.
	await expect(
		page.locator( '.wcpay-payment-element-skeleton:not(.is-hidden)' )
	).toHaveCount( 0 );

	for ( let attempt = 1; attempt <= placeOrderWCBMaxAttempts; attempt++ ) {
		// A retry's click may have landed after its wait ended. Clicking again
		// would then place a second order.
		if (
			attempt > 1 &&
			( page.url() !== checkoutUrl ||
				( await busyPlaceOrderButton.count() ) > 0 )
		) {
			break;
		}

		await placeOrderButton.focus();
		await expect( placeOrderButton ).toBeEnabled();

		// A decline banner from an earlier submission on the same page
		// shouldn't count as a result of this click.
		const hadStaleErrorNotice = await errorNotice.isVisible();

		try {
			await placeOrderButton.click();
		} catch ( error ) {
			if (
				navigationTeardownErrorPattern.test(
					( error as Error ).message
				)
			) {
				break;
			}
			throw error;
		}

		const submissionStartedWaits = [
			busyPlaceOrderButton.waitFor( {
				state: 'attached',
				timeout: placeOrderWCBSubmissionTimeout,
			} ),
			page.waitForURL( ( url ) => url.toString() !== checkoutUrl, {
				timeout: placeOrderWCBSubmissionTimeout,
			} ),
		];

		if ( ! hadStaleErrorNotice ) {
			submissionStartedWaits.push(
				errorNotice.waitFor( {
					state: 'visible',
					timeout: placeOrderWCBSubmissionTimeout,
				} )
			);
		}

		// Mark the waits that lose the race as handled, so Playwright doesn't
		// fail the test on their later rejections.
		submissionStartedWaits.forEach( ( wait ) =>
			wait.catch( () => undefined )
		);

		try {
			await Promise.race( submissionStartedWaits );
			break;
		} catch ( error ) {
			if (
				navigationTeardownErrorPattern.test(
					( error as Error ).message
				)
			) {
				break;
			}

			// No sign of a submission: the Stripe card element can swallow the
			// click while it holds focus. After the last attempt, the caller's
			// own assertions report the outcome.
			if ( attempt < placeOrderWCBMaxAttempts ) {
				await page.waitForTimeout( 1000 );
			}
		}
	}

	if ( confirmOrderReceived ) {
		await page.waitForURL( /\/order-received\// );
		await expect(
			page.getByRole( 'heading', { name: 'Order received' } )
		).toBeVisible();
	}
};

const ensureSavedCardNotSelected = async ( page: Page ) => {
	if (
		await page
			.locator( '#wc-woocommerce_payments-payment-token-new' )
			.isVisible()
	) {
		const newCardOption = await page.locator(
			'#wc-woocommerce_payments-payment-token-new'
		);
		if ( newCardOption ) {
			await newCardOption.click();
		}
	}
};

export const fillCardDetails = async (
	page: Page,
	card = config.cards.basic
) => {
	await ensureSavedCardNotSelected( page );
	if (
		await page.$(
			'#payment .payment_method_woocommerce_payments .wcpay-upe-element'
		)
	) {
		const frameHandle = await page.waitForSelector(
			'#payment .payment_method_woocommerce_payments .wcpay-upe-element iframe'
		);

		const stripeFrame = await frameHandle.contentFrame();

		if ( ! stripeFrame ) return;

		await stripeFrame.locator( '[name="number"]' ).fill( card.number );

		await stripeFrame
			.locator( '[name="expiry"]' )
			.fill( card.expires.month + card.expires.year );

		await stripeFrame.locator( '[name="cvc"]' ).fill( card.cvc );

		const zip = stripeFrame.locator( '[name="postalCode"]' );

		if ( await zip.isVisible() ) {
			await zip.fill( '90210' );
		}
	} else {
		const frameHandle = await page.waitForSelector(
			'#payment #wcpay-card-element iframe[name^="__privateStripeFrame"]'
		);
		const stripeFrame = await frameHandle.contentFrame();

		if ( ! stripeFrame ) return;

		await stripeFrame.locator( '[name="cardnumber"]' ).fill( card.number );

		await stripeFrame
			.locator( '[name="exp-date"]' )
			.fill( card.expires.month + card.expires.year );

		await stripeFrame.locator( '[name="cvc"]' ).fill( card.cvc );
	}
};

export const fillCardDetailsWCB = async (
	page: Page,
	card: typeof config.cards.basic
) => {
	const newPaymentMethodRadioButton = page.locator(
		'#radio-control-wc-payment-method-options-woocommerce_payments'
	);
	if ( await newPaymentMethodRadioButton.isVisible() ) {
		await newPaymentMethodRadioButton.click();
	}
	await page.waitForSelector( '.__PrivateStripeElement' );
	const frameHandle = await page.waitForSelector(
		'#payment-method .wcpay-payment-element iframe[name^="__privateStripeFrame"]'
	);
	const stripeFrame = await frameHandle.contentFrame();
	if ( ! stripeFrame ) return;
	await stripeFrame.getByPlaceholder( '1234 1234 1234' ).fill( card.number );
	await stripeFrame
		.getByPlaceholder( 'MM / YY' )
		.fill( card.expires.month + card.expires.year );

	await stripeFrame.getByPlaceholder( 'CVC' ).fill( card.cvc );
};

export const confirmCardAuthentication = async (
	page: Page,
	authorize = true
) => {
	// Wait for the Stripe 3DS modal iframe to appear at the top of the DOM.
	// If it never appears within the timeout, skip gracefully.
	const privateFrame = page.locator(
		'body > div > iframe[name^="__privateStripeFrame"]'
	);
	const appeared = await privateFrame
		.waitFor( { state: 'visible', timeout: 20000 } )
		.then( () => true )
		.catch( () => false );
	if ( ! appeared ) return;

	const stripeFrame = page.frameLocator(
		'body>div>iframe[name^="__privateStripeFrame"]'
	);
	if ( ! stripeFrame ) return;

	const challengeFrame = stripeFrame.frameLocator(
		'iframe[name="stripe-challenge-frame"]'
	);
	// If challenge frame never appears, assume frictionless and return.
	try {
		await challengeFrame
			.locator( 'body' )
			.waitFor( { state: 'visible', timeout: 20000 } );
	} catch ( _e ) {
		return;
	}

	const button = challengeFrame.getByRole( 'button', {
		name: authorize ? 'Complete' : 'Fail',
	} );

	await expect(
		stripeFrame.locator( '.LightboxModalLoadingIndicator' )
	).not.toBeVisible();

	await button.click();
};

/**
 * Retrieves the product price from the current product page.
 *
 * This function assumes that the page object has already navigated to a product page.
 */
export const getPriceFromProduct = async ( page: Page, slug: string ) => {
	await navigation.goToProductPageBySlug( page, slug );

	const priceText = await page
		.locator( 'ins .woocommerce-Price-amount.amount' )
		.first()
		.textContent();

	return priceText?.replace( /[^0-9.,]/g, '' ) ?? '';
};

/**
 * Adds a product to the cart from the shop page.
 *
 * @param {Page}    page    The Playwright page object.
 * @param {Product} product The product add to the cart.
 */
export const addToCartFromShopPage = async (
	page: Page,
	product: Product = config.products.simple,
	currency?: string
) => {
	await navigation.goToShop( page, {
		pageNumber: product.pageNumber,
		currency,
	} );

	// This generic regex will match the aria-label for the "Add to cart" button for any product.
	// It should work for WC 7.7.0 and later.
	// These unicode characters are the smart (or curly) quotes: “ ”.
	const addToCartRegex = new RegExp(
		`Add\\s+(?:to\\s+cart:\\s*)?\u201C${ product.name }\u201D(?:\\s+to\\s+your\\s+cart)?`
	);

	const addToCartButton = page.getByLabel( addToCartRegex );
	await addToCartButton.click();

	try {
		await expect( addToCartButton ).toHaveAttribute( 'class', /added/, {
			timeout: 5000,
		} );
	} catch ( error ) {
		// fallback for a different theme.
		await expect( addToCartButton ).toHaveText( /in cart/ );
	}
};

export const selectPaymentMethod = async (
	page: Page,
	paymentMethod = 'Card'
) => {
	await page.waitForLoadState( 'domcontentloaded' );
	await isUIUnblocked( page );

	// Wait for payment methods list to render.
	await page.locator( '.wc_payment_methods' ).waitFor( { timeout: 10000 } );

	const option = page
		.locator( '.wc_payment_methods > li' )
		.filter( {
			has: page.locator( `label:has-text("${ paymentMethod }")` ),
		} )
		.first();

	// A checkout refresh replaces the payment box. A click on a row the refresh
	// is about to remove never registers, so the choice falls back to the first
	// gateway and the order goes through on Card. Re-click until it sticks.
	await expect( async () => {
		await isUIUnblocked( page, 3000 );

		const label = option.locator( 'label' ).first();
		await label.scrollIntoViewIfNeeded();
		await label.click( { timeout: 5000 } );

		await expect(
			option.locator( 'input[name="payment_method"]' )
		).toBeChecked( { timeout: 2000 } );
	} ).toPass( { timeout: 20000, intervals: [ 1000 ] } );
};

/**
 * The checkout page can sometimes be blank, so we need to reload it.
 *
 * @param page Page
 */
export const ensureCheckoutIsLoaded = async ( page: Page ) => {
	if ( ! ( await page.locator( '#billing_first_name' ).isVisible() ) ) {
		await page.reload();
	}
};

export const setupCheckout = async (
	page: Page,
	billingAddress: CustomerAddress = config.addresses.customer.billing
) => {
	await navigation.goToCheckout( page );
	await ensureCheckoutIsLoaded( page );
	await fillBillingAddress( page, billingAddress );
	await waitForUiRefresh( page );
	await isUIUnblocked( page );
};

/**
 * Sets up checkout with any number of products.
 *
 * @param {Array<[string, number]>} lineItems      A 2D array of line items where each line item is an array
 *                                                 that contains the product title as the first element, and the quantity as the second.
 *                                                 For example, if you want to checkout x2 "Hoodie" and x3 "Belt" then set this parameter like this:
 *
 *                                                 `[ [ "Hoodie", 2 ], [ "Belt", 3 ] ]`.
 * @param {CustomerAddress}         billingAddress The billing address to use for the checkout.
 */
export async function setupProductCheckout(
	page: Page,
	lineItems: Array< [ Product, number ] > = [ [ config.products.simple, 1 ] ],
	billingAddress: CustomerAddress = config.addresses.customer.billing,
	currency?: string
) {
	await navigation.goToShop( page );

	const cartSizeText = await page
		.locator( '.cart-contents .count' )
		.textContent();
	let cartSize = Number( cartSizeText?.replace( /\D/g, '' ) ?? '0' );

	for ( const line of lineItems ) {
		let [ product, qty ] = line;

		while ( qty-- ) {
			await addToCartFromShopPage( page, product, currency );

			// Wait for the cart count to reflect the newly added item before proceeding.
			await expect( page.locator( '.cart-contents .count' ) ).toHaveText(
				new RegExp( `${ ++cartSize } items?` ),
				{
					timeout: 30000,
				}
			);
		}
	}

	await setupCheckout( page, billingAddress );
}

export const expectFraudPreventionToken = async (
	page: Page,
	toBeDefined: boolean
) => {
	const token = await page.evaluate( () => {
		return ( window as any ).wcpayFraudPreventionToken;
	} );

	if ( toBeDefined ) {
		expect( token ).toBeDefined();
	} else {
		expect( token ).toBeUndefined();
	}
};

/**
 * Places an order with custom options.
 *
 * @param page    The Playwright page object.
 * @param options The custom options to use for the order.
 * @return The order ID.
 */
export const placeOrderWithOptions = async (
	page: Page,
	options?: {
		product?: Product;
		billingAddress?: CustomerAddress;
		createAccount?: boolean;
	}
) => {
	await navigation.goToShop( page );
	await addToCartFromShopPage( page, options?.product );
	await setupCheckout( page, options?.billingAddress );
	if (
		options?.createAccount &&
		( await page.getByLabel( 'Create an account?' ).isVisible() )
	) {
		await page.getByLabel( 'Create an account?' ).check();
	}
	await selectPaymentMethod( page );
	await fillCardDetails( page, config.cards.basic );
	await focusPlaceOrderButton( page );
	await placeOrder( page );
	await page.waitForURL( /\/order-received\//, {
		waitUntil: 'load',
	} );
	await expect(
		page.getByRole( 'heading', { name: 'Order received' } )
	).toBeVisible();

	const url = await page.url();
	return url.match( /\/order-received\/(\d+)\// )?.[ 1 ] ?? '';
};

/**
 * Places an order with a specified currency.
 *
 * @param {Page}   page     The Playwright page object.
 * @param {string} currency The currency code to use for the order.
 * @return {Promise<string>} The order ID.
 */
export const placeOrderWithCurrency = async (
	page: Page,
	currency: string
) => {
	await navigation.goToShop( page, { currency } );
	return placeOrderWithOptions( page );
};

export const setSavePaymentMethod = async ( page: Page, save = true ) => {
	const checkbox = page.getByLabel(
		'Save payment information to my account for future purchases.'
	);

	const isChecked = await checkbox.isChecked();

	if ( save && ! isChecked ) {
		await checkbox.check();
	} else if ( ! save && isChecked ) {
		await checkbox.uncheck();
	}
};

export const emptyCart = async ( page: Page ) => {
	await navigation.goToCart( page );

	// Remove products if they exist.
	let products = await page.locator( '.remove' ).all();

	while ( products.length ) {
		await products[ 0 ].click();
		await isUIUnblocked( page );

		products = await page.locator( '.remove' ).all();
	}

	// Remove coupons if they exist.
	let coupons = await page.locator( '.woocommerce-remove-coupon' ).all();

	while ( coupons.length ) {
		await coupons[ 0 ].click();
		await isUIUnblocked( page );

		coupons = await page.locator( '.woocommerce-remove-coupon' ).all();
	}

	await expect(
		page.getByText( 'Your cart is currently empty.' )
	).toBeVisible();
};

export const changeAccountCurrency = async (
	page: Page,
	customerDetails: any,
	currency: string
) => {
	await navigation.goToMyAccount( page, 'edit-account' );
	await page.getByLabel( 'First name *' ).fill( customerDetails.firstname );
	await page.getByLabel( 'Last name *' ).fill( customerDetails.lastname );
	await page.getByLabel( 'Default currency' ).selectOption( currency );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect(
		page.getByText( 'Account details changed successfully.' )
	).toBeVisible();
};

export const addSavedCard = async (
	page: Page,
	card: typeof config.cards.basic,
	country: string,
	zipCode?: string
) => {
	await page.getByRole( 'link', { name: 'Add payment method' } ).click();
	// Wait for the page to be stable and the payment method list to render
	await page.waitForLoadState( 'domcontentloaded' );
	await isUIUnblocked( page );
	await expect(
		page.locator( 'input[name="payment_method"]' ).first()
	).toBeVisible( { timeout: 5000 } );

	await page.getByText( 'Card', { exact: true } ).click();
	const frameHandle = page.getByTitle( 'Secure payment input frame' );
	const stripeFrame = frameHandle.contentFrame();

	if ( ! stripeFrame ) return;

	await stripeFrame
		.getByPlaceholder( '1234 1234 1234 1234' )
		.fill( card.number );

	await stripeFrame
		.getByPlaceholder( 'MM / YY' )
		.fill( card.expires.month + card.expires.year );

	await stripeFrame.getByPlaceholder( 'CVC' ).fill( card.cvc );
	await stripeFrame
		.getByRole( 'combobox', { name: 'country' } )
		.selectOption( country );
	const zip = stripeFrame.getByLabel( 'ZIP Code' );
	if ( zip ) await zip.fill( zipCode ?? '90210' );

	await page.getByRole( 'button', { name: 'Add payment method' } ).click();

	// Wait for one of the expected outcomes:
	//  - 3DS modal appears (Stripe iframe)
	//  - Success notice
	//  - Error notice (declined card, too soon after previous, generic failure)
	//  - Card validation error inside the Stripe iframe (form never submits)
	//  - Redirect back to Payment methods page
	const threeDSFrame = page.locator(
		'body > div > iframe[name^="__privateStripeFrame"]'
	);
	const successNotice = page.getByText(
		'Payment method successfully added.'
	);
	const errorNotice = page.getByRole( 'alert' ).first();
	const inlineCardError = page
		.frameLocator( 'iframe[title="Secure payment input frame"]' )
		.getByRole( 'alert' )
		.first();
	const methodsHeading = page.getByRole( 'heading', {
		name: 'Payment methods',
	} );

	await Promise.race( [
		threeDSFrame.waitFor( { state: 'visible', timeout: 20000 } ),
		successNotice.waitFor( { state: 'visible', timeout: 20000 } ),
		errorNotice.waitFor( { state: 'visible', timeout: 20000 } ),
		inlineCardError.waitFor( { state: 'visible', timeout: 20000 } ),
		methodsHeading.waitFor( { state: 'visible', timeout: 20000 } ),
	] ).catch( () => {
		throw new Error(
			'Adding a payment method produced none of the expected outcomes: no 3DS modal, success notice, error notice, inline card error, or redirect to the Payment methods page.'
		);
	} );
};

export const deleteSavedCard = async (
	page: Page,
	card: typeof config.cards.basic
) => {
	// Ensure UI is ready and table rendered
	await isUIUnblocked( page );
	await expect(
		page.getByRole( 'heading', { name: 'Payment methods' } )
	).toBeVisible( { timeout: 10000 } );

	// Saved methods are listed in a table in most themes; prefer the role=row
	// but fall back to a simpler text-based locator if table semantics differ.
	let row = page.getByRole( 'row', { name: card.label } ).first();
	const rowVisible = await row.isVisible().catch( () => false );
	if ( ! rowVisible ) {
		row = page
			.locator( 'tr, li, div' )
			.filter( { hasText: card.label } )
			.first();
	}
	await expect( row ).toBeVisible( { timeout: 20000 } );
	const button = row.getByRole( 'link', { name: 'Delete' } );
	await expect( button ).toBeVisible( { timeout: 10000 } );
	await expect( button ).toBeEnabled( { timeout: 10000 } );
	await button.click();
};

export const selectSavedCardOnCheckout = async (
	page: Page,
	card: typeof config.cards.basic
) => {
	// Prefer the full "label (expires mm/yy)" text, but fall back to the label-only
	// in environments where the expiry text may not be present in the option label.
	let option = page
		.getByText(
			`${ card.label } (expires ${ card.expires.month }/${ card.expires.year })`
		)
		.first();
	const found = await option.isVisible().catch( () => false );
	if ( ! found ) {
		option = page.getByText( card.label ).first();
	}
	await expect( option ).toBeVisible( { timeout: 15000 } );
	await option.click();
};

export const setDefaultPaymentMethod = async (
	page: Page,
	card: typeof config.cards.basic
) => {
	const row = page.getByRole( 'row', { name: card.label } ).first();
	await expect( row ).toBeVisible( { timeout: 10000 } );

	// Some themes/plugins render this as a link or a button; support both.
	const makeDefault = row
		.getByRole( 'link', { name: 'Make default' } )
		.or( row.getByRole( 'button', { name: 'Make default' } ) );

	// If the card is already default, the control might be missing; bail gracefully.
	if ( ! ( await makeDefault.count() ) ) {
		return;
	}

	await expect( makeDefault ).toBeVisible( { timeout: 10000 } );
	await expect( makeDefault ).toBeEnabled( { timeout: 10000 } );
	await makeDefault.click();
};

export const removeCoupon = async ( page: Page ) => {
	const couponRemovalLink = page.locator( '.woocommerce-remove-coupon' );

	if ( await couponRemovalLink.isVisible() ) {
		await couponRemovalLink.click();
		// Core's removal notice copy differs across WC versions.
		await expect( couponRemovalLink ).toHaveCount( 0 );
	}
};

/**
 * When using a 3DS card, call this function after clicking the 'Place order' button
 * to confirm the card authentication.
 *
 * @param {Page}    page      The Shopper page object.
 * @param {boolean} authorize Whether to authorize the transaction or not.
 * @return {Promise<void>}      Void.
 */
export const confirmCardAuthenticationWCB = async (
	page: Page,
	authorize = true
): Promise< void > => {
	const placeOrderButton = page.locator(
		'.wc-block-components-checkout-place-order-button'
	);
	await expect( placeOrderButton ).toBeDisabled();
	/**
	 * Starting around version 9.9.0 WooCommerce Blocks class names changed to
	 * be more specific. To cover both case, this check allows for additional
	 * sections in the "loading" class name.
	 */
	await expect( placeOrderButton ).toHaveClass(
		/\bwc-block-components-(?:[-\w]+-)?button--loading\b/
	);
	await confirmCardAuthentication( page, authorize );
};
