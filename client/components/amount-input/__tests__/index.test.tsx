/**
 * External dependencies
 */
import React, { useState } from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import AmountInput from '..';

const ControlledAmount = () => {
	const [ value, setValue ] = useState( '' );
	return (
		<>
			<AmountInput value={ value } onChange={ setValue } />
			<output aria-label="Accepted amount">{ value }</output>
		</>
	);
};

describe( 'Amount input', () => {
	test( 'shows the currency prefix and describes the amount input', () => {
		render(
			<AmountInput prefix="$" value="" help="Enter an amount in USD." />
		);
		expect( screen.getByText( '$' ) ).toBeVisible();
		expect( screen.getByText( 'Enter an amount in USD.' ) ).toBeVisible();
		expect( screen.getByRole( 'textbox' ) ).toHaveAccessibleDescription(
			'Enter an amount in USD. $'
		);
	} );

	test( 'sets the id of the input', () => {
		render( <AmountInput value="" id="test_id" /> );
		expect( screen.getByRole( 'textbox' ) ).toHaveAttribute(
			'id',
			'test_id'
		);
	} );

	test( 'sets the placeholder of the input', () => {
		render( <AmountInput value="" placeholder="Enter an amount" /> );
		expect( screen.getByRole( 'textbox' ) ).toHaveAttribute(
			'placeholder',
			'Enter an amount'
		);
	} );

	test( 'sets the value of the input', () => {
		render( <AmountInput value="1234" /> );
		expect( screen.getByRole( 'textbox' ) ).toHaveValue( '1234' );
	} );

	test( 'sets a float value to the input', async () => {
		render( <ControlledAmount /> );
		const input = screen.getByRole( 'textbox' );
		await userEvent.type( input, '123.45' );
		expect( input ).toHaveValue( '123.45' );
		expect(
			screen.getByRole( 'status', { name: 'Accepted amount' } )
		).toHaveTextContent( /^123\.45$/ );
	} );

	test( 'rejects letters and extra decimal separators as the amount is typed', async () => {
		render( <ControlledAmount /> );
		const input = screen.getByRole( 'textbox' );
		await userEvent.type( input, 'a.123.123.323.v+' );
		expect( input ).toHaveValue( '123.123323' );
		expect(
			screen.getByRole( 'status', { name: 'Accepted amount' } )
		).toHaveTextContent( /^123\.123323$/ );
	} );
} );
