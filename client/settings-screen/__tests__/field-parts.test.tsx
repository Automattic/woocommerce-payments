/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { expressCheckoutLocation, getFieldParts } from '../field-parts';
import { recordEvent } from 'wcpay/tracks';

jest.mock( 'wcpay/tracks', () => ( { recordEvent: jest.fn() } ) );
jest.mock(
	'wcpay/components/sandbox-mode-switch-to-live-notice/modal',
	() => () => <div role="dialog" aria-label="Set up live payments" />
);

declare const global: {
	wcpaySettingsScreenConfig: typeof wcpaySettingsScreenConfig;
};

type RenderedPart = React.ComponentType< { item: Record< string, unknown > } >;

describe( 'expressCheckoutLocation', () => {
	const parts = expressCheckoutLocation( 'woopay', 'cart' );

	it( 'is on when the method is in the location’s methods', () => {
		expect(
			parts.getValue?.( {
				item: { express_checkout_cart_methods: [ 'woopay' ] },
			} )
		).toBe( true );
		expect( parts.getValue?.( { item: {} } ) ).toBe( false );
	} );

	it( 'adds or removes the method and keeps the others', () => {
		const item = {
			express_checkout_cart_methods: [ 'payment_request', 'woopay' ],
		};

		expect( parts.setValue?.( { item, value: false } ) ).toEqual( {
			express_checkout_cart_methods: [ 'payment_request' ],
		} );
		expect(
			parts.setValue?.( {
				item: { express_checkout_cart_methods: [ 'payment_request' ] },
				value: true,
			} )
		).toEqual( {
			express_checkout_cart_methods: [ 'payment_request', 'woopay' ],
		} );
	} );
} );

