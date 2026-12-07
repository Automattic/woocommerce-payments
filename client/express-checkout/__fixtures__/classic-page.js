import { replaceProperties } from './properties';

const attributionId = 'wcpay-express-checkout__order-attribution-inputs';

/**
 * Collect jQuery listeners registered while a classic checkout module starts.
 * The classic scripts bind anonymous handlers without a jQuery namespace.
 *
 * @param {Function} $ jQuery.
 * @return {Object} Registration scope and listener cleanup.
 */
export const classicPageListeners = ( $ ) => {
	const listeners = [];
	let attributionInputs;

	return {
		start() {
			const existingAttributionInputs =
				document.getElementById( attributionId );
			const on = $.fn.on;
			const restoreJQuery = replaceProperties( $.fn, {
				ready( callback ) {
					callback( $ );
					return this;
				},
				on( events, handler, ...args ) {
					listeners.push( [ this, events, handler, ...args ] );
					return on.call( this, events, handler, ...args );
				},
			} );

			return () => {
				restoreJQuery();
				if ( ! existingAttributionInputs ) {
					attributionInputs =
						document.getElementById( attributionId );
				}
			};
		},
		dispose() {
			for ( const [ target, ...args ] of listeners ) {
				target.off( ...args );
			}
			attributionInputs?.remove();
		},
	};
};
