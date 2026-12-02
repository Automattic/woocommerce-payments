/**
 * External dependencies
 */
import { dispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	checkPaymentMethodIsAvailable,
	_resetForTesting,
} from '../checkPaymentMethodIsAvailable';

const ENABLED_METHODS = [ 'payment_request', 'amazon_pay' ];

// Mock the utils index module.
jest.mock( '..', () => ( {
	getExpressCheckoutData: jest.fn( ( key ) => {
		if ( key === 'checkout' ) {
			return { currency_decimals: 2 };
		}
		return null;
	} ),
} ) );

jest.mock( '../../transformers/wc-to-stripe', () => ( {
	transformPrice: jest.fn( ( price ) => price ),
} ) );

jest.mock( '@wordpress/hooks', () => ( {
	applyFilters: jest.fn( ( _, value ) => value ),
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
	let mockApi;
	let mockEceButton;
	let mockElements;
	let mockStripe;
	let eventHandlers;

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
		_resetForTesting();
		mockUpdateAvailablePaymentMethods.mockClear();
		eventHandlers = {};

		mockEceButton = {
			on: jest.fn( ( event, handler ) => {
				eventHandlers[ event ] = handler;
			} ),
			mount: jest.fn( () => {
				// Trigger the ready event asynchronously after mount.
				Promise.resolve().then( () => {
					if ( eventHandlers.ready ) {
						eventHandlers.ready( {
							availablePaymentMethods: {
								applePay: true,
								googlePay: false,
								amazonPay: true,
							},
						} );
					}
				} );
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

	it( 'returns true for available method', async () => {
		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( true );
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
		mockEceButton.mount.mockImplementationOnce( () => {
			Promise.resolve().then( () =>
				eventHandlers.ready( { availablePaymentMethods: undefined } )
			);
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
		mockApi.loadStripeForExpressCheckout.mockResolvedValue( {
			error: 'some error',
		} );

		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( false );
	} );

	it( 'returns false when stripe loading throws', async () => {
		mockApi.loadStripeForExpressCheckout.mockRejectedValue(
			new Error( 'load failed' )
		);

		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( false );
	} );

	it( 'returns false on loaderror event', async () => {
		mockEceButton.mount.mockImplementation( () => {
			Promise.resolve().then( () => {
				if ( eventHandlers.loaderror ) {
					eventHandlers.loaderror();
				}
			} );
		} );

		const result = await checkPaymentMethodIsAvailable(
			'applePay',
			createCart( '1000', 'USD' ),
			mockApi,
			ENABLED_METHODS
		);

		expect( result ).toBe( false );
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

	it( 'different cart totals trigger separate checks', async () => {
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

		expect( mockStripe.elements ).toHaveBeenCalledTimes( 2 );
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
		afterEach( () => {
			delete global.wcpayExpressCheckoutParams;
		} );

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

			expect( mockStripe.elements ).toHaveBeenCalledWith(
				expect.not.objectContaining( {
					setupFutureUsage: expect.anything(),
				} )
			);
		} );

		// The page-load globals go stale the moment the shopper edits the cart without a
		// reload, so the live cart has to win.
		it( 'reads the live cart rather than the page-load globals', async () => {
			global.wcpayExpressCheckoutParams = {
				setup_future_usage: 'off_session',
			};

			await checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD', {
					wcpay: { setup_future_usage: null },
				} ),
				mockApi,
				ENABLED_METHODS
			);

			expect( mockStripe.elements ).toHaveBeenCalledWith(
				expect.not.objectContaining( {
					setupFutureUsage: expect.anything(),
				} )
			);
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

		afterEach( () => {
			jest.useRealTimers();
		} );

		it( 'resolves false after 5 s when Stripe.js never loads', async () => {
			jest.useFakeTimers();
			mockApi.loadStripeForExpressCheckout.mockReturnValue(
				new Promise( () => {} )
			);

			const result = checkPaymentMethodIsAvailable(
				'applePay',
				createCart( '1000', 'USD' ),
				mockApi,
				ENABLED_METHODS
			);
			await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );

			await expect( result ).resolves.toBe( false );
		} );

		it( 'shares one 5 s wait across the express methods checked in turn', async () => {
			jest.useFakeTimers();
			mockApi.loadStripeForExpressCheckout.mockReturnValue(
				new Promise( () => undefined )
			);
			const cart = createCart( '1000', 'USD' );
			let isDone = false;

			const results = ( async () => [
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
			] )();
			results.then( () => {
				isDone = true;
			} );
			await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );

			expect( isDone ).toBe( true );
			await expect( results ).resolves.toEqual( [ false, false, false ] );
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

			const firstCall = checkPaymentMethodIsAvailable(
				'applePay',
				cart,
				mockApi,
				ENABLED_METHODS
			);
			await jest.advanceTimersByTimeAsync( SLOW_LOAD_MS );
			await firstCall;
			resolveStripe( mockStripe );
			const secondResult = await checkPaymentMethodIsAvailable(
				'applePay',
				cart,
				mockApi,
				ENABLED_METHODS
			);

			await expect( firstCall ).resolves.toBe( false );
			expect( secondResult ).toBe( true );
			expect(
				mockApi.loadStripeForExpressCheckout
			).toHaveBeenCalledTimes( 1 );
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

			await Promise.all( [
				checkPaymentMethodIsAvailable(
					'applePay',
					cart,
					mockApi,
					ENABLED_METHODS
				),
				jest.advanceTimersByTimeAsync( SLOW_LOAD_MS ),
			] );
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

		describe( 'when Stripe.js settles after the wait', () => {
			const STRIPE_LOAD_ERROR = new Error( 'Stripe object not found' );
			let resolveStripe;
			let rejectStripe;
			let unhandledRejections;
			const recordUnhandledRejection = ( reason ) =>
				unhandledRejections.push( reason );

			// Runs one express check past the wait while Stripe.js is still loading.
			const timeOutWhileStripeLoads = async () => {
				mockApi.loadStripeForExpressCheckout.mockReturnValueOnce(
					new Promise( ( resolve, reject ) => {
						resolveStripe = resolve;
						rejectStripe = reject;
					} )
				);
				jest.useFakeTimers();
				await Promise.all( [
					checkPaymentMethodIsAvailable(
						'applePay',
						createCart( '1000', 'USD' ),
						mockApi,
						ENABLED_METHODS
					),
					jest.advanceTimersByTimeAsync( SLOW_LOAD_MS ),
				] );
			};

			// Lets the late settlement run, then waits one real tick so Node
			// reports any rejection nobody handled.
			const flushLateSettlement = async () => {
				await jest.advanceTimersByTimeAsync( 0 );
				jest.useRealTimers();
				await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
			};

			beforeEach( () => {
				unhandledRejections = [];
				process.on( 'unhandledRejection', recordUnhandledRejection );
			} );

			afterEach( () => {
				process.off( 'unhandledRejection', recordUnhandledRejection );
			} );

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

			it( 'does not ask for another check, or leak the rejection, when the late load rejects', async () => {
				await timeOutWhileStripeLoads();

				rejectStripe( STRIPE_LOAD_ERROR );
				await flushLateSettlement();

				expect(
					mockUpdateAvailablePaymentMethods
				).not.toHaveBeenCalled();
				expect( unhandledRejections ).toEqual( [] );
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
				expect( unhandledRejections ).toEqual( [] );
			} );

			it( 'does not throw when the payment store has no re-check action', async () => {
				await timeOutWhileStripeLoads();
				dispatch.mockReturnValueOnce( {} );

				resolveStripe( mockStripe );
				await flushLateSettlement();

				expect( dispatch ).toHaveBeenLastCalledWith(
					'wc/store/payment'
				);
				expect( unhandledRejections ).toEqual( [] );
			} );
		} );
	} );
} );
