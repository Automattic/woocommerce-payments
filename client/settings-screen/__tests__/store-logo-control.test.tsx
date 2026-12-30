/**
 * External dependencies
 */
import React, { useState } from 'react';
import { act, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import apiFetch from '@wordpress/api-fetch';
import { speak } from '@wordpress/a11y';
import { useSelect } from '@wordpress/data';
import { recordEvent } from 'tracks';

/**
 * Internal dependencies
 */
import { StoreLogoControl } from '../store-logo-control';

jest.mock( '@wordpress/api-fetch', () => jest.fn() );
jest.mock( '@wordpress/a11y', () => ( { speak: jest.fn() } ) );
jest.mock( '@wordpress/data', () => ( { useSelect: jest.fn() } ) );
jest.mock( 'tracks', () => ( { recordEvent: jest.fn() } ) );

const mockApiFetch = apiFetch as unknown as jest.Mock;
const mockUseSelect = useSelect as unknown as jest.Mock;

const savedLogoId = 'file_saved';
const newLogoId = 'file_new';

type PendingRequest = {
	path: string;
	body?: FormData;
	signal?: AbortSignal;
	resolve: ( value: unknown ) => void;
	reject: ( error: unknown ) => void;
};

const uploads: PendingRequest[] = [];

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

const settleUpload = async ( index: number, value: unknown ) => {
	await act( async () => uploads[ index ].resolve( value ) );
};

const failUpload = async ( index: number, error: unknown ) => {
	await act( async () => uploads[ index ].reject( error ) );
};

describe( 'StoreLogoControl', () => {
	const originalScreen = window.wcpaySettingsScreen;
	let mockSetSubpageBusy: jest.Mock;
	let isSavingEntity = false;

	beforeEach( () => {
		uploads.length = 0;
		isSavingEntity = false;
		mockSetSubpageBusy = jest.fn();
		window.wcpaySettingsScreen = {
			fieldParts: {},
			setSubpageBusy: mockSetSubpageBusy,
		};
		mockUseSelect.mockImplementation( ( selector ) =>
			selector( () => ( {
				isSavingEntityRecord: () => isSavingEntity,
			} ) )
		);
		Object.assign( global, {
			wcpaySettingsScreenConfig: {
				kind: 'woo_settings_payments',
				recordId: 'woopayments',
			},
			wpApiSettings: {
				root: 'https://example.com/wp-json/',
				nonce: 'nonce',
			},
		} );
		URL.createObjectURL = jest.fn( () => 'blob:logo' );
		URL.revokeObjectURL = jest.fn();
		mockApiFetch.mockImplementation(
			( request: {
				path: string;
				method?: string;
				body?: FormData;
				signal?: AbortSignal;
			} ) => {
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
				return Promise.reject( new Error( 'Unexpected request' ) );
			}
		);
	} );

	afterEach( () => {
		jest.clearAllMocks();
		window.wcpaySettingsScreen = originalScreen;
	} );

	it( 'shows the saved logo thumbnail without fetching file details', () => {
		renderControl( savedLogoId );

		const button = screen.getByRole( 'button', {
			name: /^Replace\s*Current logo$/,
		} );
		expect( button.querySelector( 'img' ) ).toHaveAttribute(
			'src',
			'https://example.com/wp-json/wc/v3/payments/file/file_saved?_wpnonce=nonce'
		);
		expect( mockApiFetch ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'Remove logo' } )
		).toBeInTheDocument();
	} );

	it( 'replaces the picker while uploading, tracks busy state, and saves the uploaded ID', async () => {
		const { container, onChange } = renderControl();

		await userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);

		expect( uploads ).toHaveLength( 1 );
		expect( uploads[ 0 ].path ).toBe( '/wc/v3/payments/file' );
		expect( uploads[ 0 ].body?.get( 'purpose' ) ).toBe( 'business_logo' );
		expect( mockSetSubpageBusy ).toHaveBeenCalledWith( true );
		expect(
			screen.getByRole( 'progressbar', {
				name: 'Uploading new-logo.png',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Add a logo' } )
		).not.toBeInTheDocument();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_merchant_settings_file_upload_started',
			{ type: 'woopay-store-logo' }
		);

		screen
			.getByRole( 'button', {
				name: 'Cancel upload of \u2068new-logo.png\u2069',
			} )
			.focus();

		await settleUpload( 0, {
			id: newLogoId,
			filename: 'new-logo.png',
			type: 'png',
			size: 2048,
		} );

		expect( onChange ).toHaveBeenCalledWith( {
			woopay_store_logo: 'file_new',
		} );
		expect( mockSetSubpageBusy ).toHaveBeenLastCalledWith( false );
		const picker = screen.getByRole( 'button', {
			name: /^Replace\s*new-logo\.png/,
		} );
		expect( picker ).toHaveTextContent( 'PNG · 2 KB · Uploaded' );
		expect( picker ).toHaveFocus();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_merchant_settings_file_upload_success',
			{ type: 'woopay-store-logo' }
		);
		expect( speak ).toHaveBeenLastCalledWith( 'new-logo.png uploaded.' );
	} );

	test.each( [
		{
			label: 'unsupported type',
			files: [ createFile( 'logo.gif', 'image/gif' ) ],
			expected:
				'Couldn’t use \u2068logo.gif\u2069. Choose a PNG or JPG image.',
		},
		{
			label: 'file over size limit',
			files: [ createFile( 'big-logo.png', 'image/png', 510001 ) ],
			expected:
				'Couldn’t use \u2068big-logo.png\u2069. Choose an image of 498 KB or less.',
		},
		{
			label: 'multiple dropped files',
			files: [
				createFile( 'one.png', 'image/png' ),
				createFile( 'two.png', 'image/png' ),
			],
			expected: 'Couldn’t use 2 files. Choose one PNG or JPG image.',
		},
	] )( 'rejects $label and keeps the saved logo', ( { files, expected } ) => {
		const { container, onChange } = renderControl( savedLogoId );

		fireEvent.drop(
			container.querySelector( '[data-is-drop-zone]' ) as HTMLElement,
			{
				dataTransfer: {
					files,
					items: [],
					types: [ 'Files' ],
					getData: () => '',
				},
			}
		);

		expect( screen.getByText( expected ) ).toBeInTheDocument();
		expect( uploads ).toHaveLength( 0 );
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*Current logo$/ } )
		).toHaveAccessibleDescription( expect.stringContaining( expected ) );
	} );

	it( 'restores the saved logo and shows the error when an upload fails', async () => {
		const { container, onChange } = renderControl( savedLogoId );

		await userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);
		await failUpload( 0, {
			code: 'wcpay_file_upload_failed',
			message: 'The file is <strong>not</strong> a valid image.',
		} );

		expect( mockSetSubpageBusy ).toHaveBeenLastCalledWith( false );
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByText(
				'Couldn’t upload \u2068new-logo.png\u2069. The file is not a valid image.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^Replace\s*Current logo$/ } )
		).toBeInTheDocument();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_merchant_settings_upload_failed',
			{ message: 'The file is <strong>not</strong> a valid image.' }
		);
	} );

	it( 'cancels an upload without recording a failure and restores focus', async () => {
		const { container, onChange } = renderControl();

		await userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);
		await userEvent.click(
			screen.getByRole( 'button', {
				name: 'Cancel upload of \u2068new-logo.png\u2069',
			} )
		);

		expect( uploads[ 0 ].signal?.aborted ).toBe( true );
		expect( mockSetSubpageBusy ).toHaveBeenLastCalledWith( false );
		expect(
			screen.getByRole( 'button', { name: 'Add a logo' } )
		).toHaveFocus();

		await failUpload( 0, {
			code: 'invalid_json',
			message: 'The response is not a valid JSON response.',
		} );

		expect( onChange ).not.toHaveBeenCalled();
		expect( recordEvent ).not.toHaveBeenCalledWith(
			'wcpay_merchant_settings_upload_failed',
			expect.anything()
		);
	} );

	it( 'removes the logo and moves focus to the picker button', async () => {
		const { onChange } = renderControl( savedLogoId );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Remove logo' } )
		);

		expect( onChange ).toHaveBeenCalledWith( { woopay_store_logo: '' } );
		expect(
			screen.getByRole( 'button', { name: 'Add a logo' } )
		).toHaveFocus();
		expect( speak ).toHaveBeenLastCalledWith( 'Logo removed.' );
	} );

	it( 'disables picker controls while settings are saving', async () => {
		isSavingEntity = true;
		const { onChange } = renderControl( savedLogoId );

		const picker = screen.getByRole( 'button', {
			name: /^Replace\s*Current logo$/,
		} );
		const remove = screen.getByRole( 'button', { name: 'Remove logo' } );

		expect( picker ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( remove ).toHaveAttribute( 'aria-disabled', 'true' );

		await userEvent.click( remove );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'aborts an in-flight upload and clears busy state on unmount', async () => {
		const { container, unmount } = renderControl();
		await userEvent.upload(
			getFileInput( container ),
			createFile( 'new-logo.png', 'image/png' )
		);

		unmount();
		await settleUpload( 0, { id: newLogoId, filename: 'new-logo.png' } );

		expect( uploads[ 0 ].signal?.aborted ).toBe( true );
		expect( mockSetSubpageBusy ).toHaveBeenLastCalledWith( false );
		expect( speak ).not.toHaveBeenCalledWith( 'new-logo.png uploaded.' );
	} );

	it( 'uploads a file dropped on the drop zone', () => {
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
} );
