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

let mockBuyNowPayLaterMethodIds: string[] = [];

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
	useBuyNowPayLaterMethodIds: () => mockBuyNowPayLaterMethodIds,
	BuyNowPayLaterControl: ( { methodIds }: { methodIds: string[] } ) => (
		<div data-testid="bnpl-control">{ methodIds.join( ',' ) }</div>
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

const createSettingsParentRegistry = () => {
	const parent = createRegistry();
	( parent as unknown as { register: ( store: unknown ) => void } ).register(
		coreStore
	);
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
	coreDispatch.receiveEntityRecords( 'woo_settings_payments', 'woopayments', {
		id: 'woopayments',
		enabled_payment_method_ids: [ 'card' ],
		duplicated_payment_method_ids: {},
	} );
	coreDispatch.finishResolution( 'getEntityRecord', [
		'woo_settings_payments',
		'woopayments',
		'woopayments',
	] );
	return parent;
};

describe( 'PaymentMethods', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		mockBuyNowPayLaterMethodIds = [];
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

	it( 'names the list of payment method tabs and omits the buy now, pay later tab when none are available', () => {
		const parent = createSettingsParentRegistry();
		render(
			<RegistryProvider value={ parent }>
				<PaymentMethods data={ {} } onChange={ jest.fn() } />
			</RegistryProvider>
		);

		expect(
			screen.getByRole( 'tablist', { name: 'Payment methods' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'tab', { name: 'Buy now, pay later' } )
		).not.toBeInTheDocument();
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 2 );
	} );

	it( 'switches between payment method tabs, forwards edits through onChange, and guards express checkout sub-page links', async () => {
		mockBuyNowPayLaterMethodIds = [ 'affirm' ];
		const parent = createSettingsParentRegistry();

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
			expect( screen.getByTestId( 'bnpl-control' ) ).toHaveTextContent(
				'affirm'
			);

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
