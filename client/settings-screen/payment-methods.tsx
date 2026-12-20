/**
 * External dependencies
 */
import React, { useState } from 'react';
import {
	Badge,
	ButtonLink,
	Checkbox,
	IconButton,
	Link,
	Notice,
	Popover,
	Skeleton,
	Stack,
	Tabs,
	Text,
	VisuallyHidden,
} from '@wordpress/ui';
import { info } from '@wordpress/icons';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import {
	useAmazonPayEnabledSettings,
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useGetDuplicatedPaymentMethodIds,
	useManualCapture,
	usePaymentRequestEnabledSettings,
	useSettings,
} from 'wcpay/data/settings';
import { usePmPromotions } from 'wcpay/data/pm-promotions';
import type { PmPromotion } from 'wcpay/data/pm-promotions/types';
import type { FeeStructure } from 'wcpay/types/fees';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import methodsConfiguration from 'wcpay/payment-methods-map';
import { WooIcon } from 'wcpay/payment-methods-icons';
import {
	formatMethodFeesDescription,
	formatMethodFeesTooltip,
} from 'wcpay/utils/account-fees';
import usePaymentMethodAvailability from 'wcpay/settings/payment-methods-list/use-payment-method-availability';
import ConfirmPaymentMethodActivationModal from 'wcpay/settings/payment-methods-list/activation-modal';
import {
	filterBuyNowPayLaterMethodIds,
	filterCheckoutMethodIds,
	getDuplicateNoticeMessage,
	getPaymentMethodBadgeContent,
	getPaymentMethodsSectionCopy,
	isPaymentMethodLocked,
	PaymentMethodToPluginsMap,
	useDuplicateNotice,
	usePaymentMethodActivation,
} from 'wcpay/settings/payment-methods-list/payment-method-data';
import {
	ExternalLinkRenderer,
	getAmazonPayCopy,
	getAppleGooglePayCopy,
	getLinkCopy,
	getLinkWooPayConflictMessage,
	getWooPayCopy,
	getWooPayIncompatibilityCopy,
	useLinkExpressCheckout,
	useWooPayExpressCheckout,
} from 'wcpay/settings/express-checkout/express-checkout-data';
import { CardDescription } from './card-description';

const renderWpdsExternalLink: ExternalLinkRenderer = ( href ) => (
	<Link href={ href } openInNewTab />
);

type RowSubItem = {
	label: string;
	badges?: React.ReactNode;
	description: React.ReactNode;
	icon: React.ComponentType;
	fees?: React.ReactNode;
};

type PaymentMethodRowProps = {
	id: string;
	checkboxLabel: string;
	checked: boolean;
	disabled?: boolean;
	onChange: ( checked: boolean ) => void;
	items: RowSubItem[];
	compactDescription?: boolean;
	action?: React.ReactNode;
	notices?: React.ReactNode;
	testId?: string;
};

const PaymentMethodRow = ( {
	id,
	checkboxLabel,
	checked,
	disabled = false,
	onChange,
	items,
	compactDescription = false,
	action,
	notices,
	testId,
}: PaymentMethodRowProps ) => (
	<li id={ id } className="wcpay-settings-screen__payment-method-row">
		<div className="wcpay-settings-screen__payment-method-grid">
			<div className="wcpay-settings-screen__payment-method-checkbox">
				<Checkbox
					aria-label={ checkboxLabel }
					checked={ checked }
					disabled={ disabled }
					onCheckedChange={ ( isChecked ) => onChange( isChecked ) }
					data-testid={ testId }
				/>
			</div>
			<Stack
				direction="column"
				gap="md"
				className="wcpay-settings-screen__payment-method-main"
			>
				{ items.map( ( item ) => {
					const Icon = item.icon;
					return (
						<div
							key={ item.label }
							className="wcpay-settings-screen__payment-method-item-grid"
						>
							<Stack
								direction="row"
								gap="sm"
								align="center"
								wrap="wrap"
								className="wcpay-settings-screen__payment-method-title"
							>
								<Text variant="body-md">{ item.label }</Text>
								{ item.badges }
							</Stack>
							{ item.fees && (
								<div className="wcpay-settings-screen__payment-method-fees">
									{ item.fees }
								</div>
							) }
							<Text
								variant={
									compactDescription ? 'body-sm' : 'body-md'
								}
								render={ <p /> }
								className="wcpay-settings-screen__payment-method-description wcpay-settings-screen__item-muted"
							>
								{ item.description }
							</Text>
							<div
								aria-hidden="true"
								className="wcpay-settings-screen__payment-method-icon"
							>
								<Icon />
							</div>
						</div>
					);
				} ) }
				{ action && (
					<div className="wcpay-settings-screen__payment-method-action">
						{ action }
					</div>
				) }
			</Stack>
		</div>
		{ notices && (
			<div className="wcpay-settings-screen__payment-method-notices">
				{ notices }
			</div>
		) }
	</li>
);

