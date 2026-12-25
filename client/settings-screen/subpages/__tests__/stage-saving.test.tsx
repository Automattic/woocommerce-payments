/**
 * External dependencies
 */
import React from 'react';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, register, select } from '@wordpress/data';
import { rest } from 'msw';

/**
 * Internal dependencies
 */
import { stage as Stage } from '../stage';
import { createDraftStore, Draft, draftStoreName } from '../draft';
import { server } from '../../../../tests/js/utilities/msw-server';

type DraftSelectors = { getDraft: ( page: string ) => Draft };

// WordPress loads one `wp-data` script, so the form and core-data share a registry. Resolve the
// copy that core-data uses, as the project's own copy is older.
jest.mock( '@wordpress/data', () => {
	const { createRequire } = jest.requireActual( 'node:module' );
	return jest.requireActual(
		createRequire( require.resolve( '@wordpress/core-data' ) ).resolve(
			'@wordpress/data'
		)
	);
} );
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
// WordPress provides the editor package at runtime; it is not installed.
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ), {
	virtual: true,
} );
jest.mock( '@wordpress/route', () => ( {
	useNavigate: () => jest.fn(),
	useParams: () => ( { subpage: 'woopay' } ),
} ) );
jest.mock( '@wordpress/views', () => ( {
	useViewConfig: () => ( { form: { fields: [] } } ),
} ) );
const mockFieldUnmount = jest.fn();
// Every `onChange` the form passed, so a test can call one from an earlier render, as an upload does.
const mockOnChanges: Array< ( edits: Record< string, unknown > ) => void > = [];
jest.mock( 'dataviews-settings-screen', () => {
	const { useEffect } = jest.requireActual( 'react' );
	return {
		DataForm: ( {
			data,
			onChange,
		}: {
			data: Record< string, unknown >;
			onChange: ( edits: Record< string, unknown > ) => void;
		} ) => {
			// Reports when the fields unmount, which stops work a field started, such as an upload.
			useEffect( () => () => mockFieldUnmount(), [] );
			mockOnChanges.push( onChange );
			return (
				<input
					aria-label="Message"
					value={ String( data.message ?? '' ) }
					onChange={ ( event ) =>
						onChange( { message: event.target.value } )
					}
				/>
			);
		},
		useFormValidity: () => ( { validity: undefined, isValid: true } ),
	};
} );
const mockFields: unknown[] = [];
jest.mock( '../entity-fields', () => ( {
	getEntityFieldsState: () => ( {
		fields: mockFields,
		hasLoaded: true,
		error: undefined,
	} ),
} ) );

const kind = 'woo_settings_payments';
let recordCount = 0;

/**
 * Serves one settings record. A save waits until the test calls `finish`.
 */
const serveRecord = ( {
	normalize = ( value: unknown ) => value,
}: {
	/** Changes a saved message, as the server does with some settings. */
	normalize?: ( value: unknown ) => unknown;
} = {} ) => {
	recordCount += 1;
	// A new record and entity for each test, so no state carries over between tests.
	const recordId = `record-${ recordCount }`;
	const name = `${ recordId }/woopay`;
	dispatch( 'core' ).addEntities( [
		{ kind, name, baseURL: '/wc/v3/test-settings', key: 'id' },
	] );
	let saved: Record< string, unknown > = { id: recordId, message: 'A' };
	let finishSave: () => void = () => undefined;
	let shouldFail = false;
	const sentEdits: Record< string, unknown >[] = [];
	let onSaveRequest: () => void = () => undefined;
	const saveRequest = new Promise< void >( ( resolve ) => {
		onSaveRequest = resolve;
	} );
	server.use(
		rest.get( `*/wc/v3/test-settings/${ recordId }`, ( req, res, ctx ) =>
			res( ctx.json( saved ) )
		),
		rest.all(
			`*/wc/v3/test-settings/${ recordId }`,
			async ( req, res, ctx ) => {
				const edits = ( await req.json() ) as Record< string, unknown >;
				sentEdits.push( edits );
				const finished = new Promise< void >( ( resolve ) => {
					finishSave = resolve;
				} );
				onSaveRequest();
				await finished;
				if ( shouldFail ) {
					return res(
						ctx.status( 500 ),
						ctx.json( {
							code: 'test_error',
							message: 'The settings could not be saved.',
						} )
					);
				}
				saved = {
					...saved,
					...edits,
					message: normalize( edits.message ?? saved.message ),
				};
				return res( ctx.json( saved ) );
			}
		)
	);
	( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
		kind,
		recordId,
		entities: [
			{ name: recordId, label: 'WooPayments settings' },
			{ name, label: 'WooPay' },
		],
	};
	return {
		/** What each save sent. */
		sentEdits,
		/** Delivers a reloaded record, as the request that reloads it does. */
		receiveReload: ( message: string ) =>
			act( async () => {
				saved = { ...saved, message };
				dispatch( 'core' ).receiveEntityRecords( kind, name, [
					{ id: recordId, message },
				] );
			} ),
		// core-data reads the edits once its request starts, so later edits aren't sent.
		started: () =>
			act( async () => {
				await saveRequest;
			} ),
		// The response passes through `fetch` and core-data before the form settles.
		finish: async ( { fail = false } = {} ) => {
			await act( async () => {
				await saveRequest;
				shouldFail = fail;
				finishSave();
			} );
			// The save has settled once the page's draft says so, even if the page closed.
			await waitFor( () =>
				expect(
					( select( draftStoreName ) as DraftSelectors ).getDraft(
						name
					).isSaving
				).toBe( false )
			);
		},
	};
};

