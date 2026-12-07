/**
 * Internal dependencies
 */
import {
	createAndConfirmSetupIntent,
	mountStripePaymentElement,
	processPayment,
	processPaymentIfNotUsingSavedMethod,
	renderTerms,
	updateLinkEmail,
	__resetGatewayUPEComponentsElement,
	__resetHasCheckoutCompleted,
	isMissingRequiredAddressFieldsForBNPL,
	startStripeJsSlowNotice,
	mountStripePaymentElements,
	restoreStripeJsSlowNotices,
} from '../payment-processing';
import { getAppearance } from '../../upe-styles';
import { getUPEConfig } from 'wcpay/utils/checkout';
import {
	getFingerprint,
	appendFingerprintInputToForm,
} from 'wcpay/checkout/utils/fingerprint';
import showErrorCheckout from 'wcpay/checkout/utils/show-error-checkout';
import { waitFor } from '@testing-library/react';
import {
	appendFraudPreventionTokenInputToForm,
	appendPaymentMethodErrorDataToForm,
	appendPaymentMethodIdToForm,
	getSelectedUPEGatewayPaymentMethod,
	getUpeSettings,
	isUsingSavedPaymentMethod,
} from '../upe-utils';
import { PAYMENT_METHOD_ERROR } from 'wcpay/checkout/constants';
import {
	stripeJsSlowLoadMs,
	markStripeJsWaitError,
} from 'wcpay/checkout/utils/stripe-js-load';
import { __resetStripeJsNoticeAnnouncement } from '../stripe-js-notice';
import $ from 'jquery';
import { speak } from '@wordpress/a11y';

jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '../../upe-styles' );
jest.mock( 'wcpay/utils/appearance-cache' );

jest.mock( '../upe-utils', () => ( {
	...jest.createMockFromModule( '../upe-utils' ),
	getUpeSettings: jest.fn( () => ( {} ) ),
} ) );

jest.mock( 'wcpay/checkout/utils/upe' );

const { getLinkEmail, isLinkEnabled } = jest.requireMock(
	'wcpay/checkout/utils/upe'
);

jest.mock( 'wcpay/utils/checkout', () => ( {
	getUPEConfig: jest.fn( ( argument ) => {
		if ( argument === 'paymentMethodsConfig' ) {
			return {
				card: {
					label: 'Card',
					forceNetworkSavedCards: true,
				},
				giropay: {
					label: 'Giropay',
					forceNetworkSavedCards: false,
				},
				ideal: {
					label: 'iDEAL | Wero',
					forceNetworkSavedCards: false,
				},
				sepa: {
					label: 'SEPA',
					forceNetworkSavedCards: false,
				},
			};
		}

		if ( argument === 'currency' ) {
			return 'eur';
		}
	} ),
	getConfig: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/fingerprint', () => ( {
	getFingerprint: jest.fn(),
	appendFingerprintInputToForm: jest.fn(),
} ) );

jest.mock( 'wcpay/checkout/utils/show-error-checkout', () => jest.fn() );

const mockUpdateFunction = jest.fn( () => Promise.resolve() );

const mockMountFunction = jest.fn();

let eventHandlersFromElementsCreate = {};
const mockCreateFunction = jest.fn( () => ( {
	mount: mockMountFunction,
	update: mockUpdateFunction,
	on: ( event, handler ) => {
		if ( ! eventHandlersFromElementsCreate[ event ] ) {
			eventHandlersFromElementsCreate[ event ] = [];
		}
		eventHandlersFromElementsCreate[ event ].push( handler );
	},
} ) );

const mockSubmit = jest.fn( () => ( {
	then: jest.fn(),
} ) );

const mockElements = jest.fn( () => ( {
	create: mockCreateFunction,
	submit: mockSubmit,
} ) );

const mockCreatePaymentMethod = jest.fn().mockResolvedValue( {
	paymentMethod: {
		id: 'paymentMethodId',
	},
} );

