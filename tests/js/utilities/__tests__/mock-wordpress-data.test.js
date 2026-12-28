/**
 * Internal dependencies
 */
import { mockWordPressData } from '../mock-wordpress-data';

const isRealPackageLoaded = () =>
	require.resolve( '@wordpress/data' ) in require.cache;

describe( 'mockWordPressData', () => {
	it( 'loads the real package only when a test needs more than the replacements', () => {
		const useSelect = jest.fn();
		const data = mockWordPressData( { useSelect } );

		expect( data.useSelect ).toBe( useSelect );
		expect( isRealPackageLoaded() ).toBe( false );

		expect( data.combineReducers( {} )() ).toEqual( {} );
		expect( isRealPackageLoaded() ).toBe( true );
	} );
} );
