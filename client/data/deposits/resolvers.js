/** @format */

/**
 * External dependencies
 */
import { apiFetch } from '@wordpress/data-controls';
import { controls } from '@wordpress/data';
import { addQueryArgs } from '@wordpress/url';
import { __ } from '@wordpress/i18n';
import moment from 'moment';

/**
 * Internal dependencies
 */
import { encodePathSegment } from 'utils/path-segment';
import { NAMESPACE } from '../constants';
import { DEPOSITS_STORE_NAME as STORE_NAME } from '../store-names';
import {
	updateDeposit,
	updateDeposits,
	updateDepositsCount,
	updateErrorForDepositQuery,
	updateDepositsSummary,
	updateErrorForDepositsSummary,
	updateAllDepositsOverviews,
	updateErrorForAllDepositsOverviews,
} from './actions';

/**
 * Retrieve a single deposit from the deposits API.
 *
 * @param {string} id Identifier for specified deposit to retrieve.
 */
export function* getDeposit( id ) {
	try {
		const result = yield apiFetch( {
			path: `${ NAMESPACE }/deposits/${ encodePathSegment( id ) }`,
		} );
		yield updateDeposit( result );
	} catch ( e ) {
		yield controls.dispatch(
			'core/notices',
			'createErrorNotice',
			__( 'Error retrieving payout.', 'woocommerce-payments' )
		);
	}
}

/**
 * Retrieve all deposits' overviews from the deposits API.
 */
export function* getAllDepositsOverviews() {
	const path = addQueryArgs( `${ NAMESPACE }/deposits/overview-all` );

	try {
		const result = yield apiFetch( { path } );
		yield updateAllDepositsOverviews( result );
	} catch ( e ) {
		yield controls.dispatch(
			'core/notices',
			'createErrorNotice',
			__(
				"Error retrieving all payouts' overviews.",
				'woocommerce-payments'
			)
		);
		yield updateErrorForAllDepositsOverviews( e );
	}
}

/**
 * Converts a date filter value to the bound of a whole UTC day.
 *
 * A bank payout's date is a calendar day at midnight UTC, so the bounds of a
 * day in the site timezone would select the payouts of a neighbouring day.
 *
 * @param {string}  date       Date to bound, as YYYY-MM-DD; only the date part of a date-time counts.
 * @param {boolean} upperBound Whether to return the day's last second instead of its first.
 *
 * @return {string} UTC date-time as YYYY-MM-DD HH:MM:SS, or the value as given when it is empty or not a date.
 */
const formatPayoutDayBound = ( date, upperBound = false ) => {
	const day = moment.utc( date );
	if ( ! date || ! day.isValid() ) {
		return date;
	}

	return `${ day.locale( 'en' ).format( 'YYYY-MM-DD' ) } ${
		upperBound ? '23:59:59' : '00:00:00'
	}`;
};

const formatQueryFilters = ( query ) => ( {
	user_email: query.userEmail,
	match: query.match,
	store_currency_is: query.storeCurrencyIs,
	date_before: formatPayoutDayBound( query.dateBefore, true ),
	date_after: formatPayoutDayBound( query.dateAfter ),
	date_between: query.dateBetween && [
		formatPayoutDayBound( query.dateBetween[ 0 ] ),
		formatPayoutDayBound( query.dateBetween[ 1 ], true ),
	],
	status_is: query.statusIs,
	status_is_not: query.statusIsNot,
	locale: query.locale,
} );

export const payoutsDownloadEndpoint = `${ NAMESPACE }/deposits/download`;
export function getPayoutsCSVRequestURL( query ) {
	const path = addQueryArgs(
		payoutsDownloadEndpoint,
		formatQueryFilters( query )
	);

	return path;
}

/**
 * Retrieves a series of deposits from the deposits list API.
 *
 * @param {string} query Data on which to parameterize the selection.
 */
export function* getDeposits( query ) {
	const path = addQueryArgs( `${ NAMESPACE }/deposits`, {
		page: query.paged,
		pagesize: query.perPage,
		sort: query.orderby,
		direction: query.order,
		...formatQueryFilters( query ),
	} );

	try {
		const results = yield apiFetch( { path } ) || {};

		yield updateDeposits( query, results.data );
		yield updateDepositsCount( results.total_count );

		// Update resolution state on getDeposit selector for each result.
		for ( const i in results.data ) {
			yield controls.dispatch(
				STORE_NAME,
				'finishResolution',
				'getDeposit',
				[ results.data[ i ].id ]
			);
		}
	} catch ( e ) {
		yield controls.dispatch(
			'core/notices',
			'createErrorNotice',
			__( 'Error retrieving payouts.', 'woocommerce-payments' )
		);
		yield updateErrorForDepositQuery( query, null, e );
	}
}

/**
 * Retrieves the deposits summary from the summary API.
 *
 * @param {string} query Data on which to parameterize the selection.
 */
export function* getDepositsSummary( query ) {
	const path = addQueryArgs(
		`${ NAMESPACE }/deposits/summary`,
		formatQueryFilters( query )
	);

	try {
		const summary = yield apiFetch( { path } );
		yield updateDepositsSummary( query, summary );
	} catch ( e ) {
		yield updateErrorForDepositsSummary( query, null, e );
	}
}
