/**
 * External dependencies
 */
import React, { useId, useState } from 'react';
import { useSelect } from '@wordpress/data';
import {
	Card,
	InputControl,
	InputLayout,
	Link,
	Notice,
	RadioGroupControl,
	Stack,
	SwitchControl,
	Text,
} from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import FormBusyState from 'wcpay/components/form-busy-state';
import { getCurrentEntityName, getEntityTuple } from './settings-registry';
import { Rules } from '../settings/fraud-protection/advanced-settings/constants';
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
	getPurchasePriceThresholdCopy,
	getShopperIpSourceCopy,
	LinkRenderer,
} from '../settings/fraud-protection/advanced-settings/rule-data';
import {
	getOrderItemsThresholdState,
	getPurchasePriceThresholdState,
	getSupportedCountriesType,
	isSellingToAvsSupportedLocations,
} from '../settings/fraud-protection/advanced-settings/utils';
import {
	FraudPreventionOrderItemsThresholdSetting,
	FraudPreventionPurchasePriceThresholdSetting,
	FraudPreventionSetting,
	ProtectionSettingsUI,
} from '../settings/fraud-protection/interfaces';
import {
	afterSaveFraudRules,
	beforeSaveFraudRules,
	getDeclineOnAVSFailure,
	getRulesEdits,
	getRulesError,
	getRuleset,
	invalidDraftRuleKey,
	readEditedRuleset,
	Ruleset,
	serializeNormalizedRuleset,
	serializeRuleset,
	validateProtectionSettingsUI,
} from './fraud-rules-data';
import { EditProps, Settings } from './shared';

export {
	afterSaveFraudRules,
	beforeSaveFraudRules,
	getRulesEdits,
	getRulesError,
	readEditedRuleset,
	validateProtectionSettingsUI,
};

type RuleCardCopy = { id: string; title: string; howItProtects: string };
type ToggleRuleCopy = RuleCardCopy & {
	toggleLabel: string;
	description: React.ReactNode;
};

const renderWpdsLink: LinkRenderer = ( href, external ) => (
	<Link href={ href } openInNewTab={ external } />
);

const useFraudSubPageRecord = (): {
	savedRecord: Settings | undefined;
	isSaving: boolean;
} =>
	useSelect( ( select ) => {
		const core = select( 'core' ) as
			| {
					getEntityRecord?: (
						...args: string[]
					) => Settings | undefined;
					isSavingEntityRecord?: ( ...args: string[] ) => boolean;
			  }
			| undefined;
		const tuple = getEntityTuple( getCurrentEntityName() );
		return {
			savedRecord: core?.getEntityRecord?.( ...tuple ),
			isSaving: Boolean( core?.isSavingEntityRecord?.( ...tuple ) ),
		};
	}, [] );

/** The Shopper IP source section, editing `fraud_prevention_proxy_support` independently of the ruleset. */
export const ShopperIPSource = ( { data, onChange }: EditProps ) => {
	const { isSaving } = useFraudSubPageRecord();
	const proxySupportUI = data.fraud_prevention_proxy_support !== false;
	const proxySupportDisabled =
		data.advanced_fraud_protection_settings === 'error' || isSaving;
	const copy = getShopperIpSourceCopy();

	return (
		<Card.Root id={ copy.id }>
			<Card.Header>
				<Card.Title
					render={ ( props ) => (
						<h2 { ...props }>{ props.children }</h2>
					) }
				>
					{ copy.title }
				</Card.Title>
			</Card.Header>
			<Card.Content render={ <Stack direction="column" gap="lg" /> }>
				<Stack direction="column" gap="sm">
					{ copy.descriptions.map( ( description, index ) => (
						<Text
							key={ index }
							variant="body-md"
							render={ <p /> }
							className="wcpay-settings-screen__card-description"
						>
							{ description }
						</Text>
					) ) }
				</Stack>
				<RadioGroupControl
					label={ copy.title }
					hideLabelFromVision
					disabled={ proxySupportDisabled }
					value={ proxySupportUI ? 'proxy' : 'strict' }
					items={ copy.options }
					onValueChange={ ( value ) => {
						if ( isSaving ) {
							return;
						}
						onChange( {
							fraud_prevention_proxy_support: value === 'proxy',
						} );
					} }
				/>
			</Card.Content>
		</Card.Root>
	);
};

