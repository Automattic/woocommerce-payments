/**
 * External dependencies
 */
import React from 'react';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { act, render, screen } from '@testing-library/react';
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

	it.each( [
		[
			'Live to Test',
			false,
			true,
			'Live',
			'Test',
			'WooPayments is still accepting real payments. Save changes to switch to test mode.',
		],
		[
			'Test to Live',
			true,
			false,
			'Test',
			'Live',
			'WooPayments is still in test mode. Save changes to switch to live mode.',
		],
	] )(
		'keeps the saved status while a %s switch is unsaved and allows cancelling',
		async (
			unused,
			savedIsTest,
			draftIsTest,
			savedBadge,
			hiddenBadge,
			expectedCopy
		) => {
			const registry = createRegistry();
			const saved = {
				id: 'woopayments',
				is_test_mode_enabled: savedIsTest,
				deposit_status: 'enabled',
			};
			registry.registerStore( 'core', {
				reducer: () => ( {} ),
				selectors: {
					getEntityRecord: () => saved,
					isSavingEntityRecord: () => false,
					getLastEntitySaveError: () => null,
				},
			} );

			const onChange = jest.fn();
			render(
				<RegistryProvider value={ registry }>
					<ConnectionDetails
						data={ {
							is_test_mode_enabled: draftIsTest,
							deposit_status: 'enabled',
						} }
						onChange={ onChange }
					/>
				</RegistryProvider>
			);

			expect( screen.getByText( savedBadge ) ).toBeInTheDocument();
			expect( screen.queryByText( hiddenBadge ) ).not.toBeInTheDocument();
			expect( screen.getByText( expectedCopy ) ).toBeInTheDocument();

			await userEvent.click(
				screen.getByRole( 'button', { name: 'Cancel switch' } )
			);
			expect( onChange ).toHaveBeenCalledWith( {
				is_test_mode_enabled: savedIsTest,
			} );
		}
	);

	it( 're-fetches the entity record when a save settles with an error', () => {
		const registry = createRegistry();
		const invalidateResolution = jest.fn( () => ( {
			type: 'INVALIDATE_RESOLUTION',
		} ) );
		const saved = {
			id: 'woopayments',
			is_test_mode_enabled: false,
			deposit_status: 'enabled',
		};
		type MockSaveState = { isSaving: boolean; savingError: unknown };
		registry.registerStore( 'core', {
			reducer: (
				state: MockSaveState = { isSaving: true, savingError: null },
				action: {
					type: string;
					isSaving?: boolean;
					savingError?: unknown;
				}
			): MockSaveState =>
				action.type === 'SET_SAVE_STATE'
					? {
							isSaving: Boolean( action.isSaving ),
							savingError: action.savingError ?? null,
						}
					: state,
			selectors: {
				getEntityRecord: () => saved,
				isSavingEntityRecord: ( state: MockSaveState ) =>
					state.isSaving,
				getLastEntitySaveError: ( state: MockSaveState ) =>
					state.savingError,
			},
			actions: {
				invalidateResolution,
				setSaveState: ( isSaving: boolean, savingError: unknown ) => ( {
					type: 'SET_SAVE_STATE',
					isSaving,
					savingError,
				} ),
			},
		} );

		render(
			<RegistryProvider value={ registry }>
				<ConnectionDetails data={ saved } onChange={ jest.fn() } />
			</RegistryProvider>
		);
		expect( invalidateResolution ).not.toHaveBeenCalled();

		act( () => {
			(
				registry.dispatch( 'core' ) as {
					setSaveState: (
						isSaving: boolean,
						savingError: unknown
					) => void;
				}
			 ).setSaveState( false, new Error( 'Account update failed' ) );
		} );

		expect( invalidateResolution ).toHaveBeenCalledWith(
			'getEntityRecord',
			[ 'woo_settings_payments', 'woopayments', 'woopayments' ]
		);
	} );

	it( 'shows Disabled when the gateway is disabled and Unknown when account status lookup fails', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { error: 'lookup_failed' },
		};

		render(
			<ConnectionDetails
				data={ {
					is_wcpay_enabled: false,
					is_test_mode_enabled: false,
				} }
				onChange={ jest.fn() }
			/>
		);

		expect( screen.getByText( 'Disabled' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'WooPayments is disabled at checkout.' )
		).toBeInTheDocument();
		expect( screen.getByText( 'Unknown' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'Active' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'Restricted' ) ).not.toBeInTheDocument();
	} );
} );
