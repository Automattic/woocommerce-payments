/** @format */

/**
 * Internal dependencies
 */
import { getLoans } from '../selectors';

describe( 'Capital selectors', () => {
	test( 'getLoans returns the same empty list on every call before data arrives', () => {
		const loans = getLoans( {} );

		expect( loans ).toStrictEqual( [] );
		expect( getLoans( {} ) ).toBe( loans );
	} );
} );
