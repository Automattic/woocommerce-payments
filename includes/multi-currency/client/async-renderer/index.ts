/* global wcpayAsyncPriceConfig, jQuery */

/**
 * External dependencies
 */
import Decimal from 'decimal.js-light';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import './style.scss';

const TIMEOUT_MS = 10000;
const MAX_CACHE_SIZE = 500;
const SESSION_CACHE_KEY = 'wcpay_mc_async_config';
const SESSION_CACHE_TTL_MS = 300000; // 5 minutes, matches Cache-Control max-age.

// Markup that still needs a conversion pass when it shows up in the DOM. Block
// prices carry no "converted" marker because blocks re-render them, so they are
// matched unconditionally and reconverted idempotently.
const PENDING_PRICE_SELECTORS = [
	'[data-wcpay-price]:not(.wcpay-price-converted)',
	'[data-wcpay-sr-type]:not(.wcpay-sr-converted)',
	'.wc-block-components-product-price',
];

type SymbolPosition = 'left' | 'left_space' | 'right' | 'right_space';

interface CurrencyConfig {
	code: string;
	symbol: string;
	rate: number;
	decimals: number;
	decimal_sep: string;
	thousand_sep: string;
	symbol_pos: SymbolPosition;
	rounding: number;
	charm: number;
}

/**
 * The fields needed to display an amount in a currency. This is the shape of
 * the localized store currency and of `wcpayAsyncCurrency.getCurrency()`.
 */
type DisplayCurrency = Pick<
	CurrencyConfig,
	| 'code'
	| 'symbol'
	| 'decimals'
	| 'decimal_sep'
	| 'thousand_sep'
	| 'symbol_pos'
>;

interface GeolocationNotice {
	country_name: string;
	currency_name: string;
	id: string;
}

interface PublicConfig {
	default_currency: string;
	selected_currency: string;
	charm_only_products: boolean;
	currencies: Record< string, CurrencyConfig >;
	geolocation_notice?: GeolocationNotice | null;
}

interface SessionCacheEntry {
	data: PublicConfig;
	timestamp: number;
}

const PRICE_TYPES = [
	'product',
	'shipping',
	'tax',
	'coupon',
	'exchange_rate',
] as const;

type PriceType = ( typeof PRICE_TYPES )[ number ];

interface SrTextConfig {
	sale_original: string;
	sale_current: string;
	range: string;
	[ key: string ]: string;
}

declare const wcpayAsyncPriceConfig: {
	apiUrl: string;
	defaultCurrency?: DisplayCurrency;
	srText?: SrTextConfig;
};

declare const jQuery: JQueryStatic | undefined;

interface JQueryStatic {
	( selector: unknown ): JQueryObject;
}

interface JQueryObject {
	on( events: string, handler: () => void ): JQueryObject;
	off( events: string, handler: () => void ): JQueryObject;
}

/**
 * Public API for scripts that calculate prices in the browser, such as
 * product configurators that total their options with JavaScript. Those
 * totals are built from store-currency amounts that the server never wraps
 * in a skeleton, so they need to be converted the same way.
 *
 * The object only exists in cache-optimized mode, and the script loads in the
 * footer, so check for it once the DOM is ready. Wait for `ready` before
 * calling the other methods. If the currency config failed to load, amounts
 * stay in the store currency, matching the fallback used for skeleton prices.
 *
 * See docs/multi-currency-async-currency-api.md.
 */
export interface AsyncCurrencyApi {
	/** API version. Increases when the API changes. */
	version: number;
	/** Resolves to the selected currency code, lowercased. */
	ready: Promise< string >;
	/**
	 * Convert one store-currency price to the selected currency, applying the
	 * same rate, rounding and charm pricing as the server.
	 *
	 * Rounding and charm pricing are applied on every call, so convert each
	 * unit price and then multiply and add, as the cart does. Converting a
	 * total gives a different amount from the one the cart charges.
	 *
	 * Throws a TypeError if the amount is not a finite number or a plain
	 * numeric string such as '1.50', or if the type is not supported.
	 */
	convert( amount: number | string, type?: PriceType ): number;
	/**
	 * Format an already-converted amount as plain text with its currency
	 * symbol, e.g. '$30.80'. Insert it with textContent, not innerHTML.
	 *
	 * Throws a TypeError if the amount is not a finite number or a plain
	 * numeric string.
	 */
	format( amount: number | string ): string;
	/**
	 * The currency prices are displayed in, with its code in uppercase, or
	 * null if no currency data is available.
	 */
	getCurrency(): DisplayCurrency | null;
}

