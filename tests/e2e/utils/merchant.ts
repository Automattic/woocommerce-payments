/**
 * External dependencies
 */
import { Page, expect } from '@playwright/test';

/**
 * Internal dependencies
 */
import * as navigation from './merchant-navigation';
import RestAPI from './rest-api';

/**
 * Checks if the data has loaded on the page.
 * This check only applies to WooPayments settings pages.
 *
 * @param {Page} page The page object.
 */
export const dataHasLoaded = async ( page: Page ) => {
	await expect( page.locator( '.is-loadable-placeholder' ) ).toHaveCount( 0 );
	// Wait for any lazy-loaded route chunk to finish mounting.
	await expect( page.locator( '.wcpay-route-loading' ) ).toHaveCount( 0 );
};

export const tableDataHasLoaded = async ( page: Page ) => {
	await page
		.locator( '.woocommerce-table__table.is-loading' )
		.waitFor( { state: 'hidden' } );
};

export const waitAndSkipTourComponent = async (
	page: Page,
	containerClass: string
) => {
	try {
		await page.waitForSelector( `${ containerClass }`, { timeout: 3000 } );
		if ( await page.isVisible( `${ containerClass }` ) ) {
			await page.click(
				`${ containerClass } button.woocommerce-tour-kit-step-controls__close-btn`
			);
		}
	} catch ( error ) {
		// Do nothing. The tour component being not present shouldn't cause the test to fail.
	}
};

const isWooPaymentsSettingsPage = ( page: Page ) => {
	return page
		.url()
		.includes(
			'/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments'
		);
};

const ensureSupportPhoneIsFilled = async ( page: Page ) => {
	if ( isWooPaymentsSettingsPage( page ) ) {
		const supportPhoneInput = page.getByPlaceholder( 'Mobile number' );
		if ( ( await supportPhoneInput.inputValue() ) === '' ) {
			await supportPhoneInput.fill( '0000000000' );
		}
	}
};

const expectSnackbarWithText = async (
	page: Page,
	expectedText: string,
	timeout = 10000
) => {
	const snackbar = page
		.locator( '.components-snackbar__content', {
			hasText: expectedText,
		} )
		.first();

	await expect( snackbar ).toBeVisible( { timeout } );
};

export const saveWooPaymentsSettings = async ( page: Page ) => {
	await ensureSupportPhoneIsFilled( page );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expectSnackbarWithText( page, 'Settings saved.' );
};

export const saveMultiCurrencySettings = async ( page: Page ) => {
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expectSnackbarWithText( page, 'Currency settings updated.' );
};

export const isMulticurrencyEnabled = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const checkboxTestId = 'multi-currency-toggle';
	return await page.getByTestId( checkboxTestId ).isChecked();
};

export const activateMulticurrency = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const checkboxTestId = 'multi-currency-toggle';
	const wasInitiallyEnabled = await isMulticurrencyEnabled( page );

	if ( ! wasInitiallyEnabled ) {
		await page.getByTestId( checkboxTestId ).check();
		await saveWooPaymentsSettings( page );
	}
	return wasInitiallyEnabled;
};

export const deactivateMulticurrency = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );
	await page.getByTestId( 'multi-currency-toggle' ).uncheck();
	await saveWooPaymentsSettings( page );
};

/**
 * Disables the editor Welcome Guide (and fullscreen mode) via the preferences
 * store. Deterministic alternative to racing a "Close" button.
 *
 * @param {Page} page The page object.
 */
export const disableEditorWelcomeGuide = async ( page: Page ) => {
	// Wait for the preferences store's `set` action, not just `wp.data`: the
	// store can register a few ticks later, and a silent no-op here would leave
	// the guide up — the flakiness this helper exists to remove.
	await page.waitForFunction(
		() => ( window as any ).wp?.data?.dispatch?.( 'core/preferences' )?.set
	);
	await page.evaluate( async () => {
		const prefs = ( window as any ).wp.data.dispatch( 'core/preferences' );
		await prefs.set( 'core/edit-post', 'welcomeGuide', false );
		await prefs.set( 'core/edit-post', 'fullscreenMode', false );
	} );
};

