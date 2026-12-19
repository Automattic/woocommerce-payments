/**
 * External dependencies
 */
import React, { useId, useState } from 'react';
import {
	Card,
	CheckboxControl,
	InputControl,
	InputLayout,
	Link,
	Notice,
	RadioGroupControl,
	Stack,
	Text,
} from '@wordpress/ui';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import { getCurrency } from 'multi-currency/interface/functions';
import { getAdminUrl } from 'wcpay/utils';
import {
	Outcomes,
	ProtectionLevel,
	Rules,
} from '../settings/fraud-protection/advanced-settings/constants';
import {
	getFloatValue,
	getSettingCountries,
	getSupportedCountriesType,
	isSellingToAvsSupportedLocations,
	OrderItemsThresholdValidation,
	PurchasePriceThresholdValidation,
	readRuleset,
	writeRuleset,
} from '../settings/fraud-protection/advanced-settings/utils';
import {
	FraudPreventionOrderItemsThresholdSetting,
	FraudPreventionPurchasePriceThresholdSetting,
	FraudPreventionSetting,
	FraudProtectionRule,
	ProtectionSettingsUI,
} from '../settings/fraud-protection/interfaces';
import { EditProps, Settings } from './express-checkout-controls';

type Ruleset = FraudProtectionRule[] | string;

const filterActions = {
	review: 'review',
	block: 'block',
} as const;

const getFilterActionItems = () => [
	{
		label: __( 'Authorize and hold for review', 'woocommerce-payments' ),
		value: filterActions.review,
	},
	{
		label: __( 'Block Payment', 'woocommerce-payments' ),
		value: filterActions.block,
	},
];

const getRuleset = ( item: Settings ) =>
	item.advanced_fraud_protection_settings as Ruleset;

const getCurrencySymbol = (): string => {
	const fallback = '$';
	if ( wcpaySettings?.isMultiCurrencyEnabled !== '1' ) {
		return fallback;
	}
	const currency = getCurrency( wcpaySettings.storeCurrency ) as {
		getCurrencyConfig?: () => { symbol?: string };
	} | null;
	return currency?.getCurrencyConfig?.()?.symbol || fallback;
};

/**
 * Reads the rules being edited, which can include a threshold rule without limits yet.
 * The existing reader expects every rule to have a check, as only valid rules are saved.
 */
export const readEditedRuleset = ( ruleset: Ruleset ): ProtectionSettingsUI => {
	if ( ! Array.isArray( ruleset ) ) {
		return readRuleset( ruleset );
	}
	const settings = readRuleset(
		ruleset.filter( ( rule ) => rule.check !== null )
	);
	ruleset
		.filter( ( rule ) => rule.check === null )
		.forEach( ( rule ) => {
			settings[ rule.key ] = {
				...settings[ rule.key ],
				enabled: true,
				block:
					! wcpaySettings.featureFlags.isFRTReviewFeatureActive ||
					rule.outcome === Outcomes.BLOCK,
			};
		} );
	return settings;
};

/** Turns the edited rules into settings edits, setting the protection level the way the existing page saves it. */
export const getRulesEdits = ( settings: ProtectionSettingsUI ): Settings => {
	const ruleset = writeRuleset( settings );

	// The AVS rule's default is read from the account until the account cache is updated, as on the existing page.
	if ( wcpaySettings?.accountStatus?.fraudProtection ) {
		wcpaySettings.accountStatus.fraudProtection.declineOnAVSFailure =
			ruleset.some(
				( rule ) => rule.key === Rules.RULE_AVS_VERIFICATION
			);
	}

	return {
		advanced_fraud_protection_settings: ruleset,
		current_protection_level:
			ruleset.length > 0
				? ProtectionLevel.ADVANCED
				: ProtectionLevel.BASIC,
	};
};

/** The first validation error of the edited rules, using the existing page's validators. */
export const getRulesError = ( item: Settings ): string | null => {
	if ( getRuleset( item ) === 'error' ) {
		return __(
			'There was an error retrieving your fraud protection settings.',
			'woocommerce-payments'
		);
	}
	const settings = readEditedRuleset( getRuleset( item ) );
	let error: string | null = null;
	const setError = ( message: React.SetStateAction< string | null > ) => {
		error = typeof message === 'function' ? message( error ) : message;
	};
	if (
		! PurchasePriceThresholdValidation(
			settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ],
			setError
		)
	) {
		return error;
	}
	OrderItemsThresholdValidation(
		settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ],
		setError
	);
	return error;
};

