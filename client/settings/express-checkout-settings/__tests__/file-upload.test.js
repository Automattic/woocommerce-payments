/** @format */

/**
 * External dependencies
 */
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { useDispatch } from '@wordpress/data';

/**
 * Internal dependencies
 */
import WooPayFileUpload from '../file-upload';

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useDispatch: jest.fn(),
	} )
);

describe( 'WooPayFileUpload', () => {
	let createErrorNotice;

	beforeEach( () => {
		createErrorNotice = jest.fn();
		useDispatch.mockReturnValue( { createErrorNotice } );
		apiFetch.mockReset();
		speak.mockReset();
		global.wcpaySettings = {
			restUrl: 'http://example.com/wp-json/',
		};
	} );

	it( 'should render replace and delete button with file', () => {
		const { container } = render(
			<WooPayFileUpload
				fieldKey="test"
				label="test"
				accept="image/png"
				disabled={ false }
				purpose="branding_logo"
				fileID="123"
			/>
		);

		expect(
			container
				.querySelector( '.woopay-settings__update-store-logo' )
				.classList.contains( 'has-file' )
		).toBe( true );

		expect(
			screen.queryByRole( 'button', { name: 'Replace' } )
		).toBeInTheDocument();

		expect(
			screen.queryByRole( 'button', { name: 'Remove file' } )
		).toBeInTheDocument();
	} );

	it( 'should not render replace and delete button without file', () => {
		const { container } = render(
			<WooPayFileUpload
				fieldKey="test"
				label="test"
				accept="image/png"
				disabled={ false }
				purpose="branding_logo"
				fileID={ null }
			/>
		);

		expect(
			container
				.querySelector( '.woopay-settings__update-store-logo' )
				.classList.contains( 'has-file' )
		).toBe( false );

		expect(
			screen.queryByText( 'Upload custom logo' )
		).toBeInTheDocument();

		expect(
			screen.queryByRole( 'button', { name: 'Replace' } )
		).not.toBeInTheDocument();

		expect(
			screen.queryByRole( 'button', { name: 'Remove file' } )
		).not.toBeInTheDocument();
	} );

	it( 'shows an inline error on oversized files without uploading and clears it on a valid file', async () => {
		apiFetch.mockResolvedValue( { id: 'file_valid' } );
		const updateFileID = jest.fn();

		const { container } = render(
			<WooPayFileUpload
				fieldKey="woopay-store-logo"
				label="Checkout logo"
				accept="image/png, image/jpeg"
				disabled={ false }
				purpose="business_logo"
				fileID=""
				updateFileID={ updateFileID }
			/>
		);

		const fileInput = container.querySelector( 'input[type="file"]' );
		const oversizedFile = new File(
			[ new Uint8Array( 510001 ) ],
			'large.png',
			{ type: 'image/png' }
		);
		fireEvent.change( fileInput, { target: { files: [ oversizedFile ] } } );

		expect(
			screen.getByText(
				'The file you have attached is exceeding the maximum limit.'
			)
		).toBeInTheDocument();
		expect( speak ).toHaveBeenCalledWith(
			'The file you have attached is exceeding the maximum limit.',
			'assertive'
		);
		expect( createErrorNotice ).toHaveBeenCalledWith(
			'The file you have attached is exceeding the maximum limit.',
			{ speak: false }
		);
		expect( apiFetch ).not.toHaveBeenCalled();

		const validFile = new File( [ new Uint8Array( 100 ) ], 'small.png', {
			type: 'image/png',
		} );
		fireEvent.change( fileInput, { target: { files: [ validFile ] } } );

		expect(
			screen.queryByText(
				'The file you have attached is exceeding the maximum limit.'
			)
		).not.toBeInTheDocument();
		await waitFor( () =>
			expect( updateFileID ).toHaveBeenCalledWith( 'file_valid' )
		);
	} );

	it( 'keeps the saved logo preview on oversized replacement and speaks server errors', async () => {
		apiFetch.mockRejectedValueOnce( {
			message: 'Unsupported image type.',
		} );
		const updateFileID = jest.fn();

		const { container } = render(
			<WooPayFileUpload
				fieldKey="woopay-store-logo"
				label="Checkout logo"
				accept="image/png, image/jpeg"
				disabled={ false }
				purpose="business_logo"
				fileID="file_saved"
				updateFileID={ updateFileID }
			/>
		);

		const fileInput = container.querySelector( 'input[type="file"]' );
		const oversizedFile = new File(
			[ new Uint8Array( 510001 ) ],
			'large.png',
			{ type: 'image/png' }
		);
		fireEvent.change( fileInput, { target: { files: [ oversizedFile ] } } );

		expect(
			screen.getByText(
				'The file you have attached is exceeding the maximum limit.'
			)
		).toBeInTheDocument();
		expect(
			container.querySelector( 'img[src*="file_saved"]' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Replace' } )
		).toBeInTheDocument();
		expect( updateFileID ).not.toHaveBeenCalled();

		const validFile = new File( [ new Uint8Array( 100 ) ], 'bad.png', {
			type: 'image/png',
		} );
		fireEvent.change( fileInput, { target: { files: [ validFile ] } } );

		await waitFor( () =>
			expect(
				screen.getByText( 'Unsupported image type.' )
			).toBeInTheDocument()
		);
		expect( speak ).toHaveBeenCalledWith(
			'Unsupported image type.',
			'assertive'
		);
		expect( createErrorNotice ).toHaveBeenCalledWith(
			'Unsupported image type.',
			{ speak: false }
		);
	} );
} );