const getMessage = () => screen.getByRole( 'textbox', { name: 'Message' } );
const typeMessage = ( value: string ) =>
	fireEvent.change( getMessage(), { target: { value } } );

describe( 'sub-page saving', () => {
	beforeAll( () => {
		// The screen's script registers the drafts store before the sub-pages load.
		register( createDraftStore() );
	} );

	beforeEach( () => {
		mockOnChanges.length = 0;
	} );

	it( 'keeps a change back to the saved value made while the settings save', async () => {
		const request = serveRecord();
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);

		// The buttons wait for the save from the click, before its request starts.
		expect(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );

		await request.started();
		typeMessage( 'A' );
		await request.finish();

		// The notice list also copies the message into its live region.
		expect(
			await screen.findAllByText( 'Settings saved.' )
		).not.toHaveLength( 0 );
		expect( getMessage() ).toHaveValue( 'A' );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Save changes' } )
			).toHaveAttribute( 'aria-disabled', 'false' )
		);
	} );

	it( 'keeps the newest edit when the page opens again during a save', async () => {
		const request = serveRecord();
		const { rerender } = render( <Stage key="first" /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		typeMessage( 'C' );

		rerender( <Stage key="second" /> );
		expect( await screen.findByDisplayValue( 'C' ) ).toBeInTheDocument();
		// The page that opened again knows about the save.
		expect(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		typeMessage( 'D' );
		await request.finish();

		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Save changes' } )
			).toHaveAttribute( 'aria-disabled', 'false' )
		);
		expect( getMessage() ).toHaveValue( 'D' );
		// The save's message shows on the page that opened again.
		expect(
			await screen.findAllByText( 'Settings saved.' )
		).not.toHaveLength( 0 );
	} );

	it( 'keeps unsaved edits when the settings reload', async () => {
		const request = serveRecord();
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		// Such as when the page opens again, or another page saves the same settings.
		typeMessage( 'B' );
		await request.receiveReload( 'C' );

		expect( getMessage() ).toHaveValue( 'B' );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'false' );
	} );

	it( 'shows a reloaded setting that was changed back to its saved value', async () => {
		const request = serveRecord();
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		typeMessage( 'B' );
		typeMessage( 'A' );
		await request.receiveReload( 'C' );

		// Nothing was left to save, so the newer setting shows and a later save can't overwrite it.
		expect( getMessage() ).toHaveValue( 'C' );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'discards the edits and mounts the fields again', async () => {
		serveRecord();
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();
		mockFieldUnmount.mockClear();

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		expect( getMessage() ).toHaveValue( 'A' );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect( mockFieldUnmount ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps a newer edit when an edit started earlier arrives', async () => {
		const request = serveRecord();
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();
		// Such as the logo field's `onChange`, kept by an upload that started now.
		const [ onChangeWhenUploadStarted ] = mockOnChanges;

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await request.started();
		typeMessage( 'A' );
		await request.finish();
		// The form has the save's result before the earlier edit arrives.
		expect(
			await screen.findAllByText( 'Settings saved.' )
		).not.toHaveLength( 0 );
		await act( async () =>
			onChangeWhenUploadStarted( { woopay_store_logo: 'file_new' } )
		);

		expect( getMessage() ).toHaveValue( 'A' );
		// Saving again sends both edits.
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( request.sentEdits ).toHaveLength( 2 ) );
		expect( request.sentEdits[ 1 ] ).toEqual(
			expect.objectContaining( {
				message: 'A',
				woopay_store_logo: 'file_new',
			} )
		);
		await request.finish();
	} );

	it( 'keeps no hidden edit after a failed save', async () => {
		const request = serveRecord();
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await request.started();
		typeMessage( 'A' );
		await request.finish( { fail: true } );

		expect(
			await screen.findAllByText( 'The settings could not be saved.' )
		).not.toHaveLength( 0 );
		expect( getMessage() ).toHaveValue( 'A' );

		// Nothing is left to save, so a reload shows the newer setting.
		await request.receiveReload( 'C' );
		expect( getMessage() ).toHaveValue( 'C' );
	} );

	it( 'shows the saved value when the server changes it', async () => {
		// Such as the checkout policies, where the server rewrites some shortcodes.
		const request = serveRecord( {
			normalize: ( value ) => String( value ).toLowerCase(),
		} );
		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await request.finish();

		expect(
			await screen.findAllByText( 'Settings saved.' )
		).not.toHaveLength( 0 );
		expect( getMessage() ).toHaveValue( 'b' );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );

	it( 'keeps no hidden edit when a save fails after the page closed', async () => {
		const request = serveRecord();
		const { unmount } = render( <Stage /> );
		expect( await screen.findByDisplayValue( 'A' ) ).toBeInTheDocument();

		typeMessage( 'B' );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await request.started();
		typeMessage( 'A' );
		unmount();
		await request.finish( { fail: true } );
		await request.receiveReload( 'C' );

		render( <Stage /> );
		expect( await screen.findByDisplayValue( 'C' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
	} );
} );
