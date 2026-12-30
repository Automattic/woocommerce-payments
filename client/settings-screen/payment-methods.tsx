/**
 * External dependencies
 */
import React, { createContext, useContext, useState } from 'react';
import {
	Badge,
	ButtonLink,
	Link,
	Notice,
	Popover,
	Skeleton,
	Stack,
	Switch,
	Tabs,
	Text,
	VisuallyHidden,
} from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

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
import { WooSquareIcon } from 'wcpay/payment-methods-icons';
import KlarnaAutoEnablementMethodNotice from 'promotions/klarna-auto-enablement/method-notice';
import { dismissKlarnaAutoEnablementNotices } from 'promotions/klarna-auto-enablement/hooks';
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
import FeeDetailsPopover from './fee-details-popover';

const renderWpdsExternalLink: ExternalLinkRenderer = ( href ) => (
	<Link href={ href } openInNewTab />
);

type DuplicateNoticesState = {
	duplicates: PaymentMethodToPluginsMap;
	dismissedNotices: PaymentMethodToPluginsMap;
	onDismiss: ( next: PaymentMethodToPluginsMap ) => void;
};

const DuplicateNoticesContext = createContext< DuplicateNoticesState >( {
	duplicates: {},
	dismissedNotices: {},
	onDismiss: () => undefined,
} );

const StatusNotice = ( {
	intent = 'warning',
	onDismiss,
	children,
}: {
	intent?: 'warning' | 'error';
	onDismiss?: () => void;
	children: React.ReactNode;
} ) => (
	<Notice.Root intent={ intent }>
		<Notice.Description>{ children }</Notice.Description>
		{ onDismiss && <Notice.CloseIconButton onClick={ onDismiss } /> }
	</Notice.Root>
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
	toggleLabel?: string;
	checked: boolean;
	disabled?: boolean;
	onChange: ( checked: boolean ) => void;
	item?: RowSubItem;
	items?: RowSubItem[];
	compactDescription?: boolean;
	action?: React.ReactNode;
	notices?: React.ReactNode;
	testId?: string;
};

