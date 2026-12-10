/**
 * External dependencies
 */
import React from 'react';
import { fireEvent, render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import {
	ConnectionDetails,
	ConnectionStatusBadge,
} from '../connection-details';

// The saved settings record, which the status badge reads. Undefined until it loads.
let mockSavedRecord: Record< string, unknown > | undefined;
// Only the main page's entity, as WooCommerce registers it, has the saved record.
jest.mock( '@wordpress/core-data', () => ( {
	useEntityRecord: ( kind: string, name: string, id: string ) => ( {
		record:
			kind === 'woo_settings_payments' &&
			name === 'woopayments' &&
			id === 'woopayments'
				? mockSavedRecord
				: undefined,
	} ),
} ) );

describe( 'ConnectionDetails', () => {
	// jsdom has no PointerEvent, which the checkbox creates on click.
	const originalPointerEvent = window.PointerEvent;
	beforeAll( () => {
		window.PointerEvent ??= MouseEvent as typeof PointerEvent;
	} );
	afterAll( () => {
		window.PointerEvent = originalPointerEvent;
	} );

	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				paymentsEnabled: true,
				deposits: { status: 'enabled' },
			},
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
			payoutsUrl: 'https://example.com/payouts',
			overviewUrl: 'https://example.com/overview',
		};
	} );

	afterEach( () => {
		mockSavedRecord = undefined;
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'shows Live status and confirms before enabling test mode when ticked', () => {
		mockSavedRecord = { is_test_mode_enabled: false };
		const onChange = jest.fn();
		render(
			<ConnectionDetails
				data={ {
					is_test_mode_enabled: false,
					deposit_status: 'enabled',
				} }
				onChange={ onChange }
			/>
		);

		expect( screen.getByText( 'Live' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View payouts' } )
		).toHaveAttribute( 'href', 'https://example.com/payouts' );

		const testMode = screen.getByRole( 'checkbox', {
			name: 'Enable test mode',
		} );
		expect( testMode ).not.toBeChecked();
		expect( testMode ).toHaveAccessibleDescription(
			'In test mode, orders are simulated and customers aren’t charged.'
		);
		fireEvent.click( testMode );
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByText( 'Are you sure you want to enable test mode?' )
		).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( onChange ).not.toHaveBeenCalled();

		fireEvent.click( testMode );
		fireEvent.click( screen.getByRole( 'button', { name: 'Enable' } ) );
		expect( onChange ).toHaveBeenCalledWith( {
			is_test_mode_enabled: true,
		} );
	} );

	it( 'disables test mode directly when unticked', () => {
		const onChange = jest.fn();
		render(
			<ConnectionDetails
				data={ {
					is_test_mode_enabled: true,
					is_test_mode_onboarding: false,
					is_dev_mode_enabled: false,
					deposit_status: 'enabled',
				} }
				onChange={ onChange }
			/>
		);

		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Enable test mode' } )
		);
		expect( onChange ).toHaveBeenCalledWith( {
			is_test_mode_enabled: false,
		} );
	} );

	it( 'keeps the badge on the saved mode until the change is saved', () => {
		mockSavedRecord = { is_test_mode_enabled: false };
		const draft = { is_test_mode_enabled: true };

		const { rerender } = render(
			<ConnectionDetails data={ draft } onChange={ jest.fn() } />
		);
		expect(
			screen.getByRole( 'checkbox', { name: 'Enable test mode' } )
		).toBeChecked();
		expect( screen.getByText( 'Live' ) ).toBeInTheDocument();

		rerender( <ConnectionStatusBadge /> );
		expect( screen.getByText( 'Live' ) ).toBeInTheDocument();
	} );

	it( 'shows no status before the saved settings load', () => {
		const { container } = render( <ConnectionStatusBadge /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows no status when the saved settings have no mode', () => {
		mockSavedRecord = { id: 'woopayments' };
		const { container } = render( <ConnectionStatusBadge /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'locks test mode for test accounts and renders Test badge', () => {
		// The settings endpoint reports the effective mode, which is test for a test account.
		const item = {
			is_test_mode_onboarding: true,
			is_test_mode_enabled: true,
		};
		mockSavedRecord = item;

		const { rerender } = render( <ConnectionStatusBadge /> );
		expect( screen.getByText( 'Test' ) ).toBeInTheDocument();

		const onChange = jest.fn();
		rerender( <ConnectionDetails data={ item } onChange={ onChange } /> );
		const testMode = screen.getByRole( 'checkbox', {
			name: 'Enable test mode',
		} );
		expect( testMode ).toBeChecked();
		expect( testMode ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( testMode ).toHaveAccessibleDescription(
			'In test mode, orders are simulated and customers aren’t charged. You can’t change this while using a test account.'
		);
		fireEvent.click( testMode );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'shows live mode without contradicting the lock when a filter turns test mode off for a test account', () => {
		const item = {
			is_test_mode_onboarding: true,
			is_test_mode_enabled: false,
		};
		mockSavedRecord = item;
		render( <ConnectionDetails data={ item } onChange={ jest.fn() } /> );

		expect( screen.getByText( 'Live' ) ).toBeInTheDocument();
		const testMode = screen.getByRole( 'checkbox', {
			name: 'Enable test mode',
		} );
		expect( testMode ).not.toBeChecked();
		expect( testMode ).toHaveAccessibleDescription(
			'In test mode, orders are simulated and customers aren’t charged. You can’t change this while using a test account.'
		);
	} );

	it( 'explains why test mode is locked in development mode', () => {
		render(
			<ConnectionDetails
				data={ {
					is_dev_mode_enabled: true,
					is_test_mode_onboarding: true,
					is_test_mode_enabled: true,
				} }
				onChange={ jest.fn() }
			/>
		);

		const testMode = screen.getByRole( 'checkbox', {
			name: 'Enable test mode',
		} );
		expect( testMode ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( testMode ).toHaveAccessibleDescription(
			'In test mode, orders are simulated and customers aren’t charged. You can’t change this while development mode is on.'
		);
	} );

	it( 'shows no payment or payout status when they could not be loaded', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { error: true },
		};

		render(
			<ConnectionDetails
				data={ { is_test_mode_enabled: false, deposit_status: '' } }
				onChange={ jest.fn() }
			/>
		);

		expect( screen.queryByText( 'Restricted' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Active' ) ).not.toBeInTheDocument();
		expect(
			screen.getAllByText(
				'This status couldn’t be loaded. Refresh the page to try again.'
			)
		).toHaveLength( 2 );
	} );

	it( 'falls back to the account’s payout status when the setting is empty', () => {
		render(
			<ConnectionDetails
				data={ { is_test_mode_enabled: false, deposit_status: '' } }
				onChange={ jest.fn() }
			/>
		);

		expect( screen.getAllByText( 'Active' ) ).toHaveLength( 2 );
		expect(
			screen.getByText( 'Payouts are sent to your bank account.' )
		).toBeInTheDocument();
	} );

	it( 'shows Restricted status with overview links when payments and payouts are disabled', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				paymentsEnabled: false,
				deposits: { status: 'blocked' },
			},
		};

		render(
			<ConnectionDetails
				data={ {
					is_test_mode_enabled: false,
					deposit_status: 'blocked',
				} }
				onChange={ jest.fn() }
			/>
		);

		expect( screen.getAllByText( 'Restricted' ) ).toHaveLength( 2 );
		expect(
			screen.getAllByRole( 'link', { name: 'View payments overview' } )
		).toHaveLength( 2 );
	} );
} );
