/* eslint-disable testing-library/no-wait-for-multiple-assertions */
/**
 * External dependencies
 */
import { act, screen, render, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { WoopayExpressCheckoutButton } from '../woopay-express-checkout-button';
import { expressCheckoutIframe } from '../express-checkout-iframe';
import WCPayAPI from 'wcpay/checkout/api';
import request from 'wcpay/checkout/utils/request';
import { getConfig } from 'utils/checkout';
import useExpressCheckoutProductHandler from '../use-express-checkout-product-handler';
import { showErrorMessage } from 'wcpay/checkout/woopay/express-button/utils';
import WooPayFirstPartyAuth from '../woopay-first-party-auth';
import { INJECTED_STATE } from '../../connect/connect-utils';

jest.mock( 'wcpay/checkout/utils/request', () =>
	jest.fn( () => Promise.resolve( {} ) )
);
jest.mock( 'wcpay/checkout/woopay/express-button/utils', () => ( {
	...jest.requireActual( 'wcpay/checkout/woopay/express-button/utils' ),
	showErrorMessage: jest.fn(),
} ) );
jest.mock( 'utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

jest.mock( '../express-checkout-iframe', () => ( {
	__esModule: true,
	expressCheckoutIframe: jest.fn(),
} ) );

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );

jest.mock( '../use-express-checkout-product-handler', () => jest.fn() );

const AJAX_URL = 'https://merchant.test/?wc-ajax=%%endpoint%%';
const STORE_SESSION = {
	blog_id: 38,
	data: {
		session: 'checkout-session',
		iv: 'checkout-iv',
		hash: 'checkout-hash',
	},
};

const runPendingTimersAndPromises = async () => {
	await act( async () => {
		jest.runAllTimers();
	} );
};

describe( 'WoopayExpressCheckoutButton', () => {
	const buttonSettings = {
		type: 'default',
		height: '48px',
		size: 'medium',
		theme: 'dark',
	};
	const mockRequest = jest.fn().mockResolvedValue( true );
	const mockAddToCart = jest.fn().mockResolvedValue( {} );
	const api = new WCPayAPI( {}, mockRequest );

	let iframe;
	let originalGlobals;
	let defaultPage;
	let originalHistoryState;
	let addToCartButton;
	let fakeClock;
	let originalSessionConnect;

	const useFakeClock = () => {
		fakeClock = true;
		jest.useFakeTimers();
	};

	beforeEach( () => {
		originalGlobals = [ 'WooPayConnect', 'wcpayConfig' ].map( ( key ) => [
			key,
			Object.getOwnPropertyDescriptor( window, key ),
		] );
		defaultPage = window.location.href;
		originalHistoryState = window.history.state;
		originalSessionConnect = WooPayFirstPartyAuth.sessionConnect;
		WooPayFirstPartyAuth.sessionConnect = undefined;
		window.WooPayConnect = { iframeInjectedState: INJECTED_STATE.INJECTED };
		window.wcpayConfig = {};
		iframe = document.createElement( 'iframe' );
		iframe.id = 'woopay-connect-iframe';
		document.body.appendChild( iframe );

		jest.spyOn( window, 'alert' ).mockImplementation( () => {} );
		request.mockResolvedValue( {} );
		expressCheckoutIframe.mockImplementation( () => jest.fn() );
		getConfig.mockImplementation(
			( key ) =>
				( {
					woopayHost: 'https://pay.woo.com',
					wcAjaxUrl: AJAX_URL,
					isWoopayFirstPartyAuthEnabled: true,
				} )[ key ]
		);
		useExpressCheckoutProductHandler.mockImplementation( () => ( {
			addToCart: mockAddToCart,
		} ) );
	} );

	afterEach( async () => {
		try {
			if ( fakeClock ) {
				await act( async () => {
					await jest.runOnlyPendingTimersAsync();
				} );
			}
		} finally {
			WooPayFirstPartyAuth.sessionConnect?.detachMessageListener();
			WooPayFirstPartyAuth.sessionConnect = originalSessionConnect;
			jest.restoreAllMocks();
			request.mockReset();
			expressCheckoutIframe.mockReset();
			getConfig.mockReset();
			useExpressCheckoutProductHandler.mockReset();
			iframe.remove();
			addToCartButton?.remove();
			addToCartButton = undefined;
			window.history.replaceState(
				originalHistoryState,
				'',
				defaultPage
			);
			for ( const [ key, descriptor ] of originalGlobals ) {
				if ( descriptor ) {
					Object.defineProperty( window, key, descriptor );
				} else {
					delete window[ key ];
				}
			}
			if ( fakeClock ) {
				jest.useRealTimers();
				fakeClock = false;
			}
		}
	} );

	test( 'renders as a link when first-party auth is enabled', () => {
		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		const link = screen.queryByRole( 'link', { name: 'WooPay' } );
		expect( link ).toBeInTheDocument();
		expect( link.tagName ).toBe( 'A' );
		expect( link ).toHaveAttribute( 'href', 'https://pay.woo.com/woopay/' );
	} );

	test( 'renders as a button when first-party auth is disabled', () => {
		getConfig.mockImplementation( ( v ) => {
			return v === 'isWoopayFirstPartyAuthEnabled' ? false : 'foo';
		} );
		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		const button = screen.queryByRole( 'button', { name: 'WooPay' } );
		expect( button ).toBeInTheDocument();
		expect( button.tagName ).toBe( 'BUTTON' );
		expect( button ).toHaveAttribute( 'type', 'button' );
	} );

	test( 'link variant disables navigation until the merchant session request settles', async () => {
		let settle;
		const pending = new Promise( ( resolve ) => {
			settle = resolve;
		} );
		request.mockReturnValueOnce( pending );

		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		const link = screen.getByRole( 'link', { name: 'WooPay' } );
		expect( link ).toHaveAttribute( 'href', 'https://pay.woo.com/woopay/' );
		expect( link ).not.toHaveAttribute( 'aria-disabled' );

		try {
			await userEvent.click( link );

			expect( link ).toHaveAttribute( 'aria-disabled', 'true' );
			expect( link ).not.toHaveAttribute( 'href' );
		} finally {
			await act( async () => {
				settle( { success: false } );
				await pending;
			} );
		}

		expect( link ).not.toHaveAttribute( 'aria-disabled' );
		expect( link ).toHaveAttribute( 'href', 'https://pay.woo.com/woopay/' );
	} );

	test( 'respect buttonAttributes API when available ', () => {
		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
				buttonAttributes={ {
					height: '55',
					borderRadius: '20',
				} }
			/>
		);

		const link = screen.queryByRole( 'link', { name: 'WooPay' } );
		expect( link.getAttribute( 'style' ) ).toBe(
			'height: 55px; border-radius: 20px;'
		);
	} );

	test( 'does not prefetch session data by default', async () => {
		useFakeClock();
		getConfig.mockImplementation( ( v ) => {
			switch ( v ) {
				case 'wcAjaxUrl':
					return AJAX_URL;
				case 'woopaySessionNonce':
					return 'sessionnonce';
				case 'billing_email':
					return 'test@test.com';
				case 'key':
					return 'testkey';
				case 'order_id':
					return 1;
				default:
					return 'foo';
			}
		} );
		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		await runPendingTimersAndPromises();
		expect( request ).not.toHaveBeenCalled();
		expect( expressCheckoutIframe ).not.toHaveBeenCalled();
	} );

	test( 'hands the checkout session to WooPay after clicking the express button', async () => {
		useFakeClock();
		const origin = window.location.origin;
		// The same-document response lets jsdom perform the real browser assignment.
		window.history.replaceState( null, '', '/woopay/' );
		getConfig.mockImplementation(
			( key ) =>
				( {
					woopayHost: origin,
					wcAjaxUrl: AJAX_URL,
					isWoopayFirstPartyAuthEnabled: true,
					woopaySessionNonce: 'sessionnonce',
					billing_email: 'test@test.com',
					key: 'testkey',
					order_id: 1,
				} )[ key ]
		);
		request.mockResolvedValueOnce( STORE_SESSION );
		const postMessage = jest
			.spyOn( iframe.contentWindow, 'postMessage' )
			.mockImplementation( ( message ) => {
				if ( message.action === 'setPreemptiveSessionData' ) {
					window.dispatchEvent(
						new MessageEvent( 'message', {
							source: iframe.contentWindow,
							origin,
							data: {
								action: 'set_preemptive_session_data_success',
								value: {
									redirect_url:
										origin + '/woopay/#ready-to-pay',
								},
							},
						} )
					);
				}
			} );

		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		await userEvent.click( screen.getByRole( 'link', { name: 'WooPay' } ) );
		await act( async () => {
			await jest.advanceTimersByTimeAsync( 0 );
		} );

		expect( request ).toHaveBeenCalledWith(
			'https://merchant.test/?wc-ajax=wcpay_get_woopay_session',
			{
				_ajax_nonce: 'sessionnonce',
				order_id: 1,
				key: 'testkey',
				billing_email: 'test@test.com',
				appearance: null,
			}
		);
		expect( postMessage ).toHaveBeenCalledWith(
			{
				action: 'setPreemptiveSessionData',
				value: {
					blog_id: 38,
					data: {
						session: 'checkout-session',
						iv: 'checkout-iv',
						hash: 'checkout-hash',
					},
				},
			},
			origin
		);
		expect( window.location.href ).toBe( origin + '/woopay/#ready-to-pay' );
		expect( expressCheckoutIframe ).not.toHaveBeenCalled();
	} );

	describe( 'when the store refuses the session', () => {
		const STORE_MESSAGE =
			'WooPay couldn’t load this order. Please reload the page and try again.';

		const clickButton = async ( context ) => {
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ {
						...buttonSettings,
						context,
					} }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
				/>
			);

			await userEvent.click(
				screen.queryByRole( 'link', { name: 'WooPay' } )
			);
		};

		test( "shows the store's message", async () => {
			request.mockResolvedValueOnce( {
				success: false,
				data: STORE_MESSAGE,
				code: 'woopay_pay_for_order_unavailable',
			} );

			await clickButton( 'pay_for_order' );

			await waitFor( () => {
				expect( showErrorMessage ).toHaveBeenCalledWith(
					'pay_for_order',
					'WooPay couldn’t load this order. Please reload the page and try again.'
				);
			} );
		} );

		test( 'keeps the generic message for other refusals, such as an expired nonce', async () => {
			request.mockResolvedValueOnce( {
				success: false,
				data: 'You aren’t authorized to do that.',
			} );

			await clickButton( 'pay_for_order' );

			await waitFor( () => {
				expect( showErrorMessage ).toHaveBeenCalledWith(
					'pay_for_order',
					'Something went wrong. Please try again.'
				);
			} );
		} );

		test( 'shows a generic message when the store sends none', async () => {
			request.mockResolvedValueOnce( {} );

			await clickButton( 'pay_for_order' );

			await waitFor( () => {
				expect( showErrorMessage ).toHaveBeenCalledWith(
					'pay_for_order',
					'Something went wrong. Please try again.'
				);
			} );
		} );
	} );

	test( 'call `expressCheckoutIframe` on button click when `isPreview` is false', async () => {
		getConfig.mockImplementation( ( v ) => {
			return v === 'isWoopayFirstPartyAuthEnabled' ? false : 'foo';
		} );
		render(
			<WoopayExpressCheckoutButton
				isPreview={ false }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		const expressButton = screen.queryByRole( 'button', {
			name: 'WooPay',
		} );
		await userEvent.click( expressButton );

		expect( expressCheckoutIframe ).toHaveBeenCalledWith(
			api,
			buttonSettings.context,
			'#email'
		);
	} );

	test( 'should not call `expressCheckoutIframe` or request session data on button click when `isPreview` is true', async () => {
		useFakeClock();
		render(
			<WoopayExpressCheckoutButton
				isPreview={ true }
				buttonSettings={ buttonSettings }
				api={ api }
				isProductPage={ false }
				emailSelector="#email"
			/>
		);

		const expressButton = screen.queryByRole( 'link', {
			name: 'WooPay',
		} );
		await userEvent.click( expressButton );

		await runPendingTimersAndPromises();
		expect( request ).not.toHaveBeenCalled();
		expect( expressCheckoutIframe ).not.toHaveBeenCalled();
	} );

	describe( 'Preferred Card Display', () => {
		let getBoundingClientRectSpy;

		beforeEach( () => {
			// Mock button width to be above BUTTON_WIDTH_THRESHOLD (140)
			// so the button renders in "wide" mode.
			getBoundingClientRectSpy = jest
				.spyOn( HTMLElement.prototype, 'getBoundingClientRect' )
				.mockReturnValue( { width: 300 } );
		} );

		afterEach( () => {
			getBoundingClientRectSpy.mockRestore();
		} );

		test( 'renders card brand logo and last4 when preferredCard is provided', () => {
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
					preferredCard={ { brand: 'visa', last4: '4242' } }
				/>
			);

			const cardBrandImg = screen.getByAltText( 'Visa' );
			expect( cardBrandImg ).toBeInTheDocument();
			expect( cardBrandImg ).toHaveAttribute(
				'src',
				'assets/images/woopay-icons/visa.svg'
			);
			expect(
				screen.getByLabelText( 'WooPay with Visa ending in 4242' )
			).toBeInTheDocument();
			expect( screen.getByText( '4242' ) ).toBeInTheDocument();
		} );

		test( 'normalizes american_express display_brand to amex icon', () => {
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
					preferredCard={ {
						brand: 'american_express',
						last4: '1008',
					} }
				/>
			);

			const cardBrandImg = screen.getByAltText( 'American Express' );
			expect( cardBrandImg ).toBeInTheDocument();
			expect( cardBrandImg ).toHaveAttribute(
				'src',
				'assets/images/woopay-icons/amex.svg'
			);
			expect( screen.getByText( '1008' ) ).toBeInTheDocument();
		} );

		test( 'renders default button text when preferredCard is null', () => {
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
					preferredCard={ null }
				/>
			);

			expect( screen.getByLabelText( 'WooPay' ) ).toBeInTheDocument();
			expect( screen.queryByText( '4242' ) ).not.toBeInTheDocument();
		} );

		test( 'falls back to default text for unknown card brand', () => {
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
					preferredCard={ {
						brand: 'unknown_brand',
						last4: '1234',
					} }
				/>
			);

			// Unknown brand should fall back to default button text
			expect( screen.getByLabelText( 'WooPay' ) ).toBeInTheDocument();
			expect( screen.queryByText( '1234' ) ).not.toBeInTheDocument();
		} );

		test( 'hides card info when button is narrow', () => {
			getBoundingClientRectSpy.mockReturnValue( { width: 100 } );

			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
					preferredCard={ { brand: 'visa', last4: '4242' } }
				/>
			);

			// Card info should not render in narrow mode
			expect( screen.queryByAltText( 'Visa' ) ).not.toBeInTheDocument();
			expect( screen.queryByText( '4242' ) ).not.toBeInTheDocument();
		} );

		test( 'hides card info when button is wide but below card display threshold', () => {
			getBoundingClientRectSpy.mockReturnValue( { width: 180 } );

			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ false }
					emailSelector="#email"
					preferredCard={ { brand: 'visa', last4: '4242' } }
				/>
			);

			// Button is wide enough for text but not for card info
			expect( screen.queryByAltText( 'Visa' ) ).not.toBeInTheDocument();
			expect( screen.queryByText( '4242' ) ).not.toBeInTheDocument();
		} );
	} );

	describe( 'Product Page', () => {
		test( 'does not prefetch session data by default', async () => {
			useFakeClock();
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ true }
					emailSelector="#email"
				/>
			);

			await runPendingTimersAndPromises();
			expect( request ).not.toHaveBeenCalled();
		} );

		test( 'should show an alert when clicking the button when add to cart button is disabled', async () => {
			getConfig.mockImplementation( ( v ) => {
				return v === 'isWoopayFirstPartyAuthEnabled' ? false : 'foo';
			} );
			useExpressCheckoutProductHandler.mockImplementation( () => ( {
				addToCart: mockAddToCart,
			} ) );

			// Add a disabled add to cart button to the DOM.
			addToCartButton = document.createElement( 'button' );
			addToCartButton.classList.add( 'single_add_to_cart_button' );
			addToCartButton.classList.add( 'disabled' );
			addToCartButton.classList.add( 'wc-variation-selection-needed' );
			document.body.appendChild( addToCartButton );

			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ true }
					emailSelector="#email"
				/>
			);

			const expressButton = screen.queryByRole( 'button', {
				name: 'WooPay',
			} );

			await userEvent.click( expressButton );

			expect( window.alert ).toHaveBeenCalledWith(
				'Please select your product options before proceeding.'
			);
		} );

		test( 'call `addToCart` and `expressCheckoutIframe` on express button click on product page', async () => {
			getConfig.mockImplementation( ( v ) => {
				return v === 'isWoopayFirstPartyAuthEnabled' ? false : 'foo';
			} );
			useExpressCheckoutProductHandler.mockImplementation( () => ( {
				addToCart: mockAddToCart,
				getProductData: jest.fn().mockReturnValue( {} ),
			} ) );
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ true }
					emailSelector="#email"
				/>
			);

			const expressButton = screen.queryByRole( 'button', {
				name: 'WooPay',
			} );

			await userEvent.click( expressButton );

			expect( mockAddToCart ).toHaveBeenCalled();

			await waitFor( () => {
				expect( expressCheckoutIframe ).toHaveBeenCalledWith(
					api,
					buttonSettings.context,
					'#email'
				);
			} );
		} );

		test( 'do not call `addToCart` on express button click on product page when validation fails', async () => {
			useFakeClock();
			getConfig.mockImplementation( ( v ) => {
				return v === 'isWoopayFirstPartyAuthEnabled' ? false : 'foo';
			} );
			useExpressCheckoutProductHandler.mockImplementation( () => ( {
				addToCart: mockAddToCart,
				getProductData: jest.fn().mockReturnValue( false ),
			} ) );
			render(
				<WoopayExpressCheckoutButton
					isPreview={ false }
					buttonSettings={ buttonSettings }
					api={ api }
					isProductPage={ true }
					emailSelector="#email"
				/>
			);

			const expressButton = screen.queryByRole( 'button', {
				name: 'WooPay',
			} );

			await userEvent.click( expressButton );

			expect( mockAddToCart ).not.toHaveBeenCalled();

			await runPendingTimersAndPromises();
			expect( expressCheckoutIframe ).not.toHaveBeenCalled();
		} );
	} );
} );
