/**
 * External dependencies
 */
import React, { useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { createRegistry, RegistryProvider } from '@wordpress/data';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useFormValidity } from '@wordpress/dataviews';

/**
 * Internal dependencies
 */
import { expressCheckoutLocation, getFieldParts } from '../field-parts';
import TestAccountNotice from '../test-account-notice';
import { recordEvent } from 'wcpay/tracks';

type RenderedPart = React.ComponentType< { item: Record< string, unknown > } >;

jest.mock( '@wordpress/api-fetch', () => jest.fn() );

jest.mock( 'wcpay/tracks', () => ( {
	recordEvent: jest.fn(),
} ) );

jest.mock(
	'wcpay/components/sandbox-mode-switch-to-live-notice/modal',
	() =>
		function MockSetupLivePaymentsModal( {
			source,
			onClose,
		}: {
			source: string;
			onClose: () => void;
		} ) {
			// Stateful hook catches nesting inside WordPress Notice's renderToString().
			const [ submitted, setSubmitted ] = useState( false );
			return (
				<div
					data-testid="setup-live-payments-modal"
					data-source={ source }
					data-submitted={ String( submitted ) }
				>
					<button onClick={ () => setSubmitted( true ) }>
						Submit
					</button>
					<button onClick={ onClose }>Close modal</button>
				</div>
			);
		}
);

