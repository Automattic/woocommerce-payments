/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
// eslint-disable-next-line import/no-unresolved
import { registerPaymentMethod } from '@woocommerce/blocks-registry';

/**
 * Internal dependencies
 */
import { useStripeForUPE } from 'wcpay/hooks/use-stripe-async';

jest.mock( '@woocommerce/blocks-registry', () => ( {
	registerExpressPaymentMethod: jest.fn(),
	registerPaymentMethod: jest.fn(),
} ) );
jest.mock(
	'@woocommerce/blocks-checkout',
	() => ( {
		registerCheckoutFilters: jest.fn(),
		StoreNotice: () => null,
	} ),
	{ virtual: true }
);
jest.mock( 'wcpay/hooks/use-stripe-async', () => ( {
	useStripeForUPE: jest.fn( () => null ),
} ) );
jest.mock( 'fraud-scripts', () => jest.fn() );
jest.mock( 'wcpay/express-checkout/block-buttons', () => ( {
	expressCheckoutElementApplePay: jest.fn(),
	expressCheckoutElementGooglePay: jest.fn(),
	expressCheckoutElementAmazonPay: jest.fn(),
} ) );
jest.mock(
	'wcpay/checkout/woopay/express-button/woopay-express-checkout-payment-method',
	() => jest.fn()
);

const CARD_GATEWAY_ID = 'woocommerce_payments';
const SEPA_GATEWAY_ID = 'woocommerce_payments_sepa_debit';
const CARD_TESTING_INSTRUCTIONS = '<strong>Test mode:</strong> use 4242.';
const PUBLISHABLE_KEY = 'pk_test_123';
const ACCOUNT_ID = 'acct_123';
const CART_TOTAL = 1000;
const CURRENCY = 'USD';
const CARD_TITLE = 'Card';
const SEPA_TITLE = 'SEPA Direct Debit';

describe( 'Checkout block payment method registration', () => {
	let registeredMethods;
	const getRegisteredMethod = ( gatewayId ) =>
		registeredMethods.find( ( config ) => config.name === gatewayId );
	// WooCommerce Blocks clones `content` and `edit` with these props.
	const renderWithBlockProps = ( element, gatewayId ) =>
		render(
			<element.type
				{ ...element.props }
				activePaymentMethod={ gatewayId }
				eventRegistration={ { onPaymentSetup: jest.fn() } }
				components={ {} }
			/>
		);

	beforeAll( () => {
		global.wcpay_upe_config = {
			publishableKey: PUBLISHABLE_KEY,
			accountId: ACCOUNT_ID,
			cartTotal: CART_TOTAL,
			currency: CURRENCY,
			paymentMethodsConfig: {
				card: {
					gatewayId: CARD_GATEWAY_ID,
					title: CARD_TITLE,
					countries: [],
					testingInstructions: CARD_TESTING_INSTRUCTIONS,
				},
				sepa_debit: {
					gatewayId: SEPA_GATEWAY_ID,
					title: SEPA_TITLE,
					countries: [],
					testingInstructions: '',
				},
			},
		};

		// The module registers the payment methods on import, so it has to be
		// loaded after the config above is in place.
		require( '../index' );
		// Captured here because `clearMocks` wipes the calls before each test.
		registeredMethods = registerPaymentMethod.mock.calls.map(
			( [ config ] ) => config
		);
	} );

	afterEach( () => {
		delete global.wcpay_upe_config.testMode;
	} );

	afterAll( () => {
		delete global.wcpay_upe_config;
	} );

	it.each( [
		// The card placeholder uses the two-row card layout: 3 fields.
		[ CARD_GATEWAY_ID, 3 ],
		// Other methods use the single APM block.
		[ SEPA_GATEWAY_ID, 1 ],
	] )(
		'shows a static placeholder in the editor for %s without loading Stripe',
		( gatewayId, expectedSkeletonCount ) => {
			const { edit } = getRegisteredMethod( gatewayId );

			const { container } = renderWithBlockProps( edit, gatewayId );

			expect( useStripeForUPE ).not.toHaveBeenCalled();
			// `is-static` keeps the placeholder in the normal flow; without it
			// the skeleton is absolutely positioned and collapses in the editor.
			expect(
				container.querySelector( '.wcpay-payment-element-skeleton' )
			).toHaveClass( 'is-static' );
			const skeletons = container.querySelectorAll(
				'.wcpay-skeleton__element'
			);
			expect( skeletons ).toHaveLength( expectedSkeletonCount );
			skeletons.forEach( ( skeleton ) =>
				expect( skeleton ).toHaveClass(
					'wcpay-skeleton__element--static'
				)
			);
		}
	);

	it.each( [
		[ true, 1 ],
		[ false, 0 ],
	] )(
		'shows the testing instructions in the editor when test mode is %s',
		( testMode, expectedCount ) => {
			global.wcpay_upe_config.testMode = testMode;
			const { edit } = getRegisteredMethod( CARD_GATEWAY_ID );

			renderWithBlockProps( edit, CARD_GATEWAY_ID );

			expect(
				screen.queryAllByText( 'use 4242.', { exact: false } )
			).toHaveLength( expectedCount );
		}
	);

	it( 'still loads Stripe for the card fields on the checkout page', () => {
		const { content } = getRegisteredMethod( CARD_GATEWAY_ID );

		renderWithBlockProps( content, CARD_GATEWAY_ID );

		expect( useStripeForUPE ).toHaveBeenCalled();
	} );
} );
