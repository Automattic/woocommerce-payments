/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import '@testing-library/jest-dom';
import { loadConnectAndInitialize } from '@stripe/connect-js';
import {
	ConnectAccountOnboarding,
	ConnectNotificationBanner,
} from '@stripe/react-connect-js';

/**
 * Internal dependencies
 */
import {
	EmbeddedAccountOnboarding,
	EmbeddedConnectNotificationBanner,
} from 'wcpay/embedded-components';
import { createAccountSession, createKycAccountSession } from '../hooks';

// Mock dependencies
jest.mock( '@stripe/connect-js', () => ( {
	loadConnectAndInitialize: jest.fn( () => ( {
		on: jest.fn(),
		off: jest.fn(),
		destroy: jest.fn(),
	} ) ),
} ) );
jest.mock( '@stripe/react-connect-js', () => ( {
	ConnectComponentsProvider: ( {
		children,
	}: {
		children: React.ReactNode;
	} ) => <>{ children }</>,
	ConnectAccountOnboarding: jest.fn( () => (
		<div data-testid="connect-account-onboarding">Stripe Onboarding</div>
	) ),
	ConnectNotificationBanner: jest.fn( () => (
		<div data-testid="connect-notification-banner">Stripe Notification</div>
	) ),
} ) );

jest.mock( '../hooks', () => ( {
	createKycAccountSession: jest.fn().mockResolvedValue( {
		clientSecret: 'kyc-secret',
		publishableKey: 'pk_test_kyc',
		locale: 'fr_FR',
	} ),
	createAccountSession: jest.fn().mockResolvedValue( {
		clientSecret: 'account-secret',
		publishableKey: 'pk_test_account',
		locale: 'en_GB',
	} ),
} ) );

// Mock onboarding data
const mockOnboardingData = {
	business_type: 'company',
	country: 'US',
	'company.structure': 'single_member_llc',
};

// Tests for EmbeddedAccountOnboarding
describe( 'EmbeddedAccountOnboarding', () => {
	it( 'initializes Stripe with the KYC session and collects currently due requirements', async () => {
		const mockOnExit = jest.fn();
		const mockOnStepChange = jest.fn();

		render(
			<EmbeddedAccountOnboarding
				onboardingData={ mockOnboardingData }
				onExit={ mockOnExit }
				collectPayoutRequirements={ false }
				onStepChange={ mockOnStepChange }
			/>
		);

		expect(
			await screen.findByTestId( 'connect-account-onboarding' )
		).toBeInTheDocument();
		expect(
			jest.mocked( createKycAccountSession ).mock.calls
		).toStrictEqual( [
			[
				{
					business_type: 'company',
					country: 'US',
					'company.structure': 'single_member_llc',
				},
			],
		] );
		expect( createAccountSession ).not.toHaveBeenCalled();
		expect( loadConnectAndInitialize ).toHaveBeenCalledTimes( 1 );
		const [ settings ] = jest.mocked( loadConnectAndInitialize ).mock
			.calls[ 0 ];
		expect( settings ).toMatchObject( {
			publishableKey: 'pk_test_kyc',
			locale: 'fr-FR',
		} );
		await expect( settings.fetchClientSecret() ).resolves.toBe(
			'kyc-secret'
		);
		expect(
			jest.mocked( ConnectAccountOnboarding ).mock.calls[ 0 ][ 0 ]
				.collectionOptions
		).toStrictEqual( {
			fields: 'currently_due',
			futureRequirements: 'omit',
		} );
		expect( mockOnExit ).not.toHaveBeenCalled();
		expect( mockOnStepChange ).not.toHaveBeenCalled();
	} );

	it( 'passes correct props to ConnectAccountOnboarding', async () => {
		const mockOnExit = jest.fn();
		const mockOnStepChange = jest.fn();

		render(
			<EmbeddedAccountOnboarding
				onboardingData={ mockOnboardingData }
				onExit={ mockOnExit }
				collectPayoutRequirements={ true }
				onStepChange={ mockOnStepChange }
			/>
		);

		await screen.findByTestId( 'connect-account-onboarding' );
		const props = jest.mocked( ConnectAccountOnboarding ).mock
			.calls[ 0 ][ 0 ];
		expect( props.collectionOptions ).toStrictEqual( {
			fields: 'eventually_due',
			futureRequirements: 'omit',
		} );
		expect( mockOnStepChange ).not.toHaveBeenCalled();
		expect( mockOnExit ).not.toHaveBeenCalled();

		const expectedStepCalls = [ [ 'stripe_user_authentication' ] ];
		props.onStepChange?.( { step: 'stripe_user_authentication' } );
		expect( mockOnStepChange.mock.calls ).toStrictEqual(
			expectedStepCalls
		);
		expect( mockOnExit ).not.toHaveBeenCalled();

		props.onExit?.();
		expect( mockOnExit.mock.calls ).toStrictEqual( [ [] ] );
		expect( mockOnStepChange.mock.calls ).toStrictEqual(
			expectedStepCalls
		);
	} );
} );

// Tests for EmbeddedConnectNotificationBanner
describe( 'EmbeddedConnectNotificationBanner', () => {
	it( 'initializes the notification banner with the regular account session', async () => {
		const onNotificationsChange = jest.fn();
		render(
			<EmbeddedConnectNotificationBanner
				onNotificationsChange={ onNotificationsChange }
			/>
		);
		expect(
			await screen.findByTestId( 'connect-notification-banner' )
		).toBeInTheDocument();
		expect( jest.mocked( createAccountSession ).mock.calls ).toStrictEqual(
			[ [] ]
		);
		expect( createKycAccountSession ).not.toHaveBeenCalled();
		expect( loadConnectAndInitialize ).toHaveBeenCalledTimes( 1 );
		const [ settings ] = jest.mocked( loadConnectAndInitialize ).mock
			.calls[ 0 ];
		expect( settings ).toMatchObject( {
			publishableKey: 'pk_test_account',
			locale: 'en-GB',
		} );
		await expect( settings.fetchClientSecret() ).resolves.toBe(
			'account-secret'
		);
		const [ banner ] = jest.mocked( ConnectNotificationBanner ).mock
			.calls[ 0 ];
		expect( banner.collectionOptions ).toStrictEqual( {
			fields: 'eventually_due',
			futureRequirements: 'omit',
		} );
		banner.onNotificationsChange?.( { total: 3, actionRequired: 1 } );
		expect( onNotificationsChange.mock.calls ).toStrictEqual( [
			[ { total: 3, actionRequired: 1 } ],
		] );
	} );
} );
