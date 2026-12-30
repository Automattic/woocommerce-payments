/**
 * External dependencies
 */
import React, { ReactNode, useEffect, useRef, useState } from 'react';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { useEntityRecord } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { Badge, Button, Link, Stack, Text } from '@wordpress/ui';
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

const useSaveState = () =>
	useSelect( ( select ) => {
		const core = select( 'core' ) as
			| {
					isSavingEntityRecord?: ( ...args: string[] ) => boolean;
					getLastEntitySaveError?: ( ...args: string[] ) => unknown;
			  }
			| undefined;
		const entity = getEntityTuple();
		return {
			isSaving: Boolean( core?.isSavingEntityRecord?.( ...entity ) ),
			savingError: core?.getLastEntitySaveError?.( ...entity ),
		};
	}, [] );

export const ConnectionStatusBadge = () => {
	const { kind, recordId } = wcpaySettingsScreenConfig;
	const { record } = useEntityRecord< Settings >( kind, recordId, recordId );
	if ( typeof record?.is_test_mode_enabled !== 'boolean' ) {
		return null;
	}
	const isTest = isTestModeActive( record );
	return (
		<Badge intent={ isTest ? 'informational' : 'stable' }>
			{ isTest
				? __( 'Test', 'woocommerce-payments' )
				: __( 'Live', 'woocommerce-payments' ) }
		</Badge>
	);
};

type Status = 'active' | 'restricted' | 'disabled' | 'unknown';

const getStatus = ( isActive: boolean | undefined ): Status => {
	if ( typeof isActive !== 'boolean' ) {
		return 'unknown';
	}
	return isActive ? 'active' : 'restricted';
};

const statusBadges: Record<
	Exclude< Status, 'unknown' >,
	{ intent: 'stable' | 'high' | 'none'; label: () => string }
> = {
	active: {
		intent: 'stable',
		label: () => __( 'Active', 'woocommerce-payments' ),
	},
	restricted: {
		intent: 'high',
		label: () => __( 'Restricted', 'woocommerce-payments' ),
	},
	disabled: {
		intent: 'none',
		label: () => __( 'Disabled', 'woocommerce-payments' ),
	},
};

const StatusRow = ( {
	label,
	badge,
	description,
	action,
}: {
	label: string;
	badge?: ReactNode;
	description: ReactNode;
	action?: ReactNode;
} ) => {
	const content = (
		<Stack
			direction="column"
			gap="xs"
			className="wcpay-settings-screen__item-group-text"
		>
			<Stack direction="row" align="center" gap="sm">
				<Text variant="heading-md">{ label }</Text>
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

const AccountStatusRow = ( {
	label,
	status,
	children,
}: {
	label: string;
	status: Status;
	children: ReactNode;
} ) => (
	<StatusRow
		label={ label }
		badge={
			status !== 'unknown' ? (
				<Badge intent={ statusBadges[ status ].intent }>
					{ statusBadges[ status ].label() }
				</Badge>
			) : undefined
		}
		description={
			status === 'unknown'
				? __(
						'This status couldn’t be loaded. Refresh the page to try again.',
						'woocommerce-payments'
					)
				: children
		}
	/>
);

/**
 * Expanded body of the `WooPayments connection` card: connection mode, accepting payments, and
 * receiving payouts. Uses a semantic list with `@wordpress/ui` primitives until `ItemGroup` ships
 * in `@wordpress/ui` (WordPress/gutenberg#86676).
 */
export const ConnectionDetails = ( { data, onChange }: EditProps ) => {
	const [ isTestModeModalOpen, setTestModeModalOpen ] = useState( false );
	const { kind, recordId, payoutsUrl, overviewUrl } =
		wcpaySettingsScreenConfig;
	const { record: savedRecord } = useEntityRecord< Settings >(
		kind,
		recordId,
		recordId
	);
	const { isSaving, savingError } = useSaveState();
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
			const [ entityKind, entityName, entityRecordId ] = getEntityTuple();
			const baseURL = wcpaySettingsScreenConfig?.baseURL;
			if ( baseURL && coreDispatch?.receiveEntityRecords ) {
				apiFetch< Settings >( {
					path: `${ baseURL }/${ entityRecordId }`,
				} )
					.then( ( latest ) => {
						if ( ! cancelled && latest ) {
							coreDispatch.receiveEntityRecords?.(
								entityKind,
								entityName,
								[ latest ]
							);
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
	const paymentsStatus: Status = isGatewayDisabled
		? 'disabled'
		: getStatus(
				accountStatus?.error
					? undefined
					: accountStatus?.paymentsEnabled
			);
	const depositStatus =
		( typeof data.deposit_status === 'string' && data.deposit_status ) ||
		( accountStatus?.error ? undefined : accountStatus?.deposits?.status );
	const payoutsStatus = getStatus(
		depositStatus ? depositStatus === 'enabled' : undefined
	);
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
			{ /* `role="list"` keeps the list semantics that Safari drops from unstyled lists. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles */ }
			<ul role="list" className="wcpay-settings-screen__item-group">
				<StatusRow
					label={ __( 'Connection status', 'woocommerce-payments' ) }
					badge={ <ConnectionStatusBadge /> }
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

				<AccountStatusRow
					label={ __( 'Accepting payments', 'woocommerce-payments' ) }
					status={ paymentsStatus }
				>
					{ paymentsStatus === 'disabled' &&
						__(
							'WooPayments is disabled at checkout.',
							'woocommerce-payments'
						) }
					{ paymentsStatus === 'active' &&
						__(
							'Customers can pay at checkout.',
							'woocommerce-payments'
						) }
					{ paymentsStatus === 'restricted' && (
						<>
							{ __(
								'Payments are currently restricted.',
								'woocommerce-payments'
							) }{ ' ' }
							{ overviewLink }
						</>
					) }
				</AccountStatusRow>
				<AccountStatusRow
					label={ __( 'Receiving payouts', 'woocommerce-payments' ) }
					status={ payoutsStatus }
				>
					{ payoutsStatus === 'active' && (
						<>
							{ __(
								'Payouts are sent to your bank account.',
								'woocommerce-payments'
							) }{ ' ' }
							{ payoutsUrl && (
								<Link href={ payoutsUrl }>
									{ __(
										'View payouts',
										'woocommerce-payments'
									) }
								</Link>
							) }
						</>
					) }
					{ payoutsStatus === 'restricted' && (
						<>
							{ __(
								'Payouts are currently unavailable.',
								'woocommerce-payments'
							) }{ ' ' }
							{ overviewLink }
						</>
					) }
				</AccountStatusRow>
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
