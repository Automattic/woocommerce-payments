/**
 * External dependencies
 */
import { setImmediate } from 'node:timers/promises';

/**
 * Internal dependencies
 */
import WCPayAPI from '..';
import request from 'wcpay/checkout/utils/request';
import { getConfig, getUPEConfig } from 'wcpay/utils/checkout';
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
	getUPEConfig: jest.fn(),
} ) );

const STRIPE_PENDING = Symbol( 'pending Stripe result' );
const STRIPE_POLL_INTERVAL = 100;

const stripeResultThisTurn = ( stripe ) => {
	const endOfTurn = setImmediate( STRIPE_PENDING );
	return Promise.race( [ stripe, endOfTurn ] ).finally( () => endOfTurn );
};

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
			jest.useRealTimers();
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
			jest.useFakeTimers();
			window.Stripe = undefined;
			addStripeJsTag( REPOINTED_SRC );
			const api = new WCPayAPI( {}, request );

			const stripe = api.getStripe();
			await expect( stripeResultThisTurn( stripe ) ).rejects.toThrow(
				'Stripe.js provenance check failed.'
			);
			const error = await stripe.catch( ( reason ) => reason );
			expect( isStripeJsWaitError( error ) ).toBe( true );
			expect( jest.getTimerCount() ).toBe( 0 );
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

			test( 'getStripe rejects and never constructs Stripe when the src is never restored', async () => {
				const api = new WCPayAPI(
					{ publishableKey: PUBLISHABLE_KEY },
					request
				);

				const stripe = api.getStripe();
				const outcome = stripe.catch( ( error ) => error );

				// Drain each poll's promise reactions while the fake clock
				// stays at the current poll time.
				for (
					let elapsed = 0;
					elapsed < 600_000;
					elapsed += STRIPE_POLL_INTERVAL
				) {
					jest.advanceTimersByTime( STRIPE_POLL_INTERVAL );
					await setImmediate();
				}
				await expect( stripeResultThisTurn( outcome ) ).resolves.toBe(
					STRIPE_PENDING
				);

				await jest.advanceTimersByTimeAsync( STRIPE_POLL_INTERVAL );
				await expect(
					stripeResultThisTurn( stripe )
				).rejects.toHaveProperty(
					'message',
					'Stripe.js provenance check failed.'
				);
				expect( isStripeJsWaitError( await outcome ) ).toBe( true );

				expect( StripeMock ).not.toHaveBeenCalled();
			} );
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
			const stripe = api.getStripe();
			const outcome = stripe.catch( ( error ) => error );

			await jest.advanceTimersByTimeAsync( STRIPE_POLL_INTERVAL );
			await expect( stripeResultThisTurn( outcome ) ).resolves.toBe(
				STRIPE_PENDING
			);
			window.Stripe = function Stripe() {};

			await jest.advanceTimersByTimeAsync( STRIPE_POLL_INTERVAL );
			await expect(
				stripeResultThisTurn( stripe )
			).resolves.toBeInstanceOf( window.Stripe );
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

		test( 'gives each payment method its own account when asked for back to back', async () => {
			getUPEConfig.mockReturnValue( {
				card: { forceNetworkSavedCards: true },
				ideal: { forceNetworkSavedCards: false },
			} );
			window.Stripe = jest.fn( ( key, { stripeAccount } ) => ( {
				account: stripeAccount ?? 'platform',
			} ) );
			const api = new WCPayAPI( { accountId: 'acct_merchant' }, request );

			const [ card, ideal ] = await Promise.all( [
				api.getStripeForUPE( 'card' ),
				api.getStripeForUPE( 'ideal' ),
			] );

			expect( card.account ).toBe( 'platform' );
			expect( ideal.account ).toBe( 'acct_merchant' );
		} );
	} );

	describe( 'shared Stripe instances', () => {
		const PUBLISHABLE_KEY = 'pk_test_123';
		const ACCOUNT_ID = 'acct_1';

		beforeEach( () => {
			addStripeJsTag( 'https://js.stripe.com/v3/' );
			window.Stripe = jest.fn( function ( key, options ) {
				this.key = key;
				this.options = options;
			} );
		} );

		afterEach( () => {
			jest.restoreAllMocks();
			window.Stripe = undefined;
			delete window.wcpayStripeInstances;
			document.getElementById( 'stripe-js' )?.remove();
		} );

		test( 'createStripe still returns a new instance on every call', () => {
			const api = new WCPayAPI( {}, request );

			expect( api.createStripe( PUBLISHABLE_KEY, 'en' ) ).not.toBe(
				api.createStripe( PUBLISHABLE_KEY, 'en' )
			);
		} );

		test( 'API objects with the same options share one instance', async () => {
			const options = {
				publishableKey: PUBLISHABLE_KEY,
				accountId: ACCOUNT_ID,
				locale: 'en',
			};
			const checkoutApi = new WCPayAPI( options, request );
			const expressCheckoutApi = new WCPayAPI( { ...options }, request );

			const first = await checkoutApi.getStripe();
			const second =
				await expressCheckoutApi.loadStripeForExpressCheckout();

			expect( second ).toBe( first );
			expect( window.Stripe ).toHaveBeenCalledTimes( 1 );
		} );

		test.each( [
			[ 'another account', { accountId: 'acct_2' } ],
			[ 'another locale', { locale: 'fr' } ],
			[ 'the platform', { forceNetworkSavedCards: true } ],
		] )( 'gives %s its own instance', async ( _, differentOption ) => {
			const options = {
				publishableKey: PUBLISHABLE_KEY,
				accountId: ACCOUNT_ID,
				locale: 'en',
			};

			const first = await new WCPayAPI( options, request ).getStripe();
			const second = await new WCPayAPI(
				{ ...options, ...differentOption },
				request
			).getStripe();

			expect( second ).not.toBe( first );
		} );

		test( 'gives other betas their own instance', () => {
			const api = new WCPayAPI( {}, request );

			expect(
				api.getSharedStripe( PUBLISHABLE_KEY, 'en', ACCOUNT_ID, [
					'another_beta_1',
				] )
			).not.toBe(
				api.getSharedStripe( PUBLISHABLE_KEY, 'en', ACCOUNT_ID, [] )
			);
		} );

		test( 'checks the Stripe.js origin again before sharing an instance', () => {
			jest.spyOn( console, 'warn' ).mockImplementation( () => {} );
			const options = { publishableKey: PUBLISHABLE_KEY };
			new WCPayAPI( options, request ).__getStripe();

			document.getElementById( 'stripe-js' ).src =
				'https://js.evil.example/v3/';

			expect( () =>
				new WCPayAPI( options, request ).__getStripe()
			).toThrow( 'Stripe.js provenance check failed.' );
		} );

		test( 'replaces a registry of another shape', async () => {
			window.wcpayStripeInstances = {};

			await new WCPayAPI( {}, request ).getStripe();

			expect( window.wcpayStripeInstances ).toBeInstanceOf( Map );
		} );

		test( 'creates a new instance after another Stripe.js replaces window.Stripe', async () => {
			const options = { publishableKey: PUBLISHABLE_KEY };
			const first = await new WCPayAPI( options, request ).getStripe();

			window.Stripe = jest.fn();
			const second = await new WCPayAPI( options, request ).getStripe();

			expect( second ).not.toBe( first );
			expect( second ).toBeInstanceOf( window.Stripe );
		} );

		test( 'asks for the card country beta only', () => {
			const api = new WCPayAPI(
				{ publishableKey: PUBLISHABLE_KEY },
				request
			);

			api.__getStripe();

			expect( window.Stripe ).toHaveBeenCalledWith( 'pk_test_123', {
				locale: undefined,
				developerTools: { assistant: { enabled: false } },
				betas: [ 'card_country_event_beta_1' ],
			} );
		} );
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

				await expect( api.confirmIntent( redirectUrl ) ).resolves.toBe(
					'/success'
				);

				expect( handleNextAction ).toHaveBeenCalledWith( {
					clientSecret: 'secret',
				} );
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

		// WooPay confirms on the platform account with its own Stripe instance.
		// With an `async` Stripe.js tag, a redirect back to checkout can run
		// this before Stripe.js has loaded.
		test( 'waits for Stripe.js before confirming on the WooPay account', async () => {
			jest.useFakeTimers();
			addStripeJsTag( 'https://js.stripe.com/v3/' );
			getConfig.mockImplementation(
				( key ) =>
					( {
						ajaxUrl: '/ajax',
						accountIdForIntentConfirmation: 'acct_woopay',
					} )[ key ] ?? null
			);
			const confirmCardPayment = jest
				.fn()
				.mockResolvedValue( { paymentIntent: { id: 'pi_test' } } );
			const StripeMock = jest.fn( () => ( { confirmCardPayment } ) );
			const api = new WCPayAPI(
				{ publishableKey: 'pk_test_123', locale: 'en' },
				jest.fn().mockResolvedValue( { return_url: '/success' } )
			);

			try {
				const confirmation = api.confirmIntent(
					'/checkout/#wcpay-confirm-pi:123:secret:nonce'
				);
				await jest.advanceTimersByTimeAsync( 3 * STRIPE_POLL_INTERVAL );
				expect( StripeMock ).not.toHaveBeenCalled();

				window.Stripe = StripeMock;
				await jest.advanceTimersByTimeAsync( STRIPE_POLL_INTERVAL );
				await confirmation;

				expect( StripeMock ).toHaveBeenCalledWith(
					'pk_test_123',
					expect.objectContaining( { stripeAccount: 'acct_woopay' } )
				);
				expect( confirmCardPayment ).toHaveBeenCalledWith( 'secret' );
			} finally {
				jest.useRealTimers();
				delete window.Stripe;
				document.getElementById( 'stripe-js' )?.remove();
			}
		} );
	} );
} );
