/**
 * Internal dependencies
 */
import WooPayDirectCheckout from '../woopay-direct-checkout';
import { redirectTo } from 'wcpay/utils/navigation';
import { INJECTED_STATE } from '../../connect/connect-utils';

// jsdom marks `window.location` unforgeable, so the redirect is asserted
// through the `redirectTo` helper the direct-checkout flow calls.
jest.mock( 'wcpay/utils/navigation', () => ( {
	redirectTo: jest.fn(),
} ) );

const WOOPAY_HOST = 'https://woopay.test';
const AJAX_URL = 'https://merchant.test/?wc-ajax=%%endpoint%%';
const MERCHANT_SESSION = {
	blog_id: 29,
	data: { session: 'cart-session', iv: 'cart-iv', hash: 'cart-hash' },
};
const ENCRYPTED_SHOPPER = {
	data: 'Y29ubmVjdC1zaG9wcGVy',
	iv: 'Y29ubmVjdC1pbg==',
	hash: 'Y29ubmVjdC1oYXNo',
};
const MERCHANT_CHECKOUT_URL = 'https://merchant.test/checkout';
const WOOPAY_CHECKOUT_URL =
	'https://woopay.test/woopay?platform_checkout_key=1234567890';
const WOOPAY_MINIMUM_SESSION_URL =
	'https://woopay.test/woopay?checkout_redirect=1&blog_id=1&session=1&iv=1&hash=1';
const UNHANDLED_CHECKOUT_HREF = '#checkout';

const flushPromises = () =>
	new Promise( ( resolve ) => setImmediate( resolve ) );

const click = ( element ) => {
	const event = new MouseEvent( 'click', {
		bubbles: true,
		cancelable: true,
	} );
	let intercepted;
	const preventBrowserNavigation = ( dispatchedEvent ) => {
		if ( dispatchedEvent === event ) {
			// WooPay has already handled the click on document.
			intercepted = dispatchedEvent.defaultPrevented;
			dispatchedEvent.preventDefault();
		}
	};
	window.addEventListener( 'click', preventBrowserNavigation );
	try {
		element.dispatchEvent( event );
		return intercepted;
	} finally {
		window.removeEventListener( 'click', preventBrowserNavigation );
	}
};