const RuleCard = ( {
	id,
	title,
	howItProtects,
	children,
}: {
	id: string;
	title: string;
	howItProtects: string;
	children: React.ReactNode;
} ) => (
	<Card.Root id={ id }>
		<Card.Header>
			<Card.Title
				render={ ( props ) => <h2 { ...props }>{ props.children }</h2> }
			>
				{ title }
			</Card.Title>
		</Card.Header>
		<Card.Content render={ <Stack direction="column" gap="lg" /> }>
			<Stack direction="column" gap="xs">
				<Text
					variant="heading-md"
					render={ ( props ) => (
						<h3 { ...props }>{ props.children }</h3>
					) }
				>
					{ __(
						'How does this filter protect me?',
						'woocommerce-payments'
					) }
				</Text>
				<Text
					variant="body-md"
					render={ <p /> }
					className="wcpay-settings-screen__card-description"
				>
					{ howItProtects }
				</Text>
			</Stack>
			{ children }
		</Card.Content>
	</Card.Root>
);

const RuleToggle = ( {
	setting,
	label,
	description,
	details,
	onUpdate,
	children,
}: {
	setting: FraudPreventionSetting;
	label: string;
	description?: string;
	details?: React.ReactNode;
	onUpdate: ( patch: Partial< FraudPreventionSetting > ) => void;
	children?: React.ReactNode;
} ) => {
	const isReviewActive = Boolean(
		wcpaySettings?.featureFlags?.isFRTReviewFeatureActive
	);
	const enabled = Boolean( setting?.enabled );
	const filterAction =
		! isReviewActive || setting?.block
			? filterActions.block
			: filterActions.review;

	return (
		<>
			<CheckboxControl
				label={ label }
				description={ description }
				details={ details }
				checked={ enabled }
				onCheckedChange={ ( checked ) =>
					onUpdate( { enabled: checked } )
				}
			/>
			{ enabled && children }
			{ enabled && isReviewActive && (
				<RadioGroupControl
					label={ __( 'Filter action', 'woocommerce-payments' ) }
					value={ filterAction }
					onValueChange={ ( value ) =>
						onUpdate( { block: value === filterActions.block } )
					}
					items={ getFilterActionItems() }
				/>
			) }
		</>
	);
};

const formatNumericInput = ( value: number | string | null | undefined ) => {
	if ( value === null || value === undefined || value === '' ) {
		return '';
	}
	const parsed = Number( value );
	return Number.isNaN( parsed ) ? '' : String( parsed );
};

const PriceInput = ( {
	id,
	label,
	prefix,
	value,
	onChange,
}: {
	id: string;
	label: string;
	prefix: string;
	value: number | string | null | undefined;
	onChange: ( next: number | null ) => void;
} ) => {
	const externalValue = formatNumericInput( value );
	const [ draft, setDraft ] = useState( externalValue );
	const [ syncedValue, setSyncedValue ] = useState( externalValue );

	if ( syncedValue !== externalValue ) {
		setSyncedValue( externalValue );
		// Keep an in-progress decimal like "10." intact while its numeric value matches.
		if ( parseFloat( draft ) !== parseFloat( externalValue ) ) {
			setDraft( externalValue );
		}
	}

	return (
		<InputControl
			id={ id }
			label={ label }
			description={ __(
				'Leave blank for no limit',
				'woocommerce-payments'
			) }
			placeholder="0.00"
			inputMode="decimal"
			prefix={
				<InputLayout.Slot>
					<Text className="wcpay-settings-screen__item-muted">
						{ prefix }
					</Text>
				</InputLayout.Slot>
			}
			value={ draft }
			onValueChange={ ( next ) => {
				if ( ! /^(\d+\.?\d*)?$/m.test( next ) ) {
					return;
				}
				setDraft( next );
				const parsed = next ? parseFloat( next ) : null;
				setSyncedValue( formatNumericInput( parsed ) );
				onChange( parsed );
			} }
		/>
	);
};

const ThresholdLimitsGroup = ( {
	children,
}: {
	children: React.ReactNode;
} ) => {
	const headingId = useId();
	return (
		<Stack
			direction="column"
			gap="sm"
			role="group"
			aria-labelledby={ headingId }
		>
			<Text
				id={ headingId }
				variant="heading-md"
				render={ ( props ) => <h3 { ...props }>{ props.children }</h3> }
			>
				{ __( 'Limits', 'woocommerce-payments' ) }
			</Text>
			<div className="wcpay-settings-screen__fraud-rule-limits">
				{ children }
			</div>
		</Stack>
	);
};

