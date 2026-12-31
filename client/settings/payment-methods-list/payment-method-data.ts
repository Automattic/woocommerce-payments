/**
 * External dependencies
 */
import type React from 'react';
import { useCallback, useState } from 'react';
import { __ } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import {
	useGetPaymentMethodStatuses,
	useSelectedPaymentMethod,
	useUnselectedPaymentMethod,
} from 'wcpay/data/settings';
import { saveOption } from 'wcpay/data/settings/actions';
import type { PmPromotion } from 'wcpay/data/pm-promotions/types';
import type { FeeStructure } from 'wcpay/types/fees';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import { upeCapabilityStatuses } from 'wcpay/settings/constants';
import methodsConfiguration from 'wcpay/payment-methods-map';
import {
	getDiscountBadgeText,
	getDiscountTooltipText,
} from 'wcpay/utils/account-fees';
import { getAdminUrl } from 'wcpay/utils';
import { dismissKlarnaAutoEnablementNotices } from 'promotions/klarna-auto-enablement/hooks';

export type PaymentMethodToPluginsMap = { [ key: string ]: string[] };

export interface PaymentMethodBadgeContent {
	isDiscount: boolean;
	message: string;
	tooltip: string;
	tooltipLabel: string;
	tcUrl?: string;
	tcLabel?: string;
	type?: PmPromotion[ 'badge_type' ];
}

export const filterCheckoutMethodIds = (
	availablePaymentMethodIds: string[]
): string[] =>
	availablePaymentMethodIds
		.filter(
			( id ) =>
				methodsConfiguration[ id ] &&
				! methodsConfiguration[ id ].allows_pay_later &&
				// Methods displayed in the Express Checkout section.
				PAYMENT_METHOD_IDS.AMAZON_PAY !== id &&
				PAYMENT_METHOD_IDS.LINK !== id &&
				PAYMENT_METHOD_IDS.APPLE_PAY !== id &&
				PAYMENT_METHOD_IDS.GOOGLE_PAY !== id
		)
		.reduce< string[] >( ( acc, methodId ) => {
			// Ensure card is at the top of the list.
			if ( methodId === PAYMENT_METHOD_IDS.CARD ) {
				return [ methodId, ...acc ];
			}
			return [ ...acc, methodId ];
		}, [] );

export const filterBuyNowPayLaterMethodIds = (
	availablePaymentMethodIds: string[]
): string[] =>
	availablePaymentMethodIds.filter(
		( id ) => methodsConfiguration[ id ]?.allows_pay_later
	);

export const isPaymentMethodLocked = (
	id: string,
	enabledMethodIds: string[]
): boolean =>
	PAYMENT_METHOD_IDS.CARD === id &&
	enabledMethodIds.includes( PAYMENT_METHOD_IDS.CARD );

export const handlePaymentMethodToggle = (
	id: string,
	checked: boolean,
	locked: boolean,
	onCheckClick: ( id: string ) => void,
	onUncheckClick: ( id: string ) => void
): void => {
	if ( locked ) {
		return;
	}
	if ( checked ) {
		onCheckClick( id );
		return;
	}
	// Unticking Klarna shows the merchant has seen that it was turned on automatically, so it dismisses the
	// notices for good, even if the form is never saved; whatever they choose next is their own decision.
	if ( id === PAYMENT_METHOD_IDS.KLARNA ) {
		dismissKlarnaAutoEnablementNotices();
	}
	onUncheckClick( id );
};

export const usePaymentMethodActivation = () => {
	const paymentMethodStatuses = useGetPaymentMethodStatuses();
	const [ , updateSelectedPaymentMethod ] = useSelectedPaymentMethod() as [
		string[],
		( id: string ) => void,
	];
	const [ , updateUnselectedPaymentMethod ] =
		useUnselectedPaymentMethod() as [ string[], ( id: string ) => void ];
	const [ activationModalParams, setActivationModalParams ] = useState< {
		id: string;
		requirements: string[];
	} | null >( null );

	const completeActivation = ( itemId: string ) => {
		updateSelectedPaymentMethod( itemId );
		setActivationModalParams( null );
	};

	const handleCheckClick = ( itemId: string ) => {
		const stripeKey = methodsConfiguration[ itemId ]?.stripe_key;
		const statusEntry = paymentMethodStatuses?.[ stripeKey ];
		const status = statusEntry?.status ?? upeCapabilityStatuses.UNREQUESTED;
		const requirements = statusEntry?.requirements ?? [];

		if (
			status === upeCapabilityStatuses.UNREQUESTED &&
			requirements.length > 0
		) {
			setActivationModalParams( { id: itemId, requirements } );
		} else {
			completeActivation( itemId );
		}
	};

	const closeActivationModal = () => setActivationModalParams( null );

	return {
		activationModalParams,
		closeActivationModal,
		completeActivation,
		handleCheckClick,
		handleUncheckClick: updateUnselectedPaymentMethod,
	};
};