const RuleNotice = ( {
	id,
	intent = 'info',
	spokenMessage,
	children,
}: {
	id?: string;
	intent?: 'info' | 'error';
	spokenMessage?: string;
	children: React.ReactNode;
} ) => (
	<Notice.Root id={ id } intent={ intent } spokenMessage={ spokenMessage }>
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
			<SwitchControl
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
	ariaDescribedBy,
	prefix,
	value,
	isSaving,
	onChange,
}: {
	id: string;
	label: string;
	description: string;
	ariaDescribedBy?: string;
	prefix: string;
	value: number | string | null | undefined;
	isSaving: boolean;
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
			aria-describedby={ ariaDescribedBy }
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
				if ( isSaving || ! /^(\d+\.?\d*)?$/m.test( next ) ) {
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
	children: ( describedBy: string | undefined ) => React.ReactNode;
} ) => {
	const headingId = useId();
	const emptyNoticeId = useId();
	const errorNoticeId = useId();
	const noticeIds = [
		isEmpty ? emptyNoticeId : null,
		isMinGreaterThanMax ? errorNoticeId : null,
	]
		.filter( Boolean )
		.join( ' ' );
	const describedBy = noticeIds || undefined;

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
					{ children( describedBy ) }
				</div>
			</Stack>
			{ isEmpty && (
				<RuleNotice id={ emptyNoticeId }>{ emptyNotice }</RuleNotice>
			) }
			{ isMinGreaterThanMax && (
				<RuleNotice id={ errorNoticeId } intent="error">
					{ minGreaterThanMaxNotice }
				</RuleNotice>
			) }
		</Stack>
	);
};

