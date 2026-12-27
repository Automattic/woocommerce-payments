/**
 * External dependencies
 */
import React from 'react';
import { __, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import BannerNotice from 'wcpay/components/banner-notice';
import { useKlarnaAutoEnablementNotice } from './hooks';
import './notice.scss';

/**
 * Notice below Klarna's settings row after Klarna was turned on automatically.
 *
 * Shows while the other notices do; dismissing it dismisses them all. Unchecking Klarna dismisses them too (see
 * `PaymentMethod`).
 */
const KlarnaAutoEnablementMethodNotice: React.FC = () => {
	const { notice, dismiss } = useKlarnaAutoEnablementNotice();

	if ( ! notice ) {
		return null;
	}

	return (
		<BannerNotice
			className="wcpay-klarna-auto-enablement-notice"
			icon
			onRemove={ dismiss }
		>
			<p className="wcpay-klarna-auto-enablement-notice__text">
				{ sprintf(
					/* translators: %s: WooPayments version, e.g. 11.4.0. */
					__(
						'Klarna was turned on automatically when your store updated to WooPayments %s.',
						'woocommerce-payments'
					),
					notice.pluginVersion
				) }
			</p>
		</BannerNotice>
	);
};

export default KlarnaAutoEnablementMethodNotice;
