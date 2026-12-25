/**
 * External dependencies
 */
import React, { ReactNode, useEffect, useRef, useState } from 'react';
import { speak } from '@wordpress/a11y';
import apiFetch from '@wordpress/api-fetch';
import { useEntityRecord } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { Badge, CheckboxControl, Link, Stack, Text } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import TestModeConfirmationModal from '../settings/general-settings/test-mode-confirm-modal';
import { recordEvent } from 'wcpay/tracks';
import { getEntityTuple } from './settings-registry';
import { EditProps, Settings, isTestAccount, isTestModeActive } from './shared';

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

/**
 * Badge rendered in the collapsed `WooPayments connection` card header via DataForm `summary`.
 * It shows the saved mode, as the design system's settings page pattern asks for statuses, so an
 * unsaved change to the test mode checkbox doesn't claim that payments already changed.
 */
export const ConnectionStatusBadge = () => {
	const { kind, recordId } = wcpaySettingsScreenConfig;
	// The main page's entity is named after the record, as WooCommerce registers it.
	const { record } = useEntityRecord< Settings >( kind, recordId, recordId );
	// Nothing to show until the saved settings, with their mode, have loaded.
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

/** A status is unknown when it couldn't be loaded, so the card never reports a restriction it can't confirm. */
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

/** A row with a status badge and a description, or a retry message when the status couldn't be loaded. */
const StatusRow = ( {
	label,
	status,
	children,
}: {
	label: string;
	status: Status;
	children: ReactNode;
} ) => (
	<li className="wcpay-settings-screen__item-group-row">
		<Stack direction="column" gap="xs">
			<Stack direction="row" align="center" gap="sm">
				<Text variant="heading-md">{ label }</Text>
				{ status !== 'unknown' && (
					<Badge intent={ statusBadges[ status ].intent }>
						{ statusBadges[ status ].label() }
					</Badge>
				) }
			</Stack>
			<Text
				variant="body-sm"
				className="wcpay-settings-screen__item-muted"
			>
				{ status === 'unknown'
					? __(
							'This status couldn’t be loaded. Refresh the page to try again.',
							'woocommerce-payments'
						)
					: children }
			</Text>
		</Stack>
	</li>
);

/**
 * Expanded body of the `WooPayments connection` card: connection mode, accepting payments, and
 * receiving payouts. Uses a semantic list with `@wordpress/ui` primitives until `ItemGroup` ships
 * in `@wordpress/ui` (WordPress/gutenberg#86676).
 */
export const ConnectionDetails = ( { data, onChange }: EditProps ) => {
	const [ isTestModeModalOpen, setTestModeModalOpen ] = useState( false );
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

	const isTest = isTestModeActive( data );
	// The checkbox is disabled for these accounts, and its description says why.
	let lockReason = '';
	if ( data.is_dev_mode_enabled === true ) {
		lockReason = __(
			'You can’t change this while development mode is on.',
			'woocommerce-payments'
		);
	} else if ( isTestAccount( data ) ) {
		lockReason = __(
			'You can’t change this while using a test account.',
			'woocommerce-payments'
		);
	}
	const testModeDescription = [
		__(
			'In test mode, orders are simulated and customers aren’t charged.',
			'woocommerce-payments'
		),
		lockReason,
	]
		.filter( Boolean )
		.join( ' ' );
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
	// The setting is empty when its request failed, so the account's status is the fallback.
	const depositStatus =
		( typeof data.deposit_status === 'string' && data.deposit_status ) ||
		( accountStatus?.error ? undefined : accountStatus?.deposits?.status );
	const payoutsStatus = getStatus(
		depositStatus ? depositStatus === 'enabled' : undefined
	);
	const payoutsUrl = wcpaySettingsScreenConfig.payoutsUrl;
	const overviewUrl = wcpaySettingsScreenConfig.overviewUrl;
	const overviewLink = overviewUrl && (
		<Link href={ overviewUrl }>
			{ __( 'View payments overview', 'woocommerce-payments' ) }
		</Link>
	);

	return (
		<>
			{ /* `role="list"` keeps the list semantics that Safari drops from unstyled lists. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles */ }
			<ul role="list" className="wcpay-settings-screen__item-group">
				<li className="wcpay-settings-screen__item-group-row">
					<Stack direction="column" gap="sm">
						<Stack direction="row" align="center" gap="sm">
							<Text variant="heading-md">
								{ __(
									'Connection status',
									'woocommerce-payments'
								) }
							</Text>
							<ConnectionStatusBadge />
						</Stack>
						{ /* A checkbox, not a button or switch: the change applies when the page is saved. */ }
						<CheckboxControl
							label={ __(
								'Enable test mode',
								'woocommerce-payments'
							) }
							description={ testModeDescription }
							checked={ isTest }
							disabled={ lockReason !== '' || isSaving }
							onCheckedChange={ ( checked ) => {
								if ( isSaving ) {
									return;
								}
								if ( checked ) {
									setTestModeModalOpen( true );
								} else {
									recordEvent( 'wcpay_test_mode_disabled', {
										source: 'wcadmin-settings-screen',
									} );
									onChange( { is_test_mode_enabled: false } );
								}
							} }
						/>
					</Stack>
				</li>

				<StatusRow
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
				</StatusRow>
				<StatusRow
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
				</StatusRow>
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
