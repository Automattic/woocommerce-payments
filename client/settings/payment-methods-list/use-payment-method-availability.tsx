/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import methodsConfiguration from 'wcpay/payment-methods-map';
import { upeCapabilityStatuses } from 'wcpay/settings/constants';
import {
	useEnabledPaymentMethodIds,
	useGetPaymentMethodStatuses,
	useManualCapture,
} from 'wcpay/data/settings';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import { getMissingCurrenciesTooltipMessage } from 'multi-currency/utils/missing-currencies-message';
import { __, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';
import { ExternalLink } from '@wordpress/components';
import { ChipType } from 'wcpay/components/chip';
import { getAdminUrl } from 'wcpay/utils';

const documentationTypeMap = {
	DEFAULT:
		'https://woocommerce.com/document/woopayments/payment-methods/local-payment-methods/#method-cant-be-enabled',
	BNPLS: 'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/#contact-support',
	DELAYED_APPROVAL:
		'https://woocommerce.com/document/woopayments/payment-methods/local-payment-methods/#approval-delays',
};

const getDocumentationUrlForDisabledPaymentMethod = (
	paymentMethodId: string
): string => {
	if ( methodsConfiguration?.[ paymentMethodId ]?.allows_pay_later ) {
		return documentationTypeMap.BNPLS;
	}

	return documentationTypeMap.DEFAULT;
};

/**
 * Used to determine the UI state of a payment method, based on a few factors:
 * - whether the payment method is enabled
 * - the payment method's capability status
 *
 * The returned object contains the message that needs to be displayed to the merchant,
 * and whether the payment method is actionable (i.e. can be enabled or disabled for checkout).
 *
 * @param id
 */
const usePaymentMethodAvailability = ( id: string ) => {
	const paymentMethodStatuses = useGetPaymentMethodStatuses();
	const [ enabledPaymentMethods ] = useEnabledPaymentMethodIds();
	const [ isManualCaptureEnabled ] = useManualCapture();

	const {
		stripe_key: stripeKey,
		currencies,
		label,
		allows_manual_capture: isAllowingManualCapture,
	} = methodsConfiguration[ id ];

	const disabledByManualCapture =
		isManualCaptureEnabled && ! isAllowingManualCapture;
	// Keep the selection until the merchant saves, in case they turn manual capture back off.
	const isChecked =
		! disabledByManualCapture && enabledPaymentMethods.includes( id );

	const { status } = paymentMethodStatuses[ stripeKey ] ?? {
		status: upeCapabilityStatuses.UNREQUESTED,
		requirements: [],
	};

	if ( upeCapabilityStatuses.INACTIVE === status ) {
		return {
			isChecked,
			isActionable: false,
			chip: __( 'More information needed', 'woocommerce-payments' ),
			notice: interpolateComponents( {
				// translators: {{learnMoreLink}}: placeholders are opening and closing anchor tags.
				mixedString: __(
					'More information is needed to finish setting up this payment method. ' +
						'{{learnMoreLink}}Learn more{{/learnMoreLink}}',
					'woocommerce-payments'
				),
				components: {
					learnMoreLink: (
						// @ts-expect-error: children is provided when interpolating the component
						<ExternalLink
							title={ __(
								'Learn more about enabling payment methods',
								'woocommerce-payments'
							) }
							href={ getDocumentationUrlForDisabledPaymentMethod(
								id
							) }
						/>
					),
				},
			} ),
		};
	}

	if ( upeCapabilityStatuses.PENDING_APPROVAL === status ) {
		const paymentMethodsWithDelayedApproval: string[] = [
			PAYMENT_METHOD_IDS.ALIPAY,
			PAYMENT_METHOD_IDS.WECHAT_PAY,
		];

		return {
			isChecked,
			isActionable: false,
			chip: __( 'Approval pending', 'woocommerce-payments' ),
			notice: paymentMethodsWithDelayedApproval.includes( id )
				? interpolateComponents( {
						// translators: {{learnMoreLink}}: placeholders are opening and closing anchor tags.
						mixedString: __(
							'Your store must be live and fully functional before this payment method can be offered. Approval typically takes 2–3 days. ' +
								'{{learnMoreLink}}Learn more{{/learnMoreLink}}',
							'woocommerce-payments'
						),
						components: {
							learnMoreLink: (
								// @ts-expect-error: children is provided when interpolating the component
								<ExternalLink
									title={ __(
										'Learn more about approval delays',
										'woocommerce-payments'
									) }
									href={
										documentationTypeMap.DELAYED_APPROVAL
									}
								/>
							),
						},
					} )
				: __(
						"This payment method is pending approval. It won't be available at checkout until it's approved.",
						'woocommerce-payments'
					),
		};
	}

	if ( upeCapabilityStatuses.PENDING_VERIFICATION === status ) {
		return {
			isChecked,
			isActionable: false,
			chip: __( 'Pending verification', 'woocommerce-payments' ),
			notice: interpolateComponents( {
				mixedString: sprintf(
					// translators: %s: payment method label. {{overviewLink}}: placeholders are opening and closing anchor tags.
					__(
						"%s won't be available at checkout yet. To finish setting it up, review the required steps in {{overviewLink}}Payments overview{{/overviewLink}}.",
						'woocommerce-payments'
					),
					label
				),
				components: {
					overviewLink: (
						// eslint-disable-next-line jsx-a11y/anchor-has-content -- children injected by interpolateComponents
						<a
							href={ getAdminUrl( {
								page: 'wc-admin',
								path: '/payments/overview',
							} ) }
						/>
					),
				},
			} ),
		};
	}

	if ( upeCapabilityStatuses.REJECTED === status ) {
		return {
			isChecked,
			isActionable: false,
			chip: __( 'Rejected', 'woocommerce-payments' ),
			chipType: 'alert' as ChipType,
			notice: interpolateComponents( {
				// translators: {{contactSupportLink}}: placeholders are opening and closing anchor tags.
				mixedString: sprintf(
					__(
						'Your application to use %s has been rejected. Need help? {{contactSupportLink}}Contact support{{/contactSupportLink}}',
						'woocommerce-payments'
					),
					label
				),
				components: {
					contactSupportLink: (
						// @ts-expect-error: children is provided when interpolating the component
						<ExternalLink
							title={ __(
								'Contact Support',
								'woocommerce-payments'
							) }
							href={
								'https://woocommerce.com/my-account/contact-support/'
							}
						/>
					),
				},
			} ),
			noticeType: 'error' as const,
		};
	}

	if ( disabledByManualCapture ) {
		return {
			isChecked,
			isActionable: false,
		};
	}

	if (
		! wcpaySettings.isMultiCurrencyEnabled &&
		id !== PAYMENT_METHOD_IDS.CARD &&
		isChecked
	) {
		const currency = wcpaySettings.storeCurrency;
		if ( currencies.indexOf( currency ) < 0 ) {
			return {
				isChecked,
				isActionable: true,
				notice: getMissingCurrenciesTooltipMessage( label, currencies ),
			};
		}
	}

	return {
		isChecked,
		isActionable: true,
	};
};

export default usePaymentMethodAvailability;
