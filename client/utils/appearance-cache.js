const CACHE_KEY_PREFIX = 'wcpay_appearance_';

function getCacheKey( location ) {
	return CACHE_KEY_PREFIX + location;
}

/**
 * Reads the page body's computed background and text colors.
 *
 * The store-side cache version can't see a shopper switching the storefront
 * between light and dark mode, so a cached appearance is only reused while
 * these colors match. The body is used because it exists both when blocks
 * checkout reads the cache (before its own markup renders) and when it writes
 * it (after mount), so the two always compare the same element.
 *
 * @param {Document} scope The document whose body is read.
 * @return {string} The colors as `background|text`.
 */
function getPageColors( scope ) {
	const body = scope?.body;
	if ( ! body ) {
		return '';
	}
	const style = ( scope.defaultView || window ).getComputedStyle( body );
	return `${ style.backgroundColor }|${ style.color }`;
}

/**
 * Retrieves a cached Stripe Elements appearance from localStorage.
 *
 * @param {string}   location The elements location (e.g. 'blocks_checkout').
 * @param {string}   version  The current cache version for invalidation.
 * @param {Document} scope    The document the elements render in.
 * @return {Object|null} The cached appearance object, or null on miss/mismatch.
 */
export function getCachedAppearance( location, version, scope = document ) {
	try {
		const raw = localStorage.getItem( getCacheKey( location ) );
		if ( ! raw ) {
			return null;
		}
		const cached = JSON.parse( raw );
		if (
			cached?.version === version &&
			cached.pageColors === getPageColors( scope )
		) {
			return cached.appearance;
		}
	} catch {
		// Silent failure (private browsing, quota exceeded, corrupt data, etc.)
	}
	return null;
}

/**
 * Stores a Stripe Elements appearance in localStorage.
 *
 * @param {string}   location   The elements location (e.g. 'blocks_checkout').
 * @param {string}   version    The current cache version for invalidation.
 * @param {Object}   appearance The appearance object to cache.
 * @param {Document} scope      The document the appearance was extracted from.
 */
export function setCachedAppearance(
	location,
	version,
	appearance,
	scope = document
) {
	try {
		localStorage.setItem(
			getCacheKey( location ),
			JSON.stringify( {
				version,
				pageColors: getPageColors( scope ),
				appearance,
			} )
		);
	} catch {
		// Silent failure
	}
}

/**
 * Retrieves only the theme from a cached Stripe Elements appearance.
 *
 * @param {string} location The elements location (e.g. 'blocks_checkout').
 * @param {string} version  The current cache version for invalidation.
 * @return {string|null} The cached theme ('stripe' or 'night'), or null on miss/mismatch.
 */
export function getCachedTheme( location, version ) {
	const appearance = getCachedAppearance( location, version );
	return appearance?.theme ?? null;
}

/**
 * Dispatches a synchronous CustomEvent that allows merchants to modify
 * the appearance object before it is cached and passed to Stripe Elements.
 *
 * Merchants hook in via:
 *   document.addEventListener( 'wcpay_elements_appearance', ( event ) => {
 *     event.detail.appearance.theme = 'night';
 *   } );
 *
 * @param {Object} appearance       The appearance object (mutated in-place by listeners).
 * @param {string} elementsLocation The location identifier (e.g. 'blocks_checkout').
 */
export function dispatchAppearanceEvent( appearance, elementsLocation ) {
	document.dispatchEvent(
		new CustomEvent( 'wcpay_elements_appearance', {
			detail: { appearance, elementsLocation },
		} )
	);
}

/**
 * Checks whether an extracted appearance has meaningful styling rules.
 * Returns false when all `.Input` rules are empty (extraction failed).
 *
 * @param {Object} appearance The appearance object to validate.
 * @return {boolean} True if the appearance has meaningful rules.
 */
export function isAppearanceValid( appearance ) {
	if ( ! appearance?.rules ) {
		return false;
	}
	const inputRules = appearance.rules[ '.Input' ];
	return inputRules && Object.keys( inputRules ).length > 0;
}
