/**
 * External dependencies
 */
import React, { useState } from 'react';
import {
	Badge,
	Link,
	Notice,
	Popover,
	Skeleton,
	Stack,
	Tabs,
	VisuallyHidden,
} from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useGetDuplicatedPaymentMethodIds,
	useManualCapture,
	useSettings,
} from 'wcpay/data/settings';
import { usePmPromotions } from 'wcpay/data/pm-promotions';
import type { PmPromotion } from 'wcpay/data/pm-promotions/types';
import type { FeeStructure } from 'wcpay/types/fees';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import methodsConfiguration from 'wcpay/payment-methods-map';
import {
	getKlarnaAutoEnablementNoticeMessage,
	useKlarnaAutoEnablementNotice,
} from 'promotions/klarna-auto-enablement/hooks';
import usePaymentMethodAvailability from 'wcpay/settings/payment-methods-list/use-payment-method-availability';
import ConfirmPaymentMethodActivationModal from 'wcpay/settings/payment-methods-list/activation-modal';
import {
	filterBuyNowPayLaterMethodIds,
	filterCheckoutMethodIds,
	getPaymentMethodBadgeContent,
	getPaymentMethodsSectionCopy,
	handlePaymentMethodToggle,
	isPaymentMethodLocked,
	PaymentMethodToPluginsMap,
	usePaymentMethodActivation,
} from 'wcpay/settings/payment-methods-list/payment-method-data';
import { CardDescription } from './card-description';
import FeeDetailsPopover from './fee-details-popover';
import {
	DuplicateNoticesContext,
	PaymentMethodRow,
	StatusNotice,
	useDuplicatePaymentMethodNotice,
} from './payment-method-row';
import {
	AmazonPayRow,
	AppleGooglePayRow,
	LinkRow,
	WooPayRow,
} from './express-checkout-rows';

const getBadgeIntent = (
	type?: string
): 'high' | 'medium' | 'stable' | 'informational' => {
	switch ( type ) {
		case 'alert':
			return 'high';
		case 'success':
			return 'stable';
		case 'primary':
			return 'informational';
		default:
			return 'medium';
	}
};

const PromotionBadge = ( {
	accountFees,
	id,
	badgePromotion,
}: {
	accountFees?: Record< string, FeeStructure >;
	id: string;
	badgePromotion?: PmPromotion;
} ) => {
	const badgeContent = getPaymentMethodBadgeContent(
		id,
		accountFees,
		badgePromotion
	);
	if ( ! badgeContent ) {
		return null;
	}

	return (
		<Badge
			intent={
				badgeContent.isDiscount
					? 'stable'
					: getBadgeIntent( badgeContent.type )
			}
			infotip={ {
				popover: Popover,
				popup: (
					<Popover.Popup className="wcpay-settings-screen__promotion-popover">
						<VisuallyHidden>
							<Popover.Title>
								{ badgeContent.tooltipLabel }
							</Popover.Title>
						</VisuallyHidden>
						<Stack direction="column" gap="xs">
							<Popover.Description>
								{ badgeContent.tooltip }
							</Popover.Description>
							{ badgeContent.tcUrl && (
								<Link href={ badgeContent.tcUrl } openInNewTab>
									{ badgeContent.tcLabel ||
										__(
											'See terms',
											'woocommerce-payments'
										) }
								</Link>
							) }
						</Stack>
					</Popover.Popup>
				),
			} }
		>
			{ badgeContent.message }
		</Badge>
	);
};

