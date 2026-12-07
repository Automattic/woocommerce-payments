/* eslint-disable testing-library/no-unnecessary-act */
/**
 * External dependencies
 */
import { render, screen, act } from '@testing-library/react';
import { useEffect } from 'react';
/**
 * Internal dependencies
 */
import PaymentProcessor from '../payment-processor';
import { PaymentElement } from '@stripe/react-stripe-js';
import { PAYMENT_METHOD_ERROR } from 'wcpay/checkout/constants';
import { validateElements } from 'wcpay/checkout/utils/validate-elements';

jest.mock( 'wcpay/checkout/utils/validate-elements', () => ( {
	validateElements: jest.fn().mockResolvedValue(),
} ) );
jest.mock( '../utils', () => ( {
	useCustomerData: jest.fn().mockReturnValue( {} ),
	getStripeElementOptions: jest.fn().mockReturnValue( {} ),
} ) );
jest.mock( '../hooks', () => ( {
	usePaymentCompleteHandler: () => null,
	usePaymentFailHandler: () => null,
} ) );
jest.mock( '@woocommerce/blocks-registry', () => ( {
	getPaymentMethods: () => ( {
		woocommerce_payments: { supports: { showSaveOption: false } },
	} ),
} ) );
jest.mock( '@stripe/react-stripe-js', () => ( {
	PaymentElement: jest.fn(),
	useElements: jest.fn(),
	useStripe: jest.fn(),
} ) );

