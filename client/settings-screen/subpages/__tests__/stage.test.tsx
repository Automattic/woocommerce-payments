/**
 * External dependencies
 */
import React from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { speak } from '@wordpress/a11y';

/**
 * Internal dependencies
 */
import { beforeSaveFraudRules } from '../../fraud-rules';
import { stage as Stage } from '../stage';

const loadError = new Error( 'The WooPay settings could not load.' );
const viewConfigErrorObj = new Error( 'Layout config failed to load.' );
const savedRecord = { is_woopay_enabled: true };
const editedDraftRecord = { is_woopay_enabled: false };

let fieldsError: unknown;
let viewConfigError: unknown;
let fieldsLoaded = false;
let formConfig: { fields: string[] } | undefined;
let hasFinishedResolution = false;
let isSavingRecord = false;
let isFormValid = true;
let formValidity: Record< string, unknown > | undefined;
let currentSubpage = 'woopay';
let pendingEntityEdits: Record< string, unknown > = {};
let entityRecordState: {
	record: Record< string, unknown > | false;
	editedRecord: Record< string, unknown > | false;
	hasEdits: boolean;
	edit: jest.Mock;
	save: jest.Mock;
};
const mockInvalidateResolution = jest.fn();
const mockResolveGetEntityRecord = jest.fn();
const mockResolveGetViewConfig = jest.fn();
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
							if ( item.to?.startsWith( '/' ) ) {
								event.preventDefault();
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
jest.mock( '@wordpress/data', () =>
	jest.requireActual( 'jest-utils/mock-wordpress-data' ).mockWordPressData( {
		useDispatch: () => ( {
			invalidateResolution: mockInvalidateResolution,
		} ),
		useRegistry: () => ( {
			resolveSelect: () => ( {
				getEntityRecord: mockResolveGetEntityRecord,
				getViewConfig: mockResolveGetViewConfig,
			} ),
			select: () => ( {
				getEntityRecordNonTransientEdits: () => pendingEntityEdits,
				getEntityRecordEdits: () => pendingEntityEdits,
			} ),
		} ),
		useSelect: ( callback: ( select: () => unknown ) => unknown ) =>
			callback( () => ( {
				hasFinishedResolution: () => hasFinishedResolution,
				getResolutionError: ( selector: string ) =>
					selector === 'getViewConfig' ? viewConfigError : undefined,
				isSavingEntityRecord: () => isSavingRecord,
			} ) ),
	} )
);
// WordPress provides the editor package at runtime; it is not installed.
jest.mock( '@wordpress/editor', () => ( { store: 'core/editor' } ), {
	virtual: true,
} );
jest.mock( '@wordpress/route', () => ( {
	useNavigate: () => mockNavigate,
	useParams: () => ( { subpage: currentSubpage } ),
} ) );
jest.mock( '@wordpress/views', () => ( {
	useViewConfig: () => ( { form: formConfig } ),
} ) );
jest.mock( 'dataviews-settings-screen', () => ( {
	DataForm: ( {
		onChange,
	}: {
		onChange: ( edits: Record< string, unknown > ) => void;
	} ) => (
		<div data-testid="subpage-dataform">
			<button
				type="button"
				onClick={ () => onChange( { is_woopay_enabled: false } ) }
			>
				Edit field
			</button>
		</div>
	),
	useFormValidity: () => ( { validity: formValidity, isValid: isFormValid } ),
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
		hasFinishedResolution = true;
		formConfig = { fields: [] };
		entityRecordState = {
			record: savedRecord,
			editedRecord: hasEdits ? editedDraftRecord : savedRecord,
			hasEdits,
			edit: jest.fn(),
			save: jest.fn().mockResolvedValue( undefined ),
		};
	};

	beforeEach( () => {
		fieldsError = undefined;
		viewConfigError = undefined;
		fieldsLoaded = false;
		formConfig = undefined;
		hasFinishedResolution = false;
		isSavingRecord = false;
		isFormValid = true;
		formValidity = undefined;
		currentSubpage = 'woopay';
		pendingEntityEdits = {};
		mockInvalidateResolution.mockReset();
		mockResolveGetEntityRecord.mockReset().mockResolvedValue( savedRecord );
		mockResolveGetViewConfig.mockReset().mockResolvedValue( undefined );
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
				{
					name: 'woopayments/fraud-protection',
					label: 'Advanced fraud protection',
				},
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
			await screen.findByRole( 'button', { name: 'Save changes' } )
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
			await screen.findByRole( 'button', { name: 'Save changes' } )
		);

		await waitFor( () => {
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
				'Request failed.'
			);
		} );
		expect( mockInvalidateResolution ).not.toHaveBeenCalledWith(
			'getEntityRecord',
			[ 'woo_settings_payments', 'woopayments', 'woopayments' ]
		);
	} );

	it( 'reverts edits and announces when Discard changes is clicked', async () => {
		makeReady( true );
		render( <Stage /> );

		await userEvent.click(
			await screen.findByRole( 'button', { name: 'Discard changes' } )
		);

		expect( entityRecordState.edit ).toHaveBeenCalledWith( savedRecord );
		expect( speak ).toHaveBeenCalledWith( 'Changes discarded.', 'polite' );
	} );

	it( 'focuses the page region on arrival and returns focus to the breadcrumb link after cancelling the discard dialog', async () => {
		makeReady( true );
		const { container } = render( <Stage /> );
		const contentRegion = container.querySelector(
			'.wcpay-settings-screen__subpage'
		);

		expect( contentRegion ).toHaveFocus();

		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Save changes' } )
			).toBeInTheDocument()
		);

		const mainPageLink = screen.getByRole( 'link', {
			name: 'WooPayments settings',
		} );
		await userEvent.click( mainPageLink );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		);

		await waitFor( () => {
			expect(
				screen.queryByRole( 'alertdialog' )
			).not.toBeInTheDocument();
		} );
		expect( mainPageLink ).toHaveFocus();
	} );

	it( 'surfaces a getViewConfig error instead of loading forever and retries on reopen', async () => {
		viewConfigError = viewConfigErrorObj;

		render( <Stage /> );

		await waitFor( () =>
			expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
				'Layout config failed to load.'
			)
		);
		expect(
			screen.queryByText( 'Loading settings…' )
		).not.toBeInTheDocument();
		expect( mockInvalidateResolution ).toHaveBeenCalledWith(
			'getViewConfig',
			[ 'woo_settings_payments', 'woopayments/woopay', undefined ]
		);
		expect( mockResolveGetViewConfig ).toHaveBeenCalledWith(
			'woo_settings_payments',
			'woopayments/woopay',
			undefined
		);
	} );

	it( 'keeps the form loading during a reopen reload until the record resolves again', async () => {
		fieldsLoaded = true;
		formConfig = { fields: [] };
		hasFinishedResolution = true;
		entityRecordState = {
			record: savedRecord,
			editedRecord: editedDraftRecord,
			hasEdits: true,
			edit: jest.fn(),
			save: jest.fn().mockResolvedValue( undefined ),
		};
		let resolveReload: ( value?: unknown ) => void = () => undefined;
		mockResolveGetEntityRecord.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					resolveReload = resolve;
				} )
		);
		mockInvalidateResolution.mockImplementation( ( selector ) => {
			if ( selector === 'getEntityRecord' ) {
				hasFinishedResolution = false;
			}
		} );

		const { rerender } = render( <Stage /> );

		expect( mockInvalidateResolution ).toHaveBeenCalledWith(
			'getEntityRecord',
			[ 'woo_settings_payments', 'woopayments/woopay', 'woopayments' ]
		);
		expect( mockResolveGetEntityRecord ).toHaveBeenCalledWith(
			'woo_settings_payments',
			'woopayments/woopay',
			'woopayments'
		);
		expect( screen.getByText( 'Loading settings…' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Save changes' } )
		).not.toBeInTheDocument();

		hasFinishedResolution = true;
		resolveReload( savedRecord );
		rerender( <Stage /> );
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Save changes' } )
			).toBeInTheDocument()
		);
	} );

	it( 'does not open the discard dialog or navigate while a save is running', async () => {
		makeReady( true );
		isSavingRecord = true;
		render( <Stage /> );

		await userEvent.click(
			screen.getByRole( 'link', { name: 'WooPayments settings' } )
		);

		const paymentsLink = screen.getByRole( 'link', { name: 'Payments' } );
		const externalClick = new MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );
		paymentsLink.dispatchEvent( externalClick );

		expect( externalClick.defaultPrevented ).toBe( true );
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( mockNavigate ).not.toHaveBeenCalled();
	} );

	it( 'updates form edits and gates Save and Discard button disabled states', async () => {
		makeReady( false );
		const { rerender } = render( <Stage /> );

		expect(
			await screen.findByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Edit field' } )
		);
		expect( entityRecordState.edit ).toHaveBeenCalledWith( {
			is_woopay_enabled: false,
		} );

		makeReady( true );
		isFormValid = false;
		rerender( <Stage /> );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		).not.toHaveAttribute( 'aria-disabled', 'true' );

		isFormValid = true;
		isSavingRecord = true;
		rerender( <Stage /> );
		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );
		expect(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		).toHaveAttribute( 'aria-disabled', 'true' );

		entityRecordState.edit.mockClear();
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Edit field' } )
		);
		expect( entityRecordState.edit ).not.toHaveBeenCalled();
	} );

	it( 'invalidates the shared record and triggers a reload when reopening an already-loaded sub-page', async () => {
		hasFinishedResolution = true;
		makeReady( false );
		render( <Stage /> );

		expect( mockInvalidateResolution ).toHaveBeenCalledWith(
			'getEntityRecord',
			[ 'woo_settings_payments', 'woopayments/woopay', 'woopayments' ]
		);
		expect( mockResolveGetEntityRecord ).toHaveBeenCalledWith(
			'woo_settings_payments',
			'woopayments/woopay',
			'woopayments'
		);
		await screen.findByRole( 'button', { name: 'Save changes' } );
	} );

	it( 'runs beforeSave before save() so AVS declineOnAVSFailure stays off on reload and rolls back on failure', async () => {
		const originalScreen = window.wcpaySettingsScreen;
		const originalWcpaySettings = ( global as Record< string, unknown > )
			.wcpaySettings;
		currentSubpage = 'fraud-protection';
		makeReady( true );
		const editedData = {
			advanced_fraud_protection_settings: [],
			current_protection_level: 'basic',
		};
		entityRecordState.editedRecord = editedData;
		pendingEntityEdits = { advanced_fraud_protection_settings: [] };

		let avsFlagDuringSave: boolean | undefined;
		entityRecordState.save = jest.fn( async () => {
			avsFlagDuringSave =
				wcpaySettings.accountStatus.fraudProtection
					?.declineOnAVSFailure;
		} );

		const fraudProtection = { declineOnAVSFailure: true };
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				fraudProtection,
			},
		};
		const afterSave = jest.fn();
		const fraudEntityName = 'woopayments/fraud-protection';
		window.wcpaySettingsScreen = {
			fieldParts: {},
			beforeSave: {
				[ fraudEntityName ]: beforeSaveFraudRules,
			},
			afterSave: {
				[ fraudEntityName ]: afterSave,
			},
		};

		try {
			const { rerender } = render( <Stage /> );

			await userEvent.click(
				await screen.findByRole( 'button', { name: 'Save changes' } )
			);

			await waitFor( () => {
				expect( afterSave ).toHaveBeenCalledWith(
					editedData,
					pendingEntityEdits
				);
			} );
			// The flag was updated BEFORE save() resolved so reloading cards sees false.
			expect( avsFlagDuringSave ).toBe( false );
			expect( fraudProtection.declineOnAVSFailure ).toBe( false );

			// Verify rollback restores declineOnAVSFailure and skips afterSave when save() rejects.
			afterSave.mockClear();
			fraudProtection.declineOnAVSFailure = true;
			entityRecordState.save = jest
				.fn()
				.mockRejectedValue( new Error( 'Save failed.' ) );
			rerender( <Stage /> );

			await userEvent.click(
				await screen.findByRole( 'button', { name: 'Save changes' } )
			);

			await waitFor( () => {
				expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
					'Save failed.'
				);
			} );
			expect( afterSave ).not.toHaveBeenCalled();
			expect(
				wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
			).toBe( true );
		} finally {
			window.wcpaySettingsScreen = originalScreen;
			( global as Record< string, unknown > ).wcpaySettings =
				originalWcpaySettings;
		}
	} );

	it( 'surfaces top-level and card-nested validation errors only when Save is blocked on dirty edits', async () => {
		makeReady( false );
		isFormValid = false;
		formValidity = {
			'button-style': {
				children: {
					payment_request_button_border_radius: {
						custom: {
							type: 'invalid',
							message: 'Corner radius must be between 0 and 30.',
						},
					},
				},
			},
		};

		const { rerender } = render( <Stage /> );
		expect(
			screen.queryByText( 'Corner radius must be between 0 and 30.' )
		).not.toBeInTheDocument();

		makeReady( true );
		rerender( <Stage /> );

		await waitFor( () => {
			expect(
				screen.getAllByText( 'Corner radius must be between 0 and 30.' )
					.length
			).toBeGreaterThan( 0 );
		} );
	} );

	it( 'announces that the settings are loading in a status region', () => {
		fieldsError = undefined;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
			entities: [ { name: 'woopayments/woopay', label: 'WooPay' } ],
		};

		render( <Stage /> );

		expect(
			screen
				.getAllByRole( 'status' )
				.some(
					( region ) => region.textContent === 'Loading settings…'
				)
		).toBe( true );
	} );

	it( 'disables Save while a field is busy and remounts the form on Discard', async () => {
		const originalScreen = window.wcpaySettingsScreen;
		window.wcpaySettingsScreen = { fieldParts: {} };
		makeReady( true );

		try {
			render( <Stage /> );
			const saveButton = await screen.findByRole( 'button', {
				name: 'Save changes',
			} );
			const initialForm = screen.getByTestId( 'subpage-dataform' );
			expect( saveButton ).not.toHaveAttribute( 'aria-disabled', 'true' );

			act( () => {
				window.wcpaySettingsScreen?.setSubpageBusy?.( true );
			} );
			expect( saveButton ).toHaveAttribute( 'aria-disabled', 'true' );
			await userEvent.click( saveButton );
			expect( entityRecordState.save ).not.toHaveBeenCalled();

			act( () => {
				window.wcpaySettingsScreen?.setSubpageBusy?.( false );
			} );
			expect( saveButton ).not.toHaveAttribute( 'aria-disabled', 'true' );

			await userEvent.click(
				screen.getByRole( 'button', { name: 'Discard changes' } )
			);
			expect( screen.getByTestId( 'subpage-dataform' ) ).not.toBe(
				initialForm
			);
		} finally {
			window.wcpaySettingsScreen = originalScreen;
		}
	} );
} );
