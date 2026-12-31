/** @format */

/**
 * Internal dependencies
 */
import { getFile, getFileError } from '../selectors';

describe( 'Files selectors', () => {
	test.each( [
		[ 'getFile', getFile ],
		[ 'getFileError', getFileError ],
	] )(
		'%s returns the same empty object on every call before data arrives',
		( name, selector ) => {
			const empty = selector( {}, 'file_mock' );

			expect( empty ).toStrictEqual( {} );
			expect( selector( {}, 'file_mock' ) ).toBe( empty );
		}
	);
} );
