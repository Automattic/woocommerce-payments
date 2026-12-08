/**
 * Internal dependencies
 */
import { overrideProperty } from 'jest-utils/browser-state';

/**
 * Replace only the named fixture properties and restore their original descriptors.
 *
 * @param {Object} target       Object that owns the properties.
 * @param {Object} replacements Temporary values.
 * @return {Function} Restores the original properties.
 */
export const replaceProperties = ( target, replacements ) => {
	const restorers = Object.entries( replacements ).map( ( [ key, value ] ) =>
		overrideProperty( target, key, value )
	);
	return () => restorers.forEach( ( restore ) => restore() );
};
