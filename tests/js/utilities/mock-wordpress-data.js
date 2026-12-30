/**
 * Replaces some functions of @wordpress/data in a test and leaves the rest to the real package.
 *
 * The real package loads only when something asks for the rest. In newer versions the packages it imports also import
 * it, so loading it in the factory of jest.mock() fails. For the same reason, get this helper in the factory with
 * jest.requireActual(), as the tests do.
 *
 * @param {Object} replacements The functions to replace.
 * @return {Object} The module, for the factory of jest.mock().
 */
export function mockWordPressData( replacements ) {
	return new Proxy( replacements, {
		get: ( target, name ) =>
			name in target
				? target[ name ]
				: jest.requireActual( '@wordpress/data' )[ name ],
	} );
}
