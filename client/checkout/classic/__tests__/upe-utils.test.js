/**
 * External dependencies
 */
import $ from 'jquery';

/**
 * Internal dependencies
 */
import {
	generateCheckoutEventNames,
	getUpeSettings,
	getSelectedUPEGatewayPaymentMethod,
	hasPaymentMethodCountryRestrictions,
	isUsingSavedPaymentMethod,
	dispatchChangeEventFor,
	togglePaymentMethodForCountry,
	isBillingInformationMissing,
	removePaymentMethodFromForm,
} from '../upe-utils';
import { getUPEConfig } from 'wcpay/utils/checkout';

jest.mock( 'wcpay/utils/checkout' );

jest.mock( '../../constants', () => {
	return {
		...jest.requireActual( '../../constants' ),
		getPaymentMethodsConstants: jest.fn(),
	};
} );

function buildForm( fields ) {
	const form = document.createElement( 'form' );
	fields.forEach( ( field ) => {
		const input = document.createElement( 'input' );
		input.id = field.id;
		input.value = field.value;
		form.appendChild( input );
	} );
	document.body.appendChild( form );
	return form;
}

describe( 'Classic checkout UPE utils', () => {
	let customerData;

	beforeEach( () => {
		customerData = Object.getOwnPropertyDescriptor(
			window,
			'wcpayCustomerData'
		);
		getUPEConfig
			.mockReset()
			.mockImplementation( ( key ) =>
				key === 'paymentMethodsConfig'
					? { card: { isReusable: true } }
					: undefined
			);
	} );

	afterEach( () => {
		if ( customerData ) {
			Object.defineProperty( window, 'wcpayCustomerData', customerData );
		} else {
			delete window.wcpayCustomerData;
		}
	} );

	describe( 'isBillingInformationMissing', () => {
		let form;
		let addressLocale;

		beforeEach( () => {
			addressLocale = Object.getOwnPropertyDescriptor(
				window,
				'wc_address_i18n_params'
			);
			window.wc_address_i18n_params = {
				locale: JSON.stringify( {
					US: {},
					HK: {
						postcode: { required: false },
					},
					default: {
						address_1: { required: true },
						postcode: { required: true },
					},
				} ).replace( /"/g, '&quot;' ),
			};

			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'enabledBillingFields' ) {
					return {
						billing_first_name: {
							required: true,
						},
						billing_last_name: {
							required: true,
						},
						billing_company: {
							required: false,
						},
						billing_country: {
							required: true,
						},
						billing_address_1: {
							required: true,
						},
						billing_address_2: {
							required: false,
						},
						billing_city: {
							required: true,
						},
						billing_state: {
							required: true,
						},
						billing_postcode: {
							required: true,
						},
						billing_phone: {
							required: true,
						},
						billing_email: {
							required: true,
						},
					};
				}
			} );
		} );

		afterEach( () => {
			form?.remove();
			form = undefined;
			if ( addressLocale ) {
				Object.defineProperty(
					window,
					'wc_address_i18n_params',
					addressLocale
				);
			} else {
				delete window.wc_address_i18n_params;
			}
		} );

		it( 'should return false when the billing information is not missing', () => {
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'US' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '12345' },
			] );
			expect( isBillingInformationMissing() ).toBe( false );
		} );

		it( 'should return true when the billing information is missing', () => {
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'US' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( true );
		} );

		it( 'should use the defaults when there is no specific locale data for a country', () => {
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'MX' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( true );
		} );

		it( 'should return false when the locale data for a country has no required fields', () => {
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'HK' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( false );
		} );

		const mockFieldsBuiltFor = ( country, fieldOverrides ) => {
			const storeFields = getUPEConfig( 'enabledBillingFields' );
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'enabledBillingFieldsCountry' ) {
					return country;
				}
				return argument === 'enabledBillingFields'
					? { ...storeFields, ...fieldOverrides }
					: undefined;
			} );
		};

		it( 'should return false when the store made an empty field optional that the locale requires', () => {
			mockFieldsBuiltFor( 'DK', {
				billing_address_1: { required: false },
				billing_postcode: { required: false },
			} );
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'DK' },
				{ id: 'billing_address_1', value: '' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( false );
		} );

		it( 'should return false when an empty required field is hidden from the shopper', () => {
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'DK' },
				{ id: 'billing_address_1', value: '' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			[ 'billing_address_1', 'billing_postcode' ].forEach( ( id ) => {
				document.getElementById( id ).checkVisibility = () => false;
			} );
			expect( isBillingInformationMissing() ).toBe( false );
		} );

		it( 'should return true when an empty required field is visible to the shopper', () => {
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'DK' },
				{ id: 'billing_address_1', value: '' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '12345' },
			] );
			document.getElementById( 'billing_address_1' ).checkVisibility =
				() => true;
			expect( isBillingInformationMissing() ).toBe( true );
		} );

		it( 'should return true when the shopper switches from a country where an empty field is optional to one that requires it', () => {
			mockFieldsBuiltFor( 'HK', {
				billing_postcode: { required: false },
			} );
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'US' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( true );
		} );

		it( 'should return true when the store requires an empty field that the country leaves optional', () => {
			mockFieldsBuiltFor( 'HK', {
				billing_postcode: { required: true },
			} );
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'HK' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( true );
		} );

		it( 'should follow the shopper country when the config does not say which country its fields were built for', () => {
			mockFieldsBuiltFor( undefined, {
				billing_postcode: { required: false },
			} );
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'US' },
				{ id: 'billing_address_1', value: '123 Main St' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( true );
		} );

		it( 'should return false when the shopper switches country and the store made the empty field optional', () => {
			mockFieldsBuiltFor( 'DK', {
				billing_address_1: { required: false },
				billing_postcode: { required: false },
			} );
			form = buildForm( [
				{ id: 'billing_first_name', value: 'Test' },
				{ id: 'billing_last_name', value: 'User' },
				{ id: 'billing_email', value: 'test@example.com' },
				{ id: 'billing_country', value: 'US' },
				{ id: 'billing_address_1', value: '' },
				{ id: 'billing_city', value: 'Anytown' },
				{ id: 'billing_postcode', value: '' },
			] );
			expect( isBillingInformationMissing() ).toBe( false );
		} );
	} );

	describe( 'getSelectedUPEGatewayPaymentMethod', () => {
		let container;

		beforeEach( () => {
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'paymentMethodsConfig' ) {
					return { card: {}, bancontact: {} };
				}

				if ( argument === 'gatewayId' ) {
					return 'woocommerce_payments';
				}
			} );

			// Create container for each test
			container = document.createElement( 'div' );
			document.body.appendChild( container );
		} );

		afterEach( () => {
			// Clean up after each test
			document.body.removeChild( container );
			container = null;
			jest.clearAllMocks();
		} );

		test( 'Selected UPE Payment Method is card', () => {
			container.innerHTML = `<input
				id="payment_method_woocommerce_payments"
				value="woocommerce_payments"
				name="payment_method"
				type="radio"
				class="input-radio"
				checked
			></input>`;
			expect( getSelectedUPEGatewayPaymentMethod() ).toBe( 'card' );
		} );

		test( 'Selected UPE Payment Method is bancontact', () => {
			container.innerHTML = `
				<input
					id="payment_method_woocommerce_payments_bancontact"
					value="woocommerce_payments_bancontact"
					name="payment_method"
					type="radio"
					class="input-radio"
					checked
				></input>
			`;
			expect( getSelectedUPEGatewayPaymentMethod() ).toBe( 'bancontact' );
		} );
	} );

	describe( 'hasPaymentMethodCountryRestrictions', () => {
		let container;

		beforeAll( () => {
			container = document.createElement( 'div' );
			container.innerHTML = `
				<ul class="wc_payment_methods payment_methods methods">
					<li class="wc_payment_method payment_method_woocommerce_payments_card" data-payment-method-type="card">
						<input id="payment_method_woocommerce_payments" type="radio" class="input-radio">
					</li>
					<li class="wc_payment_method payment_method_woocommerce_payments_bancontact" data-payment-method-type="bancontact">
						<input id="payment_method_woocommerce_payments_bancontact" type="radio" class="input-radio">
					</li>
				</ul>
			`;
			document.body.appendChild( container );
		} );

		afterAll( () => {
			document.body.removeChild( container );
			container = null;
		} );

		beforeEach( () => {
			jest.clearAllMocks();
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'paymentMethodsConfig' ) {
					return {
						card: { countries: [] },
						bancontact: { countries: [ 'BE' ] },
					};
				}
			} );
		} );

		it( 'should be true when the payment method is restricted to the location', () => {
			const bancontactUpeElement = document.querySelector(
				'.payment_method_woocommerce_payments_bancontact'
			);

			expect(
				hasPaymentMethodCountryRestrictions( bancontactUpeElement )
			).toBe( true );
		} );

		it( 'should be false when the payment method is not restricted to the location', () => {
			const cardUpeElement = document.querySelector(
				'.payment_method_woocommerce_payments_card'
			);

			expect(
				hasPaymentMethodCountryRestrictions( cardUpeElement )
			).toBe( false );
		} );
	} );

	describe( 'togglePaymentMethodForCountry', () => {
		let container;

		beforeEach( () => {
			container = document.createElement( 'div' );
			container.innerHTML = `
				<select id="billing_country">
					<option value="US">United States</option>
					<option value="BE">Belgium</option>
				</select>
				<ul class="wc_payment_methods payment_methods methods">
					<li class="wc_payment_method payment_method_woocommerce_payments_card" data-payment-method-type="card">
						<input
							id="payment_method payment_method_woocommerce_payments"
							type="radio"
							class="input-radio"
							name="payment_method"
							value="woocommerce_payments"
						>
						<div class="wcpay-upe-form" data-payment-method-type="card">
							<div class="wcpay-upe-element" data-payment-method-type="card"></div>
						</div>
					</li>
					<li class="wc_payment_method payment_method_woocommerce_payments_bancontact" data-payment-method-type="bancontact">
						<input
							id="payment_method payment_method_woocommerce_payments_bancontact"
							type="radio"
							class="input-radio"
							name="payment_method"
							value="woocommerce_payments_bancontact"
						>
						<div class="wcpay-upe-form" data-payment-method-type="bancontact">
							<div class="wcpay-upe-element" data-payment-method-type="bancontact"></div>
						</div>
					</li>
				</ul>
			`;
			document.body.appendChild( container );
		} );

		afterEach( () => {
			document.body.removeChild( container );
			container = null;
		} );

		beforeEach( () => {
			jest.clearAllMocks();
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'paymentMethodsConfig' ) {
					return {
						card: { countries: [ 'US' ] },
						bancontact: { countries: [ 'BE' ] },
					};
				}

				if ( argument === 'gatewayId' ) {
					return 'woocommerce_payments';
				}
			} );
			window.wcpayCustomerData = { billing_country: 'BE' };
		} );

		it( 'should show payment method if country is supported', () => {
			const upeElement = document.querySelector(
				'.payment_method_woocommerce_payments_card'
			);
			document.getElementById( 'billing_country' ).value = 'US';
			upeElement.style.display = 'none';

			togglePaymentMethodForCountry( upeElement );

			expect( upeElement.style.display ).toBe( '' );
		} );

		it( 'should hide payment method if country is not supported', () => {
			const upeElement = document.querySelector(
				'.payment_method_woocommerce_payments_card'
			);
			document.getElementById( 'billing_country' ).value = 'BE';

			togglePaymentMethodForCountry( upeElement );

			expect( upeElement.style.display ).toBe( 'none' );
		} );

		it( 'should fall back to card as the default payment method if the selected payment method is toggled off', () => {
			const input = document.getElementById(
				'payment_method payment_method_woocommerce_payments_bancontact'
			);
			input.checked = true;

			const upeElement = document
				.querySelector(
					`.wcpay-upe-form[data-payment-method-type="bancontact"]`
				)
				.querySelector( '.wcpay-upe-element' );
			const upeContainer = upeElement.closest( '.wc_payment_method' );
			document.getElementById( 'billing_country' ).value = 'US';
			const cardPaymentMethod = document
				.querySelector(
					`.wcpay-upe-form[data-payment-method-type="card"]`
				)
				.closest( '.wc_payment_method' )
				.querySelector(
					`input[name="payment_method"][value="woocommerce_payments"]`
				);

			togglePaymentMethodForCountry( upeElement );

			expect( upeContainer.style.display ).toBe( 'none' );
			expect( cardPaymentMethod ).toBeChecked();
			expect( input ).not.toBeChecked();
		} );

		it( 'should not throw when payment method container is not in the DOM', () => {
			// Create an orphan element not attached to a .wc_payment_method container
			const orphanElement = document.createElement( 'div' );
			orphanElement.dataset.paymentMethodType = 'bancontact';

			expect( () => {
				togglePaymentMethodForCountry( orphanElement );
			} ).not.toThrow();
		} );
	} );

	describe( 'getUPESettings', () => {
		let termsForm;

		afterEach( () => {
			termsForm?.remove();
			termsForm = undefined;
		} );

		it.each( [
			[ 'never', false, false ],
			[ 'always', true, false ],
			[ 'always', false, true ],
		] )(
			'sends %s terms when save consent is %s and a subscription is present: %s',
			( terms, savePayment, subscription ) => {
				getUPEConfig.mockImplementation(
					( key ) =>
						( {
							paymentMethodsConfig: {
								card: { isReusable: true },
							},
							cartContainsSubscription: subscription,
						} )[ key ]
				);
				termsForm = document.createElement( 'div' );
				termsForm.className = 'wcpay-upe-form';
				termsForm.dataset.paymentMethodType = 'card';
				const checkbox = document.createElement( 'input' );
				checkbox.type = 'checkbox';
				checkbox.id = 'wc-woocommerce_payments-new-payment-method';
				checkbox.checked = savePayment;
				termsForm.appendChild( checkbox );
				document.body.appendChild( termsForm );

				expect( getUpeSettings( 'card' ).terms ).toStrictEqual( {
					card: terms,
				} );
			}
		);

		it( 'should define defaultValues when wcpayCustomerData is present', () => {
			window.wcpayCustomerData = {
				name: 'Test Person',
				email: 'test@example.com',
				billing_country: 'US',
			};

			const upeSettings = getUpeSettings();

			expect( upeSettings.defaultValues ).toEqual( {
				billingDetails: {
					name: 'Test Person',
					email: 'test@example.com',
					address: {
						country: 'US',
					},
				},
			} );
		} );

		it( 'should not define defaultValues if wcpayCustomerData is not present', () => {
			window.wcpayCustomerData = null;

			const upeSettings = getUpeSettings();

			expect( upeSettings.defaultValues ).toBeUndefined();
		} );

		describe( 'Link email', () => {
			let emailForm;

			const mockLinkEnabled = ( isEnabled ) => {
				getUPEConfig.mockImplementation( ( argument ) => {
					if ( argument === 'paymentMethodsConfig' ) {
						return isEnabled
							? { card: { isReusable: true }, link: {} }
							: { card: { isReusable: true } };
					}
				} );
			};

			beforeEach( () => {
				emailForm = buildForm( [
					{ id: 'billing_email', value: 'shopper@example.com' },
				] );
			} );

			afterEach( () => {
				emailForm.remove();
			} );

			it( 'should use the checkout email when Link is enabled', () => {
				mockLinkEnabled( true );

				const upeSettings = getUpeSettings( 'card' );

				expect( upeSettings.defaultValues ).toEqual( {
					billingDetails: { email: 'shopper@example.com' },
				} );
			} );

			it( 'should keep wcpayCustomerData defaults and prefer the checkout email', () => {
				mockLinkEnabled( true );
				window.wcpayCustomerData = {
					name: 'Test Person',
					email: 'old@example.com',
					billing_country: 'US',
				};

				const upeSettings = getUpeSettings( 'card' );

				expect( upeSettings.defaultValues ).toEqual( {
					billingDetails: {
						name: 'Test Person',
						email: 'shopper@example.com',
						address: { country: 'US' },
					},
				} );
			} );

			it( 'should not use the checkout email when Link is disabled', () => {
				mockLinkEnabled( false );

				const upeSettings = getUpeSettings( 'card' );

				expect( upeSettings.defaultValues ).toBeUndefined();
			} );

			it( 'should not use the checkout email for non-card payment methods', () => {
				mockLinkEnabled( true );

				const upeSettings = getUpeSettings( 'bancontact' );

				expect( upeSettings.defaultValues ).toBeUndefined();
			} );

			it( 'should not use an invalid checkout email', () => {
				mockLinkEnabled( true );
				document.getElementById( 'billing_email' ).value = 'shopper@';

				const upeSettings = getUpeSettings( 'card' );

				expect( upeSettings.defaultValues ).toBeUndefined();
			} );
		} );
	} );

	describe( 'removePaymentMethodFromForm', () => {
		it( 'removes the payment method and its error data, and keeps the other fields', () => {
			const checkoutForm = document.createElement( 'form' );
			checkoutForm.innerHTML = `
				<input type="hidden" name="wcpay-payment-method" value="pm_first" />
				<input type="hidden" name="wcpay-payment-method" value="pm_second" />
				<input type="hidden" name="wcpay-payment-method-error-code" value="card_declined" />
				<input type="hidden" name="wcpay-payment-method-error-decline-code" value="generic_decline" />
				<input type="hidden" name="wcpay-payment-method-error-message" value="Declined" />
				<input type="hidden" name="wcpay-payment-method-error-type" value="card_error" />
				<input type="hidden" name="wcpay-fraud-prevention-token" value="token" />
				<input type="text" name="billing_postcode" value="8000" />`;

			removePaymentMethodFromForm( $( checkoutForm ) );

			expect(
				[ ...checkoutForm.elements ].map( ( input ) => input.name )
			).toEqual( [ 'wcpay-fraud-prevention-token', 'billing_postcode' ] );
		} );
	} );

	describe( 'generateCheckoutEventNames', () => {
		it( 'should return empty string when there are no payment methods', () => {
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'paymentMethodsConfig' ) {
					return {};
				}
			} );
			const result = generateCheckoutEventNames();

			expect( result ).toEqual( '' );
		} );

		it( 'should generate correct event names when there are payment methods', () => {
			getUPEConfig.mockImplementation( ( argument ) => {
				if ( argument === 'paymentMethodsConfig' ) {
					return {
						test_method_one: {
							gatewayId: 'woocommerce_payments_test_method_one',
						},
						test_method_two: {
							gatewayId: 'woocommerce_payments_test_method_two',
						},
					};
				}
			} );

			const result = generateCheckoutEventNames();

			expect( result ).toEqual(
				'checkout_place_order_woocommerce_payments_test_method_one checkout_place_order_woocommerce_payments_test_method_two'
			);
		} );
	} );

	describe( 'isUsingSavedPaymentMethod', () => {
		let container;

		beforeAll( () => {
			container = document.createElement( 'div' );
			container.innerHTML = `
				<div class="wcpay-upe-form" data-payment-method-type="card">
				<label>
					<input type="radio" id="wc-woocommerce_payments-payment-token-new" value="new">
					Use a new payment method
					</label>
				</div>
				<div class="wcpay-upe-form" data-payment-method-type="sepa_debit">
					<label>
						<input type="radio" id="wc-woocommerce_payments_sepa_debit-payment-token-new" value="new">
						Use a new payment method
					</label>
				</div>
			`;
			document.body.appendChild( container );
		} );

		afterAll( () => {
			document.body.removeChild( container );
			container = null;
		} );

		test( 'new CC is selected', () => {
			const input = document.querySelector(
				'#wc-woocommerce_payments-payment-token-new'
			);
			input.checked = true;
			const paymentMethodType = 'card';

			expect( isUsingSavedPaymentMethod( paymentMethodType ) ).toBe(
				false
			);
		} );

		test( 'saved CC is selected', () => {
			const input = document.querySelector(
				'#wc-woocommerce_payments-payment-token-new'
			);
			input.checked = false;
			const paymentMethodType = 'card';

			expect( isUsingSavedPaymentMethod( paymentMethodType ) ).toBe(
				true
			);
		} );

		test( 'new SEPA is selected', () => {
			const input = document.querySelector(
				'#wc-woocommerce_payments_sepa_debit-payment-token-new'
			);
			input.checked = true;
			const paymentMethodType = 'sepa_debit';

			expect( isUsingSavedPaymentMethod( paymentMethodType ) ).toBe(
				false
			);
		} );

		test( 'saved SEPA is selected', () => {
			const input = document.querySelector(
				'#wc-woocommerce_payments_sepa_debit-payment-token-new'
			);
			input.checked = false;
			const paymentMethodType = 'sepa_debit';

			expect( isUsingSavedPaymentMethod( paymentMethodType ) ).toBe(
				true
			);
		} );

		test( 'non-tokenized payment gateway is selected', () => {
			const paymentMethodType = 'ideal';

			expect( isUsingSavedPaymentMethod( paymentMethodType ) ).toBe(
				false
			);
		} );
	} );

	describe( 'dispatching change event for element', () => {
		it( 'should dispatch a change event with bubbling', () => {
			const mockElement = document.createElement( 'input' );
			jest.spyOn( mockElement, 'dispatchEvent' );

			dispatchChangeEventFor( mockElement );

			expect( mockElement.dispatchEvent ).toHaveBeenCalledWith(
				expect.objectContaining( {
					type: 'change',
					bubbles: true,
				} )
			);
		} );

		it( 'should throw an error when called with an invalid element', () => {
			expect( () => {
				dispatchChangeEventFor( null );
			} ).toThrow();

			expect( () => {
				dispatchChangeEventFor( undefined );
			} ).toThrow();

			expect( () => {
				dispatchChangeEventFor( {} );
			} ).toThrow();

			expect( () => {
				dispatchChangeEventFor( 'not-an-element' );
			} ).toThrow();
		} );
	} );
} );