describe( 'expressCheckoutLocation', () => {
	const woopayCart = expressCheckoutLocation( 'woopay', 'cart' );

	it( 'mirrors enabled state, keeps WooPay editable when express checkouts are in payment methods, and emits per-method booleans', () => {
		expect(
			woopayCart.getValue?.( {
				item: {
					is_woopay_enabled: true,
					express_checkout_cart_methods: [ 'woopay' ],
				},
			} )
		).toBe( true );
		expect(
			woopayCart.getValue?.( {
				item: {
					is_woopay_enabled: true,
					woopay_on_cart: false,
					express_checkout_cart_methods: [ 'woopay' ],
				},
			} )
		).toBe( false );
		expect(
			woopayCart.getValue?.( {
				item: {
					is_woopay_enabled: true,
					woopay_on_cart: true,
					express_checkout_cart_methods: [],
				},
			} )
		).toBe( true );
		expect( getFieldParts() ).toEqual(
			expect.objectContaining( {
				woopay_on_product: expect.any( Object ),
				payment_request_on_cart: expect.any( Object ),
				amazon_pay_on_checkout: expect.any( Object ),
			} )
		);
		expect(
			woopayCart.isDisabled?.( {
				item: {
					is_woopay_enabled: true,
					is_express_checkout_in_payment_methods_enabled: true,
				},
			} )
		).toBe( false );
		expect(
			woopayCart.setValue?.( {
				item: {
					express_checkout_cart_methods: [ 'woopay', 'amazon_pay' ],
				},
				value: false,
			} )
		).toEqual( { woopay_on_cart: false } );
		expect(
			woopayCart.setValue?.( {
				item: {},
				value: true,
			} )
		).toEqual( { woopay_on_cart: true } );

		// Disabled and shown off when WooPay itself is off, even if stored in the list.
		expect(
			woopayCart.getValue?.( {
				item: {
					is_woopay_enabled: false,
					woopay_on_cart: true,
					express_checkout_cart_methods: [ 'woopay' ],
				},
			} )
		).toBe( false );
		expect(
			woopayCart.isDisabled?.( {
				item: { is_woopay_enabled: false },
			} )
		).toBe( true );
		expect( woopayCart.getValue?.( { item: {} } ) ).toBe( false );
	} );

	it.each( [
		[
			'payment_request',
			{ is_payment_request_enabled: true },
			{ is_payment_request_enabled: false },
		],
		[
			'amazon_pay',
			{ enabled_payment_method_ids: [ 'card', 'amazon_pay' ] },
			{ enabled_payment_method_ids: [ 'card' ] },
		],
	] )(
		'locks %s locations when disabled or when express checkout in payment methods is on',
		( method, enabledItem, disabledItem ) => {
			const product = expressCheckoutLocation( method, 'product' );
			const cart = expressCheckoutLocation( method, 'cart' );
			const checkout = expressCheckoutLocation( method, 'checkout' );
			const allStored = {
				express_checkout_product_methods: [ method ],
				express_checkout_cart_methods: [ method ],
				express_checkout_checkout_methods: [],
			};

			expect(
				product.isDisabled?.( {
					item: { ...disabledItem, ...allStored },
				} )
			).toBe( true );
			expect(
				product.getValue?.( {
					item: { ...disabledItem, ...allStored },
				} )
			).toBe( false );

			const inPaymentMethods = {
				...enabledItem,
				...allStored,
				is_express_checkout_in_payment_methods_enabled: true,
			};
			expect( product.isDisabled?.( { item: inPaymentMethods } ) ).toBe(
				true
			);
			expect( product.getValue?.( { item: inPaymentMethods } ) ).toBe(
				false
			);
			expect( cart.isDisabled?.( { item: inPaymentMethods } ) ).toBe(
				true
			);
			expect( cart.getValue?.( { item: inPaymentMethods } ) ).toBe(
				false
			);
			expect( checkout.isDisabled?.( { item: inPaymentMethods } ) ).toBe(
				true
			);
			expect( checkout.getValue?.( { item: inPaymentMethods } ) ).toBe(
				true
			);

			// Enabled and unlocked: reads stored location lists and stays editable.
			const enabledUnlocked = {
				...enabledItem,
				...allStored,
				is_express_checkout_in_payment_methods_enabled: false,
			};
			expect( product.isDisabled?.( { item: enabledUnlocked } ) ).toBe(
				false
			);
			expect( product.getValue?.( { item: enabledUnlocked } ) ).toBe(
				true
			);
			expect( cart.isDisabled?.( { item: enabledUnlocked } ) ).toBe(
				false
			);
			expect( cart.getValue?.( { item: enabledUnlocked } ) ).toBe( true );
			expect( checkout.isDisabled?.( { item: enabledUnlocked } ) ).toBe(
				false
			);
			expect( checkout.getValue?.( { item: enabledUnlocked } ) ).toBe(
				false
			);
		}
	);

	it.each( [
		[
			'amazon_pay_placement_description',
			{ enabled_payment_method_ids: [ 'card' ] },
			'Choose where Amazon Pay buttons appear in your store. Enable Amazon Pay in WooPayments settings to change where buttons appear.',
		],
		[
			'payment_request_placement_description',
			{
				is_payment_request_enabled: true,
				is_express_checkout_in_payment_methods_enabled: true,
			},
			'Choose where Apple Pay / Google Pay buttons appear in your store. Apple Pay / Google Pay is shown in the payment methods list at checkout, so button placement cannot be changed here.',
		],
		[
			'woopay_placement_description',
			{ is_woopay_enabled: true },
			'Choose where WooPay buttons appear in your store.',
		],
	] )( 'explains placement state in %s', ( fieldId, item, expectedText ) => {
		const Description = getFieldParts()[ fieldId ]
			.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;
		render( <Description item={ item } /> );
		expect( screen.getByText( expectedText ) ).toBeInTheDocument();
	} );

	it( 'maps payment_request_button_style_description to google/apple so Apple Pay / Google Pay excludes itself from shared notices', () => {
		const originalConfig = ( global as Record< string, unknown > )
			.wcpaySettingsScreenConfig;
		const originalWcpaySettings = ( global as Record< string, unknown > )
			.wcpaySettings;
		( global as Record< string, unknown > ).wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
		};
		( global as Record< string, unknown > ).wcpaySettings = {
			featureFlags: { woopay: true, amazonPay: true },
		};
		const parent = createRegistry();
		parent.registerStore( 'core', {
			reducer: () => ( {} ),
			selectors: {
				getEditedEntityRecord: () => ( {
					id: 'woopayments',
					is_woopay_enabled: true,
					is_payment_request_enabled: true,
					enabled_payment_method_ids: [ 'card' ],
					available_payment_method_ids: [ 'card' ],
				} ),
				hasEditsForEntityRecord: () => false,
				isSavingEntityRecord: () => false,
				getLastEntitySaveError: () => undefined,
			},
		} );
		const Description = getFieldParts()
			.payment_request_button_style_description
			.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;

		try {
			render(
				<RegistryProvider value={ parent }>
					<Description item={ {} } />
				</RegistryProvider>
			);

			expect(
				screen.getByText(
					'These settings will also apply to the WooPay button on your store.',
					{ selector: '.wcpay-inline-notice__content' }
				)
			).toBeInTheDocument();
		} finally {
			( global as Record< string, unknown > ).wcpaySettingsScreenConfig =
				originalConfig;
			( global as Record< string, unknown > ).wcpaySettings =
				originalWcpaySettings;
		}
	} );

	it( 'handles missing or non-array location lists when reading', () => {
		expect(
			woopayCart.getValue?.( {
				item: {
					is_woopay_enabled: true,
					express_checkout_cart_methods: 'invalid',
				},
			} )
		).toBe( false );
		expect(
			woopayCart.getValue?.( {
				item: { is_woopay_enabled: true },
			} )
		).toBe( false );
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
		const { container } = render(
			<Notice item={ { ...unlocked, ...override } } />
		);
		expect( within( container ).getByText( expected ) ).toBeInTheDocument();
		expect(
			within( container ).getByRole( 'link', {
				name: 'Learn more about payout schedules (opens in a new tab)',
			} )
		).toHaveAttribute(
			'href',
			'https://woocommerce.com/document/woopayments/payouts/payout-schedule/'
		);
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

it( 'shows the test account notice only for test accounts outside development mode', () => {
	const originalWcpaySettings = ( global as Record< string, unknown > )
		.wcpaySettings;
	const { test_account_notice: testNotice } = getFieldParts();

	try {
		( global as Record< string, unknown > ).wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false, testDrive: true },
		};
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

		// Sandbox and live accounts should not see the test account notice.
		( global as Record< string, unknown > ).wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: false, testDrive: false },
		};
		expect(
			testNotice.isVisible?.( {
				is_test_mode_onboarding: true,
				is_dev_mode_enabled: false,
			} )
		).toBe( false );

		( global as Record< string, unknown > ).wcpaySettings = {
			isAccountConnected: true,
			accountStatus: { isLive: true, testDrive: false },
		};
		expect(
			testNotice.isVisible?.( {
				is_test_mode_onboarding: false,
				is_dev_mode_enabled: false,
			} )
		).toBe( false );
	} finally {
		( global as Record< string, unknown > ).wcpaySettings =
			originalWcpaySettings;
	}
} );

