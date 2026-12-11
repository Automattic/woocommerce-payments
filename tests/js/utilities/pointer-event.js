/**
 * Gives jsdom a `PointerEvent` for the tests in the calling `describe` block. jsdom has none, and
 * `@wordpress/ui` form controls, built on Base UI, create one when they are clicked.
 */
export const polyfillPointerEvent = () => {
	const originalPointerEvent = window.PointerEvent;
	beforeAll( () => {
		window.PointerEvent ??= MouseEvent;
	} );
	afterAll( () => {
		window.PointerEvent = originalPointerEvent;
	} );
};