describe( 'PaymentProcessor', () => {
	let mockApi;
	let mockCreatePaymentMethod;
	beforeEach( () => {
		global.wcpay_upe_config = { paymentMethodsConfig: {} };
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

	it( 'should render the test mode instructions while in test mode', () => {
		global.wcpay_upe_config.testMode = true;

		render(
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId="card"
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup: () => undefined } }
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
				eventRegistration={ { onPaymentSetup: () => undefined } }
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
					onPaymentSetup: ( callback ) =>
						( onPaymentSetupCallback = callback ),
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
						onPaymentSetup: ( callback ) =>
							( onPaymentSetupCallback = callback ),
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
		Element.prototype.scrollIntoView = scrollIntoView;
		validateElements.mockRejectedValueOnce(
			Object.assign( new Error( 'Your card number is incomplete.' ), {
				type: 'validation_error',
			} )
		);
		const runPaymentSetup = renderProcessorForSetup();

		await runPaymentSetup();
		delete Element.prototype.scrollIntoView;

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
						onPaymentSetup: ( callback ) =>
							( onPaymentSetupCallback = callback ),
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
					'wcpay-payment-method': PAYMENT_METHOD_ERROR,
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
		const { useCustomerData } = require( '../utils' );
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
						onPaymentSetup: ( callback ) =>
							( onPaymentSetupCallback = callback ),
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
						onPaymentSetup: ( callback ) =>
							( onPaymentSetupCallback = callback ),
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
						onPaymentSetup: ( callback ) =>
							( onPaymentSetupCallback = callback ),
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
		const { useCustomerData, getStripeElementOptions } =
			jest.requireMock( '../utils' );

		const buildProcessor = ( paymentMethodId = 'card' ) => (
			<PaymentProcessor
				activePaymentMethod="woocommerce_payments"
				api={ mockApi }
				paymentMethodId={ paymentMethodId }
				emitResponse={ {} }
				eventRegistration={ { onPaymentSetup: () => undefined } }
				fingerprint=""
				shouldSavePayment={ false }
				upeMethods={ {
					[ paymentMethodId ]: { gatewayId: 'woocommerce_payments' },
				} }
			/>
		);

		const getLastLinkEmail = () =>
			getStripeElementOptions.mock.calls.at( -1 )[ 2 ];

		beforeEach( () => {
			jest.useFakeTimers();
			getStripeElementOptions.mockClear();
		} );

		afterEach( () => {
			jest.useRealTimers();
			useCustomerData.mockReturnValue( {} );
		} );

		describe( 'with an IntersectionObserver', () => {
			let observers;
			const originalIO = window.IntersectionObserver;

			const lastObserver = () => observers[ observers.length - 1 ];
			const setVisible = ( isVisible ) =>
				act( () => lastObserver().trigger( isVisible ) );

			const typeEmail = ( rerender, email ) => {
				useCustomerData.mockReturnValue( { email } );
				rerender( buildProcessor() );
			};

			beforeEach( () => {
				observers = [];
				window.IntersectionObserver = jest.fn( ( callback ) => {
					const observer = {
						observe: jest.fn(),
						disconnect: jest.fn(),
						trigger: ( isVisible ) =>
							callback( [
								{
									isIntersecting: isVisible,
									intersectionRatio: isVisible ? 1 : 0,
								},
							] ),
					};
					observers.push( observer );
					return observer;
				} );
			} );

			afterEach( () => {
				window.IntersectionObserver = originalIO;
			} );

			it( 'should withhold the initial email until the element is visible', () => {
				useCustomerData.mockReturnValue( {
					email: 'shopper@example.com',
				} );

				render( buildProcessor() );

				expect( getLastLinkEmail() ).toBeUndefined();

				setVisible( false );
				expect( getLastLinkEmail() ).toBeUndefined();

				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
			} );

			it( 'should pass the email when the element is already visible at mount', () => {
				window.IntersectionObserver = jest.fn( ( callback ) => ( {
					observe: jest.fn( () =>
						callback( [
							{ isIntersecting: true, intersectionRatio: 1 },
						] )
					),
					disconnect: jest.fn(),
				} ) );
				useCustomerData.mockReturnValue( {
					email: 'shopper@example.com',
				} );

				render( buildProcessor() );

				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
			} );

			it( 'should supply the email entered while offscreen on intersection', () => {
				const { rerender } = render( buildProcessor() );

				typeEmail( rerender, 'shopper@example.com' );
				act( () => {
					jest.advanceTimersByTime( 1000 );
				} );
				expect( getLastLinkEmail() ).toBeUndefined();

				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
			} );

			it( 'should debounce edits made while the element is visible', () => {
				useCustomerData.mockReturnValue( {
					email: 'shopper@example.com',
				} );
				const { rerender } = render( buildProcessor() );
				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );

				typeEmail( rerender, 'other@example.com' );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );

				act( () => {
					jest.advanceTimersByTime( 1000 );
				} );
				expect( getLastLinkEmail() ).toBe( 'other@example.com' );
			} );

			it( 'should debounce a valid email typed after an invalid one at intersection', () => {
				useCustomerData.mockReturnValue( { email: 'invalid' } );
				const { rerender } = render( buildProcessor() );
				setVisible( true );
				expect( getLastLinkEmail() ).toBeUndefined();

				typeEmail( rerender, 'shopper@example.com' );
				expect( getLastLinkEmail() ).toBeUndefined();

				act( () => {
					jest.advanceTimersByTime( 1000 );
				} );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
			} );

			it( 'should drop a pending update and withhold edits once the element leaves the view', () => {
				useCustomerData.mockReturnValue( {
					email: 'first@example.com',
				} );
				const { rerender } = render( buildProcessor() );
				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'first@example.com' );

				typeEmail( rerender, 'second@example.com' );
				setVisible( false );
				act( () => {
					jest.advanceTimersByTime( 1000 );
				} );
				expect( getLastLinkEmail() ).toBe( 'first@example.com' );

				typeEmail( rerender, 'third@example.com' );
				act( () => {
					jest.advanceTimersByTime( 1000 );
				} );
				expect( getLastLinkEmail() ).toBe( 'first@example.com' );

				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'third@example.com' );
			} );

			it( 'should withhold an email typed after scrolling back up from the element', () => {
				const { rerender } = render( buildProcessor() );
				setVisible( true );
				setVisible( false );

				typeEmail( rerender, 'shopper@example.com' );
				act( () => {
					jest.advanceTimersByTime( 1000 );
				} );
				expect( getLastLinkEmail() ).toBeUndefined();

				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
			} );

			it( 'should disconnect on unmount and start hidden when mounted again', () => {
				useCustomerData.mockReturnValue( {
					email: 'shopper@example.com',
				} );
				const { unmount } = render( buildProcessor() );
				setVisible( true );
				unmount();
				expect( observers[ 0 ].disconnect ).toHaveBeenCalled();

				getStripeElementOptions.mockClear();
				render( buildProcessor() );
				expect( observers ).toHaveLength( 2 );
				expect( getLastLinkEmail() ).toBeUndefined();

				setVisible( true );
				expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
			} );

			it( 'should not observe for non-card payment methods', () => {
				render( buildProcessor( 'bancontact' ) );
				expect( observers ).toHaveLength( 0 );
			} );
		} );

		it( 'should pass the email when IntersectionObserver is unavailable', () => {
			useCustomerData.mockReturnValue( {
				email: 'shopper@example.com',
			} );

			render( buildProcessor() );

			expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
		} );

		it( 'should pass a new email only once the shopper stops typing', () => {
			useCustomerData.mockReturnValue( {} );
			const { rerender } = render( buildProcessor() );

			useCustomerData.mockReturnValue( {
				email: 'shopper@example.com',
			} );
			rerender( buildProcessor() );

			expect( getLastLinkEmail() ).toBeUndefined();

			act( () => {
				jest.advanceTimersByTime( 1000 );
			} );

			expect( getLastLinkEmail() ).toBe( 'shopper@example.com' );
		} );

		it( 'should not pass the email for non-card payment methods', () => {
			useCustomerData.mockReturnValue( {
				email: 'shopper@example.com',
			} );

			render( buildProcessor( 'bancontact' ) );

			act( () => {
				jest.advanceTimersByTime( 1000 );
			} );

			expect( getLastLinkEmail() ).toBeUndefined();
		} );
	} );
} );
