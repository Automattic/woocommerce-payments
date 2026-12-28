/**
 * External dependencies
 */
import React, { useEffect, useRef, useState } from 'react';
import {
	Button,
	ExternalLink,
	RadioControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { __, _n, sprintf } from '@wordpress/i18n';
import interpolateComponents from '@automattic/interpolate-components';

/**
 * Internal dependencies
 */
import ConfirmationModal from 'wcpay/components/confirmation-modal';
import InlineNotice from 'wcpay/components/inline-notice';
import methodsConfiguration from 'wcpay/payment-methods-map';
import PAYMENT_METHOD_IDS from 'wcpay/constants/payment-method';
import { isEmail } from 'wcpay/utils/email-validation';
import { syncAvsFailureFlag } from '../settings/fraud-protection/advanced-settings/utils';
import { getEntityTuple } from './settings-registry';
import { EditProps, Settings } from './shared';

const unconfirmedEmailPrefix = 'unconfirmed:';

const useSavedSettingsState = () =>
	useSelect( ( select ) => {
		const core = select( 'core' ) as
			| {
					getEntityRecord?: (
						...args: string[]
					) => Settings | undefined;
					isSavingEntityRecord?: ( ...args: string[] ) => boolean;
			  }
			| undefined;
		const entity = getEntityTuple();
		return {
			savedRecord: core?.getEntityRecord?.( ...entity ),
			isSaving: Boolean( core?.isSavingEntityRecord?.( ...entity ) ),
		};
	}, [] );

const getSavedEmail = ( savedRecord?: Settings ): string | undefined =>
	typeof savedRecord?.account_communications_email === 'string'
		? savedRecord.account_communications_email
		: undefined;

/** Validates the notification email draft, including requiring a matching confirmation when changed. */
export const getAccountCommunicationsEmailError = (
	item: Settings
): string | null => {
	const raw =
		typeof item.account_communications_email === 'string'
			? item.account_communications_email
			: '';

	if ( raw.startsWith( unconfirmedEmailPrefix ) ) {
		const draft = raw.slice( unconfirmedEmailPrefix.length );
		if ( draft === '' || ! isEmail( draft ) ) {
			return __(
				'Please enter a valid email address.',
				'woocommerce-payments'
			);
		}
		return __(
			'Email addresses do not match. Please re-enter your email address.',
			'woocommerce-payments'
		);
	}

	if ( raw !== '' && ! isEmail( raw ) ) {
		return __(
			'Please enter a valid email address.',
			'woocommerce-payments'
		);
	}

	return null;
};

/**
 * Notification email input with classic second-entry confirmation when changed.
 * Keeps the confirmation value out of the REST payload while blocking Save via `isValid.custom`.
 */
export const AccountCommunicationsEmailField = ( {
	data,
	onChange,
}: EditProps ) => {
	const { savedRecord, isSaving } = useSavedSettingsState();

	const rawProp =
		typeof data.account_communications_email === 'string'
			? data.account_communications_email
			: '';
	const [ fallbackSavedEmail ] = useState< string >( () =>
		rawProp.startsWith( unconfirmedEmailPrefix )
			? rawProp.slice( unconfirmedEmailPrefix.length )
			: rawProp
	);
	const savedEmail = getSavedEmail( savedRecord ) ?? fallbackSavedEmail;

	const [ draftEmail, setDraftEmail ] = useState< string >( () =>
		rawProp.startsWith( unconfirmedEmailPrefix )
			? rawProp.slice( unconfirmedEmailPrefix.length )
			: rawProp
	);
	const [ confirmEmail, setConfirmEmail ] = useState( '' );
	const [ hasBlurred, setHasBlurred ] = useState( false );
	const [ hasConfirmBlurred, setHasConfirmBlurred ] = useState( false );
	const [ prevProp, setPrevProp ] = useState( rawProp );
	const [ emittedProp, setEmittedProp ] = useState( rawProp );
	const [ prevSavedEmail, setPrevSavedEmail ] = useState( savedEmail );

	// Reset local draft/confirmation when Discard restores the record or Save updates the baseline.
	if ( rawProp !== prevProp ) {
		setPrevProp( rawProp );
		if ( rawProp !== emittedProp ) {
			const cleanProp = rawProp.startsWith( unconfirmedEmailPrefix )
				? rawProp.slice( unconfirmedEmailPrefix.length )
				: rawProp;
			setEmittedProp( rawProp );
			setDraftEmail( cleanProp );
			setConfirmEmail( '' );
			setHasBlurred( false );
			setHasConfirmBlurred( false );
		}
	}
	if ( savedEmail !== prevSavedEmail ) {
		setPrevSavedEmail( savedEmail );
		if ( draftEmail === savedEmail ) {
			setConfirmEmail( '' );
			setHasBlurred( false );
			setHasConfirmBlurred( false );
		}
	}

	const emailHasChanged = draftEmail !== savedEmail;
	const isDraftEmailValid = draftEmail !== '' && isEmail( draftEmail );
	const showEmailError =
		hasBlurred &&
		( ( draftEmail !== '' && ! isEmail( draftEmail ) ) ||
			( emailHasChanged && draftEmail === '' ) );
	const showConfirmInput = emailHasChanged && isDraftEmailValid;
	const showMismatchError =
		showConfirmInput && hasConfirmBlurred && draftEmail !== confirmEmail;

	const emitUpdate = ( nextDraft: string, nextConfirm: string ) => {
		if ( isSaving ) {
			return;
		}
		let nextValue: string;
		let effectiveConfirm = nextConfirm;
		if ( nextDraft === savedEmail ) {
			nextValue = savedEmail;
			effectiveConfirm = '';
			setHasConfirmBlurred( false );
		} else if ( nextDraft === '' ) {
			nextValue = unconfirmedEmailPrefix;
		} else if ( isEmail( nextDraft ) && nextDraft === nextConfirm ) {
			nextValue = nextDraft;
		} else {
			nextValue = `${ unconfirmedEmailPrefix }${ nextDraft }`;
		}
		setDraftEmail( nextDraft );
		setConfirmEmail( effectiveConfirm );
		setEmittedProp( nextValue );
		onChange( { account_communications_email: nextValue } );
	};

	const emailInputId = 'wcpay-settings-screen-communications-email';
	const emailErrorId = 'wcpay-settings-screen-communications-email-error';
	const mismatchErrorId =
		'wcpay-settings-screen-communications-email-mismatch';

	return (
		<div>
			<TextControl
				id={ emailInputId }
				label={ __(
					'Notification email address',
					'woocommerce-payments'
				) }
				type="email"
				value={ draftEmail }
				disabled={ isSaving }
				onChange={ ( next ) => emitUpdate( next, confirmEmail ) }
				onBlur={ () => setHasBlurred( true ) }
				help={
					<>
						{ `${ __(
							'Receive important notifications about your WooPayments account.',
							'woocommerce-payments'
						) } ${ __(
							'Anyone with access to this email address will be treated as the account owner. Please verify the address carefully.',
							'woocommerce-payments'
						) }` }{ ' ' }
						<ExternalLink href="https://woocommerce.com/document/woopayments/settings-guide/#account-notifications">
							{ __( 'Learn more', 'woocommerce-payments' ) }
						</ExternalLink>
					</>
				}
				aria-invalid={ showEmailError ? true : undefined }
				{ ...( showEmailError
					? {
							'aria-describedby': `${ emailInputId }__help ${ emailErrorId }`,
						}
					: {} ) }
				__nextHasNoMarginBottom
				__next40pxDefaultSize
			/>
			{ showEmailError && (
				<div
					id={ emailErrorId }
					className="wcpay-settings-screen__email-error"
				>
					<InlineNotice status="error" isDismissible={ false }>
						{ __(
							'Please enter a valid email address.',
							'woocommerce-payments'
						) }
					</InlineNotice>
				</div>
			) }
			{ showConfirmInput && (
				<div className="wcpay-settings-screen__email-confirm">
					<TextControl
						label={ __(
							'Confirm email address',
							'woocommerce-payments'
						) }
						type="email"
						value={ confirmEmail }
						disabled={ isSaving }
						onChange={ ( next ) => emitUpdate( draftEmail, next ) }
						onBlur={ () => setHasConfirmBlurred( true ) }
						required
						aria-invalid={ showMismatchError ? true : undefined }
						{ ...( showMismatchError
							? { 'aria-describedby': mismatchErrorId }
							: {} ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					{ showMismatchError && (
						<div
							id={ mismatchErrorId }
							className="wcpay-settings-screen__email-error"
						>
							<InlineNotice
								status="error"
								isDismissible={ false }
							>
								{ __(
									'Email addresses do not match. Please re-enter your email address.',
									'woocommerce-payments'
								) }
							</InlineNotice>
						</div>
					) }
				</div>
			) }
		</div>
	);
};

/**
 * Manual capture toggle with the classic confirmation modal listing currently-enabled
 * payment methods that will be disabled when manual capture is turned on.
 */
export const ManualCaptureField = ( { data, onChange }: EditProps ) => {
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const { isSaving } = useSavedSettingsState();
	const isEnabled = data.is_manual_capture_enabled === true;
	// Legacy stores can have both flags enabled; only block turning manual capture on.
	const isBlockedByStripeBilling =
		! isEnabled && data.is_stripe_billing_enabled === true;
	const isCardPresentEligible = data.is_card_present_eligible === true;
	const enabledMethodIds = Array.isArray( data.enabled_payment_method_ids )
		? ( data.enabled_payment_method_ids as string[] )
		: [];
	const incompatibleMethodLabels = enabledMethodIds
		.filter( ( id ) => {
			if ( id === PAYMENT_METHOD_IDS.LINK ) {
				return false;
			}
			const config = methodsConfiguration[ id ];
			return Boolean( config && ! config.allows_manual_capture );
		} )
		.map( ( id ) => methodsConfiguration[ id ].label );

	return (
		<>
			<ToggleControl
				label={ __( 'Enable manual capture', 'woocommerce-payments' ) }
				checked={ isEnabled }
				disabled={ isSaving || isBlockedByStripeBilling }
				onChange={ ( next ) => {
					if ( isSaving ) {
						return;
					}
					if ( ! next ) {
						onChange( { is_manual_capture_enabled: false } );
						return;
					}
					setIsModalOpen( true );
				} }
				help={
					<span>
						{ interpolateComponents( {
							mixedString: __(
								'Issue an authorization on checkout and capture later. {{learnMoreLink}}Learn more{{/learnMoreLink}}.',
								'woocommerce-payments'
							),
							components: {
								learnMoreLink: (
									// @ts-expect-error: children is provided when interpolating the component
									<ExternalLink href="https://woocommerce.com/document/woopayments/settings-guide/authorize-and-capture/" />
								),
							},
						} ) }
						{ isCardPresentEligible
							? interpolateComponents( {
									mixedString: __(
										/* translators: {{a}}: opening and closing anchor tags. The white space at the beginning of the sentence is intentional. */
										' The setting is not applied to {{a}}In-Person Payments{{/a}} (please note that In-Person Payments should be captured within 2 days of authorization).',
										'woocommerce-payments'
									),
									components: {
										a: (
											// @ts-expect-error: children is provided when interpolating the component
											<ExternalLink href="https://woocommerce.com/in-person-payments/" />
										),
									},
								} )
							: '' }
					</span>
				}
				__nextHasNoMarginBottom
			/>
			{ isBlockedByStripeBilling && (
				<InlineNotice
					status="warning"
					isDismissible={ false }
					className="wcpay-settings-screen__manual-capture-notice"
				>
					{ __(
						'Manual capture is not available when Stripe Billing is active.',
						'woocommerce-payments'
					) }
				</InlineNotice>
			) }
			{ isModalOpen && (
				<ConfirmationModal
					title={ __(
						'Enable manual capture',
						'woocommerce-payments'
					) }
					className="manual-capture-confirmation-modal"
					actions={
						<>
							<Button
								variant="tertiary"
								onClick={ () => setIsModalOpen( false ) }
							>
								{ __( 'Cancel', 'woocommerce-payments' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ () => {
									onChange( {
										is_manual_capture_enabled: true,
									} );
									setIsModalOpen( false );
								} }
							>
								{ __(
									'Enable manual capture',
									'woocommerce-payments'
								) }
							</Button>
						</>
					}
					onRequestClose={ () => setIsModalOpen( false ) }
				>
					<p>
						{ interpolateComponents( {
							mixedString: __(
								'Capture card payments {{strong}}within 7 days of authorization{{/strong}}. Klarna authorizations expire {{strong}}at 00:00 UTC on the 28th day after the payment request{{/strong}}.',
								'woocommerce-payments'
							),
							components: {
								strong: <strong />,
							},
						} ) }
						<br />
						{ interpolateComponents( {
							mixedString: __(
								'{{learnMoreLink}}Learn more about manual capture{{/learnMoreLink}}.',
								'woocommerce-payments'
							),
							components: {
								learnMoreLink: (
									// @ts-expect-error: children is provided when interpolating the component
									<ExternalLink href="https://woocommerce.com/document/woopayments/settings-guide/authorize-and-capture/" />
								),
							},
						} ) }
					</p>
					<InlineNotice status="info" isDismissible={ false }>
						{ incompatibleMethodLabels.length > 0
							? sprintf(
									/* translators: %s: comma-separated list of payment method names. */
									__(
										"The following payment methods don't support manual capture and will be disabled: %s.",
										'woocommerce-payments'
									),
									incompatibleMethodLabels.join( ', ' )
								)
							: __(
									"Payment methods that don't support manual capture will be disabled.",
									'woocommerce-payments'
								) }
					</InlineNotice>
				</ConfirmationModal>
			) }
		</>
	);
};

/**
 * Stripe Billing toggle with the classic automatic-migration warning when disabling on a store
 * with active Stripe Billing subscriptions, plus the manual-capture conflict reason.
 */
export const StripeBillingField = ( { data, onChange }: EditProps ) => {
	const { savedRecord, isSaving } = useSavedSettingsState();
	const isEnabled = data.is_stripe_billing_enabled === true;
	const savedIsEnabled = savedRecord?.is_stripe_billing_enabled === true;
	const isBlockedByManualCapture =
		! isEnabled && data.is_manual_capture_enabled === true;
	const subscriptionCount = Number(
		data.stripe_billing_subscription_count ?? 0
	);
	const showMigrationWarning =
		savedIsEnabled && ! isEnabled && subscriptionCount > 0;

	return (
		<>
			<ToggleControl
				label={ __(
					'Enable Stripe Billing for future subscriptions',
					'woocommerce-payments'
				) }
				checked={ isEnabled }
				disabled={ isSaving || isBlockedByManualCapture }
				onChange={ ( next ) => {
					if ( isSaving ) {
						return;
					}
					onChange( { is_stripe_billing_enabled: next } );
				} }
				help={ interpolateComponents( {
					mixedString: sprintf(
						__(
							'Future %s subscriptions will use Stripe Billing, which charges a 1%% fee on the full total of any order' +
								' containing a subscription. It supports card payments only and does not support all' +
								' WooCommerce Subscriptions features. {{learnMoreLink}}Learn more about fees{{/learnMoreLink}}',
							'woocommerce-payments'
						),
						'WooPayments'
					),
					components: {
						learnMoreLink: (
							// @ts-expect-error: children is provided when interpolating the component
							<ExternalLink href="https://woocommerce.com/document/woopayments/fees/" />
						),
					},
				} ) }
				__nextHasNoMarginBottom
			/>
			{ isBlockedByManualCapture && (
				<InlineNotice
					status="warning"
					isDismissible={ false }
					className="wcpay-settings-screen__stripe-billing-notice"
				>
					{ interpolateComponents( {
						mixedString: __(
							'Stripe Billing is not available with {{strong}}manual capture enabled{{/strong}}. To use Stripe Billing, disable manual capture in your settings list.',
							'woocommerce-payments'
						),
						components: {
							strong: <strong />,
						},
					} ) }
				</InlineNotice>
			) }
			{ showMigrationWarning && (
				<InlineNotice
					status="warning"
					isDismissible={ false }
					className="wcpay-settings-screen__stripe-billing-notice"
				>
					{ interpolateComponents( {
						mixedString: sprintf(
							_n(
								'There is currently %d customer subscription using Stripe Billing for payment processing.' +
									' This subscription will be automatically migrated to use the on-site billing engine' +
									' built into %s once Stripe Billing is disabled.' +
									' {{learnMoreLink}}Learn more{{/learnMoreLink}}',
								'There are currently %d customer subscriptions using Stripe Billing for payment processing.' +
									' These subscriptions will be automatically migrated to use the on-site billing engine' +
									' built into %s once Stripe Billing is disabled.' +
									' {{learnMoreLink}}Learn more{{/learnMoreLink}}',
								subscriptionCount,
								'woocommerce-payments'
							),
							subscriptionCount,
							'Woo Subscriptions'
						),
						components: {
							learnMoreLink: (
								// @ts-expect-error: children is provided when interpolating the component
								<ExternalLink href="https://woocommerce.com/document/woopayments/subscriptions/stripe-billing/#disabling" />
							),
						},
					} ) }
				</InlineNotice>
			) }
		</>
	);
};

/**
 * Fraud protection level selector. Selecting Advanced before any rules are configured shows
 * Configure locally without staging an un-saveable `advanced` edit that would block unrelated
 * settings from saving.
 */
export const ProtectionLevelField = ( { data, onChange }: EditProps ) => {
	const [ previewAdvanced, setPreviewAdvanced ] = useState( false );
	const { savedRecord, isSaving } = useSavedSettingsState();
	const savedLevel =
		typeof savedRecord?.current_protection_level === 'string'
			? savedRecord.current_protection_level
			: undefined;
	const prevSavedLevelRef = useRef< string | undefined >( savedLevel );
	useEffect( () => {
		if (
			prevSavedLevelRef.current !== undefined &&
			savedLevel !== prevSavedLevelRef.current &&
			savedLevel === 'basic'
		) {
			syncAvsFailureFlag( [] );
		}
		prevSavedLevelRef.current = savedLevel;
	}, [ savedLevel ] );
	const isError = data.advanced_fraud_protection_settings === 'error';
	const hasRules =
		Array.isArray( data.advanced_fraud_protection_settings ) &&
		data.advanced_fraud_protection_settings.length > 0;
	const level = String( data.current_protection_level ?? 'basic' );
	const canSelectAdvanced =
		hasRules || level === 'advanced' || savedLevel === 'advanced';
	const showUnconfiguredAdvanced = previewAdvanced && ! canSelectAdvanced;

	return (
		<div>
			<RadioControl
				label={ __(
					'Set your payment risk level',
					'woocommerce-payments'
				) }
				selected={ showUnconfiguredAdvanced ? 'advanced' : level }
				disabled={ isError || isSaving }
				options={ [
					{
						value: 'basic',
						label: __( 'Basic', 'woocommerce-payments' ),
						description: __(
							"Provides basic anti-fraud protection only. Payments will be blocked if the card's issuing bank cannot verify the CVV.",
							'woocommerce-payments'
						),
					},
					{
						value: 'advanced',
						label: __( 'Advanced', 'woocommerce-payments' ),
						description: __(
							'Allows you to fine-tune the level of filtering according to your business needs.',
							'woocommerce-payments'
						),
					},
				] }
				onChange={ ( next ) => {
					if ( isSaving ) {
						return;
					}
					if ( next === 'advanced' && ! canSelectAdvanced ) {
						setPreviewAdvanced( true );
						return;
					}
					setPreviewAdvanced( false );
					onChange( { current_protection_level: next } );
				} }
			/>
			{ showUnconfiguredAdvanced && (
				<>
					<InlineNotice
						status="info"
						isDismissible={ false }
						className="wcpay-settings-screen__protection-level-notice"
					>
						{ __(
							'Configure at least one risk filter to enable Advanced protection.',
							'woocommerce-payments'
						) }
					</InlineNotice>
					<Button
						variant="secondary"
						className="wcpay-settings-screen__protection-level-configure"
						href={ wcpaySettingsScreenConfig.fraudRulesUrl }
						aria-label={ __(
							'Configure advanced fraud protection rules',
							'woocommerce-payments'
						) }
					>
						{ __( 'Configure', 'woocommerce-payments' ) }
					</Button>
				</>
			) }
		</div>
	);
};