describe( 'saved card submissions', () => {
	beforeEach( () => {
		appendFraudPreventionTokenInputToForm.mockImplementation(
			jest.requireActual( '../upe-utils' )
				.appendFraudPreventionTokenInputToForm
		);
		getSelectedUPEGatewayPaymentMethod.mockReturnValue( 'card' );
		isUsingSavedPaymentMethod.mockReturnValue( true );
		window.wcpayFraudPreventionToken = 'first-token';
	} );

	afterEach( () => {
		appendFraudPreventionTokenInputToForm.mockReset();
		getSelectedUPEGatewayPaymentMethod.mockReset();
		isUsingSavedPaymentMethod.mockReset();
		delete window.wcpayFraudPreventionToken;
		document.body.innerHTML = '';
		jest.clearAllMocks();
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

	beforeEach( () => {
		// Real boxes are on the page, and a removed one is never mounted.
		mockDomElement = document.createElement( 'div' );
		document.body.appendChild( mockDomElement );
		eventHandlersFromElementsCreate = {};
		getUPEConfig.mockImplementation( ( argument ) => {
			if ( argument === 'paymentMethodsConfig' ) {
				return {
					card: {
						label: 'Card',
						forceNetworkSavedCards: true,
					},
					giropay: {
						label: 'Giropay',
						forceNetworkSavedCards: false,
					},
					ideal: {
						label: 'iDEAL | Wero',
						forceNetworkSavedCards: false,
					},
					sepa: {
						label: 'SEPA',
						forceNetworkSavedCards: false,
					},
				};
			}

			if ( argument === 'currency' ) {
				return 'eur';
			}
		} );
	} );

	afterEach( () => {
		mockDomElement.remove();
		jest.clearAllMocks();
	} );

	[
		{ elementsLocation: 'shortcode_checkout' },
		{ elementsLocation: 'add_payment_method' },
		{ elementsLocation: 'other' },
	].forEach( ( { elementsLocation } ) => {
		describe( `when elementsLocation is ${ elementsLocation }`, () => {
			beforeEach( () => {
				__resetGatewayUPEComponentsElement( 'giropay' );
			} );

			test( 'initializes the appearance by computing it from the DOM', async () => {
				getUPEConfig.mockImplementation( ( argument ) => {
					if ( argument === 'paymentMethodsConfig' ) {
						return {
							giropay: {
								label: 'Giropay',
								forceNetworkSavedCards: false,
							},
						};
					}

					if ( argument === 'currency' ) {
						return 'eur';
					}
				} );

				// Create a mock function to track the event dispatch for tokenization-form.js execution
				const dispatchMock = jest.fn();
				document.body.dispatchEvent = dispatchMock;

				const appearanceMock = { backgroundColor: '#fff' };
				getAppearance.mockReturnValue( appearanceMock );
				getFingerprint.mockImplementation( () => {
					return 'fingerprint';
				} );

				mockDomElement.dataset.paymentMethodType = 'giropay';

				await mountStripePaymentElement(
					apiMock,
					mockDomElement,
					elementsLocation
				);

				expect( getAppearance ).toHaveBeenCalledWith(
					elementsLocation
				);
				expect( dispatchMock ).toHaveBeenCalled();
			} );
		} );
	} );

	test( 'Prevents from mounting when no figerprint is available', async () => {
		getFingerprint.mockImplementation( () => {
			throw new Error( 'No fingerprint' );
		} );

		await mountStripePaymentElement( apiMock, null );

		expect( showErrorCheckout ).toHaveBeenCalledWith( 'No fingerprint' );
		expect( apiMock.getStripeForUPE ).not.toHaveBeenCalled();
		expect( mockElements ).not.toHaveBeenCalled();
		expect( mockCreateFunction ).not.toHaveBeenCalled();
	} );

	test( 'upeElement is created and mounted when fingerprint is available', async () => {
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		expect( apiMock.getStripeForUPE ).toHaveBeenCalled();
		expect( mockElements ).toHaveBeenCalled();
		expect( mockCreateFunction ).toHaveBeenCalled();
		expect( mockMountFunction ).toHaveBeenCalled();
	} );

	test( 'Terms are rendered for an already mounted element which should be saved', async () => {
		const event = {
			target: {
				checked: true,
			},
		};
		getFingerprint.mockImplementation( () => 'fingerprint' );
		mockDomElement.dataset.paymentMethodType = 'card';
		await mountStripePaymentElement( apiMock, mockDomElement );
		getUPEConfig.mockImplementation( ( argument ) => {
			if ( argument === 'currency' ) {
				return 'eur';
			}
		} );

		getSelectedUPEGatewayPaymentMethod.mockReturnValue( 'card' );
		await renderTerms( event );
		expect( mockUpdateFunction ).toHaveBeenCalled();
	} );

	test( 'Terms are not rendered when no selected payment method is found', async () => {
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
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		getUPEConfig.mockImplementation( ( argument ) => {
			if ( argument === 'currency' ) {
				return 'eur';
			}

			if ( argument === 'paymentMethodsConfig' ) {
				return {
					sepa: {
						label: 'SEPA',
						forceNetworkSavedCards: false,
					},
				};
			}
		} );

		mockDomElement.dataset.paymentMethodType = 'sepa';

		await mountStripePaymentElement( apiMock, mockDomElement );
		await mountStripePaymentElement( apiMock, mockDomElement );

		expect( apiMock.getStripeForUPE ).toHaveBeenCalled();
		expect( mockElements ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'Link wallet is disabled on add_payment_method page even when Link is enabled', async () => {
		isLinkEnabled.mockReturnValue( true );
		getFingerprint.mockImplementation( () => 'fingerprint' );
		__resetGatewayUPEComponentsElement( 'card' );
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
		getFingerprint.mockImplementation( () => 'fingerprint' );
		__resetGatewayUPEComponentsElement( 'card' );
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
			getFingerprint.mockImplementation( () => 'fingerprint' );
			__resetGatewayUPEComponentsElement( 'card' );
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
		beforeEach( async () => {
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
			getFingerprint.mockImplementation( () => 'fingerprint' );
			__resetGatewayUPEComponentsElement( 'card' );
			mockDomElement.dataset.paymentMethodType = 'card';
			await mountStripePaymentElement(
				apiMock,
				mockDomElement,
				'shortcode_checkout'
			);
			jest.clearAllMocks();
		} );

		afterEach( () => {
			isLinkEnabled.mockReset();
			getLinkEmail.mockReset();
			getUpeSettings.mockImplementation( () => ( {} ) );
			document.getElementById( 'billing_email' )?.remove();
		} );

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
			await updateLinkEmail( setCheckoutEmail( 'first@example.com' ) );

			expect( mockUpdateFunction ).toHaveBeenCalledTimes( 1 );
			expect( mockUpdateFunction ).toHaveBeenCalledWith( {
				defaultValues: {
					billingDetails: { email: 'first@example.com' },
				},
			} );
		} );

		test( 'does not update the element twice for the same email', async () => {
			await updateLinkEmail( setCheckoutEmail( 'second@example.com' ) );
			await updateLinkEmail( setCheckoutEmail( 'second@example.com' ) );

			expect( mockUpdateFunction ).toHaveBeenCalledTimes( 1 );
		} );

		test( 'does not update the element for the email it was created with', async () => {
			__resetGatewayUPEComponentsElement( 'card' );
			setCheckoutEmail( 'prefilled@example.com' );
			await mountStripePaymentElement(
				apiMock,
				mockDomElement,
				'shortcode_checkout'
			);
			mockUpdateFunction.mockClear();

			await updateLinkEmail( 'prefilled@example.com' );

			expect( mockUpdateFunction ).not.toHaveBeenCalled();
		} );

		test( 'does not update the element when Link is disabled', async () => {
			isLinkEnabled.mockReturnValue( false );

			await updateLinkEmail( setCheckoutEmail( 'third@example.com' ) );

			expect( mockUpdateFunction ).not.toHaveBeenCalled();
		} );

		test( 'does not update the element for an invalid email', async () => {
			await updateLinkEmail( setCheckoutEmail( 'shopper' ) );

			expect( mockUpdateFunction ).not.toHaveBeenCalled();
		} );
	} );
} );

describe( 'Payment processing', () => {
	beforeEach( () => {
		getUPEConfig.mockImplementation( ( argument ) => {
			if ( argument === 'currency' ) {
				return 'eur';
			}

			if ( argument === 'paymentMethodsConfig' ) {
				return {
					card: {
						label: 'card',
						forceNetworkSavedCards: false,
					},
				};
			}
		} );
	} );

	afterEach( () => {
		[
			'billing_first_name',
			'billing_last_name',
			'billing_email',
			'billing_phone',
			'billing_city',
			'billing_country',
			'billing_address_1',
			'billing_address_2',
			'billing_postcode',
			'billing_state',
		].forEach( ( id ) => {
			const element = document.getElementById( id );
			if ( ! element ) return;

			document.body.removeChild( element );
		} );
		__resetHasCheckoutCompleted();
		jest.clearAllMocks();
	} );

	test( 'Successful payment processing', async () => {
		setupBillingDetailsFields();
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const mockJqueryForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		const checkoutResult = processPayment(
			apiMock,
			mockJqueryForm,
			'card'
		);

		expect( mockJqueryForm.addClass ).toHaveBeenCalledWith( 'processing' );
		expect( mockJqueryForm.removeClass ).not.toHaveBeenCalledWith(
			'processing'
		);
		await waitFor( () => {
			expect( mockSubmit ).toHaveBeenCalled();
		} );
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
		expect( checkoutResult ).toBe( false );
	} );

	test( 'Payment processing creates the correct `name` attribute when both last/first name fields are removed', async () => {
		setupBillingDetailsFields();
		// pretending that the customizer removed the billing name field
		document.body.removeChild(
			document.getElementById( 'billing_first_name' )
		);
		document.body.removeChild(
			document.getElementById( 'billing_last_name' )
		);
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		await processPayment( apiMock, checkoutForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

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

	test( 'Payment processing creates the correct `name` attribute when last name field is removed via customizer', async () => {
		setupBillingDetailsFields();
		// pretending that the customizer removed the billing name field
		document.body.removeChild(
			document.getElementById( 'billing_first_name' )
		);
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		await processPayment( apiMock, checkoutForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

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

	test( 'Payment processing adds billing details for checkout', async () => {
		setupBillingDetailsFields();
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		await processPayment( apiMock, checkoutForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {
				billing_details: expect.any( Object ),
			},
		} );
	} );

	test( 'Payment processing does not create error when some fields are hidden via customizer', async () => {
		setupBillingDetailsFields();
		// pretending that the customizer removed the billing phone field
		document.body.removeChild( document.getElementById( 'billing_phone' ) );
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		await processPayment( apiMock, checkoutForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {
				billing_details: expect.any( Object ),
			},
		} );
	} );

	test( 'Payment processing does not add billing details for non-checkout forms', async () => {
		setupBillingDetailsFields();
		getFingerprint.mockImplementation( () => {
			return 'fingerprint';
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const addPaymentMethodForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
			} ) ),
			attr: jest.fn().mockReturnValue( 'add_payment_method' ),
		};

		await processPayment( apiMock, addPaymentMethodForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( mockCreatePaymentMethod ).toHaveBeenCalledWith( {
			elements: expect.any( Object ),
			params: {},
		} );
	} );

	test( 'Payment processing adds the payment information to the form', async () => {
		setupBillingDetailsFields();
		getFingerprint.mockImplementation( () => {
			return { visitorId: 'fingerprint' };
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
				submit: checkoutForm.submit,
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		mockCreatePaymentMethod.mockReturnValue( {
			paymentMethod: {
				id: 'paymentMethodId',
			},
		} );

		await processPayment( apiMock, checkoutForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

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

		expect( appendPaymentMethodIdToForm ).toHaveBeenCalledWith(
			checkoutForm,
			'paymentMethodId'
		);

		expect( appendFingerprintInputToForm ).toHaveBeenCalledWith(
			checkoutForm,
			'fingerprint'
		);

		expect( checkoutForm.submit ).toHaveBeenCalled();
	} );

	test( 'Payment processing adds the error information if payment method fails to be created', async () => {
		setupBillingDetailsFields();
		getFingerprint.mockImplementation( () => {
			return { visitorId: 'fingerprint' };
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
				submit: checkoutForm.submit,
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		const errorData = {
			code: 'code',
			decline_code: 'decline_code',
			message: 'message',
			type: 'type',
		};

		mockCreatePaymentMethod.mockReturnValue( {
			error: errorData,
		} );

		await processPayment( apiMock, checkoutForm, 'card' );
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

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

		expect( appendPaymentMethodIdToForm ).toHaveBeenCalledWith(
			checkoutForm,
			PAYMENT_METHOD_ERROR
		);

		expect( appendPaymentMethodErrorDataToForm ).toHaveBeenCalledWith(
			checkoutForm,
			errorData
		);

		expect( appendFingerprintInputToForm ).toHaveBeenCalledWith(
			checkoutForm,
			'fingerprint'
		);

		expect( checkoutForm.submit ).toHaveBeenCalled();
	} );

	test( 'Add payment method shows the error without submitting when payment method fails to be created', async () => {
		getFingerprint.mockImplementation( () => {
			return { visitorId: 'fingerprint' };
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const addPaymentMethodForm = {
			append: jest.fn(),
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
				submit: addPaymentMethodForm.submit,
			} ) ),
			attr: jest.fn().mockReturnValue( 'add_payment_method' ),
		};

		const errorData = {
			code: 'card_error',
			decline_code: '',
			message: 'Your card was declined.',
			type: 'validation_error',
		};

		mockCreatePaymentMethod.mockReturnValue( {
			error: errorData,
		} );

		await processPayment(
			apiMock,
			addPaymentMethodForm,
			'card',
			createAndConfirmSetupIntent
		);
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith(
			'Your card was declined.'
		);
		expect( appendPaymentMethodIdToForm ).not.toHaveBeenCalled();
		expect( appendPaymentMethodErrorDataToForm ).not.toHaveBeenCalled();
		expect( apiMock.setupIntent ).not.toHaveBeenCalled();
		expect( addPaymentMethodForm.submit ).not.toHaveBeenCalled();
	} );

	test( 'Payment processing invokes the additional actions handler when the payment method is created', async () => {
		getFingerprint.mockImplementation( () => {
			return { visitorId: 'fingerprint' };
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const addPaymentMethodForm = {
			append: jest.fn(),
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
				submit: addPaymentMethodForm.submit,
			} ) ),
			attr: jest.fn().mockReturnValue( 'add_payment_method' ),
		};

		const paymentMethod = { id: 'paymentMethodId' };
		mockCreatePaymentMethod.mockReturnValue( {
			paymentMethod,
		} );

		const additionalActionsHandler = jest.fn( () => Promise.resolve() );

		await processPayment(
			apiMock,
			addPaymentMethodForm,
			'card',
			additionalActionsHandler
		);
		// Wait for promises to resolve.
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( additionalActionsHandler ).toHaveBeenCalledWith(
			paymentMethod,
			addPaymentMethodForm,
			apiMock
		);

		expect( addPaymentMethodForm.submit ).toHaveBeenCalled();
	} );

	function setupBillingDetailsFields() {
		// Create DOM elements for the test
		const firstNameInput = document.createElement( 'input' );
		firstNameInput.id = 'billing_first_name';
		firstNameInput.value = 'John';

		const lastNameInput = document.createElement( 'input' );
		lastNameInput.id = 'billing_last_name';
		lastNameInput.value = 'Doe';

		const emailInput = document.createElement( 'input' );
		emailInput.id = 'billing_email';
		emailInput.value = 'john.doe@example.com';

		const phoneInput = document.createElement( 'input' );
		phoneInput.id = 'billing_phone';
		phoneInput.value = '555-1234';

		const cityInput = document.createElement( 'input' );
		cityInput.id = 'billing_city';
		cityInput.value = 'New York';

		const countryInput = document.createElement( 'input' );
		countryInput.id = 'billing_country';
		countryInput.value = 'US';

		const address1Input = document.createElement( 'input' );
		address1Input.id = 'billing_address_1';
		address1Input.value = '123 Main St';

		const address2Input = document.createElement( 'input' );
		address2Input.id = 'billing_address_2';
		address2Input.value = '';

		const postcodeInput = document.createElement( 'input' );
		postcodeInput.id = 'billing_postcode';
		postcodeInput.value = '10001';

		const stateInput = document.createElement( 'input' );
		stateInput.id = 'billing_state';
		stateInput.value = 'NY';

		// Add the DOM elements to the document
		document.body.appendChild( firstNameInput );
		document.body.appendChild( lastNameInput );
		document.body.appendChild( emailInput );
		document.body.appendChild( phoneInput );
		document.body.appendChild( cityInput );
		document.body.appendChild( countryInput );
		document.body.appendChild( address1Input );
		document.body.appendChild( address2Input );
		document.body.appendChild( postcodeInput );
		document.body.appendChild( stateInput );
	}

	test( 'Payment processing trims whitespace from postal code', async () => {
		setupBillingDetailsFields();
		document.getElementById( 'billing_postcode' ).value = ' NG8 4GP ';
		getFingerprint.mockImplementation( () => {
			return { visitorId: 'fingerprint' };
		} );

		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		await mountStripePaymentElement( apiMock, mockDomElement );

		const checkoutForm = {
			submit: jest.fn(),
			addClass: jest.fn( () => ( {
				block: jest.fn(),
			} ) ),
			removeClass: jest.fn( () => ( {
				unblock: jest.fn(),
				submit: checkoutForm.submit,
			} ) ),
			attr: jest.fn().mockReturnValue( 'checkout' ),
		};

		mockCreatePaymentMethod.mockReturnValue( {
			paymentMethod: { id: 'paymentMethodId' },
		} );

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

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
} );

describe( 'Setup intent creation and confirmation', () => {
	test( 'Setup intent is created and confirmed', async () => {
		const mockDomElement = document.createElement( 'div' );
		mockDomElement.dataset.paymentMethodType = 'card';

		const mockJqueryForm = {
			append: jest.fn(),
			submit: jest.fn(),
			addClass: jest.fn( () => {
				return {
					block: jest.fn(),
				};
			} ),
			removeClass: jest.fn(),
			unblock: jest.fn(),
			attr: jest.fn().mockReturnValue( 'add_payment_method' ),
		};

		await createAndConfirmSetupIntent(
			{ id: 'si123xyz' },
			mockJqueryForm,
			apiMock
		);

		expect( apiMock.setupIntent ).toHaveBeenCalled();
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

describe( 'Stripe.js slow to load', () => {
	// The notice copy is a placeholder pending review, so these tests check
	// where the notice shows and that submits carry it, not its wording.
	const checkoutForm = {
		submit: jest.fn(),
		addClass: jest.fn( () => ( { block: jest.fn() } ) ),
		removeClass: jest.fn( () => ( {
			unblock: jest.fn(),
			submit: checkoutForm.submit,
		} ) ),
		attr: jest.fn().mockReturnValue( 'checkout' ),
	};
	let cardElement;
	let idealElement;

	const createUpeElement = ( paymentMethodType ) => {
		const element = document.createElement( 'div' );
		element.classList.add( 'wcpay-upe-element' );
		element.dataset.paymentMethodType = paymentMethodType;
		// jsdom lays nothing out, so mark the box as shown.
		element.getClientRects = () => [ {} ];
		document.body.appendChild( element );
		return element;
	};

	const getNotice = ( element ) =>
		element.querySelector( '.wcpay-stripe-js-unavailable' );

	// Starts the slow-load timer for the boxes and lets it fire.
	const showSlowNotice = ( ...elements ) => {
		startStripeJsSlowNotice( elements );
		jest.advanceTimersByTime( stripeJsSlowLoadMs );
	};

	// WooCommerce replaces the payment fragment when the order total
	// changes. Returns the removed card box.
	const replaceCardBox = () => {
		const replacedElement = cardElement;
		replacedElement.remove();
		cardElement = createUpeElement( 'card' );
		return replacedElement;
	};

	const removeAllErrorNotices = () =>
		document
			.querySelectorAll( '.woocommerce-error' )
			.forEach( ( notice ) => notice.remove() );

	// The markup WooCommerce renders around a method: its radio, then its
	// box with the fields and the "save payment method" checkbox.
	let listItem;
	const createPaymentMethodListItem = ( paymentMethodType ) => {
		listItem = document.createElement( 'li' );
		listItem.innerHTML = `
			<input type="radio" name="payment_method" aria-describedby="wcpay-test-description" />
			<div class="payment_box">
				<div class="wcpay-upe-element" data-payment-method-type="${ paymentMethodType }"></div>
				<p class="woocommerce-SavedPaymentMethods-saveNew"></p>
			</div>`;
		document.body.appendChild( listItem );
		return listItem;
	};

	// Stripe.js as getStripe() sees it once it's ready: `window.Stripe`
	// defined and the Stripe.js tag carrying its `src`.
	const loadStripeJs = ( { withSrc = true } = {} ) => {
		window.Stripe = jest.fn();
		const tag = document.createElement( 'script' );
		tag.id = 'stripe-js';
		if ( withSrc ) {
			tag.setAttribute( 'src', 'https://js.stripe.com/v3/' );
		}
		document.head.appendChild( tag );
	};

	beforeEach( () => {
		jest.useFakeTimers();
		eventHandlersFromElementsCreate = {};
		getFingerprint.mockImplementation( () => 'fingerprint' );
		cardElement = createUpeElement( 'card' );
		idealElement = createUpeElement( 'ideal' );
	} );

	afterEach( () => {
		jest.useRealTimers();
		delete window.Stripe;
		delete window.wcpayStripeJsOriginCheckDisabled;
		document.querySelector( 'script#stripe-js' )?.remove();
		cardElement.remove();
		idealElement.remove();
		listItem?.remove();
		listItem = undefined;
		__resetGatewayUPEComponentsElement( 'card' );
		__resetGatewayUPEComponentsElement( 'ideal' );
		__resetHasCheckoutCompleted();
		__resetStripeJsNoticeAnnouncement();
		jest.clearAllMocks();
	} );

	test( 'shows the notice on every unmounted method after 5 s', () => {
		startStripeJsSlowNotice( [ cardElement, idealElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		expect( getNotice( idealElement ) ).not.toBeEmptyDOMElement();
	} );

	test( 'skips a method whose fields already mounted', async () => {
		await mountStripePaymentElement( apiMock, cardElement );
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	test( 'shows no notice when Stripe.js has loaded but mounting is slow', async () => {
		loadStripeJs();
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );
		const noticeBeforeMount = getNotice( cardElement );
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( noticeBeforeMount ).toBeNull();
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
	} );

	test( 'shows no notice without a Stripe.js tag when the origin check is off', () => {
		// The wcpay_enforce_stripe_js_origin filter lets getStripe() go on
		// without the tag, so the method isn't blocked either.
		window.Stripe = jest.fn();
		window.wcpayStripeJsOriginCheckDisabled = true;
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	test( 'shows the notice while the Stripe.js tag waits for its src', () => {
		// Another tag defined window.Stripe, but getStripe() keeps waiting
		// until a script optimizer restores the Stripe.js src.
		loadStripeJs( { withSrc: false } );
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
	} );

	test( 'overlapping timers show a single notice per method', () => {
		startStripeJsSlowNotice( [ cardElement ] );
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect(
			cardElement.querySelectorAll( '.wcpay-stripe-js-unavailable' )
		).toHaveLength( 1 );
	} );

	test( 'cancelling before 5 s prevents the notice', () => {
		const cancel = startStripeJsSlowNotice( [ cardElement ] );

		cancel();
		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	test( 'clears the notice when the element mounts late', async () => {
		showSlowNotice( cardElement );

		await mountStripePaymentElement( apiMock, cardElement );

		expect(
			cardElement.querySelector( '.wcpay-stripe-js-unavailable' )
		).toBeNull();
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
	} );

	test( 'submitting the method while the notice shows explains why', async () => {
		showSlowNotice( cardElement );
		const noticeText = getNotice( cardElement ).textContent;
		jest.useRealTimers();

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith( noticeText );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	test( 'a saved card still pays while the notice blocks the method', async () => {
		showSlowNotice( cardElement );
		getSelectedUPEGatewayPaymentMethod.mockReturnValueOnce( 'card' );
		isUsingSavedPaymentMethod.mockReturnValueOnce( true );
		jest.useRealTimers();

		const result = processPaymentIfNotUsingSavedMethod(
			apiMock,
			checkoutForm
		);
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		// Returning nothing lets WooCommerce submit the form.
		expect( result ).toBeUndefined();
		expect( showErrorCheckout ).not.toHaveBeenCalled();
		expect( appendFraudPreventionTokenInputToForm ).toHaveBeenCalledWith(
			checkoutForm
		);
	} );

	test( 'submitting works again once the element mounts late', async () => {
		showSlowNotice( cardElement );
		const noticeText = getNotice( cardElement ).textContent;
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).not.toHaveBeenCalledWith( noticeText );
		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
		expect( checkoutForm.submit ).toHaveBeenCalled();
	} );

	test( 'submitting works again after a late mount even if the notice was removed first', async () => {
		showSlowNotice( cardElement );
		// WooCommerce's coupon handlers remove every .woocommerce-error
		// without firing checkout_error.
		removeAllErrorNotices();
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );

		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( mockCreatePaymentMethod ).toHaveBeenCalled();
		expect( checkoutForm.submit ).toHaveBeenCalled();
	} );

	test( 'a late mount after the notice was removed restores the box', async () => {
		createPaymentMethodListItem( 'card' );
		const element = listItem.querySelector( '.wcpay-upe-element' );
		const saveNew = listItem.querySelector(
			'.woocommerce-SavedPaymentMethods-saveNew'
		);
		showSlowNotice( element );
		expect( saveNew ).toHaveClass( 'wcpay-save-new-hidden' );
		removeAllErrorNotices();

		await mountStripePaymentElement( apiMock, element );

		expect( element.style.padding ).toBe( '' );
		expect( saveNew ).not.toHaveClass( 'wcpay-save-new-hidden' );
	} );

	test( 'keeps the save checkbox hidden when WooCommerce shows it again', () => {
		createPaymentMethodListItem( 'card' );
		const saveNew = listItem.querySelector(
			'.woocommerce-SavedPaymentMethods-saveNew'
		);
		showSlowNotice( listItem.querySelector( '.wcpay-upe-element' ) );

		// What WooCommerce's tokenization form does on a token change or
		// updated_checkout.
		$( saveNew ).show();
		restoreStripeJsSlowNotices();

		expect( saveNew ).toHaveClass( 'wcpay-save-new-hidden' );
	} );

	test( "leaves WooCommerce's own hiding of the save checkbox when the fields load", async () => {
		createPaymentMethodListItem( 'card' );
		const element = listItem.querySelector( '.wcpay-upe-element' );
		const saveNew = listItem.querySelector(
			'.woocommerce-SavedPaymentMethods-saveNew'
		);
		showSlowNotice( element );
		// The shopper picks a saved card, so WooCommerce hides the checkbox.
		$( saveNew ).hide();

		await mountStripePaymentElement( apiMock, element );

		expect( saveNew.style.display ).toBe( 'none' );
	} );

	test( 'a Stripe load error keeps the method blocked through a remount', async () => {
		jest.useRealTimers();
		await mountStripePaymentElement( apiMock, cardElement );
		eventHandlersFromElementsCreate.loaderror.forEach( ( handler ) =>
			handler( { error: { message: 'Invalid configuration' } } )
		);
		// Remounting the same box returns early, so remount where it really
		// happens: into the box WooCommerce puts in place of the old one.
		replaceCardBox();

		await mountStripePaymentElement( apiMock, cardElement );
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith(
			'Invalid or missing payment details. Please ensure the provided payment method is correctly entered.'
		);
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	// The copy is a placeholder, so these check the announcements, not their
	// words: the notice is assertive, the recovery polite.
	test( 'tells screen readers when the fields load after the notice', async () => {
		showSlowNotice( cardElement );

		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).toHaveBeenCalledWith( expect.any( String ), 'polite' );
	} );

	test( 'tells screen readers once when several methods load after the notice', async () => {
		showSlowNotice( cardElement, idealElement );

		await mountStripePaymentElement( apiMock, cardElement );
		await mountStripePaymentElement( apiMock, idealElement );

		expect( speak ).toHaveBeenCalledTimes( 2 );
		expect( speak ).toHaveBeenLastCalledWith(
			expect.any( String ),
			'polite'
		);
	} );

	test( 'tells screen readers again after a new blockage and recovery', async () => {
		showSlowNotice( cardElement );
		await mountStripePaymentElement( apiMock, cardElement );
		replaceCardBox();

		showSlowNotice( cardElement );
		await mountStripePaymentElement( apiMock, cardElement );

		expect(
			speak.mock.calls.map( ( [ , politeness ] ) => politeness )
		).toEqual( [ 'assertive', 'polite', 'assertive', 'polite' ] );
	} );

	test( 'says nothing when the fields load without a notice', async () => {
		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).not.toHaveBeenCalled();
	} );

	test( 'announces the notice to screen readers without a live role', () => {
		showSlowNotice( cardElement );

		expect( speak ).toHaveBeenCalledWith(
			getNotice( cardElement ).textContent,
			'assertive'
		);
		expect( getNotice( cardElement ) ).not.toHaveAttribute( 'role' );
	} );

	test( 'announces several methods blocked at once a single time', () => {
		showSlowNotice( cardElement, idealElement );

		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'leaves a notice in a hidden box and its recovery unannounced', async () => {
		cardElement.getClientRects = () => [];
		showSlowNotice( cardElement );

		await mountStripePaymentElement( apiMock, cardElement );

		expect( speak ).not.toHaveBeenCalled();
	} );

	test( 'announces a method only once when its box is replaced', () => {
		showSlowNotice( cardElement );
		replaceCardBox();

		showSlowNotice( cardElement );

		expect( getNotice( cardElement ) ).not.toBeNull();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a timer for a replaced box leaves the announcement for the live one', () => {
		startStripeJsSlowNotice( [ cardElement ] );
		const replacedElement = replaceCardBox();
		startStripeJsSlowNotice( [ cardElement ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect( getNotice( replacedElement ) ).toBeNull();
		expect( getNotice( cardElement ) ).not.toBeNull();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a late mount clears the live box when a replaced box mounted first', async () => {
		showSlowNotice( cardElement );
		// WooCommerce replaces the payment fragment while Stripe.js is
		// pending, and updated_checkout puts the notice in the new box.
		const replacedElement = replaceCardBox();
		restoreStripeJsSlowNotices();

		// Both mount loops resume once Stripe.js arrives, the old one first.
		await mountStripePaymentElement( apiMock, replacedElement );
		await mountStripePaymentElement( apiMock, cardElement );

		expect( getNotice( cardElement ) ).toBeNull();
		expect( cardElement.style.padding ).toBe( '' );
	} );

	test( 'a replaced box mounting first keeps the method blocked until the live box mounts', async () => {
		showSlowNotice( cardElement );
		const noticeText = getNotice( cardElement ).textContent;
		const replacedElement = replaceCardBox();
		restoreStripeJsSlowNotices();
		jest.useRealTimers();

		await mountStripePaymentElement( apiMock, replacedElement );
		await processPayment( apiMock, checkoutForm, 'card' );
		await new Promise( ( resolve ) => setImmediate( resolve ) );

		expect( showErrorCheckout ).toHaveBeenCalledWith( noticeText );
		expect( mockCreatePaymentMethod ).not.toHaveBeenCalled();
	} );

	test( 'a replaced box waking last leaves the fields in the live box', async () => {
		showSlowNotice( cardElement );
		const replacedElement = replaceCardBox();
		restoreStripeJsSlowNotices();

		// The new mount loop wakes first, then the one for the replaced box.
		await mountStripePaymentElement( apiMock, cardElement );
		await mountStripePaymentElement( apiMock, replacedElement );

		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
	} );

	test( 'a second mount loop on the same box leaves the mounted element alone', async () => {
		let resolveFirstStripe;
		const firstAskedForStripe = new Promise( ( asked ) => {
			apiMock.getStripeForUPE.mockImplementationOnce( () => {
				asked();
				return new Promise( ( resolve ) => {
					resolveFirstStripe = resolve;
				} );
			} );
		} );
		// A second updated_checkout that keeps the box starts another loop.
		const firstMount = mountStripePaymentElement( apiMock, cardElement );
		await firstAskedForStripe;
		await mountStripePaymentElement( apiMock, cardElement );

		resolveFirstStripe( {
			elements: mockElements,
			createPaymentMethod: mockCreatePaymentMethod,
		} );
		await firstMount;

		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'a replaced box getting Stripe.js last reuses the live element', async () => {
		let resolveReplacedStripe;
		const replacedAskedForStripe = new Promise( ( asked ) => {
			apiMock.getStripeForUPE.mockImplementationOnce( () => {
				asked();
				return new Promise( ( resolve ) => {
					resolveReplacedStripe = resolve;
				} );
			} );
		} );
		const replacedElement = cardElement;
		const replacedMount = mountStripePaymentElement(
			apiMock,
			replacedElement
		);
		await replacedAskedForStripe;
		// WooCommerce replaces the box, and the new loop gets Stripe.js first.
		replaceCardBox();
		await mountStripePaymentElement( apiMock, cardElement );

		resolveReplacedStripe( {
			elements: mockElements,
			createPaymentMethod: mockCreatePaymentMethod,
		} );
		await replacedMount;

		expect( mockCreateFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
		expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
	} );

	test( 'points the method radio at the notice while it shows', async () => {
		createPaymentMethodListItem( 'card' );
		const element = listItem.querySelector( '.wcpay-upe-element' );
		const radio = listItem.querySelector( 'input[name="payment_method"]' );
		showSlowNotice( element );

		expect( radio ).toHaveAttribute(
			'aria-describedby',
			`wcpay-test-description ${ getNotice( element ).id }`
		);

		await mountStripePaymentElement( apiMock, element );

		expect( radio ).toHaveAttribute(
			'aria-describedby',
			'wcpay-test-description'
		);
	} );

	test( 'with saved methods listed, points the new payment method radio at the notice', () => {
		createPaymentMethodListItem( 'card' );
		// WooCommerce lists saved methods first, ending with a "new
		// payment method" radio that reveals the fields.
		listItem
			.querySelector( '.payment_box' )
			.insertAdjacentHTML(
				'afterbegin',
				'<input type="radio" name="wc-woocommerce_payments-payment-token" value="new" />'
			);
		const element = listItem.querySelector( '.wcpay-upe-element' );
		startStripeJsSlowNotice( [ element ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect(
			listItem.querySelector( 'input[value="new"]' )
		).toHaveAttribute( 'aria-describedby', getNotice( element ).id );
		expect(
			listItem.querySelector( 'input[name="payment_method"]' )
		).toHaveAttribute( 'aria-describedby', 'wcpay-test-description' );
	} );

	test( 'points the method radio at the notice when a theme wraps the box', () => {
		createPaymentMethodListItem( 'card' );
		const paymentBox = listItem.querySelector( '.payment_box' );
		const wrapper = document.createElement( 'div' );
		paymentBox.replaceWith( wrapper );
		wrapper.appendChild( paymentBox );
		const element = listItem.querySelector( '.wcpay-upe-element' );
		listItem.classList.add( 'wc_payment_method' );
		startStripeJsSlowNotice( [ element ] );

		jest.advanceTimersByTime( stripeJsSlowLoadMs );

		expect(
			listItem.querySelector( 'input[name="payment_method"]' )
		).toHaveAttribute(
			'aria-describedby',
			`wcpay-test-description ${ getNotice( element ).id }`
		);
	} );

	describe( 'focus on the "save payment method" checkbox', () => {
		let checkbox;
		let radio;

		beforeEach( () => {
			createPaymentMethodListItem( 'card' );
			listItem.querySelector(
				'.woocommerce-SavedPaymentMethods-saveNew'
			).innerHTML = '<input type="checkbox" />';
			checkbox = listItem.querySelector( 'input[type="checkbox"]' );
			radio = listItem.querySelector( 'input[name="payment_method"]' );
			// jsdom lays nothing out, so mark the radio as rendered.
			radio.getClientRects = () => [ {} ];
		} );

		test( 'moves to the notice when WooCommerce hides the only radio', () => {
			// With a single gateway, WooCommerce hides its radio.
			radio.getClientRects = () => [];
			const element = listItem.querySelector( '.wcpay-upe-element' );
			checkbox.focus();
			startStripeJsSlowNotice( [ element ] );

			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( checkbox.ownerDocument.activeElement ).toBe(
				getNotice( element )
			);
			expect( getNotice( element ) ).toHaveAttribute( 'tabindex', '-1' );
		} );

		test( 'goes back to the checkbox when a late mount removes the focused notice', async () => {
			radio.getClientRects = () => [];
			checkbox.getClientRects = () => [ {} ];
			const element = listItem.querySelector( '.wcpay-upe-element' );
			checkbox.focus();
			showSlowNotice( element );

			await mountStripePaymentElement( apiMock, element );

			expect( checkbox.ownerDocument.activeElement ).toBe( checkbox );
		} );

		test( 'moves to a filled notice after a Stripe load error', async () => {
			radio.getClientRects = () => [];
			const element = listItem.querySelector( '.wcpay-upe-element' );
			await mountStripePaymentElement( apiMock, element );
			let textOnFocus;
			element.addEventListener( 'focusin', ( event ) => {
				textOnFocus = event.target.textContent;
			} );
			checkbox.focus();

			eventHandlersFromElementsCreate.loaderror.forEach( ( handler ) =>
				handler( { error: { message: 'Invalid configuration' } } )
			);

			expect( textOnFocus ).toBe( 'Invalid configuration' );
		} );

		test( 'moves to the method radio when the notice hides the checkbox', () => {
			checkbox.focus();
			startStripeJsSlowNotice( [
				listItem.querySelector( '.wcpay-upe-element' ),
			] );

			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( checkbox.ownerDocument.activeElement ).toBe(
				listItem.querySelector( 'input[name="payment_method"]' )
			);
		} );

		test( 'lands on a radio that already describes the filled notice', () => {
			const element = listItem.querySelector( '.wcpay-upe-element' );
			let stateOnFocus;
			radio.addEventListener( 'focus', () => {
				const notice = getNotice( element );
				stateOnFocus = {
					describedBy: radio.getAttribute( 'aria-describedby' ),
					noticeId: notice?.id,
					noticeText: notice?.textContent,
				};
			} );
			checkbox.focus();
			startStripeJsSlowNotice( [ element ] );

			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( stateOnFocus ).toEqual( {
				describedBy: `wcpay-test-description ${ getNotice( element ).id }`,
				noticeId: getNotice( element ).id,
				noticeText: getNotice( element ).textContent,
			} );
		} );

		describe( 'when the shopper is elsewhere', () => {
			let elsewhere;

			beforeEach( () => {
				elsewhere = document.createElement( 'input' );
				document.body.appendChild( elsewhere );
			} );

			afterEach( () => {
				elsewhere.remove();
			} );

			test( 'stays put', () => {
				elsewhere.focus();
				startStripeJsSlowNotice( [
					listItem.querySelector( '.wcpay-upe-element' ),
				] );

				jest.advanceTimersByTime( stripeJsSlowLoadMs );

				expect( checkbox.ownerDocument.activeElement ).toBe(
					elsewhere
				);
			} );
		} );
	} );

	test( 'puts the notice back after a checkout error removes it', () => {
		showSlowNotice( cardElement );
		removeAllErrorNotices();

		restoreStripeJsSlowNotices();

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
		expect( speak ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'does not put the notice back once the element has mounted', async () => {
		showSlowNotice( cardElement );
		await mountStripePaymentElement( apiMock, cardElement );

		restoreStripeJsSlowNotices();

		expect( getNotice( cardElement ) ).toBeNull();
	} );

	describe( 'mounting every method', () => {
		test( 'mounts each method and cancels the notice', async () => {
			const onMounted = jest.fn();

			await mountStripePaymentElements(
				apiMock,
				[ cardElement, idealElement ],
				'shortcode_checkout',
				onMounted
			);
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( mockMountFunction ).toHaveBeenCalledWith( cardElement );
			expect( mockMountFunction ).toHaveBeenCalledWith( idealElement );
			expect( onMounted ).toHaveBeenCalledWith( cardElement );
			expect( onMounted ).toHaveBeenCalledWith( idealElement );
			expect( getNotice( cardElement ) ).toBeNull();
			expect( getNotice( idealElement ) ).toBeNull();
		} );

		// onMounted applies the method's country restriction, which a box
		// that already holds the element still needs.
		test( 'calls onMounted for a box that already holds the element', async () => {
			const onMounted = jest.fn();
			await mountStripePaymentElement( apiMock, cardElement );

			await mountStripePaymentElements(
				apiMock,
				[ cardElement ],
				'shortcode_checkout',
				onMounted
			);

			expect( mockMountFunction ).toHaveBeenCalledTimes( 1 );
			expect( onMounted ).toHaveBeenCalledWith( cardElement );
		} );

		test( 'calls onMounted for a box removed from the page', async () => {
			const onMounted = jest.fn();
			cardElement.remove();

			await mountStripePaymentElements(
				apiMock,
				[ cardElement ],
				'shortcode_checkout',
				onMounted
			);

			expect( mockMountFunction ).not.toHaveBeenCalled();
			expect( onMounted ).toHaveBeenCalledWith( cardElement );
		} );

		test( 'an early Stripe.js wait failure without Stripe.js still shows the notice after 5 s', async () => {
			const waitError = markStripeJsWaitError(
				new Error( 'Stripe.js provenance check failed' )
			);
			apiMock.getStripeForUPE.mockRejectedValueOnce( waitError );

			await mountStripePaymentElements( apiMock, [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
			expect( console ).toHaveWarnedWith(
				'WooPayments: the payment fields could not be mounted because Stripe.js did not load.',
				waitError
			);
		} );

		test( 'a failure that is not the Stripe.js wait rejects and shows no notice, even without Stripe.js', async () => {
			apiMock.getStripeForUPE.mockRejectedValueOnce(
				new TypeError(
					"Cannot read properties of undefined (reading 'card')"
				)
			);

			await expect(
				mountStripePaymentElements( apiMock, [ cardElement ] )
			).rejects.toThrow( "reading 'card'" );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( getNotice( cardElement ) ).toBeNull();
		} );

		test.each( [
			'Something else broke',
			// A foreign Stripe.js is an integrity failure, not a blocked
			// one, so the ad blocker notice would mislead.
			'Stripe.js provenance check failed',
		] )(
			'a failure with Stripe.js loaded rejects and shows no notice: %s',
			async ( message ) => {
				loadStripeJs();
				apiMock.getStripeForUPE.mockRejectedValueOnce(
					new Error( message )
				);

				await expect(
					mountStripePaymentElements( apiMock, [ cardElement ] )
				).rejects.toThrow( message );
				// Without Stripe.js the timer's own guard would let the
				// notice through, so only a cancelled timer keeps it away.
				delete window.Stripe;
				jest.advanceTimersByTime( stripeJsSlowLoadMs );

				expect( getNotice( cardElement ) ).toBeNull();
			}
		);

		test( 'a failure while the Stripe.js tag waits for its src keeps the notice', async () => {
			loadStripeJs( { withSrc: false } );
			const waitError = markStripeJsWaitError(
				new Error( 'Stripe object not found' )
			);
			apiMock.getStripeForUPE.mockRejectedValueOnce( waitError );

			await mountStripePaymentElements( apiMock, [ cardElement ] );
			jest.advanceTimersByTime( stripeJsSlowLoadMs );

			expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
			expect( console ).toHaveWarnedWith(
				'WooPayments: the payment fields could not be mounted because Stripe.js did not load.',
				waitError
			);
		} );
	} );

	test( 'a failed mount of one method keeps its notice and rejects', async () => {
		apiMock.getStripeForUPE.mockRejectedValueOnce(
			new Error( 'Stripe object not found' )
		);
		showSlowNotice( cardElement );

		await expect(
			mountStripePaymentElement( apiMock, cardElement )
		).rejects.toThrow( 'Stripe object not found' );

		expect( getNotice( cardElement ) ).not.toBeEmptyDOMElement();
	} );
} );
