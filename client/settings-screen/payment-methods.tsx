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
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import {
	useAmazonPayEnabledSettings,
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useGetDuplicatedPaymentMethodIds,
	useGetPaymentMethodStatuses,
	useManualCapture,
	usePaymentRequestEnabledSettings,
	useSelectedPaymentMethod,
	useSettings,
	useUnselectedPaymentMethod,
	useWooPayEnabledSettings,
	useWooPayShowIncompatibilityNotice,
} from 'wcpay/data/settings';
import { saveOption } from 'wcpay/data/settings/actions';
import { usePmPromotions } from 'wcpay/data/pm-promotions';
import type { PmPromotion } from 'wcpay/data/pm-promotions/types';
import type { FeeStructure } from 'wcpay/types/fees';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import { upeCapabilityStatuses } from 'wcpay/settings/constants';
import methodsConfiguration from 'wcpay/payment-methods-map';
import { WooIcon } from 'wcpay/payment-methods-icons';
import {
	formatMethodFeesDescription,
	formatMethodFeesTooltip,
	getDiscountBadgeText,
	getDiscountTooltipText,
} from 'wcpay/utils/account-fees';
import { getAdminUrl, getPaymentMethodSettingsUrl } from 'wcpay/utils';
import usePaymentMethodAvailability from 'wcpay/settings/payment-methods-list/use-payment-method-availability';
import ConfirmPaymentMethodActivationModal from 'wcpay/settings/payment-methods-list/activation-modal';
import type { PaymentMethodToPluginsMap } from 'wcpay/components/duplicate-notice';
import { CardDescription } from './card-description';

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
	const discountFee = accountFees?.[ id ]?.discount?.[ 0 ];
	const activeDiscount = discountFee?.discount ? discountFee : null;

	if ( ! activeDiscount && ! badgePromotion ) {
		return null;
	}

	const message = activeDiscount
		? getDiscountBadgeText( activeDiscount )
		: ( badgePromotion?.title ?? '' );
	const tooltip = activeDiscount
		? getDiscountTooltipText( activeDiscount )
		: ( badgePromotion?.description ?? '' );
	const tooltipLabel = activeDiscount
		? __( 'Discount details', 'woocommerce-payments' )
		: __( 'Promotion details', 'woocommerce-payments' );
	const intent = activeDiscount
		? 'stable'
		: getBadgeIntent( badgePromotion?.badge_type );

	return (
		<Badge
			intent={ intent }
			infotip={ {
				popover: Popover,
				popup: (
					<Popover.Popup className="wcpay-settings-screen__fee-popover">
						<VisuallyHidden>
							<Popover.Title>{ tooltipLabel }</Popover.Title>
						</VisuallyHidden>
						<Stack direction="column" gap="xs">
							<Popover.Description>
								{ tooltip }
							</Popover.Description>
							{ ! activeDiscount && badgePromotion?.tc_url && (
								<Link
									href={ badgePromotion.tc_url }
									openInNewTab
								>
									{ badgePromotion.tc_label ||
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
			{ message }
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
	const existing = dismissedNotices?.[ paymentMethod ];
	if (
		Array.isArray( existing ) &&
		gatewaysEnablingPaymentMethod.every( ( gateway ) =>
			existing.includes( gateway )
		)
	) {
		return null;
	}

	const handleDismiss = () => {
		const updatedNotices: PaymentMethodToPluginsMap = {
			...dismissedNotices,
			[ paymentMethod ]: Array.isArray( existing )
				? [
						...new Set( [
							...existing,
							...gatewaysEnablingPaymentMethod,
						] ),
					]
				: gatewaysEnablingPaymentMethod,
		};
		onDismiss( updatedNotices );
		saveOption(
			'wcpay_duplicate_payment_method_notices_dismissed',
			updatedNotices
		);
		wcpaySettings.dismissedDuplicateNotices = updatedNotices;
	};

	return (
		<Notice.Root intent="warning">
			<Notice.Description>
				{ interpolateComponents( {
					mixedString: __(
						'This payment method is enabled by other extensions. {{reviewExtensions}}Review extensions{{/reviewExtensions}} to improve the shopper experience.',
						'woocommerce-payments'
					),
					components: {
						reviewExtensions: (
							<Link
								href={ getAdminUrl( {
									page: 'wc-settings',
									tab: 'checkout',
								} ) }
							/>
						),
					},
				} ) }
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
							locked={
								PAYMENT_METHOD_IDS.CARD === id &&
								enabledMethodIds.includes(
									PAYMENT_METHOD_IDS.CARD
								)
							}
							compactDescription={ compactDescription }
							duplicates={ duplicates }
							dismissedDuplicateNotices={
								dismissedDuplicateNotices
							}
							onDismissDuplicateNotice={
								onDismissDuplicateNotice
							}
							onCheckClick={ handleCheckClick }
							onUncheckClick={ updateUnselectedPaymentMethod }
						/>
					)
				) }
			</ul>
			{ activationModalParams && (
				<ConfirmPaymentMethodActivationModal
					onClose={ () => setActivationModalParams( null ) }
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
			{ sprintf(
				/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
				__(
					"%s and WooPay can't be enabled at the same time. Disable one of them.",
					'woocommerce-payments'
				),
				methodsConfiguration.link.label
			) }
		</Notice.Description>
	</Notice.Root>
);

const WooPayRow = () => {
	const [ enabledMethodIds ] = useEnabledPaymentMethodIds();
	const [ isWooPayEnabled, updateIsWooPayEnabled ] =
		useWooPayEnabledSettings();
	const isStripeLinkEnabled =
		enabledMethodIds.includes( 'link' ) &&
		enabledMethodIds.includes( 'card' );
	const isConflicting = isWooPayEnabled && isStripeLinkEnabled;
	const showIncompatibilityNotice =
		useWooPayShowIncompatibilityNotice() && ! isStripeLinkEnabled;

	if ( ! wcpaySettings?.featureFlags?.woopay ) {
		return null;
	}

	const description = isWooPayEnabled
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
					wooPayLink: (
						<Link
							href="https://woocommerce.com/document/woopay-merchant-documentation/"
							openInNewTab
						/>
					),
					tosLink: (
						<Link href="https://wordpress.com/tos/" openInNewTab />
					),
					privacyLink: (
						<Link
							href="https://automattic.com/privacy/"
							openInNewTab
						/>
					),
					trackingLink: (
						<Link
							href="https://woocommerce.com/usage-tracking/"
							openInNewTab
						/>
					),
				},
			} );

	const notices =
		isConflicting || isStripeLinkEnabled || showIncompatibilityNotice ? (
			<Stack direction="column" gap="sm">
				{ isConflicting && <LinkWooPayConflictAlert /> }
				{ isStripeLinkEnabled && ! isConflicting && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ sprintf(
								/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
								__(
									'To enable WooPay, you must first disable %s.',
									'woocommerce-payments'
								),
								methodsConfiguration.link.label
							) }
						</Notice.Description>
					</Notice.Root>
				) }
				{ showIncompatibilityNotice && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ __(
								'One or more of your extensions are incompatible with WooPay.',
								'woocommerce-payments'
							) }{ ' ' }
							<Link
								href="https://woocommerce.com/document/woopay-merchant-documentation/#compatibility"
								openInNewTab
							>
								{ __( 'Learn More', 'woocommerce-payments' ) }
							</Link>
						</Notice.Description>
					</Notice.Root>
				) }
			</Stack>
		) : undefined;

	return (
		<PaymentMethodRow
			id="express-checkouts-woopay"
			checkboxLabel={ __( 'WooPay', 'woocommerce-payments' ) }
			checked={ isWooPayEnabled }
			disabled={ isStripeLinkEnabled && ! isWooPayEnabled }
			onChange={ updateIsWooPayEnabled }
			testId="woopay-toggle"
			items={ [
				{
					label: __( 'WooPay', 'woocommerce-payments' ),
					description,
					icon: WooIcon,
				},
			] }
			action={
				<ButtonLink
					variant="outline"
					href={ getPaymentMethodSettingsUrl( 'woopay' ) }
				>
					{ __( 'Customize', 'woocommerce-payments' ) }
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

	return (
		<PaymentMethodRow
			id="express-checkouts-apple-google-pay"
			checkboxLabel={ __(
				'Apple Pay / Google Pay',
				'woocommerce-payments'
			) }
			checked={ isPaymentRequestEnabled }
			onChange={ updateIsPaymentRequestEnabled }
			items={ [
				{
					label: methodsConfiguration.apple_pay.label,
					icon: methodsConfiguration.apple_pay.icon,
					description: (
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
										stripeLink: (
											<Link
												href="https://stripe.com/apple-pay/legal"
												openInNewTab
											/>
										),
										appleLink: (
											<Link
												href="https://developer.apple.com/apple-pay/acceptable-use-guidelines-for-websites/"
												openInNewTab
											/>
										),
									},
								} ) }
						</>
					),
				},
				{
					label: methodsConfiguration.google_pay.label,
					icon: methodsConfiguration.google_pay.icon,
					description: (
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
										stripeLink: (
											<Link
												href="https://stripe.com/apple-pay/legal"
												openInNewTab
											/>
										),
										googleLink: (
											<Link
												href="https://androidpay.developers.google.com/terms/sellertos"
												openInNewTab
											/>
										),
									},
								} ) }
						</>
					),
				},
			] }
			action={
				<ButtonLink
					variant="outline"
					href={ getPaymentMethodSettingsUrl( 'payment_request' ) }
				>
					{ __( 'Customize', 'woocommerce-payments' ) }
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
	const availablePaymentMethodIds = useGetAvailablePaymentMethodIds();
	const [ isWooPayEnabled ] = useWooPayEnabledSettings();
	const [ enabledMethodIds, updateEnabledMethodIds ] =
		useEnabledPaymentMethodIds();

	const displayLinkPaymentMethod =
		enabledMethodIds.includes( 'card' ) &&
		availablePaymentMethodIds.includes( 'link' );
	if ( ! displayLinkPaymentMethod ) {
		return null;
	}

	const isStripeLinkEnabled = enabledMethodIds.includes( 'link' );
	const isConflicting = isWooPayEnabled && isStripeLinkEnabled;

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

	const notices =
		isConflicting || isWooPayEnabled ? (
			<>
				{ isConflicting && <LinkWooPayConflictAlert /> }
				{ isWooPayEnabled && ! isConflicting && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ sprintf(
								/* translators: %s: Payment method name, e.g. "Link" or "Onelink". */
								__(
									'To enable %s, you must first disable WooPay.',
									'woocommerce-payments'
								),
								methodsConfiguration.link.label
							) }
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
			disabled={ isWooPayEnabled && ! isStripeLinkEnabled }
			onChange={ updateStripeLinkCheckout }
			items={ [
				{
					label: methodsConfiguration.link.label,
					icon: methodsConfiguration.link.icon,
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
										stripeLinkTerms: (
											<Link
												href="https://link.com/terms"
												openInNewTab
											/>
										),
										privacyPolicy: (
											<Link
												href="https://link.com/privacy"
												openInNewTab
											/>
										),
									},
								} ) }
						</>
					),
				},
			] }
			action={
				<ButtonLink
					variant="outline"
					href="https://woocommerce.com/document/woopayments/payment-methods/link-by-stripe/"
					openInNewTab
				>
					{ __( 'Read more', 'woocommerce-payments' ) }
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
		label,
		description,
	} = methodsConfiguration.amazon_pay;
	const {
		isActionable,
		notice,
		noticeType = 'warning',
	} = usePaymentMethodAvailability( 'amazon_pay' );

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
					description: (
						<>
							{ description + ' ' }
							{ interpolateComponents( {
								mixedString: __(
									/* eslint-disable-next-line max-len */
									'By activating this feature, you accept ' +
										'{{stripeLink}}Stripe{{/stripeLink}} and ' +
										"{{amazonLink}}Amazon{{/amazonLink}}'s terms of use.",
									'woocommerce-payments'
								),
								components: {
									stripeLink: (
										<Link
											href="https://stripe.com/legal/ssa"
											openInNewTab
										/>
									),
									amazonLink: (
										<Link
											href="https://stripe.com/legal/amazon-pay"
											openInNewTab
										/>
									),
								},
							} ) }
						</>
					),
				},
			] }
			action={
				<ButtonLink
					variant="outline"
					href={ getPaymentMethodSettingsUrl( 'amazon_pay' ) }
				>
					{ __( 'Customize', 'woocommerce-payments' ) }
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

const getMethodTabs = ( hasBuyNowPayLater: boolean ) => [
	{
		name: 'checkout',
		title: __( 'Payments accepted on checkout', 'woocommerce-payments' ),
	},
	...( hasBuyNowPayLater
		? [
				{
					name: 'buy-now-pay-later',
					title: __( 'Buy now, pay later', 'woocommerce-payments' ),
				},
			]
		: [] ),
	{
		name: 'express-checkouts',
		title: __( 'Express checkouts', 'woocommerce-payments' ),
	},
];

const learnMore = () => __( 'Learn more', 'woocommerce-payments' );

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

	const checkoutMethodIds = availablePaymentMethodIds
		.filter(
			( id ) =>
				methodsConfiguration[ id ] &&
				! methodsConfiguration[ id ].allows_pay_later &&
				PAYMENT_METHOD_IDS.AMAZON_PAY !== id &&
				PAYMENT_METHOD_IDS.LINK !== id &&
				PAYMENT_METHOD_IDS.APPLE_PAY !== id &&
				PAYMENT_METHOD_IDS.GOOGLE_PAY !== id
		)
		.reduce< string[] >( ( acc, methodId ) => {
			if ( methodId === PAYMENT_METHOD_IDS.CARD ) {
				return [ methodId, ...acc ];
			}
			return [ ...acc, methodId ];
		}, [] );

	const buyNowPayLaterMethodIds = availablePaymentMethodIds.filter(
		( id ) => methodsConfiguration[ id ]?.allows_pay_later
	);
	const hasBuyNowPayLater = buyNowPayLaterMethodIds.length > 0;
	const showAmazonPay =
		Boolean( wcpaySettings?.featureFlags?.amazonPay ) &&
		availablePaymentMethodIds.includes( PAYMENT_METHOD_IDS.AMAZON_PAY );

	return (
		<Tabs.Root
			defaultValue="checkout"
			render={ <Stack direction="column" gap="lg" /> }
		>
			<Tabs.List
				aria-label={ __( 'Payment methods', 'woocommerce-payments' ) }
			>
				{ getMethodTabs( hasBuyNowPayLater ).map( ( tab ) => (
					<Tabs.Tab key={ tab.name } value={ tab.name }>
						{ tab.title }
					</Tabs.Tab>
				) ) }
			</Tabs.List>
			<Tabs.Panel value="checkout">
				<Notice.List>
					<Stack direction="column" gap="md">
						<CardDescription
							text={ __(
								'Add and edit payments available to customers at checkout. ' +
									'Based on their device type, location, and purchase history, ' +
									'your customers will only see the most relevant payment methods.',
								'woocommerce-payments'
							) }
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
										{ __(
											'Manual capture is enabled, so any payment methods that ' +
												"don't support it have been automatically disabled.",
											'woocommerce-payments'
										) }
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
							text={ __(
								'Boost sales by offering customers additional buying power and flexible payment options.',
								'woocommerce-payments'
							) }
							link={ {
								href: 'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/',
								label: learnMore(),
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
							label: learnMore(),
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
