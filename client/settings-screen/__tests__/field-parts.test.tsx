/**
 * External dependencies
 */
import React from 'react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

/**
 * Internal dependencies
 */
import { getFieldParts } from '../field-parts';
import TestAccountNotice from '../test-account-notice';
import { recordEvent } from 'wcpay/tracks';

jest.mock( 'wcpay/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

jest.mock(
	'wcpay/components/sandbox-mode-switch-to-live-notice/modal',
	() =>
		( { source, onClose }: { source: string; onClose: () => void } ) => (
			<div data-testid="setup-live-payments-modal" data-source={ source }>
				<button onClick={ onClose }>Close modal</button>
			</div>
		)
);

describe( 'payout schedule notice', () => {
	const unlocked = {
		deposit_status: 'enabled',
		deposit_restrictions: 'deposits_unrestricted',
		deposit_completed_waiting_period: true,
	};

	it( 'shows only while the schedule is locked', () => {
		const { payout_schedule_notice: notice } = getFieldParts();
		expect( notice.isVisible?.( unlocked ) ).toBe( false );
		expect(
			notice.isVisible?.( { ...unlocked, deposit_status: 'disabled' } )
		).toBe( true );
		expect(
			notice.isVisible?.( {
				...unlocked,
				deposit_restrictions: 'schedule_restricted',
			} )
		).toBe( true );
		expect(
			notice.isVisible?.( {
				...unlocked,
				deposit_completed_waiting_period: false,
			} )
		).toBe( true );
	} );

	it.each( [
		[
			'restricted schedule',
			{ deposit_restrictions: 'schedule_restricted' },
			/currently unavailable for your store/,
		],
		[
			'waiting period for new accounts',
			{ deposit_completed_waiting_period: false },
			/7-day waiting period/,
		],
	] )( 'explains %s', ( unused, override, expected ) => {
		const Notice = getFieldParts().payout_schedule_notice
			.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;
		const { container } = render(
			<Notice item={ { ...unlocked, ...override } } />
		);
		expect( within( container ).getByText( expected ) ).toBeInTheDocument();
	} );
} );

describe( 'payout schedule fields', () => {
	it( 'defaults the weekly and monthly anchors when switching from daily', () => {
		const { deposit_schedule_interval: interval } = getFieldParts();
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
		const { deposit_schedule_interval: interval } = getFieldParts();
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

	it( 'coerces string monthly anchors to integers on save', () => {
		const { deposit_schedule_monthly_anchor: monthlyAnchor } =
			getFieldParts();
		expect( monthlyAnchor.setValue?.( { item: {}, value: '15' } ) ).toEqual(
			{ deposit_schedule_monthly_anchor: 15 }
		);
	} );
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

	it.each( [
		[ 'complete', false, false ],
		[ 'restricted', true, false ],
		[ 'restricted', false, true ],
		[ 'restricted_soon', false, true ],
		[ 'under_review', false, true ],
		[ 'rejected.fraud', false, true ],
	] )(
		'controls visibility for status=%s (testAccount=%s -> %s)',
		( status, isTestAccount, expected ) => {
			( global as Record< string, unknown > ).wcpaySettings = {
				accountStatus: { status },
			};
			const { account_status_notice: notice } = getFieldParts();
			expect(
				notice.isVisible?.( { is_test_mode_onboarding: isTestAccount } )
			).toBe( expected );
		}
	);

	it.each( [
		[ 'restricted', 'Your account is restricted' ],
		[ 'restricted_soon', 'Action required to keep your account active' ],
		[ 'under_review', 'Your account is under review' ],
		[ 'rejected.fraud', 'Your account has been rejected' ],
	] )( 'renders %s account status notice', ( status, expectedTitle ) => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: { status },
		};
		const Notice = getFieldParts().account_status_notice
			.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;

		render( <Notice item={ {} } /> );
		expect( screen.getByText( expectedTitle ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View payments overview' } )
		).toHaveAttribute( 'href', 'https://example.com/overview' );
	} );
} );

describe( 'field visibility and disabled predicates', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
	} );

	it.each( [
		[
			'fraud_rules_link',
			'isVisible',
			{ current_protection_level: 'advanced' },
			true,
		],
		[
			'fraud_rules_link',
			'isVisible',
			{
				current_protection_level: 'advanced',
				advanced_fraud_protection_settings: 'error',
			},
			false,
		],
		[
			'fraud_rules_link',
			'isVisible',
			{ current_protection_level: 'basic' },
			false,
		],
		[
			'account_statement_descriptor_kanji',
			'isVisible',
			{ account_country: 'JP' },
			true,
		],
		[
			'account_statement_descriptor_kanji',
			'isVisible',
			{ account_country: 'US' },
			false,
		],
		[
			'account_statement_descriptor_kana',
			'isVisible',
			{ account_country: 'JP' },
			true,
		],
		[
			'deposit_schedule_interval',
			'isVisible',
			{ deposit_schedule_interval: 'daily' },
			true,
		],
		[
			'deposit_schedule_interval',
			'isVisible',
			{ deposit_schedule_interval: '' },
			false,
		],
		[
			'deposit_schedule_weekly_anchor',
			'isVisible',
			{ deposit_schedule_interval: 'weekly' },
			true,
		],
		[
			'deposit_schedule_monthly_anchor',
			'isVisible',
			{ deposit_schedule_interval: 'monthly' },
			true,
		],
	] )( '%s.%s returns %s', ( fieldId, predicate, item, expected ) => {
		const field = getFieldParts()[ fieldId ];
		expect( field[ predicate as 'isVisible' ]?.( item ) ).toBe( expected );
	} );

	it.each( [
		[
			'current_protection_level',
			{ advanced_fraud_protection_settings: 'error' },
			true,
		],
		[
			'current_protection_level',
			{ advanced_fraud_protection_settings: [] },
			false,
		],
		[
			'is_manual_capture_enabled',
			{
				is_manual_capture_enabled: false,
				is_stripe_billing_enabled: true,
			},
			true,
		],
		[
			'is_manual_capture_enabled',
			{
				is_manual_capture_enabled: true,
				is_stripe_billing_enabled: true,
			},
			false,
		],
		[
			'is_manual_capture_enabled',
			{ is_stripe_billing_enabled: false },
			false,
		],
		[
			'is_stripe_billing_enabled',
			{
				is_stripe_billing_enabled: false,
				is_manual_capture_enabled: true,
			},
			true,
		],
		[
			'is_stripe_billing_enabled',
			{
				is_stripe_billing_enabled: true,
				is_manual_capture_enabled: true,
			},
			false,
		],
		[
			'is_stripe_billing_enabled',
			{ is_manual_capture_enabled: false },
			false,
		],
		[ 'is_debug_log_enabled', { is_dev_mode_enabled: true }, true ],
		[ 'is_debug_log_enabled', { is_dev_mode_enabled: false }, false ],
	] )( '%s.isDisabled returns %s', ( fieldId, item, expected ) => {
		const field = getFieldParts()[ fieldId ];
		expect( field.isDisabled?.( { item } ) ).toBe( expected );
	} );

	it.each( [
		[ 'boolean flags enabled', true, true, true ],
		[ 'WordPress localized "1" strings', '1', '1', true ],
		[ 'Subscriptions inactive', '', '1', false ],
		[ 'Stripe Billing ineligible', '1', '', false ],
	] )(
		'controls is_stripe_billing_enabled visibility for %s',
		(
			unused,
			isSubscriptionsActive,
			isStripeBillingEligible,
			expected
		) => {
			( global as Record< string, unknown > ).wcpaySettings = {
				isSubscriptionsActive,
				isStripeBillingEligible,
			};
			expect(
				getFieldParts().is_stripe_billing_enabled.isVisible?.( {} )
			).toBe( expected );
		}
	);
} );

describe( 'TestAccountNotice', () => {
	it( 'records the click event and opens the live payments modal with the settings-page source', async () => {
		render( <TestAccountNotice /> );

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Activate payments' } )
		);

		expect( recordEvent ).toHaveBeenCalledWith(
			'wcpay_settings_setup_live_payments_click',
			{ source: 'wcadmin-settings-screen' }
		);
		expect(
			screen.getByTestId( 'setup-live-payments-modal' )
		).toHaveAttribute( 'data-source', 'wcadmin-settings-page' );
	} );
} );
