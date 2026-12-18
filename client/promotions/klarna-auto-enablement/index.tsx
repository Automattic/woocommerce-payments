/**
 * External dependencies
 */
import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Button, ExternalLink } from '@wordpress/components';

/**
 * Internal dependencies
 */
import BannerNotice from 'wcpay/components/banner-notice';
import {
	klarnaLearnMoreUrl,
	klarnaSettingsUrl,
	useKlarnaAutoEnablementNotice,
} from './hooks';
import './notice.scss';

/**
 * Notice shown at the top of the Overview and settings pages after Klarna was turned on automatically.
 *
 * "Leave Klarna on" and the close button dismiss every notice. "Turn off in Settings" only
 * navigates: the notice stays until Klarna is actually disabled.
 *
 * The actions row is rendered here rather than through `BannerNotice`'s `actions`, which only renders buttons,
 * so "Learn more" can sit in the same row. It keeps `BannerNotice`'s class and button props.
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
			<div className="wcpay-banner-notice__actions">
				<Button
					variant="primary"
					onClick={ dismiss }
					__next40pxDefaultSize
				>
					{ __( 'Leave Klarna on', 'woocommerce-payments' ) }
				</Button>
				<Button
					variant="link"
					href={ klarnaSettingsUrl }
					__next40pxDefaultSize
				>
					{ __( 'Turn off in Settings', 'woocommerce-payments' ) }
				</Button>
				<ExternalLink
					className="wcpay-klarna-auto-enablement-notice__learn-more"
					href={ klarnaLearnMoreUrl }
				>
					{ __( 'Learn more', 'woocommerce-payments' ) }
				</ExternalLink>
			</div>
		</BannerNotice>
	);
};

export default KlarnaAutoEnablementNotice;
