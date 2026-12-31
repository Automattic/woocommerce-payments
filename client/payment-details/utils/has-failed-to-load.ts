/**
 * External dependencies
 */
import { isEmpty } from 'lodash';

/**
 * Whether a request failed and there is nothing to show from another one.
 *
 * Without an error the stores give an empty object, and they keep an old error beside newer data. A failed request gives
 * a plain object, not an instance of Error, and lodash takes such an instance for empty.
 */
export const hasFailedToLoad = ( data: unknown, error: unknown ): boolean =>
	isEmpty( data ) && ( error instanceof Error || ! isEmpty( error ) );
