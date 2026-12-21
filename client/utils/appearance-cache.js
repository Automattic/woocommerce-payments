/**
 * Internal dependencies
 */
import { getBackgroundColor } from 'wcpay/checkout/upe-styles/utils';

const CACHE_KEY_PREFIX = 'wcpay_appearance_';

function getCacheKey( location ) {
	return CACHE_KEY_PREFIX + location;
}

/**
 * Reads the top document body's computed background and text colors.
 *
 * The store-side cache version can't see a shopper switching the storefront
 * between light and dark mode, so a cached appearance is only reused while
 * these colors match. The top document's body is used on both sides: it
 * exists before blocks checkout renders its own markup, and every reader can
 * reach it, including the payment method label and the editor, where checkout
 * renders inside an iframe.
 *
 * The background follows the appearance extractor's rule: a mostly
 * transparent body falls through to `<html>`, since some themes color the
 * root and background doesn't inherit. Text color already inherits from
 * `<html>`.
 *
 * In the editor the appearance comes from the theme inside the iframe, while
 * these colors come from the wp-admin page around it. Admin colors are
 * marked so an editor entry never matches a storefront with the same body
 * colors.
 *
 * @return {string} The colors as `background|text`, prefixed `admin|` in wp-admin.
 */
function getPageColors() {
	const background = getBackgroundColor( [ 'body', 'html' ] );
	const { color } = window.getComputedStyle( document.body );
	const colors = `${ background }|${ color }`;
	return document.body.classList.contains( 'wp-admin' )
		? `admin|${ colors }`
		: colors;
}

/**
 * Retrieves a cached Stripe Elements appearance from localStorage.
 *
 * @param {string} location The elements location (e.g. 'blocks_checkout').
 * @param {string} version  The current cache version for invalidation.
 * @return {Object|null} The cached appearance object, or null on miss/mismatch.
 */
export function getCachedAppearance( location, version ) {
	try {
		const raw = localStorage.getItem( getCacheKey( location ) );
		if ( ! raw ) {
			return null;
		}
		const cached = JSON.parse( raw );
		if (
			cached?.version === version &&
			cached.pageColors === getPageColors()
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
 * @param {string} location   The elements location (e.g. 'blocks_checkout').
 * @param {string} version    The current cache version for invalidation.
 * @param {Object} appearance The appearance object to cache.
 */
export function setCachedAppearance( location, version, appearance ) {
	try {
		localStorage.setItem(
			getCacheKey( location ),
			JSON.stringify( {
				version,
				pageColors: getPageColors(),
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
