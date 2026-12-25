/** @format **/

/**
 * External dependencies
 */
import { Link } from '@woocommerce/components';
import React from 'react';

/**
 * Internal dependencies.
 */

const OrderLink = ( props: {
	order: null | OrderDetails | SubscriptionDetails;
} ): JSX.Element => {
	const order = props.order;
	if ( order && order.number ) {
		return (
			<Link href={ order.url } type="external">
				{ order.number }
			</Link>
		);
	}

	return <span>&ndash;</span>;
};

/**
 * Shows the order ID, linked to the order when it is found on the store.
 *
 * `fallbackId` is the order ID the platform saved at payment time, which is
 * what the CSV exports carry. It is shown as plain text when the order can't
 * be found on the store, for example after it was deleted.
 */
export const OrderIdLink = ( props: {
	order: null | undefined | OrderDetails;
	fallbackId?: null | number;
} ): JSX.Element => {
	const { order, fallbackId } = props;
	if ( order?.id ) {
		return (
			<Link href={ order.url } type="external">
				{ order.id }
			</Link>
		);
	}

	if ( fallbackId ) {
		return <span>{ fallbackId }</span>;
	}

	return <span>&ndash;</span>;
};

export default OrderLink;
