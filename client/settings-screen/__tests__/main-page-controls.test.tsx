/**
 * External dependencies
 */
import React, { useMemo, useState } from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { useFormValidity } from '@wordpress/dataviews';

/**
 * Internal dependencies
 */
import {
	AccountCommunicationsEmailField,
	getAccountCommunicationsEmailError,
	ManualCaptureField,
	ProtectionLevelField,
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

		// Saving updates the baseline and resets Confirm and blur state.
		await userEvent.click( saveButton );
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();

		// Discarding after another edit restores the draft and hides Confirm.
		await userEvent.clear( emailInput );
		await userEvent.type( emailInput, 'finance@example.com' );
		expect(
			screen.getByLabelText( 'Confirm email address' )
		).toBeInTheDocument();
		await userEvent.click(
			screen.getByRole( 'button', { name: 'Discard changes' } )
		);
		expect( emailInput ).toHaveValue( 'billing@example.com' );
		expect(
			screen.queryByLabelText( 'Confirm email address' )
		).not.toBeInTheDocument();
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

	it( 'shows and focuses Configure without staging Advanced when no rules are configured', async () => {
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

		await userEvent.click( screen.getByLabelText( 'Advanced' ) );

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
		expect( configureLink ).toHaveFocus();
	} );

	it( 'stages Advanced with existing rules so the REST update passes validation', async () => {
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
					current_protection_level: 'basic',
					advanced_fraud_protection_settings: existingRules,
				} }
				onChange={ onChange }
			/>
		);

		await userEvent.click( screen.getByLabelText( 'Advanced' ) );

		expect( onChange ).toHaveBeenCalledWith( {
			current_protection_level: 'advanced',
			advanced_fraud_protection_settings: [
				{
					key: 'avs_verification',
					outcome: 'block',
					check: {},
				},
			],
		} );
	} );

	it( 'restages Advanced when reverting a Basic draft on a store already saved as Advanced', async () => {
		const registry = createMockCoreRegistry( {
			current_protection_level: 'advanced',
			advanced_fraud_protection_settings: [],
		} );
		const onChange = jest.fn();
		render(
			<RegistryProvider value={ registry }>
				<ProtectionLevelField
					data={ {
						current_protection_level: 'basic',
						advanced_fraud_protection_settings: [],
					} }
					onChange={ onChange }
				/>
			</RegistryProvider>
		);

		await userEvent.click( screen.getByLabelText( 'Advanced' ) );

		expect( onChange ).toHaveBeenCalledWith( {
			current_protection_level: 'advanced',
		} );
	} );
} );