declare global {
	interface Window {
		wcpayAsyncCurrency?: AsyncCurrencyApi;
	}
}

const whenDomReady = (): Promise< void > =>
	document.readyState === 'loading'
		? new Promise( ( resolve ) =>
				document.addEventListener( 'DOMContentLoaded', () => resolve() )
			)
		: Promise.resolve();

/**
 * Async price renderer for cache-optimized multi-currency mode.
 *
 * Fetches currency config from the public REST endpoint and converts
 * all skeleton-wrapped prices on the client side.
 */
class WCPayAsyncPriceRenderer {
	config: PublicConfig | null;
	cache: Map< string, string >;
	initialized: boolean;
	observer: MutationObserver | null;
	wcEventHandler: ( () => void ) | null;
	debounceTimer: ReturnType< typeof setTimeout > | null;

	constructor() {
		this.config = null;
		this.cache = new Map();
		this.initialized = false;
		this.observer = null;
		this.wcEventHandler = null;
		this.debounceTimer = null;
	}

	/**
	 * Initialize the renderer: fetch config, convert prices, observe DOM.
	 */
	async init(): Promise< void > {
		if ( this.initialized ) {
			return;
		}
		this.initialized = true;

		let timeoutId: ReturnType< typeof setTimeout >;
		try {
			const timeoutPromise = new Promise< never >( ( _, reject ) => {
				timeoutId = setTimeout(
					() => reject( new Error( 'Config fetch timeout' ) ),
					TIMEOUT_MS
				);
			} );

			this.config = await Promise.race( [
				this.fetchConfig(),
				timeoutPromise,
			] );
			clearTimeout( timeoutId! );

			this.convertAllPrices();
			this.syncCurrencySwitchers();
			this.showGeolocationNotice();
			this.observeDynamicContent();
			this.listenToWooCommerceEvents();
		} catch ( error ) {
			clearTimeout( timeoutId! );
			this.showErrorState();
		}
	}

	/**
	 * Fetch the public multi-currency config from the REST API.
	 *
	 * Uses sessionStorage to cache the response for 5 minutes, avoiding
	 * a network request on every page navigation within the same session.
	 */
	async fetchConfig(): Promise< PublicConfig > {
		const cached = this.getCachedConfig();
		if ( cached ) {
			return cached;
		}

		const response = await fetch( wcpayAsyncPriceConfig.apiUrl );
		if ( ! response.ok ) {
			throw new Error( `Config fetch failed: ${ response.status }` );
		}
		const config: PublicConfig = await response.json();
		this.decodeCurrencySymbols( config );
		this.cacheConfig( config );
		return config;
	}

	/**
	 * Retrieve cached config from sessionStorage if still valid.
	 */
	getCachedConfig(): PublicConfig | null {
		try {
			const raw = sessionStorage.getItem( SESSION_CACHE_KEY );
			if ( ! raw ) {
				return null;
			}
			const entry: SessionCacheEntry = JSON.parse( raw );
			if ( Date.now() - entry.timestamp > SESSION_CACHE_TTL_MS ) {
				sessionStorage.removeItem( SESSION_CACHE_KEY );
				return null;
			}
			this.decodeCurrencySymbols( entry.data );
			return entry.data;
		} catch {
			return null;
		}
	}

	/**
	 * Store config in sessionStorage with a timestamp.
	 */
	cacheConfig( config: PublicConfig ): void {
		try {
			const entry: SessionCacheEntry = {
				data: config,
				timestamp: Date.now(),
			};
			sessionStorage.setItem(
				SESSION_CACHE_KEY,
				JSON.stringify( entry )
			);
		} catch {
			// sessionStorage unavailable or full — silently skip.
		}
	}

