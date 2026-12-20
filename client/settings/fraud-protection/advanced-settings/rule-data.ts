/**
 * External dependencies
 */
import type React from 'react';
import { __ } from '@wordpress/i18n';
import { decodeEntities } from '@wordpress/html-entities';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import { getCurrency } from 'multi-currency/interface/functions';
import { getAdminUrl } from 'wcpay/utils';
import type {
	FraudPreventionOrderItemsThresholdSetting,
	FraudPreventionPurchasePriceThresholdSetting,
	FraudPreventionSettings,
} from '../interfaces';
import {
	getFloatValue,
	getSettingCountries,
	getSupportedCountriesType,
} from './utils';

export type LinkRenderer = (
	href: string,
	external?: boolean
) => React.ReactElement;

export const filterActions = {
	REVIEW: 'review',
	BLOCK: 'block',
} as const;

export const getFilterActionOptions = () => [
	{
		label: __( 'Authorize and hold for review', 'woocommerce-payments' ),
		value: filterActions.REVIEW,
	},
	{
		label: __( 'Block Payment', 'woocommerce-payments' ),
		value: filterActions.BLOCK,
	},
];

export const getFilterAction = (
	settingUI: FraudPreventionSettings | undefined,
	isFRTReviewFeatureActive: boolean
) => {
	if ( ! isFRTReviewFeatureActive ) {
		return filterActions.BLOCK;
	}
	return settingUI?.block ? filterActions.BLOCK : filterActions.REVIEW;
};

export const getFraudRuleCurrencySymbol = (): string => {
	const fallback = '$';
	if ( wcpaySettings?.isMultiCurrencyEnabled !== '1' ) {
		return fallback;
	}
	const currency = getCurrency( wcpaySettings.storeCurrency ) as {
		getCurrencyConfig?: () => { symbol?: string };
	} | null;
	return currency?.getCurrencyConfig?.()?.symbol || fallback;
};

export const getPurchasePriceThresholdState = (
	settingUI: FraudPreventionPurchasePriceThresholdSetting | undefined
) => {
	const minAmount = parseFloat( settingUI?.min_amount + '' );
	const maxAmount = parseFloat( settingUI?.max_amount + '' );
	const areInputsEmpty =
		! getFloatValue( minAmount + '' ) && ! getFloatValue( maxAmount + '' );
	const isMinGreaterThanMax =
		Boolean( minAmount ) &&
		Boolean( maxAmount ) &&
		getFloatValue( minAmount + '' ) > getFloatValue( maxAmount + '' );

	return {
		minAmount,
		maxAmount,
		areInputsEmpty,
		isMinGreaterThanMax,
	};
};

export const getOrderItemsThresholdState = (
	settingUI: FraudPreventionOrderItemsThresholdSetting | undefined
) => {
	const minItems = parseInt( settingUI?.min_items + '', 10 );
	const maxItems = parseInt( settingUI?.max_items + '', 10 );
	const minItemsCount = Number.isNaN( minItems ) ? '' : minItems;
	const maxItemsCount = Number.isNaN( maxItems ) ? '' : maxItems;
	const isItemRangeEmpty =
		! parseInt( minItemsCount + '', 10 ) &&
		! parseInt( maxItemsCount + '', 10 );
	const isMinGreaterThanMax =
		parseInt( minItemsCount + '', 10 ) > parseInt( maxItemsCount + '', 10 );

	return {
		minItemsCount,
		maxItemsCount,
		isItemRangeEmpty,
		isMinGreaterThanMax,
	};
};

export const getAllowedCountriesNoticeData = ( blocking: boolean ) => {
	const filterType = getSupportedCountriesType();
	let prefix: string | null = null;
	if ( filterType === 'all_except' ) {
		prefix = blocking
			? __(
					'Orders from the following countries will be blocked by the filter: ',
					'woocommerce-payments'
				)
			: __(
					'Orders from the following countries will be screened by the filter: ',
					'woocommerce-payments'
				);
	} else if ( filterType === 'specific' ) {
		prefix = blocking
			? __(
					'Orders from outside of the following countries will be blocked by the filter: ',
					'woocommerce-payments'
				)
			: __(
					'Orders from outside of the following countries will be screened by the filter: ',
					'woocommerce-payments'
				);
	}

	const countryNames = decodeEntities(
		getSettingCountries()
			.map( ( code ) => wcSettings.countries?.[ code ] ?? '' )
			.filter( Boolean )
			.join( ', ' )
	);

	return { prefix, countryNames };
};