const StandardPaymentMethodRow = ( {
	id,
	label,
	icon,
	description,
	compactDescription,
	onCheckClick,
	onUncheckClick,
}: {
	id: string;
	label: string;
	icon: React.ComponentType;
	description: string;
	compactDescription: boolean;
	onCheckClick: ( id: string ) => void;
	onUncheckClick: ( id: string ) => void;
} ) => {
	const {
		isActionable,
		chip,
		chipType = 'warning',
		notice,
		noticeType = 'warning',
	} = usePaymentMethodAvailability( id );
	const [ enabledMethodIds ] = useEnabledPaymentMethodIds();
	const locked = isPaymentMethodLocked( id, enabledMethodIds );
	const { pmPromotions = [] } = usePmPromotions();
	const badgePromotion = pmPromotions?.find(
		( promo ) => promo.payment_method === id && promo.type === 'badge'
	);
	const accountFees = wcpaySettings?.accountFees as
		Record< string, FeeStructure > | undefined;
	const duplicateNotice = useDuplicatePaymentMethodNotice( id );
	const { notice: klarnaAutoNotice, dismiss: dismissKlarnaAutoNotice } =
		useKlarnaAutoEnablementNotice();

	const handleChange = ( isChecked: boolean ) =>
		handlePaymentMethodToggle(
			id,
			isChecked,
			locked,
			onCheckClick,
			onUncheckClick
		);

	const statusNotice = notice ? (
		<StatusNotice intent={ noticeType === 'error' ? 'error' : 'warning' }>
			{ notice }
		</StatusNotice>
	) : (
		duplicateNotice
	);

	const klarnaNotice =
		id === PAYMENT_METHOD_IDS.KLARNA && klarnaAutoNotice ? (
			<StatusNotice intent="info" onDismiss={ dismissKlarnaAutoNotice }>
				{ getKlarnaAutoEnablementNoticeMessage(
					klarnaAutoNotice.pluginVersion
				) }
			</StatusNotice>
		) : null;

	const rowNotices =
		statusNotice || klarnaNotice ? (
			<Stack direction="column" gap="sm">
				{ statusNotice }
				{ klarnaNotice }
			</Stack>
		) : null;

	return (
		<PaymentMethodRow
			id={ `payment-method-${ id }` }
			checked={ enabledMethodIds.includes( id ) }
			disabled={ ! isActionable || locked }
			onChange={ handleChange }
			compactDescription={ compactDescription }
			items={ [
				{
					label,
					badges: (
						<>
							{ chip && (
								<Badge intent={ getBadgeIntent( chipType ) }>
									{ chip }
								</Badge>
							) }
							<PromotionBadge
								id={ id }
								accountFees={ accountFees }
								badgePromotion={ badgePromotion }
							/>
						</>
					),
					description,
					icon,
					fees: accountFees?.[ id ] ? (
						<FeeDetailsPopover
							fees={ accountFees[ id ] }
							methodLabel={ label }
						/>
					) : undefined,
				},
			] }
			notices={ rowNotices }
		/>
	);
};

const PaymentMethodsRows = ( {
	methodIds,
	compactDescription = false,
}: {
	methodIds: string[];
	compactDescription?: boolean;
} ) => {
	const { isLoading } = useSettings();
	const {
		activationModalParams,
		closeActivationModal,
		completeActivation,
		handleCheckClick,
		handleUncheckClick,
	} = usePaymentMethodActivation();

	if ( isLoading ) {
		return (
			<Stack
				direction="column"
				gap="lg"
				aria-busy="true"
				aria-label={ __(
					'Loading payment methods',
					'woocommerce-payments'
				) }
			>
				{ Array.from(
					{ length: Math.min( methodIds.length || 3, 5 ) },
					( unused, index ) => (
						<Skeleton
							key={ index }
							className="wcpay-settings-screen__payment-method-skeleton"
						/>
					)
				) }
			</Stack>
		);
	}

	const availableMethods = methodIds
		.map( ( methodId ) => methodsConfiguration[ methodId ] )
		.filter( Boolean );

	return (
		<>
			{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles -- Safari removes list semantics when list-style is none. */ }
			<ul
				role="list"
				className="wcpay-settings-screen__payment-methods-list"
			>
				{ availableMethods.map(
					( { id, label, icon, squareIcon, description } ) => (
						<StandardPaymentMethodRow
							key={ id }
							id={ id }
							label={ label }
							icon={ squareIcon ?? icon }
							description={ description }
							compactDescription={ compactDescription }
							onCheckClick={ handleCheckClick }
							onUncheckClick={ handleUncheckClick }
						/>
					)
				) }
			</ul>
			{ activationModalParams && (
				<ConfirmPaymentMethodActivationModal
					onClose={ closeActivationModal }
					onConfirmClose={ () =>
						completeActivation( activationModalParams.id )
					}
					requirements={ activationModalParams.requirements }
					paymentMethod={ activationModalParams.id }
				/>
			) }
		</>
	);
};

