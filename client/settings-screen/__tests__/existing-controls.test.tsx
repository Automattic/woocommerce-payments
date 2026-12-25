/**
 * External dependencies
 */
import React from 'react';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { PaymentMethods } from '../existing-controls';
import { useEnabledPaymentMethodIds } from 'wcpay/data/settings';

jest.mock( 'wcpay/settings/payment-methods-section', () => ( {
	PaymentMethodsControl: () => {
		const [ , setEnabledMethods ] = useEnabledPaymentMethodIds();
		return (
			<button
				type="button"
				onClick={ () => setEnabledMethods( [ 'card', 'klarna' ] ) }
			>
				Toggle checkout method
			</button>
		);
	},
} ) );

jest.mock( 'wcpay/settings/buy-now-pay-later-section', () => ( {
	BuyNowPayLaterControl: ( { children }: React.PropsWithChildren ) => (
		<div data-testid="bnpl-control">{ children }</div>
	),
} ) );

jest.mock( 'wcpay/settings/express-checkout', () => ( {
	ExpressCheckoutControl: () => (
		<div data-testid="express-checkout-control">
			Express methods
			<a
				href={ `${ window.location.origin }/wp-admin/admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments%2Fwoopay` }
			>
				Customize WooPay
			</a>
		</div>
	),
} ) );

describe( 'PaymentMethods', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			dismissedDuplicateNotices: {},
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'switches between payment method tabs, forwards edits through onChange, and guards express checkout sub-page links', async () => {
		const parent = createRegistry();
		(
			parent as unknown as { register: ( store: unknown ) => void }
		 ).register( coreStore );
		const coreDispatch = parent.dispatch( 'core' ) as {
			addEntities: ( entities: Record< string, unknown >[] ) => void;
			receiveEntityRecords: (
				kind: string,
				name: string,
				record: Record< string, unknown >
			) => void;
			finishResolution: ( selector: string, args: unknown[] ) => void;
		};
		coreDispatch.addEntities( [
			{
				kind: 'woo_settings_payments',
				name: 'woopayments',
				key: 'id',
				baseURL: '/test/settings',
			},
		] );
		coreDispatch.receiveEntityRecords(
			'woo_settings_payments',
			'woopayments',
			{
				id: 'woopayments',
				enabled_payment_method_ids: [ 'card' ],
				duplicated_payment_method_ids: {},
			}
		);
		coreDispatch.finishResolution( 'getEntityRecord', [
			'woo_settings_payments',
			'woopayments',
			'woopayments',
		] );

		const mockNavigate = jest.fn();
		const originalScreen = window.wcpaySettingsScreen;
		window.wcpaySettingsScreen = {
			fieldParts: {},
			useNavigate: () => mockNavigate,
		};

		try {
			const onChange = jest.fn();
			render(
				<RegistryProvider value={ parent }>
					<PaymentMethods data={ {} } onChange={ onChange } />
				</RegistryProvider>
			);

			await userEvent.click(
				screen.getByRole( 'button', { name: 'Toggle checkout method' } )
			);
			expect( onChange ).toHaveBeenCalledWith( {
				enabled_payment_method_ids: [ 'card', 'klarna' ],
			} );

			await userEvent.click(
				screen.getByRole( 'tab', { name: 'Buy now, pay later' } )
			);
			expect( screen.getByTestId( 'bnpl-control' ) ).toBeInTheDocument();

			await userEvent.click(
				screen.getByRole( 'tab', { name: 'Express checkouts' } )
			);
			expect(
				screen.getByTestId( 'express-checkout-control' )
			).toBeInTheDocument();

			await userEvent.click(
				screen.getByRole( 'link', { name: 'Customize WooPay' } )
			);
			expect( mockNavigate ).toHaveBeenCalledWith( {
				to: '/settings/payments/woopayments/woopay',
			} );
		} finally {
			window.wcpaySettingsScreen = originalScreen;
		}
	} );
} );
