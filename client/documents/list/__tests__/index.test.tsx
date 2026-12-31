/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import user from '@testing-library/user-event';
import {
	getHistory,
	getQuery,
	updateQueryString,
} from '@woocommerce/navigation';
import { useUserPreferences } from '@woocommerce/data';

/**
 * Internal dependencies
 */
import { DocumentsList } from '../';
import { useDocuments, useDocumentsSummary } from 'wcpay/data/documents';
import type { Document } from 'wcpay/data/documents/hooks';
import VatForm from 'wcpay/vat/form';
import { overrideWindowMethod } from 'jest-utils/browser-state';
import { createSiteTimezoneSetter } from 'jest-utils/site-timezone';

jest.mock( 'wcpay/data/documents', () => ( {
	useDocuments: jest.fn(),
	useDocumentsSummary: jest.fn(),
} ) );

jest.mock( 'wcpay/vat/form', () => jest.fn() );

jest.mock( '@woocommerce/data', () => {
	const actualModule = jest.requireActual( '@woocommerce/data' );

	return {
		...actualModule,
		useUserPreferences: jest.fn(),
	};
} );

const mockUseDocuments = useDocuments as jest.MockedFunction<
	typeof useDocuments
>;

const mockUseDocumentsSummary = useDocumentsSummary as jest.MockedFunction<
	typeof useDocumentsSummary
>;

const mockUseUserPreferences = useUserPreferences as jest.MockedFunction<
	typeof useUserPreferences
>;

declare const global: {
	wcpaySettings: {
		accountStatus: {
			hasSubmittedVatData: boolean;
		};
		dateFormat: string;
	};
};

const getMockDocuments: () => Document[] = () => [
	{
		document_id: 'vat_invoice_123456',
		date: '2020-01-02 17:46:02',
		type: 'vat_invoice',
		period_from: '',
		period_to: '',
	},
	{
		document_id: 'vat_invoice_654321',
		date: '2020-01-05 04:22:59',
		type: 'vat_invoice',
		period_from: '',
		period_to: '',
	},
];

let incomingLocation: ReturnType< typeof getHistory >[ 'location' ];
let incomingUrl: string;
let incomingSettings: typeof global.wcpaySettings;

beforeEach( () => {
	incomingUrl =
		window.location.pathname +
		window.location.search +
		window.location.hash;
	incomingLocation = getHistory().location;
	getHistory().replace( '/wp-admin/admin.php?page=wc-admin' );
	incomingSettings = global.wcpaySettings;
	global.wcpaySettings = {
		...incomingSettings,
		accountStatus: { hasSubmittedVatData: true },
		dateFormat: 'M j, Y',
	};

	mockUseDocuments.mockReturnValue( {
		documents: getMockDocuments(),
		isLoading: false,
		documentsError: undefined,
	} );

	mockUseDocumentsSummary.mockReturnValue( {
		documentsSummary: {
			count: 10,
		},
		isLoading: false,
	} );

	mockUseUserPreferences.mockReturnValue( {
		updateUserPreferences: jest.fn(),
		wc_payments_documents_hidden_columns: '',
		isRequesting: false,
	} as any );
} );

afterEach( () => {
	global.wcpaySettings = incomingSettings;
	getHistory().replace( incomingUrl, incomingLocation.state );
} );

async function sortBy(
	field: string,
	rerender: ( ui: React.ReactElement ) => void
) {
	await user.click( screen.getByRole( 'button', { name: field } ) );
	rerender( <DocumentsList /> );
}

