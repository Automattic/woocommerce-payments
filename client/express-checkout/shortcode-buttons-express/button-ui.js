/* global jQuery */

let $expressCheckoutSeparator = null;
let expressCheckoutElementId = null;

const get$Container = () => jQuery( expressCheckoutElementId );

const expressCheckoutButtonUi = {
	init: ( { elementId, $separator } ) => {
		expressCheckoutElementId = elementId;
		$expressCheckoutSeparator = $separator;
	},

	getButtonSeparator: () => {
		return $expressCheckoutSeparator;
	},

	// blockUI clears this on `unblock()`.
	isBlocked: () => !! get$Container().data( 'blockUI.isBlocked' ),

	blockButton: () => {
		// re-blocking a blocked element would blink the overlay.
		if ( expressCheckoutButtonUi.isBlocked() ) {
			return;
		}

		// Same overlay WooCommerce paints over the order review during a refresh.
		get$Container()
			.attr( 'aria-busy', 'true' )
			.block( {
				message: null,
				overlayCSS: { background: '#fff', opacity: 0.6 },
			} );
	},

	// Lifts the overlay without touching visibility, unlike `unblockButton()`.
	// Without a fade: blockUI's default 400 ms fade-out keeps the overlay over
	// the button, intercepting taps, after the button is ready again.
	unblock: () => {
		get$Container().removeAttr( 'aria-busy' ).unblock( { fadeOut: 0 } );
	},

	unblockButton: () => {
		expressCheckoutButtonUi.showContainer();
		expressCheckoutButtonUi.unblock();
	},

	renderButton: ( eceButton ) => {
		const $container = get$Container();
		if ( $container?.length ) {
			// A row not shown yet is transparent, but Stripe's iframe in it would
			// still take keyboard focus and appear to assistive technology.
			if ( ! $container.hasClass( 'is-ready' ) ) {
				$container.attr( 'inert', '' );
			}
			eceButton.mount( expressCheckoutElementId );
		}
	},

	// The node the button is mounted in. WooCommerce replaces it when it
	// re-renders the classic cart totals.
	getContainer: () => get$Container().get( 0 ) ?? null,

	hideContainer: () => {
		get$Container().removeClass( 'is-ready' ).hide();
	},

	showContainer: () => {
		get$Container().removeAttr( 'inert' ).addClass( 'is-ready' ).show();
	},
};

export default expressCheckoutButtonUi;
