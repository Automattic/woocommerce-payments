/** @format */

/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import { userEvent as user } from 'jest-utils/user-event-timers';
import { createRegistry, RegistryProvider } from '@wordpress/data';

/**
 * Internal dependencies
 */
import PaymentMethodsSection from '..';
import BuyNowPayLaterSection from 'wcpay/settings/buy-now-pay-later-section';
import ManualCaptureControl from 'wcpay/settings/transactions/manual-capture-control';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import { store } from 'wcpay/data/settings';
import { upeCapabilityStatuses } from 'wcpay/settings/constants';
import DuplicatedPaymentMethodsContext from 'wcpay/settings/settings-manager/duplicated-payment-methods-context';

jest.mock( 'wcpay/data/pm-promotions', () => ( {
	usePmPromotions: jest
		.fn()
		.mockReturnValue( { pmPromotions: [], isLoading: false } ),
} ) );
jest.mock( 'multi-currency/interface/data', () => ( {
	useCurrencies: jest.fn().mockReturnValue( { isLoading: true } ),
	useEnabledCurrencies: jest.fn().mockReturnValue( {} ),
} ) );

const methodRow = ( name ) =>
	within( screen.getByRole( 'checkbox', { name } ).closest( 'li' ) );

describe( 'PaymentMethodsSection', () => {
	const originalSettings = global.wcpaySettings;
	let registry;
	let settings;

	const renderSection = ( ui = <PaymentMethodsSection /> ) =>
		render(
			<RegistryProvider value={ registry }>{ ui }</RegistryProvider>
		);

	beforeEach( () => {
		registry = createRegistry();
		registry.register( store );
		settings = registry.dispatch( store );
		settings.updateSettings( {
			available_payment_method_ids: [ 'card' ],
			enabled_payment_method_ids: [],
		} );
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

	it( 'renders payment methods', () => {
		settings.updateSettings( {
			available_payment_method_ids: [
				'card',
				'au_becs_debit',
				'sepa_debit',
				'klarna',
			],
			enabled_payment_method_ids: [ 'card', 'sepa_debit' ],
		} );

		renderSection();

		const card = screen.getByRole( 'checkbox', {
			name: 'Credit / Debit Cards',
		} );
		const becs = screen.getByRole( 'checkbox', {
			name: 'BECS Direct Debit',
		} );
		const sepa = screen.getByRole( 'checkbox', {
			name: 'SEPA Direct Debit',
		} );
		const klarna = screen.queryByRole( 'checkbox', { name: 'Klarna' } );

		// BNPLs should not be present
		expect( klarna ).not.toBeInTheDocument();
		expect( card ).toBeChecked();
		expect( sepa ).toBeChecked();
		expect( becs ).not.toBeChecked();
	} );

	it( 'renders notice pills on inactive and pending payment methods', () => {
		settings.updateSettings( {
			available_payment_method_ids: [
				'card',
				'au_becs_debit',
				'bancontact',
				'eps',
				'ideal',
				'p24',
				'sepa_debit',
			],
			payment_method_statuses: {
				card_payments: {
					status: upeCapabilityStatuses.ACTIVE,
					requirements: [],
				},
				au_becs_debit_payments: {
					status: upeCapabilityStatuses.INACTIVE,
					requirements: [],
				},
				bancontact_payments: {
					status: upeCapabilityStatuses.INACTIVE,
					requirements: [],
				},
				eps_payments: {
					status: upeCapabilityStatuses.PENDING_APPROVAL,
					requirements: [],
				},
				ideal_payments: {
					status: upeCapabilityStatuses.INACTIVE,
					requirements: [],
				},
				p24_payments: {
					status: upeCapabilityStatuses.INACTIVE,
					requirements: [],
				},
				sepa_debit_payments: {
					status: upeCapabilityStatuses.PENDING_VERIFICATION,
					requirements: [ 'individual.identification_number' ],
				},
			},
		} );

		renderSection();

		const cards = methodRow( 'Credit / Debit Cards' );
		expect(
			cards.queryAllByText( /pending|more information (?:is )?needed/i )
		).toHaveLength( 0 );

		for ( const name of [
			'BECS Direct Debit',
			'Bancontact',
			'iDEAL | Wero',
			'Przelewy24 (P24)',
		] ) {
			const row = methodRow( name );
			expect(
				row.getAllByText( 'More information needed' )[ 0 ]
			).toBeVisible();
			expect(
				row.getByText(
					/More information is needed to finish setting up this payment method/
				)
			).toBeVisible();
		}

		const eps = methodRow( 'EPS' );
		expect( eps.getAllByText( 'Approval pending' )[ 0 ] ).toBeVisible();
		expect(
			eps.getByText(
				"This payment method is pending approval. It won't be available at checkout until it's approved."
			)
		).toBeVisible();

		const sepa = methodRow( 'SEPA Direct Debit' );
		expect(
			sepa.getAllByText( 'Pending verification' )[ 0 ]
		).toBeVisible();
		expect(
			sepa.getByRole( 'link', { name: 'Payments overview' } )
		).toBeVisible();
	} );

	it( 'renders the activation modal when requirements exist for the payment method', async () => {
		settings.updateSettings( {
			available_payment_method_ids: [ 'bancontact' ],
			enabled_payment_method_ids: [ 'card' ],
			payment_method_statuses: {
				bancontact_payments: {
					status: upeCapabilityStatuses.UNREQUESTED,
					requirements: [ 'company.tax_id' ],
				},
			},
		} );

		renderSection();

		const bancontactCheckbox = screen.getByRole( 'checkbox', {
			name: 'Bancontact',
		} );
		expect( bancontactCheckbox ).not.toBeChecked();

		jest.useFakeTimers();

		try {
			await user.click( bancontactCheckbox );
			jest.runOnlyPendingTimers();

			const dialog = screen.getByRole( 'dialog', {
				name: 'One more step to enable Bancontact',
			} );
			expect(
				within( dialog ).getByText(
					/You need to provide more information to enable Bancontact on your checkout/
				)
			).toBeVisible();
			expect( bancontactCheckbox ).not.toBeChecked();
			expect(
				registry.select( store ).getEnabledPaymentMethodIds()
			).toStrictEqual( [ 'card' ] );

			await user.click(
				within( dialog ).getByRole( 'button', { name: 'Continue' } )
			);

			expect( bancontactCheckbox ).toBeChecked();
			expect(
				registry.select( store ).getEnabledPaymentMethodIds()
			).toStrictEqual( [ 'card', 'bancontact' ] );
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		} finally {
			jest.useRealTimers();
		}
	} );

	it( 'disables an already active payment method without confirmation modal', async () => {
		settings.updateSettings( {
			available_payment_method_ids: [ 'bancontact' ],
			enabled_payment_method_ids: [ 'card', 'bancontact' ],
			payment_method_statuses: {
				bancontact_payments: {
					status: upeCapabilityStatuses.ACTIVE,
					requirements: [],
				},
			},
		} );

		renderSection();

		const bancontactCheckbox = screen.getByLabelText( 'Bancontact' );
		expect( bancontactCheckbox ).toBeChecked();

		await user.click( bancontactCheckbox );

		expect( bancontactCheckbox ).not.toBeChecked();
		expect(
			registry.select( store ).getEnabledPaymentMethodIds()
		).toStrictEqual( [ 'card' ] );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByText(
				/Your customers will no longer be able to pay using Bancontact\./
			)
		).not.toBeInTheDocument();
	} );

	it( "renders the setup tooltip correctly when multi currency is disabled and store currency doesn't support the LPM", () => {
		global.wcpaySettings.isMultiCurrencyEnabled = false;
		global.wcpaySettings.storeCurrency = 'TRY';
		settings.updateSettings( {
			available_payment_method_ids: [ 'bancontact' ],
			enabled_payment_method_ids: [ 'bancontact' ],
			payment_method_statuses: {
				bancontact_payments: {
					status: upeCapabilityStatuses.ACTIVE,
					requirements: [],
				},
			},
		} );

		renderSection();

		// Checkbox should be rendered.
		expect( screen.queryByLabelText( 'Bancontact' ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Bancontact' ) ).toBeEnabled();

		expect(
			screen.queryByText( /Bancontact requires the EUR currency\./, {
				ignore: '.a11y-speak-region',
			} )
		).toBeInTheDocument();
	} );

	it( 'should not render duplicate notices when they have been dismissed', () => {
		const GATEWAYS_ENABLING_CARD = [ 'other_gateway' ];
		renderSection(
			<DuplicatedPaymentMethodsContext.Provider
				value={ {
					duplicates: { card: GATEWAYS_ENABLING_CARD },
					dismissedDuplicateNotices: {
						card: GATEWAYS_ENABLING_CARD,
					},
					setDismissedDuplicateNotices: jest.fn(),
				} }
			>
				<PaymentMethodsSection />
			</DuplicatedPaymentMethodsContext.Provider>
		);

		expect(
			screen.queryByText(
				'This payment method is enabled by other extensions. Review extensions to improve the shopper experience.'
			)
		).not.toBeInTheDocument();
	} );

	it( 'should render duplicate notice when they have not been dismissed', () => {
		renderSection(
			<DuplicatedPaymentMethodsContext.Provider
				value={ {
					duplicates: { card: '' },
					dismissedDuplicateNotices: {},
					setDismissedDuplicateNotices: jest.fn(),
				} }
			>
				<PaymentMethodsSection />
			</DuplicatedPaymentMethodsContext.Provider>
		);

		expect(
			screen.queryByText(
				'This payment method is enabled by other extensions. Review extensions to improve the shopper experience.'
			)
		).toBeInTheDocument();
	} );

	it( 'restores incompatible selections when manual capture is turned off before saving', async () => {
		const enabled = [
			PAYMENT_METHOD_IDS.CARD,
			PAYMENT_METHOD_IDS.BANCONTACT,
			PAYMENT_METHOD_IDS.KLARNA,
		];
		settings.updateSettings( {
			available_payment_method_ids: [
				...enabled,
				PAYMENT_METHOD_IDS.AFFIRM,
			],
			enabled_payment_method_ids: enabled,
		} );
		renderSection(
			<>
				<PaymentMethodsSection />
				<BuyNowPayLaterSection />
				<ManualCaptureControl />
			</>
		);
		const manualCapture = screen.getByLabelText( 'Enable manual capture' );
		const bancontact = screen.getByLabelText( 'Bancontact' );
		const klarna = screen.getByLabelText( 'Klarna' );

		expect( bancontact ).toBeChecked();

		await user.click( manualCapture );
		await user.click(
			screen.getByRole( 'button', { name: 'Enable manual capture' } )
		);

		expect( bancontact ).toBeDisabled();
		expect( bancontact ).not.toBeChecked();
		expect( screen.getByLabelText( 'Credit / Debit Cards' ) ).toBeChecked();
		expect( klarna ).toBeChecked();

		await user.click( klarna );
		await user.click( manualCapture );

		expect( bancontact ).toBeEnabled();
		expect( bancontact ).toBeChecked();
		expect( screen.getByLabelText( 'Affirm' ) ).not.toBeChecked();
		expect( klarna ).not.toBeChecked();
	} );

	it( 'should show manual capture banner when manual capture is enabled', () => {
		settings.updateIsManualCaptureEnabled( true );

		renderSection();

		expect(
			screen.queryByText(
				/Manual capture is enabled, so any payment methods that don't support it have been automatically disabled/i,
				{
					ignore: '.a11y-speak-region',
				}
			)
		).toBeInTheDocument();
	} );

	it( 'should not show manual capture banner when manual capture is disabled', () => {
		renderSection();

		expect(
			screen.queryByText(
				/Manual capture is enabled, so any payment methods that don't support it have been automatically disabled/i,
				{
					ignore: '.a11y-speak-region',
				}
			)
		).not.toBeInTheDocument();
	} );
} );
