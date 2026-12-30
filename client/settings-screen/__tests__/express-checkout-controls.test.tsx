/**
 * External dependencies
 */
import React from 'react';
import { createRegistry, RegistryProvider, useSelect } from '@wordpress/data';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import {
	BorderRadiusControl,
	isWooPayGlobalThemeSupportEligible,
	StoreLogoControl,
	WooPayCheckoutPreview,
	WooPayGlobalThemeSupportControl,
} from '../express-checkout-controls';
import { ButtonPreview, ButtonStyleNotices } from '../existing-controls';
import { SETTINGS_STORE_NAME } from '../../data/store-names';
import { overrideProperty } from 'jest-utils/browser-state';

const mockFileUpload = jest.fn();
const mockWooPayPreview = jest.fn();
const mockExpressButtonsPreview = jest.fn();

jest.mock(
	'../../settings/express-checkout-settings/file-upload',
	() => ( props: Record< string, unknown > ) => {
		mockFileUpload( props );
		return (
			<button
				type="button"
				onClick={ () =>
					( props.updateFileID as ( id: string ) => void )(
						'file_uploaded'
					)
				}
			>
				Upload logo
			</button>
		);
	}
);

jest.mock(
	'../../settings/express-checkout-settings/woopay-preview',
	() => ( props: Record< string, unknown > ) => {
		mockWooPayPreview( props );
		return <div data-testid="woopay-preview">WooPay checkout</div>;
	}
);

jest.mock(
	'../../settings/express-checkout-settings/express-checkout-buttons-preview',
	() => () => {
		const buttonSize = useSelect(
			( select ) =>
				select( SETTINGS_STORE_NAME )?.getPaymentRequestButtonSize?.(),
			[]
		);
		mockExpressButtonsPreview( buttonSize );
		return (
			<div
				data-testid="express-buttons-preview"
				data-size={ buttonSize }
			/>
		);
	}
);

describe( 'BorderRadiusControl', () => {
	const renderControl = ( onChange = jest.fn() ) => {
		render(
			<BorderRadiusControl
				data={ { payment_request_button_border_radius: 4 } }
				onChange={ onChange }
			/>
		);
		return onChange;
	};

	it( 'saves the radius typed in the number input and links help text', () => {
		const onChange = renderControl();
		const numberInput = screen.getByLabelText(
			'Corner radius, number input'
		);
		const slider = screen.getByLabelText( 'Corner radius, slider' );
		const group = screen.getByRole( 'group', { name: 'Corner radius' } );

		expect( numberInput ).toHaveAccessibleDescription(
			'Controls the corner roundness of express payment buttons.'
		);
		expect( group ).toHaveAccessibleDescription(
			'Controls the corner roundness of express payment buttons.'
		);
		expect( group ).toContainElement( slider );

		fireEvent.change( numberInput, { target: { value: '12' } } );

		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 12,
		} );
	} );

	it( 'keeps the radius between 0 and 30', () => {
		const onChange = renderControl();
		const input = screen.getByLabelText( 'Corner radius, number input' );

		fireEvent.change( input, { target: { value: '45' } } );
		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 30,
		} );

		fireEvent.change( input, { target: { value: '-5' } } );
		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 0,
		} );

		fireEvent.change( input, { target: { value: '' } } );
		expect( onChange ).toHaveBeenLastCalledWith( {
			payment_request_button_border_radius: 0,
		} );
	} );
} );

