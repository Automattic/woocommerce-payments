/**
 * External dependencies
 */
import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';

/**
 * Internal dependencies
 */
import { klarnaSettingsUrl, useKlarnaAutoEnablementNotice } from '.';
import KlarnaAutoEnablementNoticeLayout from './notice';

/**
 * Notice shown at the top of the Overview and settings pages after Klarna was turned on automatically.
 *
 * "Leave Klarna on" and the close button dismiss every notice. "Turn off in Settings" only
 * navigates: the notice stays until Klarna is actually disabled.
 */
const KlarnaAutoEnablementNotice: React.FC = () => {
	const { notice, dismiss } = useKlarnaAutoEnablementNotice();

	if ( ! notice ) {
		return null;
	}

	return (
		<KlarnaAutoEnablementNoticeLayout
			title={ __(
				'Klarna was turned on automatically',
				'woocommerce-payments'
			) }
			onDismiss={ dismiss }
			actions={
				<>
					<Button
						variant="primary"
						onClick={ dismiss }
						size="compact"
					>
						{ __( 'Leave Klarna on', 'woocommerce-payments' ) }
					</Button>
					<Button
						variant="secondary"
						href={ klarnaSettingsUrl }
						size="compact"
					>
						{ __( 'Turn off in Settings', 'woocommerce-payments' ) }
					</Button>
				</>
			}
		>
			{ sprintf(
				/* translators: %s: WooPayments version, e.g. 11.4.0. */
				__(
					"Eligible customers can now choose Klarna at checkout, following your store's update to WooPayments %s. You can turn it off anytime.",
					'woocommerce-payments'
				),
				notice.pluginVersion
			) }
		</KlarnaAutoEnablementNoticeLayout>
	);
};

export default KlarnaAutoEnablementNotice;
