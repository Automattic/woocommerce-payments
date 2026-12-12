/**
 * Internal dependencies
 */
import { replaceProperties } from '../../__fixtures__/properties';

// WooCommerce consumes the registration across the Blocks integration boundary.
jest.mock( '@woocommerce/blocks-registry', () => ( {
	registerExpressPaymentMethod: jest.fn(),
	registerPaymentMethod: jest.fn(),
} ) );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( { registerCheckoutFilters: jest.fn() } ),
	{ virtual: true }
);

const CARD = 'payment_request';
const AMAZON = 'amazon_pay';
const wallets = [
	[ 'Apple Pay', 'applePay', CARD, [ 'card' ] ],
	[ 'Google Pay', 'googlePay', CARD, [ 'card' ] ],
	[ 'Amazon Pay', 'amazonPay', AMAZON, [ 'amazon_pay' ] ],
];

const cart = ( amount = '1000', methods, currency = 'USD' ) => ( {
	cartTotals: {
		total_price: amount,
		currency_code: currency,
		currency_minor_unit: 2,
	},
	cartItems: [],
	extensions: methods ? { wcpay: { express_checkout_methods: methods } } : {},
} );

describe( 'Express checkout blocks registration', () => {
	let api, stripe, restoreSettings, reportedAvailability;
	let probeContainers, ownedAttribution;

	beforeEach( () => {
		restoreSettings = replaceProperties( window, {
			wcpayExpressCheckoutParams: {
				button_context: 'checkout',
				checkout: { stripe_minor_unit: 2 },
			},
		} );

		probeContainers = [];
		ownedAttribution = undefined;
		const attributionId =
			'wcpay-express-checkout__order-attribution-inputs';
		if ( ! document.getElementById( attributionId ) ) {
			ownedAttribution = document.createElement(
				'wc-order-attribution-inputs'
			);
			ownedAttribution.id = attributionId;
			document.body.append( ownedAttribution );
		}
		stripe = {
			elements: jest.fn( () => ( {
				create: () => {
					let ready;
					const availablePaymentMethods = reportedAvailability;
					return {
						on: ( event, listener ) => {
							if ( event === 'ready' ) {
								ready = listener;
							}
						},
						mount: ( target ) => {
							const container =
								typeof target === 'string'
									? document.querySelector( target )
									: target;
							if ( ! container ) {
								throw new Error(
									'Stripe mount target is missing'
								);
							}
							probeContainers.push( container );
							Promise.resolve().then( () =>
								ready?.( { availablePaymentMethods } )
							);
						},
						unmount: jest.fn(),
					};
				},
			} ) ),
		};
		api = {
			loadStripeForExpressCheckout: jest.fn().mockResolvedValue( stripe ),
		};
	} );

	afterEach( () => {
		try {
			for ( const container of probeContainers ) {
				container.remove();
			}
			reportedAvailability = undefined;
			ownedAttribution?.remove();
		} finally {
			restoreSettings();
		}
	} );

	const registrationFor = ( method ) => {
		let registration;
		jest.isolateModules( () => {
			const {
				expressCheckoutElementApplePay,
				expressCheckoutElementGooglePay,
				expressCheckoutElementAmazonPay,
			} = require( '../index' );
			const createRegistration = {
				applePay: expressCheckoutElementApplePay,
				googlePay: expressCheckoutElementGooglePay,
				amazonPay: expressCheckoutElementAmazonPay,
			};
			registration = createRegistration[ method ]( api );
		} );
		return registration;
	};

	const available = ( registration, cartData, availablePaymentMethods ) => {
		reportedAvailability = availablePaymentMethods;
		return Promise.resolve(
			registration.canMakePayment( { cart: cartData } )
		);
	};

	const withCheckoutRegistrations = async ( testRegistrations ) => {
		const restoreCheckout = replaceProperties( window, {
			Stripe: jest.fn( () => stripe ),
			wcpay_upe_config: {
				accountId: 'acct_test_merchant',
				publishableKey: 'pk_test_store',
				paymentMethodsConfig: {},
				isPaymentRequestEnabled: true,
				isAmazonPayEnabled: true,
			},
		} );
		let script;
		if ( ! document.getElementById( 'stripe-js' ) ) {
			script = document.createElement( 'script' );
			script.id = 'stripe-js';
			script.src = 'https://js.stripe.com/v3/';
			document.head.append( script );
		}
		const addEventListener = window.addEventListener;
		const addedListeners = [];
		const restoreAddEventListener = replaceProperties( window, {
			addEventListener( ...args ) {
				addedListeners.push( args );
				return addEventListener.apply( this, args );
			},
		} );
		let registrations;
		try {
			await jest.isolateModulesAsync( async () => {
				const { registerExpressPaymentMethod } = jest.requireMock(
					'@woocommerce/blocks-registry'
				);
				await import( 'wcpay/checkout/blocks' );
				registrations = registerExpressPaymentMethod.mock.calls.map(
					( [ registration ] ) => registration
				);
			} );
			await testRegistrations( registrations );
		} finally {
			for ( const args of addedListeners ) {
				window.removeEventListener( ...args );
			}
			restoreAddEventListener();
			script?.remove();
			restoreCheckout();
		}
	};

	it.each( wallets )(
		'%s is unavailable without page settings',
		( _, method ) => {
			delete window.wcpayExpressCheckoutParams;

			expect(
				registrationFor( method ).canMakePayment( { cart: cart() } )
			).toBe( false );
			expect( api.loadStripeForExpressCheckout ).not.toHaveBeenCalled();
		}
	);

	it.each( wallets )(
		'%s is unavailable when the method list is missing',
		( _, method ) => {
			expect(
				registrationFor( method ).canMakePayment( { cart: cart() } )
			).toBe( false );
			expect( api.loadStripeForExpressCheckout ).not.toHaveBeenCalled();
		}
	);

	it.each( wallets )(
		'%s is unavailable when its method is disabled',
		( _, method, enabledMethod ) => {
			window.wcpayExpressCheckoutParams.enabled_methods =
				enabledMethod === AMAZON ? [ CARD ] : [];

			expect(
				registrationFor( method ).canMakePayment( { cart: cart() } )
			).toBe( false );
			expect( api.loadStripeForExpressCheckout ).not.toHaveBeenCalled();
		}
	);

	it.each( wallets )(
		'%s reports whether its wallet is available',
		async ( _, method, enabledMethod, paymentMethodTypes ) => {
			window.wcpayExpressCheckoutParams.enabled_methods = [
				enabledMethod,
			];
			await withCheckoutRegistrations( async ( registrations ) => {
				const registration = registrations.find(
					( entry ) =>
						entry.name ===
						`woocommerce_payments_express_checkout_${ method }`
				);
				expect( registration ).toBeDefined();
				await expect(
					available( registration, cart(), {
						applePay: false,
						googlePay: false,
						amazonPay: false,
						[ method ]: true,
					} )
				).resolves.toBe( true );
				// A cart in another currency is checked on its own.
				await expect(
					available( registration, cart( '1000', undefined, 'EUR' ), {
						applePay: true,
						googlePay: true,
						amazonPay: true,
						[ method ]: false,
					} )
				).resolves.toBe( false );

				expect( stripe.elements ).toHaveBeenLastCalledWith(
					expect.objectContaining( {
						paymentMethodTypes,
					} )
				);
			} );
		}
	);

	it( 're-evaluates availability when the first product is added', async () => {
		window.wcpayExpressCheckoutParams.enabled_methods = [ CARD ];
		window.wcpayExpressCheckoutParams.methods_enabled_at_location = [
			CARD,
		];

		const applePay = registrationFor( 'applePay' );
		await expect(
			available( applePay, cart( '0', [ CARD ] ) )
		).resolves.toBe( false );
		await expect(
			available( applePay, cart( '28000', [ CARD ] ), { applePay: true } )
		).resolves.toBe( true );

		expect( stripe.elements ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				amount: 28000,
				currency: 'usd',
				paymentMethodTypes: [ 'card' ],
			} )
		);
	} );

	describe( 'wallet methods in the live cart', () => {
		beforeEach( () => {
			window.wcpayExpressCheckoutParams.enabled_methods = [
				CARD,
				AMAZON,
			];
			window.wcpayExpressCheckoutParams.methods_enabled_at_location = [
				CARD,
				AMAZON,
			];
		} );

		it( 'rejects Amazon Pay when the cart extension excludes it', () => {
			const registration = registrationFor( 'amazonPay' );

			expect(
				registration.canMakePayment( {
					cart: cart( '1000', [ CARD ] ),
				} )
			).toBe( false );
			expect( api.loadStripeForExpressCheckout ).not.toHaveBeenCalled();
		} );

		it( 'still allows Apple Pay when the cart extension keeps payment_request', async () => {
			const cartData = cart( '1000', [ CARD ] );

			await expect(
				available( registrationFor( 'applePay' ), cartData, {
					applePay: true,
				} )
			).resolves.toBe( true );
			expect( stripe.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { paymentMethodTypes: [ 'card' ] } )
			);
		} );

		it( 'does not resurrect a method the merchant disabled at this location', () => {
			window.wcpayExpressCheckoutParams.methods_enabled_at_location = [
				CARD,
			];
			const registration = registrationFor( 'amazonPay' );

			expect(
				registration.canMakePayment( {
					cart: cart( '1000', [ CARD, AMAZON ] ),
				} )
			).toBe( false );
			expect( api.loadStripeForExpressCheckout ).not.toHaveBeenCalled();
		} );

		it( 'recovers a method the stale localized currency gating dropped', async () => {
			window.wcpayExpressCheckoutParams.enabled_methods = [ CARD ];
			const cartData = cart( '1000', [ CARD, AMAZON ] );

			await expect(
				available( registrationFor( 'amazonPay' ), cartData, {
					amazonPay: true,
				} )
			).resolves.toBe( true );
			expect( stripe.elements ).toHaveBeenCalledWith(
				expect.objectContaining( {
					paymentMethodTypes: [ 'card', 'amazon_pay' ],
				} )
			);
		} );
	} );
} );
