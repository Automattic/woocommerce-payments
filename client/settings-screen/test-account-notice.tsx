/**
 * External dependencies
 */
import React, { useState } from 'react';
import { Notice } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import SetupLivePaymentsModal from 'wcpay/components/sandbox-mode-switch-to-live-notice/modal';
import { recordEvent } from 'wcpay/tracks';

/** Tells a test account's owner, above the settings, how to start taking real payments. */
const TestAccountNotice = () => {
	const [ isModalOpen, setModalOpen ] = useState( false );
	return (
		<>
			<Notice.Root intent="info">
				<Notice.Title>
					{ __(
						'You’re using a test account',
						'woocommerce-payments'
					) }
				</Notice.Title>
				<Notice.Description>
					{ __(
						'Provide additional details about your business so you can begin accepting real payments.',
						'woocommerce-payments'
					) }
				</Notice.Description>
				<Notice.Actions>
					<Notice.ActionButton
						variant="solid"
						onClick={ () => {
							recordEvent(
								'wcpay_settings_setup_live_payments_click',
								{
									source: 'wcadmin-settings-screen',
								}
							);
							setModalOpen( true );
						} }
					>
						{ __( 'Activate payments', 'woocommerce-payments' ) }
					</Notice.ActionButton>
					<Notice.ActionLink
						href="https://woocommerce.com/document/woopayments/testing-and-troubleshooting/test-accounts/"
						openInNewTab
					>
						{ __( 'Learn more', 'woocommerce-payments' ) }
					</Notice.ActionLink>
				</Notice.Actions>
			</Notice.Root>
			{ isModalOpen && (
				<SetupLivePaymentsModal
					from="WCPAY_SETTINGS_SCREEN"
					source="wcadmin-settings-screen"
					onClose={ () => setModalOpen( false ) }
				/>
			) }
		</>
	);
};

export default TestAccountNotice;