export const getPaymentMethodBadgeContent = (
	id: string,
	accountFees?: Record< string, FeeStructure >,
	badgePromotion?: PmPromotion
): PaymentMethodBadgeContent | null => {
	const discountFee = accountFees?.[ id ]?.discount?.[ 0 ];
	if ( discountFee?.discount ) {
		return {
			isDiscount: true,
			message: getDiscountBadgeText( discountFee ),
			tooltip: getDiscountTooltipText( discountFee ),
			tooltipLabel: __( 'Discount details', 'woocommerce-payments' ),
		};
	}

	if ( badgePromotion ) {
		return {
			isDiscount: false,
			message: badgePromotion.title,
			tooltip: badgePromotion.description,
			tooltipLabel: __( 'Promotion details', 'woocommerce-payments' ),
			tcUrl: badgePromotion.tc_url,
			tcLabel: badgePromotion.tc_label,
			type: badgePromotion.badge_type,
		};
	}

	return null;
};

export const useDuplicateNotice = (
	paymentMethod: string,
	gatewaysEnablingPaymentMethod: string[],
	dismissedNotices: PaymentMethodToPluginsMap,
	onDismiss: ( notices: PaymentMethodToPluginsMap ) => void
) => {
	const handleDismiss = useCallback( () => {
		const updatedNotices: PaymentMethodToPluginsMap = {
			...dismissedNotices,
		};
		if ( Array.isArray( updatedNotices[ paymentMethod ] ) ) {
			updatedNotices[ paymentMethod ] = [
				...new Set( [
					...updatedNotices[ paymentMethod ],
					...gatewaysEnablingPaymentMethod,
				] ),
			];
		} else {
			updatedNotices[ paymentMethod ] = gatewaysEnablingPaymentMethod;
		}

		onDismiss( updatedNotices );
		void saveOption(
			'wcpay_duplicate_payment_method_notices_dismissed',
			updatedNotices
		);
		wcpaySettings.dismissedDuplicateNotices = updatedNotices;
	}, [
		paymentMethod,
		gatewaysEnablingPaymentMethod,
		dismissedNotices,
		onDismiss,
	] );

	const existing = dismissedNotices?.[ paymentMethod ];
	const isDismissed =
		Array.isArray( existing ) &&
		gatewaysEnablingPaymentMethod.every( ( gateway ) =>
			existing.includes( gateway )
		);

	return { isDismissed, handleDismiss };
};

export const getDuplicateNoticeMessage = (
	renderLink: ( href: string ) => React.ReactElement
) =>
	interpolateComponents( {
		mixedString: __(
			'This payment method is enabled by other extensions. {{reviewExtensions}}Review extensions{{/reviewExtensions}} to improve the shopper experience.',
			'woocommerce-payments'
		),
		components: {
			reviewExtensions: renderLink(
				getAdminUrl( {
					page: 'wc-settings',
					tab: 'checkout',
				} )
			),
		},
	} );

export const getPaymentMethodsSectionCopy = () => ( {
	checkoutTitle: __(
		'Payments accepted on checkout',
		'woocommerce-payments'
	),
	checkoutDescription: __(
		'Add and edit payments available to customers at checkout. ' +
			'Based on their device type, location, and purchase history, ' +
			'your customers will only see the most relevant payment methods.',
		'woocommerce-payments'
	),
	manualCaptureNotice: __(
		'Manual capture is enabled, so any payment methods that ' +
			"don't support it have been automatically disabled.",
		'woocommerce-payments'
	),
	buyNowPayLaterTitle: __( 'Buy now, pay later', 'woocommerce-payments' ),
	buyNowPayLaterDescription: __(
		'Boost sales by offering customers additional buying power and flexible payment options.',
		'woocommerce-payments'
	),
	buyNowPayLaterDocsUrl:
		'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/',
	expressCheckoutsTitle: __( 'Express checkouts', 'woocommerce-payments' ),
	expressCheckoutsDescription: __(
		'Let your customers use their favorite express payment methods and digital wallets ' +
			'for faster, more secure checkouts across different parts of your store.',
		'woocommerce-payments'
	),
	expressCheckoutsDocsUrl:
		'https://woocommerce.com/document/woopayments/settings-guide/#express-checkouts',
	learnMoreLabel: __( 'Learn more', 'woocommerce-payments' ),
} );