	/**
	 * Decode HTML entities in currency symbols (e.g. &euro; -> EUR symbol).
	 *
	 * Uses a detached textarea element to safely convert HTML entities to
	 * their character equivalents. The textarea is never added to the DOM
	 * and .value always returns plain text, so this is XSS-safe.
	 */
	decodeCurrencySymbols( config: PublicConfig ): void {
		if ( ! config.currencies ) {
			return;
		}
		const textarea = document.createElement( 'textarea' );
		for ( const code of Object.keys( config.currencies ) ) {
			const currency = config.currencies[ code ];
			if ( currency.symbol ) {
				/*
				 * Safe: textarea.value always returns plain text, never HTML.
				 * The textarea is detached (never in DOM) and used solely to
				 * leverage the browser's built-in HTML entity decoder.
				 */
				textarea.innerHTML = currency.symbol; // eslint-disable-line no-unsanitized/property
				currency.symbol = textarea.value;
			}
		}
	}

	/**
	 * Get the currency prices are displayed in: the selected currency, or the
	 * store's default currency when the selected one isn't available.
	 */
	getEffectiveCurrency(): CurrencyConfig {
		const selectedCode = this.config!.selected_currency;
		const selectedCurrency = this.config!.currencies[ selectedCode ];

		return ! selectedCurrency ||
			selectedCode === this.config!.default_currency
			? this.config!.currencies[ this.config!.default_currency ]
			: selectedCurrency;
	}

	/**
	 * Convert an amount to the selected currency, without formatting it.
	 *
	 * This mirrors the PHP conversion in MultiCurrency::get_price() and
	 * MultiCurrency::get_adjusted_price(). Changes here must be kept in sync.
	 */
	convertAmount( price: number | string, type: PriceType | string ): Decimal {
		const selectedCode = this.config!.selected_currency;
		const currency = this.config!.currencies[ selectedCode ];

		if ( ! currency || selectedCode === this.config!.default_currency ) {
			return new Decimal( price );
		}

		let converted = new Decimal( price ).times(
			new Decimal( currency.rate )
		);

		if ( type === 'product' || type === 'shipping' ) {
			// Product and shipping: apply rounding and charm pricing.
			const rounding = new Decimal( currency.rounding );

			if ( rounding.gt( 0 ) ) {
				converted = converted
					.div( rounding )
					.toDecimalPlaces( 0, Decimal.ROUND_CEIL )
					.times( rounding );
			} else {
				converted = converted.toDecimalPlaces(
					currency.decimals,
					Decimal.ROUND_HALF_UP
				);
			}

			// Apply charm pricing based on the PHP filter setting.
			const charmOnlyProducts =
				this.config!.charm_only_products !== false;
			const charmTypes: string[] = charmOnlyProducts
				? [ 'product' ]
				: [ 'product', 'shipping' ];

			if ( charmTypes.includes( type ) ) {
				const charm = new Decimal( currency.charm );
				converted = converted.plus( charm );
			}
		} else {
			// Tax, coupon, exchange_rate, and any unknown types: simple rounding.
			// Using simple rounding as the safe default prevents unintended
			// rounding rules or charm pricing from applying to unknown price types.
			converted = converted.toDecimalPlaces(
				currency.decimals,
				Decimal.ROUND_HALF_UP
			);
		}

		// Never return negative prices.
		if ( converted.lt( 0 ) ) {
			converted = new Decimal( 0 );
		}

		return converted;
	}

	/**
	 * Convert a price value to the selected currency and format the number.
	 */
	convertPrice( price: number | string, type: PriceType | string ): string {
		const cacheKey = `${ price }_${ type }`;
		if ( this.cache.has( cacheKey ) ) {
			return this.cache.get( cacheKey )!;
		}

		const formatted = this.formatPrice(
			this.convertAmount( price, type ),
			this.getEffectiveCurrency()
		);
		this.setCacheEntry( cacheKey, formatted );
		return formatted;
	}

	/**
	 * Add an entry to the price cache with size limit.
	 */
	setCacheEntry( key: string, value: string ): void {
		if ( this.cache.size >= MAX_CACHE_SIZE ) {
			// Remove oldest entry.
			const firstKey = this.cache.keys().next().value;
			if ( firstKey !== undefined ) {
				this.cache.delete( firstKey );
			}
		}
		this.cache.set( key, value );
	}

