/**
 * Internal dependencies
 */
import { waitFor } from '@testing-library/react';
import $ from 'jquery';
import { getAppearance } from '../../upe-styles';
import { getUPEConfig } from 'wcpay/utils/checkout';
import { getFingerprint } from 'wcpay/checkout/utils/fingerprint';
import showErrorCheckout from 'wcpay/checkout/utils/show-error-checkout';
import {
	getSelectedUPEGatewayPaymentMethod,
	getUpeSettings,
	isUsingSavedPaymentMethod,
} from '../upe-utils';

jest.mock( '../../upe-styles' );
jest.mock( 'wcpay/utils/appearance-cache' );

jest.mock( '../upe-utils', () => ( {
	...jest.requireActual( '../upe-utils' ),
	getSelectedUPEGatewayPaymentMethod: jest.fn(),
	getUpeSettings: jest.fn(),
	isUsingSavedPaymentMethod: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/upe', () => ( {
	...jest.createMockFromModule( 'wcpay/checkout/utils/upe' ),
	getTerms: jest.requireActual( 'wcpay/checkout/utils/upe' ).getTerms,
} ) );

const { getLinkEmail, isLinkEnabled } = jest.requireMock(
	'wcpay/checkout/utils/upe'
);

jest.mock( 'wcpay/utils/checkout', () => ( {
	getUPEConfig: jest.fn(),
	getConfig: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/fingerprint', () => ( {
	...jest.requireActual( 'wcpay/checkout/utils/fingerprint' ),
	getFingerprint: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/show-error-checkout', () => jest.fn() );

const mockUpdateFunction = jest.fn( () => Promise.resolve() );

const mockMountFunction = jest.fn();

const mockCreateFunction = jest.fn( () => ( {
	mount: mockMountFunction,
	update: mockUpdateFunction,
	on: jest.fn(),
} ) );

const mockSubmit = jest.fn().mockResolvedValue( {} );

const mockElements = jest.fn( () => ( {
	create: mockCreateFunction,
	submit: mockSubmit,
} ) );

// Stripe fires `ready` once the fields of a mounted element have loaded.
const firePaymentElementReady = () =>
	mockCreateFunction.mock.results
		.at( -1 )
		.value.on.mock.calls.filter( ( [ event ] ) => event === 'ready' )
		.forEach( ( [ , handler ] ) => handler() );

const mockCreatePaymentMethod = jest.fn();
const CARD_PAYMENT_METHOD = { id: 'pm_test_card' };
const FINGERPRINT = { visitorId: 'fingerprint' };
const FRAUD_TOKEN = 'checkout-fraud-token';
const PAYMENT_METHODS = {
	card: { label: 'Card', forceNetworkSavedCards: true, isReusable: true },
	giropay: { label: 'Giropay', forceNetworkSavedCards: false },
	ideal: { label: 'iDEAL | Wero', forceNetworkSavedCards: false },
	sepa: { label: 'SEPA', forceNetworkSavedCards: false },
};
let createAndConfirmSetupIntent;
let mountStripePaymentElement;
let processPayment;
let processPaymentIfNotUsingSavedMethod;
let renderTerms;
let updateLinkEmail;
let isMissingRequiredAddressFieldsForBNPL;
let fraudTokenDescriptor;

beforeEach( () => {
	getUPEConfig
		.mockReset()
		.mockImplementation(
			( key ) =>
				( { paymentMethodsConfig: PAYMENT_METHODS, currency: 'eur' } )[
					key
				]
		);
	getFingerprint.mockReset().mockResolvedValue( FINGERPRINT );
	mockCreatePaymentMethod.mockReset().mockResolvedValue( {
		paymentMethod: CARD_PAYMENT_METHOD,
	} );
	getUpeSettings.mockReset().mockReturnValue( {} );
	getSelectedUPEGatewayPaymentMethod.mockReset();
	isUsingSavedPaymentMethod.mockReset();
	isLinkEnabled.mockReset();
	getLinkEmail.mockReset();
	fraudTokenDescriptor = Object.getOwnPropertyDescriptor(
		window,
		'wcpayFraudPreventionToken'
	);

	// Fingerprint, Stripe Elements and checkout completion belong to one case.
	jest.isolateModules( () => {
		( {
			createAndConfirmSetupIntent,
			mountStripePaymentElement,
			processPayment,
			processPaymentIfNotUsingSavedMethod,
			renderTerms,
			updateLinkEmail,
			isMissingRequiredAddressFieldsForBNPL,
		} = jest.requireActual( '../payment-processing' ) );
	} );
} );

afterEach( () => {
	if ( fraudTokenDescriptor ) {
		Object.defineProperty(
			window,
			'wcpayFraudPreventionToken',
			fraudTokenDescriptor
		);
	} else {
		delete window.wcpayFraudPreventionToken;
	}
} );

describe( 'saved card submissions', () => {
	beforeEach( () => {
		getSelectedUPEGatewayPaymentMethod.mockReturnValue( 'card' );
		isUsingSavedPaymentMethod.mockReturnValue( true );
		window.wcpayFraudPreventionToken = 'first-token';
	} );

	afterEach( () => {
		$( 'form#checkout, form#order_review' ).remove();
	} );

	test.each( [ 'checkout', 'order_review' ] )(
		'adds the current fraud token once to the %s form',
		( formId ) => {
			const $form = $( `<form id="${ formId }"></form>` ).appendTo(
				document.body
			);

			expect(
				processPaymentIfNotUsingSavedMethod( apiMock, $form )
			).toBeUndefined();
			expect(
				$form.find( 'input[name="wcpay-fraud-prevention-token"]' )
			).toHaveLength( 1 );
			expect(
				$form.find( 'input[name="wcpay-fraud-prevention-token"]' ).val()
			).toBe( 'first-token' );

			window.wcpayFraudPreventionToken = 'second-token';
			processPaymentIfNotUsingSavedMethod( apiMock, $form );
			expect(
				$form.find( 'input[name="wcpay-fraud-prevention-token"]' )
			).toHaveLength( 1 );
			expect(
				$form.find( 'input[name="wcpay-fraud-prevention-token"]' ).val()
			).toBe( 'second-token' );
		}
	);
} );

const apiMock = {
	getStripeForUPE: jest.fn( () =>
		Promise.resolve( {
			elements: mockElements,
			createPaymentMethod: mockCreatePaymentMethod,
		} )
	),
	setupIntent: jest.fn().mockResolvedValue( {} ),
};

describe( 'Stripe Payment Element mounting', () => {
	let mockDomElement;
	let onCardFormInit;

	beforeEach( () => {
		// Real boxes are on the page, and a removed one is never mounted.
		mockDomElement = document.createElement( 'div' );
		document.body.appendChild( mockDomElement );
	} );

	afterEach( () => {
		mockDomElement.remove();
		if ( onCardFormInit ) {
			document.body.removeEventListener(
				'wc-credit-card-form-init',
				onCardFormInit
			);
			onCardFormInit = undefined;
		}
	} );

	[
		{ elementsLocation: 'shortcode_checkout' },
		{ elementsLocation: 'add_payment_method' },
		{ elementsLocation: 'other' },
	].forEach( ( { elementsLocation } ) => {
		describe( `when elementsLocation is ${ elementsLocation }`, () => {
			test( 'initializes the appearance by computing it from the DOM', async () => {
				onCardFormInit = jest.fn();
				document.body.addEventListener(
					'wc-credit-card-form-init',
					onCardFormInit
				);

				const appearanceMock = { backgroundColor: '#fff' };
				getAppearance.mockReturnValue( appearanceMock );

				mockDomElement.dataset.paymentMethodType = 'giropay';

				await mountStripePaymentElement(
					apiMock,
					mockDomElement,
					elementsLocation
				);

				expect( getAppearance ).toHaveBeenCalledWith(
					elementsLocation
				);
				expect( onCardFormInit ).toHaveBeenCalledTimes( 1 );
			} );
		} );
	} );

	test( 'mounts the element before the fingerprint is collected', async () => {
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction.mock.lastCall[ 0 ] ).toBe( mockDomElement );
		expect( getFingerprint ).not.toHaveBeenCalled();
	} );

	test( 'collects the fingerprint once the fields are ready and the page has loaded', async () => {
		const readyState = jest
			.spyOn( document, 'readyState', 'get' )
			.mockReturnValue( 'interactive' );
		mockDomElement.dataset.paymentMethodType = 'card';

		try {
			await mountStripePaymentElement( apiMock, mockDomElement );
			firePaymentElementReady();

			expect( getFingerprint ).not.toHaveBeenCalled();

			window.dispatchEvent( new Event( 'load' ) );

			expect( getFingerprint ).toHaveBeenCalledTimes( 1 );
		} finally {
			readyState.mockRestore();
		}
	} );

	test( 'lets updated_checkout listeners registered later run before the card form starts', async () => {
		const order = [];
		onCardFormInit = () => order.push( 'card form init' );
		document.body.addEventListener(
			'wc-credit-card-form-init',
			onCardFormInit
		);
		getAppearance.mockImplementation( () => {
			order.push( 'appearance' );
			return {};
		} );
		mockDomElement.dataset.paymentMethodType = 'card';
		let mounting;
		$( document.body ).on( 'updated_checkout.test', () => {
			mounting = mountStripePaymentElement( apiMock, mockDomElement );
		} );
		$( document.body ).on( 'updated_checkout.test', () =>
			order.push( 'later listener' )
		);

		try {
			$( document.body ).trigger( 'updated_checkout' );
			await mounting;
		} finally {
			$( document.body ).off( 'updated_checkout.test' );
		}

		expect( order ).toEqual( [
			'later listener',
			'card form init',
			'appearance',
		] );
	} );

	test( 'upeElement is created and mounted when fingerprint is available', async () => {
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		expect( apiMock.getStripeForUPE ).toHaveBeenCalled();
		expect( mockElements ).toHaveBeenCalled();
		expect( mockCreateFunction ).toHaveBeenCalled();
		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction.mock.lastCall[ 0 ] ).toBe( mockDomElement );
	} );

	test( 'Terms are rendered for an already mounted element which should be saved', async () => {
		const checkbox = document.createElement( 'input' );
		checkbox.type = 'checkbox';
		checkbox.checked = true;
		mockDomElement.dataset.paymentMethodType = 'card';
		await mountStripePaymentElement( apiMock, mockDomElement );

		getSelectedUPEGatewayPaymentMethod.mockReturnValue( 'card' );
		await renderTerms( { target: checkbox } );

		expect( mockUpdateFunction ).toHaveBeenCalledWith( {
			terms: { card: 'always' },
		} );
	} );

	test( 'Terms are not rendered when no selected payment method is found', async () => {
		mockDomElement.dataset.paymentMethodType = 'card';
		await mountStripePaymentElement( apiMock, mockDomElement );

		const event = {
			target: {
				checked: true,
			},
		};
		getSelectedUPEGatewayPaymentMethod.mockReturnValue( null );
		await renderTerms( event );
		expect( mockUpdateFunction ).not.toHaveBeenCalled();
	} );

	test( 'existing upeElement is not created again but instead mounted immediately when fingerprint is available', async () => {
		mockDomElement.dataset.paymentMethodType = 'sepa';
		const replacementElement = document.createElement( 'div' );
		replacementElement.dataset.paymentMethodType = 'sepa';

		await mountStripePaymentElement( apiMock, mockDomElement );
		mockDomElement.replaceWith( replacementElement );
		try {
			await mountStripePaymentElement( apiMock, replacementElement );
		} finally {
			replacementElement.remove();
		}

		expect( apiMock.getStripeForUPE ).toHaveBeenCalled();
		expect( mockElements ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledTimes( 2 );
		expect( mockMountFunction.mock.calls[ 0 ][ 0 ] ).toBe( mockDomElement );
		expect( mockMountFunction.mock.calls[ 1 ][ 0 ] ).toBe(
			replacementElement
		);
	} );

	test( 'Link wallet is disabled on add_payment_method page even when Link is enabled', async () => {
		isLinkEnabled.mockReturnValue( true );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement(
			apiMock,
			mockDomElement,
			'add_payment_method'
		);

		expect( mockCreateFunction ).toHaveBeenCalledWith(
			'payment',
			expect.objectContaining( {
				wallets: expect.objectContaining( { link: 'never' } ),
			} )
		);
	} );

	test( 'Link wallet is enabled on shortcode_checkout page when Link is enabled', async () => {
		isLinkEnabled.mockReturnValue( true );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement(
			apiMock,
			mockDomElement,
			'shortcode_checkout'
		);

		expect( mockCreateFunction ).toHaveBeenCalledWith(
			'payment',
			expect.objectContaining( {
				wallets: expect.objectContaining( { link: 'auto' } ),
			} )
		);
	} );

	describe( 'with a cart total over the payment amount limit', () => {
		const cartTotalOverLimit = 180000000;

		beforeEach( () => {
			mockDomElement.dataset.paymentMethodType = 'card';
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'paymentMethodsConfig' ) {
					return {
						card: {
							label: 'Card',
							forceNetworkSavedCards: true,
						},
					};
				}

				if ( argument === 'currency' ) {
					return 'usd';
				}

				if ( argument === 'cartTotal' ) {
					return cartTotalOverLimit;
				}
			} );
		} );

		test( 'creates the elements in setup mode with a zero amount on the add_payment_method page', async () => {
			await mountStripePaymentElement(
				apiMock,
				mockDomElement,
				'add_payment_method'
			);

			expect( mockElements ).toHaveBeenCalledWith(
				expect.objectContaining( { mode: 'setup', amount: 0 } )
			);
		} );

		test( 'creates the elements in payment mode with the cart total on the shortcode_checkout page', async () => {
			await mountStripePaymentElement(
				apiMock,
				mockDomElement,
				'shortcode_checkout'
			);

			expect( mockElements ).toHaveBeenCalledWith(
				expect.objectContaining( {
					mode: 'payment',
					amount: 180000000,
				} )
			);
		} );
	} );

	describe( 'updateLinkEmail', () => {
		beforeEach( () => {
			isLinkEnabled.mockReturnValue( true );
			getLinkEmail.mockImplementation( ( email ) =>
				email.includes( '@' ) ? email : undefined
			);
			getUpeSettings.mockImplementation( () => ( {
				defaultValues: {
					billingDetails: {
						email: document.getElementById( 'billing_email' )
							?.value,
					},
				},
			} ) );
		} );

		afterEach( () => {
			document.getElementById( 'billing_email' )?.remove();
		} );

		const mountCard = () => {
			mockDomElement.dataset.paymentMethodType = 'card';
			return mountStripePaymentElement(
				apiMock,
				mockDomElement,
				'shortcode_checkout'
			);
		};

		const setCheckoutEmail = ( email ) => {
			let input = document.getElementById( 'billing_email' );
			if ( ! input ) {
				input = document.createElement( 'input' );
				input.id = 'billing_email';
				document.body.appendChild( input );
			}
			input.value = email;
			return email;
		};

		test( 'passes the checkout email to the card element', async () => {
			await mountCard();
			await updateLinkEmail( setCheckoutEmail( 'first@example.com' ) );

			expect( mockUpdateFunction ).toHaveBeenCalledTimes( 1 );
			expect( mockUpdateFunction ).toHaveBeenCalledWith( {
				defaultValues: {
					billingDetails: { email: 'first@example.com' },
				},
			} );
		} );

		test( 'does not update the element twice for the same email', async () => {
			await mountCard();
			await updateLinkEmail( setCheckoutEmail( 'second@example.com' ) );
			await updateLinkEmail( setCheckoutEmail( 'second@example.com' ) );

			expect( mockUpdateFunction ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'does not update the element for the email it was created with', async () => {
			setCheckoutEmail( 'prefilled@example.com' );
			await mountCard();

			await updateLinkEmail( 'prefilled@example.com' );

			expect( mockUpdateFunction ).not.toHaveBeenCalled();
		} );

		test( 'does not update the element when Link is disabled', async () => {
			await mountCard();
			isLinkEnabled.mockReturnValue( false );

			await updateLinkEmail( setCheckoutEmail( 'third@example.com' ) );

			expect( mockUpdateFunction ).not.toHaveBeenCalled();
		} );

		test( 'does not update the element for an invalid email', async () => {
			await mountCard();
			await updateLinkEmail( setCheckoutEmail( 'shopper' ) );

			expect( mockUpdateFunction ).not.toHaveBeenCalled();
		} );
	} );
} );

describe( 'Payment processing', () => {
	const DECLINE = {
		code: 'card_declined',
		decline_code: 'insufficient_funds',
		message: 'Your card was declined.',
		type: 'card_error',
	};
	let $form;
	let submit;
	const billingFields = {
		first_name: 'John',
		last_name: 'Doe',
		email: 'john.doe@example.com',
		phone: '555-1234',
		city: 'New York',
		country: 'US',
		address_1: '123 Main St',
		address_2: '',
		postcode: '10001',
		state: 'NY',
	};

	beforeEach( () => {
		window.wcpayFraudPreventionToken = FRAUD_TOKEN;
	} );

	afterEach( () => {
		$form?.remove();
		$form = undefined;
	} );

	const mountCard = () => {
		const element = document.createElement( 'div' );
		element.dataset.paymentMethodType = 'card';
		return mountStripePaymentElement( apiMock, element );
	};

	const setupForm = ( name = 'checkout' ) => {
		$form = $( '<form>' )
			.attr( { name, id: name } )
			.appendTo( document.body );
		// WooCommerce supplies BlockUI. Keep jQuery form actions and submission real.
		$form.block = jest.fn();
		$form.unblock = jest.fn();
		submit = jest.fn( ( event ) => {
			event.preventDefault();
			return Object.fromEntries( new FormData( event.currentTarget ) );
		} );
		$form.on( 'submit', submit );
	};

	const setupBillingDetails = ( omitted = [] ) => {
		for ( const [ field, value ] of Object.entries( billingFields ) ) {
			if ( ! omitted.includes( field ) ) {
				$( '<input>' )
					.attr( 'id', 'billing_' + field )
					.val( value )
					.appendTo( $form );
			}
		}
	};

	const expectSubmission = async () => {
		await waitFor( () => expect( submit ).toHaveBeenCalledTimes( 1 ) );
		expect( showErrorCheckout ).not.toHaveBeenCalled();
	};

	describe( 'fingerprint', () => {
		test( 'waits for a fingerprint that is still being collected and sends it', async () => {
			let resolveFingerprint;
			getFingerprint.mockReturnValue(
				new Promise( ( resolve ) => {
					resolveFingerprint = resolve;
				} )
			);
			setupForm();
			setupBillingDetails();
			await mountCard();
			firePaymentElementReady();

			processPayment( apiMock, $form, 'card' );
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
			expect( submit ).not.toHaveBeenCalled();

			resolveFingerprint( { visitorId: 'late-fingerprint' } );
			await expectSubmission();

			expect( getFingerprint ).toHaveBeenCalledTimes( 1 );
			expect( submit.mock.results[ 0 ].value ).toMatchObject( {
				'wcpay-fingerprint': 'late-fingerprint',
			} );
		} );

		test( 'collects it again on submit after a failed background run', async () => {
			getFingerprint.mockRejectedValueOnce(
				new Error( 'No fingerprint' )
			);
			setupForm();
			setupBillingDetails();
			await mountCard();
			firePaymentElementReady();
			await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );

			processPayment( apiMock, $form, 'card' );
			await expectSubmission();

			expect( getFingerprint ).toHaveBeenCalledTimes( 2 );
			expect( submit.mock.results[ 0 ].value ).toMatchObject( {
				'wcpay-fingerprint': 'fingerprint',
			} );
		} );

		test( 'shows the error and sends nothing when it cannot be collected', async () => {
			getFingerprint.mockRejectedValue( new Error( 'No fingerprint' ) );
			setupForm();
			setupBillingDetails();
			await mountCard();

			processPayment( apiMock, $form, 'card' );

			await waitFor( () =>
				expect( showErrorCheckout ).toHaveBeenCalledWith(
					'No fingerprint'
				)
			);
			expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
			expect( submit ).not.toHaveBeenCalled();
		} );
	} );

	test( 'omits the billing name when both name fields are removed', async () => {
		setupForm();
		setupBillingDetails( [ 'first_name', 'last_name' ] );
		await mountCard();

		processPayment( apiMock, $form, 'card' );
		await expectSubmission();

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {
				billing_details: expect.objectContaining( {
					name: undefined,
					email: 'john.doe@example.com',
					phone: '555-1234',
					address: expect.any( Object ),
				} ),
			},
		} );
	} );

	test( 'uses the surname when the first name field is removed', async () => {
		setupForm();
		setupBillingDetails( [ 'first_name' ] );
		await mountCard();

		processPayment( apiMock, $form, 'card' );
		await expectSubmission();

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {
				billing_details: expect.objectContaining( {
					name: 'Doe',
					email: 'john.doe@example.com',
					phone: '555-1234',
					address: expect.any( Object ),
				} ),
			},
		} );
	} );

	test( 'submits checkout without a billing phone when the field is removed', async () => {
		setupForm();
		setupBillingDetails( [ 'phone' ] );
		await mountCard();

		processPayment( apiMock, $form, 'card' );
		await expectSubmission();

		const [ request ] = mockCreatePaymentMethod.mock.lastCall;
		expect( request.params.billing_details.phone ).toBeUndefined();
	} );

	test( 'omits checkout billing details when adding a payment method', async () => {
		setupForm( 'add_payment_method' );
		setupBillingDetails();
		await mountCard();

		processPayment( apiMock, $form, 'card' );
		await expectSubmission();

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {},
		} );
	} );

	test( 'submits the checkout form with the new payment method and fingerprint', async () => {
		setupForm();
		setupBillingDetails();
		await mountCard();

		expect( processPayment( apiMock, $form, 'card' ) ).toBe( false );
		expect( $form.get( 0 ) ).toHaveClass( 'processing' );
		expect( submit ).not.toHaveBeenCalled();
		await expectSubmission();

		expect( mockSubmit ).toHaveBeenCalledTimes( 1 );
		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {
				billing_details: {
					name: 'John Doe',
					email: 'john.doe@example.com',
					phone: '555-1234',
					address: {
						city: 'New York',
						country: 'US',
						line1: '123 Main St',
						line2: '',
						postal_code: '10001',
						state: 'NY',
					},
				},
			},
		} );
		expect( submit ).toHaveReturnedWith( {
			'wcpay-payment-method': 'pm_test_card',
			'wcpay-fingerprint': 'fingerprint',
			'wcpay-fraud-prevention-token': 'checkout-fraud-token',
		} );
	} );

	test( 'submits the checkout form with the failed attempt details after a decline', async () => {
		setupForm();
		setupBillingDetails();
		await mountCard();
		mockCreatePaymentMethod.mockResolvedValueOnce( { error: DECLINE } );

		processPayment( apiMock, $form, 'card' );
		await expectSubmission();

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {
				billing_details: expect.objectContaining( {
					name: 'John Doe',
					email: 'john.doe@example.com',
					phone: '555-1234',
					address: expect.any( Object ),
				} ),
			},
		} );
		expect( submit ).toHaveReturnedWith( {
			'wcpay-payment-method': 'woocommerce_payments_payment_method_error',
			'wcpay-payment-method-error-code': 'card_declined',
			'wcpay-payment-method-error-decline-code': 'insufficient_funds',
			'wcpay-payment-method-error-message': 'Your card was declined.',
			'wcpay-payment-method-error-type': 'card_error',
			'wcpay-fingerprint': 'fingerprint',
			'wcpay-fraud-prevention-token': 'checkout-fraud-token',
		} );
	} );

	test( 'shows the decline when adding a payment method without submitting the form', async () => {
		setupForm( 'add_payment_method' );
		await mountCard();
		mockCreatePaymentMethod.mockResolvedValueOnce( { error: DECLINE } );

		processPayment( apiMock, $form, 'card', createAndConfirmSetupIntent );

		await waitFor( () => {
			expect( showErrorCheckout ).toHaveBeenCalledWith(
				'Your card was declined.'
			);
		} );
		expect( $form.get( 0 ) ).not.toHaveClass( 'processing' );
		expect( $form.get( 0 ).elements ).toHaveLength( 0 );
		expect( apiMock.setupIntent ).not.toHaveBeenCalled();
		expect( submit ).not.toHaveBeenCalled();
	} );

	test( 'calls the additional actions handler with the new payment method and form', async () => {
		setupForm( 'add_payment_method' );
		await mountCard();
		const additionalActions = jest.fn().mockResolvedValue( undefined );

		processPayment( apiMock, $form, 'card', additionalActions );
		await expectSubmission();

		expect( additionalActions ).toHaveBeenCalledWith(
			CARD_PAYMENT_METHOD,
			$form,
			apiMock
		);
	} );

	test( 'trims the billing postal code before sending it to Stripe', async () => {
		setupForm();
		setupBillingDetails();
		$form.find( '#billing_postcode' ).val( ' NG8 4GP ' );
		await mountCard();

		processPayment( apiMock, $form, 'card' );
		await expectSubmission();

		const [ request ] = mockCreatePaymentMethod.mock.lastCall;
		expect( request.params.billing_details.address.postal_code ).toBe(
			'NG8 4GP'
		);
	} );
} );