it( 'allows legacy fraud levels, manual schedules, and platform-set payout days to pass DataForm validation', () => {
	const parts = getFieldParts();
	const Harness = ( { data }: { data: Record< string, unknown > } ) => {
		const { isValid } = useFormValidity(
			data,
			[
				{
					id: 'current_protection_level',
					type: 'text',
					elements: [
						{ value: 'basic', label: 'Basic' },
						{ value: 'advanced', label: 'Advanced' },
					],
					isValid: parts.current_protection_level.isValid,
				},
				{
					id: 'deposit_schedule_interval',
					type: 'text',
					elements: [
						{ value: 'daily', label: 'Daily' },
						{ value: 'weekly', label: 'Weekly' },
						{ value: 'monthly', label: 'Monthly' },
					],
					isValid: parts.deposit_schedule_interval.isValid,
				},
				{
					id: 'deposit_schedule_weekly_anchor',
					type: 'text',
					elements: [
						{ value: 'monday', label: 'Monday' },
						{ value: 'friday', label: 'Friday' },
					],
					isValid: parts.deposit_schedule_weekly_anchor.isValid,
				},
				{
					id: 'deposit_schedule_monthly_anchor',
					type: 'integer',
					elements: parts.deposit_schedule_monthly_anchor.elements,
					isValid: parts.deposit_schedule_monthly_anchor.isValid,
				},
			],
			{
				fields: [
					'current_protection_level',
					'deposit_schedule_interval',
					'deposit_schedule_weekly_anchor',
					'deposit_schedule_monthly_anchor',
				],
			}
		);
		return <div data-testid="validity">{ String( isValid ) }</div>;
	};

	const { rerender } = render(
		<Harness
			data={ {
				current_protection_level: 'standard',
				deposit_schedule_interval: 'manual',
				deposit_schedule_weekly_anchor: 'sunday',
				deposit_schedule_monthly_anchor: 30,
			} }
		/>
	);
	expect( screen.getByTestId( 'validity' ) ).toHaveTextContent( 'true' );

	rerender(
		<Harness
			data={ {
				current_protection_level: 'high',
				deposit_schedule_interval: 'weekly',
				deposit_schedule_weekly_anchor: 'saturday',
				deposit_schedule_monthly_anchor: 29,
			} }
		/>
	);
	expect( screen.getByTestId( 'validity' ) ).toHaveTextContent( 'true' );
} );