const PurchasePriceThresholdForm = ( {
	setting,
	onUpdate,
}: {
	setting: FraudPreventionPurchasePriceThresholdSetting;
	onUpdate: (
		patch: Partial< FraudPreventionPurchasePriceThresholdSetting >
	) => void;
} ) => {
	const minAmount = parseFloat( setting.min_amount + '' );
	const maxAmount = parseFloat( setting.max_amount + '' );
	const areInputsEmpty =
		! getFloatValue( minAmount + '' ) && ! getFloatValue( maxAmount + '' );
	const isMinGreaterThanMax =
		Boolean( minAmount ) &&
		Boolean( maxAmount ) &&
		getFloatValue( minAmount + '' ) > getFloatValue( maxAmount + '' );
	const currencySymbol = getCurrencySymbol();

	return (
		<Stack direction="column" gap="md">
			<ThresholdLimitsGroup>
				<PriceInput
					id="fraud-protection-purchase-price-minimum"
					label={ __(
						'Minimum purchase price',
						'woocommerce-payments'
					) }
					prefix={ currencySymbol }
					value={ setting.min_amount }
					onChange={ ( min ) => onUpdate( { min_amount: min } ) }
				/>
				<PriceInput
					id="fraud-protection-purchase-price-maximum"
					label={ __(
						'Maximum purchase price',
						'woocommerce-payments'
					) }
					prefix={ currencySymbol }
					value={ setting.max_amount }
					onChange={ ( max ) => onUpdate( { max_amount: max } ) }
				/>
			</ThresholdLimitsGroup>
			{ areInputsEmpty && (
				<Notice.Root intent="info">
					<Notice.Description>
						{ __(
							'A price range must be set for this filter to take effect.',
							'woocommerce-payments'
						) }
					</Notice.Description>
				</Notice.Root>
			) }
			{ isMinGreaterThanMax && (
				<Notice.Root intent="error">
					<Notice.Description>
						{ __(
							'Maximum purchase price must be greater than the minimum purchase price.',
							'woocommerce-payments'
						) }
					</Notice.Description>
				</Notice.Root>
			) }
		</Stack>
	);
};

const OrderItemsThresholdForm = ( {
	setting,
	onUpdate,
}: {
	setting: FraudPreventionOrderItemsThresholdSetting;
	onUpdate: (
		patch: Partial< FraudPreventionOrderItemsThresholdSetting >
	) => void;
} ) => {
	const minItems = parseInt( setting?.min_items + '', 10 );
	const maxItems = parseInt( setting?.max_items + '', 10 );
	const minItemsCount = Number.isNaN( minItems ) ? '' : String( minItems );
	const maxItemsCount = Number.isNaN( maxItems ) ? '' : String( maxItems );
	const isItemRangeEmpty =
		! parseInt( minItemsCount, 10 ) && ! parseInt( maxItemsCount, 10 );
	const isMinGreaterThanMax =
		parseInt( minItemsCount, 10 ) > parseInt( maxItemsCount, 10 );

	const preventNonIntegerKeys = (
		event: React.KeyboardEvent< HTMLInputElement >
	) => {
		if ( /^[+-.,e]$/m.test( event.key ) ) {
			event.preventDefault();
		}
	};

	return (
		<Stack direction="column" gap="md">
			<ThresholdLimitsGroup>
				<InputControl
					id="fraud-protection-order-items-minimum"
					label={ __(
						'Minimum items per order',
						'woocommerce-payments'
					) }
					description={ __(
						'Leave blank for no limit',
						'woocommerce-payments'
					) }
					placeholder="0"
					type="number"
					min={ 1 }
					step={ 1 }
					value={ minItemsCount }
					onKeyDown={ preventNonIntegerKeys }
					onValueChange={ ( val ) =>
						onUpdate( {
							min_items: val ? parseInt( val, 10 ) : '',
						} )
					}
				/>
				<InputControl
					id="fraud-protection-order-items-maximum"
					label={ __(
						'Maximum items per order',
						'woocommerce-payments'
					) }
					description={ __(
						'Leave blank for no limit',
						'woocommerce-payments'
					) }
					placeholder="0"
					type="number"
					min={ 1 }
					step={ 1 }
					value={ maxItemsCount }
					onKeyDown={ preventNonIntegerKeys }
					onValueChange={ ( val ) =>
						onUpdate( {
							max_items: val ? parseInt( val, 10 ) : '',
						} )
					}
				/>
			</ThresholdLimitsGroup>
			{ isItemRangeEmpty && (
				<Notice.Root intent="info">
					<Notice.Description>
						{ __(
							'An item range must be set for this filter to take effect.',
							'woocommerce-payments'
						) }
					</Notice.Description>
				</Notice.Root>
			) }
			{ isMinGreaterThanMax && (
				<Notice.Root intent="error">
					<Notice.Description>
						{ __(
							'Maximum item count must be greater than the minimum item count.',
							'woocommerce-payments'
						) }
					</Notice.Description>
				</Notice.Root>
			) }
		</Stack>
	);
};

