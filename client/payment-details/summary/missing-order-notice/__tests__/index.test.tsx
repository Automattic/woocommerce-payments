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
	test( 'offers a refund until the orderless charge is refunded', async () => {
		const onRefund = jest.fn();
		const { rerender } = render(
			<MissingOrderNotice
				charge={ { refunded: false } as Charge }
				isLoading={ false }
				onButtonClick={ onRefund }
			/>
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Refund' } )
		);

		expect( onRefund ).toHaveBeenCalledTimes( 1 );

		rerender(
			<MissingOrderNotice
				charge={ { refunded: true } as Charge }
				isLoading={ false }
				onButtonClick={ onRefund }
			/>
		);

		expect(
			screen.getByText(
				'This transaction is not connected to order. It has been refunded and is not a subject for disputes.'
			)
		).toBeVisible();
		expect(
			screen.queryByRole( 'button', { name: 'Refund' } )
		).not.toBeInTheDocument();
	} );

	test( 'signals loading while the refund action is unavailable', () => {
		const { container } = render(
			<MissingOrderNotice
				charge={ { refunded: false } as Charge }
				isLoading={ true }
				onButtonClick={ jest.fn() }
			/>
		);
		expect(
			container.querySelector( '[aria-busy="true"]' )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Refund' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByText( /This transaction is not connected to order/ )
		).not.toBeInTheDocument();
	} );
} );
