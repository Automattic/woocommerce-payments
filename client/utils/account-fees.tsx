/** @format */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';
import { ExternalLink } from '@wordpress/components';
import './account-fees.scss';

/**
 * Internal dependencies
 */
import { formatCurrency } from 'multi-currency/interface/functions';
import { formatFee } from 'utils/fees';
import { formatDateTimeFromString } from 'wcpay/utils/date-time';
import React from 'react';
import { BaseFee, DiscountFee, FeeStructure } from 'wcpay/types/fees';
import { createInterpolateElement } from '@wordpress/element';
import PAYMENT_METHOD_IDS from 'constants/payment-method';

const countryFeeDocsBaseLink =
	'https://woocommerce.com/document/woopayments/fees/';

// Keyed on the Stripe account country — the same account the fees in this
// tooltip come from. Full URL literals let CI check the actual destinations.
const countryFeeDocsUrls: Record< string, string > = {
	AE: 'https://woocommerce.com/document/woopayments/fees/#united-arab-emirates',
	AU: 'https://woocommerce.com/document/woopayments/fees/#australia',
	AT: 'https://woocommerce.com/document/woopayments/fees/#austria',
	BE: 'https://woocommerce.com/document/woopayments/fees/#belgium',
	BG: 'https://woocommerce.com/document/woopayments/fees/#bulgaria',
	CA: 'https://woocommerce.com/document/woopayments/fees/#canada',
	CY: 'https://woocommerce.com/document/woopayments/fees/#cyprus',
	CZ: 'https://woocommerce.com/document/woopayments/fees/#czech-republic',
	FR: 'https://woocommerce.com/document/woopayments/fees/#france',
	LU: 'https://woocommerce.com/document/woopayments/fees/#luxembourg',
	DE: 'https://woocommerce.com/document/woopayments/fees/#germany',
	DK: 'https://woocommerce.com/document/woopayments/fees/#denmark',
	EE: 'https://woocommerce.com/document/woopayments/fees/#estonia',
	FI: 'https://woocommerce.com/document/woopayments/fees/#finland',
	GR: 'https://woocommerce.com/document/woopayments/fees/#greece',
	HK: 'https://woocommerce.com/document/woopayments/fees/#hong-kong',
	HR: 'https://woocommerce.com/document/woopayments/fees/#croatia',
	HU: 'https://woocommerce.com/document/woopayments/fees/#hungary',
	IE: 'https://woocommerce.com/document/woopayments/fees/#ireland',
	IT: 'https://woocommerce.com/document/woopayments/fees/#italy',
	JP: 'https://woocommerce.com/document/woopayments/fees/#japan',
	LT: 'https://woocommerce.com/document/woopayments/fees/#lithuania',
	LV: 'https://woocommerce.com/document/woopayments/fees/#latvia',
	MT: 'https://woocommerce.com/document/woopayments/fees/#malta',
	NL: 'https://woocommerce.com/document/woopayments/fees/#netherlands',
	NO: 'https://woocommerce.com/document/woopayments/fees/#norway',
	NZ: 'https://woocommerce.com/document/woopayments/fees/#new-zealand',
	PL: 'https://woocommerce.com/document/woopayments/fees/#poland',
	PT: 'https://woocommerce.com/document/woopayments/fees/#portugal',
	SG: 'https://woocommerce.com/document/woopayments/fees/#singapore',
	SI: 'https://woocommerce.com/document/woopayments/fees/#slovenia',
	SK: 'https://woocommerce.com/document/woopayments/fees/#slovakia',
	SE: 'https://woocommerce.com/document/woopayments/fees/#sweden',
	ES: 'https://woocommerce.com/document/woopayments/fees/#spain',
	CH: 'https://woocommerce.com/document/woopayments/fees/#switzerland',
	GB: 'https://woocommerce.com/document/woopayments/fees/#united-kingdom',
	US: 'https://woocommerce.com/document/woopayments/fees/#united-states',
	RO: 'https://woocommerce.com/document/woopayments/fees/#romania',
	// PR (Puerto Rico) needs no entry. It is a supported *store* country but
	// is not selectable during Stripe account signup, so a Puerto Rico store's
	// account is created as US and this lookup resolves to 'united-states' —
	// which is the section describing the rates that account is actually
	// charged. The fees page has no Puerto Rico section to point at anyway;
	// its only PR line sits inside the US section, noting that PR-issued cards
	// trigger the international payment fee.
};

