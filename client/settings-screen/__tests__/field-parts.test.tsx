/**
 * External dependencies
 */
import React from 'react';
import { render, screen } from '@testing-library/react';

/**
 * Internal dependencies
 */
import { expressCheckoutLocation, getFieldParts } from '../field-parts';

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
		render( <Notice item={ { ...unlocked, ...override } } /> );
		expect(
			screen.getByText( expected, {
				selector: '.wcpay-inline-notice__content',
			} )
		).toBeInTheDocument();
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
describe( 'account_statement_descriptor validation', () => {
	const validate = ( value: string ) =>
		getFieldParts().account_statement_descriptor.isValid?.custom?.( {
			account_statement_descriptor: value,
		} );

	it.each( [ 'AB', 'A'.repeat( 23 ), '123456', 'STORE *TEST' ] )(
		'rejects invalid descriptor %p',
		( value ) => {
			expect( validate( value ) ).toContain(
				'Customer bank statement is invalid.'
			);
		}
	);

	it( 'accepts a valid statement descriptor', () => {
		expect( validate( 'WCPAY TEST STORE' ) ).toBeNull();
	} );
} );

describe( 'payout_bank_account visibility', () => {
	const originalSettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalSettings;
	} );

	it( 'hides the bank account block when accountLink is absent', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {},
		};
		expect( getFieldParts().payout_bank_account.isVisible?.( {} ) ).toBe(
			false
		);
	} );

	it( 'shows the bank account block when accountLink is present', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				accountLink: 'https://dashboard.stripe.com/express',
			},
		};
		expect( getFieldParts().payout_bank_account.isVisible?.( {} ) ).toBe(
			true
		);
	} );
} );
