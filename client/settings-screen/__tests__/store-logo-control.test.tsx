/**
 * External dependencies
 */
import React, { useState } from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { recordEvent } from 'tracks';

/**
 * Internal dependencies
 */
import { StoreLogoControl } from '../store-logo-control';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( 'tracks', () => ( { recordEvent: jest.fn() } ) );

const mockApiFetch = apiFetch as unknown as jest.Mock;

const savedLogoId = 'file_saved';
const newLogoId = 'file_new';

type Request = {
	path: string;
	method?: string;
	body?: FormData;
	signal?: AbortSignal;
};

/** Holds each upload request open until the test settles it. */
const uploads: {
	path: string;
	body?: FormData;
	signal?: AbortSignal;
	resolve: ( value: unknown ) => void;
	reject: ( error: unknown ) => void;
}[] = [];

const createFile = ( name: string, type: string, size = 2048 ) =>
	new File( [ 'x'.repeat( size ) ], name, { type } );

const getFileInput = ( container: HTMLElement ) =>
	container.querySelector( 'input[type="file"]' ) as HTMLInputElement;

const renderControl = ( initialLogoId = '' ) => {
	const onChange = jest.fn();
	const Field = () => {
		const [ data, setData ] = useState< Record< string, unknown > >( {
			woopay_store_logo: initialLogoId,
		} );
		return (
			<StoreLogoControl
				data={ data }
				onChange={ ( edits ) => {
					onChange( edits );
					setData( ( current ) => ( { ...current, ...edits } ) );
				} }
			/>
		);
	};
	const { container, unmount } = render( <Field /> );
	return { container, onChange, unmount };
};

/** A field in a form that ignores edits while the settings save, as the sub-page form does. */
const SavingField = ( {
	initialLogoId,
	isSaving,
	onChange,
}: {
	initialLogoId: string;
	isSaving: boolean;
	onChange: jest.Mock;
} ) => {
	const [ data, setData ] = useState< Record< string, unknown > >( {
		woopay_store_logo: initialLogoId,
	} );
	return (
		<StoreLogoControl
			data={ data }
			onChange={ ( edits ) => {
				if ( ! isSaving ) {
					onChange( edits );
					setData( ( current ) => ( { ...current, ...edits } ) );
				}
			} }
		/>
	);
};

const settleUpload = async ( index: number, value: unknown ) => {
	await act( async () => {
		uploads[ index ].resolve( value );
	} );
};

const failUpload = async ( index: number, error: unknown ) => {
	await act( async () => {
		uploads[ index ].reject( error );
	} );
};

