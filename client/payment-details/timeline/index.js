/** @format **/

/**
 * External dependencies
 */
import { __ } from '@wordpress/i18n';
import { Timeline } from '@woocommerce/components';
/**
 * Internal dependencies
 */
import { Card, CardBody, CardHeader } from 'wcpay/components/card';
import { useTimeline } from 'wcpay/data/timeline';
import mapTimelineEvents from './map-events';
import { hasFailedToLoad } from '../utils/has-failed-to-load';
import Loadable, { LoadableBlock } from 'components/loadable';

import './style.scss';

const PaymentDetailsTimeline = ( {
	paymentIntentId,
	bankName,
	disputeOrder,
	onRefund,
	klarnaLossReasons,
	releasedTransactionIds,
} ) => {
	const { timeline, timelineError, isLoading } =
		useTimeline( paymentIntentId );

	const items = mapTimelineEvents(
		timeline,
		bankName,
		disputeOrder,
		onRefund,
		klarnaLossReasons,
		releasedTransactionIds
	);

	return (
		<Card size="large">
			<CardHeader>
				<Loadable
					isLoading={ isLoading }
					value={ __( 'Timeline', 'woocommerce-payments' ) }
				/>
			</CardHeader>
			<CardBody>
				<LoadableBlock isLoading={ isLoading } numLines={ 3 }>
					{ hasFailedToLoad( timeline, timelineError ) ? (
						__(
							'Error while loading timeline',
							'woocommerce-payments'
						)
					) : (
						// Older WooCommerce versions ignore the timezone prop and keep the previous browser-timezone behavior.
						<Timeline items={ items } timezone="site" />
					) }
				</LoadableBlock>
				<LoadableBlock isLoading={ isLoading } numLines={ 3 } />
				<LoadableBlock isLoading={ isLoading } numLines={ 3 } />
				<LoadableBlock isLoading={ isLoading } numLines={ 3 } />
			</CardBody>
		</Card>
	);
};

export default PaymentDetailsTimeline;