const FeeDetailsTrigger = ( {
	fee,
	label,
}: {
	fee: FeeStructure;
	label: string;
} ) => {
	const feeSummary = formatMethodFeesDescription( fee );
	const feeDetailsLabel = sprintf(
		/* translators: %s: payment method name, e.g. "Card". */
		__( 'Fee details for %s', 'woocommerce-payments' ),
		label
	);

	return (
		<Stack direction="row" gap="xs" align="center">
			<Text
				variant="body-md"
				className="wcpay-settings-screen__item-muted"
			>
				{ feeSummary }
			</Text>
			<Popover.Root>
				<Popover.Trigger
					render={
						<IconButton
							icon={ info }
							size="small"
							variant="minimal"
							label={ feeDetailsLabel }
						/>
					}
				/>
				<Popover.Popup className="wcpay-settings-screen__fee-popover">
					<VisuallyHidden>
						<Popover.Title>{ feeDetailsLabel }</Popover.Title>
					</VisuallyHidden>
					{ formatMethodFeesTooltip( fee ) }
				</Popover.Popup>
			</Popover.Root>
		</Stack>
	);
};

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

	const intent = badgeContent.isDiscount
		? 'stable'
		: getBadgeIntent( badgeContent.type );

	return (
		<Badge
			intent={ intent }
			infotip={ {
				popover: Popover,
				popup: (
					<Popover.Popup className="wcpay-settings-screen__fee-popover">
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

const DuplicatePaymentMethodNotice = ( {
	paymentMethod,
	gatewaysEnablingPaymentMethod,
	dismissedNotices,
	onDismiss,
}: {
	paymentMethod: string;
	gatewaysEnablingPaymentMethod: string[];
	dismissedNotices: PaymentMethodToPluginsMap;
	onDismiss: ( next: PaymentMethodToPluginsMap ) => void;
} ) => {
	const { isDismissed, handleDismiss } = useDuplicateNotice(
		paymentMethod,
		gatewaysEnablingPaymentMethod,
		dismissedNotices,
		onDismiss
	);

	if ( isDismissed ) {
		return null;
	}

	return (
		<Notice.Root intent="warning">
			<Notice.Description>
				{ getDuplicateNoticeMessage( ( href ) => (
					<Link href={ href } />
				) ) }
			</Notice.Description>
			<Notice.CloseIconButton onClick={ handleDismiss } />
		</Notice.Root>
	);
};

const StandardPaymentMethodRow = ( {
	id,
	label,
	icon,
	description,
	locked,
	compactDescription,
	duplicates,
	dismissedDuplicateNotices,
	onDismissDuplicateNotice,
	onCheckClick,
	onUncheckClick,
}: {
	id: string;
	label: string;
	icon: React.ComponentType;
	description: string;
	locked: boolean;
	compactDescription: boolean;
	duplicates: PaymentMethodToPluginsMap;
	dismissedDuplicateNotices: PaymentMethodToPluginsMap;
	onDismissDuplicateNotice: ( next: PaymentMethodToPluginsMap ) => void;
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
	const { pmPromotions = [] } = usePmPromotions();
	const badgePromotion = pmPromotions?.find(
		( promo ) => promo.payment_method === id && promo.type === 'badge'
	);
	const accountFees = wcpaySettings?.accountFees as
		Record< string, FeeStructure > | undefined;
	const isDuplicate = Object.keys( duplicates ).includes( id );

	const handleChange = ( isChecked: boolean ) => {
		if ( locked ) {
			return;
		}
		if ( isChecked ) {
			onCheckClick( id );
		} else {
			onUncheckClick( id );
		}
	};

	const badges = (
		<>
			{ chip && (
				<Badge intent={ getBadgeIntent( chipType ) }>{ chip }</Badge>
			) }
			<PromotionBadge
				id={ id }
				accountFees={ accountFees }
				badgePromotion={ badgePromotion }
			/>
		</>
	);

	let rowNotices: React.ReactNode = null;
	if ( notice ) {
		rowNotices = (
			<Notice.Root
				intent={ noticeType === 'error' ? 'error' : 'warning' }
			>
				<Notice.Description>{ notice }</Notice.Description>
			</Notice.Root>
		);
	} else if ( isDuplicate ) {
		rowNotices = (
			<DuplicatePaymentMethodNotice
				paymentMethod={ id }
				gatewaysEnablingPaymentMethod={ duplicates[ id ] }
				dismissedNotices={ dismissedDuplicateNotices }
				onDismiss={ onDismissDuplicateNotice }
			/>
		);
	}

	return (
		<PaymentMethodRow
			id={ `payment-method-${ id }` }
			checkboxLabel={ label }
			checked={ enabledMethodIds.includes( id ) }
			disabled={ ! isActionable || locked }
			onChange={ handleChange }
			compactDescription={ compactDescription }
			items={ [
				{
					label,
					badges,
					description,
					icon,
					fees: accountFees?.[ id ] ? (
						<FeeDetailsTrigger
							fee={ accountFees[ id ] }
							label={ label }
						/>
					) : undefined,
				},
			] }
			notices={ rowNotices }
		/>
	);
};

const RowsLoadingSkeleton = ( { count }: { count: number } ) => (
	<Stack
		direction="column"
		gap="lg"
		aria-busy="true"
		aria-label={ __( 'Loading payment methods', 'woocommerce-payments' ) }
	>
		{ Array.from( { length: count }, ( unused, index ) => (
			<Skeleton
				key={ index }
				className="wcpay-settings-screen__payment-method-skeleton"
			/>
		) ) }
	</Stack>
);

const PaymentMethodsRows = ( {
	methodIds,
	compactDescription = false,
	duplicates,
	dismissedDuplicateNotices,
	onDismissDuplicateNotice,
}: {
	methodIds: string[];
	compactDescription?: boolean;
	duplicates: PaymentMethodToPluginsMap;
	dismissedDuplicateNotices: PaymentMethodToPluginsMap;
	onDismissDuplicateNotice: ( next: PaymentMethodToPluginsMap ) => void;
} ) => {
	const { isLoading } = useSettings();
	const [ enabledMethodIds ] = useEnabledPaymentMethodIds();
	const {
		activationModalParams,
		closeActivationModal,
		completeActivation,
		handleCheckClick,
		handleUncheckClick,
	} = usePaymentMethodActivation();

	if ( isLoading ) {
		return (
			<RowsLoadingSkeleton
				count={ Math.min( methodIds.length || 3, 5 ) }
			/>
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
					( { id, label, icon, description } ) => (
						<StandardPaymentMethodRow
							key={ id }
							id={ id }
							label={ label }
							icon={ icon }
							description={ description }
							locked={ isPaymentMethodLocked(
								id,
								enabledMethodIds
							) }
							compactDescription={ compactDescription }
							duplicates={ duplicates }
							dismissedDuplicateNotices={
								dismissedDuplicateNotices
							}
							onDismissDuplicateNotice={
								onDismissDuplicateNotice
							}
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

const LinkWooPayConflictAlert = () => (
	<Notice.Root intent="warning">
		<Notice.Description>
			{ getLinkWooPayConflictMessage() }
		</Notice.Description>
	</Notice.Root>
);

const WooPayRow = () => {
	const {
		isWooPayEnabled,
		updateIsWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		isCheckboxDisabled,
		showIncompatibilityNotice,
	} = useWooPayExpressCheckout();

	if ( ! wcpaySettings?.featureFlags?.woopay ) {
		return null;
	}

	const copy = getWooPayCopy( isWooPayEnabled, renderWpdsExternalLink );
	const incompatibilityCopy = getWooPayIncompatibilityCopy(
		renderWpdsExternalLink
	);

	const notices =
		isConflicting || isStripeLinkEnabled || showIncompatibilityNotice ? (
			<Stack direction="column" gap="sm">
				{ isConflicting && <LinkWooPayConflictAlert /> }
				{ isStripeLinkEnabled && ! isConflicting && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ copy.disableLinkNotice }
						</Notice.Description>
					</Notice.Root>
				) }
				{ showIncompatibilityNotice && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ incompatibilityCopy.message }{ ' ' }
							{ incompatibilityCopy.learnMoreLink }
						</Notice.Description>
					</Notice.Root>
				) }
			</Stack>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-woopay"
			checkboxLabel={ copy.label }
			checked={ isWooPayEnabled }
			disabled={ isCheckboxDisabled }
			onChange={ updateIsWooPayEnabled }
			testId="woopay-toggle"
			items={ [
				{
					label: copy.label,
					description: copy.description,
					icon: WooIcon,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={ notices }
		/>
	);
};

const AppleGooglePayRow = ( {
	duplicates,
	dismissedDuplicateNotices,
	onDismissDuplicateNotice,
}: {
	duplicates: PaymentMethodToPluginsMap;
	dismissedDuplicateNotices: PaymentMethodToPluginsMap;
	onDismissDuplicateNotice: ( next: PaymentMethodToPluginsMap ) => void;
} ) => {
	const id = 'apple_pay_google_pay';
	const [ isPaymentRequestEnabled, updateIsPaymentRequestEnabled ] =
		usePaymentRequestEnabledSettings();
	const isDuplicate = Object.keys( duplicates ).includes( id );
	const copy = getAppleGooglePayCopy(
		isPaymentRequestEnabled,
		renderWpdsExternalLink
	);

	return (
		<PaymentMethodRow
			id="express-checkouts-apple-google-pay"
			checkboxLabel={ copy.checkboxLabel }
			checked={ isPaymentRequestEnabled }
			onChange={ updateIsPaymentRequestEnabled }
			items={ [
				{
					label: methodsConfiguration.apple_pay.label,
					icon: methodsConfiguration.apple_pay.icon,
					description: copy.applePayDescription,
				},
				{
					label: methodsConfiguration.google_pay.label,
					icon: methodsConfiguration.google_pay.icon,
					description: copy.googlePayDescription,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={
				isDuplicate ? (
					<DuplicatePaymentMethodNotice
						paymentMethod={ id }
						gatewaysEnablingPaymentMethod={ duplicates[ id ] }
						dismissedNotices={ dismissedDuplicateNotices }
						onDismiss={ onDismissDuplicateNotice }
					/>
				) : undefined
			}
		/>
	);
};

const LinkRow = () => {
	const {
		displayLinkPaymentMethod,
		isWooPayEnabled,
		isStripeLinkEnabled,
		isConflicting,
		isCheckboxDisabled,
		updateStripeLinkCheckout,
	} = useLinkExpressCheckout();

	if ( ! displayLinkPaymentMethod ) {
		return null;
	}

	const copy = getLinkCopy( isStripeLinkEnabled, renderWpdsExternalLink );
	const notices =
		isConflicting || isWooPayEnabled ? (
			<>
				{ isConflicting && <LinkWooPayConflictAlert /> }
				{ isWooPayEnabled && ! isConflicting && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ copy.disableWooPayNotice }
						</Notice.Description>
					</Notice.Root>
				) }
			</>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-link"
			checkboxLabel={ methodsConfiguration.link.label }
			checked={ isStripeLinkEnabled }
			disabled={ isCheckboxDisabled }
			onChange={ updateStripeLinkCheckout }
			items={ [
				{
					label: methodsConfiguration.link.label,
					icon: methodsConfiguration.link.icon,
					description: copy.description,
				},
			] }
			action={
				<ButtonLink
					variant="outline"
					href={ copy.readMoreUrl }
					openInNewTab
				>
					{ copy.readMoreLabel }
				</ButtonLink>
			}
			notices={ notices }
		/>
	);
};

const AmazonPayRow = () => {
	const [ isAmazonPayEnabled, updateIsAmazonPayEnabled ] =
		useAmazonPayEnabledSettings();
	const { icon: AmazonPayIcon, label } = methodsConfiguration.amazon_pay;
	const {
		isActionable,
		notice,
		noticeType = 'warning',
	} = usePaymentMethodAvailability( 'amazon_pay' );
	const copy = getAmazonPayCopy( renderWpdsExternalLink );

	return (
		<PaymentMethodRow
			id="express-checkouts-amazon-pay"
			checkboxLabel={ label }
			checked={ isAmazonPayEnabled }
			disabled={ ! isActionable }
			onChange={ updateIsAmazonPayEnabled }
			items={ [
				{
					label,
					icon: AmazonPayIcon,
					description: copy.description,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={
				notice ? (
					<Notice.Root
						intent={ noticeType === 'error' ? 'error' : 'warning' }
					>
						<Notice.Description>{ notice }</Notice.Description>
					</Notice.Root>
				) : undefined
			}
		/>
	);
};

/** The payment method, buy now pay later and express checkout lists, built with @wordpress/ui. */
export const PaymentMethodsTabs = () => {
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();
	const [ isManualCaptureEnabled ] = useManualCapture();
	const [ isManualCaptureNoticeDismissed, setManualCaptureNoticeDismissed ] =
		useState( false );
	const [ dismissedDuplicateNotices, setDismissedDuplicateNotices ] =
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

	const tabs = [
		{ name: 'checkout', title: sectionCopy.checkoutTitle },
		...( hasBuyNowPayLater
			? [
					{
						name: 'buy-now-pay-later',
						title: sectionCopy.buyNowPayLaterTitle,
					},
				]
			: [] ),
		{
			name: 'express-checkouts',
			title: __( 'Express checkouts', 'woocommerce-payments' ),
		},
	];

	return (
		<Tabs.Root
			defaultValue="checkout"
			render={ <Stack direction="column" gap="lg" /> }
		>
			<Tabs.List
				aria-label={ __( 'Payment methods', 'woocommerce-payments' ) }
			>
				{ tabs.map( ( tab ) => (
					<Tabs.Tab key={ tab.name } value={ tab.name }>
						{ tab.title }
					</Tabs.Tab>
				) ) }
			</Tabs.List>
			<Tabs.Panel value="checkout">
				<Notice.List>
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
								<Notice.Root intent="warning">
									<Notice.Description>
										{ sectionCopy.manualCaptureNotice }
									</Notice.Description>
									<Notice.CloseIconButton
										onClick={ () =>
											setManualCaptureNoticeDismissed(
												true
											)
										}
									/>
								</Notice.Root>
							) }
						<PaymentMethodsRows
							methodIds={ checkoutMethodIds }
							compactDescription
							duplicates={ duplicates }
							dismissedDuplicateNotices={
								dismissedDuplicateNotices
							}
							onDismissDuplicateNotice={
								setDismissedDuplicateNotices
							}
						/>
					</Stack>
				</Notice.List>
			</Tabs.Panel>
			{ hasBuyNowPayLater && (
				<Tabs.Panel value="buy-now-pay-later">
					<Stack direction="column" gap="md">
						<CardDescription
							text={ sectionCopy.buyNowPayLaterDescription }
							link={ {
								href: sectionCopy.buyNowPayLaterDocsUrl,
								label: sectionCopy.learnMoreLabel,
							} }
						/>
						<PaymentMethodsRows
							methodIds={ buyNowPayLaterMethodIds }
							duplicates={ duplicates }
							dismissedDuplicateNotices={
								dismissedDuplicateNotices
							}
							onDismissDuplicateNotice={
								setDismissedDuplicateNotices
							}
						/>
					</Stack>
				</Tabs.Panel>
			) }
			<Tabs.Panel value="express-checkouts">
				<Stack direction="column" gap="md">
					<CardDescription
						text={ __(
							'Let your customers use their favorite express payment methods and digital wallets ' +
								'for faster, more secure checkouts across different parts of your store.',
							'woocommerce-payments'
						) }
						link={ {
							href: 'https://woocommerce.com/document/woopayments/settings-guide/#express-checkouts',
							label: sectionCopy.learnMoreLabel,
						} }
					/>
					{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles -- Safari removes list semantics when list-style is none. */ }
					<ul
						role="list"
						className="wcpay-settings-screen__payment-methods-list"
					>
						<WooPayRow />
						<AppleGooglePayRow
							duplicates={ duplicates }
							dismissedDuplicateNotices={
								dismissedDuplicateNotices
							}
							onDismissDuplicateNotice={
								setDismissedDuplicateNotices
							}
						/>
						<LinkRow />
						{ showAmazonPay && <AmazonPayRow /> }
					</ul>
				</Stack>
			</Tabs.Panel>
		</Tabs.Root>
	);
};
