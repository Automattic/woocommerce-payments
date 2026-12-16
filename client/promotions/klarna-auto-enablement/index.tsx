/**
 * External dependencies
 */
import React from 'react';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import BannerNotice from 'wcpay/components/banner-notice';
import { klarnaSettingsUrl, useKlarnaAutoEnablementNotice } from './hooks';
import './notice.scss';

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
		<BannerNotice
			className="wcpay-klarna-auto-enablement-notice"
			icon
			onRemove={ dismiss }
			actions={ [
				{
					label: __( 'Leave Klarna on', 'woocommerce-payments' ),
					variant: 'primary',
					onClick: dismiss,
				},
				{
					label: __( 'Turn off in Settings', 'woocommerce-payments' ),
					url: klarnaSettingsUrl,
				},
			] }
		>
			<p className="wcpay-klarna-auto-enablement-notice__title">
				{ __(
					'Klarna was turned on automatically',
					'woocommerce-payments'
				) }
			</p>
			<p className="wcpay-klarna-auto-enablement-notice__text">
				{ sprintf(
					/* translators: %s: WooPayments version, e.g. 11.4.0. */
					__(
						"Eligible customers can now choose Klarna at checkout, following your store's update to WooPayments %s. You can turn it off anytime.",
						'woocommerce-payments'
					),
					notice.pluginVersion
				) }
			</p>
		</BannerNotice>
	);
};

export default KlarnaAutoEnablementNotice;