describe( 'payout schedule notice', () => {
	const { payout_schedule_notice: notice } = getFieldParts();
	const Notice = notice.render as RenderedPart;
	const unlocked = {
		deposit_status: 'enabled',
		deposit_restrictions: 'deposits_unrestricted',
		deposit_completed_waiting_period: true,
	};

	it( 'shows only while the schedule is locked', () => {
		expect( notice.isVisible?.( unlocked ) ).toBe( false );
		expect(
			notice.isVisible?.( {
				...unlocked,
				deposit_completed_waiting_period: false,
			} )
		).toBe( true );
	} );

	it( 'explains a restricted schedule', () => {
		render(
			<Notice
				item={ {
					...unlocked,
					deposit_restrictions: 'schedule_restricted',
				} }
			/>
		);
		expect(
			screen.getByText( /currently unavailable for your store/ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: 'Learn more about payout schedules (opens in a new tab)',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/payout-schedule/'
		);
	} );

	it( 'explains the waiting period for new accounts', () => {
		render(
			<Notice
				item={ {
					...unlocked,
					deposit_completed_waiting_period: false,
				} }
			/>
		);
		expect(
			screen.getByText( /7-day waiting period/ )
		).toBeInTheDocument();
	} );
} );

it( 'shows the fraud protection error only when the rules failed to load', () => {
	const { fraud_protection_error: error } = getFieldParts();
	expect(
		error.isVisible?.( { advanced_fraud_protection_settings: 'error' } )
	).toBe( true );
	expect(
		error.isVisible?.( { advanced_fraud_protection_settings: [] } )
	).toBe( false );
} );

describe( 'payout schedule fields', () => {
	const {
		deposit_schedule_interval: interval,
		deposit_schedule_monthly_anchor: monthlyAnchor,
		payouts_description: description,
	} = getFieldParts();

	it( 'defaults the weekly and monthly anchors when switching from daily', () => {
		expect(
			interval.setValue?.( {
				item: {
					deposit_schedule_interval: 'daily',
					deposit_schedule_weekly_anchor: '',
					deposit_schedule_monthly_anchor: null,
				},
				value: 'weekly',
			} )
		).toEqual( {
			deposit_schedule_interval: 'weekly',
			deposit_schedule_weekly_anchor: 'monday',
		} );

		expect(
			interval.setValue?.( {
				item: {
					deposit_schedule_interval: 'daily',
					deposit_schedule_weekly_anchor: '',
					deposit_schedule_monthly_anchor: null,
				},
				value: 'monthly',
			} )
		).toEqual( {
			deposit_schedule_interval: 'monthly',
			deposit_schedule_monthly_anchor: 1,
		} );
	} );

	it( 'preserves existing valid weekly and monthly anchors when switching interval', () => {
		expect(
			interval.setValue?.( {
				item: {
					deposit_schedule_interval: 'daily',
					deposit_schedule_weekly_anchor: 'friday',
				},
				value: 'weekly',
			} )
		).toEqual( {
			deposit_schedule_interval: 'weekly',
		} );

		expect(
			interval.setValue?.( {
				item: {
					deposit_schedule_interval: 'daily',
					deposit_schedule_monthly_anchor: 15,
				},
				value: 'monthly',
			} )
		).toEqual( {
			deposit_schedule_interval: 'monthly',
		} );
	} );

	it( 'coerces string monthly anchors to integers', () => {
		expect(
			monthlyAnchor.getValue?.( {
				item: { deposit_schedule_monthly_anchor: '15' },
			} )
		).toBe( 15 );
		expect(
			monthlyAnchor.getValue?.( {
				item: { deposit_schedule_monthly_anchor: null },
			} )
		).toBeNull();
		expect( monthlyAnchor.setValue?.( { item: {}, value: '15' } ) ).toEqual(
			{ deposit_schedule_monthly_anchor: 15 }
		);
	} );

	it( 'hides the test account notice in development mode', () => {
		const { test_account_notice: testNotice } = getFieldParts();
		expect(
			testNotice.isVisible?.( {
				is_test_mode_onboarding: true,
				is_dev_mode_enabled: false,
			} )
		).toBe( true );
		expect(
			testNotice.isVisible?.( {
				is_test_mode_onboarding: true,
				is_dev_mode_enabled: true,
			} )
		).toBe( false );
	} );

	it( 'renders the weekly payout description as a single sentence with the link', () => {
		const Description = description.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;
		render(
			<Description
				item={ {
					deposit_delay_days: 2,
					deposit_schedule_interval: 'weekly',
				} }
			/>
		);
		expect(
			screen.getByText(
				/Funds are available for payout 2 business days after they’re received, and payouts that fall on a holiday will initiate on the next business day\./
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: /Learn more about payout schedules/,
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/payout-schedule/'
		);
	} );
} );

describe( 'account status notice', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const originalConfig = ( global as Record< string, unknown > )
		.wcpaySettingsScreenConfig;

	beforeEach( () => {
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			overviewUrl: 'https://example.com/overview',
		};
	} );

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
			originalConfig;
	} );

	it( 'shows for restricted and rejected accounts and stays hidden for complete or test accounts', () => {
		const { account_status_notice: notice } = getFieldParts();
		const Notice = notice.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;

		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { status: 'complete' },
		};
		expect( notice.isVisible?.( { is_test_mode_onboarding: false } ) ).toBe(
			false
		);

		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { status: 'restricted' },
		};
		expect( notice.isVisible?.( { is_test_mode_onboarding: true } ) ).toBe(
			false
		);
		expect( notice.isVisible?.( { is_test_mode_onboarding: false } ) ).toBe(
			true
		);

		const { rerender } = render( <Notice item={ {} } /> );
		expect(
			screen.getByText( 'Your account is restricted' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View payments overview' } )
		).toHaveAttribute( 'href', 'https://example.com/overview' );

		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { status: 'rejected.fraud' },
		};
		rerender( <Notice item={ {} } /> );
		expect(
			screen.getByText( 'Your account has been rejected' )
		).toBeInTheDocument();
	} );
} );

it( 'omits a trailing period after the manual capture Learn more link', () => {
	const { is_manual_capture_enabled: manualCapture } = getFieldParts();
	const { container } = render( <>{ manualCapture.description }</> );
	expect( container.textContent ).not.toMatch( /\.$/ );
} );

