/**
 * External dependencies
 */
import React, { useState } from 'react';
import { Badge, Button, Link, Stack, Text } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import TestModeConfirmationModal from '../settings/general-settings/test-mode-confirm-modal';
import { recordEvent } from 'wcpay/tracks';
import {
	EditProps,
	Settings,
	isTestModeActive,
	isTestModeLocked,
} from './shared';

/** Badge rendered in the collapsed `WooPayments connection` card header via DataForm `summary`. */
export const ConnectionStatusBadge = ( { item }: { item: Settings } ) => {
	const isTest = isTestModeActive( item );
	return (
		<Badge intent={ isTest ? 'medium' : 'stable' }>
			{ isTest
				? __( 'Test', 'woocommerce-payments' )
				: __( 'Live', 'woocommerce-payments' ) }
		</Badge>
	);
};

const ActiveBadge = ( { active }: { active: boolean } ) => (
	<Badge intent={ active ? 'stable' : 'high' }>
		{ active
			? __( 'Active', 'woocommerce-payments' )
			: __( 'Restricted', 'woocommerce-payments' ) }
	</Badge>
);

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
		<Stack direction="column" gap="xs">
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
	const isTest = isTestModeActive( data );
	const isDevMode = data.is_dev_mode_enabled === true;
	const isLocked = isTestModeLocked( data );
	const devModeHintId = 'wcpay-settings-screen-dev-mode-hint';
	const accountStatus = wcpaySettings.accountStatus;
	const paymentsEnabled = accountStatus?.paymentsEnabled === true;
	const depositsStatus =
		typeof data.deposit_status === 'string'
			? data.deposit_status
			: accountStatus?.deposits?.status;
	const payoutsEnabled = depositsStatus === 'enabled';
	const { payoutsUrl, overviewUrl } = wcpaySettingsScreenConfig;
	const overviewLink = overviewUrl && (
		<Link href={ overviewUrl }>
			{ __( 'View payments overview', 'woocommerce-payments' ) }
		</Link>
	);

	return (
		<>
			<ul className="wcpay-settings-screen__item-group">
				<StatusRow
					label={ __( 'Connection status', 'woocommerce-payments' ) }
					badge={ <ConnectionStatusBadge item={ data } /> }
					description={
						isTest ? (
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
						) : (
							__(
								'WooPayments is accepting real payments.',
								'woocommerce-payments'
							)
						)
					}
					action={
						<Button
							className="wcpay-settings-screen__connection-action"
							variant="outline"
							size="compact"
							disabled={ isLocked }
							aria-describedby={
								isDevMode ? devModeHintId : undefined
							}
							onClick={ () => {
								if ( isTest ) {
									recordEvent( 'wcpay_test_mode_disabled', {
										source: 'wcadmin-settings-screen',
									} );
									onChange( { is_test_mode_enabled: false } );
								} else {
									setTestModeModalOpen( true );
								}
							} }
						>
							{ isTest
								? __(
										'Switch to live mode',
										'woocommerce-payments'
									)
								: __(
										'Switch to test mode',
										'woocommerce-payments'
									) }
						</Button>
					}
				/>
				<StatusRow
					label={ __( 'Accepting payments', 'woocommerce-payments' ) }
					badge={ <ActiveBadge active={ paymentsEnabled } /> }
					description={
						paymentsEnabled ? (
							__(
								'Customers can pay at checkout.',
								'woocommerce-payments'
							)
						) : (
							<>
								{ __(
									'Payments are currently restricted.',
									'woocommerce-payments'
								) }{ ' ' }
								{ overviewLink }
							</>
						)
					}
				/>
				<StatusRow
					label={ __( 'Receiving payouts', 'woocommerce-payments' ) }
					badge={ <ActiveBadge active={ payoutsEnabled } /> }
					description={
						payoutsEnabled ? (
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
						) : (
							<>
								{ __(
									'Payouts are currently unavailable.',
									'woocommerce-payments'
								) }{ ' ' }
								{ overviewLink }
							</>
						)
					}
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
					} }
				/>
			) }
		</>
	);
};
