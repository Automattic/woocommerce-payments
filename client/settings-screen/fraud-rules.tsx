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
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	Outcomes,
	ProtectionLevel,
	Rules,
} from '../settings/fraud-protection/advanced-settings/constants';
import {
	filterActions,
	getAddressMismatchCopy,
	getAllowedCountriesNoticeData,
	getAvsMismatchCopy,
	getCvcVerificationCopy,
	getFilterAction,
	getFilterActionOptions,
	getFraudRuleCurrencySymbol,
	getInternationalIpAddressCopy,
	getIpAddressMismatchCopy,
	getOrderItemsThresholdCopy,
	getOrderItemsThresholdState,
	getPurchasePriceThresholdCopy,
	getPurchasePriceThresholdState,
	LinkRenderer,
} from '../settings/fraud-protection/advanced-settings/rule-data';
import {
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

const renderWpdsLink: LinkRenderer = ( href, external ) => (
	<Link href={ href } openInNewTab={ external } />
);

const getRuleset = ( item: Settings ) =>
	item.advanced_fraud_protection_settings as Ruleset;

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
	const filterAction = getFilterAction( setting, isReviewActive );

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
						onUpdate( { block: value === filterActions.BLOCK } )
					}
					items={ getFilterActionOptions() }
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
	description,
	prefix,
	value,
	onChange,
}: {
	id: string;
	label: string;
	description: string;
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
			description={ description }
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
	label,
	children,
}: {
	label: string;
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
				{ label }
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
	const { areInputsEmpty, isMinGreaterThanMax } =
		getPurchasePriceThresholdState( setting );
	const currencySymbol = getFraudRuleCurrencySymbol();
	const copy = getPurchasePriceThresholdCopy();

	return (
		<Stack direction="column" gap="md">
			<ThresholdLimitsGroup label={ copy.limitsLabel }>
				<PriceInput
					id="fraud-protection-purchase-price-minimum"
					label={ copy.minLabel }
					description={ copy.blankHelp }
					prefix={ currencySymbol }
					value={ setting.min_amount }
					onChange={ ( min ) => onUpdate( { min_amount: min } ) }
				/>
				<PriceInput
					id="fraud-protection-purchase-price-maximum"
					label={ copy.maxLabel }
					description={ copy.blankHelp }
					prefix={ currencySymbol }
					value={ setting.max_amount }
					onChange={ ( max ) => onUpdate( { max_amount: max } ) }
				/>
			</ThresholdLimitsGroup>
			{ areInputsEmpty && (
				<Notice.Root intent="info">
					<Notice.Description>
						{ copy.emptyRangeNotice }
					</Notice.Description>
				</Notice.Root>
			) }
			{ isMinGreaterThanMax && (
				<Notice.Root intent="error">
					<Notice.Description>
						{ copy.minGreaterThanMaxNotice }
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
	const {
		minItemsCount,
		maxItemsCount,
		isItemRangeEmpty,
		isMinGreaterThanMax,
	} = getOrderItemsThresholdState( setting );
	const copy = getOrderItemsThresholdCopy();

	const preventNonIntegerKeys = (
		event: React.KeyboardEvent< HTMLInputElement >
	) => {
		if ( /^[+-.,e]$/m.test( event.key ) ) {
			event.preventDefault();
		}
	};

	return (
		<Stack direction="column" gap="md">
			<ThresholdLimitsGroup label={ copy.limitsLabel }>
				<InputControl
					id="fraud-protection-order-items-minimum"
					label={ copy.minLabel }
					description={ copy.blankHelp }
					placeholder="0"
					type="number"
					min={ 1 }
					step={ 1 }
					value={ String( minItemsCount ) }
					onKeyDown={ preventNonIntegerKeys }
					onValueChange={ ( val ) =>
						onUpdate( {
							min_items: val ? parseInt( val, 10 ) : '',
						} )
					}
				/>
				<InputControl
					id="fraud-protection-order-items-maximum"
					label={ copy.maxLabel }
					description={ copy.blankHelp }
					placeholder="0"
					type="number"
					min={ 1 }
					step={ 1 }
					value={ String( maxItemsCount ) }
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
						{ copy.emptyRangeNotice }
					</Notice.Description>
				</Notice.Root>
			) }
			{ isMinGreaterThanMax && (
				<Notice.Root intent="error">
					<Notice.Description>
						{ copy.minGreaterThanMaxNotice }
					</Notice.Description>
				</Notice.Root>
			) }
		</Stack>
	);
};

const AllowedCountriesNotice = ( { blocking }: { blocking: boolean } ) => {
	const { prefix, countryNames } = getAllowedCountriesNoticeData( blocking );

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

	const supportsAllCountries = getSupportedCountriesType() === 'all';
	const isSellingToAvsLocations = isSellingToAvsSupportedLocations();
	const declineOnCVCFailure =
		wcpaySettings?.accountStatus?.fraudProtection?.declineOnCVCFailure ??
		true;

	const avsCopy = getAvsMismatchCopy( renderWpdsLink );
	const internationalIpCopy = getInternationalIpAddressCopy( renderWpdsLink );
	const ipMismatchCopy = getIpAddressMismatchCopy( renderWpdsLink );
	const addressMismatchCopy = getAddressMismatchCopy();
	const purchasePriceCopy = getPurchasePriceThresholdCopy();
	const orderItemsCopy = getOrderItemsThresholdCopy();
	const cvcCopy = getCvcVerificationCopy(
		declineOnCVCFailure,
		renderWpdsLink
	);

	return (
		<Notice.List>
			<Stack direction="column" gap="lg">
				<RuleCard
					id={ avsCopy.id }
					title={ avsCopy.title }
					howItProtects={ avsCopy.howItProtects }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_AVS_VERIFICATION ] }
						label={ avsCopy.toggleLabel }
						description={ avsCopy.description }
						onUpdate={ ( patch ) =>
							updateRule( Rules.RULE_AVS_VERIFICATION, patch )
						}
					/>
					{ ! isSellingToAvsLocations && (
						<Notice.Root intent="info">
							<Notice.Description>
								{ avsCopy.unsupportedLocationsNotice }
							</Notice.Description>
						</Notice.Root>
					) }
				</RuleCard>

				<RuleCard
					id={ internationalIpCopy.id }
					title={ internationalIpCopy.title }
					howItProtects={ internationalIpCopy.howItProtects }
				>
					{ supportsAllCountries ? (
						<Notice.Root intent="info">
							<Notice.Description>
								{
									internationalIpCopy.disabledAllCountriesNotice
								}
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
								label={ internationalIpCopy.toggleLabel }
								details={ internationalIpCopy.description }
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
					id={ ipMismatchCopy.id }
					title={ ipMismatchCopy.title }
					howItProtects={ ipMismatchCopy.howItProtects }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_IP_ADDRESS_MISMATCH ] }
						label={ ipMismatchCopy.toggleLabel }
						details={ ipMismatchCopy.description }
						onUpdate={ ( patch ) =>
							updateRule( Rules.RULE_IP_ADDRESS_MISMATCH, patch )
						}
					/>
				</RuleCard>

				<RuleCard
					id={ addressMismatchCopy.id }
					title={ addressMismatchCopy.title }
					howItProtects={ addressMismatchCopy.howItProtects }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_ADDRESS_MISMATCH ] }
						label={ addressMismatchCopy.toggleLabel }
						description={ addressMismatchCopy.description }
						onUpdate={ ( patch ) =>
							updateRule( Rules.RULE_ADDRESS_MISMATCH, patch )
						}
					/>
				</RuleCard>

				<RuleCard
					id={ purchasePriceCopy.id }
					title={ purchasePriceCopy.title }
					howItProtects={ purchasePriceCopy.howItProtects }
				>
					<RuleToggle
						setting={
							settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ]
						}
						label={ purchasePriceCopy.toggleLabel }
						description={ purchasePriceCopy.description }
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
					id={ orderItemsCopy.id }
					title={ orderItemsCopy.title }
					howItProtects={ orderItemsCopy.howItProtects }
				>
					<RuleToggle
						setting={ settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ] }
						label={ orderItemsCopy.toggleLabel }
						description={ orderItemsCopy.description }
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
					id={ cvcCopy.id }
					title={ cvcCopy.title }
					howItProtects={ cvcCopy.howItProtects }
				>
					<Notice.Root intent="info">
						<Notice.Description>
							{ cvcCopy.notice }
						</Notice.Description>
					</Notice.Root>
				</RuleCard>
			</Stack>
		</Notice.List>
	);
};
