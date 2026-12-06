/**
 * External dependencies
 */
import React, { useState } from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { TextField, SelectField, GroupedSelectField } from '../fields';

describe( 'Form fields components', () => {
	it( 'renders TextField component with provided props', () => {
		render(
			<TextField
				label="Test Label"
				value="Test Value"
				onChange={ jest.fn() }
			/>
		);
		expect( screen.getByLabelText( 'Test Label' ) ).toHaveValue(
			'Test Value'
		);
	} );

	it( 'selects a different option through the named SelectField', async () => {
		const options = [
			{ key: 'option-1', name: 'Option 1' },
			{ key: 'option-2', name: 'Option 2' },
		];

		const Field = () => {
			const [ value, setValue ] = useState( options[ 0 ] );
			return (
				<SelectField
					label="Test Label"
					options={ options }
					value={ value }
					onChange={ ( { selectedItem } ) =>
						setValue( selectedItem ?? value )
					}
				/>
			);
		};
		render( <Field /> );

		const toggle = screen.getByRole( 'button', { name: 'Test Label' } );
		expect( toggle ).toHaveTextContent( 'Option 1' );
		await userEvent.click( toggle );
		await userEvent.click(
			screen.getByRole( 'option', { name: 'Option 2' } )
		);
		expect( toggle ).toHaveTextContent( 'Option 2' );
	} );

	it( 'selects an option from the group through the named GroupedSelectField', async () => {
		const options = [
			{ key: 'a', name: 'Group A', items: [ 'option-1', 'option-2' ] },
			{ key: 'option-1', name: 'Option 1', group: 'a' },
			{ key: 'option-2', name: 'Option 2', group: 'a' },
		];

		const Field = () => {
			const [ value, setValue ] = useState( options[ 1 ] );
			return (
				<GroupedSelectField
					label="Test Label"
					options={ options }
					value={ value }
					onChange={ ( { selectedItem } ) =>
						setValue( selectedItem ?? value )
					}
				/>
			);
		};
		render( <Field /> );

		const toggle = screen.getByRole( 'button', { name: /^Test Label/ } );
		expect( toggle ).toHaveTextContent( 'Option 1' );
		await userEvent.click( toggle );
		await userEvent.click(
			screen.getByRole( 'option', { name: 'Option 2' } )
		);
		expect( toggle ).toHaveTextContent( 'Option 2' );
	} );

	it( 'renders TextField component with error', () => {
		render(
			<TextField
				label="Test Label"
				value="Test Value"
				error="Test Error"
				onChange={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'Test Error' ) ).toBeInTheDocument();
	} );
} );
