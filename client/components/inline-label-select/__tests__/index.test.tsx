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
import InlineLabelSelect from '..';

interface Item {
	key: string;
	name: string;
	icon?: string;
	hint?: string;
}

const options: Item[] = [
	{
		key: 'EUR',
		name: 'EUR €',
		icon: '💶',
	},
	{
		key: 'JPY',
		name: 'JPY ¥',
		icon: '💴',
		hint: 'Japanese Yen',
	},
	{
		key: 'GBP',
		name: 'GBP £',
		icon: '💷',
		hint: 'British Pound',
	},
];

describe( 'InlineLabelSelect', () => {
	test( 'renders options', async () => {
		render(
			<InlineLabelSelect
				className="onboarding-select-control"
				label="Currency"
				value={ options[ 0 ] }
				options={ options }
			/>
		);

		const toggle = screen.getByRole( 'button', { name: 'Currency' } );
		const label = within( toggle ).getByText( 'Currency', {
			selector: 'label',
		} ) as HTMLLabelElement;
		expect( label.control ).toBe( toggle );
		expect( toggle ).toHaveTextContent( 'EUR €' );
		expect( toggle ).toHaveAttribute( 'aria-haspopup', 'listbox' );
		await user.click( toggle );

		const menu = screen.getByRole( 'listbox', { name: 'Currency' } );
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
		const selected = within( menu ).getByRole( 'option', {
			name: 'EUR €',
			selected: true,
		} );
		expect(
			document.getElementById(
				menu.getAttribute( 'aria-activedescendant' ) ?? ''
			)
		).toBe( selected );
		const choices = within( menu );
		expect( choices.getAllByRole( 'option' ) ).toEqual(
			[ 'EUR €', 'JPY ¥ Japanese Yen', 'GBP £ British Pound' ].map(
				( name ) => choices.getByRole( 'option', { name } )
			)
		);
		expect(
			choices
				.getAllByRole( 'option' )
				.map( ( option ) => option.textContent )
		).toEqual( [ 'EUR €', 'JPY ¥Japanese Yen', 'GBP £British Pound' ] );
	} );

	test( 'renders options with custom children', async () => {
		render(
			<InlineLabelSelect
				className="onboarding-select-control"
				label="Currency"
				options={ options }
				children={ ( item ) => (
					<>
						<span>{ item.icon }</span>
						<span>{ item.name }</span>
					</>
				) }
			/>
		);

		const toggle = screen.getByRole( 'button', { name: 'Currency' } );
		await user.click( toggle );

		const menu = screen.getByRole( 'listbox', { name: 'Currency' } );
		const choices = within( menu );
		expect( choices.getAllByRole( 'option' ) ).toEqual(
			[
				'💶 EUR €',
				'💴 JPY ¥ Japanese Yen',
				'💷 GBP £ British Pound',
			].map( ( name ) => choices.getByRole( 'option', { name } ) )
		);
		expect(
			choices
				.getAllByRole( 'option' )
				.map( ( option ) => option.textContent )
		).toEqual( [
			'💶EUR €',
			'💴JPY ¥Japanese Yen',
			'💷GBP £British Pound',
		] );

		await user.click( toggle );

		expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );
		expect( screen.queryByRole( 'listbox' ) ).not.toBeInTheDocument();
	} );

	test( 'renders with placeholder', async () => {
		render(
			<InlineLabelSelect
				className="onboarding-select-control"
				label="Currency"
				placeholder="Choose a currency"
				options={ options }
			/>
		);

		const toggle = screen.getByRole( 'button', { name: 'Currency' } );
		expect(
			within( toggle ).getByText( 'Choose a currency' )
		).toBeVisible();
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'false' );

		await user.click( toggle );

		const menu = screen.getByRole( 'listbox', { name: 'Currency' } );
		expect( toggle ).toHaveAttribute( 'aria-expanded', 'true' );
		expect(
			within( menu ).queryByRole( 'option', { selected: true } )
		).not.toBeInTheDocument();
	} );
} );
