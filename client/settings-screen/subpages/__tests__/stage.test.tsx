/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { stage as Stage } from '../stage';

const loadError = new Error( 'The WooPay settings could not load.' );
const savedRecord = { is_woopay_enabled: true };

let fieldsError: unknown;
let fieldsLoaded = false;
let formConfig: { fields: string[] } | undefined;
let entityRecordState: {
	record: Record< string, unknown > | false;
	editedRecord: Record< string, unknown > | false;
	hasEdits: boolean;
	edit: jest.Mock;
	save: jest.Mock;
};
const mockInvalidateResolution = jest.fn();
const mockNavigate = jest.fn();

jest.mock( '@wordpress/a11y', () => ( {
	speak: jest.fn(),
} ) );
jest.mock( '@wordpress/admin-ui', () => ( {
	Page: ( {
		breadcrumbs,
		actions,
		children,
	}: {
		breadcrumbs?: React.ReactNode;
		actions?: React.ReactNode;
		children: React.ReactNode;
	} ) => (
		<div>
			{ breadcrumbs }
			{ actions }
			{ children }
		</div>
	),
	Breadcrumbs: ( { items }: { items: { label: string; to?: string }[] } ) => (
		<nav aria-label="Breadcrumbs">
			{ items.map( ( item ) =>
				item.to ? (
					<a
						key={ item.label }
						href={
							item.to.startsWith( '/' )
								? `${ window.location.origin }/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=${ encodeURIComponent(
										item.to
									) }`
								: item.to
						}
						onClick={ ( event ) => {
							event.preventDefault();
							if ( item.to?.startsWith( '/' ) ) {
								mockNavigate( { to: item.to } );
							}
						} }
					>
						{ item.label }
					</a>
				) : (
					<span key={ item.label }>{ item.label }</span>
				)
			) }
		</nav>
	),
} ) );
jest.mock( '@wordpress/compose', () => ( {
	...jest.requireActual( '@wordpress/compose' ),
	useViewportMatch: () => false,
} ) );
jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecord: () => entityRecordState,
} ) );
jest.mock( '@wordpress/data', () => ( {
	useDispatch: () => ( { invalidateResolution: mockInvalidateResolution } ),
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
	useNavigate: () => mockNavigate,
	useParams: () => ( { subpage: 'woopay' } ),
} ) );
jest.mock( '@wordpress/views', () => ( {
	useViewConfig: () => ( { form: formConfig } ),
} ) );
jest.mock( 'dataviews-settings-screen', () => ( {
	DataForm: () => <div data-testid="subpage-dataform" />,
	useFormValidity: () => ( { validity: undefined, isValid: true } ),
} ) );
jest.mock( '../entity-fields', () => ( {
	getEntityFieldsState: () => ( {
		fields: [],
		hasLoaded: fieldsLoaded,
		error: fieldsError,
	} ),
} ) );

describe( 'SubPageStage', () => {
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	const makeReady = ( hasEdits = false ) => {
		fieldsLoaded = true;
		formConfig = { fields: [] };
		entityRecordState = {
			record: savedRecord,
			editedRecord: savedRecord,
			hasEdits,
			edit: jest.fn(),
			save: jest.fn().mockResolvedValue( undefined ),
		};
	};

	beforeEach( () => {
		fieldsError = undefined;
		fieldsLoaded = false;
		formConfig = undefined;
		mockInvalidateResolution.mockReset();
		mockNavigate.mockReset();
		( speak as jest.Mock ).mockReset();
		entityRecordState = {
			record: false,
			editedRecord: false,
			hasEdits: false,
			edit: jest.fn(),
			save: jest.fn().mockResolvedValue( undefined ),
		};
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

	it( 'exposes an accessible loading status before the form is ready', () => {
		render( <Stage /> );

		const loadingText = screen.getByText( 'Loading settings…' );
		expect( loadingText.closest( '[role="status"]' ) ).toBeInTheDocument();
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

	it( 'navigates directly on a clean breadcrumb click without opening the dialog', async () => {
		makeReady( false );
		render( <Stage /> );

		await userEvent.click(
			screen.getByRole( 'link', { name: 'WooPayments settings' } )
		);

		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( mockNavigate ).toHaveBeenCalledWith( {
			to: '/settings/payments/woopayments',
		} );
	} );

	it( 'prompts before leaving via the main-page or Payments breadcrumbs when dirty', async () => {
		makeReady( true );
		render( <Stage /> );

		await userEvent.click(
			screen.getByRole( 'link', { name: 'Payments' } )
		);
		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Discard unsaved changes?',
			} )
		).toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		);
		await waitFor( () => {
			expect(
				screen.queryByRole( 'alertdialog' )
			).not.toBeInTheDocument();
		} );

		await userEvent.click(
			screen.getByRole( 'link', { name: 'WooPayments settings' } )
		);
		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Discard unsaved changes?',
			} )
		).toBeInTheDocument();
		expect( mockNavigate ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		expect( entityRecordState.edit ).toHaveBeenCalledWith( savedRecord );
		expect( mockNavigate ).toHaveBeenCalledWith( {
			to: '/settings/payments/woopayments',
		} );
	} );

	it( 'shows a success notice, invalidates the main record, and restores focus when dismissed', async () => {
		makeReady( true );
		const { container } = render( <Stage /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);

		await waitFor( () => {
			expect(
				screen.getAllByText( 'Settings saved.' ).length
			).toBeGreaterThan( 0 );
		} );
		expect( mockInvalidateResolution ).toHaveBeenCalledWith(
			'getEntityRecord',
			[ 'woo_settings_payments', 'woopayments', 'woopayments' ]
		);

		const closeButton = screen.getByRole( 'button', { name: 'Dismiss' } );
		await userEvent.click( closeButton );

		expect(
			screen.queryByRole( 'button', { name: 'Dismiss' } )
		).not.toBeInTheDocument();
		expect( container.ownerDocument.activeElement ).not.toBe(
			container.ownerDocument.body
		);
	} );

	it( 'shows an error notice when saving rejects', async () => {
		makeReady( true );
		entityRecordState.save.mockRejectedValue(
			new Error( 'Request failed.' )
		);
		render( <Stage /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);

		await waitFor( () => {
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
				'Request failed.'
			);
		} );
		expect( mockInvalidateResolution ).not.toHaveBeenCalled();
	} );

	it( 'reverts edits and announces when Discard changes is clicked', async () => {
		makeReady( true );
		render( <Stage /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		expect( entityRecordState.edit ).toHaveBeenCalledWith( savedRecord );
		expect( speak ).toHaveBeenCalledWith( 'Changes discarded.', 'polite' );
	} );
} );