const getAllowedCountriesNoticePrefix = (
	filterType: string,
	blocking: boolean
): string | null => {
	if ( filterType === 'all_except' ) {
		return blocking
			? __(
					'Orders from the following countries will be blocked by the filter: ',
					'woocommerce-payments'
				)
			: __(
					'Orders from the following countries will be screened by the filter: ',
					'woocommerce-payments'
				);
	}
	if ( filterType === 'specific' ) {
		return blocking
			? __(
					'Orders from outside of the following countries will be blocked by the filter: ',
					'woocommerce-payments'
				)
			: __(
					'Orders from outside of the following countries will be screened by the filter: ',
					'woocommerce-payments'
				);
	}
	return null;
};

const AllowedCountriesNotice = ( { blocking }: { blocking: boolean } ) => {
	const prefix = getAllowedCountriesNoticePrefix(
		getSupportedCountriesType(),
		blocking
	);
	const countryNames = decodeEntities(
		getSettingCountries()
			.map( ( code ) => wcSettings.countries?.[ code ] ?? '' )
			.filter( Boolean )
			.join( ', ' )
	);

	if ( ! prefix ) {
		return null;
	}

	return (
		<Notice.Root
			intent="info"
			spokenMessage={ `${ prefix }${ countryNames }` }
		>
			<Notice.Description>
				{ prefix }
				<strong>{ countryNames }</strong>
			</Notice.Description>
		</Notice.Root>
	);
};

