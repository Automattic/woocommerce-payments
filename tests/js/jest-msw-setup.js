/**
 * External dependencies
 */
import 'whatwg-fetch';

/**
 * Internal dependencies
 */
import { server } from './utilities/msw-server';
import { finalizeMswTest } from './jest-msw-lifecycle';

const unhandledRequests = [];

beforeAll( () => {
	server.listen( {
		onUnhandledRequest: ( { method, url } ) => {
			const request = `${ method } ${ url }`;
			unhandledRequests.push( request );
			throw new Error(
				`No matching MSW request handler for ${ request }`
			);
		},
	} );
} );

global[ finalizeMswTest ] = () => {
	const requests = unhandledRequests.splice( 0 );
	server.resetHandlers();

	// The application may catch a request failure before the test can see it.
	if ( requests.length ) {
		throw new Error(
			`Requests without matching MSW handlers:\n${ requests.join( '\n' ) }`
		);
	}
};

afterAll( () => {
	server.close();
} );