export const addMulticurrencyWidget = async (
	page: Page,
	baseURL: string,
	blocksVersion = false
) => {
	await navigation.goToWidgets( page );
	// Wait for all widgets to load. This is important to prevent flakiness.
	// Note that if the widget area is empty, the spinner will not be shown.
	// Wrapping the check in a try-catch block to fail it soft.
	try {
		await page
			.locator( '.components-spinner' )
			.first()
			.waitFor( { timeout: 2000 } );
		await expect( page.locator( '.components-spinner' ) ).toHaveCount( 0 );
	} catch {}

	if ( await page.getByRole( 'button', { name: 'Close' } ).isVisible() ) {
		await page.getByRole( 'button', { name: 'Close' } ).click();
	}

	// At this point, widgets might still be loading individually.
	await expect( page.locator( '.components-spinner' ) ).toHaveCount( 0 );

	const widgetName = blocksVersion
		? 'Currency Switcher Block'
		: 'Currency Switcher Widget';
	// Locator for the widget once inserted in the editor canvas. Scope the classic
	// match to the inserted block by its (locale-independent) block type: a bare
	// heading match also matches the block-inspector card name, which renders the
	// same text and intermittently makes the guard skip the add (cf. #11844).
	const insertedWidget = blocksVersion
		? page.locator( `[data-title="${ widgetName }"]` )
		: page
				.locator( '[data-type="core/legacy-widget"]' )
				.getByRole( 'heading', { name: widgetName } );

	if ( ( await insertedWidget.count() ) === 0 ) {
		await page.getByRole( 'button', { name: 'Add block' } ).click();
		await page
			.locator( 'input[placeholder="Search"]' )
			.pressSequentially( widgetName, { delay: 20 } );
		await expect(
			page.locator( 'button.components-button[role="option"]' ).first()
		).toBeVisible( { timeout: 5000 } );
		await page
			.locator( 'button.components-button[role="option"]' )
			.first()
			.click();
		// Wait for the newly inserted widget/block to render before clicking Update.
		await insertedWidget.first().waitFor( { timeout: 5000 } );
		// Give the widgets editor a moment to register the inserted block before saving.
		await page.waitForTimeout( 2000 );
		await expect(
			page.getByRole( 'button', { name: 'Update' } )
		).toBeEnabled();
		await page.getByRole( 'button', { name: 'Update' } ).click();
		await expectSnackbarWithText( page, 'Widgets saved.' );
	}

	// The block-widgets editor occasionally reports "Widgets saved." before the
	// widget is actually assigned to the sidebar, leaving the storefront without
	// the switcher (the top flake on shopper-multi-currency-widget). Confirm it
	// persisted before returning so the setup guarantees its postcondition.
	// The assignment can lag well past the test's own 20s wait (observed in CI on
	// the WC 7.7.0 / 9.9.7 shopper jobs), so poll generously — it resolves as soon
	// as the widget is assigned, so the long timeout only applies to a real miss.
	const restApi = new RestAPI( baseURL );
	await expect
		.poll(
			() =>
				restApi.hasWidget(
					'sidebar-1',
					blocksVersion ? 'block' : 'currency_switcher_widget',
					blocksVersion ? 'currency-switcher-holder' : undefined
				),
			{ timeout: 60000 }
		)
		.toBeTruthy();
};

export const removeMultiCurrencyWidgets = async ( baseURL: string ) => {
	const restApi = new RestAPI( baseURL );
	// Delete classic version of the currency switcher widget.
	await restApi.deleteWidgets( 'sidebar-1', 'currency_switcher_widget' );
	// Delete block version of the currency switcher widget.
	await restApi.deleteWidgets(
		'sidebar-1',
		'block',
		'currency-switcher-holder'
	);
};

export const getActiveThemeSlug = async ( page: Page ) => {
	await navigation.goToThemes( page );

	const activeTheme = page.locator( '.theme.active' );

	return ( await activeTheme.getAttribute( 'data-slug' ) ) ?? '';
};

export const activateTheme = async ( page: Page, slug: string ) => {
	await navigation.goToThemes( page );

	const isThemeActive = ( await getActiveThemeSlug( page ) ) === slug;

	if ( ! isThemeActive ) {
		await page
			.locator( `.theme[data-slug="${ slug }"] .button.activate` )
			.click();
		expect( await page.locator( '.notice.updated' ).innerText() ).toContain(
			'New theme activated.'
		);
	}
};

export const disableAllEnabledCurrencies = async ( page: Page ) => {
	await navigation.goToMultiCurrencySettings( page );
	// Loading placeholders have no delete button, so wait for the real rows.
	await expect(
		page
			.locator(
				'.enabled-currencies-list li.enabled-currency:not(.enabled-currency-placeholder)'
			)
			.first()
	).toBeVisible();

	const enabledCurrencies = page.locator( 'li.enabled-currency' );
	const deleteButtons = page.locator(
		'.enabled-currency .enabled-currency__action.delete'
	);

	while ( ( await deleteButtons.count() ) > 0 ) {
		const enabledCount = await enabledCurrencies.count();

		await Promise.all( [
			page.waitForResponse(
				( resp ) =>
					resp.url().includes( 'update-enabled-currencies' ) &&
					resp.request().method() === 'POST' &&
					resp.status() === 200
			),
			deleteButtons.first().click(),
		] );

		// Wait for the list to update so the next click doesn't hit the same row.
		await expect( enabledCurrencies ).toHaveCount( enabledCount - 1 );
	}
};

