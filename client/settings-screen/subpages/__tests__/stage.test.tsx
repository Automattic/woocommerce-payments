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
	useNavigate: () => jest.fn(),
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

describe( 'sub-page load error', () => {
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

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

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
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
