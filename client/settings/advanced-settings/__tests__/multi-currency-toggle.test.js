/** @format **/

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { useMultiCurrency } from 'wcpay/data/settings';
import MultiCurrencyToggle from '../multi-currency-toggle';

jest.mock( 'wcpay/data/settings', () => ( {
	useMultiCurrency: jest.fn(),
} ) );

describe( 'MultiCurrencyToggle', () => {
	beforeEach( () => {
		useMultiCurrency.mockReturnValue( [ true, jest.fn() ] );
	} );

	it( 'renders the component', () => {
		render( <MultiCurrencyToggle /> );

		expect(
			screen.getByRole( 'checkbox', { name: 'Enable Multi-Currency' } )
		).toBeChecked();
	} );

	it.each( [
		[ true, false ],
		[ false, true ],
	] )(
		'updates Multi-Currency from %s to %s when toggling the checkbox',
		async ( isEnabled, nextEnabled ) => {
			const updateIsMultiCurrencyEnabledMock = jest.fn();
			useMultiCurrency.mockReturnValue( [
				isEnabled,
				updateIsMultiCurrencyEnabledMock,
			] );

			render( <MultiCurrencyToggle /> );

			const enableMultiCurrencyCheckbox = screen.getByLabelText(
				'Enable Multi-Currency'
			);

			await userEvent.click( enableMultiCurrencyCheckbox );
			expect( updateIsMultiCurrencyEnabledMock ).toHaveBeenCalledWith(
				nextEnabled
			);
		}
	);
} );
