/* eslint-disable testing-library/no-unnecessary-act */
/**
 * External dependencies
 */
import { render, screen, act } from '@testing-library/react';
import { useEffect } from 'react';
import { createFakePaymentEvents } from 'jest-utils/fake-payment-events';
/**
 * Internal dependencies
 */
import PaymentProcessor from '../payment-processor';
import { PaymentElement } from '@stripe/react-stripe-js';
import { useCustomerData } from '../utils';
import { validateElements } from 'wcpay/checkout/utils/validate-elements';
import { registerPlaceOrderCheck } from '../guard-place-order';

jest.mock( 'wcpay/checkout/utils/validate-elements', () => ( {
	validateElements: jest.fn().mockResolvedValue(),
} ) );
jest.mock( '../utils', () => ( {
	...jest.requireActual( '../utils' ),
	useCustomerData: jest.fn(),
} ) );
jest.mock( '../hooks', () => ( {
	usePaymentCompleteHandler: () => null,
	usePaymentFailHandler: () => null,
} ) );
jest.mock( '../guard-place-order', () => ( {
	registerPlaceOrderCheck: jest.fn( () => () => {} ),
} ) );
// Like the real registry, the same registered methods on every call.
const mockPaymentMethods = {
	woocommerce_payments: { supports: { showSaveOption: false } },
};
jest.mock( '@woocommerce/blocks-registry', () => ( {
	getPaymentMethods: () => mockPaymentMethods,
} ) );
jest.mock( '@stripe/react-stripe-js', () => ( {
	PaymentElement: jest.fn(),
	useElements: jest.fn(),
	useStripe: jest.fn(),
} ) );

const getPaymentElementOptions = () =>
	PaymentElement.mock.lastCall[ 0 ].options;

