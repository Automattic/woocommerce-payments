/**
 * External dependencies
 */
import React, { useMemo, useState } from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { useFormValidity } from '@wordpress/dataviews/wp';

/**
 * Internal dependencies
 */
import {
	AccountCommunicationsEmailField,
	getAccountCommunicationsEmailError,
	ManualCaptureField,
	ProtectionLevelField,
	StripeBillingField,
} from '../main-page-controls';
import { Settings } from '../shared';

const createMockCoreRegistry = ( initialSaved: Settings ) => {
	const registry = createRegistry();
	type MockState = { saved: Settings; isSaving: boolean };
	registry.registerStore( 'core', {
		reducer: (
			state: MockState = { saved: initialSaved, isSaving: false },
			action: { type: string; saved?: Settings; isSaving?: boolean }
		): MockState => {
			if ( action.type === 'SET_SAVED' ) {
				return { ...state, saved: action.saved ?? state.saved };
			}
			if ( action.type === 'SET_SAVING' ) {
				return { ...state, isSaving: Boolean( action.isSaving ) };
			}
			return state;
		},
		actions: {
			setSaved: ( saved: Settings ) => ( { type: 'SET_SAVED', saved } ),
			setSaving: ( isSaving: boolean ) => ( {
				type: 'SET_SAVING',
				isSaving,
			} ),
		},
		selectors: {
			getEntityRecord: ( state: MockState ) => state.saved,
			isSavingEntityRecord: ( state: MockState ) => state.isSaving,
		},
	} );
	return registry;
};