export const getGeneralSettingsUrl = () =>
	getAdminUrl( {
		page: 'wc-settings',
		tab: 'general',
	} );

export const getAvsMismatchCopy = ( renderLink: LinkRenderer ) => ( {
	id: 'avs-mismatch-card',
	title: __( 'AVS Mismatch', 'woocommerce-payments' ),
	toggleLabel: __( 'Enable AVS Mismatch filter', 'woocommerce-payments' ),
	description: __(
		'This filter compares the post code submitted by the customer against the post code on ' +
			'file with the card issuer. The payment will be blocked if the two post codes do not match. ' +
			'AVS checks are not supported by every country or card issuer, so this filter will not block ' +
			'all payments with a mismatched post code.',
		'woocommerce-payments'
	),
	howItProtects: __(
		'Buyers who can provide correct post code on file with the issuing bank ' +
			'are more likely to be the actual account holder.',
		'woocommerce-payments'
	),
	unsupportedLocationsNotice: interpolateComponents( {
		mixedString: __(
			'AVS checks are commonly supported only for cards issued in the United States, Canada, ' +
				'and the United Kingdom. None of your {{sellingLocationsLink}}selling locations{{/sellingLocationsLink}} ' +
				'support AVS, so this filter is unlikely to block any payments.',
			'woocommerce-payments'
		),
		components: {
			sellingLocationsLink: renderLink( getGeneralSettingsUrl() ),
		},
	} ),
} );

export const getInternationalIpAddressCopy = ( renderLink: LinkRenderer ) => ( {
	id: 'international-ip-address-card',
	title: __( 'International IP Address', 'woocommerce-payments' ),
	toggleLabel: __(
		'Enable International IP Address filter',
		'woocommerce-payments'
	),
	disabledAllCountriesNotice: __(
		"This filter is disabled because you're currently selling to all countries.",
		'woocommerce-payments'
	),
	description: interpolateComponents( {
		mixedString: __(
			'This filter screens for {{ipAddressLink}}IP addresses{{/ipAddressLink}} outside of your ' +
				'{{supportedCountriesLink}}supported countries{{/supportedCountriesLink}}. When enabled the payment will be blocked.',
			'woocommerce-payments'
		),
		components: {
			ipAddressLink: renderLink(
				'https://simple.wikipedia.org/wiki/IP_address',
				true
			),
			supportedCountriesLink: renderLink( getGeneralSettingsUrl() ),
		},
	} ),
	howItProtects: __(
		'You should be especially wary when a customer has an international IP address but uses domestic billing and ' +
			'shipping information. Fraudsters often pretend to live in one location, but live and shop from another.',
		'woocommerce-payments'
	),
} );

export const getIpAddressMismatchCopy = ( renderLink: LinkRenderer ) => ( {
	id: 'ip-address-mismatch',
	title: __( 'IP Address Mismatch', 'woocommerce-payments' ),
	toggleLabel: __(
		'Enable IP Address Mismatch filter',
		'woocommerce-payments'
	),
	description: interpolateComponents( {
		mixedString: __(
			"This filter screens for customer's {{ipAddressLink}}IP address{{/ipAddressLink}} to see if it is in a different " +
				'country than indicated in their billing address. When enabled the payment will be blocked.',
			'woocommerce-payments'
		),
		components: {
			ipAddressLink: renderLink(
				'https://simple.wikipedia.org/wiki/IP_address',
				true
			),
		},
	} ),
	howItProtects: __(
		'Fraudulent transactions often use fake addresses to place orders. If the IP address seems to be in ' +
			'one country, but the billing address is in another, that could signal potential fraud.',
		'woocommerce-payments'
	),
} );

