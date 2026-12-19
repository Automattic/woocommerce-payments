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
		if ( get$Container()?.length ) {
			eceButton.mount( expressCheckoutElementId );
		}
	},

	// The node the button is mounted in. WooCommerce replaces it when it
	// re-renders the classic cart totals.
	getContainer: () => get$Container().get( 0 ) ?? null,

	// One child per Stripe Element when the wallets are split over several.
	// They stay in the layout while mounting, so Stripe can measure their width.
	createGroupContainers: ( count ) => {
		const container = expressCheckoutButtonUi.getContainer();

		if ( ! container ) {
			return [];
		}

		return Array.from( { length: count }, () => {
			const groupContainer = document.createElement( 'div' );
			groupContainer.className = 'wcpay-express-checkout-element__group';
			container.appendChild( groupContainer );

			return groupContainer;
		} );
	},

	hideContainer: () => {
		get$Container().removeClass( 'is-ready' ).hide();
	},

	showContainer: () => {
		get$Container().addClass( 'is-ready' ).show();
	},
};

export default expressCheckoutButtonUi;
