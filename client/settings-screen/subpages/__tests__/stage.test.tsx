/**
 * External dependencies
 */
import React, { useEffect } from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { stage as Stage } from '../stage';

const loadError = new Error( 'The WooPay settings could not load.' );

let fieldsError: unknown;

const savedRecord = { id: 'woopayments', woopay_store_logo: 'file_saved' };

let mockEntity: Record< string, unknown >;
let mockIsSaving: boolean;
let mockHasLoadedFields: boolean;
let mockForm: unknown;
const mockEdit = jest.fn();
const mockSave = jest.fn();
const mockFieldUnmount = jest.fn();

/** A field that edits the record, and reports when it unmounts. */
const MockField = ( {
	onChange,
}: {
	onChange: ( edits: Record< string, unknown > ) => void;
} ) => {
	useEffect( () => () => mockFieldUnmount(), [] );
	return (
		<button
			type="button"
			onClick={ () => onChange( { woopay_store_logo: 'file_new' } ) }
		>
			Change the logo
		</button>
	);
};

jest.mock( '@wordpress/admin-ui', () => ( {
	Page: ( {
		actions,
		children,
	}: {
		actions?: React.ReactNode;
		children: React.ReactNode;
	} ) => (
		<div>
			{ actions }
			{ children }
		</div>
	),
	Breadcrumbs: () => null,
} ) );
jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useViewportMatch: () => false,
} ) );
jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecord: () => ( {
		...mockEntity,
		edit: mockEdit,
		save: mockSave,
	} ),
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { invalidateResolution: jest.fn() } ),
	useSelect: ( callback: ( select: () => unknown ) => unknown ) =>
		callback( () => ( {
			hasFinishedResolution: () => false,
			getResolutionError: () => undefined,
			isSavingEntityRecord: () => mockIsSaving,
		} ) ),
} ) );
// WordPress provides the editor package at runtime; it is not installed.
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ), {
	virtual: true,
} );
jest.mock( '@wordpress/route', () => ( {
	useParams: () => ( { subpage: 'woopay' } ),
} ) );
jest.mock( '@wordpress/views', () => ( {
	useViewConfig: () => ( { form: mockForm } ),
} ) );
jest.mock( 'dataviews-settings-screen', () => ( {
	DataForm: ( {
		onChange,
	}: {
		onChange: ( edits: Record< string, unknown > ) => void;
	} ) => <MockField onChange={ onChange } />,
	useFormValidity: () => ( { validity: undefined, isValid: true } ),
} ) );
jest.mock( '../entity-fields', () => ( {
	getEntityFields: () => [],
	getEntityFieldsStatus: () => ( {
		hasLoaded: mockHasLoadedFields,
		error: fieldsError,
	} ),
} ) );

beforeEach( () => {
	fieldsError = undefined;
	mockEntity = { record: false, editedRecord: false, hasEdits: false };
	mockIsSaving = false;
	mockHasLoadedFields = false;
	mockForm = undefined;
	mockEdit.mockClear();
	mockSave.mockReset();
	mockFieldUnmount.mockClear();
} );

describe( 'sub-page form', () => {
	beforeEach( () => {
		mockHasLoadedFields = true;
		mockForm = { layout: { type: 'card' }, fields: [] };
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
			entities: [
				{ name: 'woopayments', label: 'WooPayments settings' },
				{ name: 'woopayments/woopay', label: 'WooPay' },
			],
		};
	} );

	it( 'keeps an edit made while the settings save as an unsaved change', async () => {
		mockEntity = {
			record: savedRecord,
			editedRecord: { ...savedRecord, woopay_store_logo: '' },
			hasEdits: true,
		};
		let finishSave: ( () => void ) | undefined;
		mockSave.mockImplementation(
			() =>
				new Promise< void >( ( resolve ) => {
					finishSave = resolve;
				} )
		);

		render( <Stage /> );
		userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		userEvent.click(
			screen.getByRole( 'button', { name: 'Change the logo' } )
		);

		expect( mockEdit ).toHaveBeenCalledWith( {
			woopay_store_logo: 'file_new',
		} );

		await act( async () => finishSave?.() );

		// core-data compared the edit with the values from before the save. Applying it again
		// compares it with the saved ones, so it stays unsaved even if it matches the old value.
		expect( mockEdit ).toHaveBeenCalledTimes( 2 );
		expect( mockEdit ).toHaveBeenLastCalledWith( {
			woopay_store_logo: 'file_new',
		} );
	} );

	it( 'resets the fields when the changes are discarded', () => {
		mockEntity = {
			record: savedRecord,
			editedRecord: { ...savedRecord, woopay_store_logo: 'file_new' },
			hasEdits: true,
		};

		render( <Stage /> );
		userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		expect( mockEdit ).toHaveBeenCalledWith( savedRecord );
		// The fields mount again, so work they started, such as an upload, stops.
		expect( mockFieldUnmount ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getByRole( 'button', { name: 'Change the logo' } )
		).toBeInTheDocument();
	} );
} );

describe( 'sub-page load error', () => {
	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
			entities: [
				{ name: 'woopayments', label: 'WooPayments settings' },
				{ name: 'woopayments/woopay', label: 'WooPay' },
			],
		};
	} );

	it( 'announces an error that arrives after the page opens', async () => {
		const { rerender } = render( <Stage /> );

		fieldsError = loadError;
		rerender( <Stage /> );

		await waitFor( () =>
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
				'The WooPay settings could not load.'
			)
		);
	} );

	it( 'announces an error that is already cached when the page opens', async () => {
		fieldsError = loadError;

		render( <Stage /> );

		await waitFor( () =>
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
				'The WooPay settings could not load.'
			)
		);
	} );
} );
