/**
 * Internal dependencies
 */
import WCPayAPI from '..';
import request from 'wcpay/checkout/utils/request';
import { getConfig } from 'wcpay/utils/checkout';
import { isStripeJsWaitError } from 'wcpay/checkout/utils/stripe-js-load';

jest.mock( 'wcpay/checkout/utils/request', () =>
	jest.fn( () => Promise.resolve( {} ).finally( () => {} ) )
);
jest.mock( 'wcpay/utils/express-checkout', () => ( {
	buildAjaxURL: jest.fn(),
	getExpressCheckoutConfig: jest.fn(),
} ) );
jest.mock( 'wcpay/utils/checkout', () => ( {
	getConfig: jest.fn(),
} ) );

const addStripeJsTag = ( src ) => {
	const script = document.createElement( 'script' );
	script.id = 'stripe-js';
	script.src = src;
	document.head.appendChild( script );
};

describe( 'WCPayAPI', () => {
	describe( 'Stripe.js origin check', () => {
		const REPOINTED_SRC = 'https://js.evil.example/v3/?ver=3.0';
		const PUBLISHABLE_KEY = 'pk_test_123';
		let StripeMock;

		beforeEach( () => {
			StripeMock = jest.fn();
			window.Stripe = StripeMock;
			jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
		} );

		afterEach( () => {
			jest.restoreAllMocks();
			window.Stripe = undefined;
			delete window.wcpayStripeJsOriginCheckDisabled;
			document.head
				.querySelectorAll( 'script' )
				.forEach( ( script ) => script.remove() );
		} );

		test( 'getStripe rejects and never constructs Stripe when the handle is repointed', async () => {
			addStripeJsTag( REPOINTED_SRC );
			const api = new WCPayAPI( {}, request );

			await expect( api.getStripe() ).rejects.toThrow(
				'Stripe.js provenance check failed.'
			);
			expect( StripeMock ).not.toHaveBeenCalled();
		} );

		test( 'getStripe rejects without waiting when Stripe never loads', async () => {
			window.Stripe = undefined;
			addStripeJsTag( REPOINTED_SRC );
			const api = new WCPayAPI( {}, request );

			const error = await api.getStripe().catch( ( e ) => e );

			expect( error.message ).toBe(
				'Stripe.js provenance check failed.'
			);
			// Callers tell a failed Stripe.js wait apart from other errors.
			expect( isStripeJsWaitError( error ) ).toBe( true );
		} );

		test( 'createStripe throws for callers that skip getStripe', () => {
			addStripeJsTag( REPOINTED_SRC );
			const api = new WCPayAPI( {}, request );

			expect( () => api.createStripe( PUBLISHABLE_KEY, 'en' ) ).toThrow(
				'Stripe.js provenance check failed.'
			);
			expect( StripeMock ).not.toHaveBeenCalled();
		} );

		test( 'loadStripeForExpressCheckout resolves with the error', async () => {
			addStripeJsTag( REPOINTED_SRC );
			const api = new WCPayAPI( {}, request );

			const result = await api.loadStripeForExpressCheckout();

			expect( result.error.message ).toBe(
				'Stripe.js provenance check failed.'
			);
		} );

		test( 'constructs Stripe when the tag is genuine', async () => {
			addStripeJsTag( 'https://js.stripe.com/v3/?ver=3.0' );
			const api = new WCPayAPI(
				{ publishableKey: PUBLISHABLE_KEY },
				request
			);

			await api.getStripe();

			expect( StripeMock ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'createStripe throws when there is no Stripe.js tag', () => {
			const api = new WCPayAPI( {}, request );

			expect( () => api.createStripe( PUBLISHABLE_KEY, 'en' ) ).toThrow(
				'Stripe.js provenance check failed.'
			);
			expect( StripeMock ).not.toHaveBeenCalled();
		} );

		describe( 'when another tag defined window.Stripe before the Stripe.js tag has a src', () => {
			beforeEach( () => {
				jest.useFakeTimers();
				const script = document.createElement( 'script' );
				script.id = 'stripe-js';
				script.setAttribute( 'data-src', 'https://js.stripe.com/v3/' );
				document.head.appendChild( script );
			} );

			afterEach( () => {
				jest.useRealTimers();
			} );

			test( 'getStripe waits for an optimizer to restore the src, then constructs Stripe', async () => {
				const api = new WCPayAPI(
					{ publishableKey: PUBLISHABLE_KEY },
					request
				);

				const stripePromise = api.getStripe();
				await jest.advanceTimersByTimeAsync( 5000 );
				expect( StripeMock ).not.toHaveBeenCalled();

				document
					.getElementById( 'stripe-js' )
					.setAttribute( 'src', 'https://js.stripe.com/v3/' );
				await jest.advanceTimersByTimeAsync( 100 );
				await stripePromise;

				expect( StripeMock ).toHaveBeenCalledTimes( 1 );
			} );

			// The longer timeout covers stepping through 6,000 polls of the 600-second wait.
			test( 'getStripe rejects and never constructs Stripe when the src is never restored', async () => {
				const api = new WCPayAPI(
					{ publishableKey: PUBLISHABLE_KEY },
					request
				);

				const failure = api.getStripe().catch( ( error ) => error );
				await jest.advanceTimersByTimeAsync( 601 * 1000 );

				expect( ( await failure ).message ).toBe(
					'Stripe.js provenance check failed.'
				);
				expect( isStripeJsWaitError( await failure ) ).toBe( true );

				expect( StripeMock ).not.toHaveBeenCalled();
			}, 30000 );
		} );
	} );

	describe( 'getStripe', () => {
		beforeEach( () => {
			addStripeJsTag( 'https://js.stripe.com/v3/' );
		} );

		afterEach( () => {
			jest.useRealTimers();
			window.Stripe = undefined;
			document.getElementById( 'stripe-js' )?.remove();
		} );

		test( 'waits for Stripe to be available in the global scope', async () => {
			jest.useFakeTimers();
			const api = new WCPayAPI( {}, request );
			let stripeInstance = null;

			api.getStripe().then( ( result ) => {
				stripeInstance = result;
			} );

			jest.runOnlyPendingTimers();
			await Promise.resolve();

			expect( stripeInstance ).toBeNull();

			window.Stripe = function Stripe() {};

			jest.runOnlyPendingTimers();
			await Promise.resolve();

			jest.runOnlyPendingTimers();
			await Promise.resolve();

			expect( stripeInstance ).toBeInstanceOf( window.Stripe );
		} );

		// What an ad blocker leaves: a genuine Stripe.js tag and no
		// window.Stripe. The longer timeout covers the 600-second wait.
		test( 'marks the timeout when Stripe never loads', async () => {
			jest.useFakeTimers();
			const api = new WCPayAPI( {}, request );

			const failure = api.getStripe().catch( ( error ) => error );
			await jest.advanceTimersByTimeAsync( 601 * 1000 );

			expect( ( await failure ).message ).toBe(
				'Stripe object not found'
			);
			expect( isStripeJsWaitError( await failure ) ).toBe( true );
		}, 30000 );

		test( 'resolves immediately if Stripe is already available', async () => {
			const api = new WCPayAPI( {}, request );
			window.Stripe = function Stripe() {};
			const stripeInstance = await api.getStripe();
			expect( stripeInstance ).toBeInstanceOf( window.Stripe );
		} );
	} );

	describe( '__getStripe betas', () => {
		const PUBLISHABLE_KEY = 'pk_test_123';

		beforeEach( () => {
			addStripeJsTag( 'https://js.stripe.com/v3/' );
			window.Stripe = jest.fn();
			window.Stripe.version = 3;
		} );

		afterEach( () => {
			window.Stripe = undefined;
			document.getElementById( 'stripe-js' )?.remove();
		} );

		test( 'adds the Link autofill beta on v3', () => {
			const api = new WCPayAPI(
				{
					publishableKey: PUBLISHABLE_KEY,
					isStripeLinkEnabled: true,
				},
				request
			);

			api.__getStripe();

			expect( window.Stripe ).toHaveBeenCalledWith( 'pk_test_123', {
				locale: undefined,
				developerTools: { assistant: { enabled: false } },
				betas: [
					'card_country_event_beta_1',
					'link_autofill_modal_beta_1',
				],
			} );
		} );

		test.each( [ 'dahlia', 'clover' ] )(
			'leaves out the Link autofill beta on %s',
			( release ) => {
				window.Stripe.version = release;
				const api = new WCPayAPI(
					{
						publishableKey: PUBLISHABLE_KEY,
						isStripeLinkEnabled: true,
					},
					request
				);

				api.__getStripe();

				expect( window.Stripe ).toHaveBeenCalledWith( 'pk_test_123', {
					locale: undefined,
					developerTools: { assistant: { enabled: false } },
					betas: [ 'card_country_event_beta_1' ],
				} );
			}
		);
	} );

	describe( 'confirmIntent', () => {
		const payForOrderUrls = [
			'/checkout/order-pay/456/#wcpay-confirm-pi:123:secret:nonce',
			'/?page_id=7&order-pay=456&pay_for_order=true&key=key#wcpay-confirm-pi:123:secret:nonce',
		];

		beforeEach( () => {
			getConfig.mockImplementation( ( key ) => {
				if ( key === 'ajaxUrl' ) {
					return '/ajax';
				}
				return null;
			} );
		} );

		test.each( payForOrderUrls )(
			'uses the order ID paired with the nonce for %s',
			async ( redirectUrl ) => {
				const apiRequest = jest
					.fn()
					.mockResolvedValue( { return_url: '/success' } );
				const handleNextAction = jest.fn().mockResolvedValue( {
					paymentIntent: { id: 'pi_test' },
				} );
				const api = new WCPayAPI( {}, apiRequest );
				api.getStripe = jest
					.fn()
					.mockResolvedValue( { handleNextAction } );

				await api.confirmIntent( redirectUrl );

				expect( apiRequest ).toHaveBeenCalledWith( '/ajax', {
					action: 'update_order_status',
					order_id: '123',
					_ajax_nonce: 'nonce',
					intent_id: 'pi_test',
					should_save_payment_method: 'false',
					is_changing_payment: 'false',
				} );
			}
		);
	} );
} );
