/**
 * External dependencies
 */
import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import {
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useWooPayEnabledSettings,
	useWooPayShowIncompatibilityNotice,
} from 'wcpay/data/settings';
import methodsConfiguration from 'wcpay/payment-methods-map';
import { getPaymentMethodSettingsUrl } from 'wcpay/utils';

export type ExternalLinkRenderer = ( href: string ) => React.ReactElement;

export const renderClassicExternalLink: ExternalLinkRenderer = ( href ) => (
	// eslint-disable-next-line jsx-a11y/anchor-has-content
	<a target="_blank" rel="noreferrer" href={ href } />
);

export const getLinkWooPayConflictMessage = () =>
	sprintf(
		/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
		__(
			"%s and WooPay can't be enabled at the same time. Disable one of them.",
			'woocommerce-payments'
		),
		methodsConfiguration.link.label
	);

export const getWooPayIncompatibilityCopy = (
	renderExternalLink: ExternalLinkRenderer
) => ( {
	message: __(
		'One or more of your extensions are incompatible with WooPay.',
		'woocommerce-payments'
	),
	learnMoreLink: interpolateComponents( {
		mixedString: __(
			'{{learnMoreLink}}Learn More{{/learnMoreLink}}',
			'woocommerce-payments'
		),
		components: {
			learnMoreLink: renderExternalLink(
				'https://woocommerce.com/document/woopay-merchant-documentation/#compatibility'
			),
		},
	} ),
} );

export const useWooPayExpressCheckout = () => {
	const [ enabledMethodIds ] = useEnabledPaymentMethodIds();
	const [ isWooPayEnabled, updateIsWooPayEnabled ] =
		useWooPayEnabledSettings();

	// Link is only offered alongside card, and its settings row is hidden otherwise.
	const isStripeLinkEnabled =
		enabledMethodIds.includes( 'link' ) &&
		enabledMethodIds.includes( 'card' );
	const isConflicting = isWooPayEnabled && isStripeLinkEnabled;
	const showIncompatibilityNotice =
		useWooPayShowIncompatibilityNotice() && ! isStripeLinkEnabled;

	return {
		isWooPayEnabled,
		updateIsWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		// Only block turning WooPay on, so a store with both enabled can still turn one off.
		isCheckboxDisabled: isStripeLinkEnabled && ! isWooPayEnabled,
		showIncompatibilityNotice,
	};
};

export const useLinkExpressCheckout = () => {
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();
	const [ isWooPayEnabled ] = useWooPayEnabledSettings();
	const [ enabledMethodIds, updateEnabledMethodIds ] =
		useEnabledPaymentMethodIds();

	const updateStripeLinkCheckout = ( isEnabled: boolean ) => {
		if ( isEnabled ) {
			updateEnabledMethodIds( [
				...new Set( [ ...enabledMethodIds, 'link' ] ),
			] );
		} else {
			updateEnabledMethodIds(
				enabledMethodIds.filter( ( id ) => id !== 'link' )
			);
		}
	};

	const displayLinkPaymentMethod =
		enabledMethodIds.includes( 'card' ) &&
		availablePaymentMethodIds.includes( 'link' );
	const isStripeLinkEnabled = enabledMethodIds.includes( 'link' );
	const isConflicting = isWooPayEnabled && isStripeLinkEnabled;

	return {
		displayLinkPaymentMethod,
		isWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		// Only block turning Link on, so a store with both enabled can still turn one off.
		isCheckboxDisabled: isWooPayEnabled && ! isStripeLinkEnabled,
		updateStripeLinkCheckout,
	};
};

export const getWooPayCopy = (
	isWooPayEnabled: boolean,
	renderExternalLink: ExternalLinkRenderer
) => ( {
	label: __( 'WooPay', 'woocommerce-payments' ),
	description: isWooPayEnabled
		? __(
				'Boost conversion and customer loyalty by' +
					' offering a single click, secure way to pay.',
				'woocommerce-payments'
			)
		: interpolateComponents( {
				mixedString: __(
					/* eslint-disable-next-line max-len */
					'Boost conversion and customer loyalty by offering a single click, secure way to pay. ' +
						'In order to use {{wooPayLink}}WooPay{{/wooPayLink}},' +
						' you must agree to our ' +
						'{{tosLink}}WooCommerce Terms of Service{{/tosLink}} ' +
						'and {{privacyLink}}Privacy Policy{{/privacyLink}}. ' +
						'{{trackingLink}}Click here{{/trackingLink}} to learn more about the ' +
						'data you will be sharing and opt-out options.',
					'woocommerce-payments'
				),
				components: {
					wooPayLink: renderExternalLink(
						'https://woocommerce.com/document/woopay-merchant-documentation/'
					),
					tosLink: renderExternalLink( 'https://wordpress.com/tos/' ),
					privacyLink: renderExternalLink(
						'https://automattic.com/privacy/'
					),
					trackingLink: renderExternalLink(
						'https://woocommerce.com/usage-tracking/'
					),
				},
			} ),
	disableLinkNotice: sprintf(
		/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
		__(
			'To enable WooPay, you must first disable %s.',
			'woocommerce-payments'
		),
		methodsConfiguration.link.label
	),
	customizeLabel: __( 'Customize', 'woocommerce-payments' ),
	settingsUrl: getPaymentMethodSettingsUrl( 'woopay' ),
} );

