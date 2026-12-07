/**
 * Internal dependencies
 */
import { getResourceId } from '../data';

describe( 'General data store utility functions', () => {
	test( 'getResourceId returns the right string', () => {
		const query = { perPage: '100', paged: '13' };
		expect( getResourceId( query ) ).toBe(
			'{"paged":"13","perPage":"100"}'
		);
	} );
} );
