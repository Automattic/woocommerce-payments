/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import {
	ConnectionDetails,
	ConnectionStatusBadge,
} from '../connection-details';
import { recordEvent } from 'wcpay/tracks';

jest.mock( 'wcpay/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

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
		jest.clearAllMocks();
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'shows Live status and confirms before switching to test mode', async () => {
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
			screen.getByText( 'WooPayments is accepting real payments.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View payouts' } )
		).toHaveAttribute( 'href', 'https://example.com/payouts' );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		);
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByText( 'Are you sure you want to enable test mode?' )
		).toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Cancel' } )
		);
		expect( onChange ).not.toHaveBeenCalled();
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_test_mode_modal_exit',
			{ source: 'wcadmin-settings-screen' }
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		);
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Enable' } )
		);
		expect( recordEvent ).toHaveBeenCalledWith( 'wcpay_test_mode_enabled', {
			source: 'wcadmin-settings-screen',
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			is_test_mode_enabled: true,
		} );
	} );

	it( 'switches from test mode to live mode directly and records the event', async () => {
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

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Switch to live mode' } )
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_test_mode_disabled',
			{ source: 'wcadmin-settings-screen' }
		);
		expect( onChange ).toHaveBeenCalledWith( {
			is_test_mode_enabled: false,
		} );
	} );

	it.each( [
		[
			'test accounts',
			{ is_test_mode_onboarding: true, is_test_mode_enabled: false },
			false,
		],
		[
			'development mode',
			{ is_dev_mode_enabled: true, is_test_mode_enabled: false },
			true,
		],
	] )(
		'locks switching for %s and renders Test badge',
		async ( unused, item, expectDevModeHint ) => {
			const { rerender } = render(
				<ConnectionStatusBadge item={ item } />
			);
			expect( screen.getByText( 'Test' ) ).toBeInTheDocument();

			const onChange = jest.fn();
			rerender(
				<ConnectionDetails data={ item } onChange={ onChange } />
			);
			const button = screen.getByRole( 'button', {
				name: 'Switch to live mode',
			} );
			expect( button ).toHaveAttribute( 'aria-disabled', 'true' );
			if ( expectDevModeHint ) {
				expect( button ).toHaveAttribute(
					'aria-describedby',
					'wcpay-settings-screen-dev-mode-hint'
				);
				expect(
					screen.getByText(
						'Dev mode is active, so test mode cannot be disabled.'
					)
				).toBeInTheDocument();
			} else {
				expect( button ).not.toHaveAttribute( 'aria-describedby' );
			}
			await userEvent.click( button );
			expect( onChange ).not.toHaveBeenCalled();
		}
	);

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