	/**
	 * Format a price with the currency's formatting settings.
	 *
	 * This intentionally does not use the admin-side `formatCurrency` utility
	 * from `includes/multi-currency/client/utils/currency/`, which depends on
	 * `wcpaySettings` (admin-only global) and heavy packages (@woocommerce/currency,
	 * lodash). Both are unavailable on the storefront. The formatting logic here
	 * should produce equivalent output to `@woocommerce/currency`'s Currency class.
	 */
	formatPrice( price: Decimal, currency: DisplayCurrency ): string {
		const fixed = price.toFixed( currency.decimals );
		const parts = fixed.split( '.' );
		const integerPart = parts[ 0 ];
		const decimalPart = parts[ 1 ] || '';

		// Add thousand separators.
		const formattedInteger = integerPart.replace(
			/\B(?=(\d{3})+(?!\d))/g,
			currency.thousand_sep
		);

		let formattedNumber = formattedInteger;
		if ( currency.decimals > 0 ) {
			formattedNumber += currency.decimal_sep + decimalPart;
		}

		return formattedNumber;
	}

	/**
	 * Build a <bdi> element with the formatted price content.
	 *
	 * The caller is responsible for the outer
	 * <span class="woocommerce-Price-amount amount"> wrapper — the SSR markup
	 * already provides it, so JS only needs to replace the <bdi> contents.
	 *
	 * Produces:
	 *   <bdi><span class="woocommerce-Price-currencySymbol">€</span>22,00</bdi>
	 *
	 * The symbol and number are assembled from separate pieces (mirroring how
	 * PHP's wc_price() uses sprintf with the price_format pattern), so no
	 * string-slicing heuristics are needed.
	 */
	buildPriceBdi(
		formattedNumber: string,
		currency: DisplayCurrency
	): HTMLElement {
		const bdi = document.createElement( 'bdi' );
		const symbolSpan = document.createElement( 'span' );
		symbolSpan.className = 'woocommerce-Price-currencySymbol';
		symbolSpan.textContent = currency.symbol;

		switch ( currency.symbol_pos ) {
			case 'right':
				bdi.appendChild( document.createTextNode( formattedNumber ) );
				bdi.appendChild( symbolSpan );
				break;
			case 'right_space':
				bdi.appendChild( document.createTextNode( formattedNumber ) );
				bdi.appendChild( document.createTextNode( '\u00a0' ) );
				bdi.appendChild( symbolSpan );
				break;
			case 'left_space':
				bdi.appendChild( symbolSpan );
				bdi.appendChild( document.createTextNode( '\u00a0' ) );
				bdi.appendChild( document.createTextNode( formattedNumber ) );
				break;
			default:
				// 'left' or unknown: symbol precedes number with no space.
				bdi.appendChild( symbolSpan );
				bdi.appendChild( document.createTextNode( formattedNumber ) );
		}

		return bdi;
	}

	/**
	 * Build a plain-text formatted price string (e.g. "$50.00", "50,00 €").
	 *
	 * Plain-text counterpart to buildPriceBdi() for use in screen-reader text.
	 *
	 * @param {string} formattedNumber The formatted number string (no symbol).
	 * @param {Object} currency        The currency config object.
	 * @return {string} The formatted price text.
	 */
	buildPriceText(
		formattedNumber: string,
		currency: DisplayCurrency
	): string {
		switch ( currency.symbol_pos ) {
			case 'right':
				return formattedNumber + currency.symbol;
			case 'right_space':
				return formattedNumber + '\u00a0' + currency.symbol;
			case 'left_space':
				return currency.symbol + '\u00a0' + formattedNumber;
			default:
				// 'left' or unknown: symbol precedes number with no space.
				return currency.symbol + formattedNumber;
		}
	}

	/**
	 * Find all skeleton price elements and convert them.
	 */
	convertAllPrices(): void {
		const elements = document.querySelectorAll(
			'[data-wcpay-price]:not(.wcpay-price-converted)'
		);

		const effectiveCurrency = this.getEffectiveCurrency();

		elements.forEach( ( el ) => {
			const price = el.getAttribute( 'data-wcpay-price' );
			const type =
				el.getAttribute( 'data-wcpay-price-type' ) || 'product';

			const converted = this.convertPrice( price!, type );

			// Replace skeleton <bdi> and remove SSR placeholder.
			el.querySelector( '.wcpay-price-skeleton' )?.remove();
			el.querySelector( '.wcpay-price-placeholder' )?.remove();

			el.appendChild(
				this.buildPriceBdi( converted, effectiveCurrency )
			);
			el.classList.add( 'wcpay-price-converted' );
		} );

		this.convertScreenReaderText();
		this.convertBlockScreenReaderText();
	}