describe( 'Setup intent creation and confirmation', () => {
	test( 'uses the payment method to request a setup intent and adds the confirmed ID to the form', async () => {
		const $form = $( '<form id="add_payment_method">' );
		const element = document.createElement( 'div' );
		element.dataset.paymentMethodType = 'card';
		await mountStripePaymentElement(
			apiMock,
			element,
			'add_payment_method'
		);
		firePaymentElementReady();
		await waitFor( () => expect( getFingerprint ).toHaveBeenCalled() );
		apiMock.setupIntent.mockResolvedValueOnce( {
			id: 'seti_test_saved_card',
		} );

		await createAndConfirmSetupIntent(
			CARD_PAYMENT_METHOD,
			$form,
			apiMock
		);

		expect( apiMock.setupIntent ).toHaveBeenCalledWith(
			'pm_test_card',
			'fingerprint'
		);
		expect( $form.serializeArray() ).toStrictEqual( [
			{ name: 'wcpay-setup-intent', value: 'seti_test_saved_card' },
		] );
	} );
} );

describe( 'isMissingRequiredAddressFieldsForBNPL', () => {
	test( 'returns false for non-BNPL payment methods', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect( isMissingRequiredAddressFieldsForBNPL( params, 'card' ) ).toBe(
			false
		);
		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'klarna' )
		).toBe( false );
		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'sepa_debit' )
		).toBe( false );
	} );

	test( 'returns false for afterpay_clearpay with complete address', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( false );
	} );

	test( 'returns false for affirm with complete address and name', () => {
		const params = {
			billing_details: {
				name: 'John Doe',
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( false );
	} );

	test( 'returns true for affirm with complete address but missing name', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( true );
	} );

	test( 'returns true for affirm with complete address but empty name', () => {
		const params = {
			billing_details: {
				name: '',
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( true );
	} );

	test( 'returns true for affirm with complete address but null name', () => {
		const params = {
			billing_details: {
				name: null,
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( true );
	} );

	test( 'returns false for afterpay_clearpay with missing address', () => {
		const params = {
			billing_details: {},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( false );
	} );

	test( 'returns false for affirm with missing address', () => {
		const params = {
			billing_details: {},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( false );
	} );

	test( 'returns true for afterpay_clearpay with incomplete address missing required fields', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					// Missing city, country, postal_code, state
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( true );
	} );

	test( 'returns true for affirm with incomplete address missing required fields', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					city: 'New York',
					// Missing country, postal_code, state
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( true );
	} );

	test( 'returns true for afterpay_clearpay with empty address object', () => {
		const params = {
			billing_details: {
				address: {},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( true );
	} );

	test( 'returns true for affirm with empty address object', () => {
		const params = {
			billing_details: {
				address: {},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( true );
	} );

	test( 'returns false for afterpay_clearpay with null address', () => {
		const params = {
			billing_details: {
				address: null,
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( false );
	} );

	test( 'returns false for affirm with null address', () => {
		const params = {
			billing_details: {
				address: null,
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'affirm' )
		).toBe( false );
	} );

	test( 'returns false for afterpay_clearpay with address containing empty string values but all required fields present', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					city: 'New York',
					country: 'US',
					postal_code: '10001',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( false );
	} );

	test( 'returns true for afterpay_clearpay with address containing empty string values for required fields', () => {
		const params = {
			billing_details: {
				address: {
					line1: '123 Main St',
					city: '',
					country: 'US',
					postal_code: '',
					state: 'NY',
				},
			},
		};

		expect(
			isMissingRequiredAddressFieldsForBNPL( params, 'afterpay_clearpay' )
		).toBe( true );
	} );
} );
