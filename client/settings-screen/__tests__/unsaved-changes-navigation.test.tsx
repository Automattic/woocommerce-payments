/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { dispatch, select } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	FraudRulesLink,
	getInAppSettingsPath,
	useUnsavedChangesNavigation,
} from '../unsaved-changes-navigation';

jest.mock( '@wordpress/data', () => {
	const mockSelect = jest.fn();
	const mockDispatch = jest.fn();
	return jest
		.requireActual( 'jest-utils/mock-wordpress-data' )
		.mockWordPressData( {
			select: mockSelect,
			dispatch: mockDispatch,
			useRegistry: () => ( {
				select: mockSelect,
				dispatch: mockDispatch,
			} ),
		} );
} );

const baseUrl =
	'http://example.test/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments';

describe( 'getInAppSettingsPath', () => {
	it( 'extracts paths for the main page and its sub-pages', () => {
		expect(
			getInAppSettingsPath(
				'http://example.test/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments',
				'woopayments',
				baseUrl
			)
		).toBe( '/settings/payments/woopayments' );

		expect(
			getInAppSettingsPath(
				'http://example.test/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Ffraud-protection',
				'woopayments',
				baseUrl
			)
		).toBe( '/settings/payments/woopayments/fraud-protection' );
	} );

	it( 'returns null for external links, other origins, path prefix mismatches, and classic URLs', () => {
		expect(
			getInAppSettingsPath(
				'https://woocommerce.com/document/woopayments/',
				'woopayments',
				baseUrl
			)
		).toBeNull();

		expect(
			getInAppSettingsPath(
				'https://other.test/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Ffraud-protection',
				'woopayments',
				baseUrl
			)
		).toBeNull();

		expect(
			getInAppSettingsPath(
				'http://example.test/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments-extra',
				'woopayments',
				baseUrl
			)
		).toBeNull();

		expect(
			getInAppSettingsPath(
				'http://example.test/wp-admin/admin.php?page=wc-settings&tab=checkout',
				'woopayments',
				baseUrl
			)
		).toBeNull();
	} );
} );

