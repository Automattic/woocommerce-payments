/**
 * External dependencies
 */
import React, { useEffect, useState } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { Button, ExternalLink } from '@wordpress/components';
import { Link, Stack, Text } from '@wordpress/ui';
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import { DepositFailureNotice } from 'wcpay/components/deposits-overview/deposit-notices';
import { getDepositMonthlyAnchorLabel } from 'wcpay/deposits/utils';
import { AccountDetails } from './account-details';
import { ConnectionDetails, ConnectionStatusBadge } from './connection-details';
import {
	ButtonPreview,
	ButtonStyleNotices,
	PaymentMethods,
} from './existing-controls';
import {
	BorderRadiusControl,
	isWooPayGlobalThemeSupportEligible,
	StoreLogoControl,
	WooPayCheckoutPreview,
	WooPayGlobalThemeSupportControl,
} from './express-checkout-controls';
import {
	AccountCommunicationsEmailField,
	getAccountCommunicationsEmailError,
	ManualCaptureField,
	ProtectionLevelField,
	StripeBillingField,
} from './main-page-controls';
import { EditProps, Settings, isTestAccount, isTestModeLocked } from './shared';
import TestAccountNotice from './test-account-notice';
// Shown by read-only fields, since DataForm card descriptions can only be text.
import { CardDescription } from './card-description';
import InlineNotice from 'wcpay/components/inline-notice';
import { FraudRules, getRulesError, ShopperIPSource } from './fraud-rules';
import { FraudRulesLink } from './unsaved-changes-navigation';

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
	isValid?: {
		elements?: boolean;
		custom?: ( item: Settings ) => string | null;
	};
	render?: React.ComponentType< { item: Settings } >;
	getValue?: ( args: { item: Settings } ) => unknown;
	setValue?: ( args: { item: Settings; value: unknown } ) => Settings;
};

const expressCheckoutMethods = [
	'woopay',
	'payment_request',
	'amazon_pay',
] as const;

type ExpressCheckoutMethod = ( typeof expressCheckoutMethods )[ number ];

const isExpressMethodEnabled = ( method: string, item: Settings ): boolean => {
	if ( method === 'woopay' ) {
		return item.is_woopay_enabled === true;
	}
	if ( method === 'payment_request' ) {
		return item.is_payment_request_enabled === true;
	}
	if ( method === 'amazon_pay' ) {
		return (
			Array.isArray( item.enabled_payment_method_ids ) &&
			item.enabled_payment_method_ids.includes( 'amazon_pay' )
		);
	}
	return false;
};

const isLockedInPaymentMethodsList = (
	method: string,
	item: Settings
): boolean =>
	( method === 'payment_request' || method === 'amazon_pay' ) &&
	item.is_express_checkout_in_payment_methods_enabled === true;

/**
 * Shows an express checkout at one location, submitting a per-method boolean so saving one
 * sub-page cannot overwrite another sub-page's placement changes in the shared location list.
 */
export const expressCheckoutLocation = (
	method: string,
	location: string
): FieldParts => {
	const fieldKey = `${ method }_on_${ location }`;
	const listKey = `express_checkout_${ location }_methods`;
	const methods = ( item: Settings ) =>
		Array.isArray( item[ listKey ] ) ? ( item[ listKey ] as string[] ) : [];
	return {
		isDisabled: ( { item } ) =>
			! isExpressMethodEnabled( method, item ) ||
			isLockedInPaymentMethodsList( method, item ),
		getValue: ( { item } ) => {
			if ( isLockedInPaymentMethodsList( method, item ) ) {
				return location === 'checkout';
			}
			if ( ! isExpressMethodEnabled( method, item ) ) {
				return false;
			}
			return typeof item[ fieldKey ] === 'boolean'
				? Boolean( item[ fieldKey ] )
				: methods( item ).includes( method );
		},
		setValue: ( { value } ) => ( {
			[ fieldKey ]: Boolean( value ),
		} ),
	};
};

const getExpressCheckoutLocations = (): Record< string, FieldParts > =>
	Object.fromEntries(
		expressCheckoutMethods.flatMap( ( method ) =>
			[ 'product', 'cart', 'checkout' ].map( ( location ) => [
				`${ method }_on_${ location }`,
				expressCheckoutLocation( method, location ),
			] )
		)
	);