describe( 'WooPayGlobalThemeSupportControl', () => {
	const originalEligible = wcpaySettings.isWooPayGlobalThemeSupportEligible;
	let restorePointerEvent: () => void;

	beforeAll( () => {
		if ( ! ( 'PointerEvent' in window ) ) {
			restorePointerEvent = overrideProperty(
				window,
				'PointerEvent',
				MouseEvent as typeof PointerEvent
			);
		}
	} );

	afterAll( () => {
		restorePointerEvent?.();
	} );

	afterEach( () => {
		wcpaySettings.isWooPayGlobalThemeSupportEligible = originalEligible;
	} );

	it.each( [
		[ '1', true ],
		[ true, true ],
		[ '', false ],
		[ false, false ],
		[ undefined, false ],
	] )( 'treats eligibility %p as %p', ( value, expected ) => {
		wcpaySettings.isWooPayGlobalThemeSupportEligible = value;
		expect( isWooPayGlobalThemeSupportEligible() ).toBe( expected );
	} );

	it( 'turns global theme support on', async () => {
		const onChange = jest.fn();
		render(
			<WooPayGlobalThemeSupportControl
				data={ {
					is_woopay_enabled: true,
					is_woopay_global_theme_support_enabled: false,
				} }
				onChange={ onChange }
			/>
		);

		await userEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Enable global theme support',
			} )
		);

		expect( onChange ).toHaveBeenCalledWith( {
			is_woopay_global_theme_support_enabled: true,
		} );
	} );

	it( 'cannot be changed while WooPay is off', async () => {
		const onChange = jest.fn();
		render(
			<WooPayGlobalThemeSupportControl
				data={ {
					is_woopay_enabled: false,
					is_woopay_global_theme_support_enabled: false,
				} }
				onChange={ onChange }
			/>
		);
		const checkbox = screen.getByRole( 'checkbox', {
			name: 'Enable global theme support',
		} );

		await userEvent.click( checkbox );

		expect( checkbox ).toHaveAttribute( 'aria-disabled', 'true' );
		expect( checkbox ).toHaveAccessibleDescription(
			expect.stringContaining(
				'Enable WooPay in WooPayments settings to change this setting.'
			)
		);
		expect( onChange ).not.toHaveBeenCalled();
	} );

	it( 'describes the setting, marks it as beta and links to the docs', () => {
		render(
			<WooPayGlobalThemeSupportControl
				data={ { is_woopay_global_theme_support_enabled: true } }
				onChange={ jest.fn() }
			/>
		);

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable global theme support',
				description: /themed with your store’s brand colors and fonts/,
			} )
		).toBeChecked();
		expect( screen.getByText( 'Beta' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: 'Learn more (opens in a new tab)',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopay-merchant-documentation/#checkout-appearance'
		);
	} );
} );

describe( 'StoreLogoControl', () => {
	beforeEach( () => {
		mockFileUpload.mockReset();
	} );

	it( 'passes the stored logo file ID and updates on upload', async () => {
		const onChange = jest.fn();
		render(
			<StoreLogoControl
				data={ { woopay_store_logo: 'file_existing' } }
				onChange={ onChange }
			/>
		);

		expect( mockFileUpload ).toHaveBeenCalledWith(
			expect.objectContaining( {
				fieldKey: 'woopay-store-logo',
				fileID: 'file_existing',
				purpose: 'business_logo',
			} )
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Upload logo' } )
		);
		expect( onChange ).toHaveBeenCalledWith( {
			woopay_store_logo: 'file_uploaded',
		} );
	} );

	it( 'disables logo upload while the WooPay sub-page is saving', () => {
		const originalConfig = ( global as Record< string, unknown > )
			.wcpaySettingsScreenConfig;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
		const registry = createRegistry();
		registry.registerStore( 'core', {
			reducer: ( state = { saving: true } ) => state,
			selectors: {
				isSavingEntityRecord: (
					state: { saving: boolean },
					kind: string,
					name: string,
					recordId: string
				) =>
					state.saving &&
					kind === 'woo_settings_payments' &&
					name === 'woopayments/woopay' &&
					recordId === 'woopayments',
			},
		} );

		try {
			render(
				<RegistryProvider value={ registry }>
					<StoreLogoControl
						data={ { woopay_store_logo: 'file_existing' } }
						onChange={ jest.fn() }
					/>
				</RegistryProvider>
			);

			expect( mockFileUpload ).toHaveBeenCalledWith(
				expect.objectContaining( { disabled: true } )
			);
		} finally {
			( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
				originalConfig;
		}
	} );
} );

describe( 'WooPayCheckoutPreview', () => {
	const originalAppearance = wcpaySettings.woopayAppearance;
	const originalFontRules = wcpaySettings.woopayFontRules;
	const originalSiteTitle = wcSettings.siteTitle;

	beforeEach( () => {
		mockWooPayPreview.mockReset();
		wcpaySettings.woopayAppearance = { theme: 'night' };
		wcpaySettings.woopayFontRules = [ { family: 'Inter' } ];
		wcSettings.siteTitle = 'Demo Store';
	} );

	afterEach( () => {
		wcpaySettings.woopayAppearance = originalAppearance;
		wcpaySettings.woopayFontRules = originalFontRules;
		wcSettings.siteTitle = originalSiteTitle;
	} );

	it( 'passes theme appearance and font rules only when global theme support is on', () => {
		const { rerender } = render(
			<WooPayCheckoutPreview
				item={ {
					woopay_store_logo: 'file_1',
					woopay_custom_message: 'Policy text',
					is_woopay_global_theme_support_enabled: false,
				} }
			/>
		);

		expect( mockWooPayPreview ).toHaveBeenLastCalledWith( {
			storeName: 'Demo Store',
			storeLogo: 'file_1',
			customMessage: 'Policy text',
			appearance: null,
			fontRules: null,
		} );

		rerender(
			<WooPayCheckoutPreview
				item={ {
					woopay_store_logo: 'file_1',
					woopay_custom_message: 'Policy text',
					is_woopay_global_theme_support_enabled: true,
				} }
			/>
		);

		expect( mockWooPayPreview ).toHaveBeenLastCalledWith( {
			storeName: 'Demo Store',
			storeLogo: 'file_1',
			customMessage: 'Policy text',
			appearance: { theme: 'night' },
			fontRules: [ { family: 'Inter' } ],
		} );
	} );
} );

describe( 'ButtonPreview', () => {
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		mockExpressButtonsPreview.mockReset();
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'renders the express checkout buttons preview reading from the settings registry', () => {
		const parent = createRegistry();
		parent.registerStore( 'core', {
			reducer: () => ( {} ),
			selectors: {
				getEditedEntityRecord: () => ( {
					id: 'woopayments',
					payment_request_button_size: 'large',
				} ),
				hasEditsForEntityRecord: () => false,
				isSavingEntityRecord: () => false,
				getLastEntitySaveError: () => undefined,
			},
		} );

		render(
			<RegistryProvider value={ parent }>
				<ButtonPreview />
			</RegistryProvider>
		);

		expect(
			screen.getByTestId( 'express-buttons-preview' )
		).toHaveAttribute( 'data-size', 'large' );
		expect( mockExpressButtonsPreview ).toHaveBeenCalledWith( 'large' );
	} );
} );

