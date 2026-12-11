/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { stage as Stage } from '../stage';

const loadError = new Error( 'The WooPay settings could not load.' );

let fieldsError: unknown;

jest.mock( '@wordpress/admin-ui', () => ( {
	Page: ( { children }: { children: React.ReactNode } ) => (
		<div>{ children }</div>
	),
	Breadcrumbs: () => null,
} ) );
jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useViewportMatch: () => false,
} ) );
jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecord: () => ( {
		record: false,
		editedRecord: false,
		hasEdits: false,
		edit: jest.fn(),
		save: jest.fn(),
	} ),
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { invalidateResolution: jest.fn() } ),
	useSelect: ( callback: ( select: () => unknown ) => unknown ) =>
		callback( () => ( {
			hasFinishedResolution: () => false,
			getResolutionError: () => undefined,
			isSavingEntityRecord: () => false,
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
	useViewConfig: () => ( { form: undefined } ),
} ) );
jest.mock( 'dataviews-settings-screen', () => ( {
	DataForm: () => null,
	useFormValidity: () => ( { validity: undefined, isValid: true } ),
} ) );
jest.mock( '../entity-fields', () => ( {
	getEntityFields: () => [],
	getEntityFieldsStatus: () => ( { hasLoaded: false, error: fieldsError } ),
} ) );

const originalConfig = ( global as Record< string, unknown > )
	.wcpaySettingsScreenConfig;
afterEach( () => {
	( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
		originalConfig;
} );

describe( 'sub-page load error', () => {
	beforeEach( () => {
		fieldsError = undefined;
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

it( 'tells assistive technology that the settings are loading', () => {
	fieldsError = undefined;
	( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
		kind: 'woo_settings_payments',
		recordId: 'woopayments',
		entities: [ { name: 'woopayments/woopay', label: 'WooPay' } ],
	};

	render( <Stage /> );

	// The notice list is a status region too, so look for the one with the loading text.
	expect(
		screen
			.getAllByRole( 'status' )
			.some( ( region ) => region.textContent === 'Loading settings…' )
	).toBe( true );
} );