const PurchasePriceThresholdForm = ( {
	setting,
	isSaving,
	onUpdate,
}: {
	setting: FraudPreventionPurchasePriceThresholdSetting;
	isSaving: boolean;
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
			{ ( describedBy ) => (
				<>
					<PriceInput
						id="fraud-protection-purchase-price-minimum"
						label={ copy.minLabel }
						description={ copy.blankHelp }
						ariaDescribedBy={ describedBy }
						prefix={ currencySymbol }
						value={ setting.min_amount }
						isSaving={ isSaving }
						onChange={ ( min ) => onUpdate( { min_amount: min } ) }
					/>
					<PriceInput
						id="fraud-protection-purchase-price-maximum"
						label={ copy.maxLabel }
						description={ copy.blankHelp }
						ariaDescribedBy={ describedBy }
						prefix={ currencySymbol }
						value={ setting.max_amount }
						isSaving={ isSaving }
						onChange={ ( max ) => onUpdate( { max_amount: max } ) }
					/>
				</>
			) }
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
			{ ( describedBy ) => (
				<>
					<InputControl
						id="fraud-protection-order-items-minimum"
						label={ copy.minLabel }
						description={ copy.blankHelp }
						aria-describedby={ describedBy }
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
						aria-describedby={ describedBy }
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
				</>
			) }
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
	const { savedRecord, isSaving } = useFraudSubPageRecord();
	const ruleset = getRuleset( data );
	const declineOnAVSFailure = getDeclineOnAVSFailure( savedRecord, data );
	const [ fallbackBaseline ] = useState( () => ( {
		ruleset,
		level: data.current_protection_level,
	} ) );
	const baselineRuleset =
		( savedRecord?.advanced_fraud_protection_settings as
			Ruleset | undefined ) ?? fallbackBaseline.ruleset;
	const baselineLevel =
		savedRecord?.current_protection_level ?? fallbackBaseline.level;
	const baselineSerialized = serializeNormalizedRuleset(
		baselineRuleset,
		false
	);

	const [ settings, setSettings ] = useState( () =>
		readEditedRuleset( ruleset, declineOnAVSFailure )
	);

	// Keeps the edits as typed while our own `onChange` propagates, and resets only when the
	// incoming `ruleset` prop or saved AVS flag changes externally (such as on Discard or Save).
	const [ prevPropRuleset, setPrevPropRuleset ] = useState( ruleset );
	const [ prevDeclineOnAvs, setPrevDeclineOnAvs ] =
		useState( declineOnAVSFailure );
	const [ emittedRuleset, setEmittedRuleset ] = useState( ruleset );
	const hasExternalRulesetChange =
		ruleset !== prevPropRuleset && ruleset !== emittedRuleset;
	const hasExternalAvsChange =
		declineOnAVSFailure !== prevDeclineOnAvs && ruleset === baselineRuleset;
	if ( ruleset !== prevPropRuleset ) {
		setPrevPropRuleset( ruleset );
	}
	if ( declineOnAVSFailure !== prevDeclineOnAvs ) {
		setPrevDeclineOnAvs( declineOnAVSFailure );
	}
	if ( hasExternalRulesetChange || hasExternalAvsChange ) {
		setEmittedRuleset( ruleset );
		setSettings( readEditedRuleset( ruleset, declineOnAVSFailure ) );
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

	const isAccountLevelAvsOnly =
		declineOnAVSFailure &&
		Array.isArray( baselineRuleset ) &&
		! baselineRuleset.some(
			( rule ) => rule.key === Rules.RULE_AVS_VERIFICATION
		);

	const updateRule =
		( ruleKey: string ) => ( patch: Partial< FraudPreventionSetting > ) => {
			if ( isSaving ) {
				return;
			}
			const next: ProtectionSettingsUI = {
				...settings,
				[ ruleKey ]: { ...settings[ ruleKey ], ...patch },
			};
			const draftError = validateProtectionSettingsUI( next );
			let edits = getRulesEdits( next );
			const nextRuleset =
				edits.advanced_fraud_protection_settings as Ruleset;

			// Preserve the saved ruleset reference and protection level when a valid edit returns
			// to the saved rules (e.g. toggling a rule on then off on an empty Advanced or preset store).
			if (
				draftError === null &&
				Array.isArray( baselineRuleset ) &&
				serializeRuleset( nextRuleset ) === baselineSerialized
			) {
				edits = {
					advanced_fraud_protection_settings: baselineRuleset,
					current_protection_level: baselineLevel,
				};
			} else if ( draftError !== null && Array.isArray( nextRuleset ) ) {
				// Embed the pre-conversion error and UI draft in the un-saveable draft so `useFormValidity`'s
				// cloning still sees the invalid state and remounts restore the invalid input values.
				edits = {
					...edits,
					advanced_fraud_protection_settings: [
						...nextRuleset,
						{
							key: invalidDraftRuleKey,
							outcome: draftError,
							check: null,
							uiSettings: next,
						},
					],
				};
			}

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
			<FormBusyState isBusy={ isSaving }>
				<Stack direction="column" gap="lg">
					{ isAccountLevelAvsOnly && (
						<RuleNotice>
							{ __(
								'AVS Mismatch protection is currently enabled at the account level. Save an Advanced protection rule change to manage it here.',
								'woocommerce-payments'
							) }
						</RuleNotice>
					) }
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
								{
									internationalIpCopy.disabledAllCountriesNotice
								}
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
						onUpdate={ updateRule(
							Rules.RULE_IP_ADDRESS_MISMATCH
						) }
					/>

					<ToggleableRuleCard
						copy={ getAddressMismatchCopy() }
						setting={ settings[ Rules.RULE_ADDRESS_MISMATCH ] }
						onUpdate={ updateRule( Rules.RULE_ADDRESS_MISMATCH ) }
					/>

					<ToggleableRuleCard
						copy={ getPurchasePriceThresholdCopy() }
						setting={
							settings[ Rules.RULE_PURCHASE_PRICE_THRESHOLD ]
						}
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
							isSaving={ isSaving }
							onUpdate={ updateRule(
								Rules.RULE_PURCHASE_PRICE_THRESHOLD
							) }
						/>
					</ToggleableRuleCard>

					<ToggleableRuleCard
						copy={ getOrderItemsThresholdCopy() }
						setting={ settings[ Rules.RULE_ORDER_ITEMS_THRESHOLD ] }
						onUpdate={ updateRule(
							Rules.RULE_ORDER_ITEMS_THRESHOLD
						) }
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
			</FormBusyState>
		</Notice.List>
	);
};