export const addCurrency = async ( page: Page, currencyCode: string ) => {
	// Default currency.
	if ( currencyCode === 'USD' ) {
		return;
	}

	await navigation.goToMultiCurrencySettings( page );
	await page.getByTestId( 'enabled-currencies-add-button' ).click();

	const checkbox = page.locator(
		`input[type="checkbox"][code="${ currencyCode }"]`
	);

	if ( ! ( await checkbox.isChecked() ) ) {
		await checkbox.check();
	}

	await page.getByRole( 'button', { name: 'Update selected' } ).click();
	await expectSnackbarWithText( page, 'Enabled currencies updated.' );
	await expect(
		page.locator( `li.enabled-currency.${ currencyCode.toLowerCase() }` )
	).toBeVisible();
};

export const restoreCurrencies = async ( page: Page ) => {
	await disableAllEnabledCurrencies( page );
	await page.getByTestId( 'enabled-currencies-add-button' ).click();
	await page.locator( `input[type="checkbox"][code="EUR"]` ).check();
	await page.locator( `input[type="checkbox"][code="GBP"]` ).check();
	await page.getByRole( 'button', { name: 'Update selected' } ).click();
	await expect( page.locator( 'li.enabled-currency.gbp' ) ).toBeVisible();
	await expect( page.locator( 'li.enabled-currency.eur' ) ).toBeVisible();
	await expectSnackbarWithText( page, 'Enabled currencies updated.' );
};

export const removeCurrency = async ( page: Page, currencyCode: string ) => {
	await navigation.goToMultiCurrencySettings( page );
	await page
		.locator(
			`li.enabled-currency.${ currencyCode.toLowerCase() } .enabled-currency__action.delete`
		)
		.click();
	await expectSnackbarWithText( page, 'Enabled currencies updated.' );
	await expect(
		page.locator( `li.enabled-currency.${ currencyCode.toLowerCase() }` )
	).toBeHidden();
};

export const setDefaultCurrency = async (
	page: Page,
	currencyCode: string
) => {
	await navigation.goToWooCommerceSettings( page );

	// Determine if the currency is already set as default.
	const currentCurrencyCode = await page
		.locator( '#woocommerce_currency' )
		.inputValue();
	if ( currentCurrencyCode === currencyCode ) {
		return false;
	}

	// Set default currency.
	await page.locator( '#woocommerce_currency' ).selectOption( currencyCode );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect(
		page.getByText( 'Your settings have been saved.' )
	).toBeVisible();

	return true;
};

export const editCurrency = async ( page: Page, currencyCode: string ) => {
	await navigation.goToMultiCurrencySettings( page );
	await page
		.locator(
			`.enabled-currency.${ currencyCode.toLowerCase() } .enabled-currency__action.edit`
		)
		.click();
	await dataHasLoaded( page );
};

export const setCurrencyRate = async (
	page: Page,
	currencyCode: string,
	rate: string
) => {
	await editCurrency( page, currencyCode );
	await page.getByLabel( 'Manual' ).check();
	await page.getByTestId( 'manual_rate_input' ).fill( rate );
	await saveMultiCurrencySettings( page );
};

export const setCurrencyPriceRounding = async (
	page: Page,
	currencyCode: string,
	rounding: string
) => {
	await editCurrency( page, currencyCode );
	await page.getByTestId( 'price_rounding' ).selectOption( rounding );
	await saveMultiCurrencySettings( page );
};

export const setCurrencyCharmPricing = async (
	page: Page,
	currencyCode: string,
	charmPricing: string
) => {
	await editCurrency( page, currencyCode );
	await page.getByTestId( 'price_charm' ).selectOption( charmPricing );
	await saveMultiCurrencySettings( page );
};

export const enablePaymentMethods = async (
	page: Page,
	paymentMethods: string[]
) => {
	await navigation.goToWooPaymentsSettings( page );
	let atLeastOnePaymentMethodEnabled = false;
	for ( const paymentMethodName of paymentMethods ) {
		if ( ! ( await page.getByLabel( paymentMethodName ).isChecked() ) ) {
			await page.getByLabel( paymentMethodName ).check();
			atLeastOnePaymentMethodEnabled = true;
		}
	}

	if ( atLeastOnePaymentMethodEnabled ) {
		await saveWooPaymentsSettings( page );
	}
};

