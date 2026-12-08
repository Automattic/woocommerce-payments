/**
 * External dependencies
 */
import React from 'react';
import { render, screen, fireEvent } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { useStoreSettings } from 'multi-currency/data';
import StoreSettings from '..';

jest.mock( 'multi-currency/data', () => ( {
	useStoreSettings: jest.fn(),
} ) );

const autoCurrencyLabel =
	'Automatically switch customers to their local currency if it has been enabled';
const currencySwitcherLabel =
	'Add a currency switcher to the Storefront theme on breadcrumb section.';

const mockUpdateStoreSettingValues = jest.fn();
const mockSaveStoreSettings = jest.fn();

const mockStoreSettings = ( settings = {}, state = {} ) => {
	useStoreSettings.mockReturnValue( {
		storeSettings: {
			enable_storefront_switcher: false,
			enable_auto_currency: false,
			site_theme: 'Storefront',
			...settings,
		},
		isDirty: false,
		isSaving: false,
		updateStoreSettingValues: mockUpdateStoreSettingValues,
		saveStoreSettings: mockSaveStoreSettings,
		...state,
	} );
};

describe( 'Multi-Currency store settings', () => {
	let previousBeforeUnload;

	beforeEach( () => {
		jest.clearAllMocks();
		previousBeforeUnload = window.onbeforeunload;
		mockStoreSettings();
	} );

	afterEach( () => {
		window.onbeforeunload = previousBeforeUnload;
	} );

	test( 'offers help and previews for the store settings', () => {
		render( <StoreSettings /> );
		expect(
			screen.getByRole( 'heading', { name: 'Store settings' } )
		).toBeVisible();
		const helpLink = screen.getByRole( 'link', {
			name: 'Learn more (opens in a new tab)',
		} );
		expect( helpLink ).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/currencies/multi-currency-setup/#store-settings'
		);
		expect( helpLink ).toHaveAttribute( 'target', '_blank' );
		expect(
			screen.getByRole( 'checkbox', { name: autoCurrencyLabel } )
		).toHaveAccessibleDescription(
			'Customers will be notified via store alert banner. Preview'
		);
		expect(
			screen.getByRole( 'button', { name: 'Preview' } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'checkbox', { name: currencySwitcherLabel } )
		).toHaveAccessibleDescription(
			'A currency switcher is also available in your widgets. Configure now'
		);
		expect(
			screen.getByRole( 'link', { name: 'Configure now' } )
		).toHaveAttribute( 'href', 'widgets.php' );
	} );

	test( 'store settings are default unchecked', () => {
		render( <StoreSettings /> );
		expect(
			screen.getByRole( 'checkbox', { name: autoCurrencyLabel } )
		).not.toBeChecked();
		expect(
			screen.getByRole( 'checkbox', { name: currencySwitcherLabel } )
		).not.toBeChecked();
	} );

	test( 'store settings checkbox calls updateStoreSettingValues on click', () => {
		render( <StoreSettings /> );
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: autoCurrencyLabel } )
		);
		expect( mockUpdateStoreSettingValues ).toHaveBeenCalledWith( {
			enable_auto_currency: true,
		} );

		fireEvent.click(
			screen.getByRole( 'checkbox', { name: currencySwitcherLabel } )
		);
		expect( mockUpdateStoreSettingValues ).toHaveBeenCalledWith( {
			enable_storefront_switcher: true,
		} );
	} );

	test( 'store settings button is disabled when not dirty', () => {
		render( <StoreSettings /> );
		const saveStatus = screen.getByRole( 'status' );
		expect( saveStatus ).toBeEmptyDOMElement();
		expect( saveStatus.closest( '[aria-busy]' ) ).toHaveAttribute(
			'aria-busy',
			'false'
		);
		expect(
			screen.getByRole( 'button', { name: /Save changes/ } )
		).toBeDisabled();
	} );

	test( 'store settings button is enabled when dirty', () => {
		mockStoreSettings( { enable_auto_currency: true }, { isDirty: true } );
		render( <StoreSettings /> );
		expect(
			screen.getByRole( 'button', { name: /Save changes/ } )
		).toBeEnabled();
	} );

	test( 'save button calls saveStoreSettings', () => {
		mockStoreSettings(
			{ enable_storefront_switcher: true, enable_auto_currency: true },
			{ isDirty: true }
		);
		render( <StoreSettings /> );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: /Save changes/,
			} )
		);
		expect( mockSaveStoreSettings ).toHaveBeenCalled();
	} );

	test( 'clears window.onbeforeunload when not dirty', () => {
		window.onbeforeunload = jest.fn();
		render( <StoreSettings /> );
		expect( window.onbeforeunload ).toBeNull();
	} );

	const mockRecommendation = ( overrides = {} ) => {
		mockStoreSettings( {
			is_cache_optimized_feature_enabled: true,
			rendering_mode: 'speed',
			should_recommend_cache_mode: true,
			...overrides,
		} );
	};

	test( 'shows the cache-mode recommendation notice when recommended', () => {
		mockRecommendation();
		render( <StoreSettings /> );
		// Assert via the notice's action button: the message text is also mirrored
		// into wp.a11y's live region, so a text query would match twice.
		expect(
			screen.getByRole( 'button', { name: /Use caching mode/i } )
		).toBeInTheDocument();
	} );

	test( 'hides the recommendation notice when not recommended', () => {
		mockRecommendation( { should_recommend_cache_mode: false } );
		render( <StoreSettings /> );
		expect(
			screen.queryByRole( 'button', { name: /Use caching mode/i } )
		).not.toBeInTheDocument();
	} );

	test( '"Use caching mode" enables cache rendering and saves', () => {
		mockRecommendation();
		render( <StoreSettings /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: /Use caching mode/i } )
		);
		expect( mockUpdateStoreSettingValues ).toHaveBeenCalledWith( {
			rendering_mode: 'cache',
		} );
		expect( mockSaveStoreSettings ).toHaveBeenCalled();
	} );

	test( 'dismissing the recommendation persists the dismissal and saves', () => {
		mockRecommendation();
		render( <StoreSettings /> );
		fireEvent.click( screen.getByRole( 'button', { name: /^Close$/i } ) );
		expect( mockUpdateStoreSettingValues ).toHaveBeenCalledWith( {
			cache_recommendation_dismissed: true,
		} );
		expect( mockSaveStoreSettings ).toHaveBeenCalled();
	} );
} );