describe( 'FraudRulesLink', () => {
	const mockNavigate = jest.fn();
	const mockEditEntityRecord = jest.fn();
	const savedRecord = { current_protection_level: 'basic' };
	let hasEdits = false;
	let isSaving = false;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;
	const originalScreen = window.wcpaySettingsScreen;

	beforeEach( () => {
		hasEdits = false;
		isSaving = false;
		mockNavigate.mockReset();
		mockEditEntityRecord.mockReset();
		( select as jest.Mock ).mockReturnValue( {
			hasEditsForEntityRecord: () => hasEdits,
			isSavingEntityRecord: () => isSaving,
			getEntityRecord: () => savedRecord,
		} );
		( dispatch as jest.Mock ).mockReturnValue( {
			editEntityRecord: mockEditEntityRecord,
		} );
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
			fraudRulesUrl: `${ window.location.origin }/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Ffraud-protection`,
		};
		window.wcpaySettingsScreen = {
			fieldParts: {},
			useNavigate: () => mockNavigate,
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
		window.wcpaySettingsScreen = originalScreen;
	} );

	it( 'navigates directly when there are no unsaved edits', async () => {
		render( <FraudRulesLink /> );

		await userEvent.click(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} )
		);

		expect( mockNavigate ).toHaveBeenCalledWith( {
			to: '/settings/payments/woopayments/fraud-protection',
		} );
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
	} );

	it( 'prompts to discard edits and stays on the page when Keep editing is clicked', async () => {
		hasEdits = true;
		render( <FraudRulesLink /> );

		await userEvent.click(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} )
		);

		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Discard unsaved changes?',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Your changes will be lost if you leave this page.'
			)
		).toBeInTheDocument();
		expect( mockNavigate ).not.toHaveBeenCalled();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Keep editing' } )
		);

		await waitFor( () => {
			expect(
				screen.queryByRole( 'alertdialog' )
			).not.toBeInTheDocument();
		} );
		expect( mockEditEntityRecord ).not.toHaveBeenCalled();
		expect( mockNavigate ).not.toHaveBeenCalled();
	} );

	it( 'discards edits and navigates when Discard changes is confirmed', async () => {
		hasEdits = true;
		render( <FraudRulesLink /> );

		await userEvent.click(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		await waitFor( () => {
			expect(
				screen.queryByRole( 'alertdialog' )
			).not.toBeInTheDocument();
		} );
		expect( mockEditEntityRecord ).toHaveBeenCalledWith(
			'woo_settings_payments',
			'woopayments',
			'woopayments',
			{ current_protection_level: 'basic' }
		);
		expect( mockNavigate ).toHaveBeenCalledWith( {
			to: '/settings/payments/woopayments/fraud-protection',
		} );
	} );

	it( 'does not intercept modified clicks so opening in a new tab works', () => {
		hasEdits = true;
		let defaultPreventedOnBubble = true;
		render(
			// Capture bubble defaultPrevented without letting jsdom attempt a real navigation.
			// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
			<div
				onClick={ ( event ) => {
					defaultPreventedOnBubble = event.defaultPrevented;
					event.preventDefault();
				} }
			>
				<FraudRulesLink />
			</div>
		);

		fireEvent.click(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} ),
			{
				metaKey: true,
			}
		);

		expect( defaultPreventedOnBubble ).toBe( false );
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( mockNavigate ).not.toHaveBeenCalled();
	} );

	it( 'blocks navigation with preventDefault without opening the dialog while saving', async () => {
		hasEdits = true;
		isSaving = true;
		let defaultPreventedOnBubble = false;
		render(
			// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
			<div
				onClick={ ( event ) => {
					defaultPreventedOnBubble = event.defaultPrevented;
					event.preventDefault();
				} }
			>
				<FraudRulesLink />
			</div>
		);

		const link = screen.getByRole( 'link', {
			name: 'Configure advanced fraud protection rules',
		} );
		const clickEvent = new MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );
		fireEvent( link, clickEvent );

		expect( clickEvent.defaultPrevented ).toBe( true );
		expect( defaultPreventedOnBubble ).toBe( false );
		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( mockNavigate ).not.toHaveBeenCalled();
	} );

	it( 'keeps the discard dialog open without discarding if a save starts before Confirm', async () => {
		hasEdits = true;
		render( <FraudRulesLink /> );

		await userEvent.click(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} )
		);
		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Discard unsaved changes?',
			} )
		).toBeInTheDocument();

		isSaving = true;
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		expect(
			screen.getByRole( 'alertdialog', {
				name: 'Discard unsaved changes?',
			} )
		).toBeInTheDocument();
		expect( mockEditEntityRecord ).not.toHaveBeenCalled();
		expect( mockNavigate ).not.toHaveBeenCalled();
	} );

	it( 'discards edits and navigates externally when confirming Discard on an external link', async () => {
		const onDiscard = jest.fn();
		const navigateExternal = jest.fn();
		const Harness = () => {
			const { handleLinkClick, dialog } = useUnsavedChangesNavigation( {
				hasEdits: () => true,
				onDiscard,
				navigate: mockNavigate,
				guardExternalLinks: true,
				navigateExternal,
			} );
			return (
				<div onClickCapture={ handleLinkClick }>
					<a href="http://localhost/wp-admin/admin.php?page=wc-settings&tab=checkout">
						Payments
					</a>
					{ dialog }
				</div>
			);
		};

		render( <Harness /> );

		await userEvent.click(
			screen.getByRole( 'link', { name: 'Payments' } )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);

		expect( onDiscard ).toHaveBeenCalledTimes( 1 );
		expect( navigateExternal ).toHaveBeenCalledWith(
			'http://localhost/wp-admin/admin.php?page=wc-settings&tab=checkout'
		);
	} );
} );