describe( 'Documents list', () => {
	describe( 'days', () => {
		const setSiteTimezone = createSiteTimezoneSetter();

		afterEach( () => {
			setSiteTimezone( { string: '', offset: '0' } );
		} );

		test.each( [
			[ 'America/Los_Angeles', '-8' ],
			[ 'Europe/Berlin', '1' ],
			[ 'Pacific/Auckland', '13' ],
		] )(
			'are those that the invoice prints, for a site in %s',
			( string, offset ) => {
				setSiteTimezone( { string, offset } );
				mockUseDocuments.mockReturnValue( {
					documents: [
						{
							document_id: 'vat_invoice_123456',
							date: '2026-12-10 12:00:00',
							type: 'vat_invoice',
							period_from: '2026-11-01 00:00:00',
							period_to: '2026-11-30 23:59:59',
						},
					],
					isLoading: false,
					documentsError: undefined,
				} );

				render( <DocumentsList /> );

				expect(
					screen.getByRole( 'rowheader', { name: 'Dec 10, 2026' } )
				).toBeVisible();
				expect(
					screen.getByRole( 'cell', {
						name: 'Tax invoice for Nov 1, 2026 to Nov 30, 2026',
					} )
				).toBeVisible();
			}
		);
	} );

	function expectSortingToBe( field: string, direction: string ) {
		expect( getQuery().orderby ).toEqual( field );
		expect( getQuery().order ).toEqual( direction );
		const useDocumentsCall =
			mockUseDocuments.mock.calls[
				mockUseDocuments.mock.calls.length - 1
			];
		expect( useDocumentsCall[ 0 ].orderby ).toEqual( field );
		expect( useDocumentsCall[ 0 ].order ).toEqual( direction );
	}

	test( 'renders correctly', () => {
		render( <DocumentsList /> );

		expect(
			screen.getByRole( 'button', {
				name: 'Choose which values to display',
			} )
		).toBeVisible();
		expect(
			screen.getByRole( 'heading', { name: 'Documents' } )
		).toBeVisible();
		const table = within(
			screen.getByRole( 'table', { name: 'Documents' } )
		);
		expect(
			table.getByRole( 'button', { name: 'Date and time' } )
		).toHaveAccessibleDescription(
			'Sort by Date and time in ascending order'
		);
		const type = table.getByRole< HTMLTableCellElement >( 'columnheader', {
			name: 'Type',
		} );
		const description = table.getByRole< HTMLTableCellElement >(
			'columnheader',
			{ name: 'Description' }
		);
		const download = table.getByRole< HTMLTableCellElement >(
			'columnheader',
			{ name: 'Download' }
		);
		expect( type ).toBeVisible();
		expect( description ).toBeVisible();
		expect( download ).toBeVisible();
		const rows = table
			.getAllByRole< HTMLTableRowElement >( 'row' )
			.slice( 1 );
		expect(
			rows.map(
				( row ) => within( row ).getByRole( 'rowheader' ).textContent
			)
		).toStrictEqual( [ 'Jan 2, 2020', 'Jan 5, 2020' ] );
		for ( const row of rows ) {
			const invoiceType = within( row ).getByRole( 'cell', {
				name: 'Tax Invoice',
			} );
			const invoiceDescription = within( row ).getByRole( 'cell', {
				name: 'Tax invoice without proper period dates',
			} );
			expect( invoiceType ).toBe( row.cells[ type.cellIndex ] );
			expect( invoiceType ).toBeVisible();
			expect( invoiceDescription ).toBe(
				row.cells[ description.cellIndex ]
			);
			expect( invoiceDescription ).toBeVisible();
			expect(
				within( row.cells[ download.cellIndex ] ).getByRole( 'button', {
					name: 'Download',
				} )
			).toBeEnabled();
		}
		expect(
			screen.getByRole( 'button', { name: 'All documents' } )
		).toBeVisible();
		expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
			/^10\s*documents$/
		);
	} );

	test( 'sorts by default field date', async () => {
		const { rerender } = render( <DocumentsList /> );
		await sortBy( 'Date and time', rerender );
		expectSortingToBe( 'date', 'asc' );

		await sortBy( 'Date and time', rerender );
		expectSortingToBe( 'date', 'desc' );
	} );

	test.each( [
		{ suffix: '', count: 10, text: /^10\s*documents$/ },
		{ suffix: ' with a single document', count: 1, text: /^1\s*document$/ },
	] )(
		'renders table summary only when the documents summary data is available$suffix',
		( { count, text } ) => {
			if ( count === 1 ) {
				mockUseDocuments.mockReturnValue( {
					documents: [ getMockDocuments()[ 0 ] ],
					isLoading: false,
					documentsError: undefined,
				} );
			}
			mockUseDocumentsSummary.mockReturnValue( {
				documentsSummary: {},
				isLoading: false,
			} );

			const { rerender } = render( <DocumentsList /> );
			expect(
				screen.queryByRole( 'complementary' )
			).not.toBeInTheDocument();

			mockUseDocumentsSummary.mockReturnValue( {
				documentsSummary: { count },
				isLoading: true,
			} );
			rerender( <DocumentsList /> );
			expect(
				screen.queryByRole( 'complementary' )
			).not.toBeInTheDocument();

			mockUseDocumentsSummary.mockReturnValue( {
				documentsSummary: { count },
				isLoading: false,
			} );
			rerender( <DocumentsList /> );

			expect( screen.getByRole( 'complementary' ) ).toHaveTextContent(
				text
			);
		}
	);
} );

