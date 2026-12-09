/** @format */

/**
 * Internal dependencies
 */
import * as dateFilterExports from '../index';

describe( 'date filter module exports', () => {
	it( 'parses date filters through the barrel export', () => {
		expect(
			dateFilterExports.parseDateFilterFromQuery( {
				date_between: [ '2026-05-18', '2026-05-18' ],
			} )
		).toEqual( {
			operator: 'on',
			value: '2026-05-18',
		} );
	} );

	it( 'serializes date filters through the barrel export', () => {
		expect(
			dateFilterExports.serializeDateFilterToQuery( {
				operator: 'before',
				value: '2026-05-18',
			} )
		).toMatchObject( {
			date_before: '2026-05-18',
		} );
	} );
} );
