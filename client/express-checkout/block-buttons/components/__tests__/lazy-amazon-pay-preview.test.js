/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';

describe( 'LazyAmazonPayPreview', () => {
	afterEach( () => {
		jest.resetModules();
		jest.restoreAllMocks();
	} );

	it( 'renders the Amazon Pay placeholder once its chunk loads', async () => {
		const LazyAmazonPayPreview =
			require( '../lazy-amazon-pay-preview' ).default;

		render(
			<LazyAmazonPayPreview
				buttonAttributes={ { height: 55, borderRadius: 8 } }
			/>
		);

		expect(
			await screen.findByRole( 'button', { name: 'Amazon Pay' } )
		).toHaveStyle( { height: '55px' } );
	} );

	it( 'renders nothing, and leaves its siblings alone, when the chunk fails to load', async () => {
		// React logs the caught error; keep the test output clean.
		jest.spyOn( console, 'error' ).mockImplementation( () => {} );
		jest.doMock( '../amazon-pay-preview', () => {
			throw new Error( 'ChunkLoadError: Loading chunk failed.' );
		} );
		const LazyAmazonPayPreview =
			require( '../lazy-amazon-pay-preview' ).default;

		const { container } = render(
			<>
				<button type="button">Other button</button>
				<LazyAmazonPayPreview
					buttonAttributes={ { height: 48, borderRadius: 4 } }
					fallbackHeight={ 48 }
				/>
			</>
		);

		// The loading placeholder goes away once the failed load settles.
		await waitFor( () =>
			expect(
				container.querySelector( 'div[style*="min-height"]' )
			).toBeNull()
		);

		expect( screen.getByText( 'Other button' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Amazon Pay' } )
		).not.toBeInTheDocument();
	} );
} );