/**
 * The fees page URL for an account's country, if it has a documented section.
 *
 * `hasOwnProperty` rather than a bare lookup: a bare lookup walks the
 * prototype chain, so a country of `constructor` or `toString` would resolve
 * to a function and read as a mapped country.
 */
const getCountryFeeDocsUrl = ( country: string ): string | undefined =>
	Object.prototype.hasOwnProperty.call( countryFeeDocsUrls, country )
		? countryFeeDocsUrls[ country ]
		: undefined;

const getFeeDescriptionString = (
	fee: BaseFee,
	discountBasedMultiplier = 1
): string => {
	if ( fee.fixed_rate && fee.percentage_rate ) {
		return sprintf(
			'%1$f%% + %2$s',
			formatFee( fee.percentage_rate * discountBasedMultiplier ),
			formatCurrency(
				fee.fixed_rate * discountBasedMultiplier,
				fee.currency
			)
		);
	} else if ( fee.fixed_rate ) {
		return sprintf(
			'%1$s',
			formatCurrency(
				fee.fixed_rate * discountBasedMultiplier,
				fee.currency
			)
		);
	} else if ( fee.percentage_rate ) {
		return sprintf(
			'%1$f%%',
			formatFee( fee.percentage_rate * discountBasedMultiplier )
		);
	}
	return '';
};

export const getCurrentBaseFee = (
	accountFees: FeeStructure
): BaseFee | DiscountFee => {
	return accountFees.discount.length
		? accountFees.discount[ 0 ]
		: accountFees.base;
};

/**
 * The base fee a payment method's transactions pay on the new settings screen, and the percentage
 * discount behind it.
 *
 * A discount entry with a `discount` takes that share off the standard base fee. One without is
 * custom pricing, whose rates replace the standard base fee. Amounts stay in the standard base
 * fee's currency, because custom pricing entries carry none. The classic formatters keep their
 * own rules, which the classic settings page must not change.
 *
 * @param accountFees The payment method's fees.
 */
const getEffectiveBaseFee = (
	accountFees: FeeStructure
): { fee: BaseFee; discount?: number } => {
	const baseFee = accountFees.base;
	// TODO: Figure out how the UI should work if there are several "discount" fees stacked.
	const discountFee = accountFees.discount[ 0 ];
	if ( ! discountFee ) {
		return { fee: baseFee };
	}
	const { discount } = discountFee;
	if ( discount ) {
		return {
			fee: {
				percentage_rate: baseFee.percentage_rate * ( 1 - discount ),
				fixed_rate: baseFee.fixed_rate * ( 1 - discount ),
				currency: baseFee.currency,
			},
			discount,
		};
	}
	return {
		fee: {
			percentage_rate: discountFee.percentage_rate,
			fixed_rate: discountFee.fixed_rate,
			currency: baseFee.currency,
		},
	};
};

const hasFees = ( fee: BaseFee ): boolean =>
	fee.fixed_rate > 0.0 || fee.percentage_rate > 0.0;

/** A fee that applies to some of a payment method's transactions only. */
export interface AdditionalMethodFee {
	id: 'international' | 'currency-conversion';
	label: string;
	fee: string;
}

/** A payment method's fees, formatted for display. */
export interface MethodFeeDetails {
	/** The base fee per transaction, with any discount or custom pricing applied. */
	baseFee: string;
	/** Fees that apply on top of the base fee, in display order. Only fees that are not zero. */
	additionalFees: AdditionalMethodFee[];
	/** The base fee plus every additional fee. */
	total: string;
	/** The fees documentation, at the account country's section when the page has one. */
	docsUrl: string;
	/** Whether `docsUrl` points at the account country's section. */
	isCountryDocsUrl: boolean;
}

/**
 * Breaks a payment method's fees down for display.
 *
 * The base fee follows `getEffectiveBaseFee`. A percentage discount also applies to the
 * international fee. It never applies to the currency conversion fee:
 * https://woocommerce.com/terms-conditions/woopayments-promotion-2023/
 *
 * @param accountFees                 The payment method's fees.
 * @param options                     Options.
 * @param options.matchClassicTooltip Keep the classic tooltip's output, which the classic settings
 *                                    page must not change: the standard base fee under custom
 *                                    pricing, the international fee listed even when a discount
 *                                    waives it, and empty values for zero fees.
 */
