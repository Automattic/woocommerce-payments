/**
 * Internal dependencies
 */
import {
	getCardReaders,
	getCardReaderStats,
	getCardReaderStatsError,
} from '../selectors';

describe( 'Card reader selectors', () => {
	test.each( [
		[ 'getCardReaders', getCardReaders ],
		[ 'getCardReaderStats', getCardReaderStats ],
		[ 'getCardReaderStatsError', getCardReaderStatsError ],
	] )(
		'%s returns the same empty object on every call before data arrives',
		( name, selector ) => {
			const state = { readers: {} };

			expect( selector( state, 'ch_mock' ) ).toEqual( {} );
			expect( selector( state, 'ch_mock' ) ).toBe(
				selector( state, 'ch_mock' )
			);
		}
	);
} );