it( 'explains that the fraud protection settings failed to load', () => {
	const Error = getFieldParts().fraud_protection_error.render as RenderedPart;
	render( <Error item={ {} } /> );

	expect(
		screen.getByText(
			'There was an error retrieving your fraud protection settings. Please refresh the page to try again.'
		)
	).toBeInTheDocument();
} );

// wp_localize_script passes the page's top-level flags as strings: `true` as '1' and `false` as ''.
const localizedSettings = wcpaySettings as unknown as Record< string, unknown >;
const originalLocalizedSettings = { ...localizedSettings };
const setLocalized = ( flags: Record< string, string > ) =>
	Object.assign( localizedSettings, flags );
const restoreLocalized = () => {
	for ( const key of Object.keys( localizedSettings ) ) {
		if ( ! ( key in originalLocalizedSettings ) ) {
			delete localizedSettings[ key ];
		}
	}
	Object.assign( localizedSettings, originalLocalizedSettings );
};

describe( 'global theme support checkbox', () => {
	const isVisible = () =>
		getFieldParts().is_woopay_global_theme_support_enabled.isVisible?.(
			{}
		);

	afterEach( restoreLocalized );

	it( 'shows for an eligible account', () => {
		setLocalized( { isWooPayGlobalThemeSupportEligible: '1' } );

		expect( isVisible() ).toBe( true );
	} );

	it( 'does not show for other accounts', () => {
		setLocalized( { isWooPayGlobalThemeSupportEligible: '' } );

		expect( isVisible() ).toBe( false );
	} );
} );

describe( 'Stripe Billing checkbox', () => {
	const isVisible = () =>
		getFieldParts().is_stripe_billing_enabled.isVisible?.( {} );

	afterEach( restoreLocalized );

	it( 'shows for an eligible store with WooCommerce Subscriptions', () => {
		setLocalized( {
			isSubscriptionsActive: '1',
			isStripeBillingEligible: '1',
		} );

		expect( isVisible() ).toBe( true );
	} );

	it( 'does not show without WooCommerce Subscriptions', () => {
		setLocalized( {
			isSubscriptionsActive: '',
			isStripeBillingEligible: '1',
		} );

		expect( isVisible() ).toBe( false );
	} );

	it( 'does not show for a store that is not eligible', () => {
		setLocalized( {
			isSubscriptionsActive: '1',
			isStripeBillingEligible: '',
		} );

		expect( isVisible() ).toBe( false );
	} );
} );

describe( 'fraud protection link', () => {
	const originalConfig = global.wcpaySettingsScreenConfig;
	afterEach( () => {
		global.wcpaySettingsScreenConfig = originalConfig;
	} );

	it( 'links Configure to the advanced fraud protection sub-page', () => {
		global.wcpaySettingsScreenConfig = {
			fraudRulesUrl: '/wp-admin/admin.php?page=fraud-protection',
		} as typeof wcpaySettingsScreenConfig;
		const Link = getFieldParts().fraud_rules_link.render as RenderedPart;
		render( <Link item={ {} } /> );

		expect(
			screen.getByRole( 'link', { name: 'Configure' } )
		).toHaveAttribute(
			'href',
			'/wp-admin/admin.php?page=fraud-protection'
		);
	} );
} );

describe( 'test account notice', () => {
	const Notice = getFieldParts().test_account_notice.render as RenderedPart;

	it( 'opens the live payments setup and links to the test account docs', async () => {
		render( <Notice item={ {} } /> );

		expect(
			screen.getByText( 'You’re using a test account' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', {
				name: 'Learn more (opens in a new tab)',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/testing-and-troubleshooting/test-accounts/'
		);

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Activate payments' } )
		);

		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_settings_setup_live_payments_click',
			{ source: 'wcadmin-settings-screen' }
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Set up live payments' } )
		).toBeInTheDocument();
	} );
} );

it( 'saves the chosen monthly payout day as a number', () => {
	const { deposit_schedule_monthly_anchor: anchor } = getFieldParts();

	expect( anchor.setValue?.( { item: {}, value: '16' } ) ).toEqual( {
		deposit_schedule_monthly_anchor: 16,
	} );
} );
