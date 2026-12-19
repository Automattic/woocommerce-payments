/* global jQuery */
/**
 * Internal dependencies
 */
import { getExpressCheckoutButtonHeight } from '../utils/button-style-settings';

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

	// Lifts the overlay without touching visibility.
	// Without a fade: blockUI's default 400 ms fade-out keeps the overlay over
	// the button, intercepting taps, after the button is ready again.
	unblock: () => {
		get$Container().removeAttr( 'aria-busy' ).unblock( { fadeOut: 0 } );
	},

	renderButton: ( eceButton ) => {
		const $container = get$Container();
		if ( $container.length ) {
			// A row not shown yet is closed and transparent, but Stripe's iframe in
			// it would still take keyboard focus and appear to assistive technology.
			if ( ! $container.hasClass( 'is-ready' ) ) {
				$container.attr( 'inert', '' );
			}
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

		// Kept out of focus until shown, as `renderButton()` does.
		if ( ! container.classList.contains( 'is-ready' ) ) {
			container.setAttribute( 'inert', '' );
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

	// The row stays closed until now, then takes the button's height at once:
	// one layout shift, instead of one for each step Stripe's iframe grows by.
	showContainer: () => {
		get$Container()
			.css( 'min-height', `${ getExpressCheckoutButtonHeight() }px` )
			.removeAttr( 'inert' )
			.addClass( 'is-ready' )
			.show();
	},
};

export default expressCheckoutButtonUi;