const isDevMode = ( { item }: { item: Settings } ) =>
	item.is_dev_mode_enabled === true;

const getStatementDescriptorError = ( item: Settings ): string | null => {
	const value = String( item.account_statement_descriptor ?? '' ).trim();
	// Allow an empty stored descriptor so accounts without one can still save unrelated settings.
	if ( value === '' ) {
		return null;
	}
	if (
		! /^.{5,22}$/.test( value ) ||
		! /[a-zA-Z]/.test( value ) ||
		! /^[^*"'<>]*$/.test( value )
	) {
		return __(
			'Customer bank statement is invalid. Statement should be between 5 and 22 characters long, contain at least single Latin character and does not contain special characters: \' " * < >',
			'woocommerce-payments'
		);
	}
	return null;
};
const isJapaneseAccount = ( item: Settings ) => item.account_country === 'JP';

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

const withLearnMoreLink = ( mixedString: string, href: string ) =>
	interpolateComponents( {
		mixedString,
		components: {
			learnMoreLink: (
				// @ts-expect-error: children is provided when interpolating the component
				<ExternalLink href={ href } />
			),
		},
	} );

type AccountStatusNoticeConfig = {
	status: 'warning' | 'error';
	title: string;
	message: string;
};

const accountStatusNoticeKeys = new Set( [
	'rejected',
	'under_review',
	'restricted',
	'restricted_soon',
] );

const getAccountStatusKey = (): string | null => {
	const accountStatus = wcpaySettings.accountStatus?.status;
	if ( typeof accountStatus !== 'string' ) {
		return null;
	}
	return accountStatus.startsWith( 'rejected' ) ? 'rejected' : accountStatus;
};

const getAccountStatusNotice = (): AccountStatusNoticeConfig | null => {
	const key = getAccountStatusKey();
	if ( ! key ) {
		return null;
	}
	const notices: Record< string, AccountStatusNoticeConfig > = {
		rejected: {
			status: 'error',
			title: __(
				'Your account has been rejected',
				'woocommerce-payments'
			),
			message: __(
				'Your WooPayments account application was not approved, so payments and payouts are disabled.',
				'woocommerce-payments'
			),
		},
		under_review: {
			status: 'warning',
			title: __( 'Your account is under review', 'woocommerce-payments' ),
			message: __(
				'Payments and payouts are paused while your account is being reviewed.',
				'woocommerce-payments'
			),
		},
		restricted: {
			status: 'error',
			title: __( 'Your account is restricted', 'woocommerce-payments' ),
			message: __(
				'Payments or payouts are currently restricted. Update your account details to restore full access.',
				'woocommerce-payments'
			),
		},
		restricted_soon: {
			status: 'warning',
			title: __(
				'Action required to keep your account active',
				'woocommerce-payments'
			),
			message: __(
				'Additional information is needed to prevent restrictions on your payments and payouts.',
				'woocommerce-payments'
			),
		},
	};
	return notices[ key ] ?? null;
};

const AccountStatusNotice = () => {
	const notice = getAccountStatusNotice();
	if ( ! notice ) {
		return null;
	}
	const overviewUrl = wcpaySettingsScreenConfig.overviewUrl;
	return (
		<InlineNotice status={ notice.status } isDismissible={ false } icon>
			<Stack direction="column" gap="md">
				<Stack direction="column" gap="xs">
					<strong>{ notice.title }</strong>
					<Text render={ <p /> }>{ notice.message }</Text>
				</Stack>
				{ overviewUrl && (
					<Stack direction="row" gap="md" align="center" wrap="wrap">
						<Button
							variant="secondary"
							size="compact"
							href={ overviewUrl }
						>
							{ __(
								'View payments overview',
								'woocommerce-payments'
							) }
						</Button>
					</Stack>
				) }
			</Stack>
		</InlineNotice>
	);
};

const getPayoutScheduleDescription = (
	delayDays: unknown,
	interval: unknown
): string => {
	const templates: Record< string, string > = {
		daily:
			/* translators: %s: number of business days. */
			__(
				'Funds are available for payout %s business days after they’re received, and payouts will occur every business day.',
				'woocommerce-payments'
			),
		weekly:
			/* translators: %s: number of business days. */
			__(
				'Funds are available for payout %s business days after they’re received, and payouts that fall on a holiday will initiate on the next business day.',
				'woocommerce-payments'
			),
		monthly:
			/* translators: %s: number of business days. */
			__(
				'Funds are available for payout %s business days after they’re received, and payouts scheduled on a weekend will be sent on the next business day.',
				'woocommerce-payments'
			),
	};
	return sprintf(
		templates[ String( interval ) ] ??
			/* translators: %s: number of business days. */
			__(
				'Funds are available for payout %s business days after they’re received.',
				'woocommerce-payments'
			),
		String( delayDays ?? '' )
	);
};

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

const PayoutBankAccount = () => {
	const accountLink = wcpaySettings.accountStatus?.accountLink;
	const [ hasErroredExternalAccount, setHasErroredExternalAccount ] =
		useState( false );

	useEffect( () => {
		if ( ! accountLink ) {
			return;
		}
		let cancelled = false;
		apiFetch< {
			account?: {
				default_external_accounts?: { status?: string }[];
			};
		} >( { path: '/wc/v3/payments/deposits/overview-all' } )
			.then( ( overviews ) => {
				if ( cancelled ) {
					return;
				}
				setHasErroredExternalAccount(
					overviews?.account?.default_external_accounts?.some(
						( externalAccount ) =>
							externalAccount.status === 'errored'
					) ?? false
				);
			} )
			.catch( () => undefined );
		return () => {
			cancelled = true;
		};
	}, [ accountLink ] );

	return (
		<Stack direction="column" gap="xs">
			<Text variant="body-md" render={ <p /> }>
				{ __( 'Manage your bank account', 'woocommerce-payments' ) }
			</Text>
			{ hasErroredExternalAccount ? (
				<DepositFailureNotice updateAccountLink={ accountLink } />
			) : (
				<CardDescription
					text={ __(
						'Manage and update your bank account information to receive payouts.',
						'woocommerce-payments'
					) }
					link={
						accountLink
							? {
									href: accountLink,
									label: __(
										'Manage in Stripe',
										'woocommerce-payments'
									),
								}
							: undefined
					}
				/>
			) }
		</Stack>
	);
};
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
		isVisible: () => Boolean( wcpaySettings.accountStatus?.accountLink ),
		render: PayoutBankAccount,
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
	const methodNames: Record< ExpressCheckoutMethod, string > = {
		woopay: __( 'WooPay', 'woocommerce-payments' ),
		payment_request: __( 'Apple Pay / Google Pay', 'woocommerce-payments' ),
		amazon_pay: __( 'Amazon Pay', 'woocommerce-payments' ),
	};
	const cardDescriptions = Object.fromEntries(
		expressCheckoutMethods.flatMap( ( method ) => [
			[
				`${ method }_placement_description`,
				{
					render: ( { item }: { item: Settings } ) => {
						const methodName = methodNames[ method ];
						const baseText = sprintf(
							/* translators: %s: express checkout name, such as WooPay. */
							__(
								'Choose where %s buttons appear in your store.',
								'woocommerce-payments'
							),
							methodName
						);
						let disabledNote = '';
						if ( ! isExpressMethodEnabled( method, item ) ) {
							disabledNote = ` ${ sprintf(
								/* translators: %s: express checkout name, such as WooPay. */
								__(
									'Enable %s in WooPayments settings to change where buttons appear.',
									'woocommerce-payments'
								),
								methodName
							) }`;
						} else if (
							isLockedInPaymentMethodsList( method, item )
						) {
							disabledNote = ` ${ sprintf(
								/* translators: %s: express checkout name, such as Apple Pay / Google Pay. */
								__(
									'%s is shown in the payment methods list at checkout, so button placement cannot be changed here.',
									'woocommerce-payments'
								),
								methodName
							) }`;
						}
						return (
							<CardDescription
								text={ `${ baseText }${ disabledNote }` }
							/>
						);
					},
				},
			],
			[
				`${ method }_button_style_description`,
				{
					render: () => (
						<>
							<CardDescription
								text={ sprintf(
									/* translators: %s: express checkout name, such as WooPay. */
									__(
										'Configure the display of %s buttons on your store.',
										'woocommerce-payments'
									),
									methodNames[ method ]
								) }
							/>
							<ButtonStyleNotices
								currentMethod={
									method === 'payment_request'
										? 'google/apple'
										: method
								}
							/>
						</>
					),
				},
			],
		] )
	);

	const storePages =
		typeof wcSettings !== 'undefined' ? wcSettings.storePages : undefined;

	return {
		...cardDescriptions,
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
		// Test accounts and development mode set the mode, so merchants can't switch it.
		isDisabled: ( { item } ) => isTestModeLocked( item ),
		render: ConnectionStatusBadge,
		Edit: ConnectionDetails,
	},
	account_details_summary: {
		render: AccountDetails,
	},
	account_communications_email: {
		Edit: AccountCommunicationsEmailField,
		isValid: { custom: getAccountCommunicationsEmailError },
	},
	test_account_notice: {
		render: TestAccountNotice,
		isVisible: ( item ) =>
			isTestAccount( item ) && item.is_dev_mode_enabled !== true,
	},
	account_status_notice: {
		render: AccountStatusNotice,
		isVisible: ( item ) => {
			const key = getAccountStatusKey();
			return (
				! isTestAccount( item ) &&
				key !== null &&
				accountStatusNoticeKeys.has( key )
			);
		},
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
		Edit: ProtectionLevelField,
		// Legacy stores saved on `standard` or `high` must still be able to save unrelated settings.
		isValid: { elements: false },
		isDisabled: ( { item } ) =>
			item.advanced_fraud_protection_settings === 'error',
	},
	fraud_rules_link: {
		render: () => <FraudRulesLink />,
		isVisible: ( item ) =>
			item.current_protection_level === 'advanced' &&
			item.advanced_fraud_protection_settings !== 'error',
	},
	fraud_prevention_proxy_support: {
		Edit: ShopperIPSource,
	},
	advanced_fraud_protection_settings: {
		Edit: FraudRules,
		isValid: { custom: getRulesError },
	},
	enabled_payment_method_ids: {
		Edit: PaymentMethods,
	},
	is_manual_capture_enabled: {
		Edit: ManualCaptureField,
		isDisabled: ( { item } ) =>
			item.is_manual_capture_enabled !== true &&
			item.is_stripe_billing_enabled === true,
	},
	account_statement_descriptor: {
		isValid: { custom: getStatementDescriptorError },
	},
	account_statement_descriptor_kanji: {
		isVisible: isJapaneseAccount,
	},
	account_statement_descriptor_kana: {
		isVisible: isJapaneseAccount,
	},
	deposit_schedule_interval: {
		// Hide the select when the account has no schedule.
		isVisible: ( item ) => Boolean( item.deposit_schedule_interval ),
		isDisabled: isPayoutScheduleLocked,
		// Accounts with a `manual` payout schedule are outside the selectable options and must not block saving.
		isValid: { elements: false },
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
		// Platform-set values outside the selectable options (e.g. weekend days) must not block saving.
		isValid: { elements: false },
	},
	deposit_schedule_monthly_anchor: {
		elements: [ ...validMonthlyAnchors ].map( ( anchor ) => ( {
			value: anchor,
			label: getDepositMonthlyAnchorLabel( { monthlyAnchor: anchor } ),
		} ) ),
		setValue: ( { value } ) => ( {
			deposit_schedule_monthly_anchor: Number( value ),
		} ),
		isVisible: ( item ) => item.deposit_schedule_interval === 'monthly',
		isDisabled: isPayoutScheduleLocked,
		// Platform-set values outside the selectable options must not block saving.
		isValid: { elements: false },
	},
	is_multi_currency_enabled: {
		description: withLearnMoreLink(
			__(
				'Allow customers to shop and pay in multiple currencies. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
				'woocommerce-payments'
			),
			'https://woocommerce.com/document/woopayments/currencies/multi-currency-setup/'
		),
	},
	is_stripe_billing_enabled: {
		Edit: StripeBillingField,
		isVisible: () =>
			Boolean(
				wcpaySettings.isSubscriptionsActive &&
				wcpaySettings.isStripeBillingEligible
			),
		isDisabled: ( { item } ) =>
			item.is_stripe_billing_enabled !== true &&
			item.is_manual_capture_enabled === true,
	},
	is_debug_log_enabled: {
		...( typeof wcpaySettingsScreenConfig !== 'undefined' &&
		wcpaySettingsScreenConfig.logsUrl
			? {
					description: interpolateComponents( {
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
					} ),
				}
			: {} ),
		getValue: ( { item } ) =>
			item.is_dev_mode_enabled === true ||
			item.is_debug_log_enabled === true,
		isDisabled: isDevMode,
	},
} );