	/**
	 * Convert annotated screen-reader-text spans to the target currency.
	 *
	 * Sale price and price range markup contain screen-reader-text spans with
	 * default-currency prices. PHP annotates these with data-wcpay-sr-*
	 * attributes; this method reads the raw prices, converts them, and rebuilds
	 * the text using localized templates from wcpayAsyncPriceConfig.srText.
	 */
	convertScreenReaderText(): void {
		const srConfig =
			typeof wcpayAsyncPriceConfig !== 'undefined'
				? wcpayAsyncPriceConfig.srText
				: undefined;
		if ( ! srConfig ) {
			return;
		}

		const effectiveCurrency = this.getEffectiveCurrency();

		const elements = document.querySelectorAll(
			'[data-wcpay-sr-type]:not(.wcpay-sr-converted)'
		);

		elements.forEach( ( el ) => {
			const type = el.getAttribute( 'data-wcpay-sr-type' );

			if ( type === 'sale_original' || type === 'sale_current' ) {
				const template = srConfig[ type ];
				if ( ! template ) {
					return;
				}
				const rawPrice = el.getAttribute( 'data-wcpay-sr-price' );
				if ( rawPrice === null ) {
					return;
				}
				const converted = this.convertPrice( rawPrice, 'product' );
				const priceText = this.buildPriceText(
					converted,
					effectiveCurrency
				);
				el.textContent = template
					.replace( '%1$s', priceText )
					.replace( '%s', priceText );
				el.classList.add( 'wcpay-sr-converted' );
			} else if ( type === 'range' ) {
				if ( ! srConfig.range ) {
					return;
				}
				const from = el.getAttribute( 'data-wcpay-sr-price-from' );
				const to = el.getAttribute( 'data-wcpay-sr-price-to' );
				if ( from === null || to === null ) {
					return;
				}
				const convertedFrom = this.convertPrice( from, 'product' );
				const convertedTo = this.convertPrice( to, 'product' );
				const fromText = this.buildPriceText(
					convertedFrom,
					effectiveCurrency
				);
				const toText = this.buildPriceText(
					convertedTo,
					effectiveCurrency
				);
				el.textContent = srConfig.range
					.replace( '%1$s', fromText )
					.replace( '%2$s', toText );
				el.classList.add( 'wcpay-sr-converted' );
			}
		} );
	}

	/**
	 * Rewrite WooCommerce Blocks price-range screen-reader labels in the selected currency.
	 *
	 * Blocks build the "Price between X and Y" label with the global
	 * `wcSettings.currency` rather than the per-product Store API currency (see
	 * WooCommerce's `product-price` base component). Cache-optimized mode
	 * deliberately leaves that global as the store currency so the served HTML
	 * stays identical for every visitor, which leaves the label — and only the
	 * label — in the store currency.
	 *
	 * The visible prices next to it already come from the per-product Store API
	 * currency and are correct, so the label is rebuilt from those rendered
	 * values instead of re-converting the raw amounts, which the block markup
	 * does not expose.
	 */
	convertBlockScreenReaderText(): void {
		if (
			! this.config ||
			this.config.selected_currency === this.config.default_currency
		) {
			return;
		}

		const priceElements = document.querySelectorAll(
			'.wc-block-components-product-price'
		);

		priceElements.forEach( ( priceEl ) => {
			// Blocks render the range label as a direct child; SSR prices
			// annotated by AsyncPriceRenderer are handled elsewhere.
			const srEl = priceEl.querySelector(
				':scope > .screen-reader-text:not([data-wcpay-sr-type])'
			);

			// Only the range variant wraps its prices in an aria-hidden span
			// with both ends of the range; sale prices render a single value.
			const values = priceEl.querySelectorAll(
				'[aria-hidden="true"] .wc-block-components-product-price__value'
			);

			if ( ! srEl || values.length < 2 ) {
				return;
			}

			const from = values[ 0 ].textContent?.trim();
			const to = values[ values.length - 1 ].textContent?.trim();

			if ( ! from || ! to ) {
				return;
			}

			const label = sprintf(
				// Uses WC's text domain so the label matches the block's own
				// translation in every locale.
				// eslint-disable-next-line @wordpress/i18n-text-domain
				__( 'Price between %1$s and %2$s', 'woocommerce' ),
				from,
				to
			);

			// Assigning only on change keeps this idempotent, so repeated
			// passes (MutationObserver, WC AJAX events) are free and a block
			// re-render is picked up again.
			if ( srEl.textContent !== label ) {
				srEl.textContent = label;
			}
		} );
	}

