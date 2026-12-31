/**
 * External dependencies
 */
import React from 'react';

/**
 * Internal dependencies
 */
import BannerNotice from 'wcpay/components/banner-notice';
import {
	getKlarnaAutoEnablementNoticeMessage,
	useKlarnaAutoEnablementNotice,
} from './hooks';
import './notice.scss';

/**
 * Notice below Klarna's settings row after Klarna was turned on automatically.
 *
 * Shows while the other notices do; dismissing it dismisses them all. Unchecking Klarna dismisses them too.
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
				{ getKlarnaAutoEnablementNoticeMessage( notice.pluginVersion ) }
			</p>
		</BannerNotice>
	);
};

export default KlarnaAutoEnablementMethodNotice;
