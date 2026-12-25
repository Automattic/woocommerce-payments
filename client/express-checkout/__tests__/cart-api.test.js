/**
 * External dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import $ from 'jquery';

/**
 * Internal dependencies
 */
import { classicPageListeners } from '../__fixtures__/classic-page';
import { replaceProperties } from '../__fixtures__/properties';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

describe( 'ExpressCheckoutCartApi', () => {
	let ExpressCheckoutCartApi;
	let rememberElementCurrency;
	let restoreConfig;
	let restoreNonceMiddleware;

	beforeEach( () => {
		restoreConfig = replaceProperties( global, {
			wcpayExpressCheckoutParams: {
				nonce: {
					store_api_nonce: 'global_store_api_nonce',
					tokenized_cart_nonce: 'global_tokenized_cart_nonce',
					tokenized_cart_session_nonce:
						'global_tokenized_cart_session_nonce',
				},
				checkout: { currency_code: 'USD' },
			},
		} );
		restoreNonceMiddleware = replaceProperties( apiFetch, {
			setNonce: undefined,
		} );
		delete apiFetch.setNonce;
		// Each shopper scenario starts with its own nonce and currency caches.
		jest.isolateModules( () => {
			ExpressCheckoutCartApi = require( '../cart-api' ).default;
			( {
				rememberElementCurrency,
			} = require( '../utils/element-currency-cache' ) );
		} );
	} );

	afterEach( () => {
		apiFetch.mockReset();
		restoreNonceMiddleware();
		restoreConfig();
	} );

	it( 'should allow to create an anonymous cart for a specific class instance, without affecting other instances', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'product';
		const headers = new Headers();
		headers.append(
			'X-WooPayments-Tokenized-Cart-Session',
			'tokenized_cart_session'
		);
		headers.append( 'Nonce', 'nonce-value' );
		apiFetch.mockResolvedValue( {
			headers: headers,
			json: () => Promise.resolve( {} ),
		} );

		const api = new ExpressCheckoutCartApi();
		const anotherApi = new ExpressCheckoutCartApi();

		api.useSeparateCart();
		await api.getCart();

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'GET',
				path: expect.stringContaining( '/wc/store/v1/cart' ),
				headers: expect.objectContaining( {
					'X-WooPayments-Tokenized-Cart-Session': '',
					'X-WooPayments-Tokenized-Cart-Session-Nonce':
						'global_tokenized_cart_session_nonce',
					'X-WooPayments-Tokenized-Cart-Nonce':
						'global_tokenized_cart_nonce',
					Nonce: 'global_store_api_nonce',
				} ),
			} )
		);

		apiFetch.mockClear();
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );

		await anotherApi.updateCustomer( {
			billing_address: { last_name: 'Last' },
		} );
		expect( apiFetch ).toHaveBeenNthCalledWith(
			1,
			expect.objectContaining( {
				method: 'POST',
				path: '/wc/store/v1/cart/update-customer?currency=USD',
				// The refreshed Store API nonce belongs to both carts. The session belongs to `api`.
				headers: {
					'X-WooPayments-Tokenized-Cart': true,
					'X-WooPayments-Tokenized-Cart-Session-Nonce':
						'global_tokenized_cart_session_nonce',
					'X-WooPayments-Tokenized-Cart-Nonce':
						'global_tokenized_cart_nonce',
					Nonce: 'nonce-value',
				},
				data: { billing_address: { last_name: 'Last' } },
			} )
		);

		await api.updateCustomer( {
			billing_address: { first_name: 'First' },
		} );
		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				method: 'POST',
				path: expect.stringContaining(
					'/wc/store/v1/cart/update-customer'
				),
				headers: expect.objectContaining( {
					'X-WooPayments-Tokenized-Cart': true,
					'X-WooPayments-Tokenized-Cart-Session-Nonce':
						'global_tokenized_cart_session_nonce',
					'X-WooPayments-Tokenized-Cart-Nonce':
						'global_tokenized_cart_nonce',
					'X-WooPayments-Tokenized-Cart-Session':
						'tokenized_cart_session',
					Nonce: 'nonce-value',
				} ),
				data: expect.objectContaining( {
					billing_address: { first_name: 'First' },
				} ),
			} )
		);
	} );

	it( 'should call `/cart/update-customer` with the global headers if the cart is not anonymous', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		const api = new ExpressCheckoutCartApi();

		await api.updateCustomer( {
			billing_address: { last_name: 'Last' },
		} );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'POST',
				path: expect.stringContaining(
					'/wc/store/v1/cart/update-customer'
				),
				// in this case, no additional headers should have been submitted.
				headers: expect.objectContaining( {
					'X-WooPayments-Tokenized-Cart': true,
					'X-WooPayments-Tokenized-Cart-Nonce':
						'global_tokenized_cart_nonce',
				} ),
				data: expect.objectContaining( {
					billing_address: { last_name: 'Last' },
				} ),
			} )
		);
	} );

	it( 'should store received header information for subsequent usage', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		const headers = new Headers();
		headers.append( 'Nonce', 'nonce-value' );
		apiFetch.mockResolvedValue( {
			headers,
			json: () => Promise.resolve( {} ),
		} );
		const api = new ExpressCheckoutCartApi();

		await api.getCart();

		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'GET',
				path: expect.stringContaining( '/wc/store/v1/cart' ),
				headers: expect.objectContaining( {
					'X-WooPayments-Tokenized-Cart-Nonce':
						'global_tokenized_cart_nonce',
				} ),
			} )
		);

		await api.updateCustomer( {
			billing_address: { last_name: 'Last' },
		} );
		expect( apiFetch ).toHaveBeenCalledWith(
			expect.objectContaining( {
				method: 'POST',
				path: expect.stringContaining(
					'/wc/store/v1/cart/update-customer'
				),
				// in this case, no additional headers should have been submitted.
				headers: expect.objectContaining( {
					'X-WooPayments-Tokenized-Cart': true,
					'X-WooPayments-Tokenized-Cart-Nonce':
						'global_tokenized_cart_nonce',
					Nonce: 'nonce-value',
				} ),
			} )
		);
	} );

	// Regression test for WOOPMNT-6135.
	it( 'should keep sending the page-localized store_api_nonce when responses lack a rotating Nonce header', async () => {
		// On shortcode checkout the custom session handler does not engage,
		// and responses may not carry a rotating Nonce header. Reading
		// `response.headers.get( 'Nonce' )` returns `null` in that case, and
		// we must not let that overwrite the working store_api_nonce default
		// on the next request — otherwise it serializes to the literal string
		// "null" and the Store API rejects with `woocommerce_rest_missing_nonce`.
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		const api = new ExpressCheckoutCartApi();

		await api.getCart();
		await api.updateCustomer( {
			billing_address: { last_name: 'Last' },
		} );

		const updateCustomerCall = apiFetch.mock.calls[ 1 ][ 0 ];
		expect( updateCustomerCall.headers.Nonce ).toBe(
			'global_store_api_nonce'
		);
	} );

	// Regression test for WOOPMNT-6135.
	it( 'should omit the session-nonce header on non-product contexts so it never serializes as "undefined"', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		const api = new ExpressCheckoutCartApi();

		await api.getCart();

		const callArgs = apiFetch.mock.calls[ 0 ][ 0 ];
		expect( callArgs.headers ).not.toHaveProperty(
			'X-WooPayments-Tokenized-Cart-Session-Nonce'
		);
	} );

	it( 'placeOrder forwards the cached element currency on the X-WooPayments-Payment-Currency header', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		rememberElementCurrency( 'eur' );

		const api = new ExpressCheckoutCartApi();
		await api.placeOrder( { payment_method: 'woocommerce_payments' } );

		const callArgs = apiFetch.mock.calls[ 0 ][ 0 ];

		expect( callArgs.headers[ 'X-WooPayments-Payment-Currency' ] ).toBe(
			'eur'
		);
	} );

	it( 'placeOrder omits the X-WooPayments-Payment-Currency header when no element currency was cached', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );

		const api = new ExpressCheckoutCartApi();
		await api.placeOrder( { payment_method: 'woocommerce_payments' } );

		const callArgs = apiFetch.mock.calls[ 0 ][ 0 ];

		expect( callArgs.headers ).not.toHaveProperty(
			'X-WooPayments-Payment-Currency'
		);
	} );

	it( 'should send the session-nonce header on product contexts', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'product';
		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		const api = new ExpressCheckoutCartApi();

		await api.getCart();

		const callArgs = apiFetch.mock.calls[ 0 ][ 0 ];
		expect(
			callArgs.headers[ 'X-WooPayments-Tokenized-Cart-Session-Nonce' ]
		).toBe( 'global_tokenized_cart_session_nonce' );
	} );

	it( 'should use the nonces refreshed by a failed request on every instance', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'product';
		const headers = new Headers();
		headers.append( 'Nonce', 'fresh_store_api_nonce' );
		headers.append(
			'X-WooPayments-Tokenized-Cart-Nonce',
			'fresh_tokenized_cart_nonce'
		);
		headers.append(
			'X-WooPayments-Tokenized-Cart-Session-Nonce',
			'fresh_tokenized_cart_session_nonce'
		);
		apiFetch.mockRejectedValueOnce( { headers } );

		apiFetch.setNonce = jest.fn();

		await expect(
			new ExpressCheckoutCartApi().placeOrder( {} )
		).rejects.toEqual( { headers } );

		expect( apiFetch.setNonce ).toHaveBeenCalledWith( headers );

		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		const retryApi = new ExpressCheckoutCartApi();
		retryApi.useSeparateCart();
		await retryApi.getCart();

		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				headers: expect.objectContaining( {
					Nonce: 'fresh_store_api_nonce',
					'X-WooPayments-Tokenized-Cart-Nonce':
						'fresh_tokenized_cart_nonce',
					'X-WooPayments-Tokenized-Cart-Session-Nonce':
						'fresh_tokenized_cart_session_nonce',
				} ),
			} )
		);
	} );

	it( 'should keep the Store API nonce from an error response', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'cart';
		const staleHeaders = new Headers();
		staleHeaders.append( 'Nonce', 'stale_store_api_nonce' );
		apiFetch.mockResolvedValueOnce( {
			headers: staleHeaders,
			json: () => Promise.resolve( {} ),
		} );
		const api = new ExpressCheckoutCartApi();
		await api.getCart();

		const errorHeaders = new Headers();
		errorHeaders.append( 'Nonce', 'fresh_store_api_nonce' );
		apiFetch.mockRejectedValueOnce( { headers: errorHeaders } );
		await expect( api.placeOrder( {} ) ).rejects.toBeDefined();

		apiFetch.mockResolvedValue( {
			headers: new Headers(),
			json: () => Promise.resolve( {} ),
		} );
		await api.getCart();

		expect( apiFetch.mock.calls[ 2 ][ 0 ].headers.Nonce ).toBe(
			'fresh_store_api_nonce'
		);
	} );

	it( 'should keep the refreshed WooPayments nonces when a response only carries the Store API nonce', async () => {
		global.wcpayExpressCheckoutParams.button_context = 'product';
		const freshHeaders = new Headers();
		freshHeaders.append( 'Nonce', 'fresh_store_api_nonce' );
		freshHeaders.append(
			'X-WooPayments-Tokenized-Cart-Nonce',
			'fresh_tokenized_cart_nonce'
		);
		freshHeaders.append(
			'X-WooPayments-Tokenized-Cart-Session-Nonce',
			'fresh_tokenized_cart_session_nonce'
		);
		const storeApiOnlyHeaders = new Headers();
		storeApiOnlyHeaders.append( 'Nonce', 'newer_store_api_nonce' );
		apiFetch
			.mockResolvedValueOnce( {
				headers: freshHeaders,
				json: () => Promise.resolve( {} ),
			} )
			.mockResolvedValue( {
				headers: storeApiOnlyHeaders,
				json: () => Promise.resolve( {} ),
			} );
		const api = new ExpressCheckoutCartApi();

		await api.getCart();
		await api.getCart();
		await api.getCart();

		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				headers: expect.objectContaining( {
					Nonce: 'newer_store_api_nonce',
					'X-WooPayments-Tokenized-Cart-Nonce':
						'fresh_tokenized_cart_nonce',
					'X-WooPayments-Tokenized-Cart-Session-Nonce':
						'fresh_tokenized_cart_session_nonce',
				} ),
			} )
		);
	} );

	describe( 'when the page nonces expired', () => {
		const invalidNonceError = (
			code = 'woocommerce_rest_invalid_nonce'
		) => {
			const headers = new Headers();
			headers.append( 'Nonce', 'fresh_store_api_nonce' );
			headers.append(
				'X-WooPayments-Tokenized-Cart-Nonce',
				'fresh_tokenized_cart_nonce'
			);
			headers.append(
				'X-WooPayments-Tokenized-Cart-Session-Nonce',
				'fresh_tokenized_cart_session_nonce'
			);
			const error = {
				status: 403,
				headers,
				json: () => Promise.resolve( { code } ),
			};
			error.clone = () => error;

			return error;
		};

		it( 'should retry once with the fresh nonces from the rejection', async () => {
			global.wcpayExpressCheckoutParams.button_context = 'product';
			const variationForm = document.createElement( 'form' );
			variationForm.className = 'cart variations_form';
			variationForm.innerHTML = `
				<div class="variations">
					<label for="pa_color">Color</label>
					<select id="pa_color" data-attribute_name="attribute_pa_color">
						<option value="blue" selected>Blue</option>
					</select>
				</div>
				<div class="single_variation_wrap">
					<input type="hidden" name="product_id" value="41">
					<div class="quantity"><input class="qty" value="3"></div>
				</div>
			`;
			document.body.appendChild( variationForm );
			const listeners = classicPageListeners( $ );
			const restoreJQuery = replaceProperties( global, { jQuery: $ } );
			apiFetch.mockRejectedValueOnce( invalidNonceError() );
			apiFetch.mockResolvedValueOnce( {
				headers: new Headers(),
				json: () => Promise.resolve( { items: [] } ),
			} );

			try {
				let api;
				const stopCollecting = listeners.start();
				try {
					jest.isolateModules( () => {
						require( '../shortcode-buttons-express/compatibility/wc-product-page' );
						const CartApi = require( '../cart-api' ).default;
						api = new CartApi();
					} );
				} finally {
					stopCollecting();
				}

				api.useSeparateCart();
				await expect( api.addProductToCart() ).resolves.toStrictEqual( {
					items: [],
				} );

				const selectedVariation = expect.arrayContaining( [
					{ attribute: 'Color', value: 'blue' },
					{ attribute: 'attribute_pa_color', value: 'blue' },
				] );
				expect(
					apiFetch.mock.calls.map( ( [ request ] ) => request )
				).toStrictEqual( [
					{
						method: 'POST',
						parse: false,
						path: '/wc/store/v1/cart/add-item?currency=USD',
						data: {
							id: 41,
							quantity: 3,
							variation: selectedVariation,
						},
						headers: {
							Nonce: 'global_store_api_nonce',
							'X-WooPayments-Tokenized-Cart-Nonce':
								'global_tokenized_cart_nonce',
							'X-WooPayments-Tokenized-Cart-Session-Nonce':
								'global_tokenized_cart_session_nonce',
							'X-WooPayments-Tokenized-Cart-Session': '',
						},
					},
					{
						method: 'POST',
						parse: false,
						path: '/wc/store/v1/cart/add-item?currency=USD',
						data: {
							id: 41,
							quantity: 3,
							variation: selectedVariation,
						},
						headers: {
							Nonce: 'fresh_store_api_nonce',
							'X-WooPayments-Tokenized-Cart-Nonce':
								'fresh_tokenized_cart_nonce',
							'X-WooPayments-Tokenized-Cart-Session-Nonce':
								'fresh_tokenized_cart_session_nonce',
							'X-WooPayments-Tokenized-Cart-Session': '',
						},
					},
				] );
				for ( const [ { data } ] of apiFetch.mock.calls ) {
					expect( data.variation ).toHaveLength( 2 );
				}
			} finally {
				listeners.dispose();
				variationForm.remove();
				restoreJQuery();
			}
		} );

		it( 'should tell the Blocks nonce middleware about the fresh nonce before retrying', async () => {
			global.wcpayExpressCheckoutParams.button_context = 'product';
			const error = invalidNonceError();
			error.headers.delete( 'X-WooPayments-Tokenized-Cart-Nonce' );
			error.headers.delete(
				'X-WooPayments-Tokenized-Cart-Session-Nonce'
			);
			apiFetch.mockRejectedValueOnce( error );
			apiFetch.mockResolvedValueOnce( {
				headers: new Headers(),
				json: () => Promise.resolve( {} ),
			} );
			apiFetch.setNonce = jest.fn();

			await new ExpressCheckoutCartApi().addProductToCart();

			expect( apiFetch.setNonce ).toHaveBeenCalledWith( error.headers );
			expect(
				apiFetch.setNonce.mock.invocationCallOrder[ 0 ]
			).toBeLessThan( apiFetch.mock.invocationCallOrder[ 1 ] );
		} );

		it( 'should not retry more than once', async () => {
			global.wcpayExpressCheckoutParams.button_context = 'product';
			const secondError = invalidNonceError();
			apiFetch.mockRejectedValueOnce( invalidNonceError() );
			apiFetch.mockRejectedValueOnce( secondError );

			await expect(
				new ExpressCheckoutCartApi().addProductToCart()
			).rejects.toBe( secondError );

			expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'should not retry other errors', async () => {
			global.wcpayExpressCheckoutParams.button_context = 'product';
			const error = invalidNonceError( 'woocommerce_rest_cart_error' );
			apiFetch.mockRejectedValueOnce( error );

			await expect(
				new ExpressCheckoutCartApi().addProductToCart()
			).rejects.toBe( error );

			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} );
	} );
} );
