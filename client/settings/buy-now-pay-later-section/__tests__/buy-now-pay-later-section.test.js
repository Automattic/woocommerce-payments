/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { setupUserWithFakeTimers } from 'jest-utils/user-event-timers';
import BuyNowPayLaterSection from '..';
import { store } from 'wcpay/data/settings';
import { upeCapabilityStatuses } from 'wcpay/settings/constants';

jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: jest
		.fn()
		.mockReturnValue( { pmPromotions: [], isLoading: false } ),
} ) );

describe( 'BuyNowPayLaterSection', () => {
	const originalSettings = global.wcpaySettings;
	let registry;
	let settings;

	const renderSection = () =>
		render(
			<RegistryProvider value={ registry }>
				<BuyNowPayLaterSection />
			</RegistryProvider>
		);

	beforeEach( () => {
		registry = createRegistry();
		registry.register( store );
		settings = registry.dispatch( store );
		settings.finishResolution( 'getSettings', [] );
		global.wcpaySettings = {
			isMultiCurrencyEnabled: true,
			storeCurrency: 'USD',
			accountEmail: 'admin@example.com',
		};
	} );

	afterEach( () => {
		global.wcpaySettings = originalSettings;
	} );

	test( 'payment methods are rendered correctly', () => {
		settings.updateSettings( {
			available_payment_method_ids: [
				'card',
				'bancontact',
				'klarna',
				'afterpay_clearpay',
				'affirm',
			],
			enabled_payment_method_ids: [ 'card', 'affirm' ],
		} );

		renderSection();

		expect(
			screen.queryByRole( 'checkbox', {
				name: 'Credit / Debit Cards',
			} )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Klarna',
			} )
		).not.toBeChecked();
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Affirm',
			} )
		).toBeChecked();
	} );

	it( 'should render the activation modal when requirements exist for the payment method', async () => {
		settings.updateSettings( {
			available_payment_method_ids: [ 'affirm' ],
			enabled_payment_method_ids: [ 'card' ],
			payment_method_statuses: {
				affirm_payments: {
					status: upeCapabilityStatuses.UNREQUESTED,
					requirements: [ 'company.tax_id' ],
				},
			},
		} );

		renderSection();

		const affirmCheckbox = screen.getByRole( 'checkbox', {
			name: 'Affirm',
		} );
		expect( affirmCheckbox ).not.toBeChecked();

		const user = setupUserWithFakeTimers();

		try {
			await user.click( affirmCheckbox );
			jest.runOnlyPendingTimers();

			const dialog = screen.getByRole( 'dialog', {
				name: 'One more step to enable Affirm',
			} );
			expect(
				within( dialog ).getByText(
					/You need to provide more information to enable Affirm on your checkout/
				)
			).toBeVisible();
			expect( affirmCheckbox ).not.toBeChecked();
			expect(
				registry.select( store ).getEnabledPaymentMethodIds()
			).toStrictEqual( [ 'card' ] );

			await user.click(
				within( dialog ).getByRole( 'button', { name: 'Continue' } )
			);

			expect( affirmCheckbox ).toBeChecked();
			expect(
				registry.select( store ).getEnabledPaymentMethodIds()
			).toStrictEqual( [ 'card', 'affirm' ] );
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'should disable an already active payment method without confirmation modal', async () => {
		settings.updateSettings( {
			available_payment_method_ids: [ 'affirm' ],
			enabled_payment_method_ids: [ 'card', 'affirm' ],
			payment_method_statuses: {
				affirm_payments: {
					status: upeCapabilityStatuses.ACTIVE,
					requirements: [],
				},
			},
		} );

		renderSection();

		const affirmCheckbox = screen.queryByRole( 'checkbox', {
			name: /Affirm/,
		} );

		expect( affirmCheckbox ).toBeInTheDocument();
		expect( affirmCheckbox ).toBeChecked();

		await userEvent.click( affirmCheckbox );

		expect( affirmCheckbox ).not.toBeChecked();
		expect(
			registry.select( store ).getEnabledPaymentMethodIds()
		).toStrictEqual( [ 'card' ] );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByText(
				/Your customers will no longer be able to pay using Affirm\./
			)
		).not.toBeInTheDocument();
	} );
} );
