/**
 * External dependencies
 */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import FraudProtectionAdvancedSettingsPage from '..';
import {
	CheckOperators,
	Checks,
	Outcomes,
	ProtectionLevel,
	Rules,
} from '../constants';
import { sellingLocations } from 'jest-utils/fraud-protection';
import {
	useAdvancedFraudProtectionSettings,
	useCurrentProtectionLevel,
	useFraudPreventionProxySupport,
	useSettings,
} from 'wcpay/data/settings';

jest.mock( 'wcpay/data/settings', () => ( {
	useSettings: jest.fn(),
	useCurrentProtectionLevel: jest.fn(),
	useAdvancedFraudProtectionSettings: jest.fn(),
	useFraudPreventionProxySupport: jest.fn(),
} ) );

// Workaround for mocking @wordpress/data.
// See https://github.com/WordPress/gutenberg/issues/15031
jest.mock( '@wordpress/data', () => ( {
	createRegistryControl: jest.fn(),
	dispatch: jest.fn( () => ( {
		setIsMatching: jest.fn(),
		createSuccessNotice: jest.fn(),
		createErrorNotice: jest.fn(),
		onLoad: jest.fn(),
		onHistoryChange: jest.fn(),
	} ) ),
	registerStore: jest.fn(),
	select: jest.fn(),
	useDispatch: jest.fn( () => ( { createNotice: jest.fn() } ) ),
	withDispatch: jest.fn( () => jest.fn() ),
	withSelect: jest.fn( () => jest.fn() ),
} ) );

const mockUseCurrentProtectionLevel = jest.mocked( useCurrentProtectionLevel );
const mockUseAdvancedFraudProtectionSettings = jest.mocked(
	useAdvancedFraudProtectionSettings
);
const mockUseFraudPreventionProxySupport = jest.mocked(
	useFraudPreventionProxySupport
);
const mockUseSettings = jest.mocked( useSettings );

const validationMessage =
	'Settings were not saved. Maximum purchase price must be greater than the minimum purchase price.';

const purchasePriceRule = ( min, max ) => ( {
	key: Rules.RULE_PURCHASE_PRICE_THRESHOLD,
	outcome: Outcomes.BLOCK,
	check: {
		operator: CheckOperators.LIST_OPERATOR_OR,
		checks: [
			{
				key: Checks.CHECK_ORDER_TOTAL,
				operator: CheckOperators.OPERATOR_LT,
				value: min,
			},
			{
				key: Checks.CHECK_ORDER_TOTAL,
				operator: CheckOperators.OPERATOR_GT,
				value: max,
			},
		],
	},
} );

function renderPage(
	rules = [],
	protectionLevel = ProtectionLevel.STANDARD,
	{ proxySupport = true, saveResult = true } = {}
) {
	const saveSettings = jest.fn().mockResolvedValue( saveResult );
	const updateProtectionLevel = jest.fn();
	const updateRules = jest.fn();
	mockUseSettings.mockReturnValue( {
		saveSettings,
		isLoading: false,
		isSaving: false,
	} );
	mockUseCurrentProtectionLevel.mockReturnValue( [
		protectionLevel,
		updateProtectionLevel,
	] );
	mockUseAdvancedFraudProtectionSettings.mockReturnValue( [
		rules,
		updateRules,
	] );
	const updateProxySupport = jest.fn();
	mockUseFraudPreventionProxySupport.mockReturnValue( [
		proxySupport,
		updateProxySupport,
	] );
	const { container } = render( <FraudProtectionAdvancedSettingsPage /> );

	return {
		page: within( container ),
		save: screen.getByRole( 'button', { name: 'Save changes' } ),
		saveSettings,
		updateProtectionLevel,
		updateRules,
		updateProxySupport,
	};
}

