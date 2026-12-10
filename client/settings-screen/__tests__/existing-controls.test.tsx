/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { PaymentMethods } from '../existing-controls';

// The classic lists and their data are covered by their own tests; these tests cover the tabs around them.
let mockBuyNowPayLaterMethodIds: string[] = [];
jest.mock( '../../settings/buy-now-pay-later-section', () => ( {
	useBuyNowPayLaterMethodIds: () => mockBuyNowPayLaterMethodIds,
	BuyNowPayLaterControl: ( { children }: React.PropsWithChildren ) => (
		<>{ children }</>
	),
} ) );
jest.mock( '../../settings/payment-methods-section', () => ( {
	PaymentMethodsControl: () => null,
} ) );
jest.mock( '../../settings/express-checkout', () => ( {
	ExpressCheckoutControl: () => null,
} ) );
jest.mock(
	'../../settings/express-checkout-settings/payment-request-button-preview',
	() => () => null
);
jest.mock( '../../data/settings', () => ( {
	useGetDuplicatedPaymentMethodIds: () => [],
	useSettings: () => ( { isSaving: false } ),
} ) );
jest.mock( '../settings-registry', () => ( {
	createSettingsRegistry: ( parent: unknown ) => parent,
	getCurrentEntityName: () => 'woopayments',
} ) );
jest.mock( '@stripe/stripe-js', () => ( { loadStripe: jest.fn() } ) );

describe( 'PaymentMethods', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			dismissedDuplicateNotices: {},
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		mockBuyNowPayLaterMethodIds = [];
	} );

	it( 'names the list of payment method tabs', () => {
		render( <PaymentMethods /> );

		expect(
			screen.getByRole( 'tablist', { name: 'Payment methods' } )
		).toBeInTheDocument();
	} );

	it( 'shows the buy now, pay later tab when one of those methods is available', () => {
		mockBuyNowPayLaterMethodIds = [ 'affirm' ];
		render( <PaymentMethods /> );

		expect(
			screen.getByRole( 'tab', { name: 'Buy now, pay later' } )
		).toBeInTheDocument();
	} );

	it( 'leaves out the buy now, pay later tab when none of those methods is available', () => {
		render( <PaymentMethods /> );

		expect(
			screen.queryByRole( 'tab', { name: 'Buy now, pay later' } )
		).not.toBeInTheDocument();
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 2 );
	} );
} );
