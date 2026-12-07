/**
 * Replace only the named fixture properties and restore their original descriptors.
 *
 * @param {Object} target       Object that owns the properties.
 * @param {Object} replacements Temporary values.
 * @return {Function} Restores the original properties.
 */
export const replaceProperties = ( target, replacements ) => {
	const originals = Object.keys( replacements ).map( ( key ) => [
		key,
		Object.getOwnPropertyDescriptor( target, key ),
	] );

	for ( const [ key, descriptor ] of originals ) {
		Object.defineProperty( target, key, {
			configurable: true,
			enumerable: descriptor?.enumerable ?? true,
			writable: true,
			value: replacements[ key ],
		} );
	}

	return () => {
		for ( const [ key, descriptor ] of originals ) {
			if ( descriptor ) {
				Object.defineProperty( target, key, descriptor );
			} else {
				delete target[ key ];
			}
		}
	};
};
