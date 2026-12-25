/**
 * External dependencies
 */
import { waitFor } from '@testing-library/react';

jest.mock( 'wcpay/utils/checkout', () => ( {
	getUPEConfig: jest.fn(),
	getConfig: jest.fn(),
} ) );
jest.mock( 'wcpay/checkout/api', () => jest.fn() );
jest.mock( 'wcpay/checkout/utils/fingerprint', () => ( {
	...jest.requireActual( 'wcpay/checkout/utils/fingerprint' ),
	getFingerprint: jest.fn( () =>
		Promise.resolve( { visitorId: 'fingerprint' } )
	),
} ) );
jest.mock( '../../upe-styles' );
jest.mock( 'wcpay/utils/appearance-cache' );
jest.mock( '../swap-dark-icons', () => ( { swapDarkIcons: jest.fn() } ) );
jest.mock( 'fraud-scripts', () => jest.fn() );
jest.mock( 'wcpay/checkout/woopay/email-input-iframe', () => ( {
	handleWooPayEmailInput: jest.fn(),
} ) );
jest.mock( 'wcpay/checkout/woopay/appearance/persist-admin', () => ( {
	maybePersistAdminWoopayAppearance: jest.fn(),
} ) );
jest.mock( 'tracks', () => ( { recordUserEvent: jest.fn() } ) );

// These tests run the real handlers, billing check and payment processing together: the state they share
// between two checkout attempts is what is under test.
describe( 'classic checkout retry after a failed attempt', () => {
	const originalJQuery = global.jQuery;
	const createPaymentMethod = jest.fn();
	let $;
	let config;
	let postedPaymentMethods;

	// Does what WooCommerce's checkout.js does on submit: asks the gateway's handlers, then posts the form.
	const submitAsWooCommerce = ( event ) => {
		event.preventDefault();
		const $form = $( event.currentTarget );
		if (
			$form.is( '.processing' ) ||
			$form.triggerHandler(
				'checkout_place_order_woocommerce_payments'
			) === false
		) {
			return;
		}
		$form.addClass( 'processing' );
		postedPaymentMethods.push(
			new FormData( event.currentTarget ).get( 'wcpay-payment-method' )
		);
	};

	const failCheckout = () => {
		$( 'form.checkout' ).removeClass( 'processing' );
		$( document.body ).trigger( 'checkout_error', [ 'Some error' ] );
	};

	const placeOrder = () => $( 'form.checkout' ).trigger( 'submit' );

	const waitForPosts = ( count ) =>
		waitFor( () => expect( postedPaymentMethods ).toHaveLength( count ) );

	beforeEach( async () => {
		config = {
			publishableKey: 'pk_test_123',
			currency: 'usd',
			paymentMethodsConfig: {
				card: {
					gatewayId: 'woocommerce_payments',
					label: 'Card',
					countries: [],
				},
			},
			enabledBillingFields: { billing_postcode: { required: false } },
			enabledBillingFieldsCountry: 'US',
		};
		postedPaymentMethods = [];
		document.body.innerHTML = `
			<form class="checkout">
				<input id="billing_postcode" name="billing_postcode" value="" />
				<input type="radio" name="payment_method" value="woocommerce_payments" checked />
				<div class="wcpay-upe-form" data-payment-method-type="card">
					<div class="wcpay-upe-element" data-payment-method-type="card"></div>
				</div>
			</form>`;
		createPaymentMethod
			.mockReset()
			.mockResolvedValueOnce( { paymentMethod: { id: 'pm_first' } } )
			.mockResolvedValueOnce( { paymentMethod: { id: 'pm_second' } } );
		const mount = jest.fn();

		jest.isolateModules( () => {
			require( 'wcpay/utils/checkout' ).getUPEConfig.mockImplementation(
				( key ) => config[ key ]
			);
			require( 'wcpay/checkout/api' ).mockImplementation( () => ( {
				getStripeForUPE: async () => ( {
					elements: () => ( {
						create: () => ( {
							mount,
							update: jest.fn(),
							on: jest.fn(),
						} ),
						submit: async () => ( {} ),
					} ),
					createPaymentMethod,
				} ),
			} ) );
			// A jQuery of its own keeps this copy's handlers off the shared document body.
			$ = require( 'jquery' );
			global.jQuery = $;
			// WooCommerce supplies BlockUI.
			$.fn.block = $.fn.unblock = function () {
				return this;
			};
			require( '../event-handlers' );
		} );
		await new Promise( ( resolve ) => $( resolve ) );
		$( 'form.checkout' ).on( 'submit', submitAsWooCommerce );
		$( document.body ).trigger( 'updated_checkout' );
		await waitFor( () => expect( mount ).toHaveBeenCalled() );
	} );

	afterEach( () => {
		global.jQuery = originalJQuery;
		document.body.innerHTML = '';
	} );

	test( 'posts one payment method per attempt', async () => {
		placeOrder();
		await waitForPosts( 1 );
		failCheckout();
		placeOrder();
		await waitForPosts( 2 );

		expect( postedPaymentMethods ).toEqual( [ 'pm_first', 'pm_second' ] );
		expect( createPaymentMethod ).toHaveBeenCalledTimes( 2 );
	} );

	test( 'creates a payment method for the retry when a field became required while the first one was created', async () => {
		createPaymentMethod
			.mockReset()
			.mockImplementationOnce( async () => {
				// A checkout refresh lands before the form is submitted again.
				config.enabledBillingFields = {
					billing_postcode: { required: true },
				};
				return { paymentMethod: { id: 'pm_first' } };
			} )
			.mockResolvedValueOnce( { paymentMethod: { id: 'pm_second' } } );

		placeOrder();
		await waitForPosts( 1 );
		failCheckout();
		$( '#billing_postcode' ).val( '90210' );
		placeOrder();
		await waitForPosts( 2 );

		expect( postedPaymentMethods ).toEqual( [ 'pm_first', 'pm_second' ] );
	} );
} );