describe( 'Advanced fraud protection settings', () => {
	const originalWcSettings = global.wcSettings;
	const originalWcpaySettings = global.wcpaySettings;
	const browserGlobals = [ 'scrollTo', 'IntersectionObserver' ];
	const browserDescriptors = browserGlobals.map( ( name ) =>
		Object.getOwnPropertyDescriptor( window, name )
	);

	beforeEach( () => {
		global.wcSettings = {
			...sellingLocations( 'specific', [ 'CA', 'US' ] ),
			wcVersion: '9.8.1',
		};
		global.wcpaySettings = {
			storeCurrency: 'USD',
			connect: { country: 'US' },
			currencyData: {
				US: {
					code: 'USD',
					symbol: '$',
					symbolPosition: 'left',
					thousandSeparator: ',',
					decimalSeparator: '.',
					precision: 2,
				},
			},
			isMultiCurrencyEnabled: '1',
			featureFlags: { isFRTReviewFeatureActive: false },
		};

		window.scrollTo = jest.fn();
		window.IntersectionObserver = jest.fn( () => ( {
			observe: () => null,
			unobserve: () => null,
			disconnect: () => null,
		} ) );
	} );

	afterEach( () => {
		for ( const [ index, name ] of browserGlobals.entries() ) {
			const descriptor = browserDescriptors[ index ];
			if ( descriptor ) {
				Object.defineProperty( window, name, descriptor );
			} else {
				delete window[ name ];
			}
		}

		global.wcSettings = originalWcSettings;
		global.wcpaySettings = originalWcpaySettings;
		mockUseSettings.mockReset();
		mockUseCurrentProtectionLevel.mockReset();
		mockUseAdvancedFraudProtectionSettings.mockReset();
	} );

	test( 'shows the available filters and the read-only CVC rule', () => {
		const { page, save } = renderPage();
		const title = page.getByRole( 'heading', {
			name: /^Advanced fraud protection/,
		} );
		expect( within( title ).getByRole( 'link' ) ).toHaveAttribute(
			'href',
			'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments'
		);
		expect(
			page.getByRole( 'heading', { name: 'Filter configuration' } )
		).toBeVisible();

		for ( const rule of [
			'AVS Mismatch',
			'International IP Address',
			'IP Address Mismatch',
			'Address Mismatch',
			'Purchase Price Threshold',
			'Order Items Threshold',
		] ) {
			expect(
				page.getByRole( 'checkbox', {
					name: `Enable ${ rule } filter`,
				} )
			).not.toBeChecked();
		}
		expect(
			page.getByRole( 'heading', { name: 'CVC Verification' } )
		).toBeVisible();
		expect(
			page.getByText(
				'For security, this filter is enabled and cannot be modified. Payments failing CVC verification will be blocked.'
			)
		).toBeVisible();
		expect(
			page.getByRole( 'link', { name: /^Learn more/ } )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/#advanced-configuration'
		);
		expect(
			page.queryByRole( 'checkbox', { name: /CVC/ } )
		).not.toBeInTheDocument();
		expect( save ).toBeDisabled();
	} );

	test( 'shows the fetch error and prevents saving even after an edit', async () => {
		const { page, save, saveSettings, updateRules, updateProtectionLevel } =
			renderPage( 'error' );

		expect(
			page.getByText(
				'There was an error retrieving your fraud protection settings. Please refresh the page to try again.'
			)
		).toBeVisible();
		expect(
			page.queryByRole( 'button', { name: 'Close' } )
		).not.toBeInTheDocument();

		const avs = page.getByRole( 'checkbox', {
			name: 'Enable AVS Mismatch filter',
		} );
		await userEvent.click( avs );

		expect( avs ).toBeChecked();
		expect( save ).toBeDisabled();
		await userEvent.click( save );

		expect( updateRules ).not.toHaveBeenCalled();
		expect( updateProtectionLevel ).not.toHaveBeenCalled();
		expect( saveSettings ).not.toHaveBeenCalled();
	} );

	test( 'refuses to save a purchase price threshold with its limits reversed', async () => {
		const { page, save, saveSettings, updateRules, updateProtectionLevel } =
			renderPage( [ purchasePriceRule( '1000|USD', '100|USD' ) ] );

		await userEvent.click(
			page.getByRole( 'checkbox', { name: 'Enable AVS Mismatch filter' } )
		);

		expect( save ).toBeEnabled();
		expect( page.queryByText( validationMessage ) ).not.toBeInTheDocument();
		await userEvent.click( save );

		expect( page.getByText( validationMessage ) ).toBeVisible();
		expect( page.getByRole( 'button', { name: 'Close' } ) ).toBeEnabled();
		expect( updateRules ).not.toHaveBeenCalled();
		expect( updateProtectionLevel ).not.toHaveBeenCalled();
		expect( saveSettings ).not.toHaveBeenCalled();
	} );

	test( 'writes the edited purchase price threshold in minor currency units before saving', async () => {
		const { page, save, saveSettings, updateRules } = renderPage( [
			purchasePriceRule( '100|USD', '1000|USD' ),
		] );

		// WooCommerce's generated label ID does not match AmountInput's explicit ID.
		// The enabled price rule supplies the only two textboxes.
		const [ minimum, maximum ] = page.getAllByRole( 'textbox' );
		expect( minimum ).toHaveValue( '1' );
		expect( maximum ).toHaveValue( '10' );
		await userEvent.clear( minimum );
		await userEvent.type( minimum, '2.5' );

		expect( save ).toBeEnabled();
		await userEvent.click( save );

		expect( updateRules.mock.calls ).toStrictEqual( [
			[
				[
					{
						key: 'purchase_price_threshold',
						outcome: 'block',
						check: {
							operator: 'or',
							checks: [
								{
									key: 'order_total',
									operator: 'less_than',
									value: '250|USD',
								},
								{
									key: 'order_total',
									operator: 'greater_than',
									value: '1000|USD',
								},
							],
						},
					},
				],
			],
		] );
		expect( saveSettings ).toHaveBeenCalledTimes( 1 );
		expect( updateRules.mock.invocationCallOrder[ 0 ] ).toBeLessThan(
			saveSettings.mock.invocationCallOrder[ 0 ]
		);
		expect( page.queryByText( validationMessage ) ).not.toBeInTheDocument();
		expect( save ).toBeDisabled();
	} );

	test.each( [
		[ ProtectionLevel.STANDARD, [ [ 'advanced' ] ] ],
		[ ProtectionLevel.ADVANCED, [] ],
	] )(
		'saves a risk rule at the %s protection level',
		async ( initialLevel, levelUpdates ) => {
			const { page, save, saveSettings, updateProtectionLevel } =
				renderPage(
					[ purchasePriceRule( '100|USD', '1000|USD' ) ],
					initialLevel
				);

			await userEvent.click(
				page.getByRole( 'checkbox', {
					name: 'Enable Address Mismatch filter',
				} )
			);
			await userEvent.click( save );

			expect( saveSettings ).toHaveBeenCalledTimes( 1 );
			expect( updateProtectionLevel.mock.calls ).toStrictEqual(
				levelUpdates
			);
		}
	);

	test( 'saves an empty ruleset and returns to basic protection when the last rule is disabled', async () => {
		const { page, save, saveSettings, updateRules, updateProtectionLevel } =
			renderPage(
				[ purchasePriceRule( '100|USD', '1000|USD' ) ],
				ProtectionLevel.STANDARD
			);

		const filter = page.getByRole( 'checkbox', {
			name: 'Enable Purchase Price Threshold filter',
		} );
		expect( filter ).toBeChecked();
		await userEvent.click( filter );

		expect( filter ).not.toBeChecked();
		await userEvent.click( save );

		expect( updateRules.mock.calls ).toStrictEqual( [ [ [] ] ] );
		expect( updateProtectionLevel.mock.calls ).toStrictEqual( [
			[ 'basic' ],
		] );
		expect( saveSettings ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'saves a proxy-only change on Basic without the rules-required notice', async () => {
		const {
			page,
			save,
			saveSettings,
			updateRules,
			updateProtectionLevel,
			updateProxySupport,
		} = renderPage( [], ProtectionLevel.BASIC, { proxySupport: true } );

		expect( save ).toBeDisabled();

		await userEvent.click(
			page.getByRole( 'radio', {
				name: /direct connection IP only/i,
			} )
		);

		expect( save ).toBeEnabled();

		await userEvent.click( save );

		await waitFor( () =>
			expect( saveSettings ).toHaveBeenCalledTimes( 1 )
		);
		expect( saveSettings ).toHaveBeenCalledWith( [
			'fraud_prevention_proxy_support',
		] );
		expect( updateProxySupport ).toHaveBeenCalledWith( false );
		expect( updateRules ).not.toHaveBeenCalled();
		expect( updateProtectionLevel ).not.toHaveBeenCalled();
	} );

	test( 'does not dispatch the proxy support change until Save is clicked', async () => {
		const { page, updateProxySupport } = renderPage(
			[],
			ProtectionLevel.BASIC,
			{ proxySupport: true }
		);

		await userEvent.click(
			page.getByRole( 'radio', {
				name: /direct connection IP only/i,
			} )
		);

		expect( updateProxySupport ).not.toHaveBeenCalled();
	} );

	test( 'rolls back the proxy support update when saveSettings fails', async () => {
		const { page, save, saveSettings, updateProxySupport } = renderPage(
			[],
			ProtectionLevel.BASIC,
			{ proxySupport: true, saveResult: false }
		);

		await userEvent.click(
			page.getByRole( 'radio', {
				name: /direct connection IP only/i,
			} )
		);
		await userEvent.click( save );

		await waitFor( () =>
			expect( updateProxySupport.mock.calls ).toStrictEqual( [
				[ false ],
				[ true ],
			] )
		);
		expect( saveSettings ).toHaveBeenCalledTimes( 1 );
	} );

	test( 'preserves the proxy draft on the radio after saveSettings fails', async () => {
		const { page, save } = renderPage( [], ProtectionLevel.BASIC, {
			proxySupport: true,
			saveResult: false,
		} );

		await userEvent.click(
			page.getByRole( 'radio', { name: /direct connection IP only/i } )
		);
		await userEvent.click( save );

		await waitFor( () =>
			expect(
				page.getByRole( 'radio', {
					name: /direct connection IP only/i,
				} )
			).toBeChecked()
		);
		expect( save ).toBeEnabled();
	} );

	test( 'preserves the ruleset draft on the checkboxes after saveSettings fails', async () => {
		const { page, save, updateRules } = renderPage(
			[],
			ProtectionLevel.BASIC,
			{ saveResult: false }
		);

		const avs = page.getByRole( 'checkbox', {
			name: 'Enable AVS Mismatch filter',
		} );
		await userEvent.click( avs );
		expect( avs ).toBeChecked();

		await userEvent.click( save );

		await waitFor( () => expect( updateRules ).toHaveBeenCalledTimes( 2 ) );
		expect( avs ).toBeChecked();
		expect( save ).toBeEnabled();
	} );
} );