export const disablePaymentMethods = async (
	page: Page,
	paymentMethods: string[]
) => {
	await navigation.goToWooPaymentsSettings( page );
	let atLeastOnePaymentMethodDisabled = false;

	for ( const paymentMethodName of paymentMethods ) {
		const checkbox = page.getByLabel( paymentMethodName );

		if ( await checkbox.isChecked() ) {
			await checkbox.click();
			atLeastOnePaymentMethodDisabled = true;
		}
	}

	if ( atLeastOnePaymentMethodDisabled ) {
		await saveWooPaymentsSettings( page );
	}
};

export const ensureOrderIsProcessed = async ( page: Page, orderId: string ) => {
	await navigation.goToActionScheduler( page, 'pending', orderId );
	// The hook cell is a td before WP 7.1 and a th from WP 7.1, so match it by class.
	await page.$eval(
		'.column-hook:has-text("wc-admin_import_orders") a:has-text("Run")',
		( el: HTMLLinkElement ) => el.click()
	);
};

export const isWooPayEnabled = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const checkboxTestId = 'woopay-toggle';
	const isEnabled = await page.getByTestId( checkboxTestId ).isChecked();

	return isEnabled;
};

export const activateWooPay = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const checkboxTestId = 'woopay-toggle';
	const wasInitiallyEnabled = await isWooPayEnabled( page );

	if ( ! wasInitiallyEnabled ) {
		await page.getByTestId( checkboxTestId ).check();
		await saveWooPaymentsSettings( page );
	}
	return wasInitiallyEnabled;
};

export const deactivateWooPay = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );
	await page.getByTestId( 'woopay-toggle' ).uncheck();
	await saveWooPaymentsSettings( page );
};

// The express-checkout row has no test id, but its CheckboxControl renders a
// real <label> we can target by text like enablePaymentMethods does. One toggle
// drives both wallets (is_payment_request_enabled).
const expressCheckoutLabel = 'Apple Pay / Google Pay';

export const isExpressCheckoutEnabled = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	return await page.getByLabel( expressCheckoutLabel ).isChecked();
};

export const enableExpressCheckout = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const wasInitiallyEnabled = await isExpressCheckoutEnabled( page );

	if ( ! wasInitiallyEnabled ) {
		await page.getByLabel( expressCheckoutLabel ).check();
		await saveWooPaymentsSettings( page );
	}
	return wasInitiallyEnabled;
};

export const disableExpressCheckout = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	// Idempotent so afterAll restore is safe even when it was already off.
	if ( await page.getByLabel( expressCheckoutLabel ).isChecked() ) {
		await page.getByLabel( expressCheckoutLabel ).uncheck();
		await saveWooPaymentsSettings( page );
	}
};

// Amazon Pay is a separate express-checkout method with its own toggle, not part
// of the Apple Pay / Google Pay switch. Needs the account's amazon_pay capability
// for the checkbox to be actionable.
const amazonPayLabel = 'Amazon Pay';

export const enableAmazonPay = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const wasInitiallyEnabled = await page
		.getByLabel( amazonPayLabel )
		.isChecked();

	if ( ! wasInitiallyEnabled ) {
		await page.getByLabel( amazonPayLabel ).check();
		await saveWooPaymentsSettings( page );
	}
	return wasInitiallyEnabled;
};

export const disableAmazonPay = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	if ( await page.getByLabel( amazonPayLabel ).isChecked() ) {
		await page.getByLabel( amazonPayLabel ).uncheck();
		await saveWooPaymentsSettings( page );
	}
};

export const ensureBlockSettingsPanelIsOpen = async ( page: Page ) => {
	const settingsButton = page.locator(
		'.interface-pinned-items > button[aria-label="Settings"]'
	);
	const isSettingsButtonPressed = await settingsButton.evaluate(
		( node ) => node.getAttribute( 'aria-pressed' ) === 'true'
	);

	if ( ! isSettingsButtonPressed ) {
		await settingsButton.click();
	}
};

export const isCaptureLaterEnabled = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const checkboxTestId = 'capture-later-checkbox';
	const isEnabled = await page.getByTestId( checkboxTestId ).isChecked();

	return isEnabled;
};

export const activateCaptureLater = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );

	const checkboxTestId = 'capture-later-checkbox';
	const wasInitiallyEnabled = await isCaptureLaterEnabled( page );

	if ( ! wasInitiallyEnabled ) {
		await page.getByTestId( checkboxTestId ).click();
		await page
			.getByRole( 'button', { name: 'Enable manual capture' } )
			.click();
		await saveWooPaymentsSettings( page );
	}
	return wasInitiallyEnabled;
};

export const deactivateCaptureLater = async ( page: Page ) => {
	await navigation.goToWooPaymentsSettings( page );
	await page.getByTestId( 'capture-later-checkbox' ).uncheck();
	await saveWooPaymentsSettings( page );
};