describe( 'Document download button', () => {
	let openDownload: jest.MockedFunction< typeof window.open >;
	let restoreOpen: () => void;
	beforeEach( () => {
		openDownload = jest.fn( () => null );
		restoreOpen = overrideWindowMethod( 'open', openDownload );
	} );
	afterEach( () => {
		restoreOpen();
		jest.mocked( VatForm ).mockReset();
	} );

	let downloadButton: HTMLElement;

	describe( 'for VAT invoices', () => {
		beforeEach( () => {
			mockUseDocuments.mockReturnValue( {
				documents: [
					{
						document_id: 'vat_invoice_123456',
						date: '2020-01-02 17:46:02',
						type: 'vat_invoice',
						period_from: '2020-01-01',
						period_to: '2020-01-31 23:59:59',
					},
				],
				isLoading: false,
				documentsError: undefined,
			} );

			mockUseDocumentsSummary.mockReturnValue( {
				documentsSummary: { count: 1 },
				isLoading: false,
			} );

			jest.mocked( VatForm ).mockImplementation( ( { onCompleted } ) => (
				<button
					onClick={ () =>
						onCompleted(
							'123456789',
							'Test company',
							'Test address'
						)
					}
				>
					Complete
				</button>
			) );
		} );

		it( 'downloads the selected VAT invoice when VAT data has been submitted', async () => {
			mockUseDocuments.mockReturnValue( {
				documents: getMockDocuments(),
				isLoading: false,
				documentsError: undefined,
			} );
			render( <DocumentsList /> );

			const row = screen.getByRole( 'row', { name: /Jan 5, 2020/ } );
			await user.click(
				within( row ).getByRole( 'button', { name: 'Download' } )
			);

			expect( openDownload ).toHaveBeenCalledTimes( 1 );
			expect( openDownload ).toHaveBeenCalledWith(
				'https://site.com/wp-json/wc/v3/payments/documents/vat_invoice_654321?_wpnonce=random_wp_rest_nonce',
				'_blank'
			);
		} );

		describe( "if VAT data hasn't been submitted", () => {
			beforeEach( () => {
				global.wcpaySettings = {
					...incomingSettings,
					accountStatus: { hasSubmittedVatData: false },
					dateFormat: 'M j, Y',
				};

				render( <DocumentsList /> );

				downloadButton = screen.getByRole( 'button', {
					name: 'Download',
				} );
			} );

			it( 'should not download the document', async () => {
				await user.click( downloadButton );

				expect( openDownload ).not.toHaveBeenCalled();
			} );

			it( 'should open the tax details modal', async () => {
				// Make sure the modal is not opened before clicking on the button.
				expect(
					screen.queryByRole( 'dialog', {
						name: 'Set your tax details',
					} )
				).toBeNull();

				await user.click( downloadButton );

				expect(
					screen.getByRole( 'dialog', {
						name: 'Set your tax details',
					} )
				).toBeVisible();
			} );

			describe( 'after the tax details are submitted', () => {
				beforeEach( async () => {
					await user.click( downloadButton );

					await user.click(
						within(
							screen.getByRole( 'dialog', {
								name: 'Set your tax details',
							} )
						).getByRole( 'button', { name: 'Complete' } )
					);
				} );

				it( 'should close the modal', () => {
					expect(
						screen.queryByRole( 'dialog', {
							name: 'Set your tax details',
						} )
					).toBeNull();
				} );

				it( 'should set the hasSubmittedVatData flag to true', () => {
					expect(
						wcpaySettings.accountStatus.hasSubmittedVatData
					).toBe( true );
				} );

				it( 'should automatically download the document', () => {
					expect( openDownload ).toHaveBeenCalledTimes( 1 );
					expect( openDownload ).toHaveBeenCalledWith(
						'https://site.com/wp-json/wc/v3/payments/documents/vat_invoice_123456?_wpnonce=random_wp_rest_nonce',
						'_blank'
					);
				} );
			} );
		} );
	} );
} );

