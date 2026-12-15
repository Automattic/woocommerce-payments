/** @format **/

/**
 * External dependencies
 */
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import AdvancedSettings from '..';
import {
	useMultiCurrency,
	useWCPaySubscriptions,
	useDevMode,
	useDebugLog,
	useSettings,
	useStripeBilling,
	useStripeBillingMigration,
	useManualCapture,
} from 'wcpay/data/settings';

jest.mock( 'wcpay/data/settings', () => ( {
	useSettings: jest.fn(),
	useMultiCurrency: jest.fn(),
	useWCPaySubscriptions: jest.fn(),
	useDevMode: jest.fn(),
	useDebugLog: jest.fn(),
	useStripeBilling: jest.fn(),
	useStripeBillingMigration: jest.fn(),
	useManualCapture: jest.fn(),
} ) );

describe( 'AdvancedSettings', () => {
	beforeEach( () => {
		useMultiCurrency.mockReturnValue( [ false, jest.fn() ] );
		useWCPaySubscriptions.mockReturnValue( [ false, true, jest.fn() ] );
		useDevMode.mockReturnValue( false );
		useDebugLog.mockReturnValue( [ false, jest.fn() ] );
		useSettings.mockReturnValue( { isLoading: false, isSaving: false } );
		useStripeBilling.mockReturnValue( [ false, jest.fn() ] );
		useStripeBillingMigration.mockReturnValue( [
			false,
			0,
			0,
			jest.fn(),
			false,
			false,
		] );
		useManualCapture.mockReturnValue( [ false ] );
	} );

	test( 'toggles the advanced settings section', () => {
		render( <AdvancedSettings /> );
		// The advanced settings section is expanded by default.
		expect( screen.queryByText( 'Debug mode' ) ).toBeInTheDocument();
	} );

	describe( 'subscriptions section', () => {
		const WCS_ACTIVE = true;
		const WCS_INACTIVE = false;
		const US_STORE = true;
		const NON_US_STORE = false;

		const statusText = /WooCommerce Subscriptions is active/;
		const optionalLeadInText =
			'Optionally, US stores can use Stripe Billing instead for future subscriptions.';

		let originalWcpaySettings;

		const renderWith = (
			isSubscriptionsActive,
			isStripeBillingEligible
		) => {
			global.wcpaySettings = {
				...originalWcpaySettings,
				isSubscriptionsActive,
				isStripeBillingEligible,
			};
			return render( <AdvancedSettings /> );
		};

		beforeEach( () => {
			originalWcpaySettings = global.wcpaySettings;
		} );

		afterEach( () => {
			global.wcpaySettings = originalWcpaySettings;
		} );

		it( 'tells US merchants that WooCommerce Subscriptions is handling subscriptions, above the Stripe Billing option', () => {
			renderWith( WCS_ACTIVE, US_STORE );

			const status = screen.getByText( statusText );
			const stripeBillingToggle = screen.getByLabelText(
				'Enable Stripe Billing for future subscriptions'
			);

			expect(
				screen.getAllByRole( 'heading', { name: 'Subscriptions' } )
			).toHaveLength( 1 );
			expect(
				// eslint-disable-next-line no-bitwise
				status.compareDocumentPosition( stripeBillingToggle ) &
					Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy();
			expect(
				screen.getByRole( 'link', {
					name: 'Manage subscription settings',
				} )
			).toHaveAttribute(
				'href',
				'admin.php?page=wc-settings&tab=subscriptions'
			);
		} );

		it( 'presents Stripe Billing to US merchants as an optional alternative', () => {
			renderWith( WCS_ACTIVE, US_STORE );

			const status = screen.getByText( statusText );
			const leadIn = screen.getByText( optionalLeadInText );
			const stripeBillingToggle = screen.getByLabelText(
				'Enable Stripe Billing for future subscriptions'
			);

			expect(
				// eslint-disable-next-line no-bitwise
				status.compareDocumentPosition( leadIn ) &
					Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy();
			expect(
				// eslint-disable-next-line no-bitwise
				leadIn.compareDocumentPosition( stripeBillingToggle ) &
					Node.DOCUMENT_POSITION_FOLLOWING
			).toBeTruthy();
		} );

		it( 'keeps the Stripe Billing setting for US stores already using it', () => {
			useStripeBilling.mockReturnValue( [ true, jest.fn() ] );

			renderWith( WCS_ACTIVE, US_STORE );

			expect(
				screen.getByLabelText(
					'Enable Stripe Billing for future subscriptions'
				)
			).toBeChecked();
		} );

		it( 'shows the subscriptions status to non-US merchants instead of an empty section', () => {
			renderWith( WCS_ACTIVE, NON_US_STORE );

			expect(
				screen.getByRole( 'heading', { name: 'Subscriptions' } )
			).toBeInTheDocument();
			expect( screen.getByText( statusText ) ).toBeInTheDocument();
			expect(
				screen.queryByText( optionalLeadInText )
			).not.toBeInTheDocument();
			expect(
				screen.queryByText(
					'Enable Stripe Billing for future subscriptions'
				)
			).not.toBeInTheDocument();
		} );

		it( 'keeps the deprecated WooPayments subscriptions toggle when WooCommerce Subscriptions is not active', () => {
			renderWith( WCS_INACTIVE, US_STORE );

			expect(
				screen.getByLabelText( 'Enable Subscriptions with WooPayments' )
			).toBeDisabled();
			expect( screen.queryByText( statusText ) ).not.toBeInTheDocument();
			expect(
				screen.queryByText(
					'Enable Stripe Billing for future subscriptions'
				)
			).not.toBeInTheDocument();
		} );
	} );
} );
