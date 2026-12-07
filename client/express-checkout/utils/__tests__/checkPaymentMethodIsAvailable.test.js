/**
 * Internal dependencies
 */
import { replaceProperties } from '../../__fixtures__/properties';

const ENABLED_METHODS = [ 'payment_request', 'amazon_pay' ];

describe( 'checkPaymentMethodIsAvailable', () => {
	let checkPaymentMethodIsAvailable, addFilter, removeFilter;
	let mockApi;
	let mockEceButton;
	let mockElements;
	let mockStripe;
	let eventHandlers;
	let restoreSettings;
	let mountedContainers, connectedAtMount, notifyOnMount;

	const createCart = ( totalPrice, currencyCode, extensions = {} ) => ( {
		cartTotals: {
			total_price: totalPrice,
			currency_code: currencyCode,
			currency_minor_unit: 2,
		},
		cartItems: [],
		extensions,
	} );

	beforeEach( () => {
		jest.isolateModules( () => {
			( {
				checkPaymentMethodIsAvailable,
			} = require( '../checkPaymentMethodIsAvailable' ) );
			( { addFilter, removeFilter } = require( '@wordpress/hooks' ) );
		} );
		restoreSettings = replaceProperties( window, {
			wcpayExpressCheckoutParams: {
				button_context: 'checkout',
				checkout: { stripe_minor_unit: 2 },
			},
		} );
		eventHandlers = {};
		mountedContainers = [];
		connectedAtMount = false;
		notifyOnMount = jest.fn( () =>
			eventHandlers.ready( {
				availablePaymentMethods: {
					applePay: true,
					googlePay: false,
					amazonPay: true,
				},
			} )
		);

		mockEceButton = {
			on: jest.fn( ( event, handler ) => {
				eventHandlers[ event ] = handler;
			} ),
			mount: jest.fn( ( target ) => {
				const container =
					typeof target === 'string'
						? document.querySelector( target )
						: target;
				if ( ! container ) {
					throw new Error( 'Stripe mount target is missing' );
				}
				mountedContainers.push( container );
				connectedAtMount = container.isConnected;
				// Trigger the ready event asynchronously after mount.
				Promise.resolve().then( notifyOnMount );
			} ),
			unmount: jest.fn(),
		};

		mockElements = {
			create: jest.fn( () => mockEceButton ),
		};

		mockStripe = {
			elements: jest.fn( () => mockElements ),
		};

		mockApi = {
			loadStripeForExpressCheckout: jest
				.fn()
				.mockResolvedValue( mockStripe ),
		};
	} );

	afterEach( () => {
		// If a fault leaves a probe mounted, remove this test's element only.
		try {
			for ( const container of mountedContainers ) {
				container.remove();
			}
		} finally {
			restoreSettings();
		}
	} );

	it( 'returns true for available method', async () => {
		const hook = 'wcpay.express-checkout.total-amount';
		const namespace = 'test/checkout-total';
		window.wcpayExpressCheckoutParams.checkout.stripe_minor_unit = 0;
		addFilter( hook, namespace, ( amount ) => amount + 2 );
		try {
			const result = await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1525', 'JPY' ),
				mockApi,
				ENABLED_METHODS
			);

			expect( result ).toBe( true );
			expect( mockStripe.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { currency: 'jpy', amount: 17 } )
			);
		} finally {
			removeFilter( hook, namespace );
		}
	} );

	it( 'returns false for unavailable method', async () => {
		const result = await checkPaymentMethodIsAvailable(
			'googlePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( false );
	} );

	it( 're-probes instead of reusing a false result when an empty cart gets its first product', async () => {
		notifyOnMount.mockImplementationOnce( () => {
			eventHandlers.ready( { availablePaymentMethods: undefined } );
		} );

		const emptyCartResult = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '0', 'EUR' ),
			mockApi,
			ENABLED_METHODS
		);
		const filledCartResult = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '28000', 'EUR' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( emptyCartResult ).toBe( false );
		expect( filledCartResult ).toBe( true );
		expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
		expect( mockStripe.elements ).toHaveBeenLastCalledWith(
			expect.objectContaining( { amount: 28000, currency: 'eur' } )
		);
	} );

	it( 'returns false immediately when currency code is empty', async () => {
		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', '' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( false );
		// Should not attempt to load Stripe at all.
		expect( mockApi.loadStripeForExpressCheckout ).not.toHaveBeenCalled();
	} );

	it( 'returns false when stripe has error', async () => {
		mockApi.loadStripeForExpressCheckout.mockResolvedValueOnce( {
			error: 'some error',
		} );
		const cart = createCart( '1000', 'USD' );
		const probe = () =>
			checkPaymentMethodIsAvailable(
				'applePay',
				cart,
				mockApi,
				ENABLED_METHODS
			);

		await expect( probe() ).resolves.toBe( false );
		await expect( probe() ).resolves.toBe( true );
	} );

	it( 'returns false when stripe loading throws', async () => {
		mockApi.loadStripeForExpressCheckout.mockRejectedValueOnce(
			new Error( 'load failed' )
		);
		const cart = createCart( '1000', 'USD' );
		const probe = () =>
			checkPaymentMethodIsAvailable(
				'applePay',
				cart,
				mockApi,
				ENABLED_METHODS
			);

		await expect( probe() ).resolves.toBe( false );
		await expect( probe() ).resolves.toBe( true );
	} );

	it( 'returns false on loaderror event', async () => {
		notifyOnMount.mockImplementationOnce( () => eventHandlers.loaderror() );

		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( false );
		expect( connectedAtMount ).toBe( true );
		expect( mockEceButton.unmount ).toHaveBeenCalledTimes( 1 );
		expect( mountedContainers[ 0 ] ).not.toBeInTheDocument();
	} );

	it( 'different methods with same cart share one check', async () => {
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);
		await checkPaymentMethodIsAvailable(
			'googlePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		// Only one stripe.elements() call since both share the same check.
		expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'different cart currencies trigger separate checks at the same amount', async () => {
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'EUR' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
		expect( mockStripe.elements ).toHaveBeenLastCalledWith(
			expect.objectContaining( { currency: 'eur', amount: 1000 } )
		);
	} );

	it( 'loads stripe only once across multiple calls', async () => {
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '2000', 'EUR' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( mockApi.loadStripeForExpressCheckout ).toHaveBeenCalledTimes(
			1
		);
	} );

	it( 'uses amount of at least 1', async () => {
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '0', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( mockStripe.elements ).toHaveBeenCalledWith(
			expect.objectContaining( { amount: 1 } )
		);
	} );

	// This probe builds its own Elements instance to ask which wallets are available. If its
	// setupFutureUsage diverges from the one the real button mints with, availability is
	// answered for a different payment than the shopper actually makes.
	describe( 'setupFutureUsage', () => {
		it( 'passes the value the server declared on the cart', async () => {
			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD', {
					wcpay: { setup_future_usage: 'off_session' },
				} ),
				mockApi,
				ENABLED_METHODS
			);

			expect( mockStripe.elements ).toHaveBeenCalledWith(
				expect.objectContaining( { setupFutureUsage: 'off_session' } )
			);
		} );

		it( 'omits it when the server declared none', async () => {
			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD', {
					wcpay: { setup_future_usage: null },
				} ),
				mockApi,
				ENABLED_METHODS
			);

			expect(
				Object.hasOwn(
					mockStripe.elements.mock.calls[ 0 ][ 0 ],
					'setupFutureUsage'
				)
			).toBe( false );
		} );

		// The page-load globals go stale the moment the shopper edits the cart without a
		// reload, so the live cart has to win.
		it( 'reads the live cart rather than the page-load globals', async () => {
			window.wcpayExpressCheckoutParams.setup_future_usage =
				'off_session';

			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD', {
					wcpay: { setup_future_usage: null },
				} ),
				mockApi,
				ENABLED_METHODS
			);

			expect(
				Object.hasOwn(
					mockStripe.elements.mock.calls[ 0 ][ 0 ],
					'setupFutureUsage'
				)
			).toBe( false );
		} );

		// Holding amount and currency fixed is what makes this discriminating: it leaves
		// setupFutureUsage as the only dimension that can force a second probe. Swapping a
		// simple product for a same-priced subscription without a reload is the real case —
		// without it in the memo key, the cached probe answers for the wrong payment shape.
		it( 'different setupFutureUsage triggers separate checks', async () => {
			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD', {
					wcpay: { setup_future_usage: null },
				} ),
				mockApi,
				ENABLED_METHODS
			);
			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD', {
					wcpay: { setup_future_usage: 'off_session' },
				} ),
				mockApi,
				ENABLED_METHODS
			);

			expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
		} );
	} );

	describe( 'paymentMethodTypes', () => {
		it( 'lists a type for each enabled method', async () => {
			await checkPaymentMethodIsAvailable(
				'googlePay',
				createCart( '1000', 'USD' ),
				mockApi,
				[ 'payment_request', 'amazon_pay' ]
			);

			expect( mockStripe.elements ).toHaveBeenCalledWith(
				expect.objectContaining( {
					paymentMethodTypes: [ 'card', 'amazon_pay' ],
				} )
			);
		} );

		// Dropping Amazon Pay from the cart's list after a currency switch must
		// not reuse the check that still asked Stripe about it.
		it( 'different enabled methods trigger separate checks', async () => {
			await checkPaymentMethodIsAvailable(
				'googlePay',
				createCart( '1000', 'USD' ),
				mockApi,
				[ 'payment_request', 'amazon_pay' ]
			);
			await checkPaymentMethodIsAvailable(
				'googlePay',
				createCart( '1000', 'USD' ),
				mockApi,
				[ 'payment_request' ]
			);

			expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
			expect( mockStripe.elements ).toHaveBeenLastCalledWith(
				expect.objectContaining( { paymentMethodTypes: [ 'card' ] } )
			);
		} );
	} );
} );
