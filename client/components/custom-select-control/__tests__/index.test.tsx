/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import user from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import CustomSelectControl from '..';

interface Item {
	key: string;
	name: string;
	icon: string;
}

const options = [
	{
		key: 'pineapple',
		name: 'Pineapple',
		icon: '🍍',
	},
	{
		key: 'mango',
		name: 'Mango',
		icon: '🥭',
	},
	{
		key: 'orange',
		name: 'Orange',
		icon: '🍊',
	},
];

function renderCustomSelectControl(
	placeholder?: string,
	children?: ( item: Item ) => JSX.Element
) {
	render(
		<CustomSelectControl
			className="onboarding-select-control"
			label="Favourite fruit"
			value={ placeholder ? undefined : options[ 0 ] }
			placeholder={ placeholder }
			options={ options }
			children={ children }
		/>
	);
	return screen.getByRole( 'button', { name: 'Favourite fruit' } );
}

describe( 'CustomSelectControl', () => {
	test( 'renders options', async () => {
		const toggle = renderCustomSelectControl();
		const label = screen.getByText( 'Favourite fruit', {
			selector: 'label',
		} ) as HTMLLabelElement;
		expect( label.control ).toBe( toggle );
		expect( toggle ).toHaveTextContent( 'Pineapple' );
		expect( toggle ).toHaveAttribute( 'aria-haspopup', 'listbox' );
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );

		await user.click( toggle );

		const menu = screen.getByRole( 'listbox', { name: 'Favourite fruit' } );
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
		const selected = within( menu ).getByRole( 'option', {
			name: 'Pineapple',
			selected: true,
		} );
		expect(
			document.getElementById(
				menu.getAttribute( 'aria-activedescendant' ) ?? ''
			)
		).toBe( selected );
		const choices = within( menu );
		expect( choices.getAllByRole( 'option' ) ).toEqual(
			[ 'Pineapple', 'Mango', 'Orange' ].map( ( name ) =>
				choices.getByRole( 'option', { name } )
			)
		);
		expect(
			choices
				.getAllByRole( 'option' )
				.map( ( option ) => option.textContent )
		).toEqual( [ 'Pineapple', 'Mango', 'Orange' ] );
	} );

	test( 'renders options with custom children', async () => {
		const toggle = renderCustomSelectControl( undefined, ( item ) => (
			<>
				<span>{ item.icon }</span>
				<span>{ item.name }</span>
			</>
		) );
		await user.click( toggle );

		const menu = screen.getByRole( 'listbox', { name: 'Favourite fruit' } );
		const choices = within( menu );
		expect( choices.getAllByRole( 'option' ) ).toEqual(
			[ '🍍 Pineapple', '🥭 Mango', '🍊 Orange' ].map( ( name ) =>
				choices.getByRole( 'option', { name } )
			)
		);
		expect(
			choices
				.getAllByRole( 'option' )
				.map( ( option ) => option.textContent )
		).toEqual( [ '🍍Pineapple', '🥭Mango', '🍊Orange' ] );
	} );

	test( 'renders with placeholder', () => {
		const toggle = renderCustomSelectControl(
			'Which fruit do you like best?'
		);

		expect( toggle ).toHaveTextContent( 'Which fruit do you like best?' );
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
	} );
} );
