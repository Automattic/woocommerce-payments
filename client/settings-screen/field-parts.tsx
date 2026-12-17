/**
 * External dependencies
 */
import React from 'react';
import { Button, ExternalLink } from '@wordpress/components';
import { Link } from '@wordpress/ui';
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import { getDepositMonthlyAnchorLabel } from 'wcpay/deposits/utils';
import { AccountDetails } from './account-details';
import { ConnectionDetails, ConnectionStatusBadge } from './connection-details';
import { ButtonPreview, PaymentMethods } from './existing-controls';
import {
	BorderRadiusControl,
	EditProps,
	isWooPayGlobalThemeSupportEligible,
	WooPayCheckoutPreview,
	WooPayGlobalThemeSupportControl,
} from './express-checkout-controls';
import { StoreLogoControl } from './store-logo-control';
import TestAccountNotice from './test-account-notice';
import { getCurrentEntityName } from './settings-registry';
import InlineNotice from 'wcpay/components/inline-notice';
import { FraudRules, getRulesError } from './fraud-rules';

export type Settings = Record< string, unknown >;

/** The parts of a field that PHP can't describe. They're merged into the field registered with the Fields API. */
export type FieldParts = {
	description?: React.ReactNode;
	elements?: {
		value: string | number;
		label: string;
		description?: string;
	}[];
	// eslint-disable-next-line @typescript-eslint/naming-convention -- DataForm field property.
	Edit?: React.ComponentType< EditProps >;
	isVisible?: ( item: Settings ) => boolean;
	isDisabled?: ( args: { item: Settings } ) => boolean;
	isValid?: { custom?: ( item: Settings ) => string | null };
	render?: React.ComponentType< { item: Settings } >;
	getValue?: ( args: { item: Settings } ) => unknown;
	setValue?: ( args: { item: Settings; value: unknown } ) => Settings;
};

/** Shows an express checkout at one location, stored as the method's ID in that location's list of methods. */
export const expressCheckoutLocation = (
	method: string,
	location: string
): FieldParts => {
	const key = `express_checkout_${ location }_methods`;
	const methods = ( item: Settings ) =>
		Array.isArray( item[ key ] ) ? ( item[ key ] as string[] ) : [];
	return {
		getValue: ( { item } ) => methods( item ).includes( method ),
		setValue: ( { item, value } ) => ( {
			[ key ]: [
				...methods( item ).filter( ( entry ) => entry !== method ),
				...( value ? [ method ] : [] ),
			],
		} ),
	};
};

const getExpressCheckoutLocations = (): Record< string, FieldParts > =>
	Object.fromEntries(
		[ 'woopay', 'payment_request', 'amazon_pay' ].flatMap( ( method ) =>
			[ 'product', 'cart', 'checkout' ].map( ( location ) => [
				`${ method }_on_${ location }`,
				expressCheckoutLocation( method, location ),
			] )
		)
	);

const isDevMode = ( { item }: { item: Settings } ) =>
	item.is_dev_mode_enabled === true;

const isTestAccount = ( item: Settings ) =>
	item.is_test_mode_onboarding === true;

const isJapaneseAccount = ( item: Settings ) => item.account_country === 'JP';

// Matches the existing settings page, which hides the schedule when payouts are restricted or new.
const isPayoutScheduleLocked = ( { item }: { item: Settings } ) =>
	item.deposit_status !== 'enabled' ||
	item.deposit_restrictions === 'schedule_restricted' ||
	item.deposit_completed_waiting_period !== true;

const validWeeklyAnchors = new Set( [
	'monday',
	'tuesday',
	'wednesday',
	'thursday',
	'friday',
] );

const validMonthlyAnchors = new Set( [
	...Array.from( { length: 28 }, ( unused, index ) => index + 1 ),
	31,
] );

