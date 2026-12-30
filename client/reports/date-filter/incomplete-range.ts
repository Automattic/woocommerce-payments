/** @format */

/**
 * External dependencies
 */
import type { Filter } from '@wordpress/dataviews/wp';

/**
 * Whether only one end of a date range is picked. DataViews reports a range
 * after the first of the two clicks in its calendar, with '' for the other end.
 */
export const isIncompleteRange = ( filter: Filter ): boolean =>
	Array.isArray( filter.value ) && filter.value.some( ( date ) => ! date );