describe( 'payout_bank_account', () => {
	const mockApiFetch = apiFetch as unknown as jest.Mock;

	afterEach( () => {
		mockApiFetch.mockReset();
	} );

	it( 'shows DepositFailureNotice when a default external account is errored', async () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				accountLink: 'https://dashboard.stripe.com/express/acct_123',
			},
		};
		mockApiFetch.mockResolvedValue( {
			account: {
				default_external_accounts: [ { status: 'errored' } ],
			},
		} );

		const PayoutBankAccount = getFieldParts().payout_bank_account
			.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;
		const { container } = render( <PayoutBankAccount item={ {} } /> );

		expect( mockApiFetch ).toHaveBeenCalledWith( {
			path: '/wc/v3/payments/deposits/overview-all',
		} );
		await waitFor( () =>
			expect(
				within( container ).getByText(
					/Payouts are currently paused because a recent payout failed/
				)
			).toBeInTheDocument()
		);
		expect(
			within( container ).getByRole( 'link', {
				name: /update your bank account details/i,
			} )
		).toHaveAttribute(
			'href',
			expect.stringContaining(
				'https://dashboard.stripe.com/express/acct_123'
			)
		);
	} );

	it( 'shows the standard bank account link when no external account is errored or the request fails', async () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {
				accountLink: 'https://dashboard.stripe.com/express/acct_123',
			},
		};
		mockApiFetch.mockRejectedValue( new Error( 'Network error' ) );

		const PayoutBankAccount = getFieldParts().payout_bank_account
			.render as React.ComponentType< {
			item: Record< string, unknown >;
		} >;
		const { container } = render( <PayoutBankAccount item={ {} } /> );

		await waitFor( () => expect( mockApiFetch ).toHaveBeenCalled() );
		expect(
			within( container ).getByText(
				/Manage and update your bank account information to receive payouts\./
			)
		).toBeInTheDocument();
		expect(
			within( container ).queryByText( /Payouts are currently paused/ )
		).not.toBeInTheDocument();
	} );
} );

it( 'shows debug logging as checked in development mode even when the option is stored off', () => {
	const { is_debug_log_enabled: debugLog } = getFieldParts();
	expect(
		debugLog.getValue?.( {
			item: { is_dev_mode_enabled: true, is_debug_log_enabled: false },
		} )
	).toBe( true );
	expect(
		debugLog.getValue?.( {
			item: { is_dev_mode_enabled: false, is_debug_log_enabled: false },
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
	it( 'records the click event, opens the live payments modal, and links to the test account docs', async () => {
		render( <TestAccountNotice /> );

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
		const modal = screen.getByTestId( 'setup-live-payments-modal' );
		expect( modal ).toHaveAttribute(
			'data-source',
			'wcadmin-settings-page'
		);
	} );
} );
describe( 'account_statement_descriptor validation', () => {
	const validate = ( value: unknown ) =>
		getFieldParts().account_statement_descriptor.isValid?.custom?.(
			value === undefined ? {} : { account_statement_descriptor: value }
		);

	it.each( [
		'ABCD',
		'   ABCD   ',
		'A'.repeat( 23 ),
		'123456',
		'STORE *TEST',
		'STORE "TEST"',
		"STORE 'TEST'",
		'STORE <TEST',
		'STORE >TEST',
	] )( 'rejects invalid descriptor %p', ( value ) => {
		expect( validate( value ) ).toContain(
			'Customer bank statement is invalid.'
		);
	} );

	it.each( [
		'',
		'   ',
		undefined,
		'ABCDE',
		'   ABCDE   ',
		'A'.repeat( 22 ),
		'WCPAY TEST STORE',
	] )( 'accepts valid or unset descriptor %p', ( value ) => {
		expect( validate( value ) ).toBeNull();
	} );
} );

describe( 'payout_bank_account visibility', () => {
	const originalSettings = ( global as Record< string, unknown > )
		.wcpaySettings;

	afterEach( () => {
		( global as Record< string, unknown > ).wcpaySettings =
			originalSettings;
	} );

	it( 'shows the bank account block only when accountLink is present', () => {
		( global as Record< string, unknown > ).wcpaySettings = {
			accountStatus: {},
		};
		expect( getFieldParts().payout_bank_account.isVisible?.( {} ) ).toBe(
			false
		);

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

describe( 'fraud protection link', () => {
	const globals = global as Record< string, unknown >;
	const hadConfig = 'wcpaySettingsScreenConfig' in globals;
	const originalConfig = globals.wcpaySettingsScreenConfig;
	afterEach( () => {
		if ( hadConfig ) {
			globals.wcpaySettingsScreenConfig = originalConfig;
		} else {
			delete globals.wcpaySettingsScreenConfig;
		}
	} );

	it( 'links Configure to the advanced fraud protection sub-page', () => {
		globals.wcpaySettingsScreenConfig = {
			kind: 'woo_settings_payments',
			recordId: 'woopayments',
			fraudRulesUrl: '/wp-admin/admin.php?page=fraud-protection',
		};
		const Link = getFieldParts().fraud_rules_link.render as RenderedPart;
		render( <Link item={ {} } /> );

		expect(
			screen.getByRole( 'link', {
				name: 'Configure advanced fraud protection rules',
			} )
		).toHaveAttribute(
			'href',
			'/wp-admin/admin.php?page=fraud-protection'
		);
	} );
} );

it( 'saves the chosen monthly payout day as a number', () => {
	const { deposit_schedule_monthly_anchor: anchor } = getFieldParts();

	expect( anchor.setValue?.( { item: {}, value: '16' } ) ).toEqual( {
		deposit_schedule_monthly_anchor: 16,
	} );
} );
