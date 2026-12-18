/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';
import { recordUserEvent } from 'tracks';

/**
 * Internal dependencies
 */
import { replaceProperties } from '../../__fixtures__/properties';
import { overrideProperty } from 'jest-utils/browser-state';

const ENABLED_METHODS = [ 'payment_request', 'amazon_pay' ];

jest.mock( 'tracks', () => ( {
	recordUserEvent: jest.fn(),
} ) );

const mockUpdateAvailablePaymentMethods = jest.fn();
jest.mock( '@wordpress/data', () => ( {
	dispatch: jest.fn( ( storeName ) =>
		storeName === 'wc/store/payment'
			? {
					__internalUpdateAvailablePaymentMethods:
						mockUpdateAvailablePaymentMethods,
				}
			: {}
	),
} ) );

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
		mockUpdateAvailablePaymentMethods.mockClear();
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

	it( 'keeps a positive answer when the element also reports a load error after it', async () => {
		notifyOnMount.mockImplementationOnce( () => {
			eventHandlers.ready( {
				availablePaymentMethods: {
					applePay: true,
					googlePay: false,
					amazonPay: true,
				},
			} );
			eventHandlers.loaderror();
		} );
		const cart = createCart( '1000', 'USD' );

		const applePay = await checkPaymentMethodIsAvailable(
			'applePay',
			cart,
			mockApi,
			ENABLED_METHODS
		);
		const amazonPay = await checkPaymentMethodIsAvailable(
			'amazonPay',
			cart,
			mockApi,
			ENABLED_METHODS
		);

		expect( applePay ).toBe( true );
		expect( amazonPay ).toBe( true );
	} );

	it( 'reuses the check for a new total when the element reported a load error after ready', async () => {
		notifyOnMount.mockImplementationOnce( () => {
			eventHandlers.ready( {
				availablePaymentMethods: { applePay: true },
			} );
			eventHandlers.loaderror();
		} );
		const check = ( totalPrice ) =>
			checkPaymentMethodIsAvailable(
				'applePay',
				createCart( totalPrice, 'USD' ),
				mockApi,
				ENABLED_METHODS
			);

		expect( await check( '1000' ) ).toBe( true );
		expect( await check( '2500' ) ).toBe( true );
		expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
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

	// Blocks asks again after every quantity, coupon or shipping change, and
	// the wallets a device offers don't depend on the total.
	it( 'reuses the check when only the cart total changes', async () => {
		await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);
		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '2500', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( true );
		expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
	} );

	// Stripe.js throws when it rejects the element's options.
	it.each( [
		[
			'reports a load error',
			() =>
				notifyOnMount.mockImplementationOnce( () =>
					eventHandlers.loaderror()
				),
		],
		[
			'throws',
			() =>
				mockStripe.elements.mockImplementationOnce( () => {
					throw new Error( 'Invalid amount' );
				} ),
		],
	] )(
		'checks again after an element that %s once the cart total changes, not for the same total',
		async ( _, failLoad ) => {
			failLoad();
			const check = ( totalPrice ) =>
				checkPaymentMethodIsAvailable(
					'applePay',
					createCart( totalPrice, 'USD' ),
					mockApi,
					ENABLED_METHODS
				);

			expect( await check( '1000' ) ).toBe( false );
			expect( await check( '1000' ) ).toBe( false );
			expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );

			expect( await check( '2000' ) ).toBe( true );
			expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
			expect( mockStripe.elements ).toHaveBeenLastCalledWith(
				expect.objectContaining( { amount: 2000 } )
			);
		}
	);

	// A cart change joins the element still loading for the earlier total.
	// Once that element fails to load, the methods already checked got no
	// answer from it, and the rest get a new element.
	it( 'asks for another check when a new element replaces a failed one part-way through a run', async () => {
		notifyOnMount.mockImplementationOnce( () => undefined );
		const check = ( paymentMethod, cart ) =>
			checkPaymentMethodIsAvailable(
				paymentMethod,
				cart,
				mockApi,
				ENABLED_METHODS
			);
		const originalCartCheck = check(
			'applePay',
			createCart( '1000', 'USD' )
		);
		const changedCart = createCart( '2000', 'USD' );
		const applePayCheck = check( 'applePay', changedCart );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

		eventHandlers.loaderror();
		expect( await applePayCheck ).toBe( false );
		await originalCartCheck;

		expect( await check( 'amazonPay', changedCart ) ).toBe( true );
		expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
		expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes( 1 );
		expect( await check( 'applePay', changedCart ) ).toBe( true );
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

	describe( 'when Stripe.js is slow or missing', () => {
		const SLOW_LOAD_MS = 5000;

		// Runs one express check while the wait runs out.
		const checkPastWait = ( cart ) =>
			Promise.all( [
				checkPaymentMethodIsAvailable(
					'applePay',
					cart,
					mockApi,
					ENABLED_METHODS
				),
				jest.advanceTimersByTimeAsync( SLOW_LOAD_MS ),
			] );

		// Checks the express methods for one cart one after another, as Blocks does.
		const checkMethodsInTurn = async ( cart ) => [
			await checkPaymentMethodIsAvailable(
				'applePay',
				cart,
				mockApi,
				ENABLED_METHODS
			),
			await checkPaymentMethodIsAvailable(
				'googlePay',
				cart,
				mockApi,
				ENABLED_METHODS
			),
			await checkPaymentMethodIsAvailable(
				'amazonPay',
				cart,
				mockApi,
				ENABLED_METHODS
			),
		];

		afterEach( () => {
			jest.useRealTimers();
		} );

		// Blocks lists no payment method until every express check settles,
		// whichever of the two waits runs out.
		describe.each( [
			{
				hang: 'Stripe.js never loads',
				setUp: () => {
					mockApi.loadStripeForExpressCheckout.mockReturnValue(
						new Promise( () => undefined )
					);
				},
				warning:
					'WooPayments: stopped waiting for Stripe.js after 5000 ms (timeout: 5000 ms). ' +
					'Express payment methods stay hidden until it responds.',
			},
			{
				// Stripe.js loads, but the hidden element never reports.
				hang: "Stripe's frames never load",
				setUp: () => {
					notifyOnMount = jest.fn();
				},
				warning:
					"WooPayments: stopped waiting for Stripe's hidden Express Checkout Element after 5000 ms (timeout: 5000 ms). " +
					'Express payment methods stay hidden until it responds.',
			},
		] )( 'when $hang', ( { setUp, warning } ) => {
			beforeEach( () => {
				jest.useFakeTimers();
				setUp();
			} );

			it( 'resolves false after 5 s', async () => {
				const result = checkPaymentMethodIsAvailable(
					'applePay',
					createCart( '1000', 'USD' ),
					mockApi,
					ENABLED_METHODS
				);
				let isSettled = false;
				result.then( () => {
					isSettled = true;
				} );

				// Still waiting just before the deadline, so it doesn't give up early.
				await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS - 1 );
				expect( isSettled ).toBe( false );
				await jest.advanceTimersByTimeAsync( 1 );

				await expect( result ).resolves.toBe( false );
				expect( console ).toHaveWarnedWith( warning );
			} );

			it( 'shares one 5 s wait across the express methods checked in turn', async () => {
				const cart = createCart( '1000', 'USD' );
				let isDone = false;

				const results = checkMethodsInTurn( cart );
				results.then( () => {
					isDone = true;
				} );
				await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );

				expect( isDone ).toBe( true );
				await expect( results ).resolves.toEqual( [
					false,
					false,
					false,
				] );
				expect( console ).toHaveWarned();
				// eslint-disable-next-line no-console
				expect( console.warn.mock.calls ).toHaveLength( 1 );
			} );
		} );

		it( 'uses Stripe on a later call once it arrives late', async () => {
			jest.useFakeTimers();
			let resolveStripe;
			mockApi.loadStripeForExpressCheckout.mockReturnValue(
				new Promise( ( resolve ) => {
					resolveStripe = resolve;
				} )
			);
			const cart = createCart( '1000', 'USD' );

			const [ firstResult ] = await checkPastWait( cart );
			resolveStripe( mockStripe );
			const secondResult = await checkPaymentMethodIsAvailable(
				'applePay',
				cart,
				mockApi,
				ENABLED_METHODS
			);

			expect( firstResult ).toBe( false );
			expect( secondResult ).toBe( true );
			expect(
				mockApi.loadStripeForExpressCheckout
			).toHaveBeenCalledTimes( 1 );
			expect( console ).toHaveWarned();
		} );

		it( 'asks block checkout to check the express methods again once Stripe.js arrives late', async () => {
			jest.useFakeTimers();
			let resolveStripe;
			mockApi.loadStripeForExpressCheckout.mockReturnValue(
				new Promise( ( resolve ) => {
					resolveStripe = resolve;
				} )
			);
			const cart = createCart( '1000', 'USD' );

			await checkPastWait( cart );
			await checkPaymentMethodIsAvailable(
				'googlePay',
				cart,
				mockApi,
				ENABLED_METHODS
			);
			expect( mockUpdateAvailablePaymentMethods ).not.toHaveBeenCalled();
			resolveStripe( mockStripe );
			await jest.advanceTimersByTimeAsync( 0 );

			expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes(
				1
			);
			expect( console ).toHaveWarned();
		} );

		it( 'does not ask for another check when Stripe.js loads in time', async () => {
			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD' ),
				mockApi,
				ENABLED_METHODS
			);

			expect( mockUpdateAvailablePaymentMethods ).not.toHaveBeenCalled();
		} );

		// Stripe.js loads, but Stripe's frames can't (a `frame-src 'self'` CSP,
		// or the frame pages failing), so the hidden element never reports.
		describe( "when the hidden element's frames never load", () => {
			const AVAILABLE_METHODS = {
				applePay: true,
				googlePay: false,
				amazonPay: true,
			};
			const CART_CHANGE_DELAY_MS = 2000;
			const lateReady = () =>
				eventHandlers.ready( {
					availablePaymentMethods: AVAILABLE_METHODS,
				} );

			beforeEach( () => {
				jest.useFakeTimers();
				// The element mounts but never reports.
				notifyOnMount = jest.fn();
			} );

			it( 'asks block checkout to check again once the element becomes ready', async () => {
				const cart = createCart( '1000', 'USD' );
				await checkPastWait( cart );
				expect(
					mockUpdateAvailablePaymentMethods
				).not.toHaveBeenCalled();

				lateReady();
				await jest.advanceTimersByTimeAsync( 0 );
				const resultAfterReady = await checkPaymentMethodIsAvailable(
					'applePay',
					cart,
					mockApi,
					ENABLED_METHODS
				);

				expect(
					mockUpdateAvailablePaymentMethods
				).toHaveBeenCalledTimes( 1 );
				expect( resultAfterReady ).toBe( true );
				expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
				expect( console ).toHaveWarned();
			} );

			it( 'asks for one re-check when the express methods all ran out of time on the same element', async () => {
				const cart = createCart( '1000', 'USD' );
				await Promise.all( [
					checkMethodsInTurn( cart ),
					jest.advanceTimersByTimeAsync( SLOW_LOAD_MS ),
				] );

				lateReady();
				await jest.advanceTimersByTimeAsync( 0 );

				expect(
					mockUpdateAvailablePaymentMethods
				).toHaveBeenCalledTimes( 1 );
				expect( console ).toHaveWarned();
			} );

			// A store whose frames load: the first cart's element reported in
			// time, and the shopper changes the currency after its wait would
			// have ended, so the cart needs a new element.
			it( 'gives a changed cart its own wait', async () => {
				const readyAfter = ( ms ) => () => {
					setTimeout(
						() =>
							eventHandlers.ready( {
								availablePaymentMethods: AVAILABLE_METHODS,
							} ),
						ms
					);
				};
				notifyOnMount
					.mockImplementationOnce( readyAfter( 0 ) )
					.mockImplementationOnce( readyAfter( 1000 ) );
				await Promise.all( [
					checkPaymentMethodIsAvailable(
						'applePay',
						createCart( '1000', 'USD' ),
						mockApi,
						ENABLED_METHODS
					),
					jest.advanceTimersByTimeAsync( 0 ),
				] );
				await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );

				const changedCartResult = checkPaymentMethodIsAvailable(
					'applePay',
					createCart( '2000', 'EUR' ),
					mockApi,
					ENABLED_METHODS
				);
				await jest.advanceTimersByTimeAsync( 1000 );

				await expect( changedCartResult ).resolves.toBe( true );
			} );

			it( 'removes the timed-out element once the cart changes, and checks again on going back to that cart', async () => {
				const originalCart = createCart( '1000', 'USD' );
				await checkPastWait( originalCart );
				const timedOutContainer =
					mockEceButton.mount.mock.calls[ 0 ][ 0 ];
				expect( mockEceButton.unmount ).not.toHaveBeenCalled();
				expect( timedOutContainer.isConnected ).toBe( true );

				const changedCartCheck = checkPaymentMethodIsAvailable(
					'applePay',
					createCart( '2000', 'USD' ),
					mockApi,
					ENABLED_METHODS
				);
				// Removed as soon as the new cart's check starts, not when it ends.
				await jest.advanceTimersByTimeAsync( 0 );
				expect( mockEceButton.unmount ).toHaveBeenCalledTimes( 1 );
				expect( timedOutContainer.isConnected ).toBe( false );

				await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );
				await changedCartCheck;
				expect(
					mockEceButton.mount.mock.calls[ 1 ][ 0 ].isConnected
				).toBe( true );

				await checkPastWait( originalCart );
				expect( mockStripe.elements ).toHaveBeenCalledTimes( 3 );
				expect( console ).toHaveWarned();
			} );

			it( 'warns once per page load, not again for each cart that times out', async () => {
				await checkPastWait( createCart( '1000', 'USD' ) );
				await checkPastWait( createCart( '2000', 'USD' ) );
				await checkPastWait( createCart( '1000', 'USD' ) );

				expect( mockStripe.elements ).toHaveBeenCalledTimes( 3 );
				expect( console ).toHaveWarned();
				// eslint-disable-next-line no-console
				expect( console.warn.mock.calls ).toHaveLength( 1 );
			} );

			// Blocks starts a new run on a cart change even while the previous
			// run is still waiting. A cart in another currency needs its own
			// element, so the two time out one after another.
			it( 'removes the first timed-out element when an overlapping check for another cart times out', async () => {
				const originalCart = createCart( '1000', 'USD' );
				const originalCartCheck = checkPaymentMethodIsAvailable(
					'applePay',
					originalCart,
					mockApi,
					ENABLED_METHODS
				);
				await jest.advanceTimersByTimeAsync( CART_CHANGE_DELAY_MS );
				const changedCartCheck = checkPaymentMethodIsAvailable(
					'applePay',
					createCart( '2000', 'EUR' ),
					mockApi,
					ENABLED_METHODS
				);
				await jest.advanceTimersByTimeAsync(
					SLOW_LOAD_MS + CART_CHANGE_DELAY_MS
				);
				await Promise.all( [ originalCartCheck, changedCartCheck ] );

				const originalContainer =
					mockEceButton.mount.mock.calls[ 0 ][ 0 ];
				expect( mockEceButton.unmount ).toHaveBeenCalledTimes( 1 );
				expect( originalContainer.isConnected ).toBe( false );
				expect(
					mockEceButton.mount.mock.calls[ 1 ][ 0 ].isConnected
				).toBe( true );

				await checkPastWait( originalCart );
				expect( mockStripe.elements ).toHaveBeenCalledTimes( 3 );
				expect( console ).toHaveWarned();
			} );

			// A cart change starts a new run while the first element is still
			// loading. The run waits out that element once: its later methods
			// don't start a new wait, and the element's late answer counts.
			it( 'lets a cart change share the wait of the element still loading, then uses its late answer', async () => {
				const originalCartRun = checkMethodsInTurn(
					createCart( '1000', 'USD' )
				);
				await jest.advanceTimersByTimeAsync( CART_CHANGE_DELAY_MS );
				const changedCart = createCart( '2000', 'USD' );
				let isChangedCartRunDone = false;
				const changedCartRun = checkMethodsInTurn( changedCart );
				changedCartRun.then( () => {
					isChangedCartRunDone = true;
				} );
				await jest.advanceTimersByTimeAsync(
					SLOW_LOAD_MS - CART_CHANGE_DELAY_MS
				);

				expect( isChangedCartRunDone ).toBe( true );
				await expect( changedCartRun ).resolves.toEqual( [
					false,
					false,
					false,
				] );
				await originalCartRun;
				expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );

				lateReady();
				await jest.advanceTimersByTimeAsync( 0 );

				expect(
					mockUpdateAvailablePaymentMethods
				).toHaveBeenCalledTimes( 1 );
				expect(
					await checkPaymentMethodIsAvailable(
						'applePay',
						changedCart,
						mockApi,
						ENABLED_METHODS
					)
				).toBe( true );
				expect( console ).toHaveWarned();
			} );

			describe( 'with a separate element per cart', () => {
				let buttons;

				beforeEach( () => {
					buttons = [];
					mockElements.create.mockImplementation( () => {
						const handlers = {};
						const button = {
							handlers,
							on: jest.fn( ( event, handler ) => {
								handlers[ event ] = handler;
							} ),
							mount: jest.fn( ( container ) => {
								mountedContainers.push( container );
							} ),
							unmount: jest.fn(),
						};
						buttons.push( button );
						return button;
					} );
				} );

				it( 'removes a timed-out element when an overlapping check for another cart succeeds', async () => {
					const originalCartCheck = checkPaymentMethodIsAvailable(
						'applePay',
						createCart( '1000', 'USD' ),
						mockApi,
						ENABLED_METHODS
					);
					await jest.advanceTimersByTimeAsync( CART_CHANGE_DELAY_MS );
					const changedCartCheck = checkPaymentMethodIsAvailable(
						'applePay',
						createCart( '2000', 'EUR' ),
						mockApi,
						ENABLED_METHODS
					);
					await jest.advanceTimersByTimeAsync(
						SLOW_LOAD_MS - CART_CHANGE_DELAY_MS
					);
					await expect( originalCartCheck ).resolves.toBe( false );

					buttons[ 1 ].handlers.ready( {
						availablePaymentMethods: AVAILABLE_METHODS,
					} );
					await expect( changedCartCheck ).resolves.toBe( true );

					expect( buttons[ 0 ].unmount ).toHaveBeenCalledTimes( 1 );
					expect(
						buttons[ 0 ].mount.mock.calls[ 0 ][ 0 ].isConnected
					).toBe( false );
					expect( console ).toHaveWarned();
				} );

				it.each( [ 'ready', 'loaderror' ] )(
					'ignores a %s event from an element it removed',
					async ( event ) => {
						await checkPastWait( createCart( '1000', 'USD' ) );
						await checkPastWait( createCart( '2000', 'USD' ) );
						expect( buttons[ 0 ].unmount ).toHaveBeenCalledTimes(
							1
						);

						buttons[ 0 ].handlers[ event ]( {
							availablePaymentMethods: AVAILABLE_METHODS,
						} );
						await jest.advanceTimersByTimeAsync( 0 );

						expect( buttons[ 0 ].unmount ).toHaveBeenCalledTimes(
							1
						);
						expect(
							mockUpdateAvailablePaymentMethods
						).not.toHaveBeenCalled();
						expect( console ).toHaveWarned();
					}
				);
			} );

			it( 'does not ask for another check when the element fails to load late', async () => {
				await checkPastWait( createCart( '1000', 'USD' ) );

				eventHandlers.loaderror();
				await jest.advanceTimersByTimeAsync( 0 );

				expect(
					mockUpdateAvailablePaymentMethods
				).not.toHaveBeenCalled();
				expect( console ).toHaveWarned();
			} );
		} );

		describe( 'when Stripe.js settles after the wait', () => {
			const STRIPE_LOAD_ERROR = new Error( 'Stripe object not found' );
			let resolveStripe;
			let rejectStripe;

			// Runs one express check past the wait while Stripe.js is still loading.
			const timeOutWhileStripeLoads = async () => {
				mockApi.loadStripeForExpressCheckout.mockReturnValueOnce(
					new Promise( ( resolve, reject ) => {
						resolveStripe = resolve;
						rejectStripe = reject;
					} )
				);
				jest.useFakeTimers();
				await checkPastWait( createCart( '1000', 'USD' ) );
				expect( console ).toHaveWarned();
			};

			// Lets the late settlement run, then waits one real tick so that a
			// rejection nobody handled reaches Jest, which fails this test, while
			// the test is still running.
			const flushLateSettlement = async () => {
				await jest.advanceTimersByTimeAsync( 0 );
				jest.useRealTimers();
				await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
			};

			it( 'does not ask for another check when the late load fails', async () => {
				await timeOutWhileStripeLoads();

				resolveStripe( { error: STRIPE_LOAD_ERROR } );
				await flushLateSettlement();

				expect(
					mockUpdateAvailablePaymentMethods
				).not.toHaveBeenCalled();
			} );

			it( 'clears the failed late load so a later check loads Stripe.js again', async () => {
				const cart = createCart( '1000', 'USD' );
				await timeOutWhileStripeLoads();
				resolveStripe( { error: STRIPE_LOAD_ERROR } );
				await flushLateSettlement();

				const resultFromFailedLoad =
					await checkPaymentMethodIsAvailable(
						'applePay',
						cart,
						mockApi,
						ENABLED_METHODS
					);
				const resultFromNewLoad = await checkPaymentMethodIsAvailable(
					'applePay',
					cart,
					mockApi,
					ENABLED_METHODS
				);

				expect( resultFromFailedLoad ).toBe( false );
				expect( resultFromNewLoad ).toBe( true );
				expect(
					mockApi.loadStripeForExpressCheckout
				).toHaveBeenCalledTimes( 2 );
			} );

			it( 'warns about Stripe.js once per page load, not again when a reload times out too', async () => {
				const cart = createCart( '1000', 'USD' );
				await timeOutWhileStripeLoads();
				resolveStripe( { error: STRIPE_LOAD_ERROR } );
				await flushLateSettlement();
				// Clears the failed load, so the next check loads Stripe.js again.
				await checkPaymentMethodIsAvailable(
					'applePay',
					cart,
					mockApi,
					ENABLED_METHODS
				);

				mockApi.loadStripeForExpressCheckout.mockReturnValueOnce(
					new Promise( () => undefined )
				);
				jest.useFakeTimers();
				const [ resultFromNewLoad ] = await checkPastWait( cart );

				expect( resultFromNewLoad ).toBe( false );
				expect(
					mockApi.loadStripeForExpressCheckout
				).toHaveBeenCalledTimes( 2 );
				// eslint-disable-next-line no-console
				expect( console.warn.mock.calls ).toHaveLength( 1 );
			} );

			it( 'does not ask for another check when the late load rejects', async () => {
				await timeOutWhileStripeLoads();

				rejectStripe( STRIPE_LOAD_ERROR );
				await flushLateSettlement();

				expect(
					mockUpdateAvailablePaymentMethods
				).not.toHaveBeenCalled();
			} );

			it( 'clears the rejected late load so a later check loads Stripe.js again', async () => {
				const cart = createCart( '1000', 'USD' );
				await timeOutWhileStripeLoads();
				rejectStripe( STRIPE_LOAD_ERROR );
				await flushLateSettlement();

				const resultFromRejectedLoad =
					await checkPaymentMethodIsAvailable(
						'applePay',
						cart,
						mockApi,
						ENABLED_METHODS
					);
				const resultFromNewLoad = await checkPaymentMethodIsAvailable(
					'applePay',
					cart,
					mockApi,
					ENABLED_METHODS
				);

				expect( resultFromRejectedLoad ).toBe( false );
				expect( resultFromNewLoad ).toBe( true );
				expect(
					mockApi.loadStripeForExpressCheckout
				).toHaveBeenCalledTimes( 2 );
			} );

			it( 'does not throw when block checkout has no payment store', async () => {
				await timeOutWhileStripeLoads();
				dispatch.mockReturnValueOnce( undefined );

				resolveStripe( mockStripe );
				await flushLateSettlement();

				expect( dispatch ).toHaveBeenLastCalledWith(
					'wc/store/payment'
				);
			} );

			it( 'does not throw when the payment store has no re-check action', async () => {
				await timeOutWhileStripeLoads();
				dispatch.mockReturnValueOnce( {} );

				resolveStripe( mockStripe );
				await flushLateSettlement();

				expect( dispatch ).toHaveBeenLastCalledWith(
					'wc/store/payment'
				);
			} );
		} );
	} );

	describe( 'when wallet availability is remembered', () => {
		const STORAGE_KEY = 'wcpay_express_wallet_availability';
		const PUBLISHABLE_KEY = 'pk_test_123';
		const ACCOUNT_ID = 'acct_123';
		const USD_CHECK_KEY = 'priced-usd-payment-null-card,amazon_pay';
		const CHECK_SETTINGS =
			'{"useConfirmationToken":true,"isManualCaptureEnabled":false}';
		const USD_CONTEXT = `${ PUBLISHABLE_KEY }|${ ACCOUNT_ID }|${ USD_CHECK_KEY }|${ CHECK_SETTINGS }`;
		const NOW = Date.UTC( 2026, 11, 15, 9, 0, 0 );
		const HOUR_MS = 60 * 60 * 1000;
		const DAY_MS = 24 * HOUR_MS;
		const SLOW_LOAD_MS = 5000;
		const VERIFY_AT_LATEST_MS = 4000;
		// What the file's mock element reports.
		const ELEMENT_METHODS = {
			applePay: true,
			googlePay: false,
			amazonPay: true,
		};
		const OTHER_METHODS = {
			applePay: false,
			googlePay: true,
			amazonPay: false,
		};
		let restoreReadyState;
		let addEventListener;

		const seed = ( methods, { context = USD_CONTEXT, at = NOW } = {} ) => {
			const item = JSON.stringify( { [ context ]: { at, methods } } );
			localStorage.setItem( STORAGE_KEY, item );
			return item;
		};

		const storedEntry = () =>
			JSON.parse( localStorage.getItem( STORAGE_KEY ) )?.[ USD_CONTEXT ];

		const ask = ( paymentMethod, totalPrice = '1000', currency = 'USD' ) =>
			checkPaymentMethodIsAvailable(
				paymentMethod,
				createCart( totalPrice, currency ),
				mockApi,
				ENABLED_METHODS
			);

		const askAll = async () => [
			await ask( 'applePay' ),
			await ask( 'googlePay' ),
			await ask( 'amazonPay' ),
		];

		const markPageLoaded = () => {
			restoreReadyState?.();
			restoreReadyState = null;
		};

		// Lets the wait for an idle moment pass, and the check that follows it
		// run until it needs time to pass.
		const passIdleWait = () => jest.runOnlyPendingTimersAsync();

		const finishLoading = async () => {
			markPageLoaded();
			window.dispatchEvent( new Event( 'load' ) );
			await passIdleWait();
		};

		// A new page view: the module and its page-view state start over.
		const startNewPageView = () => {
			jest.isolateModules( () => {
				( {
					checkPaymentMethodIsAvailable,
				} = require( '../checkPaymentMethodIsAvailable' ) );
			} );
		};

		beforeEach( () => {
			window.wcpayExpressCheckoutParams.flags = {
				isWalletAvailabilityRemembered: true,
			};
			window.wcpayExpressCheckoutParams.stripe = {
				publishableKey: PUBLISHABLE_KEY,
				accountId: ACCOUNT_ID,
			};
			localStorage.clear();
			jest.useFakeTimers( { now: NOW } );
			restoreReadyState = overrideProperty(
				document,
				'readyState',
				'loading'
			);
			addEventListener = jest.spyOn( window, 'addEventListener' );
		} );

		afterEach( () => {
			// A page view that never loaded leaves its check waiting for `load`.
			addEventListener.mock.calls
				.filter( ( [ type ] ) => type === 'load' )
				.forEach( ( [ type, listener, options ] ) =>
					window.removeEventListener( type, listener, options )
				);
			addEventListener.mockRestore();
			markPageLoaded();
			localStorage.clear();
			jest.useRealTimers();
		} );

		it( 'stores the answer of the first check', async () => {
			expect( await ask( 'applePay' ) ).toBe( true );

			expect( storedEntry().methods ).toEqual( {
				applePay: true,
				googlePay: false,
				amazonPay: true,
			} );
		} );

		it( 'stores a check that found no wallets', async () => {
			notifyOnMount.mockImplementationOnce( () =>
				eventHandlers.ready( { availablePaymentMethods: undefined } )
			);

			expect( await ask( 'applePay' ) ).toBe( false );

			expect( storedEntry().methods ).toEqual( {
				applePay: false,
				googlePay: false,
				amazonPay: false,
			} );
		} );

		it( 'answers from the stored answer without loading Stripe.js', async () => {
			seed( OTHER_METHODS );

			expect( await askAll() ).toEqual( [ false, true, false ] );
			expect(
				mockApi.loadStripeForExpressCheckout
			).not.toHaveBeenCalled();
			expect( mockStripe.elements ).not.toHaveBeenCalled();
		} );

		it( 'runs the real check once after the page has loaded', async () => {
			seed( OTHER_METHODS );
			await askAll();
			await jest.advanceTimersByTimeAsync( VERIFY_AT_LATEST_MS - 1 );
			expect( mockStripe.elements ).not.toHaveBeenCalled();

			await finishLoading();

			expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
			expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes(
				1
			);
		} );

		it( 'runs the real check 4 s after the stored answer when the page is still loading', async () => {
			seed( OTHER_METHODS );
			await ask( 'applePay' );

			await jest.advanceTimersByTimeAsync( VERIFY_AT_LATEST_MS );

			expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
			expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes(
				1
			);
			// The page's own `load` later runs nothing more.
			await finishLoading();
			expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'runs the real check without waiting when the page has already loaded', async () => {
			markPageLoaded();
			seed( OTHER_METHODS );

			await ask( 'applePay' );
			expect(
				mockApi.loadStripeForExpressCheckout
			).not.toHaveBeenCalled();
			await passIdleWait();

			expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'corrects the page and the stored answer when the real check differs', async () => {
			seed( OTHER_METHODS );
			await ask( 'applePay' );

			await finishLoading();

			expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes(
				1
			);
			expect( recordUserEvent ).toHaveBeenCalledWith(
				'express_remembered_wallets_mismatch',
				{ reason: 'different' }
			);
			expect( storedEntry().methods ).toEqual( {
				applePay: true,
				googlePay: false,
				amazonPay: true,
			} );
			expect( await ask( 'applePay' ) ).toBe( true );
		} );

		it( 'changes nothing on the page when the real check agrees, and renews the stored answer', async () => {
			seed( ELEMENT_METHODS, { at: NOW - HOUR_MS } );
			await ask( 'applePay' );

			await finishLoading();

			expect( mockUpdateAvailablePaymentMethods ).not.toHaveBeenCalled();
			expect( recordUserEvent ).not.toHaveBeenCalled();
			// The check ran at once after `load`.
			expect( storedEntry().at ).toBe( NOW );
		} );

		// A check that gives up says nothing about the device, and Stripe may
		// be blocked on it: the stored answer is dropped, and the page goes
		// back to the check it uses without one.
		it.each( [
			{
				way: 'the element never reports',
				giveUp: () => {
					notifyOnMount = jest.fn();
				},
				checkConsole: () => expect( console ).toHaveWarned(),
			},
			{
				way: 'the element fails to load',
				giveUp: () => {
					notifyOnMount.mockImplementation( () =>
						eventHandlers.loaderror()
					);
				},
				checkConsole: () => expect( console ).not.toHaveWarned(),
			},
			{
				way: 'Stripe.js never loads',
				giveUp: () => {
					mockApi.loadStripeForExpressCheckout.mockReturnValue(
						new Promise( () => undefined )
					);
				},
				checkConsole: () => expect( console ).toHaveWarned(),
			},
			{
				way: 'Stripe.js loads with an error',
				giveUp: () => {
					mockApi.loadStripeForExpressCheckout.mockResolvedValue( {
						error: 'some error',
					} );
				},
				checkConsole: () => expect( console ).not.toHaveWarned(),
			},
		] )(
			'goes back to the check without a stored answer when $way',
			async ( { giveUp, checkConsole } ) => {
				giveUp();
				seed(
					{ applePay: true, googlePay: false, amazonPay: false },
					{ at: NOW - HOUR_MS }
				);
				expect( await ask( 'applePay' ) ).toBe( true );

				await finishLoading();
				await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );

				expect( storedEntry() ).toBeUndefined();
				expect(
					mockUpdateAvailablePaymentMethods
				).toHaveBeenCalledTimes( 1 );
				expect( recordUserEvent ).toHaveBeenCalledWith(
					'express_remembered_wallets_mismatch',
					{ reason: 'no_answer' }
				);
				expect( await ask( 'applePay' ) ).toBe( false );
				checkConsole();
			}
		);

		it( 'shows a late answer from the element after a give-up, and stores it on the next ask', async () => {
			notifyOnMount = jest.fn();
			seed( OTHER_METHODS );
			await ask( 'applePay' );
			await finishLoading();
			await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );
			expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes(
				1
			);

			eventHandlers.ready( { availablePaymentMethods: ELEMENT_METHODS } );
			await jest.advanceTimersByTimeAsync( 0 );

			expect( mockUpdateAvailablePaymentMethods ).toHaveBeenCalledTimes(
				2
			);
			expect( await ask( 'applePay' ) ).toBe( true );
			expect( storedEntry().methods ).toEqual( {
				applePay: true,
				googlePay: false,
				amazonPay: true,
			} );
			expect( console ).toHaveWarned();
		} );

		it( 'uses the real check for later cart changes on the same view', async () => {
			seed( OTHER_METHODS );
			await ask( 'applePay' );
			await finishLoading();
			// Another tab stores a different answer for the same cart.
			seed( OTHER_METHODS );

			expect( await ask( 'applePay', '2500' ) ).toBe( true );
			expect( await ask( 'googlePay', '2500' ) ).toBe( false );
			expect( mockStripe.elements ).toHaveBeenCalledTimes( 1 );
		} );

		it( 'ignores a stored answer that is older than 24 hours', async () => {
			seed( OTHER_METHODS, { at: NOW - DAY_MS - 1 } );

			const result = ask( 'applePay' );
			expect(
				mockApi.loadStripeForExpressCheckout
			).toHaveBeenCalledTimes( 1 );

			expect( await result ).toBe( true );
		} );

		it.each( [
			[
				'for another account',
				() => {
					window.wcpayExpressCheckoutParams.stripe = {
						publishableKey: PUBLISHABLE_KEY,
						accountId: 'acct_other',
					};
					return ask( 'applePay' );
				},
			],
			[
				'for a cart in another currency',
				() => ask( 'applePay', '1000', 'EUR' ),
			],
		] )(
			'ignores an answer stored %s on a later page view',
			async ( _, askOnTheNextView ) => {
				await ask( 'applePay' );
				startNewPageView();
				mockApi.loadStripeForExpressCheckout.mockClear();

				const result = askOnTheNextView();
				expect(
					mockApi.loadStripeForExpressCheckout
				).toHaveBeenCalledTimes( 1 );

				expect( await result ).toBe( true );
			}
		);

		it.each( [
			[ 'turns it off', { isWalletAvailabilityRemembered: false } ],
			[ 'does not say', {} ],
		] )(
			'neither reads nor writes when the store %s',
			async ( _, flags ) => {
				window.wcpayExpressCheckoutParams.flags = flags;
				const item = seed( OTHER_METHODS );
				const getItem = jest.spyOn( Storage.prototype, 'getItem' );
				const setItem = jest.spyOn( Storage.prototype, 'setItem' );
				try {
					expect( await ask( 'applePay' ) ).toBe( true );
					expect( getItem ).not.toHaveBeenCalled();
					expect( setItem ).not.toHaveBeenCalled();
				} finally {
					getItem.mockRestore();
					setItem.mockRestore();
				}
				expect( localStorage.getItem( STORAGE_KEY ) ).toBe( item );
			}
		);

		it( 'works as before when storage is unavailable', async () => {
			const throwBlocked = () => {
				throw new Error( 'SecurityError' );
			};
			const getItem = jest
				.spyOn( Storage.prototype, 'getItem' )
				.mockImplementation( throwBlocked );
			const setItem = jest
				.spyOn( Storage.prototype, 'setItem' )
				.mockImplementation( throwBlocked );
			try {
				expect( await ask( 'applePay' ) ).toBe( true );
			} finally {
				getItem.mockRestore();
				setItem.mockRestore();
			}
		} );
	} );
} );
