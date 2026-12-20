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
type RuleCardCopy = { id: string; title: string; howItProtects: string };
type ToggleRuleCopy = RuleCardCopy & {
	toggleLabel: string;
	description: React.ReactNode;
};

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

const RuleNotice = ( {
	intent = 'info',
	spokenMessage,
	children,
}: {
	intent?: 'info' | 'error';
	spokenMessage?: string;
	children: React.ReactNode;
} ) => (
	<Notice.Root intent={ intent } spokenMessage={ spokenMessage }>
		<Notice.Description>{ children }</Notice.Description>
	</Notice.Root>
);

const RuleCard = ( {
	copy,
	children,
}: {
	copy: RuleCardCopy;
	children: React.ReactNode;
} ) => (
	<Card.Root id={ copy.id }>
		<Card.Header>
			<Card.Title
				render={ ( props ) => <h2 { ...props }>{ props.children }</h2> }
			>
				{ copy.title }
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
					{ copy.howItProtects }
				</Text>
			</Stack>
			{ children }
		</Card.Content>
	</Card.Root>
);

const ToggleableRuleCard = ( {
	copy,
	setting,
	onUpdate,
	children,
	footer,
}: {
	copy: ToggleRuleCopy;
	setting: FraudPreventionSetting;
	onUpdate: ( patch: Partial< FraudPreventionSetting > ) => void;
	children?: React.ReactNode;
	footer?: React.ReactNode;
} ) => {
	const isReviewActive = Boolean(
		wcpaySettings?.featureFlags?.isFRTReviewFeatureActive
	);
	const enabled = Boolean( setting?.enabled );
	const hasPlainDescription = typeof copy.description === 'string';

	return (
		<RuleCard copy={ copy }>
			<CheckboxControl
				label={ copy.toggleLabel }
				description={
					hasPlainDescription
						? ( copy.description as string )
						: undefined
				}
				details={ hasPlainDescription ? undefined : copy.description }
				checked={ enabled }
				onCheckedChange={ ( checked ) =>
					onUpdate( { enabled: checked } )
				}
			/>
			{ enabled && children }
			{ enabled && isReviewActive && (
				<RadioGroupControl
					label={ __( 'Filter action', 'woocommerce-payments' ) }
					value={ getFilterAction( setting, isReviewActive ) }
					onValueChange={ ( value ) =>
						onUpdate( { block: value === filterActions.BLOCK } )
					}
					items={ getFilterActionOptions() }
				/>
			) }
			{ footer }
		</RuleCard>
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

const ThresholdSection = ( {
	label,
	isEmpty,
	emptyNotice,
	isMinGreaterThanMax,
	minGreaterThanMaxNotice,
	children,
}: {
	label: string;
	isEmpty: boolean;
	emptyNotice: string;
	isMinGreaterThanMax: boolean;
	minGreaterThanMaxNotice: string;
	children: React.ReactNode;
} ) => {
	const headingId = useId();
	return (
		<Stack direction="column" gap="md">
			<Stack
				direction="column"
				gap="sm"
				role="group"
				aria-labelledby={ headingId }
			>
				<Text
					id={ headingId }
					variant="heading-md"
					render={ ( props ) => (
						<h3 { ...props }>{ props.children }</h3>
					) }
				>
					{ label }
				</Text>
				<div className="wcpay-settings-screen__fraud-rule-limits">
					{ children }
				</div>
			</Stack>
			{ isEmpty && <RuleNotice>{ emptyNotice }</RuleNotice> }
			{ isMinGreaterThanMax && (
				<RuleNotice intent="error">
					{ minGreaterThanMaxNotice }
				</RuleNotice>
			) }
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
		<ThresholdSection
			label={ copy.limitsLabel }
			isEmpty={ areInputsEmpty }
			emptyNotice={ copy.emptyRangeNotice }
			isMinGreaterThanMax={ isMinGreaterThanMax }
			minGreaterThanMaxNotice={ copy.minGreaterThanMaxNotice }
		>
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
		</ThresholdSection>
	);
};

const preventNonIntegerKeys = (
	event: React.KeyboardEvent< HTMLInputElement >
) => {
	if ( /^[+-.,e]$/m.test( event.key ) ) {
		event.preventDefault();
	}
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

	return (
		<ThresholdSection
			label={ copy.limitsLabel }
			isEmpty={ isItemRangeEmpty }
			emptyNotice={ copy.emptyRangeNotice }
			isMinGreaterThanMax={ isMinGreaterThanMax }
			minGreaterThanMaxNotice={ copy.minGreaterThanMaxNotice }
		>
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
		</ThresholdSection>
	);
};

const AllowedCountriesNotice = ( { blocking }: { blocking: boolean } ) => {
	const { prefix, countryNames } = getAllowedCountriesNoticeData( blocking );
	if ( ! prefix ) {
		return null;
	}

	return (
		<RuleNotice spokenMessage={ `${ prefix }${ countryNames }` }>
			{ prefix }
			<strong>{ countryNames }</strong>
		</RuleNotice>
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
			<RuleNotice intent="error">
				{ __(
					'There was an error retrieving your fraud protection settings.' +
						' Please refresh the page to try again.',
					'woocommerce-payments'
				) }
			</RuleNotice>
		);
	}

	const updateRule =
		( ruleKey: string ) => ( patch: Partial< FraudPreventionSetting > ) => {
			const next: ProtectionSettingsUI = {
				...settings,
				[ ruleKey ]: { ...settings[ ruleKey ], ...patch },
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
	const cvcCopy = getCvcVerificationCopy(
		declineOnCVCFailure,
		renderWpdsLink
	);

	return (
		<Notice.List>
			<Stack direction="column" gap="lg">
				<ToggleableRuleCard
					copy={ avsCopy }
					setting={ settings[ Rules.RULE_AVS_VERIFICATION ] }
					onUpdate={ updateRule( Rules.RULE_AVS_VERIFICATION ) }
					footer={
						! isSellingToAvsLocations && (
							<RuleNotice>
								{ avsCopy.unsupportedLocationsNotice }
							</RuleNotice>
						)
					}
				/>

				{ supportsAllCountries ? (
					<RuleCard copy={ internationalIpCopy }>
						<RuleNotice>
							{ internationalIpCopy.disabledAllCountriesNotice }
						</RuleNotice>
					</RuleCard>
				) : (
					<ToggleableRuleCard
						copy={ internationalIpCopy }
						setting={
							settings[ Rules.RULE_INTERNATIONAL_IP_ADDRESS ]
						}
						onUpdate={ updateRule(
							Rules.RULE_INTERNATIONAL_IP_ADDRESS
						) }
						footer={
							<AllowedCountriesNotice
								blocking={ Boolean(
									settings[
										Rules.RULE_INTERNATIONAL_IP_ADDRESS
									]?.block
								) }
							/>
						}
					/>
				) }

				<ToggleableRuleCard
					copy={ getIpAddressMismatchCopy( renderWpdsLink ) }
					setting={ settings[ Rules.RULE_IP_ADDRESS_MISMATCH ] }
					onUpdate={ updateRule( Rules.RULE_IP_ADDRESS_MISMATCH ) }
				/>

				<ToggleableRuleCard
					copy={ getAddressMismatchCopy() }
					setting={ settings[ Rules.RULE_ADDRESS_MISMATCH ] }
					onUpdate={ updateRule( Rules.RULE_ADDRESS_MISMATCH ) }
				/>

				<ToggleableRuleCard
					copy={ getPurchasePriceThresholdCopy() }
					setting={ settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ] }
					onUpdate={ updateRule(
						Rules.RULE_PURCHASE_PRICE_THRESHOLD
					) }
				>
					<PurchasePriceThresholdForm
						setting={
							settings[
								Rules.RULE_PURCHASE_PRICE_THRESHOLD
							] as FraudPreventionPurchasePriceThresholdSetting
						}
						onUpdate={ updateRule(
							Rules.RULE_PURCHASE_PRICE_THRESHOLD
						) }
					/>
				</ToggleableRuleCard>

				<ToggleableRuleCard
					copy={ getOrderItemsThresholdCopy() }
					setting={ settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ] }
					onUpdate={ updateRule( Rules.RULE_ORDER_ITEMS_THRESHOLD ) }
				>
					<OrderItemsThresholdForm
						setting={
							settings[
								Rules.RULE_ORDER_ITEMS_THRESHOLD
							] as FraudPreventionOrderItemsThresholdSetting
						}
						onUpdate={ updateRule(
							Rules.RULE_ORDER_ITEMS_THRESHOLD
						) }
					/>
				</ToggleableRuleCard>

				<RuleCard copy={ cvcCopy }>
					<RuleNotice>{ cvcCopy.notice }</RuleNotice>
				</RuleCard>
			</Stack>
		</Notice.List>
	);
};
