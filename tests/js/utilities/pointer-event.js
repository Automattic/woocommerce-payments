/**
 * Gives jsdom a `PointerEvent` for the tests in the calling `describe` block. jsdom has none, and
 * `@wordpress/ui` form controls, built on Base UI, create one when they are clicked.
 */
export const polyfillPointerEvent = () => {
	let isPolyfilled = false;
	beforeAll( () => {
		if ( ! ( 'PointerEvent' in window ) ) {
			window.PointerEvent = MouseEvent;
			isPolyfilled = true;
		}
	} );
	afterAll( () => {
		// Remove the property, so later tests can still tell that jsdom has no PointerEvent.
		if ( isPolyfilled ) {
			delete window.PointerEvent;
			isPolyfilled = false;
		}
	} );
};
