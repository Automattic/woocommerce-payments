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
import { polyfillPointerEvent } from 'jest-utils/pointer-event';
import { ButtonPreview, PaymentMethods } from '../existing-controls';
import PaymentMethodItem from '../../components/payment-method-item';
import { useEnabledPaymentMethodIds } from 'wcpay/data/settings';

let mockBuyNowPayLaterMethodIds: string[] = [];
const mockCheckboxOnChange = jest.fn();

jest.mock( 'wcpay/settings/payment-methods-section', () => ( {
	PaymentMethodsControl: () => {
		const [ , setEnabledMethods ] = useEnabledPaymentMethodIds();
		return (
			<>
				<PaymentMethodItem.Checkbox
					label="Card"
					checked={ false }
					onChange={ mockCheckboxOnChange }
				/>
				<PaymentMethodItem.Checkbox
					label="Bancontact"
					checked={ true }
					disabled
					onChange={ mockCheckboxOnChange }
				/>
				<button
					type="button"
					onClick={ () => setEnabledMethods( [ 'card', 'klarna' ] ) }
				>
					Toggle checkout method
				</button>
			</>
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

jest.mock(
	'wcpay/settings/express-checkout-settings/express-checkout-buttons-preview',
	() => () => <div>Express checkout buttons</div>
);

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
	polyfillPointerEvent();

	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		mockBuyNowPayLaterMethodIds = [];
		mockCheckboxOnChange.mockClear();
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

	it( 'enables a payment method with a checkbox named after it', async () => {
		const parent = createSettingsParentRegistry();
		render(
			<RegistryProvider value={ parent }>
				<PaymentMethods data={ {} } onChange={ jest.fn() } />
			</RegistryProvider>
		);

		const card = screen.getByRole( 'checkbox', { name: 'Card' } );
		// The row shows the method's name, so the checkbox has no visible label of its own.
		expect( screen.queryByText( 'Card' ) ).not.toBeInTheDocument();

		await userEvent.click( card );

		expect( mockCheckboxOnChange ).toHaveBeenCalledWith( true );
	} );

	it( 'keeps a locked payment method’s checkbox disabled', async () => {
		const parent = createSettingsParentRegistry();
		render(
			<RegistryProvider value={ parent }>
				<PaymentMethods data={ {} } onChange={ jest.fn() } />
			</RegistryProvider>
		);

		const bancontact = screen.getByRole( 'checkbox', {
			name: 'Bancontact',
		} );
		expect( bancontact ).toBeChecked();
		expect( bancontact ).toHaveAttribute( 'aria-disabled', 'true' );

		await userEvent.click( bancontact );

		expect( mockCheckboxOnChange ).not.toHaveBeenCalled();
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

describe( 'ButtonPreview', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'labels the preview', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			dismissedDuplicateNotices: {},
		};
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
		const parent = createSettingsParentRegistry();
		render(
			<RegistryProvider value={ parent }>
				<ButtonPreview />
			</RegistryProvider>
		);

		expect(
			screen.getByRole( 'group', { name: 'Preview' } )
		).toHaveTextContent( 'Express checkout buttons' );
	} );
} );