	/**
	 * Sync every currency switcher to the selected (localized) currency.
	 *
	 * In cache-optimized mode the switcher's selected <option> is baked into the
	 * cached HTML as the store default (no server-side session), so realign it
	 * client-side to match the converted prices. Assigning select.value does not
	 * fire a change event, so onchange="this.form.submit()" never runs: no
	 * session is created and caching is preserved.
	 */
	syncCurrencySwitchers(): void {
		const selectedCode = this.config?.selected_currency;
		if ( ! selectedCode ) {
			return;
		}

		const selects = document.querySelectorAll< HTMLSelectElement >(
			'select.js-woopayments-currency-switcher'
		);

		selects.forEach( ( select ) => {
			const hasOption = Array.from( select.options ).some(
				( option ) => option.value === selectedCode
			);
			if ( hasOption && select.value !== selectedCode ) {
				select.value = selectedCode;
			}
		} );
	}

	/**
	 * Show the "We noticed you're visiting from…" notice.
	 *
	 * The cached page only carries a <template> with empty slots for the
	 * country and currency names. WooCommerce's store notice script binds on
	 * DOM ready, usually before the config arrives, so this handles show and
	 * dismiss itself. It reuses WooCommerce's cookie, so a dismissal here also
	 * hides the notice the server prints once the visitor has a session.
	 */
	showGeolocationNotice(): void {
		const notice = this.config?.geolocation_notice;
		const template = document.getElementById( 'wcpay-geolocation-notice' );
		if ( ! notice || ! ( template instanceof HTMLTemplateElement ) ) {
			return;
		}

		const cookieName = `store_notice${ notice.id }`;
		const isDismissed = document.cookie
			.split( ';' )
			.some( ( cookie ) => cookie.trim() === `${ cookieName }=hidden` );
		const element = template.content.firstElementChild?.cloneNode( true );
		if ( isDismissed || ! ( element instanceof HTMLElement ) ) {
			return;
		}

		element.dataset.noticeId = notice.id;
		element
			.querySelectorAll( '[data-wcpay-notice-country]' )
			.forEach( ( slot ) => ( slot.textContent = notice.country_name ) );
		element
			.querySelectorAll( '[data-wcpay-notice-currency]' )
			.forEach( ( slot ) => ( slot.textContent = notice.currency_name ) );

		const dismiss = ( event: Event ) => {
			event.preventDefault();
			document.cookie = `${ cookieName }=hidden; path=/`;
			element.style.display = 'none';
		};
		const dismissLink = element.querySelector(
			'.woocommerce-store-notice__dismiss-link'
		);
		dismissLink?.addEventListener( 'click', dismiss );
		dismissLink?.addEventListener( 'keydown', ( event ) => {
			if ( [ 'Enter', ' ' ].includes( ( event as KeyboardEvent ).key ) ) {
				dismiss( event );
			}
		} );

		document.body.appendChild( element );
		// WooCommerce's stylesheet hides the notice by default, so clearing
		// the inline style isn't enough.
		element.style.display = 'block';
	}

