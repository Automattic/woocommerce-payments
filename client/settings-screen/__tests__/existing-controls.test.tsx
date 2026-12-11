/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { polyfillPointerEvent } from 'jest-utils/pointer-event';
import { ButtonPreview, PaymentMethods } from '../existing-controls';
import PaymentMethodItem from '../../components/payment-method-item';

// The classic lists and their data are covered by their own tests; these tests cover the tabs around them.
let mockBuyNowPayLaterMethodIds: string[] = [];
jest.mock( '../../settings/buy-now-pay-later-section', () => ( {
	useBuyNowPayLaterMethodIds: () => mockBuyNowPayLaterMethodIds,
	BuyNowPayLaterControl: () => null,
} ) );
const mockOnChange = jest.fn();
// A row of the classic list, which takes its checkbox from the screen.
jest.mock( '../../settings/payment-methods-section', () => ( {
	PaymentMethodsControl: () => (
		<>
			<PaymentMethodItem.Checkbox
				label="Card"
				checked={ false }
				onChange={ mockOnChange }
			/>
			<PaymentMethodItem.Checkbox
				label="Bancontact"
				checked={ true }
				disabled
				onChange={ mockOnChange }
			/>
		</>
	),
} ) );
jest.mock( '../../settings/express-checkout', () => ( {
	ExpressCheckoutControl: () => null,
} ) );
jest.mock(
	'../../settings/express-checkout-settings/payment-request-button-preview',
	() => () => <div>Express checkout buttons</div>
);
jest.mock( 'utils/express-checkout', () => ( {
	getExpressCheckoutConfig: () => ( {} ),
} ) );
jest.mock( '../../data/settings', () => ( {
	useGetDuplicatedPaymentMethodIds: () => [],
	useSettings: () => ( { isSaving: false } ),
} ) );
jest.mock( '../settings-registry', () => ( {
	createSettingsRegistry: ( parent: unknown ) => parent,
	getCurrentEntityName: () => 'woopayments',
} ) );
jest.mock( '@stripe/stripe-js', () => ( {
	loadStripe: () => Promise.resolve( null ),
} ) );

describe( 'PaymentMethods', () => {
	polyfillPointerEvent();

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
		mockOnChange.mockClear();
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

	it( 'enables a payment method with a checkbox named after it', async () => {
		render( <PaymentMethods /> );

		const card = screen.getByRole( 'checkbox', { name: 'Card' } );
		// The row shows the method's name, so the checkbox has no visible label of its own.
		expect( screen.queryByText( 'Card' ) ).not.toBeInTheDocument();

		await userEvent.click( card );

		expect( mockOnChange ).toHaveBeenCalledWith( true );
	} );

	it( 'keeps a locked payment method’s checkbox disabled', async () => {
		render( <PaymentMethods /> );

		const bancontact = screen.getByRole( 'checkbox', {
			name: 'Bancontact',
		} );
		expect( bancontact ).toBeChecked();
		expect( bancontact ).toHaveAttribute( 'aria-disabled', 'true' );

		await userEvent.click( bancontact );

		expect( mockOnChange ).not.toHaveBeenCalled();
	} );
} );

describe( 'ButtonPreview', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
	} );

	it( 'labels the preview', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			dismissedDuplicateNotices: {},
		};
		render( <ButtonPreview /> );

		expect(
			screen.getByRole( 'group', { name: 'Preview' } )
		).toHaveTextContent( 'Express checkout buttons' );
	} );
} );