const getAccountStatusNotice = (): {
	status: 'warning' | 'error';
	title: string;
	message: string;
} | null => {
	const accountStatus = wcpaySettings.accountStatus?.status;
	if ( typeof accountStatus !== 'string' ) {
		return null;
	}
	if ( accountStatus.startsWith( 'rejected' ) ) {
		return {
			status: 'error',
			title: __(
				'Your account has been rejected',
				'woocommerce-payments'
			),
			message: __(
				'Your WooPayments account application was not approved, so payments and payouts are disabled.',
				'woocommerce-payments'
			),
		};
	}
	if ( accountStatus === 'under_review' ) {
		return {
			status: 'warning',
			title: __( 'Your account is under review', 'woocommerce-payments' ),
			message: __(
				'Payments and payouts are paused while your account is being reviewed.',
				'woocommerce-payments'
			),
		};
	}
	if ( accountStatus === 'restricted' ) {
		return {
			status: 'error',
			title: __( 'Your account is restricted', 'woocommerce-payments' ),
			message: __(
				'Payments or payouts are currently restricted. Update your account details to restore full access.',
				'woocommerce-payments'
			),
		};
	}
	if ( accountStatus === 'restricted_soon' ) {
		return {
			status: 'warning',
			title: __(
				'Action required to keep your account active',
				'woocommerce-payments'
			),
			message: __(
				'Additional information is needed to prevent restrictions on your payments and payouts.',
				'woocommerce-payments'
			),
		};
	}
	return null;
};

/** Tells a merchant with a restricted, under-review, or rejected account where to resolve it. */
const AccountStatusNotice = () => {
	const notice = getAccountStatusNotice();
	if ( ! notice ) {
		return null;
	}
	const overviewUrl = wcpaySettingsScreenConfig.overviewUrl;
	return (
		<InlineNotice
			status={ notice.status }
			isDismissible={ false }
			icon
			className="wcpay-settings-screen__test-account-notice"
		>
			<strong>{ notice.title }</strong>
			<p>{ notice.message }</p>
			{ overviewUrl && (
				<Button variant="secondary" size="compact" href={ overviewUrl }>
					{ __( 'View payments overview', 'woocommerce-payments' ) }
				</Button>
			) }
		</InlineNotice>
	);
};

// Matches the payout schedule description copy with interval-specific clauses.
const getPayoutScheduleDescription = (
	delayDays: unknown,
	interval: unknown
): string => {
	const days = String( delayDays ?? '' );
	switch ( String( interval ) ) {
		case 'daily':
			return sprintf(
				/* translators: %s: number of business days. */
				__(
					'Funds are available for payout %s business days after they’re received, and payouts will occur every business day.',
					'woocommerce-payments'
				),
				days
			);
		case 'weekly':
			return sprintf(
				/* translators: %s: number of business days. */
				__(
					'Funds are available for payout %s business days after they’re received, and payouts that fall on a holiday will initiate on the next business day.',
					'woocommerce-payments'
				),
				days
			);
		case 'monthly':
			return sprintf(
				/* translators: %s: number of business days. */
				__(
					'Funds are available for payout %s business days after they’re received, and payouts scheduled on a weekend will be sent on the next business day.',
					'woocommerce-payments'
				),
				days
			);
		default:
			return sprintf(
				/* translators: %s: number of business days. */
				__(
					'Funds are available for payout %s business days after they’re received.',
					'woocommerce-payments'
				),
				days
			);
	}
};

/** Explains why the payout schedule can't be changed, as the classic settings page does. */
const PayoutScheduleNotice = ( { item }: { item: Settings } ) => (
	<InlineNotice status="warning" isDismissible={ false } icon>
		{ item.deposit_status !== 'enabled' ||
		item.deposit_restrictions === 'schedule_restricted'
			? __(
					'Payout scheduling is currently unavailable for your store.',
					'woocommerce-payments'
				)
			: __(
					'Payout scheduling becomes available after the standard 7-day waiting period for new accounts is complete.',
					'woocommerce-payments'
				) }{ ' ' }
		<ExternalLink href="https://woocommerce.com/document/woopayments/payouts/payout-schedule/">
			{ __(
				'Learn more about payout schedules',
				'woocommerce-payments'
			) }
		</ExternalLink>
	</InlineNotice>
);

/** A card's description, shown by a read-only field since DataForm card descriptions can only be text. */
const CardDescription = ( {
	text,
	link,
}: {
	text: string;
	link?: { href: string; label: string };
} ) => (
	<p className="wcpay-settings-screen__card-description">
		{ text }
		{ link && (
			<>
				{ ' ' }
				<ExternalLink href={ link.href }>{ link.label }</ExternalLink>
			</>
		) }
	</p>
);