export const getMethodFeeDetails = (
	accountFees: FeeStructure,
	{ matchClassicTooltip = false }: { matchClassicTooltip?: boolean } = {}
): MethodFeeDetails => {
	const effectiveBaseFee = getEffectiveBaseFee( accountFees );
	const discount = matchClassicTooltip
		? accountFees.discount[ 0 ]?.discount
		: effectiveBaseFee.discount;
	const discountAdjustedFeeRate = discount ? 1 - discount : 1;
	// The classic tooltip applies the discount to the standard base fee when it formats it.
	const [ baseFee, baseFeeRate ] = matchClassicTooltip
		? [ accountFees.base, discountAdjustedFeeRate ]
		: [ effectiveBaseFee.fee, 1 ];
	const formatOrZero = ( fee: BaseFee, rate = 1 ) =>
		getFeeDescriptionString( fee, rate ) ||
		( matchClassicTooltip ? '' : sprintf( '%1$f%%', formatFee( 0 ) ) );

	const total = {
		percentage_rate:
			baseFee.percentage_rate * baseFeeRate +
			accountFees.additional.percentage_rate * discountAdjustedFeeRate +
			accountFees.fx.percentage_rate,
		fixed_rate:
			baseFee.fixed_rate * baseFeeRate +
			accountFees.additional.fixed_rate * discountAdjustedFeeRate +
			accountFees.fx.fixed_rate,
		currency: accountFees.base.currency,
	};

	const additionalFees: AdditionalMethodFee[] = [];
	if (
		hasFees( accountFees.additional ) &&
		( matchClassicTooltip || discountAdjustedFeeRate > 0 )
	) {
		additionalFees.push( {
			id: 'international',
			label: __(
				'International payment method fee',
				'woocommerce-payments'
			),
			fee: getFeeDescriptionString(
				accountFees.additional,
				discountAdjustedFeeRate
			),
		} );
	}
	if ( hasFees( accountFees.fx ) ) {
		additionalFees.push( {
			id: 'currency-conversion',
			label: __( 'Currency conversion fee', 'woocommerce-payments' ),
			fee: getFeeDescriptionString( accountFees.fx ),
		} );
	}

	// The fees above come from the Stripe account, so the docs link has to
	// describe the account's country. Not `connect.country` — that namespace is
	// the onboarding form's data (country, availableCountries, availableStates),
	// where the store address is the only country signal available because no
	// account exists yet.
	const country = wcpaySettings?.accountStatus?.country;
	const countryFeeDocsUrl = country
		? getCountryFeeDocsUrl( country )
		: undefined;

	return {
		baseFee: formatOrZero( baseFee, baseFeeRate ),
		additionalFees,
		total: formatOrZero( total ),
		// Use the un-anchored fees page when the country has no documented section.
		docsUrl: countryFeeDocsUrl || countryFeeDocsBaseLink,
		isCountryDocsUrl: !! countryFeeDocsUrl,
	};
};

/**
 * The "Learn more about WooPayments Fees" sentence, with `link` around "Learn more".
 * `link` must point at `details.docsUrl`.
 */
export const formatFeeDocsLink = (
	{ isCountryDocsUrl }: MethodFeeDetails,
	link: React.ReactElement
): React.ReactNode =>
	interpolateComponents( {
		mixedString: isCountryDocsUrl
			? sprintf(
					/* translators: %s: WooPayments */
					__(
						'{{linkToStripePage}}Learn more{{/linkToStripePage}} about %s Fees in your country',
						'woocommerce-payments'
					),
					'WooPayments'
				)
			: sprintf(
					/* translators: %s: WooPayments */
					__(
						'{{linkToStripePage}}Learn more{{/linkToStripePage}} about %s Fees',
						'woocommerce-payments'
					),
					'WooPayments'
				),
		components: { linkToStripePage: link },
	} );

/**
 * A payment method's fee text on the new settings screen, such as "From 2.9% + $0.30". It uses the
 * base fee that `getMethodFeeDetails` shows, with the wording of `formatMethodFeesDescription`.
 *
 * @param accountFees The payment method's fees.
 */