const PaymentMethodRow = ( {
	id,
	toggleLabel,
	checked,
	disabled = false,
	onChange,
	item,
	items,
	compactDescription = false,
	action,
	notices,
	testId,
}: PaymentMethodRowProps ) => {
	const rowItems = items ?? ( item ? [ item ] : [] );

	return (
		<li id={ id } className="wcpay-settings-screen__payment-method-row">
			<div className="wcpay-settings-screen__payment-method-grid">
				<div className="wcpay-settings-screen__payment-method-toggle">
					<Switch
						aria-label={ toggleLabel ?? rowItems[ 0 ]?.label }
						checked={ checked }
						disabled={ disabled }
						onCheckedChange={ ( isChecked ) =>
							onChange( isChecked )
						}
						data-testid={ testId }
					/>
				</div>
				<Stack
					direction="column"
					gap="md"
					className="wcpay-settings-screen__payment-method-main"
				>
					{ rowItems.map( ( subItem ) => {
						const Icon = subItem.icon;
						return (
							<div
								key={ subItem.label }
								className="wcpay-settings-screen__payment-method-item-grid"
							>
								<Stack
									direction="row"
									gap="sm"
									align="center"
									wrap="wrap"
									className="wcpay-settings-screen__payment-method-title"
								>
									<Text variant="body-md">
										{ subItem.label }
									</Text>
									{ subItem.badges }
								</Stack>
								{ subItem.fees && (
									<div className="wcpay-settings-screen__payment-method-fees">
										{ subItem.fees }
									</div>
								) }
								<Text
									variant={
										compactDescription
											? 'body-sm'
											: 'body-md'
									}
									render={ <p /> }
									className="wcpay-settings-screen__payment-method-description wcpay-settings-screen__item-muted"
								>
									{ subItem.description }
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

const DuplicatePaymentMethodNotice = ( {
	paymentMethod,
}: {
	paymentMethod: string;
} ) => {
	const { duplicates, dismissedNotices, onDismiss } = useContext(
		DuplicateNoticesContext
	);
	const gateways = duplicates[ paymentMethod ];
	const { isDismissed, handleDismiss } = useDuplicateNotice(
		paymentMethod,
		gateways ?? [],
		dismissedNotices,
		onDismiss
	);

	if ( ! gateways || isDismissed ) {
		return null;
	}

	return (
		<StatusNotice onDismiss={ handleDismiss }>
			{ getDuplicateNoticeMessage( ( href ) => (
				<Link href={ href } />
			) ) }
		</StatusNotice>
	);
};

const StandardPaymentMethodRow = ( {
	id,
	label,
	icon,
	description,
	locked,
	compactDescription,
	onCheckClick,
	onUncheckClick,
}: {
	id: string;
	label: string;
	icon: React.ComponentType;
	description: string;
	locked: boolean;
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
	const { pmPromotions = [] } = usePmPromotions();
	const badgePromotion = pmPromotions?.find(
		( promo ) => promo.payment_method === id && promo.type === 'badge'
	);
	const accountFees = wcpaySettings?.accountFees as
		Record< string, FeeStructure > | undefined;
	const { duplicates } = useContext( DuplicateNoticesContext );

	const handleChange = ( isChecked: boolean ) => {
		if ( locked ) {
			return;
		}
		if ( isChecked ) {
			onCheckClick( id );
		} else {
			// Unticking Klarna shows the merchant has seen that it was turned on automatically, so it dismisses the
			// notices for good, even if the form is never saved; whatever they choose next is their own decision.
			if ( id === PAYMENT_METHOD_IDS.KLARNA ) {
				dismissKlarnaAutoEnablementNotices();
			}
			onUncheckClick( id );
		}
	};

	let statusNotice: React.ReactNode = null;
	if ( notice ) {
		statusNotice = (
			<StatusNotice
				intent={ noticeType === 'error' ? 'error' : 'warning' }
			>
				{ notice }
			</StatusNotice>
		);
	} else if ( duplicates[ id ] ) {
		statusNotice = <DuplicatePaymentMethodNotice paymentMethod={ id } />;
	}

	const klarnaNotice =
		id === PAYMENT_METHOD_IDS.KLARNA ? (
			<KlarnaAutoEnablementMethodNotice />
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
			item={ {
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
			} }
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
							locked={ isPaymentMethodLocked(
								id,
								enabledMethodIds
							) }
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
				{ isConflicting && (
					<StatusNotice>
						{ getLinkWooPayConflictMessage() }
					</StatusNotice>
				) }
				{ isStripeLinkEnabled && ! isConflicting && (
					<StatusNotice>{ copy.disableLinkNotice }</StatusNotice>
				) }
				{ showIncompatibilityNotice && (
					<StatusNotice>
						{ incompatibilityCopy.message }{ ' ' }
						{ incompatibilityCopy.learnMoreLink }
					</StatusNotice>
				) }
			</Stack>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-woopay"
			checked={ isWooPayEnabled }
			disabled={ isCheckboxDisabled }
			onChange={ updateIsWooPayEnabled }
			testId="woopay-toggle"
			item={ {
				label: copy.label,
				description: copy.description,
				icon: WooSquareIcon,
			} }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={ notices }
		/>
	);
};

const AppleGooglePayRow = () => {
	const id = 'apple_pay_google_pay';
	const [ isPaymentRequestEnabled, updateIsPaymentRequestEnabled ] =
		usePaymentRequestEnabledSettings();
	const { duplicates } = useContext( DuplicateNoticesContext );
	const copy = getAppleGooglePayCopy(
		isPaymentRequestEnabled,
		renderWpdsExternalLink
	);

	return (
		<PaymentMethodRow
			id="express-checkouts-apple-google-pay"
			toggleLabel={ copy.checkboxLabel }
			checked={ isPaymentRequestEnabled }
			onChange={ updateIsPaymentRequestEnabled }
			items={ [
				{
					label: methodsConfiguration.apple_pay.label,
					icon:
						methodsConfiguration.apple_pay.squareIcon ??
						methodsConfiguration.apple_pay.icon,
					description: copy.applePayDescription,
				},
				{
					label: methodsConfiguration.google_pay.label,
					icon:
						methodsConfiguration.google_pay.squareIcon ??
						methodsConfiguration.google_pay.icon,
					description: copy.googlePayDescription,
				},
			] }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={
				duplicates[ id ] ? (
					<DuplicatePaymentMethodNotice paymentMethod={ id } />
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
			<StatusNotice>
				{ isConflicting
					? getLinkWooPayConflictMessage()
					: copy.disableWooPayNotice }
			</StatusNotice>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-link"
			checked={ isStripeLinkEnabled }
			disabled={ isCheckboxDisabled }
			onChange={ updateStripeLinkCheckout }
			item={ {
				label: methodsConfiguration.link.label,
				icon:
					methodsConfiguration.link.squareIcon ??
					methodsConfiguration.link.icon,
				description: copy.description,
			} }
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
	const {
		icon: AmazonPayIcon,
		squareIcon: AmazonPaySquareIcon,
		label,
	} = methodsConfiguration.amazon_pay;
	const {
		isActionable,
		notice,
		noticeType = 'warning',
	} = usePaymentMethodAvailability( 'amazon_pay' );
	const copy = getAmazonPayCopy( renderWpdsExternalLink );

	return (
		<PaymentMethodRow
			id="express-checkouts-amazon-pay"
			checked={ isAmazonPayEnabled }
			disabled={ ! isActionable }
			onChange={ updateIsAmazonPayEnabled }
			item={ {
				label,
				icon: AmazonPaySquareIcon ?? AmazonPayIcon,
				description: copy.description,
			} }
			action={
				<ButtonLink variant="outline" href={ copy.settingsUrl }>
					{ copy.customizeLabel }
				</ButtonLink>
			}
			notices={
				notice ? (
					<StatusNotice
						intent={ noticeType === 'error' ? 'error' : 'warning' }
					>
						{ notice }
					</StatusNotice>
				) : undefined
			}
		/>
	);
};

/** The payment method, buy now pay later and express checkout lists, built with @wordpress/ui. */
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
						{ tabs.map( ( tab ) => (
							<Tabs.Tab key={ tab.name } value={ tab.name }>
								{ tab.title }
							</Tabs.Tab>
						) ) }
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