	/**
	 * Set up a MutationObserver to convert prices in dynamically added content.
	 */
	observeDynamicContent(): void {
		this.observer = new MutationObserver( ( mutations ) => {
			let hasNewPrices = false;

			for ( const mutation of mutations ) {
				for ( const node of mutation.addedNodes ) {
					if ( node.nodeType !== Node.ELEMENT_NODE ) {
						continue;
					}

					const el = node as Element;
					const matchesAny = PENDING_PRICE_SELECTORS.some(
						( selector ) =>
							el.matches?.( selector ) ||
							el.querySelector?.( selector )
					);

					if ( matchesAny ) {
						hasNewPrices = true;
						break;
					}
				}

				if ( hasNewPrices ) {
					break;
				}
			}

			if ( hasNewPrices ) {
				clearTimeout( this.debounceTimer! );
				this.debounceTimer = setTimeout(
					() => this.convertAllPrices(),
					50
				);
			}
		} );

		this.observer.observe( document.body, {
			childList: true,
			subtree: true,
		} );
	}

	/**
	 * Listen to WooCommerce AJAX events that may update price markup.
	 *
	 * These jQuery-triggered events fire when WooCommerce replaces HTML
	 * fragments after AJAX operations (e.g., updating cart, refreshing
	 * checkout). The MutationObserver handles generic DOM changes, but
	 * these events provide a reliable trigger for WC-specific updates
	 * where replaced HTML may contain new skeleton price elements.
	 */
	listenToWooCommerceEvents(): void {
		if ( typeof jQuery === 'undefined' ) {
			return;
		}

		this.wcEventHandler = () => this.convertAllPrices();

		const events = [
			'updated_cart_totals',
			'updated_checkout',
			'updated_wc_div',
		];

		events.forEach( ( event ) => {
			jQuery!( document.body ).on( event, this.wcEventHandler! );
		} );
	}

	/**
	 * Show error state on all skeleton elements when config fetch fails.
	 *
	 * If the default currency is available in wcpayAsyncPriceConfig, formats
	 * the raw default-currency price as a fallback instead of showing an em dash.
	 * The default currency data is store-wide (not per-user) so it is safe to
	 * include in the cached page via wp_localize_script.
	 */
	showErrorState(): void {
		const defaultCurrency = wcpayAsyncPriceConfig.defaultCurrency;
		const elements = document.querySelectorAll(
			'[data-wcpay-price]:not(.wcpay-price-converted)'
		);

		elements.forEach( ( el ) => {
			const skeleton = el.querySelector( '.wcpay-price-skeleton' );
			const rawPrice = el.getAttribute( 'data-wcpay-price' );

			if ( defaultCurrency && rawPrice !== null ) {
				try {
					const formatted = this.formatPrice(
						new Decimal( rawPrice ),
						defaultCurrency
					);
					skeleton?.remove();
					// Remove placeholder; the converted element replaces it.
					el.querySelector( '.wcpay-price-placeholder' )?.remove();
					el.appendChild(
						this.buildPriceBdi( formatted, defaultCurrency )
					);
					el.classList.add( 'wcpay-price-converted' );
					return;
				} catch ( e ) {
					// Fall through to em dash error state.
				}
			}

			// Em dash fallback: placeholder stays for screen readers.
			if ( skeleton ) {
				skeleton.classList.remove( 'wcpay-price-skeleton' );
				skeleton.classList.add( 'wcpay-price-error' );
				skeleton.textContent = '\u2014';
			}
		} );
	}

	/**
	 * Clean up the observer and event listeners.
	 */
	destroy(): void {
		if ( this.observer ) {
			this.observer.disconnect();
			this.observer = null;
		}

		if ( this.wcEventHandler && typeof jQuery !== 'undefined' ) {
			jQuery!( document.body ).off(
				'updated_cart_totals updated_checkout updated_wc_div',
				this.wcEventHandler
			);
			this.wcEventHandler = null;
		}

		clearTimeout( this.debounceTimer! );
		this.debounceTimer = null;
		this.cache.clear();
		this.initialized = false;
		this.config = null;
	}
}

/**
 * Plain decimal strings accepted by the public API, e.g. '10', '-1.5', '.50'.
 */
const NUMERIC_STRING = /^-?(\d+(\.\d*)?|\.\d+)$/;

/**
 * Validate an amount passed to the public API.
 *
 * Empty and locale-formatted strings, such as '' or '1,50', are rejected in
 * every state, so a script gets the same error before and after the config
 * loads.
 *
 * @param {unknown} amount The amount to check.
 * @param {string}  method The API method, for the error message.
 * @return {number|string} The amount, unchanged.
 */
