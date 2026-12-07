/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import MissingOrderNotice from '..';
import { Charge } from 'wcpay/types/charges';

describe( 'MissingOrderNotice', () => {
	test( 'offers to refund a loaded orderless charge', () => {
		const onRefund = jest.fn();
		render(
			<MissingOrderNotice
				charge={ { refunded: false } as Charge }
				isLoading={ false }
				onButtonClick={ onRefund }
			/>
		);

		userEvent.click( screen.getByRole( 'button', { name: 'Refund' } ) );
		expect( onRefund ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'does not offer a refund while the charge is loading', () => {
		render(
			<MissingOrderNotice
				charge={ { refunded: false } as Charge }
				isLoading={ true }
				onButtonClick={ jest.fn() }
			/>
		);
		expect(
			screen.queryByRole( 'button', { name: 'Refund' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByText( /This transaction is not connected to order/ )
		).not.toBeInTheDocument();
	} );
} );