describe( 'WooPayDirectCheckout', () => {
	describe( 'addRedirectToWooPayEventListener', () => {
		let classicCheckoutButton;
		let iframe;
		let originalConnect;
		let storeFixtures;
		let connectClock;
		let originalConfig;
		let fetchSession;

		const mountConnect = ( redirectResponse ) => {
			originalConnect = Object.getOwnPropertyDescriptor(
				window,
				'WooPayConnect'
			);
			window.WooPayConnect = {
				iframeInjectedState: INJECTED_STATE.INJECTED,
			};
			iframe = document.createElement( 'iframe' );
			iframe.id = 'woopay-connect-iframe';
			document.body.appendChild( iframe );

			const replies = {
				getIsUserLoggedIn: {
					action: 'get_is_user_logged_in_success',
					value: true,
				},
				getEncryptedData: {
					action: 'get_encrypted_data_success',
					value: ENCRYPTED_SHOPPER,
				},
				setRedirectSessionData: {
					action: 'set_redirect_session_data_success',
					value: redirectResponse,
				},
			};
			return jest
				.spyOn( iframe.contentWindow, 'postMessage' )
				.mockImplementation( ( { action } ) => {
					if ( replies[ action ] ) {
						window.dispatchEvent(
							new MessageEvent( 'message', {
								origin: WOOPAY_HOST,
								source: iframe.contentWindow,
								data: replies[ action ],
							} )
						);
					}
				} );
		};

		const useRealCheckoutSession = ( redirectResponse ) => {
			WooPayDirectCheckout.getWooPayCheckoutUrl.mockRestore();
			fetchSession = jest.spyOn( global, 'fetch' ).mockResolvedValue(
				new Response( JSON.stringify( MERCHANT_SESSION ), {
					headers: { 'Content-Type': 'application/json' },
				} )
			);
			jest.useFakeTimers();
			connectClock = true;
			return mountConnect( redirectResponse );
		};

		const appendCartBlockButton = ( innerHTML ) => {
			const wrapper = document.createElement( 'div' );
			wrapper.className =
				'wp-block-woocommerce-proceed-to-checkout-block';
			wrapper.innerHTML = innerHTML;
			document.body.appendChild( wrapper );
			storeFixtures.push( wrapper );
			return wrapper;
		};

		const appendMiniCartButton = ( href = MERCHANT_CHECKOUT_URL ) => {
			const button = document.createElement( 'a' );
			button.href = href;
			button.className = 'wc-block-mini-cart__footer-checkout';
			document.body.appendChild( button );
			storeFixtures.push( button );
			return button;
		};

		beforeEach( () => {
			storeFixtures = [];
			connectClock = false;
			originalConfig = Object.getOwnPropertyDescriptor(
				window,
				'wcpayConfig'
			);
			window.wcpayConfig = {
				woopayHost: WOOPAY_HOST,
				wcAjaxUrl: AJAX_URL,
				woopaySessionNonce: 'merchant-nonce',
				woopayMinimumSessionData: MERCHANT_SESSION,
			};
			classicCheckoutButton = document.createElement( 'a' );
			classicCheckoutButton.href = MERCHANT_CHECKOUT_URL;
			classicCheckoutButton.classList.add( 'checkout-button' );
			classicCheckoutButton.innerText = 'Proceed to checkout';

			const divContainer = document.createElement( 'div' );
			divContainer.classList.add( 'wc-proceed-to-checkout' );
			divContainer.appendChild( classicCheckoutButton );

			document.body.appendChild( divContainer );
			storeFixtures.push( divContainer );

			jest.spyOn( WooPayDirectCheckout, 'teardown' );
			jest.spyOn(
				WooPayDirectCheckout,
				'getWooPayCheckoutUrl'
			).mockResolvedValue( WOOPAY_CHECKOUT_URL );
			jest.spyOn(
				WooPayDirectCheckout,
				'getWooPayMinimumSessionUrl'
			).mockResolvedValue( WOOPAY_MINIMUM_SESSION_URL );
			jest.spyOn(
				WooPayDirectCheckout,
				'isWooPayReachable'
			).mockResolvedValue( true );
		} );

		afterEach( async () => {
			try {
				if ( connectClock ) {
					await jest.runAllTimersAsync();
				}
			} finally {
				if ( connectClock ) {
					jest.useRealTimers();
				}
				WooPayDirectCheckout.removeRedirectToWooPayEventListener();
				WooPayDirectCheckout.teardown();
				jest.restoreAllMocks();
				if ( originalConfig ) {
					Object.defineProperty(
						window,
						'wcpayConfig',
						originalConfig
					);
				} else {
					delete window.wcpayConfig;
				}
				for ( const element of storeFixtures ) {
					element.remove();
				}
				if ( iframe ) {
					iframe.remove();
					iframe = undefined;
					if ( originalConnect ) {
						Object.defineProperty(
							window,
							'WooPayConnect',
							originalConnect
						);
					} else {
						delete window.WooPayConnect;
					}
				}
			}
		} );

		it( 'redirects a Cart block button rendered after the redirect was enabled', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );

			const container = document.createElement( 'div' );
			container.innerHTML =
				'<div class="wp-block-woocommerce-proceed-to-checkout-block">' +
				'<a href="https://merchant.test/checkout">Proceed to checkout</a></div>';
			document.body.appendChild( container );
			storeFixtures.push( container );

			click( container.querySelector( 'a' ) );
			await flushPromises();

			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).toHaveBeenCalledTimes( 1 );
			expect( redirectTo ).toHaveBeenCalledWith(
				'https://woopay.test/woopay?platform_checkout_key=1234567890'
			);
		} );

		it( 'redirects a new Mini-Cart button when third-party cookies are unavailable', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( false );
			const miniCartButton = appendMiniCartButton();

			click( miniCartButton );
			await flushPromises();

			expect( redirectTo ).toHaveBeenCalledWith(
				'https://woopay.test/woopay?checkout_redirect=1&blog_id=1&session=1&iv=1&hash=1'
			);
		} );

		it( 'uses the login state from the latest call', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( false );
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );

			click( classicCheckoutButton );
			await flushPromises();

			expect(
				WooPayDirectCheckout.getWooPayMinimumSessionUrl
			).not.toHaveBeenCalled();
			expect( redirectTo ).toHaveBeenCalledWith(
				'https://woopay.test/woopay?platform_checkout_key=1234567890'
			);
		} );

		it( 'ignores further checkout clicks while a redirect is in progress', async () => {
			let resolveCheckoutUrl;
			WooPayDirectCheckout.getWooPayCheckoutUrl.mockReturnValue(
				new Promise( ( resolve ) => {
					resolveCheckoutUrl = resolve;
				} )
			);
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			const miniCartButton = appendMiniCartButton();

			click( classicCheckoutButton );
			const secondClick = click( miniCartButton );
			resolveCheckoutUrl( WOOPAY_CHECKOUT_URL );
			await flushPromises();

			expect( secondClick ).toBe( true );
			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).toHaveBeenCalledTimes( 1 );
			expect( redirectTo ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'keeps ignoring checkout clicks after the redirect starts', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );

			click( classicCheckoutButton );
			await flushPromises();
			const clickWhileUnloading = click( classicCheckoutButton );
			await flushPromises();

			expect( clickWhileUnloading ).toBe( true );
			expect( redirectTo ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'redirects again after the page is restored from the back/forward cache', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );

			click( classicCheckoutButton );
			await flushPromises();
			window.dispatchEvent(
				new PageTransitionEvent( 'pageshow', { persisted: true } )
			);
			click( classicCheckoutButton );
			await flushPromises();

			expect( redirectTo ).toHaveBeenCalledTimes( 2 );
		} );

		it( 'does not redirect a click that WooCommerce already prevented', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			const miniCartButton = appendMiniCartButton();
			// The Mini-Cart prevents checkout like this while the cart is updating.
			miniCartButton.addEventListener( 'click', ( event ) =>
				event.preventDefault()
			);

			click( miniCartButton );
			await flushPromises();

			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).not.toHaveBeenCalled();
			expect( redirectTo ).not.toHaveBeenCalled();
		} );

		it( 'does not redirect a disabled checkout button', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			const miniCartButton = appendMiniCartButton(
				UNHANDLED_CHECKOUT_HREF
			);
			miniCartButton.setAttribute( 'aria-disabled', 'true' );

			const intercepted = click( miniCartButton );
			await flushPromises();

			expect( intercepted ).toBe( false );
			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).not.toHaveBeenCalled();
			expect( redirectTo ).not.toHaveBeenCalled();
		} );

		it( 'does not redirect a Cart block button whose link is disabled', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			const cartBlockButton = appendCartBlockButton(
				`<a href="${ UNHANDLED_CHECKOUT_HREF }" aria-disabled="true">Proceed to checkout</a>`
			);

			const intercepted = click( cartBlockButton.querySelector( 'a' ) );
			await flushPromises();

			expect( intercepted ).toBe( false );
			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).not.toHaveBeenCalled();
			expect( redirectTo ).not.toHaveBeenCalled();
		} );

		it( 'lets a checkout button without a link through and keeps handling other buttons', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			const cartBlockButton = appendCartBlockButton(
				'<button type="button">Proceed to checkout</button>'
			);

			const intercepted = click(
				cartBlockButton.querySelector( 'button' )
			);
			await flushPromises();

			expect( intercepted ).toBe( false );
			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).not.toHaveBeenCalled();

			click( classicCheckoutButton );
			await flushPromises();

			expect( redirectTo ).toHaveBeenCalledWith(
				'https://woopay.test/woopay?platform_checkout_key=1234567890'
			);
		} );

		it( 'ignores clicks outside the checkout buttons', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			const otherButton = document.createElement( 'button' );
			document.body.appendChild( otherButton );
			storeFixtures.push( otherButton );

			const intercepted = click( otherButton );
			await flushPromises();

			expect( intercepted ).toBe( false );
			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).not.toHaveBeenCalled();
		} );

		it( 'stops redirecting after repeated enables and one removal', async () => {
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			WooPayDirectCheckout.removeRedirectToWooPayEventListener();
			const miniCartButton = appendMiniCartButton(
				UNHANDLED_CHECKOUT_HREF
			);

			const intercepted = click( miniCartButton );
			await flushPromises();

			expect( intercepted ).toBe( false );
			expect(
				WooPayDirectCheckout.getWooPayCheckoutUrl
			).not.toHaveBeenCalled();
			expect( redirectTo ).not.toHaveBeenCalled();
		} );

		it( 'shows a loading spinner while the shortcode cart redirect is pending', async () => {
			let settle;
			const result = new Promise( ( resolve ) => {
				settle = resolve;
			} );
			WooPayDirectCheckout.getWooPayMinimumSessionUrl.mockReturnValue(
				result
			);
			WooPayDirectCheckout.addRedirectToWooPayEventListener( false );

			try {
				click( classicCheckoutButton );
				await flushPromises();

				expect(
					classicCheckoutButton.querySelector(
						'span.wc-block-components-spinner'
					)
				).toBeVisible();
				expect( redirectTo ).not.toHaveBeenCalled();
			} finally {
				settle( WOOPAY_MINIMUM_SESSION_URL );
				await flushPromises();
			}
		} );

		it( 'should redirect not logged in user to WooPay minimum session URL', async () => {
			WooPayDirectCheckout.getWooPayMinimumSessionUrl.mockRestore();
			WooPayDirectCheckout.addRedirectToWooPayEventListener( false );

			click( classicCheckoutButton );
			await flushPromises();

			expect( WooPayDirectCheckout.teardown ).toHaveBeenCalled();
			expect( redirectTo ).toHaveBeenCalledWith(
				'https://woopay.test/woopay/?checkout_redirect=1&blog_id=29&session=cart-session&iv=cart-iv&hash=cart-hash'
			);
		} );

		it( 'should redirect logged in user to WooPay checkout URL', async () => {
			const sendToWooPay = useRealCheckoutSession( {
				redirect_url: WOOPAY_CHECKOUT_URL,
			} );
			const login = WooPayDirectCheckout.isUserLoggedIn();
			await jest.runOnlyPendingTimersAsync();

			expect( sendToWooPay ).toHaveBeenCalledWith(
				{ action: 'getIsUserLoggedIn' },
				'https://woopay.test'
			);
			const loggedIn = await login;
			expect( loggedIn ).toBe( true );
			WooPayDirectCheckout.addRedirectToWooPayEventListener( loggedIn );

			click( classicCheckoutButton );
			await jest.advanceTimersByTimeAsync( 0 );

			expect( sendToWooPay ).toHaveBeenCalledWith(
				{ action: 'getEncryptedData' },
				'https://woopay.test'
			);
			expect( fetchSession ).toHaveBeenCalledTimes( 1 );
			const [ endpoint, { method, body } ] = fetchSession.mock.calls[ 0 ];
			expect( endpoint ).toBe(
				'https://merchant.test/?wc-ajax=wcpay_get_woopay_session'
			);
			expect( method ).toBe( 'POST' );
			expect( Object.fromEntries( body ) ).toStrictEqual( {
				_ajax_nonce: 'merchant-nonce',
				'encrypted_data[data]': 'Y29ubmVjdC1zaG9wcGVy',
				'encrypted_data[iv]': 'Y29ubmVjdC1pbg==',
				'encrypted_data[hash]': 'Y29ubmVjdC1oYXNo',
			} );
			expect( sendToWooPay ).toHaveBeenCalledWith(
				{
					action: 'setRedirectSessionData',
					value: {
						blog_id: 29,
						data: {
							session: 'cart-session',
							iv: 'cart-iv',
							hash: 'cart-hash',
						},
					},
				},
				'https://woopay.test'
			);
			expect( WooPayDirectCheckout.teardown ).toHaveBeenCalled();
			expect( redirectTo ).toHaveBeenCalledWith(
				'https://woopay.test/woopay?platform_checkout_key=1234567890'
			);
		} );

		it( 'should redirect to merchant checkout if WooPay checkout URL is not available', async () => {
			useRealCheckoutSession( {} );
			const warn = jest
				.spyOn( console, 'warn' )
				.mockImplementation( () => {} );

			WooPayDirectCheckout.addRedirectToWooPayEventListener( true );
			click( classicCheckoutButton );
			await jest.advanceTimersByTimeAsync( 0 );

			expect( warn ).toHaveBeenCalledWith(
				new Error( 'Could not retrieve WooPay checkout URL.' )
			);
			expect( WooPayDirectCheckout.teardown ).toHaveBeenCalled();
			expect( redirectTo ).toHaveBeenCalledWith(
				'https://merchant.test/checkout'
			);
		} );
	} );
} );
