/** @format **/

/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { CopyButton } from '..';

describe( 'CopyButton', () => {
	it( 'renders the button correctly', () => {
		render(
			<CopyButton
				textToCopy="test_bank_reference_id"
				label="Copy bank reference ID to clipboard"
			/>
		);

		const button = screen.getByRole( 'button', {
			name: 'Copy bank reference ID to clipboard',
		} );
		expect( button ).toHaveAttribute( 'title', 'Copy to clipboard' );
		expect( button ).toHaveAttribute( 'type', 'button' );
		expect( button ).not.toHaveClass( 'state--copied' );
	} );

	describe( 'when the button is clicked', () => {
		it( 'copies the text to the clipboard and shows copied state', async () => {
			render(
				<CopyButton
					textToCopy="test_bank_reference_id"
					label="Copy bank reference ID to clipboard"
				/>
			);

			const button = screen.getByRole( 'button', {
				name: 'Copy bank reference ID to clipboard',
			} );
			const originalClipboard = Object.getOwnPropertyDescriptor(
				navigator,
				'clipboard'
			);
			const writeText = jest.fn().mockResolvedValueOnce( undefined );
			Object.defineProperty( navigator, 'clipboard', {
				configurable: true,
				value: { writeText },
			} );
			try {
				await userEvent.click( button );
				expect( writeText ).toHaveBeenCalledWith(
					'test_bank_reference_id'
				);
				expect( button ).toHaveClass( 'state--copied' );
				fireEvent.animationEnd( button );
				expect( button ).not.toHaveClass( 'state--copied' );
			} finally {
				if ( originalClipboard ) {
					Object.defineProperty(
						navigator,
						'clipboard',
						originalClipboard
					);
				} else {
					Reflect.deleteProperty( navigator, 'clipboard' );
				}
			}
		} );
	} );
} );
