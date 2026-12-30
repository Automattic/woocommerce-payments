/** @format */

/**
 * External dependencies
 */
import { __, sprintf } from '@wordpress/i18n';
import moment from 'moment';

/**
 * Internal dependencies
 */
import type { Account, Overview } from 'wcpay/types/account-overview';
import { formatDateTimeFromString } from 'wcpay/utils/date-time';
import { arePayoutsPaused } from '../utils';

interface UnavailableReason {
	id: 'paused' | 'recent_payout' | 'limits' | 'no_funds' | 'unavailable';
	text: string;
	link?: { label: string; href: string };
}

const documentation = 'https://woocommerce.com/document/woopayments/payouts/';

/**
 * Formats the time from which a payout can be made, in the store's timezone. It has no seconds, so it is the full minute
 * after them, never one that is too early.
 */
const formatNextTime = ( time: string ) =>
	formatDateTimeFromString(
		moment
			.utc( time )
			.add( 59, 'seconds' )
			.startOf( 'minute' )
			.toISOString(),
		{ includeTime: true, includeTimezone: true, separator: ', ' }
	);

/** Whether a currency has money, pending or available. An instant payout can take both. */
const hasFunds = ( { pending, available }: Overview ) =>
	( pending?.amount ?? 0 ) + ( available?.amount ?? 0 ) > 0;

/**
 * Says why no instant payout can be made. The server only says it of a recent payout, with the time from which the next
 * one can be made. The others are what the balance and the account tell.
 *
 * @param account    The account, or null when it could not be read.
 * @param currencies The balances, none of which can be paid out. An account that is not eligible has no instant one.
 */
export const getUnavailableReason = (
	account: Account | null,
	currencies: Overview[]
): UnavailableReason => {
	if ( arePayoutsPaused( account ) ) {
		return {
			id: 'paused',
			text: __( 'Payouts are paused.', 'woocommerce-payments' ),
			link: {
				label: __( 'See why', 'woocommerce-payments' ),
				href: `${ documentation }why-payouts-suspended/`,
			},
		};
	}

	const offered = currencies.filter( ( { instant } ) => instant );
	const nextTime = offered
		.map( ( { instant } ) => instant?.next_allowed_at )
		.find( ( time ) => time && moment.utc( time ).isAfter( moment() ) );
	if ( nextTime ) {
		return {
			id: 'recent_payout',
			text: sprintf(
				/* translators: %s: a date and a time. */
				__(
					'You can get one instant payout every 24 hours. The next one is possible from %s.',
					'woocommerce-payments'
				),
				formatNextTime( nextTime )
			),
		};
	}

	// It is too little, or the most for one day has gone out. It is not known which.
	if ( offered.some( hasFunds ) ) {
		return {
			id: 'limits',
			text: __(
				"An instant payout isn't possible right now.",
				'woocommerce-payments'
			),
			link: {
				label: __(
					'Learn about payout limits',
					'woocommerce-payments'
				),
				href: `${ documentation }instant-payouts/#payout-limits`,
			},
		};
	}

	if ( offered.length ) {
		return {
			id: 'no_funds',
			text: __(
				'No funds are available for an instant payout right now.',
				'woocommerce-payments'
			),
		};
	}

	return {
		id: 'unavailable',
		text: __(
			'Instant payouts are currently unavailable for your account.',
			'woocommerce-payments'
		),
		link: {
			label: __(
				'Learn about eligibility requirements',
				'woocommerce-payments'
			),
			href: `${ documentation }instant-payouts/`,
		},
	};
};
