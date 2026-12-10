/**
 * External dependencies
 */
<<<<<<< HEAD
import React, { useState } from 'react';
=======
import React, { useId } from 'react';
>>>>>>> 85f1a7a19 (fix(settings): explain the locked live mode switch and use an informational test badge)
import { Badge, Button, Link, Stack, Text } from '@wordpress/ui';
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

/** Badge rendered in the collapsed `WooPayments connection` card header via DataForm `summary`. */
export const ConnectionStatusBadge = ( { item }: { item: Settings } ) => {
	const isTest = isTestModeActive( item );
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
	const isDevMode = data.is_dev_mode_enabled === true;
	const isLocked = isTestAccount( data ) || isDevMode;
	const statusDescriptionId = useId();
	let statusDescription = __(
		'WooPayments is accepting real payments.',
		'woocommerce-payments'
	);
	if ( isTest ) {
		statusDescription = isDevMode
			? __(
					'Your store is in development mode, so payments are simulated.',
					'woocommerce-payments'
				)
			: __(
					'WooPayments is in test mode. Orders are simulated and customers won’t be charged.',
					'woocommerce-payments'
				);
	}
	if ( isDevMode ) {
		// The button below is disabled in development mode, and this says why.
		statusDescription = `${ statusDescription } ${ __(
			'You can’t switch modes while development mode is on.',
			'woocommerce-payments'
		) }`;
	}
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
					<Stack
						direction="row"
						justify="space-between"
						align="center"
						gap="md"
					>
						<Stack direction="column" gap="xs">
							<Stack direction="row" align="center" gap="sm">
								<Text className="wcpay-settings-screen__item-label">
									{ __(
										'Connection status',
										'woocommerce-payments'
									) }
								</Text>
								<Badge
									intent={
										isTest ? 'informational' : 'stable'
									}
								>
									{ isTest
										? __( 'Test', 'woocommerce-payments' )
										: __( 'Live', 'woocommerce-payments' ) }
								</Badge>
							</Stack>
							<Text
								id={ statusDescriptionId }
								variant="body-sm"
								className="wcpay-settings-screen__item-muted"
							>
								{ statusDescription }
							</Text>
						</Stack>
						<Button
							className="wcpay-settings-screen__connection-action"
							variant="outline"
							size="compact"
							disabled={ isLocked }
							aria-describedby={ statusDescriptionId }
							onClick={ () => {
								if ( isTest ) {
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
