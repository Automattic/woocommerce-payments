/**
 * External dependencies
 */
import { createRequire } from 'node:module';

/**
 * Internal dependencies
 */
import { WCPayAsyncPriceRenderer, createAsyncCurrencyApi } from '../index';

// Resolve the clock through Jest's declared environment dependency.
const requireFromJestEnvironment = createRequire(
	require.resolve( 'jest-environment-jsdom' )
);
const requireFromAbstractEnvironment = createRequire(
	requireFromJestEnvironment.resolve( '@jest/environment-jsdom-abstract' )
);
const { ModernFakeTimers } =
	requireFromAbstractEnvironment( '@jest/fake-timers' );

describe( 'WCPayAsyncPriceRenderer', () => {
	let renderer;
	const cacheKey = 'wcpay_mc_async_config';
	let originalGlobals;
	let originalBody;
	let originalCache;
	const clockTarget = {
		Date,
		setTimeout,
		clearTimeout,
		setInterval,
		clearInterval,
		console,
	};
	let isolatedClock;
	let originalClockGlobals;
	let convertSpy;

	const useIsolatedClock = ( now = 0 ) => {
		// Use a separate Jest clock so a surrounding fixture keeps its pending timers.
		isolatedClock ??= new ModernFakeTimers( {
			config: {},
			global: clockTarget,
		} );
		isolatedClock.useFakeTimers( { now } );
		originalClockGlobals = {
			Date: global.Date,
			setTimeout: global.setTimeout,
			clearTimeout: global.clearTimeout,
		};
		for ( const name of Object.keys( originalClockGlobals ) ) {
			global[ name ] = clockTarget[ name ];
		}
		return isolatedClock;
	};

	const mockConfig = {
		default_currency: 'USD',
		selected_currency: 'EUR',
		charm_only_products: true,
		currencies: {
			USD: {
				code: 'USD',
				symbol: '$',
				rate: 1,
				decimals: 2,
				decimal_sep: '.',
				thousand_sep: ',',
				symbol_pos: 'left',
				rounding: 0,
				charm: 0,
			},
			EUR: {
				code: 'EUR',
				symbol: '\u20ac',
				rate: 0.85,
				decimals: 2,
				decimal_sep: ',',
				thousand_sep: '.',
				symbol_pos: 'right_space',
				rounding: 1,
				charm: -0.01,
			},
			JPY: {
				code: 'JPY',
				symbol: '\u00a5',
				rate: 110.5,
				decimals: 0,
				decimal_sep: '.',
				thousand_sep: ',',
				symbol_pos: 'left',
				rounding: 100,
				charm: 0,
			},
		},
	};

	beforeEach( () => {
		originalClockGlobals = undefined;
		convertSpy = undefined;
		originalGlobals = Object.fromEntries(
			[ 'fetch', 'jQuery', 'wcpayAsyncPriceConfig' ].map( ( name ) => [
				name,
				Object.getOwnPropertyDescriptor( global, name ),
			] )
		);
		originalBody = Array.from( document.body.childNodes );
		originalCache = sessionStorage.getItem( cacheKey );
		document.body.replaceChildren();
		sessionStorage.removeItem( cacheKey );
		renderer = new WCPayAsyncPriceRenderer();
		renderer.config = mockConfig;
	} );

	afterEach( () => {
		try {
			if ( renderer.observer || renderer.wcEventHandler ) {
				renderer.destroy();
			}
		} finally {
			convertSpy?.mockRestore();
			if ( originalClockGlobals ) {
				Object.assign( global, originalClockGlobals );
				isolatedClock.useRealTimers();
			}
			for ( const [ name, descriptor ] of Object.entries(
				originalGlobals
			) ) {
				if ( descriptor ) {
					Object.defineProperty( global, name, descriptor );
				} else {
					delete global[ name ];
				}
			}
			document.body.replaceChildren( ...originalBody );
			if ( originalCache === null ) {
				sessionStorage.removeItem( cacheKey );
			} else {
				sessionStorage.setItem( cacheKey, originalCache );
			}
		}
	} );

	afterAll( () => isolatedClock?.dispose() );

	describe( 'init', () => {
		const apiUrl =
			'https://example.com/wp-json/wc/v3/payments/multi-currency/public/config';

		beforeEach( () => {
			renderer = new WCPayAsyncPriceRenderer();
			global.wcpayAsyncPriceConfig = { apiUrl };
			global.jQuery = jest.fn( () => ( {
				on: jest.fn().mockReturnThis(),
				off: jest.fn(),
			} ) );
		} );

		it( 'fetches config and converts prices on success', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			const span = document.createElement( 'span' );
			span.setAttribute( 'data-wcpay-price', '10' );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			span.appendChild( skeleton );
			document.body.appendChild( span );

			await renderer.init();

			expect( renderer.config ).toEqual( mockConfig );
			expect( span.textContent ).toBe( '8,99\u00a0€' );
			expect( span.classList.contains( 'wcpay-price-converted' ) ).toBe(
				true
			);
		} );

		it( 'shows the geolocation notice after fetching config', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () =>
					Promise.resolve( {
						...mockConfig,
						geolocation_notice: {
							country_name: 'Germany',
							currency_name: 'Euro',
							id: 'def4562',
						},
					} ),
			} );
			const template = document.createElement( 'template' );
			template.id = 'wcpay-geolocation-notice';
			template.innerHTML =
				'<p class="woocommerce-store-notice" style="display:none;"><span data-wcpay-notice-country></span></p>';
			document.body.appendChild( template );

			await renderer.init();

			const notice = document.querySelector(
				'.woocommerce-store-notice'
			);
			expect( notice.textContent ).toBe( 'Germany' );
			expect( notice.style.display ).toBe( 'block' );
		} );

		it( 'syncs the currency switcher after converting prices', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			const select = document.createElement( 'select' );
			select.name = 'currency';
			select.className = 'js-woopayments-currency-switcher';
			[ 'USD', 'EUR' ].forEach( ( code ) => {
				const option = document.createElement( 'option' );
				option.value = code;
				option.textContent = code;
				select.appendChild( option );
			} );
			document.body.appendChild( select );

			await renderer.init();

			// mockConfig.selected_currency is 'EUR'.
			expect( select.value ).toBe( 'EUR' );
		} );

		it( 'shows error state on fetch failure', async () => {
			global.fetch = jest
				.fn()
				.mockRejectedValue( new Error( 'Network error' ) );

			const wrapper = document.createElement( 'span' );
			wrapper.setAttribute( 'data-wcpay-price', '10.00' );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			wrapper.appendChild( skeleton );
			document.body.appendChild( wrapper );

			await renderer.init();

			expect(
				document.querySelector( '.wcpay-price-error' )
			).not.toBeNull();
		} );

		it( 'does not sync the currency switcher when config fetch fails', async () => {
			global.fetch = jest
				.fn()
				.mockRejectedValue( new Error( 'Network error' ) );

			const select = document.createElement( 'select' );
			select.name = 'currency';
			select.className = 'js-woopayments-currency-switcher';
			[ 'USD', 'EUR' ].forEach( ( code ) => {
				const option = document.createElement( 'option' );
				option.value = code;
				option.textContent = code;
				if ( code === 'USD' ) {
					option.selected = true;
				}
				select.appendChild( option );
			} );
			document.body.appendChild( select );

			await renderer.init();

			// On fetch failure the switcher must keep its server-rendered value.
			expect( select.value ).toBe( 'USD' );
		} );

		it( 'only initializes once', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			await renderer.init();
			// A cache hit would hide a second initialization from the fetch spy.
			sessionStorage.removeItem( cacheKey );
			await renderer.init();

			expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'shows error state when config fetch times out', async () => {
			const clock = useIsolatedClock();
			global.fetch = jest
				.fn()
				.mockImplementation( () => new Promise( () => {} ) ); // never resolves

			const wrapper = document.createElement( 'span' );
			wrapper.setAttribute( 'data-wcpay-price', '10.00' );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			wrapper.appendChild( skeleton );
			document.body.appendChild( wrapper );

			const initPromise = renderer.init();
			clock.advanceTimersByTime( 10000 );
			await initPromise;

			expect(
				document.querySelector( '.wcpay-price-error' )
			).not.toBeNull();
		} );
	} );

	describe( 'convertPrice', () => {
		it( 'converts a product price with rate, rounding, and charm', () => {
			// 10.00 USD * 0.85 = 8.50 EUR
			// Rounding 1.00: ceil(8.50 / 1) * 1 = 9
			// Charm: 9 + (-0.01) = 8.99
			const result = renderer.convertPrice( '10.00', 'product' );
			expect( result ).toBe( '8,99' );
		} );

		it( 'converts a shipping price with rounding but no charm (charm_only_products=true)', () => {
			// 10.00 USD * 0.85 = 8.50 EUR
			// Rounding 1.00: ceil(8.50 / 1) * 1 = 9
			// No charm for shipping when charm_only_products is true
			const result = renderer.convertPrice( '10.00', 'shipping' );
			expect( result ).toBe( '9,00' );
		} );

		it( 'applies charm to shipping when charm_only_products is false', () => {
			renderer.config = {
				...mockConfig,
				charm_only_products: false,
			};

			// 10.00 USD * 0.85 = 8.50 EUR
			// Rounding 1.00: ceil(8.50 / 1) * 1 = 9
			// Charm: 9 + (-0.01) = 8.99
			const result = renderer.convertPrice( '10.00', 'shipping' );
			expect( result ).toBe( '8,99' );
		} );

		it( 'converts a tax amount without rounding', () => {
			// 1.50 USD * 0.85 = 1.275 EUR
			// Tax: round to 2 decimals = 1.28
			const result = renderer.convertPrice( '1.50', 'tax' );
			expect( result ).toBe( '1,28' );
		} );

		it( 'converts a coupon amount without rounding', () => {
			// 5.00 USD * 0.85 = 4.25 EUR
			// Coupon: round to 2 decimals = 4.25
			const result = renderer.convertPrice( '5.00', 'coupon' );
			expect( result ).toBe( '4,25' );
		} );

		it( 'converts an exchange_rate amount without rounding', () => {
			// 5.00 USD * 0.85 = 4.25 EUR
			// exchange_rate: round to 2 decimals = 4.25
			const result = renderer.convertPrice( '5.00', 'exchange_rate' );
			expect( result ).toBe( '4,25' );
		} );

		it( 'returns same currency price when selected equals default', () => {
			renderer.config = {
				...mockConfig,
				selected_currency: 'USD',
			};

			const result = renderer.convertPrice( '10.00', 'product' );
			expect( result ).toBe( '10.00' );
		} );

		it( 'never returns negative prices', () => {
			// Small price with large negative charm would go below zero.
			renderer.config = {
				...mockConfig,
				currencies: {
					...mockConfig.currencies,
					EUR: {
						...mockConfig.currencies.EUR,
						charm: -100,
					},
				},
			};

			const result = renderer.convertPrice( '0.50', 'product' );
			expect( result ).toBe( '0,00' );
		} );

		it( 'caches converted prices', () => {
			const result1 = renderer.convertPrice( '10.00', 'product' );
			const result2 = renderer.convertPrice( '10.00', 'product' );
			expect( result1 ).toBe( result2 );
			expect( renderer.cache.size ).toBe( 1 );
		} );

		it( 'evicts oldest cache entry when cache is full', () => {
			// Fill cache to MAX_CACHE_SIZE (500).
			for ( let i = 0; i < 500; i++ ) {
				renderer.convertPrice( String( i + 0.01 ), 'product' );
			}
			expect( renderer.cache.size ).toBe( 500 );

			// Add one more entry, which should evict the first.
			renderer.convertPrice( '999.99', 'product' );
			expect( renderer.cache.size ).toBe( 500 );
			expect( renderer.cache.has( '0.01_product' ) ).toBe( false );
		} );
	} );

	describe( 'convertAmount', () => {
		it( 'returns the converted amount as an unformatted number', () => {
			// 10.00 USD * 0.85 = 8.50, ceil to 9, charm -0.01 = 8.99.
			expect(
				renderer.convertAmount( '10.00', 'product' ).toNumber()
			).toBe( 8.99 );
		} );

		it( 'returns the amount unchanged in the default currency', () => {
			renderer.config = { ...mockConfig, selected_currency: 'USD' };

			expect(
				renderer.convertAmount( '10.00', 'product' ).toNumber()
			).toBe( 10 );
		} );
	} );

	describe( 'getEffectiveCurrency', () => {
		it( 'returns the selected currency', () => {
			expect( renderer.getEffectiveCurrency().code ).toBe( 'EUR' );
		} );

		it( 'falls back to the default currency when the selected one is missing', () => {
			renderer.config = { ...mockConfig, selected_currency: 'GBP' };

			expect( renderer.getEffectiveCurrency().code ).toBe( 'USD' );
		} );
	} );

	describe( 'createAsyncCurrencyApi', () => {
		// The localized store currency: display fields only, no rate,
		// rounding or charm.
		const localizedUsd = {
			code: 'USD',
			symbol: '$',
			decimals: 2,
			decimal_sep: '.',
			thousand_sep: ',',
			symbol_pos: 'left',
		};
		const ready = Promise.resolve( 'eur' );

		// Build the API and let `ready` settle, as scripts are told to.
		const createReadyApi = async () => {
			const api = createAsyncCurrencyApi( renderer, ready );
			await api.ready;
			return api;
		};

		beforeEach( () => {
			global.wcpayAsyncPriceConfig = {
				apiUrl: '',
				defaultCurrency: localizedUsd,
			};
		} );

		afterEach( () => {
			delete global.wcpayAsyncPriceConfig;
		} );

		it( 'exposes the ready promise and a version', () => {
			const api = createAsyncCurrencyApi( renderer, ready );

			expect( api.ready ).toBe( ready );
			expect( api.version ).toBe( 1 );
		} );

		it( 'converts amounts like skeleton prices, as numbers', async () => {
			const api = await createReadyApi();

			expect( api.convert( 10 ) ).toBe( 8.99 );
			expect( api.convert( '10.00', 'shipping' ) ).toBe( 9 );
			expect( api.convert( '1.50', 'tax' ) ).toBe( 1.28 );
		} );

		it( 'matches the cart when unit prices are converted before adding', async () => {
			const api = await createReadyApi();
			const items = [ { price: 16, quantity: 3 } ];

			// The cart converts each unit price: 16 * 0.85 = 13.6, rounded up
			// to 14, charm -0.01 = 13.99, times 3 = 41.97.
			const total = items.reduce(
				( sum, item ) =>
					sum + api.convert( item.price ) * item.quantity,
				0
			);
			expect( api.format( total ) ).toBe( '41,97\u00a0\u20ac' );

			// Converting the total applies rounding and charm once instead.
			expect( api.convert( 48 ) ).toBe( 40.99 );
		} );

		it( 'formats converted amounts in the selected currency', async () => {
			const api = await createReadyApi();

			// 2000.00 USD * 0.85 = 1700, charm -0.01 = 1699.99.
			expect( api.format( api.convert( 2000 ) ) ).toBe(
				'1.699,99\u00a0\u20ac'
			);
		} );

		it( 'returns only the display fields of the selected currency', async () => {
			const api = await createReadyApi();
			const currency = api.getCurrency();

			expect( currency ).toEqual( {
				code: 'EUR',
				symbol: '\u20ac',
				decimals: 2,
				decimal_sep: ',',
				thousand_sep: '.',
				symbol_pos: 'right_space',
			} );
			currency.symbol = 'X';
			expect( mockConfig.currencies.EUR.symbol ).toBe( '\u20ac' );
		} );

		it( 'rejects unsupported types', async () => {
			const api = await createReadyApi();

			expect( () => api.convert( 10, 'fee' ) ).toThrow( TypeError );
			expect( () => api.convert( 10, 'Product' ) ).toThrow( TypeError );
		} );

		it.each( [
			[ 'loaded', mockConfig ],
			[ 'not loaded', null ],
		] )(
			'rejects invalid amounts the same way when the config is %s',
			async ( _, config ) => {
				renderer.config = config;
				const api = await createReadyApi();

				for ( const amount of [
					'',
					'  ',
					'1,50',
					'$10',
					'abc',
					NaN,
					Infinity,
					null,
					undefined,
				] ) {
					expect( () => api.convert( amount ) ).toThrow( TypeError );
					expect( () => api.format( amount ) ).toThrow( TypeError );
				}
			}
		);

		it( 'accepts plain numeric strings', async () => {
			const api = await createReadyApi();

			expect( api.convert( ' 10 ' ) ).toBe( 8.99 );
			expect( api.convert( '.50', 'tax' ) ).toBe( 0.43 );
		} );

		it( 'keeps store-currency amounts when the config did not load', async () => {
			renderer.config = null;
			const api = await createReadyApi();

			expect( api.convert( '10.00' ) ).toBe( 10 );
			expect( api.format( 10 ) ).toBe( '$10.00' );
			expect( api.getCurrency() ).toEqual( localizedUsd );
		} );

		it( 'warns once when called before ready resolves', () => {
			const warn = jest
				.spyOn( console, 'warn' )
				.mockImplementation( () => {} );
			renderer.config = null;
			const api = createAsyncCurrencyApi(
				renderer,
				new Promise( () => {} )
			);

			expect( api.convert( 18 ) ).toBe( 18 );
			expect( api.format( 18 ) ).toBe( '$18.00' );
			expect( warn ).toHaveBeenCalledTimes( 1 );
			expect( warn ).toHaveBeenCalledWith(
				expect.stringContaining( 'before wcpayAsyncCurrency.ready' )
			);
			warn.mockRestore();
		} );

		it( 'does not warn after ready resolves without a config', async () => {
			renderer.config = null;
			const api = await createReadyApi();

			api.convert( 18 );
			expect( console ).not.toHaveWarned();
		} );

		it( 'returns null and plain amounts without any currency data', async () => {
			renderer.config = null;
			delete global.wcpayAsyncPriceConfig.defaultCurrency;
			const api = await createReadyApi();

			expect( api.getCurrency() ).toBeNull();
			expect( api.format( 10 ) ).toBe( '10' );
		} );
	} );

	describe( 'formatPrice', () => {
		it( 'formats number with correct decimals and separators', () => {
			const Decimal = require( 'decimal.js-light' );
			const result = renderer.formatPrice(
				new Decimal( '10.50' ),
				mockConfig.currencies.USD
			);
			expect( result ).toBe( '10.50' );
		} );

		it( 'uses currency decimal separator', () => {
			const Decimal = require( 'decimal.js-light' );
			const result = renderer.formatPrice(
				new Decimal( '8.99' ),
				mockConfig.currencies.EUR
			);
			expect( result ).toBe( '8,99' );
		} );

		it( 'formats zero-decimal currencies correctly', () => {
			const Decimal = require( 'decimal.js-light' );
			const result = renderer.formatPrice(
				new Decimal( '1100' ),
				mockConfig.currencies.JPY
			);
			expect( result ).toBe( '1,100' );
		} );

		it( 'adds thousand separators correctly', () => {
			const Decimal = require( 'decimal.js-light' );
			const result = renderer.formatPrice(
				new Decimal( '1234567.89' ),
				mockConfig.currencies.USD
			);
			expect( result ).toBe( '1,234,567.89' );
		} );
	} );

	describe( 'convertAllPrices', () => {
		it( 'converts skeleton elements to formatted prices', () => {
			// Build test DOM matching SSR markup: wrapper IS woocommerce-Price-amount.
			const span = document.createElement( 'span' );
			span.className =
				'woocommerce-Price-amount amount wcpay-async-price';
			span.setAttribute( 'data-wcpay-price', '10' );
			span.setAttribute( 'data-wcpay-price-type', 'product' );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			span.appendChild( skeleton );
			document.body.appendChild( span );

			renderer.convertAllPrices();

			const el = document.querySelector( '.wcpay-async-price' );
			expect( el.classList.contains( 'wcpay-price-converted' ) ).toBe(
				true
			);
			expect( el.querySelector( '.wcpay-price-skeleton' ) ).toBeNull();
			// The <bdi> is appended directly — no extra wrapper.
			const bdi = el.querySelector( 'bdi' );
			expect( bdi ).not.toBeNull();
			expect( bdi.parentElement ).toBe( el );
			expect( bdi.textContent ).toBe( '8,99\u00a0€' );
			expect(
				bdi.querySelector( '.woocommerce-Price-currencySymbol' )
			).not.toBeNull();
			expect(
				bdi.querySelector( '.woocommerce-Price-currencySymbol' )
					.textContent
			).toBe( '\u20ac' ); // EUR is selected_currency in mockConfig
		} );

		it( 'removes SSR placeholder when converting', () => {
			const span = document.createElement( 'span' );
			span.className =
				'woocommerce-Price-amount amount wcpay-async-price';
			span.setAttribute( 'data-wcpay-price', '10' );
			span.setAttribute( 'data-wcpay-price-type', 'product' );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			span.appendChild( skeleton );
			const placeholder = document.createElement( 'span' );
			placeholder.className =
				'screen-reader-text wcpay-price-placeholder';
			placeholder.textContent = '$10.00';
			span.appendChild( placeholder );
			document.body.appendChild( span );

			renderer.convertAllPrices();

			expect(
				span.querySelector( '.wcpay-price-placeholder' )
			).toBeNull();
		} );

		it( 'skips already converted elements', () => {
			const span = document.createElement( 'span' );
			span.className =
				'woocommerce-Price-amount amount wcpay-async-price wcpay-price-converted';
			span.setAttribute( 'data-wcpay-price', '10' );
			span.setAttribute( 'data-wcpay-price-type', 'product' );
			const bdi = document.createElement( 'bdi' );
			bdi.textContent = '8,99\u00a0\u20ac';
			span.appendChild( bdi );
			document.body.appendChild( span );

			renderer.convertAllPrices();

			// Should still have only one <bdi> (not append another).
			const bdis = span.querySelectorAll( 'bdi' );
			expect( bdis.length ).toBe( 1 );
		} );
	} );

	describe( 'showErrorState', () => {
		const apiUrl =
			'https://example.com/wp-json/wc/v3/payments/multi-currency/public/config';

		const mockDefaultCurrency = {
			code: 'USD',
			symbol: '$',
			rate: 1,
			decimals: 2,
			decimal_sep: '.',
			thousand_sep: ',',
			symbol_pos: 'left',
			rounding: 0,
			charm: 0,
		};

		const createPriceWrapper = ( price = '10.00' ) => {
			const wrapper = document.createElement( 'span' );
			wrapper.setAttribute( 'data-wcpay-price', price );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			wrapper.appendChild( skeleton );
			document.body.appendChild( wrapper );
			return wrapper;
		};

		it( 'formats price with default currency when available', () => {
			global.wcpayAsyncPriceConfig = {
				apiUrl,
				defaultCurrency: mockDefaultCurrency,
			};
			const wrapper = createPriceWrapper( '10.00' );

			renderer.showErrorState();

			expect(
				wrapper.classList.contains( 'wcpay-price-converted' )
			).toBe( true );
			expect(
				wrapper.querySelector( '.wcpay-price-skeleton' )
			).toBeNull();
			// <bdi> is appended directly into wrapper.
			const bdi = wrapper.querySelector( 'bdi' );
			expect( bdi ).not.toBeNull();
			expect( bdi.textContent ).toBe( '$10.00' );
			expect(
				bdi.querySelector( '.woocommerce-Price-currencySymbol' )
			).not.toBeNull();
			expect(
				bdi.querySelector( '.woocommerce-Price-currencySymbol' )
					.textContent
			).toBe( '$' );
		} );

		it( 'removes SSR placeholder when formatting with default currency', () => {
			global.wcpayAsyncPriceConfig = {
				apiUrl,
				defaultCurrency: mockDefaultCurrency,
			};
			const wrapper = createPriceWrapper( '10.00' );
			const placeholder = document.createElement( 'span' );
			placeholder.className =
				'screen-reader-text wcpay-price-placeholder';
			placeholder.textContent = '$10.00';
			wrapper.appendChild( placeholder );

			renderer.showErrorState();

			expect(
				wrapper.querySelector( '.wcpay-price-placeholder' )
			).toBeNull();
		} );

		it( 'keeps SSR placeholder on em-dash fallback so screen readers get the price', () => {
			global.wcpayAsyncPriceConfig = { apiUrl };
			const wrapper = createPriceWrapper( '10.00' );
			const placeholder = document.createElement( 'span' );
			placeholder.className =
				'screen-reader-text wcpay-price-placeholder';
			placeholder.textContent = '$10.00';
			wrapper.appendChild( placeholder );

			renderer.showErrorState();

			expect(
				wrapper.querySelector( '.wcpay-price-placeholder' )
			).not.toBeNull();
		} );

		it( 'shows em dash when no default currency is available', () => {
			global.wcpayAsyncPriceConfig = { apiUrl };
			createPriceWrapper( '10.00' );

			renderer.showErrorState();

			const el = document.querySelector( '.wcpay-price-error' );
			expect( el ).not.toBeNull();
			expect( el.textContent ).toBe( '\u2014' );
		} );
	} );

	describe( 'buildPriceBdi', () => {
		it( 'creates bdi with symbol class for left position', () => {
			const bdi = renderer.buildPriceBdi(
				'10.50',
				mockConfig.currencies.USD
			);
			expect( bdi.tagName ).toBe( 'BDI' );
			const symbol = bdi.querySelector(
				'.woocommerce-Price-currencySymbol'
			);
			expect( symbol ).not.toBeNull();
			expect( symbol.textContent ).toBe( '$' );
			expect( bdi.textContent ).toBe( '$10.50' );
		} );

		it( 'creates correct markup for right_space position', () => {
			const bdi = renderer.buildPriceBdi(
				'8,99',
				mockConfig.currencies.EUR
			);
			const symbol = bdi.querySelector(
				'.woocommerce-Price-currencySymbol'
			);
			expect( symbol.textContent ).toBe( '\u20ac' );
			expect( bdi.textContent ).toBe( '8,99\u00a0\u20ac' );
		} );

		it( 'creates correct markup for left_space position', () => {
			const currency = {
				...mockConfig.currencies.USD,
				symbol_pos: 'left_space',
			};
			const bdi = renderer.buildPriceBdi( '10.50', currency );
			const symbol = bdi.querySelector(
				'.woocommerce-Price-currencySymbol'
			);
			expect( symbol.textContent ).toBe( '$' );
			expect( bdi.textContent ).toBe( '$\u00a010.50' );
		} );

		it( 'creates correct markup for right position', () => {
			const currency = {
				...mockConfig.currencies.USD,
				symbol_pos: 'right',
			};
			const bdi = renderer.buildPriceBdi( '10.50', currency );
			const symbol = bdi.querySelector(
				'.woocommerce-Price-currencySymbol'
			);
			expect( symbol.textContent ).toBe( '$' );
			expect( bdi.textContent ).toBe( '10.50$' );
		} );
	} );

	describe( 'buildPriceText', () => {
		it( 'formats price with left symbol position', () => {
			const result = renderer.buildPriceText(
				'10.50',
				mockConfig.currencies.USD
			);
			expect( result ).toBe( '$10.50' );
		} );

		it( 'formats price with right_space symbol position', () => {
			const result = renderer.buildPriceText(
				'8,99',
				mockConfig.currencies.EUR
			);
			expect( result ).toBe( '8,99\u00a0\u20ac' );
		} );

		it( 'formats price with left_space symbol position', () => {
			const currency = {
				...mockConfig.currencies.USD,
				symbol_pos: 'left_space',
			};
			const result = renderer.buildPriceText( '10.50', currency );
			expect( result ).toBe( '$\u00a010.50' );
		} );

		it( 'formats price with right symbol position', () => {
			const currency = {
				...mockConfig.currencies.USD,
				symbol_pos: 'right',
			};
			const result = renderer.buildPriceText( '10.50', currency );
			expect( result ).toBe( '10.50$' );
		} );
	} );

	describe( 'convertScreenReaderText', () => {
		beforeEach( () => {
			global.wcpayAsyncPriceConfig = {
				apiUrl: 'https://example.com/api',
				srText: {
					sale_original: 'Original price was: %s.',
					sale_current: 'Current price is: %s.',
					range: 'Price range: %1$s through %2$s',
				},
			};
		} );

		it( 'converts sale_original screen-reader-text', () => {
			const span = document.createElement( 'span' );
			span.className = 'screen-reader-text';
			span.setAttribute( 'data-wcpay-sr-type', 'sale_original' );
			span.setAttribute( 'data-wcpay-sr-price', '50' );
			span.textContent = 'Original price was: $50.00.';
			document.body.appendChild( span );

			renderer.convertScreenReaderText();

			expect( span.classList.contains( 'wcpay-sr-converted' ) ).toBe(
				true
			);
			// 50 USD * 0.85 = 42.50, rounded up to 43, charm -0.01 = 42.99
			expect( span.textContent ).toBe(
				'Original price was: 42,99\u00a0\u20ac.'
			);
		} );

		it( 'converts sale_current screen-reader-text', () => {
			const span = document.createElement( 'span' );
			span.className = 'screen-reader-text';
			span.setAttribute( 'data-wcpay-sr-type', 'sale_current' );
			span.setAttribute( 'data-wcpay-sr-price', '35' );
			span.textContent = 'Current price is: $35.00.';
			document.body.appendChild( span );

			renderer.convertScreenReaderText();

			expect( span.classList.contains( 'wcpay-sr-converted' ) ).toBe(
				true
			);
			// 35 USD * 0.85 = 29.75, rounded up to 30, charm -0.01 = 29.99
			expect( span.textContent ).toBe(
				'Current price is: 29,99\u00a0\u20ac.'
			);
		} );

		it( 'handles positional %1$s placeholder in sale template', () => {
			global.wcpayAsyncPriceConfig.srText.sale_original =
				'Original price was: %1$s.';

			const span = document.createElement( 'span' );
			span.className = 'screen-reader-text';
			span.setAttribute( 'data-wcpay-sr-type', 'sale_original' );
			span.setAttribute( 'data-wcpay-sr-price', '50' );
			span.textContent = 'Original price was: $50.00.';
			document.body.appendChild( span );

			renderer.convertScreenReaderText();

			expect( span.classList.contains( 'wcpay-sr-converted' ) ).toBe(
				true
			);
			expect( span.textContent ).toBe(
				'Original price was: 42,99\u00a0\u20ac.'
			);
		} );

		it( 'converts range screen-reader-text', () => {
			const span = document.createElement( 'span' );
			span.className = 'screen-reader-text';
			span.setAttribute( 'data-wcpay-sr-type', 'range' );
			span.setAttribute( 'data-wcpay-sr-price-from', '10' );
			span.setAttribute( 'data-wcpay-sr-price-to', '30' );
			span.textContent = 'Price range: $10.00 through $30.00';
			document.body.appendChild( span );

			renderer.convertScreenReaderText();

			expect( span.classList.contains( 'wcpay-sr-converted' ) ).toBe(
				true
			);
			// 10 * 0.85 = 8.50, rounded up to 9, charm -0.01 = 8.99
			// 30 * 0.85 = 25.50, rounded up to 26, charm -0.01 = 25.99
			expect( span.textContent ).toBe(
				'Price range: 8,99\u00a0\u20ac through 25,99\u00a0\u20ac'
			);
		} );

		it( 'skips already converted elements', () => {
			const span = document.createElement( 'span' );
			span.className = 'screen-reader-text wcpay-sr-converted';
			span.setAttribute( 'data-wcpay-sr-type', 'sale_original' );
			span.setAttribute( 'data-wcpay-sr-price', '50' );
			span.textContent = 'Already converted text';
			document.body.appendChild( span );

			renderer.convertScreenReaderText();

			expect( span.textContent ).toBe( 'Already converted text' );
		} );

		it( 'does nothing when srText config is missing', () => {
			delete global.wcpayAsyncPriceConfig.srText;

			const span = document.createElement( 'span' );
			span.className = 'screen-reader-text';
			span.setAttribute( 'data-wcpay-sr-type', 'sale_original' );
			span.setAttribute( 'data-wcpay-sr-price', '50' );
			span.textContent = 'Original text';
			document.body.appendChild( span );

			renderer.convertScreenReaderText();

			expect( span.textContent ).toBe( 'Original text' );
			expect( span.classList.contains( 'wcpay-sr-converted' ) ).toBe(
				false
			);
		} );
	} );

	describe( 'convertBlockScreenReaderText', () => {
		// Mirrors the markup WooCommerce's product-price block renders for a
		// range-priced product: the visible prices carry the per-product Store
		// API currency, the screen-reader label the (store) global currency.
		const renderBlockPriceRange = ( { srText, min, max } ) => {
			const wrapper = document.createElement( 'span' );
			wrapper.className = 'price wc-block-components-product-price';
			wrapper.innerHTML =
				`<span class="screen-reader-text">${ srText }</span>` +
				'<span aria-hidden="true">' +
				`<span class="wc-block-components-product-price__value">${ min }</span>` +
				'&nbsp;&mdash;&nbsp;' +
				`<span class="wc-block-components-product-price__value">${ max }</span>` +
				'</span>';
			document.body.appendChild( wrapper );
			return wrapper;
		};

		it( 'rebuilds the label from the visible prices', () => {
			const wrapper = renderBlockPriceRange( {
				srText: 'Price between $14.00 and $18.00',
				min: '14,00 €',
				max: '18,00 €',
			} );

			renderer.convertBlockScreenReaderText();

			expect(
				wrapper.querySelector( '.screen-reader-text' ).textContent
			).toBe( 'Price between 14,00 € and 18,00 €' );
		} );

		it( 'picks up a re-rendered block on a second pass', () => {
			const wrapper = renderBlockPriceRange( {
				srText: 'Price between $14.00 and $18.00',
				min: '14,00 €',
				max: '18,00 €',
			} );

			renderer.convertBlockScreenReaderText();

			wrapper.querySelector( '.screen-reader-text' ).textContent =
				'Price between $20.00 and $30.00';
			wrapper.querySelectorAll(
				'.wc-block-components-product-price__value'
			)[ 0 ].textContent = '20,00 €';
			wrapper.querySelectorAll(
				'.wc-block-components-product-price__value'
			)[ 1 ].textContent = '30,00 €';

			renderer.convertBlockScreenReaderText();

			expect(
				wrapper.querySelector( '.screen-reader-text' ).textContent
			).toBe( 'Price between 20,00 € and 30,00 €' );
		} );

		it( 'leaves the label alone when the selected currency is the default', () => {
			renderer.config = { ...mockConfig, selected_currency: 'USD' };
			const wrapper = renderBlockPriceRange( {
				srText: 'Price between $14.00 and $18.00',
				min: '$14.00',
				max: '$18.00',
			} );

			renderer.convertBlockScreenReaderText();

			expect(
				wrapper.querySelector( '.screen-reader-text' ).textContent
			).toBe( 'Price between $14.00 and $18.00' );
		} );

		it( 'leaves sale-price labels alone', () => {
			const wrapper = document.createElement( 'span' );
			wrapper.className = 'price wc-block-components-product-price';
			wrapper.innerHTML =
				'<span class="screen-reader-text">Previous price:</span>' +
				'<del class="wc-block-components-product-price__regular">18,00 €</del>' +
				'<span class="screen-reader-text">Discounted price:</span>' +
				'<ins class="wc-block-components-product-price__value">14,00 €</ins>';
			document.body.appendChild( wrapper );

			renderer.convertBlockScreenReaderText();

			expect(
				wrapper.querySelector( '.screen-reader-text' ).textContent
			).toBe( 'Previous price:' );
		} );

		it( 'leaves server-rendered annotated labels to convertScreenReaderText', () => {
			const wrapper = document.createElement( 'span' );
			wrapper.className = 'price wc-block-components-product-price';
			wrapper.innerHTML =
				'<span class="screen-reader-text" data-wcpay-sr-type="range" ' +
				'data-wcpay-sr-price-from="10" data-wcpay-sr-price-to="30">' +
				'Price range: $10.00 through $30.00</span>' +
				'<span aria-hidden="true">' +
				'<span class="wc-block-components-product-price__value">8,99 €</span>' +
				'<span class="wc-block-components-product-price__value">25,99 €</span>' +
				'</span>';
			document.body.appendChild( wrapper );

			renderer.convertBlockScreenReaderText();

			expect(
				wrapper.querySelector( '.screen-reader-text' ).textContent
			).toBe( 'Price range: $10.00 through $30.00' );
		} );

		it( 'does nothing when the config has not loaded', () => {
			renderer.config = null;
			const wrapper = renderBlockPriceRange( {
				srText: 'Price between $14.00 and $18.00',
				min: '14,00 €',
				max: '18,00 €',
			} );

			expect( () =>
				renderer.convertBlockScreenReaderText()
			).not.toThrow();
			expect(
				wrapper.querySelector( '.screen-reader-text' ).textContent
			).toBe( 'Price between $14.00 and $18.00' );
		} );
	} );

	describe( 'convertAllPrices calls convertScreenReaderText', () => {
		beforeEach( () => {
			global.wcpayAsyncPriceConfig = {
				apiUrl: 'https://example.com/api',
				srText: {
					sale_original: 'Original price was: %s.',
					sale_current: 'Current price is: %s.',
					range: 'Price range: %1$s through %2$s',
				},
			};
		} );

		it( 'converts screen-reader-text alongside skeleton prices', () => {
			// Add a skeleton price element.
			const priceSpan = document.createElement( 'span' );
			priceSpan.className =
				'woocommerce-Price-amount amount wcpay-async-price';
			priceSpan.setAttribute( 'data-wcpay-price', '10' );
			priceSpan.setAttribute( 'data-wcpay-price-type', 'product' );
			const skeleton = document.createElement( 'bdi' );
			skeleton.className = 'wcpay-price-skeleton';
			priceSpan.appendChild( skeleton );
			document.body.appendChild( priceSpan );

			// Add a screen-reader-text element.
			const srSpan = document.createElement( 'span' );
			srSpan.className = 'screen-reader-text';
			srSpan.setAttribute( 'data-wcpay-sr-type', 'sale_original' );
			srSpan.setAttribute( 'data-wcpay-sr-price', '50' );
			srSpan.textContent = 'Original price was: $50.00.';
			document.body.appendChild( srSpan );

			renderer.convertAllPrices();

			expect(
				priceSpan.classList.contains( 'wcpay-price-converted' )
			).toBe( true );
			expect( srSpan.classList.contains( 'wcpay-sr-converted' ) ).toBe(
				true
			);
			expect( srSpan.textContent ).toBe(
				'Original price was: 42,99\u00a0€.'
			);
		} );
	} );

	describe( 'listenToWooCommerceEvents', () => {
		it( 'calls convertAllPrices when a bound WooCommerce event fires', () => {
			let boundHandler;
			const on = jest.fn( ( _event, handler ) => {
				boundHandler = handler;
				return { on: jest.fn() };
			} );
			global.jQuery = jest.fn( () => ( { on, off: jest.fn() } ) );

			renderer.listenToWooCommerceEvents();

			expect(
				on.mock.calls.map( ( [ event ] ) => event ).toSorted()
			).toStrictEqual( [
				'updated_cart_totals',
				'updated_checkout',
				'updated_wc_div',
			] );

			convertSpy = jest
				.spyOn( renderer, 'convertAllPrices' )
				.mockImplementation( () => {} );

			// Simulate WooCommerce firing one of the bound events.
			boundHandler();

			expect( convertSpy ).toHaveBeenCalledTimes( 1 );
		} );
	} );

	describe( 'destroy', () => {
		it( 'disconnects observer and clears cache', () => {
			const disconnectFn = jest.fn();
			renderer.observer = { disconnect: disconnectFn };
			renderer.cache.set( 'test', 'value' );

			renderer.destroy();

			expect( disconnectFn ).toHaveBeenCalledTimes( 1 );
			expect( renderer.observer ).toBeNull();
			expect( renderer.cache.size ).toBe( 0 );
		} );

		it( 'removes jQuery event listeners', () => {
			const offFn = jest.fn().mockReturnThis();
			const onFn = jest.fn().mockReturnThis();
			global.jQuery = jest.fn( () => ( {
				on: onFn,
				off: offFn,
			} ) );

			renderer.listenToWooCommerceEvents();
			const handler = renderer.wcEventHandler;

			renderer.destroy();

			expect( offFn ).toHaveBeenCalledWith(
				'updated_cart_totals updated_checkout updated_wc_div',
				handler
			);
			expect( renderer.wcEventHandler ).toBeNull();
		} );
	} );

	describe( 'decodeCurrencySymbols', () => {
		it( 'decodes HTML entities in currency symbols', () => {
			const config = {
				...mockConfig,
				currencies: {
					EUR: { ...mockConfig.currencies.EUR, symbol: '&euro;' },
					GBP: { ...mockConfig.currencies.EUR, symbol: '&pound;' },
					JPY: { ...mockConfig.currencies.JPY, symbol: '&yen;' },
				},
			};

			renderer.decodeCurrencySymbols( config );

			expect( config.currencies.EUR.symbol ).toBe( '\u20ac' );
			expect( config.currencies.GBP.symbol ).toBe( '\u00a3' );
			expect( config.currencies.JPY.symbol ).toBe( '\u00a5' );
		} );

		it( 'leaves plain symbols unchanged', () => {
			const config = {
				...mockConfig,
				currencies: {
					USD: { ...mockConfig.currencies.USD },
				},
			};

			renderer.decodeCurrencySymbols( config );

			expect( config.currencies.USD.symbol ).toBe( '$' );
		} );

		it( 'handles missing currencies gracefully', () => {
			const config = {};
			expect( () =>
				renderer.decodeCurrencySymbols( config )
			).not.toThrow();
		} );
	} );

	describe( 'fetchConfig', () => {
		const now = Date.parse( '2026-01-15T12:00:00Z' );
		const apiUrl =
			'https://example.com/wp-json/wc/v3/payments/multi-currency/public/config';

		beforeEach( () => {
			useIsolatedClock( now );
			global.wcpayAsyncPriceConfig = { apiUrl };
		} );

		it( 'fetches config from the API URL', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			const config = await renderer.fetchConfig();
			expect( config ).toEqual( mockConfig );
			expect( global.fetch ).toHaveBeenCalledWith( apiUrl );
		} );

		it( 'decodes HTML entity symbols from API response', async () => {
			const apiResponse = {
				...mockConfig,
				currencies: {
					...mockConfig.currencies,
					EUR: {
						...mockConfig.currencies.EUR,
						symbol: '&euro;',
					},
				},
			};

			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( apiResponse ),
			} );

			const config = await renderer.fetchConfig();
			expect( config.currencies.EUR.symbol ).toBe( '\u20ac' );
		} );

		it( 'throws on non-ok response', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: false,
				status: 500,
			} );

			await expect( renderer.fetchConfig() ).rejects.toThrow(
				'Config fetch failed: 500'
			);
		} );

		it( 'stores config in sessionStorage after fetch', async () => {
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			await renderer.fetchConfig();

			const stored = sessionStorage.getItem( cacheKey );
			expect( stored ).not.toBeNull();
			const parsed = JSON.parse( stored );
			expect( parsed.data ).toEqual( mockConfig );
			expect( parsed.timestamp ).toBe( 1768478400000 );
		} );

		it( 'returns cached config without fetching', async () => {
			const entry = {
				data: mockConfig,
				timestamp: Date.now(),
			};
			sessionStorage.setItem( cacheKey, JSON.stringify( entry ) );
			global.fetch = jest.fn();

			const config = await renderer.fetchConfig();

			expect( config ).toEqual( mockConfig );
			expect( global.fetch ).not.toHaveBeenCalled();
		} );

		it( 'fetches fresh config when cache is expired', async () => {
			const entry = {
				data: mockConfig,
				timestamp: Date.now() - 400000, // 6+ minutes ago.
			};
			sessionStorage.setItem( cacheKey, JSON.stringify( entry ) );
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			await renderer.fetchConfig();

			expect( global.fetch ).toHaveBeenCalledWith( apiUrl );
		} );

		it( 'fetches fresh config when sessionStorage has invalid data', async () => {
			sessionStorage.setItem( cacheKey, 'not-json' );
			global.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: () => Promise.resolve( mockConfig ),
			} );

			const config = await renderer.fetchConfig();

			expect( config ).toEqual( mockConfig );
			expect( global.fetch ).toHaveBeenCalled();
		} );
	} );

	describe( 'syncCurrencySwitchers', () => {
		const createSwitcher = (
			selected = 'USD',
			codes = [ 'USD', 'EUR' ]
		) => {
			const select = document.createElement( 'select' );
			select.name = 'currency';
			select.className = 'js-woopayments-currency-switcher';
			codes.forEach( ( code ) => {
				const option = document.createElement( 'option' );
				option.value = code;
				option.textContent = code;
				if ( code === selected ) {
					option.selected = true;
				}
				select.appendChild( option );
			} );
			document.body.appendChild( select );
			return select;
		};

		it( 'syncs the switcher to the selected currency', () => {
			const select = createSwitcher( 'USD', [ 'USD', 'EUR' ] );
			renderer.syncCurrencySwitchers();
			expect( select.value ).toBe( 'EUR' );
		} );

		it( 'leaves the switcher unchanged when the selected currency is not an option', () => {
			const select = createSwitcher( 'USD', [ 'USD', 'GBP' ] );
			renderer.syncCurrencySwitchers();
			expect( select.value ).toBe( 'USD' );
		} );

		it( 'is a no-op when the selected currency is already selected', () => {
			const select = createSwitcher( 'EUR', [ 'USD', 'EUR' ] );
			renderer.syncCurrencySwitchers();
			expect( select.value ).toBe( 'EUR' );
		} );

		it( 'does not throw when no switcher is present', () => {
			expect( () => renderer.syncCurrencySwitchers() ).not.toThrow();
		} );

		it( 'updates every switcher on the page', () => {
			const a = createSwitcher( 'USD', [ 'USD', 'EUR' ] );
			const b = createSwitcher( 'USD', [ 'USD', 'EUR' ] );
			renderer.syncCurrencySwitchers();
			expect( a.value ).toBe( 'EUR' );
			expect( b.value ).toBe( 'EUR' );
		} );

		it( 'does not fire a change event when updating the value', () => {
			const select = createSwitcher( 'USD', [ 'USD', 'EUR' ] );
			const changeHandler = jest.fn();
			select.addEventListener( 'change', changeHandler );
			renderer.syncCurrencySwitchers();
			expect( select.value ).toBe( 'EUR' );
			expect( changeHandler ).not.toHaveBeenCalled();
		} );

		it( 'does nothing when config has no selected_currency', () => {
			renderer.config = { ...mockConfig, selected_currency: '' };
			const select = createSwitcher( 'USD', [ 'USD', 'EUR' ] );
			renderer.syncCurrencySwitchers();
			expect( select.value ).toBe( 'USD' );
		} );
	} );

	describe( 'showGeolocationNotice', () => {
		const NOTICE_ID = 'abc1232';
		const DISMISSAL_COOKIE = `store_notice${ NOTICE_ID }`;

		const createTemplate = () => {
			const template = document.createElement( 'template' );
			template.id = 'wcpay-geolocation-notice';
			template.innerHTML =
				'<p class="woocommerce-store-notice demo_store" data-notice-id="" style="display:none;">' +
				"We noticed you're visiting from <span data-wcpay-notice-country></span>. " +
				"We've updated our prices to <span data-wcpay-notice-currency></span> for your shopping convenience. " +
				'<a href="?currency=USD">Use United States (US) dollar instead.</a>' +
				' <a href="#" class="woocommerce-store-notice__dismiss-link">Dismiss</a></p>';
			document.body.appendChild( template );
		};

		const getNotice = () =>
			document.querySelector( '.woocommerce-store-notice' );

		beforeEach( () => {
			renderer.config = {
				...mockConfig,
				geolocation_notice: {
					country_name: 'Germany',
					currency_name: 'Euro',
					id: NOTICE_ID,
				},
			};
		} );

		afterEach( () => {
			document.cookie = `${ DISMISSAL_COOKIE }=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/`;
		} );

		it( 'fills in the country and currency and shows the notice', () => {
			createTemplate();

			renderer.showGeolocationNotice();

			expect( getNotice().textContent ).toContain(
				"We noticed you're visiting from Germany. We've updated our prices to Euro for your shopping convenience."
			);
			expect( getNotice().dataset.noticeId ).toBe( 'abc1232' );
			expect( getNotice().style.display ).toBe( 'block' );
		} );

		it( 'inserts the names as text, not markup', () => {
			createTemplate();
			renderer.config.geolocation_notice.country_name =
				'<img src="x" onerror="alert(1)">';

			renderer.showGeolocationNotice();

			expect( getNotice().querySelector( 'img' ) ).toBeNull();
			expect(
				getNotice().querySelector( '[data-wcpay-notice-country]' )
					.textContent
			).toBe( '<img src="x" onerror="alert(1)">' );
		} );

		it( 'does nothing when the config has no notice', () => {
			createTemplate();
			renderer.config.geolocation_notice = null;

			renderer.showGeolocationNotice();

			expect( getNotice() ).toBeNull();
		} );

		it( 'does nothing when the page has no template', () => {
			expect( () => renderer.showGeolocationNotice() ).not.toThrow();

			expect( getNotice() ).toBeNull();
		} );

		it( 'keeps the notice hidden after the visitor dismissed it', () => {
			createTemplate();
			document.cookie = `${ DISMISSAL_COOKIE }=hidden; path=/`;

			renderer.showGeolocationNotice();

			expect( getNotice() ).toBeNull();
		} );

		it( 'sets the dismissal cookie and hides the notice on click', () => {
			createTemplate();
			renderer.showGeolocationNotice();

			getNotice()
				.querySelector( '.woocommerce-store-notice__dismiss-link' )
				.click();

			expect( document.cookie ).toContain( 'store_noticeabc1232=hidden' );
			expect( getNotice().style.display ).toBe( 'none' );
		} );

		it.each( [ 'Enter', ' ' ] )( 'dismisses the notice on %p', ( key ) => {
			createTemplate();
			renderer.showGeolocationNotice();

			getNotice()
				.querySelector( '.woocommerce-store-notice__dismiss-link' )
				.dispatchEvent(
					new KeyboardEvent( 'keydown', { key, cancelable: true } )
				);

			expect( document.cookie ).toContain( 'store_noticeabc1232=hidden' );
			expect( getNotice().style.display ).toBe( 'none' );
		} );

		it( 'ignores other keys on the dismiss link', () => {
			createTemplate();
			renderer.showGeolocationNotice();

			getNotice()
				.querySelector( '.woocommerce-store-notice__dismiss-link' )
				.dispatchEvent(
					new KeyboardEvent( 'keydown', { key: 'Tab' } )
				);

			expect( document.cookie ).not.toContain( 'store_noticeabc1232' );
			expect( getNotice().style.display ).toBe( 'block' );
		} );
	} );

	describe( 'observeDynamicContent', () => {
		it( 'debounces rapid DOM mutations into a single convertAllPrices call', async () => {
			const clock = useIsolatedClock();
			convertSpy = jest
				.spyOn( renderer, 'convertAllPrices' )
				.mockImplementation( () => {} );

			renderer.observeDynamicContent();

			// Give each update its own observer callback, 10 ms after the previous one.
			for ( let i = 0; i < 3; i++ ) {
				clock.advanceTimersByTime( 10 );
				const el = document.createElement( 'span' );
				el.setAttribute( 'data-wcpay-price', String( i ) );
				document.body.appendChild( el );
				await Promise.resolve();
			}

			// The previous timeouts should have been canceled.
			clock.advanceTimersByTime( 49 );
			expect( convertSpy ).not.toHaveBeenCalled();
			clock.advanceTimersByTime( 1 );

			expect( convertSpy ).toHaveBeenCalledTimes( 1 );
		} );
	} );
} );