const getCardDescriptions = (): Record< string, FieldParts > => ( {
	fraud_protection_description: {
		render: () => (
			<CardDescription
				text={ __(
					'Help avoid unauthorized transactions and disputes by setting your fraud protection level.',
					'woocommerce-payments'
				) }
				link={ {
					href: 'https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/',
					label: __(
						'Learn more about fraud protection',
						'woocommerce-payments'
					),
				} }
			/>
		),
	},
	payouts_description: {
		render: ( { item } ) => (
			<CardDescription
				text={ getPayoutScheduleDescription(
					item.deposit_delay_days,
					item.deposit_schedule_interval
				) }
				link={ {
					href: 'https://woocommerce.com/document/woopayments/payouts/payout-schedule/',
					label: __(
						'Learn more about payout schedules',
						'woocommerce-payments'
					),
				} }
			/>
		),
	},
	payout_bank_account: {
		render: () => (
			<div className="wcpay-settings-screen__bank-account">
				<p className="wcpay-settings-screen__bank-account-title">
					{ __( 'Manage your bank account', 'woocommerce-payments' ) }
				</p>
				<CardDescription
					text={ __(
						'Manage and update your bank account information to receive payouts.',
						'woocommerce-payments'
					) }
					link={
						wcpaySettings.accountStatus?.accountLink
							? {
									href: wcpaySettings.accountStatus
										.accountLink,
									label: __(
										'Manage in Stripe',
										'woocommerce-payments'
									),
								}
							: undefined
					}
				/>
			</div>
		),
	},
	transactions_description: {
		render: () => (
			<CardDescription
				text={ __(
					"Update your store's configuration to ensure smooth transactions.",
					'woocommerce-payments'
				) }
				link={ {
					href: 'https://woocommerce.com/document/woopayments/',
					label: __(
						'View our documentation',
						'woocommerce-payments'
					),
				} }
			/>
		),
	},
	customer_facing_details_description: {
		render: () => (
			<CardDescription
				text={ __(
					'Update the details your customers see on their bank statement and when they reach out for support.',
					'woocommerce-payments'
				) }
			/>
		),
	},
} );

const getExpressCheckoutParts = (): Record< string, FieldParts > => {
	const methodNames: Record< string, string > = {
		woopay: __( 'WooPay', 'woocommerce-payments' ),
		payment_request: __(
			'Apple Pay and Google Pay',
			'woocommerce-payments'
		),
		amazon_pay: __( 'Amazon Pay', 'woocommerce-payments' ),
	};
	const placementDescriptions = Object.fromEntries(
		Object.entries( methodNames ).map( ( [ method, name ] ) => [
			`${ method }_placement_description`,
			{
				render: () => (
					<CardDescription
						text={ sprintf(
							/* translators: %s: express checkout name, such as WooPay. */
							__(
								'Choose where %s buttons appear in your store.',
								'woocommerce-payments'
							),
							name
						) }
					/>
				),
			},
		] )
	);

	const storePages = (
		window.wcSettings as unknown as
			| {
					storePages?: {
						privacy?: { permalink?: string };
						terms?: { permalink?: string };
					};
			  }
			| undefined
	 )?.storePages;

	return {
		...placementDescriptions,
		button_style_description: {
			render: () => (
				<CardDescription
					text={ sprintf(
						/* translators: %s: express checkout name, such as WooPay. */
						__(
							'Configure the display of %s buttons on your store.',
							'woocommerce-payments'
						),
						methodNames[
							getCurrentEntityName() === 'woopayments/woopay'
								? 'woopay'
								: 'payment_request'
						]
					) }
				/>
			),
		},
		payment_request_button_type: {
			description: __(
				'Select a button label that fits best with the flow of purchase or payment experience on your store.',
				'woocommerce-payments'
			),
		},
		payment_request_button_size: {
			elements: [
				{
					value: 'small',
					label: __( 'Small (40 px)', 'woocommerce-payments' ),
				},
				{
					value: 'medium',
					label: __( 'Medium (48 px)', 'woocommerce-payments' ),
				},
				{
					value: 'large',
					label: __( 'Large (55 px)', 'woocommerce-payments' ),
				},
			],
		},
		payment_request_button_theme: {
			elements: [
				{
					value: 'dark',
					label: __( 'Dark', 'woocommerce-payments' ),
					description: __(
						'Recommended for white or light-colored backgrounds with high contrast.',
						'woocommerce-payments'
					),
				},
				{
					value: 'light',
					label: __( 'Light', 'woocommerce-payments' ),
					description: __(
						'Recommended for dark or colored backgrounds with high contrast.',
						'woocommerce-payments'
					),
				},
				{
					value: 'light-outline',
					label: __( 'Outline', 'woocommerce-payments' ),
					description: __(
						'Recommended for white or light-colored backgrounds with insufficient contrast.',
						'woocommerce-payments'
					),
				},
			],
		},
		payment_request_button_border_radius: {
			Edit: BorderRadiusControl,
		},
		button_preview: {
			render: ButtonPreview,
		},
		woopay_store_logo: {
			Edit: StoreLogoControl,
		},
		is_woopay_global_theme_support_enabled: {
			Edit: WooPayGlobalThemeSupportControl,
			isVisible: isWooPayGlobalThemeSupportEligible,
		},
		woopay_custom_message: {
			description: interpolateComponents( {
				mixedString: __(
					'Override the default {{privacyLink}}privacy policy{{/privacyLink}} and {{termsLink}}terms of service{{/termsLink}}, or add custom text to WooPay checkout. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
					'woocommerce-payments'
				),
				components: {
					privacyLink: storePages?.privacy?.permalink ? (
						<Link href={ storePages.privacy.permalink } />
					) : (
						<span />
					),
					termsLink: storePages?.terms?.permalink ? (
						<Link href={ storePages.terms.permalink } />
					) : (
						<span />
					),
					learnMoreLink: (
						// @ts-expect-error: children is provided when interpolating the component
						<ExternalLink href="https://woocommerce.com/document/woopay-merchant-documentation/#checkout-appearance" />
					),
				},
			} ),
		},
		woopay_checkout_preview: {
			render: WooPayCheckoutPreview,
		},
	};
};

