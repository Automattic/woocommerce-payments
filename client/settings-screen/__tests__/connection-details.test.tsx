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

describe( 'ConnectionDetails', () => {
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
			payoutsUrl: 'https://example.com/payouts',
			overviewUrl: 'https://example.com/overview',
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'shows Live status and confirms before switching to test mode', () => {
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
			screen.getByText(
				'In live mode, customers are charged for their orders.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View payouts' } )
		).toHaveAttribute( 'href', 'https://example.com/payouts' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		);
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByText( 'Are you sure you want to enable test mode?' )
		).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( onChange ).not.toHaveBeenCalled();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Enable' } ) );
		expect( onChange ).toHaveBeenCalledWith( {
			is_test_mode_enabled: true,
		} );
	} );

	it( 'switches from test mode to live mode directly', () => {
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
			screen.getByRole( 'button', { name: 'Switch to live mode' } )
		);
		expect( onChange ).toHaveBeenCalledWith( {
			is_test_mode_enabled: false,
		} );
	} );

	it( 'locks switching for test accounts and renders Test badge', () => {
		// The settings endpoint reports the effective mode, which is test for a test account.
		const item = {
			is_test_mode_onboarding: true,
			is_test_mode_enabled: true,
		};

		const { rerender } = render( <ConnectionStatusBadge item={ item } /> );
		expect( screen.getByText( 'Test' ) ).toBeInTheDocument();

		const onChange = jest.fn();
		rerender( <ConnectionDetails data={ item } onChange={ onChange } /> );
		const button = screen.getByRole( 'button', {
			name: 'Switch to live mode',
		} );
		expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( button ).toHaveAccessibleDescription(
			'In test mode, orders are simulated and customers aren’t charged. Test accounts stay in test mode until you activate payments.'
		);
		fireEvent.click( button );
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'explains why the mode is locked in development mode', () => {
		render(
			<ConnectionDetails
				data={ {
					is_dev_mode_enabled: true,
					is_test_mode_enabled: true,
				} }
				onChange={ jest.fn() }
			/>
		);

		expect(
			screen.getByRole( 'button', { name: 'Switch to live mode' } )
		).toHaveAccessibleDescription(
			'In test mode, orders are simulated and customers aren’t charged. You can’t switch modes while development mode is on.'
		);
	} );

	it( 'shows live mode when a filter turns test mode off in development mode', () => {
		render(
			<ConnectionDetails
				data={ {
					is_dev_mode_enabled: true,
					is_test_mode_enabled: false,
				} }
				onChange={ jest.fn() }
			/>
		);

		expect( screen.getByText( 'Live' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		).toHaveAccessibleDescription(
			'In live mode, customers are charged for their orders. You can’t switch modes while development mode is on.'
		);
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
