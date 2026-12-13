/**
 * Wait for a given number of milliseconds.
 *
 * @param { number } ms The number of milliseconds to wait.
 * @return {Promise<unknown>} A promise that resolves after the given number of milliseconds.
 */
export const waitMilliseconds = ( ms ) => {
	return new Promise( ( resolve ) => {
		setTimeout( resolve, ms );
	} );
};

/**
 * Returns a function that calls `fn` once calls to it stop for `wait` milliseconds, with the
 * arguments of the last call (lodash's `debounce` with its default trailing-edge options).
 *
 * Direct Checkout loads on every page with a Mini-Cart, so it avoids depending on lodash.
 *
 * @param {Function} fn   The function to debounce.
 * @param {number}   wait The quiet period in milliseconds.
 * @return {Function} The debounced function.
 */
export const debounce = ( fn, wait ) => {
	let timeoutId;
	return ( ...args ) => {
		clearTimeout( timeoutId );
		timeoutId = setTimeout( () => fn( ...args ), wait );
	};
};