export const getAddressMismatchCopy = () => ( {
	id: 'address-mismatch-card',
	title: __( 'Address Mismatch', 'woocommerce-payments' ),
	toggleLabel: __( 'Enable Address Mismatch filter', 'woocommerce-payments' ),
	description: __(
		'This filter screens for differences between the shipping information and the ' +
			'billing information (country). When enabled the payment will be blocked.',
		'woocommerce-payments'
	),
	howItProtects: __(
		'There are legitimate reasons for a billing/shipping mismatch with a customer purchase, ' +
			'but a mismatch could also indicate that someone is using a stolen identity to complete a purchase.',
		'woocommerce-payments'
	),
} );

export const getPurchasePriceThresholdCopy = () => ( {
	id: 'purchase-price-threshold-card',
	title: __( 'Purchase Price Threshold', 'woocommerce-payments' ),
	toggleLabel: __(
		'Enable Purchase Price Threshold filter',
		'woocommerce-payments'
	),
	description: __(
		'This filter compares the purchase price of an order to the minimum and maximum purchase amounts that you specify. ' +
			'When enabled the payment will be blocked.',
		'woocommerce-payments'
	),
	howItProtects: __(
		'An unusually high purchase amount, compared to the average for your business, ' +
			'can indicate potential fraudulent activity.',
		'woocommerce-payments'
	),
	limitsLabel: __( 'Limits', 'woocommerce-payments' ),
	minLabel: __( 'Minimum purchase price', 'woocommerce-payments' ),
	maxLabel: __( 'Maximum purchase price', 'woocommerce-payments' ),
	blankHelp: __( 'Leave blank for no limit', 'woocommerce-payments' ),
	emptyRangeNotice: __(
		'A price range must be set for this filter to take effect.',
		'woocommerce-payments'
	),
	minGreaterThanMaxNotice: __(
		'Maximum purchase price must be greater than the minimum purchase price.',
		'woocommerce-payments'
	),
} );

export const getOrderItemsThresholdCopy = () => ( {
	id: 'order-items-threshold-card',
	title: __( 'Order Items Threshold', 'woocommerce-payments' ),
	toggleLabel: __(
		'Enable Order Items Threshold filter',
		'woocommerce-payments'
	),
	description: __(
		'This filter compares the amount of items in an order to the minimum and maximum counts that you specify. ' +
			'When enabled the payment will be blocked.',
		'woocommerce-payments'
	),
	howItProtects: __(
		'An unusually high item count, compared to the average for your business, can indicate potential fraudulent activity.',
		'woocommerce-payments'
	),
	limitsLabel: __( 'Limits', 'woocommerce-payments' ),
	minLabel: __( 'Minimum items per order', 'woocommerce-payments' ),
	maxLabel: __( 'Maximum items per order', 'woocommerce-payments' ),
	blankHelp: __( 'Leave blank for no limit', 'woocommerce-payments' ),
	emptyRangeNotice: __(
		'An item range must be set for this filter to take effect.',
		'woocommerce-payments'
	),
	minGreaterThanMaxNotice: __(
		'Maximum item count must be greater than the minimum item count.',
		'woocommerce-payments'
	),
} );

export const getCvcVerificationCopy = (
	declineOnCVCFailure: boolean,
	renderLink: LinkRenderer
) => ( {
	id: 'cvc-verification-card',
	title: __( 'CVC Verification', 'woocommerce-payments' ),
	howItProtects: __(
		'Because the card security code appears only on the card and not on receipts or statements, the card security code ' +
			'provides some assurance that the physical card is in the possession of the buyer.',
		'woocommerce-payments'
	),
	notice: declineOnCVCFailure
		? interpolateComponents( {
				mixedString: __(
					'For security, this filter is enabled and cannot be modified. Payments failing CVC verification ' +
						'will be blocked. {{learnMoreLink}}Learn more{{/learnMoreLink}}',
					'woocommerce-payments'
				),
				components: {
					learnMoreLink: renderLink(
						// eslint-disable-next-line max-len
						'https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/#advanced-configuration',
						true
					),
				},
			} )
		: __(
				'This filter is disabled, and cannot be modified.',
				'woocommerce-payments'
			),
} );