describe( 'Direct document download', () => {
	let openDownload: jest.MockedFunction< typeof window.open >;
	let restoreOpen: () => void;
	beforeEach( () => {
		openDownload = jest.fn( () => null );
		restoreOpen = overrideWindowMethod( 'open', openDownload );
		mockUseDocuments.mockReturnValue( {
			documents: [],
			isLoading: false,
			documentsError: undefined,
		} );
		mockUseDocumentsSummary.mockReturnValue( {
			documentsSummary: { count: 0 },
			isLoading: false,
		} );
		global.wcpaySettings = {
			...incomingSettings,
			accountStatus: { hasSubmittedVatData: true },
			dateFormat: 'M j, Y',
		};
	} );
	afterEach( () => {
		restoreOpen();
	} );

	it( 'should not download the document if document type is missing', () => {
		updateQueryString( { document_id: 'vat_invoice_123456' }, '/', {} );

		render( <DocumentsList /> );

		expect( openDownload ).not.toHaveBeenCalled();
	} );

	it( 'should not download the document if document ID is missing', () => {
		updateQueryString( { document_type: 'vat_invoice' }, '/', {} );

		render( <DocumentsList /> );

		expect( openDownload ).not.toHaveBeenCalled();
	} );

	it( 'should not download the document if document ID is invalid', () => {
		const invalidId = '..';
		updateQueryString(
			{ document_id: invalidId, document_type: 'vat_invoice' },
			'/',
			{}
		);

		render( <DocumentsList /> );

		expect( openDownload ).not.toHaveBeenCalled();
	} );

	it( 'should encode the document ID from the query', () => {
		const traversalId = '../../wp/v2/users/me';
		updateQueryString(
			{ document_id: traversalId, document_type: 'vat_invoice' },
			'/',
			{}
		);

		render( <DocumentsList /> );

		expect( openDownload ).toHaveBeenCalledTimes( 1 );
		expect( openDownload ).toHaveBeenCalledWith(
			'https://site.com/wp-json/wc/v3/payments/documents/..%2F..%2Fwp%2Fv2%2Fusers%2Fme?_wpnonce=random_wp_rest_nonce',
			'_self'
		);
	} );

	it( 'should download the document in the same tab if document type and ID are in the query', () => {
		updateQueryString(
			{ document_id: 'vat_invoice_123456', document_type: 'vat_invoice' },
			'/',
			{}
		);

		render( <DocumentsList /> );

		expect( openDownload ).toHaveBeenCalledTimes( 1 );
		expect( openDownload ).toHaveBeenCalledWith(
			'https://site.com/wp-json/wc/v3/payments/documents/vat_invoice_123456?_wpnonce=random_wp_rest_nonce',
			'_self'
		);
	} );
} );
