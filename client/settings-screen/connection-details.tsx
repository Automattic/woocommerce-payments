/**
 * External dependencies
 */
import React, { useEffect, useRef, useState } from 'react';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { Badge, Button, Link, Stack, Text } from '@wordpress/ui';
import { useDispatch, useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import TestModeConfirmationModal from '../settings/general-settings/test-mode-confirm-modal';
import { recordEvent } from 'wcpay/tracks';
import { getEntityTuple } from './settings-registry';
import {
	EditProps,
	Settings,
	isTestModeActive,
	isTestModeLocked,
} from './shared';

type BadgeIntent =
	'high' | 'medium' | 'low' | 'stable' | 'informational' | 'draft' | 'none';

const useSavedSettingsState = () =>
	useSelect( ( select ) => {
		const core = select( 'core' ) as
			| {
					getEntityRecord?: (
						...args: string[]
					) => Settings | undefined;
					isSavingEntityRecord?: ( ...args: string[] ) => boolean;
					getLastEntitySaveError?: ( ...args: string[] ) => unknown;
			  }
			| undefined;
		const entity = getEntityTuple();
		return {
			savedRecord: core?.getEntityRecord?.( ...entity ),
			isSaving: Boolean( core?.isSavingEntityRecord?.( ...entity ) ),
			savingError: core?.getLastEntitySaveError?.( ...entity ),
		};
	}, [] );

/** Badge rendered in the collapsed `WooPayments connection` card header via DataForm `summary`. */
export const ConnectionStatusBadge = ( { item }: { item: Settings } ) => {
	const { savedRecord } = useSavedSettingsState();
	const effectiveItem = savedRecord ?? item;
	const isTest = isTestModeActive( effectiveItem );
	return (
		<Badge intent={ isTest ? 'medium' : 'stable' }>
			{ isTest
				? __( 'Test', 'woocommerce-payments' )
				: __( 'Live', 'woocommerce-payments' ) }
		</Badge>
	);
};

const StatusBadge = ( {
	label,
	intent,
}: {
	label: string;
	intent: BadgeIntent;
} ) => <Badge intent={ intent }>{ label }</Badge>;

const StatusRow = ( {
	label,
	badge,
	description,
	action,
}: {
	label: string;
	badge: React.ReactNode;
	description: React.ReactNode;
	action?: React.ReactNode;
} ) => {
	const content = (
		<Stack
			direction="column"
			gap="xs"
			className="wcpay-settings-screen__item-group-text"
		>
			<Stack direction="row" align="center" gap="sm">
				<Text className="wcpay-settings-screen__item-label">
					{ label }
				</Text>
				{ badge }
			</Stack>
			<Text
				variant="body-sm"
				className="wcpay-settings-screen__item-muted"
			>
				{ description }
			</Text>
		</Stack>
	);

	return (
		<li className="wcpay-settings-screen__item-group-row">
			{ action ? (
				<Stack
					direction="row"
					justify="space-between"
					align="center"
					gap="md"
					className="wcpay-settings-screen__item-group-row-content"
				>
					{ content }
					{ action }
				</Stack>
			) : (
				content
			) }
		</li>
	);
};

/**
 * Expanded body of the `WooPayments connection` card: connection mode, accepting payments, and
 * receiving payouts. Uses a semantic list with `@wordpress/ui` primitives until `ItemGroup` ships
 * in `@wordpress/ui` (WordPress/gutenberg#86676).
 */
export const ConnectionDetails = ( { data, onChange }: EditProps ) => {
	const [ isTestModeModalOpen, setTestModeModalOpen ] = useState( false );
	const { savedRecord, isSaving, savingError } = useSavedSettingsState();
	const coreDispatch = useDispatch( 'core' ) as
		| {
				receiveEntityRecords?: (
					kind: string,
					name: string,
					records: Settings[]
				) => void;
		  }
		| undefined;
	const wasSavingRef = useRef( false );

	// A save can fail after writing test_mode (for example in update_account); re-fetch the
	// effective server mode directly without invalidating the entity so an offline re-fetch
	// cannot replace the form with a load error.
	useEffect( () => {
		let cancelled = false;
		if ( wasSavingRef.current && ! isSaving && savingError ) {
			const [ kind, name, recordId ] = getEntityTuple();
			const baseURL = wcpaySettingsScreenConfig?.baseURL;
			if ( baseURL && coreDispatch?.receiveEntityRecords ) {
				apiFetch< Settings >( { path: `${ baseURL }/${ recordId }` } )
					.then( ( latest ) => {
						if ( ! cancelled && latest ) {
							coreDispatch.receiveEntityRecords?.( kind, name, [
								latest,
							] );
						}
					} )
					.catch( () => {
						// Leave the current form and unsaved edits intact when offline.
					} );
			}
		}
		wasSavingRef.current = isSaving;
		return () => {
			cancelled = true;
		};
	}, [ isSaving, savingError, coreDispatch ] );

	const effectiveSaved = savedRecord ?? data;
	const isDevMode = effectiveSaved.is_dev_mode_enabled === true;
	const isLocked = isTestModeLocked( effectiveSaved );
	const savedIsTest = isTestModeActive( effectiveSaved );
	const draftIsTest = isTestModeActive( data );
	const isModeChangePending = ! isLocked && draftIsTest !== savedIsTest;

	const devModeHintId = 'wcpay-settings-screen-dev-mode-hint';
	const accountStatus = wcpaySettings.accountStatus as
		| ( typeof wcpaySettings.accountStatus & { error?: unknown } )
		| undefined;
	const isGatewayDisabled = data.is_wcpay_enabled === false;
	const hasAccountStatusError = Boolean( accountStatus?.error );
	const hasPaymentsStatus =
		! hasAccountStatusError &&
		typeof accountStatus?.paymentsEnabled === 'boolean';
	const paymentsEnabled =
		hasPaymentsStatus && accountStatus?.paymentsEnabled === true;

	const depositsStatus =
		typeof data.deposit_status === 'string' && data.deposit_status !== ''
			? data.deposit_status
			: accountStatus?.deposits?.status;
	const hasDepositsStatus =
		! hasAccountStatusError &&
		typeof depositsStatus === 'string' &&
		depositsStatus !== '';
	const payoutsEnabled = hasDepositsStatus && depositsStatus === 'enabled';

	const { payoutsUrl, overviewUrl } = wcpaySettingsScreenConfig;
	const overviewLink = overviewUrl && (
		<Link href={ overviewUrl }>
			{ __( 'View payments overview', 'woocommerce-payments' ) }
		</Link>
	);

	const getConnectionDescription = () => {
		if ( isModeChangePending ) {
			return draftIsTest
				? __(
						'WooPayments is still accepting real payments. Save changes to switch to test mode.',
						'woocommerce-payments'
					)
				: __(
						'WooPayments is still in test mode. Save changes to switch to live mode.',
						'woocommerce-payments'
					);
		}
		if ( savedIsTest ) {
			return (
				<>
					{ __(
						'WooPayments is in test mode. Orders are simulated and customers won’t be charged.',
						'woocommerce-payments'
					) }
					{ isDevMode && (
						<>
							{ ' ' }
							<span id={ devModeHintId }>
								{ __(
									'Dev mode is active, so test mode cannot be disabled.',
									'woocommerce-payments'
								) }
							</span>
						</>
					) }
				</>
			);
		}
		return __(
			'WooPayments is accepting real payments.',
			'woocommerce-payments'
		);
	};

	const getPaymentsRow = () => {
		if ( isGatewayDisabled ) {
			return {
				badge: (
					<StatusBadge
						label={ __( 'Disabled', 'woocommerce-payments' ) }
						intent="none"
					/>
				),
				description: __(
					'WooPayments is disabled at checkout.',
					'woocommerce-payments'
				),
			};
		}
		if ( ! hasPaymentsStatus ) {
			return {
				badge: (
					<StatusBadge
						label={ __( 'Unknown', 'woocommerce-payments' ) }
						intent="medium"
					/>
				),
				description: (
					<>
						{ __(
							'Unable to retrieve payment status.',
							'woocommerce-payments'
						) }{ ' ' }
						{ overviewLink }
					</>
				),
			};
		}
		if ( paymentsEnabled ) {
			return {
				badge: (
					<StatusBadge
						label={ __( 'Active', 'woocommerce-payments' ) }
						intent="stable"
					/>
				),
				description: __(
					'Customers can pay at checkout.',
					'woocommerce-payments'
				),
			};
		}
		return {
			badge: (
				<StatusBadge
					label={ __( 'Restricted', 'woocommerce-payments' ) }
					intent="high"
				/>
			),
			description: (
				<>
					{ __(
						'Payments are currently restricted.',
						'woocommerce-payments'
					) }{ ' ' }
					{ overviewLink }
				</>
			),
		};
	};

	const getPayoutsRow = () => {
		if ( ! hasDepositsStatus ) {
			return {
				badge: (
					<StatusBadge
						label={ __( 'Unknown', 'woocommerce-payments' ) }
						intent="medium"
					/>
				),
				description: (
					<>
						{ __(
							'Unable to retrieve payout status.',
							'woocommerce-payments'
						) }{ ' ' }
						{ overviewLink }
					</>
				),
			};
		}
		if ( payoutsEnabled ) {
			return {
				badge: (
					<StatusBadge
						label={ __( 'Active', 'woocommerce-payments' ) }
						intent="stable"
					/>
				),
				description: (
					<>
						{ __(
							'Payouts are sent to your bank account.',
							'woocommerce-payments'
						) }{ ' ' }
						{ payoutsUrl && (
							<Link href={ payoutsUrl }>
								{ __( 'View payouts', 'woocommerce-payments' ) }
							</Link>
						) }
					</>
				),
			};
		}
		return {
			badge: (
				<StatusBadge
					label={ __( 'Restricted', 'woocommerce-payments' ) }
					intent="high"
				/>
			),
			description: (
				<>
					{ __(
						'Payouts are currently unavailable.',
						'woocommerce-payments'
					) }{ ' ' }
					{ overviewLink }
				</>
			),
		};
	};

	const paymentsRow = getPaymentsRow();
	const payoutsRow = getPayoutsRow();

	const getActionLabel = () => {
		if ( isModeChangePending ) {
			return __( 'Cancel switch', 'woocommerce-payments' );
		}
		return savedIsTest
			? __( 'Switch to live mode', 'woocommerce-payments' )
			: __( 'Switch to test mode', 'woocommerce-payments' );
	};

	return (
		<>
			{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles -- Safari VoiceOver drops list semantics with list-style: none. */ }
			<ul role="list" className="wcpay-settings-screen__item-group">
				<StatusRow
					label={ __( 'Connection status', 'woocommerce-payments' ) }
					badge={ <ConnectionStatusBadge item={ data } /> }
					description={ getConnectionDescription() }
					action={
						<Button
							className="wcpay-settings-screen__connection-action"
							variant="outline"
							size="compact"
							disabled={ isLocked || isSaving }
							aria-describedby={
								isDevMode ? devModeHintId : undefined
							}
							onClick={ () => {
								if ( isSaving ) {
									return;
								}
								if ( isModeChangePending ) {
									onChange( {
										is_test_mode_enabled: savedIsTest,
									} );
									speak(
										__(
											'Mode switch cancelled.',
											'woocommerce-payments'
										),
										'polite'
									);
								} else if ( savedIsTest ) {
									recordEvent( 'wcpay_test_mode_disabled', {
										source: 'wcadmin-settings-screen',
									} );
									onChange( { is_test_mode_enabled: false } );
									speak(
										__(
											'WooPayments is still in test mode. Save changes to switch to live mode.',
											'woocommerce-payments'
										),
										'polite'
									);
								} else {
									setTestModeModalOpen( true );
								}
							} }
						>
							{ getActionLabel() }
						</Button>
					}
				/>
				<StatusRow
					label={ __( 'Accepting payments', 'woocommerce-payments' ) }
					badge={ paymentsRow.badge }
					description={ paymentsRow.description }
				/>
				<StatusRow
					label={ __( 'Receiving payouts', 'woocommerce-payments' ) }
					badge={ payoutsRow.badge }
					description={ payoutsRow.description }
				/>
			</ul>
			{ isTestModeModalOpen && (
				<TestModeConfirmationModal
					onClose={ () => {
						recordEvent( 'wcpay_test_mode_modal_exit', {
							source: 'wcadmin-settings-screen',
						} );
						setTestModeModalOpen( false );
					} }
					onConfirm={ () => {
						recordEvent( 'wcpay_test_mode_enabled', {
							source: 'wcadmin-settings-screen',
						} );
						onChange( { is_test_mode_enabled: true } );
						setTestModeModalOpen( false );
						speak(
							__(
								'WooPayments is still accepting real payments. Save changes to switch to test mode.',
								'woocommerce-payments'
							),
							'polite'
						);
					} }
				/>
			) }
		</>
	);
};