const validateAmount = ( amount: unknown, method: string ): number | string => {
	if ( typeof amount === 'number' && Number.isFinite( amount ) ) {
		return amount;
	}

	if ( typeof amount === 'string' && NUMERIC_STRING.test( amount.trim() ) ) {
		return amount.trim();
	}

	throw new TypeError(
		`wcpayAsyncCurrency.${ method }(): amount must be a finite number or a numeric string like '1.50', got ${ JSON.stringify(
			amount
		) }.`
	);
};

/**
 * Pick the display fields of a currency, so rate, rounding and charm stay
 * internal.
 *
 * @param {DisplayCurrency} currency The currency.
 * @return {DisplayCurrency} A copy with only the display fields.
 */
const toDisplayCurrency = ( currency: DisplayCurrency ): DisplayCurrency => ( {
	code: currency.code?.toUpperCase(),
	symbol: currency.symbol,
	decimals: currency.decimals,
	decimal_sep: currency.decimal_sep,
	thousand_sep: currency.thousand_sep,
	symbol_pos: currency.symbol_pos,
} );

/**
 * Build the public `window.wcpayAsyncCurrency` API around a renderer.
 *
 * @param {WCPayAsyncPriceRenderer} renderer The renderer that owns the config.
 * @param {Promise<string>}         ready    Resolves once the config is loaded.
 * @return {AsyncCurrencyApi} The public API.
 */
const createAsyncCurrencyApi = (
	renderer: WCPayAsyncPriceRenderer,
	ready: Promise< string >
): AsyncCurrencyApi => {
	let settled = false;
	let warned = false;
	const markSettled = () => {
		settled = true;
	};
	ready.then( markSettled, markSettled );

	// Calls before `ready` get store-currency results while the page's own
	// prices are about to convert, so tell the developer once.
	const warnIfEarly = ( method: string ) => {
		if ( settled || warned ) {
			return;
		}
		warned = true;
		// eslint-disable-next-line no-console
		console.warn(
			`wcpayAsyncCurrency.${ method }() was called before wcpayAsyncCurrency.ready resolved, so it used the store currency. Await wcpayAsyncCurrency.ready first.`
		);
	};

	const getDisplayCurrency = (): DisplayCurrency | null => {
		if ( renderer.config ) {
			return toDisplayCurrency( renderer.getEffectiveCurrency() );
		}

		const defaultCurrency = wcpayAsyncPriceConfig.defaultCurrency;
		return defaultCurrency ? toDisplayCurrency( defaultCurrency ) : null;
	};

	return {
		version: 1,
		ready,
		convert: ( amount, type = 'product' ) => {
			const value = validateAmount( amount, 'convert' );

			if ( ! ( PRICE_TYPES as readonly string[] ).includes( type ) ) {
				throw new TypeError(
					`wcpayAsyncCurrency.convert(): unsupported type ${ JSON.stringify(
						type
					) }. Use one of: ${ PRICE_TYPES.join( ', ' ) }.`
				);
			}

			warnIfEarly( 'convert' );

			return renderer.config
				? renderer.convertAmount( value, type ).toNumber()
				: Number( value );
		},
		format: ( amount ) => {
			const value = validateAmount( amount, 'format' );
			warnIfEarly( 'format' );

			const currency = getDisplayCurrency();
			if ( ! currency ) {
				return String( value );
			}

			return renderer.buildPriceText(
				renderer.formatPrice( new Decimal( value ), currency ),
				currency
			);
		},
		getCurrency: () => {
			warnIfEarly( 'getCurrency' );
			return getDisplayCurrency();
		},
	};
};

// Export for testing.
export { WCPayAsyncPriceRenderer, createAsyncCurrencyApi };

// Initialize when DOM is ready.
if ( typeof wcpayAsyncPriceConfig !== 'undefined' ) {
	const renderer = new WCPayAsyncPriceRenderer();

	// ECE awaits `ready` before calling stripe.elements so it doesn't race
	// the REST fetch. Scripts that total prices in the browser await it
	// before converting their amounts.
	window.wcpayAsyncCurrency = createAsyncCurrencyApi(
		renderer,
		whenDomReady()
			.then( () => renderer.init() )
			.then( () =>
				( renderer.config?.selected_currency ?? '' ).toLowerCase()
			)
	);
}