export const PaymentMethodsTabs = ( {
	handleLinkClick,
}: {
	handleLinkClick?: React.MouseEventHandler< HTMLDivElement >;
} = {} ) => {
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();
	const [ isManualCaptureEnabled ] = useManualCapture();
	const [ isManualCaptureNoticeDismissed, setManualCaptureNoticeDismissed ] =
		useState( false );
	const [ dismissedNotices, setDismissedNotices ] =
		useState< PaymentMethodToPluginsMap >(
			() => wcpaySettings?.dismissedDuplicateNotices || {}
		);
	const duplicates = useGetDuplicatedPaymentMethodIds();
	const sectionCopy = getPaymentMethodsSectionCopy();

	const checkoutMethodIds = filterCheckoutMethodIds(
		availablePaymentMethodIds
	);
	const buyNowPayLaterMethodIds = filterBuyNowPayLaterMethodIds(
		availablePaymentMethodIds
	);
	const hasBuyNowPayLater = buyNowPayLaterMethodIds.length > 0;
	const showAmazonPay =
		Boolean( wcpaySettings?.featureFlags?.amazonPay ) &&
		availablePaymentMethodIds.includes( PAYMENT_METHOD_IDS.AMAZON_PAY );

	return (
		<DuplicateNoticesContext.Provider
			value={ {
				duplicates,
				dismissedNotices,
				onDismiss: setDismissedNotices,
			} }
		>
			<Notice.List>
				<Tabs.Root
					defaultValue="checkout"
					render={ <Stack direction="column" gap="lg" /> }
				>
					<Tabs.List
						aria-label={ __(
							'Payment methods',
							'woocommerce-payments'
						) }
					>
						<Tabs.Tab value="checkout">
							{ sectionCopy.checkoutTitle }
						</Tabs.Tab>
						{ hasBuyNowPayLater && (
							<Tabs.Tab value="buy-now-pay-later">
								{ sectionCopy.buyNowPayLaterTitle }
							</Tabs.Tab>
						) }
						<Tabs.Tab value="express-checkouts">
							{ sectionCopy.expressCheckoutsTitle }
						</Tabs.Tab>
					</Tabs.List>
					<Tabs.Panel value="checkout">
						<Stack direction="column" gap="md">
							<CardDescription
								text={ sectionCopy.checkoutDescription }
								link={ {
									href: 'https://woocommerce.com/document/woopayments/fees/',
									label: __(
										'Learn about WooPayments fees in your country',
										'woocommerce-payments'
									),
								} }
							/>
							{ isManualCaptureEnabled &&
								! isManualCaptureNoticeDismissed && (
									<StatusNotice
										onDismiss={ () =>
											setManualCaptureNoticeDismissed(
												true
											)
										}
									>
										{ sectionCopy.manualCaptureNotice }
									</StatusNotice>
								) }
							<PaymentMethodsRows
								methodIds={ checkoutMethodIds }
								compactDescription
							/>
						</Stack>
					</Tabs.Panel>
					{ hasBuyNowPayLater && (
						<Tabs.Panel value="buy-now-pay-later">
							<Stack direction="column" gap="md">
								<CardDescription
									text={
										sectionCopy.buyNowPayLaterDescription
									}
									link={ {
										href: sectionCopy.buyNowPayLaterDocsUrl,
										label: sectionCopy.learnMoreLabel,
									} }
								/>
								<PaymentMethodsRows
									methodIds={ buyNowPayLaterMethodIds }
								/>
							</Stack>
						</Tabs.Panel>
					) }
					<Tabs.Panel value="express-checkouts">
						<Stack direction="column" gap="md">
							<CardDescription
								text={ sectionCopy.expressCheckoutsDescription }
								link={ {
									href: sectionCopy.expressCheckoutsDocsUrl,
									label: sectionCopy.learnMoreLabel,
								} }
							/>
							{ /* eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions -- Delegates clicks from the Customize links inside Express checkouts. */ }
							<div onClick={ handleLinkClick }>
								{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles -- Safari removes list semantics when list-style is none. */ }
								<ul
									role="list"
									className="wcpay-settings-screen__payment-methods-list"
								>
									<WooPayRow />
									<AppleGooglePayRow />
									<LinkRow />
									{ showAmazonPay && <AmazonPayRow /> }
								</ul>
							</div>
						</Stack>
					</Tabs.Panel>
				</Tabs.Root>
			</Notice.List>
		</DuplicateNoticesContext.Provider>
	);
};