describe( 'StoreLogoControl', () => {
	beforeEach( () => {
		uploads.length = 0;
		Object.assign( global, {
			wpApiSettings: {
				root: 'https://example.com/wp-json/',
				nonce: 'nonce',
			},
		} );
		URL.createObjectURL = jest.fn( () => 'blob:logo' );
		URL.revokeObjectURL = jest.fn();
		mockApiFetch.mockImplementation( ( request: Request ) => {
			if ( request.method === 'post' ) {
				return new Promise< unknown >( ( resolve, reject ) => {
					uploads.push( {
						path: request.path,
						body: request.body,
						signal: request.signal,
						resolve,
						reject,
					} );
				} );
			}
			if ( request.path.endsWith( '/details' ) ) {
				return Promise.resolve( {
					id: savedLogoId,
					filename: 'saved-logo.png',
					type: 'png',
					size: 12288,
				} );
			}
			return Promise.reject( new Error( 'Unexpected request' ) );
		} );
	} );

	afterEach( () => {
		jest.clearAllMocks();
		document.documentElement.lang = '';
	} );

	it( 'shows the saved logo with its name, type and size', async () => {
		renderControl( savedLogoId );

		const button = await screen.findByRole( 'button', {
			name: /^Replace\s*saved-logo\.png/,
		} );

		expect( button ).toHaveTextContent( 'PNG · 12 KB' );
		expect( button.querySelector( 'img' ) ).toHaveAttribute(
			'src',
			'https://example.com/wp-json/wc/v3/payments/file/file_saved?_wpnonce=nonce'
		);
		expect( mockApiFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/payments/file/file_saved/details',
		} );
		expect(
			screen.getByRole( 'button', {
				name: 'Remove \u2068saved-logo.png\u2069',
			} )
		).toBeInTheDocument();
	} );

	it( 'names the saved logo generically when its details are unavailable', async () => {
		mockApiFetch.mockImplementation( () =>
			Promise.reject( new Error( 'Not found' ) )
		);

		renderControl( savedLogoId );

		const button = await screen.findByRole( 'button', {
			name: /^Replace\s*Current logo/,
		} );
		// The thumbnail doesn't need the details.
		expect( button.querySelector( 'img' ) ).toHaveAttribute(
			'src',
			'https://example.com/wp-json/wc/v3/payments/file/file_saved?_wpnonce=nonce'
		);
		expect(
			screen.getByRole( 'button', { name: 'Remove logo' } )
		).toBeInTheDocument();
	} );

	it( 'names the saved logo generically when its details have an unexpected shape', async () => {
		mockApiFetch.mockImplementation( () =>
			Promise.resolve( { id: savedLogoId, filename: 42 } )
		);

		renderControl( savedLogoId );

		expect(
			await screen.findByRole( 'button', {
				name: /^Replace\s*Current logo/,
			} )
		).toBeInTheDocument();
	} );

	it( 'uploads a chosen image and saves its ID', async () => {
		const { container, onChange } = renderControl();

		userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);

		expect( uploads ).toHaveLength( 1 );
		expect( uploads[ 0 ].path ).toBe( '/wc/v3/payments/file' );
		expect( uploads[ 0 ].body?.get( 'purpose' ) ).toBe( 'business_logo' );
		expect( ( uploads[ 0 ].body?.get( 'file' ) as File ).name ).toBe(
			'new-logo.png'
		);
		expect(
			screen.getByRole( 'progressbar', {
				name: 'Uploading new-logo.png',
			} )
		).toBeInTheDocument();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_merchant_settings_file_upload_started',
			{ type: 'woopay-store-logo' }
		);

		await settleUpload( 0, {
			id: newLogoId,
			filename: 'new-logo.png',
			type: 'png',
			size: 2048,
		} );

		expect( onChange ).toHaveBeenCalledWith( {
			woopay_store_logo: 'file_new',
		} );
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*new-logo\.png/ } )
		).toHaveTextContent( 'PNG · 2 KB · Uploaded' );
		expect( screen.queryByRole( 'progressbar' ) ).not.toBeInTheDocument();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_merchant_settings_file_upload_success',
			{ type: 'woopay-store-logo' }
		);
		expect( speak ).toHaveBeenLastCalledWith( 'new-logo.png uploaded.' );
	} );

	it( 'rejects a file that is not a PNG or JPG image and keeps the saved logo', async () => {
		const { container, onChange } = renderControl( savedLogoId );
		await screen.findByRole( 'button', {
			name: /^Replace\s*saved-logo\.png/,
		} );

		userEvent.upload(
			getFileInput( container ),
			createFile( 'logo.gif', 'image/gif' )
		);

		expect(
			screen.getByText(
				'Couldn’t use \u2068logo.gif\u2069. Choose a PNG or JPG image.'
			)
		).toBeInTheDocument();
		expect( uploads ).toHaveLength( 0 );
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*saved-logo\.png/ } )
		).toHaveAccessibleDescription(
			expect.stringContaining( 'Couldn’t use' )
		);
	} );

	it( 'rejects an image that is too large and keeps the saved logo', async () => {
		const { container, onChange } = renderControl( savedLogoId );
		await screen.findByRole( 'button', {
			name: /^Replace\s*saved-logo\.png/,
		} );

		userEvent.upload(
			getFileInput( container ),
			createFile( 'big-logo.png', 'image/png', 510001 )
		);

		expect(
			screen.getByText(
				'Couldn’t use \u2068big-logo.png\u2069. Choose an image of 498 KB or less.'
			)
		).toBeInTheDocument();
		expect( uploads ).toHaveLength( 0 );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'keeps the saved logo when an upload fails, and retries it', async () => {
		const { container, onChange } = renderControl( savedLogoId );
		await screen.findByRole( 'button', {
			name: /^Replace\s*saved-logo\.png/,
		} );

		userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);
		// A REST error arrives as a plain object, and its message can contain HTML.
		await failUpload( 0, {
			code: 'wcpay_file_upload_failed',
			message: 'The file is <strong>not</strong> a valid image.',
		} );

		expect( screen.getByText( 'Couldn’t upload' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'The file is not a valid image.' )
		).toBeInTheDocument();
		expect( speak ).toHaveBeenLastCalledWith(
			'Couldn’t upload new-logo.png. The file is not a valid image. Select “Retry” to try again.'
		);
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*saved-logo\.png/ } )
		).toBeInTheDocument();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_merchant_settings_upload_failed',
			{ message: 'The file is <strong>not</strong> a valid image.' }
		);

		// The saved logo keeps its own remove button, so the failed upload's one says what it does.
		expect(
			screen.getByRole( 'button', {
				name: 'Dismiss failed upload of \u2068new-logo.png\u2069',
			} )
		).toBeInTheDocument();

		userEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );

		expect( uploads ).toHaveLength( 2 );
		expect(
			screen.queryByText( 'The file is not a valid image.' )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', {
				name: 'Cancel upload of \u2068new-logo.png\u2069',
			} )
		).toHaveFocus();

		await settleUpload( 1, { id: newLogoId, filename: 'new-logo.png' } );

		expect( onChange ).toHaveBeenCalledWith( {
			woopay_store_logo: 'file_new',
		} );
		// The row that had focus goes away, so focus moves to the picker button.
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*new-logo\.png/ } )
		).toHaveFocus();
	} );

	it( 'cancels an upload without changing the logo', async () => {
		const { container, onChange } = renderControl();

		userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);
		userEvent.click(
			screen.getByRole( 'button', {
				name: 'Cancel upload of \u2068new-logo.png\u2069',
			} )
		);

		expect( uploads[ 0 ].signal?.aborted ).toBe( true );
		expect(
			screen.getByRole( 'button', { name: 'Add a logo' } )
		).toHaveFocus();

		// An abort while the response is read arrives as `invalid_json`, not as an `AbortError`.
		await act( async () => {
			uploads[ 0 ].reject( {
				code: 'invalid_json',
				message: 'The response is not a valid JSON response.',
			} );
		} );

		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.queryByText( 'Couldn’t upload' )
		).not.toBeInTheDocument();
		expect( recordEvent ).not.toHaveBeenCalledWith(
			'wcpay_merchant_settings_upload_failed',
			expect.anything()
		);
	} );

	it( 'formats the file size in the admin language', async () => {
		document.documentElement.lang = 'de-DE';
		mockApiFetch.mockImplementation( () =>
			Promise.resolve( {
				id: savedLogoId,
				filename: 'saved-logo.png',
				type: 'png',
				size: 1536,
			} )
		);

		renderControl( savedLogoId );

		expect(
			await screen.findByRole( 'button', {
				name: /^Replace\s*saved-logo\.png/,
			} )
		).toHaveTextContent( 'PNG · 1,5 KB' );
	} );

	it( 'saves an upload that finishes while the settings save', async () => {
		const onChange = jest.fn();
		const { container, rerender } = render(
			<SavingField initialLogoId="" isSaving onChange={ onChange } />
		);

		userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);
		await settleUpload( 0, { id: newLogoId, filename: 'new-logo.png' } );

		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*new-logo\.png/ } )
		).toBeInTheDocument();

		rerender(
			<SavingField
				initialLogoId=""
				isSaving={ false }
				onChange={ onChange }
			/>
		);

		expect( onChange ).toHaveBeenCalledWith( {
			woopay_store_logo: 'file_new',
		} );
	} );

	it( 'removes the logo once the running save finishes', async () => {
		const onChange = jest.fn();
		const { rerender } = render(
			<SavingField
				initialLogoId={ savedLogoId }
				isSaving
				onChange={ onChange }
			/>
		);

		userEvent.click(
			await screen.findByRole( 'button', {
				name: 'Remove \u2068saved-logo.png\u2069',
			} )
		);

		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'Add a logo' } )
		).toHaveFocus();

		rerender(
			<SavingField
				initialLogoId={ savedLogoId }
				isSaving={ false }
				onChange={ onChange }
			/>
		);

		expect( onChange ).toHaveBeenCalledWith( { woopay_store_logo: '' } );
		expect(
			screen.getByRole( 'button', { name: 'Add a logo' } )
		).toBeInTheDocument();
	} );

	it( 'removes the logo and moves focus to the picker button', async () => {
		const { onChange } = renderControl( savedLogoId );

		userEvent.click(
			await screen.findByRole( 'button', {
				name: 'Remove \u2068saved-logo.png\u2069',
			} )
		);

		expect( onChange ).toHaveBeenCalledWith( { woopay_store_logo: '' } );
		expect(
			screen.getByRole( 'button', { name: 'Add a logo' } )
		).toHaveFocus();
		expect( speak ).toHaveBeenLastCalledWith( 'saved-logo.png removed.' );
	} );

	it( 'stops the upload when the field goes away', async () => {
		const { container, unmount } = renderControl();
		userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);

		unmount();
		await settleUpload( 0, { id: newLogoId, filename: 'new-logo.png' } );

		expect( uploads[ 0 ].signal?.aborted ).toBe( true );
		expect( speak ).not.toHaveBeenCalledWith( 'new-logo.png uploaded.' );
	} );

	it( 'uploads a file dropped on the drop area once', () => {
		const { container } = renderControl();

		fireEvent.drop(
			container.querySelector( '[data-is-drop-zone]' ) as HTMLElement,
			{
				dataTransfer: {
					files: [ createFile( 'new-logo.png', 'image/png' ) ],
					items: [],
					types: [ 'Files' ],
					getData: () => '',
				},
			}
		);

		expect( uploads ).toHaveLength( 1 );
	} );

	it( 'uploads a file dropped beside the hidden drop area', () => {
		renderControl();

		// A drag that also carries HTML, such as an image from a web page, leaves `DropZone` hidden.
		fireEvent.drop(
			screen.getByRole( 'group', { name: 'Checkout logo' } ),
			{
				dataTransfer: {
					files: [ createFile( 'new-logo.png', 'image/png' ) ],
					items: [],
					types: [ 'Files', 'text/html' ],
					getData: () => '<img src="new-logo.png">',
				},
			}
		);

		expect( uploads ).toHaveLength( 1 );
	} );

	it( 'checks a dropped file like a chosen one', () => {
		const { container } = renderControl();

		// `DropZone` draws an overlay over the field and listens for drops on it.
		fireEvent.drop(
			container.querySelector( '[data-is-drop-zone]' ) as HTMLElement,
			{
				dataTransfer: {
					files: [ createFile( 'logo.pdf', 'application/pdf' ) ],
					items: [],
					types: [ 'Files' ],
					getData: () => '',
				},
			}
		);

		expect(
			screen.getByText(
				'Couldn’t use \u2068logo.pdf\u2069. Choose a PNG or JPG image.'
			)
		).toBeInTheDocument();
		expect( uploads ).toHaveLength( 0 );
	} );
} );