describe( 'PaymentProcessor', () => {
	let mockApi;
	let mockCreatePaymentMethod;
	let originalCheckoutConfig;

	beforeEach( () => {
		useCustomerData.mockReset().mockReturnValue( {} );
		originalCheckoutConfig = Object.getOwnPropertyDescriptor(
			global,
			'wcpay_upe_config'
		);
		global.wcpay_upe_config = { paymentMethodsConfig: {} };
		registerPlaceOrderCheck.mockClear().mockReturnValue( () => {} );
		PaymentElement.mockImplementation( ( { onReady } ) => {
			useEffect( () => {
				onReady();
			}, [ onReady ] );

			return null;
		} );
		mockCreatePaymentMethod = jest
			.fn()
			.mockResolvedValue( { paymentMethod: {} } );
		mockApi = {
			getStripeForUPE: () =>
				Promise.resolve( {
					createPaymentMethod: mockCreatePaymentMethod,
				} ),
		};
	} );

	afterEach( () => {
		if ( originalCheckoutConfig ) {
			Object.defineProperty(
				global,
				'wcpay_upe_config',
				originalCheckoutConfig
			);
		} else {
			delete global.wcpay_upe_config;
		}
	} );

	it( 'tells the Place Order guard only once its check is in place', () => {
		const onPaymentSetup = jest.fn( () => () => {} );

		render(
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId="card"
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup } }
				fingerprint=""
				shouldSavePayment={ false }
				upeMethods={ { card: { gatewayId: 'woocommerce_payments' } } }
			/>
		);

		expect( registerPlaceOrderCheck ).toHaveBeenCalledWith(
			'woocommerce_payments',
			{ waitsForStripeJs: false }
		);
		expect( onPaymentSetup.mock.invocationCallOrder[ 0 ] ).toBeLessThan(
			registerPlaceOrderCheck.mock.invocationCallOrder[ 0 ]
		);
	} );

	it( 'tells the Place Order guard only once Blocks takes up its check', () => {
		const { PaymentEvents, getCommittedObservers } =
			createFakePaymentEvents();
		const committedObserversAtRegistration = [];
		registerPlaceOrderCheck.mockImplementation( () => {
			committedObserversAtRegistration.push(
				getCommittedObservers().length
			);
			return () => {};
		} );

		render(
			<PaymentEvents>
				{ ( onPaymentSetup ) => (
					<PaymentProcessor
						activePaymentMethod="woocommerce_payments"
						api={ mockApi }
						paymentMethodId="card"
						emitResponse={ {} }
						eventRegistration={ { onPaymentSetup } }
						fingerprint=""
						shouldSavePayment={ false }
						upeMethods={ {
							card: { gatewayId: 'woocommerce_payments' },
						} }
					/>
				) }
			</PaymentEvents>
		);

		expect( committedObserversAtRegistration ).toEqual( [ 1 ] );
	} );

	it( 'takes its check back from the Place Order guard when it unmounts', () => {
		const removeObserver = jest.fn();
		const unregisterCheck = jest.fn();
		registerPlaceOrderCheck.mockReturnValue( unregisterCheck );
		const { unmount } = render(
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId="card"
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup: () => removeObserver } }
				fingerprint=""
				shouldSavePayment={ false }
				upeMethods={ { card: { gatewayId: 'woocommerce_payments' } } }
			/>
		);

		unmount();

		// The effect re-runs as the props settle, so count every registration.
		const registrations = registerPlaceOrderCheck.mock.calls.length;
		expect( registrations ).toBeGreaterThan( 0 );
		expect( unregisterCheck ).toHaveBeenCalledTimes( registrations );
		expect( removeObserver ).toHaveBeenCalledTimes( registrations );
	} );

	it( 'should render the test mode instructions while in test mode', () => {
		global.wcpay_upe_config.testMode = true;

		render(
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId="card"
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup: () => () => {} } }
				fingerprint=""
				shouldSavePayment={ false }
				testingInstructions="Testing instructions"
				upeMethods={ { card: 'woocommerce_payments' } }
			/>
		);

		expect(
			screen.queryByText( 'Testing instructions' )
		).toBeInTheDocument();
	} );

	it( 'should not render the test mode instructions while not in test mode', () => {
		global.wcpay_upe_config.testMode = false;

		render(
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId="card"
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup: () => () => {} } }
				fingerprint=""
				shouldSavePayment={ false }
				testingInstructions="Testing instructions"
				upeMethods={ { card: 'woocommerce_payments' } }
			/>
		);

		expect(
			screen.queryByText( 'Testing instructions' )
		).not.toBeInTheDocument();
	} );

	it( 'should return an error if the payment method could not be loaded', async () => {
		PaymentElement.mockImplementation( ( { onLoadError } ) => {
			useEffect( () => {
				onLoadError();
			}, [ onLoadError ] );

			return null;
		} );
		let onPaymentSetupCallback;
		render(
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId="card"
				emitResponse={ {} }
				eventRegistration={ {
					onPaymentSetup: ( callback ) => {
						onPaymentSetupCallback = callback;
						return () => {};
					},
				} }
				fingerprint=""
				shouldSavePayment={ false }
				upeMethods={ { card: { gatewayId: 'woocommerce_payments' } } }
				onLoadError={ jest.fn() }
			/>
		);

		expect( await onPaymentSetupCallback() ).toEqual( {
			type: 'error',
			message:
				'Invalid or missing payment details. Please ensure the provided payment method is correctly entered.',
		} );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	it( 'should return an error when the error message is passed as a prop', async () => {
		let onPaymentSetupCallback;

		act( () => {
			render(
				<PaymentProcessor
					activePaymentMethod="woocommerce_payments"
					api={ mockApi }
					paymentMethodId="card"
					emitResponse={ {} }
					errorMessage="Some generic error"
					eventRegistration={ {
						onPaymentSetup: ( callback ) => {
							onPaymentSetupCallback = callback;
							return () => {};
						},
					} }
					fingerprint=""
					shouldSavePayment={ false }
					upeMethods={ {
						card: { gatewayId: 'woocommerce_payments' },
					} }
				/>
			);
		} );

		expect( await onPaymentSetupCallback() ).toEqual( {
			type: 'error',
			message: 'Some generic error',
		} );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	const renderProcessorForSetup = () => {
		let onPaymentSetupCallback;

		act( () => {
			render(
				<PaymentProcessor
					activePaymentMethod="woocommerce_payments"
					api={ mockApi }
					paymentMethodId="card"
					emitResponse={ {} }
					eventRegistration={ {
						// Return a no-op unsubscribe: the component runs it on
						// re-render, and returning the callback would run setup early.
						onPaymentSetup: ( callback ) => {
							onPaymentSetupCallback = callback;
							return () => {};
						},
					} }
					fingerprint=""
					shouldSavePayment={ false }
					upeMethods={ {
						card: { gatewayId: 'woocommerce_payments' },
					} }
				/>
			);
		} );

		return () => onPaymentSetupCallback();
	};

	it( 'should return an error without a message when the card fields fail validation', async () => {
		validateElements.mockRejectedValueOnce(
			Object.assign( new Error( 'Your card number is incomplete.' ), {
				type: 'validation_error',
			} )
		);
		const runPaymentSetup = renderProcessorForSetup();

		const result = await runPaymentSetup();

		expect( result ).toEqual( { type: 'error' } );
		expect( result ).not.toHaveProperty( 'message' );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	it( 'should scroll the payment fields into view, only if needed, when the card fields fail validation', async () => {
		const scrollIntoView = jest.fn();
		const originalScrollIntoView = Object.getOwnPropertyDescriptor(
			Element.prototype,
			'scrollIntoView'
		);
		Element.prototype.scrollIntoView = scrollIntoView;
		try {
			validateElements.mockRejectedValueOnce(
				Object.assign( new Error( 'Your card number is incomplete.' ), {
					type: 'validation_error',
				} )
			);
			const runPaymentSetup = renderProcessorForSetup();

			await runPaymentSetup();
		} finally {
			if ( originalScrollIntoView ) {
				Object.defineProperty(
					Element.prototype,
					'scrollIntoView',
					originalScrollIntoView
				);
			} else {
				delete Element.prototype.scrollIntoView;
			}
		}

		expect( scrollIntoView ).toHaveBeenCalledWith( {
			behavior: 'smooth',
			block: 'nearest',
		} );
	} );

	it( 'should keep the message for other errors from validating the payment fields', async () => {
		validateElements.mockRejectedValueOnce(
			Object.assign( new Error( 'Something went wrong.' ), {
				type: 'invalid_request_error',
			} )
		);
		const runPaymentSetup = renderProcessorForSetup();

		expect( await runPaymentSetup() ).toEqual( {
			type: 'error',
			message: 'Something went wrong.',
		} );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	it( 'should return success with the error data when createPaymentMethod fails', async () => {
		let onPaymentSetupCallback;
		mockCreatePaymentMethod = jest.fn().mockResolvedValue( {
			error: {
				code: 'code',
				decline_code: 'decline_code',
				message: 'Error creating payment method',
				type: 'card_error',
			},
		} );

		act( () => {
			render(
				<PaymentProcessor
					activePaymentMethod="woocommerce_payments"
					api={ mockApi }
					paymentMethodId="card"
					emitResponse={ {} }
					eventRegistration={ {
						onPaymentSetup: ( callback ) => {
							onPaymentSetupCallback = callback;
							return () => {};
						},
					} }
					fingerprint=""
					shouldSavePayment={ false }
					upeMethods={ {
						card: { gatewayId: 'woocommerce_payments' },
					} }
				/>
			);
		} );

		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
		expect( await onPaymentSetupCallback() ).toEqual( {
			type: 'success',
			meta: {
				paymentMethodData: {
					payment_method: 'woocommerce_payments',
					'wcpay-payment-method':
						'woocommerce_payments_payment_method_error',
					'wcpay-payment-method-error-code': 'code',
					'wcpay-payment-method-error-decline-code': 'decline_code',
					'wcpay-payment-method-error-message':
						'Error creating payment method',
					'wcpay-payment-method-error-type': 'card_error',
					'wcpay-fraud-prevention-token': '',
					'wcpay-fingerprint': '',
				},
			},
		} );
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
	} );

	it( 'should trim whitespace from postal code', async () => {
		useCustomerData.mockReturnValue( {
			first_name: 'John',
			last_name: 'Doe',
			email: 'john@example.com',
			phone: '555-1234',
			city: 'Nottingham',
			country: 'GB',
			address_1: '1 High St',
			address_2: '',
			postcode: ' NG8 4GP ',
			state: '',
		} );

		let onPaymentSetupCallback;
		mockCreatePaymentMethod = jest.fn().mockResolvedValue( {
			paymentMethod: { id: 'paymentMethodId' },
		} );

		act( () => {
			render(
				<PaymentProcessor
					activePaymentMethod="woocommerce_payments"
					api={ mockApi }
					paymentMethodId="card"
					emitResponse={ {} }
					eventRegistration={ {
						onPaymentSetup: ( callback ) => {
							onPaymentSetupCallback = callback;
							return () => {};
						},
					} }
					fingerprint=""
					shouldSavePayment={ false }
					upeMethods={ {
						card: { gatewayId: 'woocommerce_payments' },
					} }
				/>
			);
		} );

		await onPaymentSetupCallback();

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith(
			expect.objectContaining( {
				params: expect.objectContaining( {
					billing_details: expect.objectContaining( {
						address: expect.objectContaining( {
							postal_code: 'NG8 4GP',
						} ),
					} ),
				} ),
			} )
		);
	} );

	describe( 'when the Payment Element is not ready yet', () => {
		let triggerReady;
		let onPaymentSetupCallback;

		beforeEach( () => {
			PaymentElement.mockImplementation( ( { onReady } ) => {
				triggerReady = onReady;
				return null;
			} );
			mockCreatePaymentMethod = jest.fn().mockResolvedValue( {
				paymentMethod: { id: 'paymentMethodId' },
			} );

			render(
				<PaymentProcessor
					activePaymentMethod="woocommerce_payments"
					api={ mockApi }
					paymentMethodId="alipay"
					emitResponse={ {} }
					eventRegistration={ {
						onPaymentSetup: ( callback ) => {
							onPaymentSetupCallback = callback;
							return () => {};
						},
					} }
					fingerprint=""
					shouldSavePayment={ false }
					upeMethods={ {
						alipay: { gatewayId: 'woocommerce_payments' },
					} }
				/>
			);
		} );

		afterEach( () => {
			jest.useRealTimers();
		} );

		it( 'waits for it before creating the payment method', async () => {
			const result = onPaymentSetupCallback();
			await act( async () => {} );

			expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();

			act( () => triggerReady() );

			expect( await result ).toEqual(
				expect.objectContaining( { type: 'success' } )
			);
			expect( mockCreatePaymentMethod ).toHaveBeenCalled();
		} );

		it( 'returns an error if it does not get ready in time', async () => {
			jest.useFakeTimers();

			const result = onPaymentSetupCallback();
			jest.advanceTimersByTime( 10000 );

			expect( await result ).toEqual( {
				type: 'error',
				message:
					'The payment details are still loading. Please try again in a moment.',
			} );
			expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
		} );
	} );

	it( 'should return success when there are no failures', async () => {
		let onPaymentSetupCallback;
		mockCreatePaymentMethod = jest.fn().mockResolvedValue( {
			paymentMethod: {
				id: 'paymentMethodId',
			},
		} );

		act( () => {
			render(
				<PaymentProcessor
					activePaymentMethod="woocommerce_payments"
					api={ mockApi }
					paymentMethodId="card"
					emitResponse={ {} }
					eventRegistration={ {
						onPaymentSetup: ( callback ) => {
							onPaymentSetupCallback = callback;
							return () => {};
						},
					} }
					fingerprint=""
					shouldSavePayment={ false }
					upeMethods={ {
						card: { gatewayId: 'woocommerce_payments' },
					} }
				/>
			);
		} );

		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
		expect( await onPaymentSetupCallback() ).toEqual( {
			type: 'success',
			meta: {
				paymentMethodData: {
					payment_method: 'woocommerce_payments',
					'wcpay-payment-method': 'paymentMethodId',
					'wcpay-fraud-prevention-token': '',
					'wcpay-fingerprint': '',
				},
			},
		} );
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
	} );

	describe( 'Link email', () => {
		const buildProcessor = ( paymentMethodId = 'card' ) => (
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId={ paymentMethodId }
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup: () => () => {} } }
				fingerprint=""
				shouldSavePayment={ false }
				upeMethods={ {
					[ paymentMethodId ]: { gatewayId: 'woocommerce_payments' },
				} }
			/>
		);

		beforeEach( () => {
			jest.useFakeTimers();
			global.wcpay_upe_config.paymentMethodsConfig = {
				card: { isReusable: true },
				link: {},
				bancontact: {},
			};
		} );

		afterEach( () => {
			jest.useRealTimers();
		} );

		it( 'passes the checkout email to the card Payment Element on the first render', () => {
			useCustomerData.mockReturnValue( {
				email: 'shopper@example.com',
			} );

			render( buildProcessor() );

			expect( getPaymentElementOptions().defaultValues ).toStrictEqual( {
				billingDetails: { email: 'shopper@example.com' },
			} );
		} );

		it( 'updates the card Payment Element email only after the shopper stops typing', () => {
			useCustomerData.mockReturnValue( { email: 'first@example.com' } );
			const { rerender } = render( buildProcessor() );

			useCustomerData.mockReturnValue( { email: 'shopper@example.com' } );
			rerender( buildProcessor() );

			act( () => {
				jest.advanceTimersByTime( 100 );
			} );
			expect( getPaymentElementOptions().defaultValues ).toStrictEqual( {
				billingDetails: { email: 'first@example.com' },
			} );

			act( () => {
				jest.advanceTimersByTime( 900 );
			} );
			expect( getPaymentElementOptions().defaultValues ).toStrictEqual( {
				billingDetails: { email: 'shopper@example.com' },
			} );
		} );

		it( 'omits the email from Payment Element options for non-card methods', () => {
			useCustomerData.mockReturnValue( {
				email: 'shopper@example.com',
			} );

			render( buildProcessor( 'bancontact' ) );

			act( () => {
				jest.advanceTimersByTime( 1000 );
			} );

			expect( getPaymentElementOptions() ).not.toHaveProperty(
				'defaultValues'
			);
		} );
	} );
} );
