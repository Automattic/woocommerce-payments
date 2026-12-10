/**
 * External dependencies
 */
import React, { useState } from 'react';
import { useEntityRecord } from '@wordpress/core-data';
import { Badge, CheckboxControl, Link, Stack, Text } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import TestModeConfirmationModal from '../settings/general-settings/test-mode-confirm-modal';
import { recordEvent } from 'wcpay/tracks';
type Settings = Record< string, unknown >;

export type EditProps = {
	data: Settings;
	onChange: ( edits: Settings ) => void;
};

const isTestAccount = ( item: Settings ) =>
	item.is_test_mode_onboarding === true;

// The settings endpoint reports the mode payments use, after test accounts, development mode and filters.
const isTestModeActive = ( item: Settings ) =>
	item.is_test_mode_enabled === true;

/**
 * Badge rendered in the collapsed `WooPayments connection` card header via DataForm `summary`.
 * It shows the saved mode, as the design system's settings page pattern asks for statuses, so an
 * unsaved change to the test mode checkbox doesn't claim that payments already changed.
 */
export const ConnectionStatusBadge = () => {
	const { kind, recordId } = wcpaySettingsScreenConfig;
	// The main page's entity is named after the record, as WooCommerce registers it.
	const { record } = useEntityRecord< Settings >( kind, recordId, recordId );
	if ( ! record ) {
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

/**
 * Expanded body of the `WooPayments connection` card: connection mode, accepting payments, and
 * receiving payouts. Uses a semantic list with `@wordpress/ui` primitives until `ItemGroup` ships
 * in `@wordpress/ui` (WordPress/gutenberg#86676).
 */
export const ConnectionDetails = ( { data, onChange }: EditProps ) => {
	const [ isTestModeModalOpen, setTestModeModalOpen ] = useState( false );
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
	const accountStatus = wcpaySettings.accountStatus;
	const paymentsEnabled = accountStatus?.paymentsEnabled === true;
	const depositsStatus =
		typeof data.deposit_status === 'string'
			? data.deposit_status
			: accountStatus?.deposits?.status;
	const payoutsEnabled = depositsStatus === 'enabled';
	const payoutsUrl = wcpaySettingsScreenConfig.payoutsUrl;
	const overviewUrl = wcpaySettingsScreenConfig.overviewUrl;

	return (
		<>
			{ /* `role="list"` keeps the list semantics that Safari drops from unstyled lists. */ }
			{ /* eslint-disable-next-line jsx-a11y/no-redundant-roles */ }
			<ul role="list" className="wcpay-settings-screen__item-group">
				<li className="wcpay-settings-screen__item-group-row">
					<Stack direction="column" gap="sm">
						<Stack direction="row" align="center" gap="sm">
							<Text className="wcpay-settings-screen__item-label">
								{ __(
									'Connection status',
									'woocommerce-payments'
								) }
							</Text>
							<ConnectionStatusBadge item={ data } />
						</Stack>
						{ /* A checkbox, not a button or switch: the change applies when the page is saved. */ }
						<CheckboxControl
							label={ __(
								'Enable test mode',
								'woocommerce-payments'
							) }
<<<<<<< HEAD
							description={ testModeDescription }
							checked={ isTest }
							disabled={ lockReason !== '' }
							onCheckedChange={ ( checked ) => {
								if ( checked ) {
									setTestModeModalOpen( true );
								} else {
									onChange( { is_test_mode_enabled: false } );
								}
							} }
						/>
=======
						</Text>
						<ConnectionStatusBadge />
>>>>>>> 8b04ab017 (refactor(settings): read the connection badge from the main page's saved record)
					</Stack>
				</li>

				<li className="wcpay-settings-screen__item-group-row">
					<Stack direction="column" gap="xs">
						<Stack direction="row" align="center" gap="sm">
							<Text className="wcpay-settings-screen__item-label">
								{ __(
									'Accepting payments',
									'woocommerce-payments'
								) }
							</Text>
							<Badge
								intent={ paymentsEnabled ? 'stable' : 'high' }
							>
								{ paymentsEnabled
									? __( 'Active', 'woocommerce-payments' )
									: __(
											'Restricted',
											'woocommerce-payments'
										) }
							</Badge>
						</Stack>
						<Text
							variant="body-sm"
							className="wcpay-settings-screen__item-muted"
						>
							{ paymentsEnabled ? (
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
									{ overviewUrl && (
										<Link href={ overviewUrl }>
											{ __(
												'View payments overview',
												'woocommerce-payments'
											) }
										</Link>
									) }
								</>
							) }
						</Text>
					</Stack>
				</li>

				<li className="wcpay-settings-screen__item-group-row">
					<Stack direction="column" gap="xs">
						<Stack direction="row" align="center" gap="sm">
							<Text className="wcpay-settings-screen__item-label">
								{ __(
									'Receiving payouts',
									'woocommerce-payments'
								) }
							</Text>
							<Badge
								intent={ payoutsEnabled ? 'stable' : 'high' }
							>
								{ payoutsEnabled
									? __( 'Active', 'woocommerce-payments' )
									: __(
											'Restricted',
											'woocommerce-payments'
										) }
							</Badge>
						</Stack>
						<Text
							variant="body-sm"
							className="wcpay-settings-screen__item-muted"
						>
							{ payoutsEnabled ? (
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
									{ overviewUrl && (
										<Link href={ overviewUrl }>
											{ __(
												'View payments overview',
												'woocommerce-payments'
											) }
										</Link>
									) }
								</>
							) }
						</Text>
					</Stack>
				</li>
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