/** The seven advanced fraud protection rule cards, editing the ruleset in the settings entity. */
export const FraudRules = ( { data, onChange }: EditProps ) => {
	const ruleset = getRuleset( data );
	const [ settings, setSettings ] = useState( () =>
		readEditedRuleset( ruleset )
	);

	// Keeps the edits as typed, and starts again from the ruleset when it changes elsewhere, such as on discard.
	const [ syncedRuleset, setSyncedRuleset ] = useState( ruleset );
	const [ emittedRuleset, setEmittedRuleset ] = useState< Ruleset | null >(
		null
	);
	if ( syncedRuleset !== ruleset ) {
		setSyncedRuleset( ruleset );
		if ( emittedRuleset !== ruleset ) {
			setSettings( readEditedRuleset( ruleset ) );
		}
	}

	if ( ruleset === 'error' ) {
		return (
			<Notice.Root intent="error">
				<Notice.Description>
					{ __(
						'There was an error retrieving your fraud protection settings.' +
							' Please refresh the page to try again.',
						'woocommerce-payments'
					) }
				</Notice.Description>
			</Notice.Root>
		);
	}

	const updateRule = (
		ruleKey: string,
		patch: Partial< FraudPreventionSetting >
	) => {
		const next: ProtectionSettingsUI = {
			...settings,
			[ ruleKey ]: {
				...settings[ ruleKey ],
				...patch,
			},
		};
		const edits = getRulesEdits( next );
		setEmittedRuleset(
			edits.advanced_fraud_protection_settings as Ruleset
		);
		setSettings( next );
		onChange( edits );
	};

	const generalSettingsUrl = getAdminUrl( {
		page: 'wc-settings',
		tab: 'general',
	} );
	const supportsAllCountries = getSupportedCountriesType() === 'all';
	const isSellingToAvsLocations = isSellingToAvsSupportedLocations();
	const declineOnCVCFailure =
		wcpaySettings?.accountStatus?.fraudProtection?.declineOnCVCFailure ??
		true;

	return (
		<Notice.List>
			<Stack direction="column" gap="lg">
				<RuleCard
					id="avs-mismatch-card"
					title={ __( 'AVS Mismatch', 'woocommerce-payments' ) }
					howItProtects={ __(
						'Buyers who can provide correct post code on file with the issuing bank ' +
							'are more likely to be the actual account holder.',
						'woocommerce-payments'
					) }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_AVS_VERIFICATION ] }
						label={ __(
							'Enable AVS Mismatch filter',
							'woocommerce-payments'
						) }
						description={ __(
							'This filter compares the post code submitted by the customer against the post code on ' +
								'file with the card issuer. The payment will be blocked if the two post codes do not match. ' +
								'AVS checks are not supported by every country or card issuer, so this filter will not block ' +
								'all payments with a mismatched post code.',
							'woocommerce-payments'
						) }
						onUpdate={ ( patch ) =>
							updateRule( Rules.RULE_AVS_VERIFICATION, patch )
						}
					/>
					{ ! isSellingToAvsLocations && (
						<Notice.Root intent="info">
							<Notice.Description>
								{ interpolateComponents( {
									mixedString: __(
										'AVS checks are commonly supported only for cards issued in the United States, Canada, ' +
											'and the United Kingdom. None of your {{sellingLocationsLink}}selling locations{{/sellingLocationsLink}} ' +
											'support AVS, so this filter is unlikely to block any payments.',
										'woocommerce-payments'
									),
									components: {
										sellingLocationsLink: (
											<Link href={ generalSettingsUrl } />
										),
									},
								} ) }
							</Notice.Description>
						</Notice.Root>
					) }
				</RuleCard>

				<RuleCard
					id="international-ip-address-card"
					title={ __(
						'International IP Address',
						'woocommerce-payments'
					) }
					howItProtects={ __(
						'You should be especially wary when a customer has an international IP address but uses domestic billing and ' +
							'shipping information. Fraudsters often pretend to live in one location, but live and shop from another.',
						'woocommerce-payments'
					) }
				>
					{ supportsAllCountries ? (
						<Notice.Root intent="info">
							<Notice.Description>
								{ __(
									"This filter is disabled because you're currently selling to all countries.",
									'woocommerce-payments'
								) }
							</Notice.Description>
						</Notice.Root>
					) : (
						<>
							<RuleToggle
								setting={
									settings[
										Rules.RULE_INTERNATIONAL_IP_ADDRESS
									]
								}
								label={ __(
									'Enable International IP Address filter',
									'woocommerce-payments'
								) }
								details={ interpolateComponents( {
									mixedString: __(
										'This filter screens for {{ipAddressLink}}IP addresses{{/ipAddressLink}} outside of your ' +
											'{{supportedCountriesLink}}supported countries{{/supportedCountriesLink}}. When enabled the payment will be blocked.',
										'woocommerce-payments'
									),
									components: {
										ipAddressLink: (
											<Link
												href="https://simple.wikipedia.org/wiki/IP_address"
												openInNewTab
											/>
										),
										supportedCountriesLink: (
											<Link href={ generalSettingsUrl } />
										),
									},
								} ) }
								onUpdate={ ( patch ) =>
									updateRule(
										Rules.RULE_INTERNATIONAL_IP_ADDRESS,
										patch
									)
								}
							/>
							<AllowedCountriesNotice
								blocking={ Boolean(
									settings[
										Rules.RULE_INTERNATIONAL_IP_ADDRESS
									]?.block
								) }
							/>
						</>
					) }
				</RuleCard>

				<RuleCard
					id="ip-address-mismatch"
					title={ __(
						'IP Address Mismatch',
						'woocommerce-payments'
					) }
					howItProtects={ __(
						'Fraudulent transactions often use fake addresses to place orders. If the IP address seems to be in ' +
							'one country, but the billing address is in another, that could signal potential fraud.',
						'woocommerce-payments'
					) }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_IP_ADDRESS_MISMATCH ] }
						label={ __(
							'Enable IP Address Mismatch filter',
							'woocommerce-payments'
						) }
						details={ interpolateComponents( {
							mixedString: __(
								"This filter screens for customer's {{ipAddressLink}}IP address{{/ipAddressLink}} to see if it is in a different " +
									'country than indicated in their billing address. When enabled the payment will be blocked.',
								'woocommerce-payments'
							),
							components: {
								ipAddressLink: (
									<Link
										href="https://simple.wikipedia.org/wiki/IP_address"
										openInNewTab
									/>
								),
							},
						} ) }
						onUpdate={ ( patch ) =>
							updateRule( Rules.RULE_IP_ADDRESS_MISMATCH, patch )
						}
					/>
				</RuleCard>

				<RuleCard
					id="address-mismatch-card"
					title={ __( 'Address Mismatch', 'woocommerce-payments' ) }
					howItProtects={ __(
						'There are legitimate reasons for a billing/shipping mismatch with a customer purchase, ' +
							'but a mismatch could also indicate that someone is using a stolen identity to complete a purchase.',
						'woocommerce-payments'
					) }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_ADDRESS_MISMATCH ] }
						label={ __(
							'Enable Address Mismatch filter',
							'woocommerce-payments'
						) }
						description={ __(
							'This filter screens for differences between the shipping information and the ' +
								'billing information (country). When enabled the payment will be blocked.',
							'woocommerce-payments'
						) }
						onUpdate={ ( patch ) =>
							updateRule( Rules.RULE_ADDRESS_MISMATCH, patch )
						}
					/>
				</RuleCard>

				<RuleCard
					id="purchase-price-threshold-card"
					title={ __(
						'Purchase Price Threshold',
						'woocommerce-payments'
					) }
					howItProtects={ __(
						'An unusually high purchase amount, compared to the average for your business, ' +
							'can indicate potential fraudulent activity.',
						'woocommerce-payments'
					) }
				>
					<RuleToggle
						setting={
							settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ]
						}
						label={ __(
							'Enable Purchase Price Threshold filter',
							'woocommerce-payments'
						) }
						description={ __(
							'This filter compares the purchase price of an order to the minimum and maximum purchase amounts that you specify. ' +
								'When enabled the payment will be blocked.',
							'woocommerce-payments'
						) }
						onUpdate={ ( patch ) =>
							updateRule(
								Rules.RULE_PURCHASE_PRICE_THRESHOLD,
								patch
							)
						}
					>
						<PurchasePriceThresholdForm
							setting={
								settings[
									Rules.RULE_PURCHASE_PRICE_THRESHOLD
								] as FraudPreventionPurchasePriceThresholdSetting
							}
							onUpdate={ ( patch ) =>
								updateRule(
									Rules.RULE_PURCHASE_PRICE_THRESHOLD,
									patch
								)
							}
						/>
					</RuleToggle>
				</RuleCard>

				<RuleCard
					id="order-items-threshold-card"
					title={ __(
						'Order Items Threshold',
						'woocommerce-payments'
					) }
					howItProtects={ __(
						'An unusually high item count, compared to the average for your business, can indicate potential fraudulent activity.',
						'woocommerce-payments'
					) }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ] }
						label={ __(
							'Enable Order Items Threshold filter',
							'woocommerce-payments'
						) }
						description={ __(
							'This filter compares the amount of items in an order to the minimum and maximum counts that you specify. ' +
								'When enabled the payment will be blocked.',
							'woocommerce-payments'
						) }
						onUpdate={ ( patch ) =>
							updateRule(
								Rules.RULE_ORDER_ITEMS_THRESHOLD,
								patch
							)
						}
					>
						<OrderItemsThresholdForm
							setting={
								settings[
									Rules.RULE_ORDER_ITEMS_THRESHOLD
								] as FraudPreventionOrderItemsThresholdSetting
							}
							onUpdate={ ( patch ) =>
								updateRule(
									Rules.RULE_ORDER_ITEMS_THRESHOLD,
									patch
								)
							}
						/>
					</RuleToggle>
				</RuleCard>

				<RuleCard
					id="cvc-verification-card"
					title={ __( 'CVC Verification', 'woocommerce-payments' ) }
					howItProtects={ __(
						'Because the card security code appears only on the card and not on receipts or statements, the card security code ' +
							'provides some assurance that the physical card is in the possession of the buyer.',
						'woocommerce-payments'
					) }
				>
					<Notice.Root intent="info">
						<Notice.Description>
							{ declineOnCVCFailure
								? interpolateComponents( {
										mixedString: __(
											'For security, this filter is enabled and cannot be modified. Payments failing CVC verification ' +
												'will be blocked. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
											'woocommerce-payments'
										),
										components: {
											learnMoreLink: (
												<Link
													// eslint-disable-next-line max-len
													href="https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/#advanced-configuration"
													openInNewTab
												/>
											),
										},
									} )
								: __(
										'This filter is disabled, and cannot be modified.',
										'woocommerce-payments'
									) }
						</Notice.Description>
					</Notice.Root>
				</RuleCard>
			</Stack>
		</Notice.List>
	);
};