export const formatEffectiveMethodFeesDescription = (
	accountFees: FeeStructure
): string => {
	const { fee } = getEffectiveBaseFee( accountFees );
	return sprintf(
		/* translators: %1: Percentage part of the fee. %2: Fixed part of the fee */
		__( 'From %1$f%% + %2$s', 'woocommerce-payments' ),
		formatFee( fee.percentage_rate ),
		formatCurrency( fee.fixed_rate, fee.currency )
	);
};

export const formatMethodFeesTooltip = (
	accountFees?: FeeStructure
): JSX.Element => {
	if ( ! accountFees ) return <></>;

	const details = getMethodFeeDetails( accountFees, {
		matchClassicTooltip: true,
	} );

	return (
		<div className={ 'wcpay-fees-tooltip' }>
			<div>
				<div>{ __( 'Base fee', 'woocommerce-payments' ) }</div>
				<div>{ details.baseFee }</div>
			</div>
			{ details.additionalFees.map( ( { id, label, fee } ) => (
				<div key={ id }>
					<div>{ label }</div>
					<div>{ fee }</div>
				</div>
			) ) }
			<div>
				<div>
					{ __( 'Total per transaction', 'woocommerce-payments' ) }
				</div>
				<div className={ 'wcpay-fees-tooltip__bold' }>
					{ details.total }
				</div>
			</div>
			{ /* No country gate: an account whose country is unknown still gets
			     the un-anchored fees page, the same as a country the page has
			     no section for. Fees are on screen either way. */ }
			<div className="wcpay-fees-tooltip__hint-text">
				<span>
					{ formatFeeDocsLink(
						details,
						// @ts-expect-error: children is provided when interpolating the component
						<ExternalLink href={ details.docsUrl } />
					) }
				</span>
			</div>
		</div>
	);
};

export const formatAccountFeesDescription = (
	accountFees: FeeStructure,
	customFormats = {}
): string | JSX.Element => {
	const baseFee = accountFees.base;
	const currentBaseFee = getCurrentBaseFee( accountFees );

	// Default formats will be used if no matching field was passed in the `formats` parameter.
	const formats = {
		/* translators: %1: Percentage part of the fee. %2: Fixed part of the fee */
		fee: __( '%1$f%% + %2$s per transaction', 'woocommerce-payments' ),
		/* translators: %f percentage discount to apply */
		discount: __( '(%f%% discount)', 'woocommerce-payments' ),
		displayBaseFeeIfDifferent: true,
		...customFormats,
	};

	const feeDescription = sprintf(
		formats.fee,
		formatFee( baseFee.percentage_rate ),
		formatCurrency( baseFee.fixed_rate, baseFee.currency )
	);
	const isFormattingWithDiscount =
		currentBaseFee.percentage_rate !== baseFee.percentage_rate ||
		currentBaseFee.fixed_rate !== baseFee.fixed_rate ||
		currentBaseFee.currency !== baseFee.currency;
	if ( isFormattingWithDiscount ) {
		const discountFee = currentBaseFee as DiscountFee;
		// TODO: Figure out how the UI should work if there are several "discount" fees stacked.
		let percentage, fixed;

		if ( discountFee.discount ) {
			// Proper discount fee (XX% off)
			percentage = baseFee.percentage_rate * ( 1 - discountFee.discount );
			fixed = baseFee.fixed_rate * ( 1 - discountFee.discount );
		} else {
			// Custom base fee (2% + $.20)
			percentage = currentBaseFee.percentage_rate;
			fixed = currentBaseFee.fixed_rate;
		}

		let currentBaseFeeDescription = sprintf(
			formats.fee,
			formatFee( percentage ),
			formatCurrency( fixed, baseFee.currency )
		);

		if ( formats.displayBaseFeeIfDifferent ) {
			currentBaseFeeDescription = sprintf(
				// eslint-disable-next-line max-len
				/* translators: %1 Base fee (that don't apply to this account at this moment), %2: Current fee (e.g: "2.9% + $.30 per transaction") */
				__( '<s>%1$s</s> %2$s', 'woocommerce-payments' ),
				feeDescription,
				currentBaseFeeDescription
			);
		}

		if ( discountFee.discount && formats.discount.length > 0 ) {
			currentBaseFeeDescription +=
				' ' +
				sprintf( formats.discount, formatFee( discountFee.discount ) );
		}

		const conversionMap: Record< string, any > = {
			s: <s />,
		};

		return createInterpolateElement(
			currentBaseFeeDescription,
			conversionMap
		);
	}

	return feeDescription;
};