describe( 'ButtonStyleNotices', () => {
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;
	const originalFlags = wcpaySettings.featureFlags;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
		wcpaySettings.featureFlags = {
			...originalFlags,
			woopay: true,
			amazonPay: true,
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
		wcpaySettings.featureFlags = originalFlags;
	} );

	const createParentRegistry = ( record: Record< string, unknown > ) => {
		const parent = createRegistry();
		parent.registerStore( 'core', {
			reducer: () => ( {} ),
			selectors: {
				getEditedEntityRecord: () => record,
				hasEditsForEntityRecord: () => false,
				isSavingEntityRecord: () => false,
				getLastEntitySaveError: () => undefined,
			},
		} );
		return parent;
	};

	it( 'renders both shared button style notices when other express checkouts are enabled', () => {
		const parent = createParentRegistry( {
			id: 'woopayments',
			is_woopay_enabled: true,
			is_payment_request_enabled: true,
			enabled_payment_method_ids: [ 'card', 'amazon_pay' ],
			available_payment_method_ids: [ 'card', 'amazon_pay' ],
		} );

		render(
			<RegistryProvider value={ parent }>
				<ButtonStyleNotices currentMethod="google/apple" />
			</RegistryProvider>
		);

		expect(
			screen.getByText(
				'These settings will also apply to the WooPay and Amazon Pay buttons on your store.',
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Some appearance settings may be overridden in the express payment section of the Cart & Checkout blocks.',
				{ selector: '.wcpay-inline-notice__content' }
			)
		).toBeInTheDocument();
	} );

	it( 'renders no notices when no other express checkout is enabled', () => {
		const parent = createParentRegistry( {
			id: 'woopayments',
			is_woopay_enabled: true,
			is_payment_request_enabled: false,
			enabled_payment_method_ids: [ 'card' ],
			available_payment_method_ids: [ 'card', 'amazon_pay' ],
		} );

		render(
			<RegistryProvider value={ parent }>
				<ButtonStyleNotices currentMethod="woopay" />
			</RegistryProvider>
		);

		expect(
			screen.queryByText( /These settings will also apply/ )
		).not.toBeInTheDocument();
	} );
} );