export const getFieldParts = (): Record< string, FieldParts > => ( {
	...getCardDescriptions(),
	...getExpressCheckoutParts(),
	...getExpressCheckoutLocations(),
	is_test_mode_enabled: {
		// Test accounts and development mode can only take test payments, so test mode stays on.
		getValue: ( { item } ) =>
			isTestAccount( item ) ||
			item.is_dev_mode_enabled === true ||
			item.is_test_mode_enabled === true,
		isDisabled: ( { item } ) =>
			isTestAccount( item ) || item.is_dev_mode_enabled === true,
		render: ConnectionStatusBadge,
		Edit: ConnectionDetails,
	},
	account_details_summary: {
		render: AccountDetails,
	},
	account_communications_email: {
		description: (
			<>
				{ `${ __(
					'Receive important notifications about your WooPayments account.',
					'woocommerce-payments'
				) } ${ __(
					'Anyone with access to this email address will be treated as the account owner. Please verify the address carefully.',
					'woocommerce-payments'
				) }` }{ ' ' }
				<ExternalLink href="https://woocommerce.com/document/woopayments/settings-guide/#account-notifications">
					{ __( 'Learn more', 'woocommerce-payments' ) }
				</ExternalLink>
			</>
		),
	},
	test_account_notice: {
		render: TestAccountNotice,
		isVisible: ( item ) =>
			isTestAccount( item ) && item.is_dev_mode_enabled !== true,
	},
	account_status_notice: {
		render: AccountStatusNotice,
		isVisible: ( item ) =>
			! isTestAccount( item ) && getAccountStatusNotice() !== null,
	},
	fraud_protection_error: {
		render: () => (
			<InlineNotice status="error" isDismissible={ false } icon>
				{ __(
					'There was an error retrieving your fraud protection settings. Please refresh the page to try again.',
					'woocommerce-payments'
				) }
			</InlineNotice>
		),
		isVisible: ( item ) =>
			item.advanced_fraud_protection_settings === 'error',
	},
	payout_schedule_notice: {
		render: PayoutScheduleNotice,
		isVisible: ( item ) => isPayoutScheduleLocked( { item } ),
	},
	current_protection_level: {
		elements: [
			{
				value: 'basic',
				label: __( 'Basic', 'woocommerce-payments' ),
				description: __(
					"Provides basic anti-fraud protection only. Payments will be blocked if the card's issuing bank cannot verify the CVV.",
					'woocommerce-payments'
				),
			},
			{
				value: 'advanced',
				label: __( 'Advanced', 'woocommerce-payments' ),
				description: __(
					'Allows you to fine-tune the level of filtering according to your business needs.',
					'woocommerce-payments'
				),
			},
		],
		isDisabled: ( { item } ) =>
			item.advanced_fraud_protection_settings === 'error',
	},
	fraud_rules_link: {
		render: () => (
			<Button
				variant="secondary"
				className="wcpay-settings-screen__fraud-rules-link"
				href={ wcpaySettingsScreenConfig.fraudRulesUrl }
			>
				{ __( 'Configure', 'woocommerce-payments' ) }
			</Button>
		),
		isVisible: ( item ) => item.current_protection_level === 'advanced',
	},
	advanced_fraud_protection_settings: {
		Edit: FraudRules,
		isValid: { custom: getRulesError },
	},
	enabled_payment_method_ids: {
		Edit: PaymentMethods,
	},
	is_manual_capture_enabled: {
		description: interpolateComponents( {
			mixedString: __(
				'Issue an authorization on checkout and capture later. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
				'woocommerce-payments'
			),
			components: {
				learnMoreLink: (
					// @ts-expect-error: children is provided when interpolating the component
					<ExternalLink href="https://woocommerce.com/document/woopayments/settings-guide/authorize-and-capture/" />
				),
			},
		} ),
		isDisabled: ( { item } ) => item.is_stripe_billing_enabled === true,
	},
	account_statement_descriptor_kanji: {
		isVisible: isJapaneseAccount,
	},
	account_statement_descriptor_kana: {
		isVisible: isJapaneseAccount,
	},
	deposit_schedule_interval: {
		// An account without a schedule has no interval, which would fail validation and block saving.
		isVisible: ( item ) => Boolean( item.deposit_schedule_interval ),
		isDisabled: isPayoutScheduleLocked,
		setValue: ( { item, value } ) => {
			const edits: Settings = { deposit_schedule_interval: value };
			if (
				value === 'weekly' &&
				! validWeeklyAnchors.has(
					String( item.deposit_schedule_weekly_anchor ?? '' )
				)
			) {
				edits.deposit_schedule_weekly_anchor = 'monday';
			}
			if (
				value === 'monthly' &&
				! validMonthlyAnchors.has(
					Number( item.deposit_schedule_monthly_anchor )
				)
			) {
				edits.deposit_schedule_monthly_anchor = 1;
			}
			return edits;
		},
	},
	deposit_schedule_weekly_anchor: {
		isVisible: ( item ) => item.deposit_schedule_interval === 'weekly',
		isDisabled: isPayoutScheduleLocked,
	},
	deposit_schedule_monthly_anchor: {
		// Days 1 to 28, and 31 for the last day of the month.
		elements: [ ...validMonthlyAnchors ].map( ( anchor ) => ( {
			value: anchor,
			label: getDepositMonthlyAnchorLabel( { monthlyAnchor: anchor } ),
		} ) ),
		getValue: ( { item } ) => {
			const raw = item.deposit_schedule_monthly_anchor;
			if ( raw === null || raw === undefined || raw === '' ) {
				return raw;
			}
			const parsed = Number( raw );
			return Number.isNaN( parsed ) ? raw : parsed;
		},
		setValue: ( { value } ) => ( {
			deposit_schedule_monthly_anchor: Number( value ),
		} ),
		isVisible: ( item ) => item.deposit_schedule_interval === 'monthly',
		isDisabled: isPayoutScheduleLocked,
	},
	is_multi_currency_enabled: {
		description: interpolateComponents( {
			mixedString: __(
				'Allow customers to shop and pay in multiple currencies. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
				'woocommerce-payments'
			),
			components: {
				learnMoreLink: (
					// @ts-expect-error: children is provided when interpolating the component
					<ExternalLink href="https://woocommerce.com/document/woopayments/currencies/multi-currency-setup/" />
				),
			},
		} ),
	},
	is_stripe_billing_enabled: {
		description: interpolateComponents( {
			mixedString: sprintf(
				__(
					'Future %s subscriptions will use Stripe Billing, which charges a 1%% fee on the full total of any order' +
						' containing a subscription. It supports card payments only and does not support all' +
						' WooCommerce Subscriptions features. {{learnMoreLink}}Learn more about fees{{/learnMoreLink}}',
					'woocommerce-payments'
				),
				'WooPayments'
			),
			components: {
				learnMoreLink: (
					// @ts-expect-error: children is provided when interpolating the component
					<ExternalLink href="https://woocommerce.com/document/woopayments/fees/" />
				),
			},
		} ),
		isVisible: () => wcpaySettings.isStripeBillingEligible === true,
	},
	is_debug_log_enabled: {
		description:
			typeof wcpaySettingsScreenConfig !== 'undefined' &&
			wcpaySettingsScreenConfig.logsUrl
				? interpolateComponents( {
						mixedString: __(
							'When enabled, payment errors are logged in {{logsLink}}WooCommerce Status Logs{{/logsLink}}.',
							'woocommerce-payments'
						),
						components: {
							logsLink: (
								<Link
									href={ wcpaySettingsScreenConfig.logsUrl }
								/>
							),
						},
					} )
				: __(
						'When enabled, payment error logs will be saved to WooCommerce > Status > Logs.',
						'woocommerce-payments'
					),
		isDisabled: isDevMode,
	},
} );
