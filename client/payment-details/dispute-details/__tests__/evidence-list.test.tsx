/** @format */

/**
 * External dependencies
 */
import React from 'react';
import {
	cleanup,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import IssuerEvidenceList from '../evidence-list';
import { useFiles } from 'wcpay/data/files';
import { overrideProperty } from 'jest-utils/browser-state';

const mockCreateNotice = jest.fn();

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( 'wcpay/data/files', () => ( {
	useFiles: jest.fn(),
} ) );

jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useDispatch: jest.fn( () => ( { createNotice: mockCreateNotice } ) ),
	} )
);

const mockApiFetch = apiFetch as jest.MockedFunction< typeof apiFetch >;
const mockUseFiles = useFiles as jest.MockedFunction< typeof useFiles >;

describe( 'IssuerEvidenceList file requests', () => {
	const fileName = 'evidence.pdf';
	let restoreAnchorClick: () => void;

	const renderWithFileId = ( fileId: string ) => {
		mockUseFiles.mockReturnValue( {
			file: { id: fileId, filename: fileName },
			isLoading: false,
		} as ReturnType< typeof useFiles > );

		render(
			<IssuerEvidenceList
				issuerEvidence={ [
					{
						evidence_type: 'chargeback',
						file_evidence: [ fileId ],
						text_evidence: null,
					},
				] }
			/>
		);
		// The panel is collapsed by default.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Issuer evidence' } )
		);
		fireEvent.click( screen.getByRole( 'button', { name: fileName } ) );
	};

	beforeEach( () => {
		mockApiFetch.mockResolvedValue( { file_content: 'ZXZpZGVuY2U=' } );
		// Keep jsdom navigation out of the evidence request tests.
		restoreAnchorClick = overrideProperty(
			HTMLAnchorElement.prototype,
			'click',
			() => undefined
		);
	} );

	afterEach( () => {
		try {
			cleanup();
		} finally {
			restoreAnchorClick();
		}
	} );

	it( 'requests the evidence content for the encoded file ID', async () => {
		const fileId = 'file_1/../../x?y';

		renderWithFileId( fileId );

		await waitFor( () => {
			expect( mockApiFetch ).toHaveBeenCalledWith( {
				path: '/wc/v3/payments/file/file_1%2F..%2F..%2Fx%3Fy/content',
				method: 'GET',
			} );
		} );
		await waitFor( () => {
			expect(
				screen.getByRole( 'button', { name: 'evidence.pdf' } )
			).toBeEnabled();
		} );
		expect( mockApiFetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'rejects an invalid evidence file ID before requesting the content', async () => {
		renderWithFileId( '..' );

		await waitFor( () => {
			expect( mockCreateNotice ).toHaveBeenCalledWith(
				'error',
				'Error downloading file'
			);
		} );
		expect( mockApiFetch ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'evidence.pdf' } )
		).toBeEnabled();
	} );
} );
