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
} from '../unsaved-changes-navigation';

jest.mock( '@wordpress/data', () => ( {
	select: jest.fn(),
	dispatch: jest.fn(),
} ) );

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

	it( 'returns null for external links and classic WooCommerce settings URLs', () => {
		expect(
			getInAppSettingsPath(
				'https://woocommerce.com/document/woopayments/',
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
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;
	const originalScreen = window.wcpaySettingsScreen;

	beforeEach( () => {
		hasEdits = false;
		mockNavigate.mockReset();
		mockEditEntityRecord.mockReset();
		( select as jest.Mock ).mockReturnValue( {
			hasEditsForEntityRecord: () => hasEdits,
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
		render( <FraudRulesLink /> );

		fireEvent.click(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} ),
			{
				metaKey: true,
			}
		);

		expect( screen.queryByRole( 'alertdialog' ) ).not.toBeInTheDocument();
		expect( mockNavigate ).not.toHaveBeenCalled();
	} );

	it( 'prompts via beforeunload only when there are unsaved edits', () => {
		render( <FraudRulesLink /> );

		const cleanEvent = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( cleanEvent );
		expect( cleanEvent.defaultPrevented ).toBe( false );

		hasEdits = true;
		const dirtyEvent = new Event( 'beforeunload', { cancelable: true } );
		window.dispatchEvent( dirtyEvent );
		expect( dirtyEvent.defaultPrevented ).toBe( true );
	} );
} );