export const getAppleGooglePayCopy = (
	isPaymentRequestEnabled: boolean,
	renderExternalLink: ExternalLinkRenderer
) => ( {
	checkboxLabel: __( 'Apple Pay / Google Pay', 'woocommerce-payments' ),
	applePayDescription: (
		<>
			{ methodsConfiguration.apple_pay.description }
			{ ! isPaymentRequestEnabled && ' ' }
			{ ! isPaymentRequestEnabled &&
				interpolateComponents( {
					mixedString: __(
						/* eslint-disable-next-line max-len */
						'By enabling this feature, you agree to {{stripeLink}}Stripe{{/stripeLink}} and' +
							"{{appleLink}} Apple{{/appleLink}}'s terms of use.",
						'woocommerce-payments'
					),
					components: {
						stripeLink: renderExternalLink(
							'https://stripe.com/apple-pay/legal'
						),
						appleLink: renderExternalLink(
							'https://developer.apple.com/apple-pay/acceptable-use-guidelines-for-websites/'
						),
					},
				} ) }
		</>
	),
	googlePayDescription: (
		<>
			{ methodsConfiguration.google_pay.description }
			{ ! isPaymentRequestEnabled && ' ' }
			{ ! isPaymentRequestEnabled &&
				interpolateComponents( {
					mixedString: __(
						/* eslint-disable-next-line max-len */
						'By enabling this feature, you agree to {{stripeLink}}Stripe{{/stripeLink}}, ' +
							"and {{googleLink}}Google{{/googleLink}}'s terms of use.",
						'woocommerce-payments'
					),
					components: {
						stripeLink: renderExternalLink(
							'https://stripe.com/apple-pay/legal'
						),
						googleLink: renderExternalLink(
							'https://androidpay.developers.google.com/terms/sellertos'
						),
					},
				} ) }
		</>
	),
	customizeLabel: __( 'Customize', 'woocommerce-payments' ),
	settingsUrl: getPaymentMethodSettingsUrl( 'payment_request' ),
} );

export const getLinkCopy = (
	isStripeLinkEnabled: boolean,
	renderExternalLink: ExternalLinkRenderer
) => ( {
	description: (
		<>
			{ methodsConfiguration.link.description }
			{ ! isStripeLinkEnabled && ' ' }
			{ ! isStripeLinkEnabled &&
				interpolateComponents( {
					mixedString: sprintf(
						/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
						__(
							'By enabling this feature, you agree to the ' +
								'{{stripeLinkTerms}}%s terms{{/stripeLinkTerms}}, ' +
								'and {{privacyPolicy}}Privacy Policy{{/privacyPolicy}}.',
							'woocommerce-payments'
						),
						methodsConfiguration.link.label
					),
					components: {
						stripeLinkTerms: renderExternalLink(
							'https://link.com/terms'
						),
						privacyPolicy: renderExternalLink(
							'https://link.com/privacy'
						),
					},
				} ) }
		</>
	),
	disableWooPayNotice: sprintf(
		/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
		__(
			'To enable %s, you must first disable WooPay.',
			'woocommerce-payments'
		),
		methodsConfiguration.link.label
	),
	readMoreLabel: __( 'Read more', 'woocommerce-payments' ),
	readMoreUrl:
		'https://woocommerce.com/document/woopayments/payment-methods/link-by-stripe/',
} );

export const getAmazonPayCopy = (
	renderExternalLink: ExternalLinkRenderer
) => ( {
	description: (
		<>
			{ methodsConfiguration.amazon_pay.description + ' ' }
			{ interpolateComponents( {
				mixedString: __(
					/* eslint-disable-next-line max-len */
					'By activating this feature, you accept ' +
						'{{stripeLink}}Stripe{{/stripeLink}} and ' +
						"{{amazonLink}}Amazon{{/amazonLink}}'s terms of use.",
					'woocommerce-payments'
				),
				components: {
					stripeLink: renderExternalLink(
						'https://stripe.com/legal/ssa'
					),
					amazonLink: renderExternalLink(
						'https://stripe.com/legal/amazon-pay'
					),
				},
			} ) }
		</>
	),
	customizeLabel: __( 'Customize', 'woocommerce-payments' ),
	settingsUrl: getPaymentMethodSettingsUrl( 'amazon_pay' ),
} );
