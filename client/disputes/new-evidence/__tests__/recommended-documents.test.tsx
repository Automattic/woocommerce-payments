/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent, within } from '@testing-library/react';

/**
 * Internal dependencies
 */
import RecommendedDocuments from '../recommended-documents';

describe( 'RecommendedDocuments', () => {
	const fields = [
		{
			key: 'doc1',
			label: 'Order receipt',
			fileName: '',
			description:
				"A copy of the customer's receipt, which can be found in the receipt history for this transaction.",
			onFileChange: jest.fn(),
			onFileRemove: jest.fn(),
			uploaded: false,
			readOnly: false,
		},
		{
			key: 'doc2',
			label: 'Customer communication',
			fileName: 'file.pdf',
			description:
				'Any correspondence with the customer regarding this purchase.',
			onFileChange: jest.fn(),
			onFileRemove: jest.fn(),
			uploaded: true,
			readOnly: false,
		},
	];

	it( 'renders all document fields', () => {
		render( <RecommendedDocuments fields={ fields } /> );
		expect( screen.getByText( 'Order receipt' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'Customer communication' )
		).toBeInTheDocument();
	} );

	it( 'disables controls when readOnly', () => {
		render( <RecommendedDocuments fields={ fields } readOnly={ true } /> );
		const buttons = screen.getAllByRole( 'button' );
		buttons.forEach( ( btn ) => expect( btn ).toBeDisabled() );
	} );

	it( 'calls upload/remove handlers', () => {
		render( <RecommendedDocuments fields={ fields } /> );
		const receiptField = screen
			.getByText( 'Order receipt' )
			.closest( 'li' );
		const fileInput = within( receiptField as HTMLElement ).getByTestId(
			'form-file-upload-input'
		);
		const file = new File( [ 'Order receipt' ], 'test.pdf', {
			type: 'application/pdf',
		} );
		fireEvent.change( fileInput, {
			target: { files: [ file ] },
		} );
		expect( fields[ 0 ].onFileChange ).toHaveBeenCalledTimes( 1 );
		const [ fieldKey, uploadedFile ] =
			fields[ 0 ].onFileChange.mock.calls[ 0 ];
		expect( fieldKey ).toBe( 'doc1' );
		expect( uploadedFile ).toBe( file );
		expect( fields[ 1 ].onFileChange ).not.toHaveBeenCalled();

		fireEvent.click( screen.getByLabelText( /Remove file/i ) );
		expect( fields[ 1 ].onFileRemove ).toHaveBeenCalledTimes( 1 );
		expect( fields[ 0 ].onFileRemove ).not.toHaveBeenCalled();
	} );

	describe( 'helper link functionality', () => {
		it( 'renders helper link with correct href and text', () => {
			render( <RecommendedDocuments fields={ fields } /> );
			const helperLink = screen.getByRole( 'link', {
				name: /Learn more about documents/i,
			} );
			expect( helperLink ).toHaveAttribute(
				'href',
				'https://woocommerce.com/document/woopayments/fraud-and-disputes/managing-disputes/#challenge-or-accept'
			);

			expect(
				screen.getByText( 'Learn more about documents' )
			).toBeInTheDocument();
		} );

		it( 'renders helper link in the correct container', () => {
			render( <RecommendedDocuments fields={ fields } /> );
			const helperLink = screen.getByRole( 'link', {
				name: /Learn more about documents/i,
			} );
			const helperLinkContainer = helperLink.closest(
				'.wcpay-dispute-evidence-recommended-documents__helper-link'
			);
			expect( helperLinkContainer ).toBeInTheDocument();
		} );
	} );
} );
