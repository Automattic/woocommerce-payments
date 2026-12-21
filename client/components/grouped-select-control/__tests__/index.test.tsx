/**
 * External Dependencies
 */
import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal Dependencies
 */
import GroupedSelectControl, { GroupedSelectControlProps } from '..';

// fireEvent.change, not userEvent.type: under React 19, typing into the
// search box can log an un-awaited act() console error, which fails the test.
const openAndSearch = async ( searchText: string ) => {
	await userEvent.click( screen.getByRole( 'button' ) );
	fireEvent.change( screen.getByRole( 'combobox' ), {
		target: { value: searchText },
	} );
};

describe( 'Grouped Select Control', () => {
	const onChange = jest.fn();

	const options = [
		{ key: 'g1', name: 'Group 1', items: [ 'o1', 'o2' ] },
		{ key: 'o1', name: 'Option 1', group: 'g1' },
		{ key: 'o2', name: 'Option 2', group: 'g1' },
		{ key: 'g2', name: 'Group 2', items: [ 'o3', 'o4' ] },
		{ key: 'o3', name: 'Option 3', group: 'g2' },
		{ key: 'o4', name: 'Option 4', group: 'g2' },
		{ key: 'g3', name: 'Group 3', items: [ 'o5' ] },
		{
			key: 'o5',
			name: 'Option 5',
			group: 'g3',
			context: 'z',
		},
	];

	const renderControl = (
		props?: Partial< GroupedSelectControlProps< ( typeof options )[ 1 ] > >
	) =>
		render(
			<GroupedSelectControl
				{ ...props }
				label="Group select"
				options={ options }
				onChange={ onChange }
			/>
		);

	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'renders with minimum required props', () => {
		renderControl();

		const select = screen.getByRole( 'button', { name: 'Group select' } );

		expect( select ).toBeInTheDocument();
	} );

	it( 'renders with placeholder', () => {
		renderControl( { placeholder: 'Select an option' } );

		const select = screen.getByRole( 'button' );

		expect( select ).toHaveTextContent( 'Select an option' );
	} );

	it( 'renders selected option instead of placeholder', () => {
		renderControl( {
			value: options[ 1 ],
			placeholder: 'Select an option',
		} );

		const select = screen.getByRole( 'button' );

		expect( select ).toHaveTextContent( 'Option 1' );
	} );

	it( 'shows only the first group options', async () => {
		renderControl();

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );

		expect( screen.getByText( 'Option 1' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Option 3' ) ).not.toBeInTheDocument();
	} );

	it( 'toggles group visibility on click', async () => {
		renderControl();

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );

		const group1 = screen.getByRole( 'option', { name: 'Group 1' } );
		const group2 = screen.getByRole( 'option', { name: 'Group 2' } );

		expect( screen.getByText( 'Option 1' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Option 3' ) ).not.toBeInTheDocument();

		await userEvent.click( group1 );
		expect( screen.queryByText( 'Option 1' ) ).not.toBeInTheDocument();

		await userEvent.click( group2 );
		expect( screen.getByText( 'Option 3' ) ).toBeInTheDocument();
	} );

	it( 'calls onChange callback when an option is selected', async () => {
		renderControl();

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );

		const option = screen.getByRole( 'option', { name: 'Option 1' } );
		await userEvent.click( option );

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( {
				selectedItem: options[ 1 ],
			} )
		);
	} );

	it( 'filters options by name', async () => {
		renderControl( { searchable: true } );

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );

		const input = screen.getByRole( 'combobox' );

		fireEvent.change( input, { target: { value: '1' } } );
		expect( screen.getByText( 'Option 1' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Option 2' ) ).not.toBeInTheDocument();
	} );

	it( 'filters options by context', async () => {
		renderControl( { searchable: true } );

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );

		const input = screen.getByRole( 'combobox' );

		fireEvent.change( input, { target: { value: 'z' } } );
		expect( screen.queryByText( 'Option 1' ) ).not.toBeInTheDocument();
		expect( screen.getByText( 'Option 5' ) ).toBeInTheDocument();
	} );

	it( 'shows matching groups as headings instead of options while searching', async () => {
		renderControl( { searchable: true } );

		await openAndSearch( 'Option 1' );

		expect( screen.getByText( 'Group 1' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'option', { name: 'Group 1' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toHaveAccessibleDescription( 'Group 1' );
	} );

	it( 'skips group headings when navigating search results with the keyboard', async () => {
		renderControl( { searchable: true } );

		await openAndSearch( 'Option' );
		await userEvent.keyboard( '{ArrowDown}' );

		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toHaveClass( 'is-highlighted' );

		await userEvent.keyboard( '{ArrowDown}{ArrowDown}' );

		const highlighted = screen.getByRole( 'option', { name: 'Option 3' } );
		expect( highlighted ).toHaveClass( 'is-highlighted' );
		expect( screen.getByRole( 'combobox' ) ).toHaveAttribute(
			'aria-activedescendant',
			highlighted.id
		);

		await userEvent.keyboard( '{Enter}' );

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( {
				selectedItem: options[ 4 ],
			} )
		);
	} );

	it( 'returns focus to the field after picking an option from the search results', async () => {
		renderControl( { searchable: true } );

		await openAndSearch( 'Option' );
		await userEvent.keyboard( '{ArrowDown}{Enter}' );

		expect( screen.getByRole( 'button' ) ).toHaveFocus();
	} );

	it( 'returns focus to the field when the menu is closed with Escape', async () => {
		renderControl( { searchable: true } );

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );
		await userEvent.keyboard( '{Escape}' );

		expect( select ).toHaveFocus();
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'returns focus to the field after clicking an option', async () => {
		renderControl( { searchable: true } );

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );
		await userEvent.click(
			screen.getByRole( 'option', { name: 'Option 1' } )
		);

		expect( select ).toHaveFocus();
	} );

	// Safari doesn't focus a button on click, so closing the menu from the
	// field would otherwise leave focus on the page body. fireEvent.click
	// clicks without moving focus, as Safari does.
	it( 'returns focus to the field when the menu is closed by clicking the field', async () => {
		renderControl( { searchable: true } );

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );
		fireEvent.click( select );

		expect( screen.queryByRole( 'combobox' ) ).not.toBeInTheDocument();
		expect( select ).toHaveFocus();
	} );

	it( 'leaves focus on the element clicked outside the open menu', async () => {
		render(
			<>
				<GroupedSelectControl
					label="Group select"
					options={ options }
					onChange={ onChange }
					searchable
				/>
				<input aria-label="Other field" />
			</>
		);

		await userEvent.click( screen.getByRole( 'button' ) );
		const otherField = screen.getByRole( 'textbox', {
			name: 'Other field',
		} );
		await userEvent.click( otherField );

		expect( screen.queryByRole( 'combobox' ) ).not.toBeInTheDocument();
		expect( otherField ).toHaveFocus();
	} );

	it( 'selects the clicked option among duplicate names in search results', async () => {
		const duplicateOptions = [
			{ key: 'g1', name: 'Group 1', items: [ 'g1__shared' ] },
			{ key: 'g1__shared', name: 'Shared', group: 'g1' },
			{ key: 'g2', name: 'Group 2', items: [ 'g2__shared' ] },
			{ key: 'g2__shared', name: 'Shared', group: 'g2' },
		];
		render(
			<GroupedSelectControl
				label="Group select"
				options={ duplicateOptions }
				onChange={ onChange }
				searchable
			/>
		);

		await openAndSearch( 'Shared' );
		const [ firstShared, secondShared ] = screen.getAllByRole( 'option', {
			name: 'Shared',
		} );

		expect( firstShared ).toHaveAccessibleDescription( 'Group 1' );
		expect( secondShared ).toHaveAccessibleDescription( 'Group 2' );

		await userEvent.click( secondShared );

		expect( onChange ).toHaveBeenCalledWith(
			expect.objectContaining( {
				selectedItem: duplicateOptions[ 3 ],
			} )
		);
	} );

	it( 'keeps the highlight on the selected option when a search changes the list', async () => {
		renderControl( { searchable: true, value: options[ 1 ] } );

		await openAndSearch( 'Option' );

		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toHaveClass( 'is-highlighted' );

		await userEvent.keyboard( '{Enter}' );

		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'drops a highlight left over from browsing when a search changes the list', async () => {
		renderControl( { searchable: true } );

		await userEvent.click( screen.getByRole( 'button' ) );
		await userEvent.keyboard( '{ArrowDown}{ArrowDown}{ArrowDown}' );
		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'Option' },
		} );

		expect(
			screen
				.queryAllByRole( 'option' )
				.filter( ( option ) =>
					option.classList.contains( 'is-highlighted' )
				)
		).toHaveLength( 0 );
	} );

	it( 'ignores clicks on group headings while searching', async () => {
		renderControl( { searchable: true } );

		await openAndSearch( 'Option' );
		await userEvent.click( screen.getByText( 'Group 1' ) );

		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'option', { name: 'Option 1' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Option 2' } )
		).toBeInTheDocument();
	} );

	it( 'exposes the search field as a combobox that tracks the highlighted option', async () => {
		renderControl( { searchable: true } );

		await userEvent.click( screen.getByRole( 'button' ) );

		const input = screen.getByRole( 'combobox', { name: 'Group select' } );
		expect( input ).toHaveAttribute(
			'aria-controls',
			screen.getByRole( 'listbox' ).id
		);
		expect( input ).not.toHaveAttribute( 'aria-activedescendant' );

		fireEvent.change( input, { target: { value: 'Option 1' } } );
		await userEvent.keyboard( '{ArrowDown}' );

		expect( input ).toHaveAttribute(
			'aria-activedescendant',
			screen.getByRole( 'option', { name: 'Option 1' } ).id
		);
	} );

	it( 'restores visibility state after clearing search', async () => {
		renderControl( { searchable: true } );

		const select = screen.getByRole( 'button' );
		await userEvent.click( select );

		const group1 = screen.getByRole( 'option', { name: 'Group 1' } );
		const group2 = screen.getByRole( 'option', { name: 'Group 2' } );
		await userEvent.click( group1 );
		await userEvent.click( group2 );
		expect( screen.queryByText( 'Option 1' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Option 3' ) ).toBeInTheDocument();

		const input = screen.getByRole( 'combobox' );
		fireEvent.change( input, { target: { value: 'z' } } );
		expect( screen.queryByText( 'Option 5' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Option 3' ) ).not.toBeInTheDocument();

		fireEvent.change( input, { target: { value: '' } } );

		expect( screen.queryByText( 'Option 5' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Option 3' ) ).toBeInTheDocument();
	} );
} );
