/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import PaymentMethodsList from '..';
import {
	useEnabledPaymentMethodIds,
	useGetPaymentMethodStatuses,
	useSelectedPaymentMethod,
	useUnselectedPaymentMethod,
	useManualCapture,
} from 'wcpay/data/settings';
import { PaymentMethodItemToggleContext } from 'wcpay/components/payment-method-item';

jest.mock( 'wcpay/data/settings', () => ( {
	useEnabledPaymentMethodIds: jest.fn(),
	useGetPaymentMethodStatuses: jest.fn(),
	useSelectedPaymentMethod: jest.fn(),
	useUnselectedPaymentMethod: jest.fn(),
	useManualCapture: jest.fn(),
} ) );

jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: jest.fn().mockReturnValue( { pmPromotions: [] } ),
} ) );

describe( 'PaymentMethodsList', () => {
	const methodIds = [ 'card', 'klarna' ];

	beforeEach( () => {
		( useEnabledPaymentMethodIds as jest.Mock ).mockReturnValue( [
			[ 'card' ],
			jest.fn(),
		] );
		( useGetPaymentMethodStatuses as jest.Mock ).mockReturnValue( {} );
		( useSelectedPaymentMethod as jest.Mock ).mockReturnValue( [
			null,
			jest.fn(),
		] );
		( useUnselectedPaymentMethod as jest.Mock ).mockReturnValue( [
			null,
			jest.fn(),
		] );
		( useManualCapture as jest.Mock ).mockReturnValue( [
			false,
			jest.fn(),
		] );
	} );

	it( 'uses the classic settings icons outside the modernized settings screen', () => {
		render( <PaymentMethodsList methodIds={ methodIds } /> );

		expect( screen.getByAltText( 'Credit / Debit Cards' ) ).toHaveAttribute(
			'src',
			'assets/images/icon-card.svg'
		);
		expect( screen.getByAltText( 'Klarna' ) ).toHaveAttribute(
			'src',
			'assets/images/icon-klarna.svg'
		);
	} );

	it( 'uses 40x40 square icons on the modernized settings screen', () => {
		render(
			<PaymentMethodItemToggleContext.Provider value={ true }>
				<PaymentMethodsList methodIds={ methodIds } />
			</PaymentMethodItemToggleContext.Provider>
		);

		expect( screen.getByAltText( 'Credit / Debit Cards' ) ).toHaveAttribute(
			'src',
			'assets/images/payment-methods/40x40/card.svg'
		);
		expect( screen.getByAltText( 'Klarna' ) ).toHaveAttribute(
			'src',
			'assets/images/payment-methods/40x40/klarna.svg'
		);
	} );
} );