describe( 'AccountCommunicationsEmailField', () => {
	it( 'requires matching confirmation via useFormValidity, resets on save/discard, and preserves help aria-describedby', async () => {
		const initialData: Settings = {
			account_communications_email: 'owner@example.com',
		};
		const registry = createMockCoreRegistry( initialData );
		const onChangeSpy = jest.fn();

		const Harness = () => {
			const [ data, setData ] = useState< Settings >( initialData );
			const fields = useMemo(
				() => [
					{
						id: 'account_communications_email',
						type: 'email' as const,
						isValid: { custom: getAccountCommunicationsEmailError },
					},
				],
				[]
			);
			const form = useMemo(
				() => ( { fields: [ 'account_communications_email' ] } ),
				[]
			);
			const { isValid } = useFormValidity( data, fields, form );
			return (
				<RegistryProvider value={ registry }>
					<button
						type="button"
						disabled={ ! isValid }
						onClick={ () =>
							registry.dispatch( 'core' ).setSaved( { ...data } )
						}
					>
						Save changes
					</button>
					<button
						type="button"
						onClick={ () =>
							setData(
								registry.select( 'core' ).getEntityRecord()
							)
						}
					>
						Discard changes
					</button>
					<AccountCommunicationsEmailField
						data={ data }
						onChange={ ( edits ) => {
							onChangeSpy( edits );
							setData( ( prev ) => ( { ...prev, ...edits } ) );
						} }
					/>
				</RegistryProvider>
			);
		};

		render( <Harness /> );
		const saveButton = screen.getByRole( 'button', {
			name: 'Save changes',
		} );
		const emailInput = screen.getByLabelText(
			'Notification email address'
		);

		expect( saveButton ).toBeEnabled();
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();

		// Clearing or entering an invalid address hides Confirm, blocks Save, and preserves help aria-describedby.
		await userEvent.clear( emailInput );
		await userEvent.tab();
		await waitFor( () => expect( saveButton ).toBeDisabled() );
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();
		expect( emailInput ).toHaveAttribute(
			'aria-describedby',
			'wcpay-settings-screen-communications-email__help wcpay-settings-screen-communications-email-error'
		);
		expect(
			getAccountCommunicationsEmailError( {
				account_communications_email: 'unconfirmed:',
			} )
		).toBe( 'Please enter a valid email address.' );

		// Valid changed address shows Confirm and blocks Save until confirmed.
		await userEvent.type( emailInput, 'billing@example.com' );
		const confirmInput = screen.getByLabelText( 'Confirm email address' );
		await waitFor( () => expect( saveButton ).toBeDisabled() );

		// Mismatched confirmation shows inline error on blur and keeps Save disabled.
		await userEvent.type( confirmInput, 'typo@example.com' );
		await userEvent.tab();
		expect(
			screen.getByText(
				'Email addresses do not match. Please re-enter your email address.',
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();
		expect( saveButton ).toBeDisabled();

		// Typing back to saved email clears stale confirmation state.
		await userEvent.clear( emailInput );
		await userEvent.type( emailInput, 'owner@example.com' );
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();

		await userEvent.clear( emailInput );
		await userEvent.type( emailInput, 'billing@example.com' );
		const freshConfirmInput = screen.getByLabelText(
			'Confirm email address'
		);
		expect( freshConfirmInput ).toHaveValue( '' );

		// Matching confirmation enables Save and emits only the clean email key.
		await userEvent.type( freshConfirmInput, 'billing@example.com' );
		await waitFor( () => expect( saveButton ).toBeEnabled() );
		expect( onChangeSpy ).toHaveBeenLastCalledWith( {
			account_communications_email: 'billing@example.com',
		} );

		// Saving updates the baseline and resets Confirm so a subsequent edit starts with an empty Confirm field.
		await userEvent.click( saveButton );
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();
		await userEvent.clear( emailInput );
		await userEvent.type( emailInput, 'accounts@example.com' );
		expect( screen.getByLabelText( 'Confirm email address' ) ).toHaveValue(
			''
		);

		// Discarding after another edit restores the draft and hides Confirm.
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);
		expect( emailInput ).toHaveValue( 'billing@example.com' );
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();
	} );

	it( 'mounts cleanly with a pending unconfirmed draft', () => {
		const registry = createMockCoreRegistry( {
			account_communications_email: 'owner@example.com',
		} );
		render(
			<RegistryProvider value={ registry }>
				<AccountCommunicationsEmailField
					data={ {
						account_communications_email:
							'unconfirmed:new@example.com',
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);

		expect(
			screen.getByLabelText( 'Notification email address' )
		).toHaveValue( 'new@example.com' );
		expect( screen.getByLabelText( 'Confirm email address' ) ).toHaveValue(
			''
		);
	} );
} );

describe( 'ManualCaptureField', () => {
	it( 'confirms before enabling manual capture and lists affected payment methods', async () => {
		const onChange = jest.fn();
		render(
			<ManualCaptureField
				data={ {
					is_manual_capture_enabled: false,
					is_stripe_billing_enabled: false,
					enabled_payment_method_ids: [
						'card',
						'bancontact',
						'affirm',
						'afterpay_clearpay',
						'link',
					],
				} }
				onChange={ onChange }
			/>
		);

		const toggle = screen.getByLabelText( 'Enable manual capture' );
		await userEvent.click( toggle );
		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByText(
				/The following payment methods don't support manual capture and will be disabled: Bancontact, Affirm, Afterpay\./,
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Cancel' } )
		);
		expect( onChange ).not.toHaveBeenCalled();

		await userEvent.click( toggle );
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Enable manual capture' } )
		);
		expect( onChange ).toHaveBeenCalledWith( {
			is_manual_capture_enabled: true,
		} );
	} );

	it( 'disables manual capture without a modal, allows turning off when both flags are enabled, and blocks turning on when Stripe Billing is active', async () => {
		const onChange = jest.fn();
		const { rerender } = render(
			<ManualCaptureField
				data={ {
					is_manual_capture_enabled: true,
					is_stripe_billing_enabled: true,
				} }
				onChange={ onChange }
			/>
		);

		const toggle = screen.getByLabelText( 'Enable manual capture' );
		expect( toggle ).toBeEnabled();
		await userEvent.click( toggle );
		expect( onChange ).toHaveBeenCalledWith( {
			is_manual_capture_enabled: false,
		} );

		rerender(
			<ManualCaptureField
				data={ {
					is_manual_capture_enabled: false,
					is_stripe_billing_enabled: true,
				} }
				onChange={ onChange }
			/>
		);
		expect( toggle ).toBeDisabled();
		expect(
			screen.getByText(
				'Manual capture is not available when Stripe Billing is active.',
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();
	} );
} );

describe( 'ProtectionLevelField', () => {
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			fraudRulesUrl: 'https://example.com/fraud-protection',
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'shows Configure without staging Advanced or stealing focus when no rules are configured', async () => {
		const onChange = jest.fn();
		render(
			<ProtectionLevelField
				data={ {
					current_protection_level: 'basic',
					advanced_fraud_protection_settings: [],
				} }
				onChange={ onChange }
			/>
		);

		const advancedRadio = screen.getByLabelText( 'Advanced' );
		await userEvent.click( advancedRadio );

		expect( onChange ).not.toHaveBeenCalled();
		expect(
			screen.getByText(
				'Configure at least one risk filter to enable Advanced protection.',
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();
		const configureLink = screen.getByRole( 'link', {
			name: 'Configure advanced fraud protection rules',
		} );
		expect( configureLink ).toHaveAttribute(
			'href',
			'https://example.com/fraud-protection'
		);
		expect( configureLink ).not.toHaveFocus();
	} );

	it( 'stages Advanced when existing rules are present', async () => {
		const onChange = jest.fn();
		const existingRules = [
			{
				key: 'avs_verification',
				outcome: 'block',
				check: {},
			},
		];
		render(
			<ProtectionLevelField
				data={ {
					current_protection_level: 'standard',
					advanced_fraud_protection_settings: existingRules,
				} }
				onChange={ onChange }
			/>
		);

		await userEvent.click( screen.getByLabelText( 'Advanced' ) );

		expect( onChange ).toHaveBeenCalledWith( {
			current_protection_level: 'advanced',
		} );
	} );

	it( 'disables risk level selection while settings are saving', () => {
		const registry = createMockCoreRegistry( {
			current_protection_level: 'basic',
		} );
		act( () => {
			void registry.dispatch( 'core' ).setSaving( true );
		} );

		render(
			<RegistryProvider value={ registry }>
				<ProtectionLevelField
					data={ {
						current_protection_level: 'basic',
						advanced_fraud_protection_settings: [],
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);

		expect( screen.getByLabelText( 'Basic' ) ).toBeDisabled();
		expect( screen.getByLabelText( 'Advanced' ) ).toBeDisabled();
	} );
} );

describe( 'StripeBillingField', () => {
	it( 'warns about automatic subscription migration when disabling Stripe Billing with active subscriptions', () => {
		const registry = createMockCoreRegistry( {
			is_stripe_billing_enabled: true,
			stripe_billing_subscription_count: 3,
		} );
		const { rerender } = render(
			<RegistryProvider value={ registry }>
				<StripeBillingField
					data={ {
						is_stripe_billing_enabled: false,
						is_manual_capture_enabled: false,
						stripe_billing_subscription_count: 3,
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);

		expect(
			screen.getByText(
				/There are currently 3 customer subscriptions using Stripe Billing/,
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();

		rerender(
			<RegistryProvider value={ registry }>
				<StripeBillingField
					data={ {
						is_stripe_billing_enabled: false,
						is_manual_capture_enabled: false,
						stripe_billing_subscription_count: 0,
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);
		expect(
			screen.queryByText( /using Stripe Billing for payment processing/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).not.toBeInTheDocument();

		// Stays hidden while saved on and still toggled on.
		rerender(
			<RegistryProvider value={ registry }>
				<StripeBillingField
					data={ {
						is_stripe_billing_enabled: true,
						is_manual_capture_enabled: false,
						stripe_billing_subscription_count: 3,
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);
		expect(
			screen.queryByText( /using Stripe Billing for payment processing/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).not.toBeInTheDocument();

		// Stays hidden when Stripe Billing was already saved off.
		const savedOffRegistry = createMockCoreRegistry( {
			is_stripe_billing_enabled: false,
			stripe_billing_subscription_count: 3,
		} );
		rerender(
			<RegistryProvider value={ savedOffRegistry }>
				<StripeBillingField
					data={ {
						is_stripe_billing_enabled: false,
						is_manual_capture_enabled: false,
						stripe_billing_subscription_count: 3,
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);
		expect(
			screen.queryByText( /using Stripe Billing for payment processing/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).not.toBeInTheDocument();
	} );

	it( 'explains why Stripe Billing is disabled when manual capture is active and disables while saving', () => {
		const registry = createMockCoreRegistry( {
			is_stripe_billing_enabled: false,
		} );
		const { rerender } = render(
			<RegistryProvider value={ registry }>
				<StripeBillingField
					data={ {
						is_stripe_billing_enabled: false,
						is_manual_capture_enabled: true,
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);

		expect(
			screen.getByLabelText(
				'Enable Stripe Billing for future subscriptions'
			)
		).toBeDisabled();
		expect(
			screen.getByText( /Stripe Billing is not available with/, {
				selector: '.wcpay-inline-notice__content',
			} )
		).toBeInTheDocument();

		act( () => {
			void registry.dispatch( 'core' ).setSaving( true );
		} );
		rerender(
			<RegistryProvider value={ registry }>
				<StripeBillingField
					data={ {
						is_stripe_billing_enabled: true,
						is_manual_capture_enabled: false,
					} }
					onChange={ jest.fn() }
				/>
			</RegistryProvider>
		);
		expect(
			screen.getByLabelText(
				'Enable Stripe Billing for future subscriptions'
			)
		).toBeDisabled();
	} );

	it( 'clears declineOnAVSFailure when saved level transitions to Basic, but not on initial load', () => {
		const originalWcpaySettings = ( global as Record< string, unknown > )
			.wcpaySettings;
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				fraudProtection: { declineOnAVSFailure: true },
			},
		};
		const registry = createMockCoreRegistry( {} );

		try {
			render(
				<RegistryProvider value={ registry }>
					<ProtectionLevelField
						data={ {
							current_protection_level: 'basic',
							advanced_fraud_protection_settings: [],
						} }
						onChange={ jest.fn() }
					/>
				</RegistryProvider>
			);

			// Initial resolution to Basic must not clear declineOnAVSFailure.
			act( () => {
				void registry.dispatch( 'core' ).setSaved( {
					current_protection_level: 'basic',
				} );
			} );
			expect(
				wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
			).toBe( true );

			// Transitioning from Advanced to Basic after a save clears the flag.
			act( () => {
				void registry.dispatch( 'core' ).setSaved( {
					current_protection_level: 'advanced',
				} );
			} );
			act( () => {
				void registry.dispatch( 'core' ).setSaved( {
					current_protection_level: 'basic',
				} );
			} );

			expect(
				wcpaySettings.accountStatus.fraudProtection?.declineOnAVSFailure
			).toBe( false );
		} finally {
			( global as Record< string, unknown > ).wcpaySettings =
				originalWcpaySettings;
		}
	} );
} );