export const formatMethodFeesDescription = (
	methodFees: FeeStructure | undefined
): string | JSX.Element => {
	if ( ! methodFees ) {
		return __( 'missing fees', 'woocommerce-payments' );
	}

	/* translators: %1: Percentage part of the fee. %2: Fixed part of the fee */
	const format = __( 'From %1$f%% + %2$s', 'woocommerce-payments' );

	return formatAccountFeesDescription( methodFees, {
		fee: format,
		discount: '',
		displayBaseFeeIfDifferent: false,
	} );
};

export const getTransactionsPaymentMethodName = (
	paymentMethod: PAYMENT_METHOD_IDS
): string => {
	// Special cases that won't be in wooPaymentsPaymentMethodsConfig
	// `card` WILL be in that config, but it's title is "Cards" and we want to show "Card transactions."
	switch ( paymentMethod ) {
		case 'card':
			return __( 'Card transactions', 'woocommerce-payments' );
		case 'card_present':
			return __( 'In-person transactions', 'woocommerce-payments' );
	}

	// Try to get the title from wooPaymentsPaymentMethodsConfig
	const methodConfig = wooPaymentsPaymentMethodsConfig[ paymentMethod ];
	if ( methodConfig?.title ) {
		return sprintf(
			/* translators: %s: Payment method title */
			__( '%s transactions', 'woocommerce-payments' ),
			methodConfig.title
		);
	}

	// Fallback for unknown payment methods
	return __( 'Unknown transactions', 'woocommerce-payments' );
};

export const getDiscountBadgeText = ( discountFee: DiscountFee ): string => {
	if ( ! discountFee.discount ) {
		return '';
	}

	const discountPercentage = formatFee( discountFee.discount );

	if ( discountFee.end_time ) {
		return sprintf(
			/* translators: %1$s: discount percentage, %2$s: expiration date */
			__( '%1$s%% off fees through %2$s', 'woocommerce-payments' ),
			discountPercentage,
			formatDateTimeFromString( discountFee.end_time )
		);
	}

	return sprintf(
		/* translators: %s: discount percentage */
		__( '%s%% off fees', 'woocommerce-payments' ),
		discountPercentage
	);
};

export const getDiscountTooltipText = ( discountFee: DiscountFee ): string => {
	if ( ! discountFee.discount ) {
		return '';
	}

	const discountPercentage = formatFee( discountFee.discount );
	const currencyCode = discountFee.volume_currency ?? discountFee.currency;

	if ( discountFee.volume_allowance && discountFee.end_time ) {
		return sprintf(
			/* translators: %1$s: discount percentage, %2$s: total payment volume until this promotion expires, %3$s: End date of the promotion */
			__(
				'You are saving %1$s%% on processing fees for the first %2$s of total payment volume or through %3$s.',
				'woocommerce-payments'
			),
			discountPercentage,
			formatCurrency( discountFee.volume_allowance, currencyCode ),
			formatDateTimeFromString( discountFee.end_time )
		);
	} else if ( discountFee.volume_allowance ) {
		return sprintf(
			/* translators: %1$s: discount percentage, %2$s: total payment volume until this promotion expires */
			__(
				'You are saving %1$s%% on processing fees for the first %2$s of total payment volume.',
				'woocommerce-payments'
			),
			discountPercentage,
			formatCurrency( discountFee.volume_allowance, currencyCode )
		);
	} else if ( discountFee.end_time ) {
		return sprintf(
			/* translators: %1$s: discount percentage, %2$s: End date of the promotion */
			__(
				'You are saving %1$s%% on processing fees through %2$s.',
				'woocommerce-payments'
			),
			discountPercentage,
			formatDateTimeFromString( discountFee.end_time )
		);
	}

	return sprintf(
		/* translators: %s: discount percentage */
		__( 'You are saving %s%% on processing fees.', 'woocommerce-payments' ),
		discountPercentage
	);
};
