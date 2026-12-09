/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import CoverLetter from '../cover-letter';

describe( 'CoverLetter', () => {
	const baseProps = {
		value: 'Cover letter text',
		onChange: jest.fn(),
	};

	it( 'renders textarea and print button', () => {
		render( <CoverLetter { ...baseProps } /> );
		expect( screen.getByLabelText( /COVER LETTER/i ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', {
				name: /Preview cover letter ↗/i,
			} )
		).toBeInTheDocument();
	} );

	it( 'calls onChange when textarea changes', () => {
		render( <CoverLetter { ...baseProps } /> );
		const textarea = screen.getByRole( 'textbox' );
		fireEvent.change( textarea, {
			target: { value: 'New text' },
		} );
		expect( baseProps.onChange ).toHaveBeenCalledWith( 'New text' );
	} );

	it( 'renders textarea with value', () => {
		render( <CoverLetter { ...baseProps } /> );
		const textarea = screen.getByLabelText( /COVER LETTER/i );
		expect( textarea ).toHaveValue( 'Cover letter text' );
	} );
} );
