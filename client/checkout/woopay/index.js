/* global jQuery */
/**
 * External dependencies
 */
import { createRoot } from 'react-dom/client';

/**
 * External dependencies
 */
import CheckoutPageSaveUser from 'wcpay/components/woopay/save-user/checkout-page-save-user';

let blocksCheckoutRoot = null;

// The block checkout section reads WooCommerce Blocks' data stores, so it is only evaluated once a block checkout is
// found. Classic checkout then runs without the block checkout scripts. `eager` keeps it in this bundle (no extra
// request); the import only defers evaluating it, and its WooCommerce Blocks dependencies, until it is needed.
let BlocksCheckoutPageSaveUser = null;
let blocksCheckoutPageSaveUserRequest = null;

const loadBlocksCheckoutPageSaveUser = () => {
	if ( ! blocksCheckoutPageSaveUserRequest ) {
		blocksCheckoutPageSaveUserRequest = import(
			/* webpackMode: "eager" */
			'wcpay/components/woopay/save-user/blocks-checkout-page-save-user'
		).then( ( module ) => {
			BlocksCheckoutPageSaveUser = module.default;
		} );
	}

	return blocksCheckoutPageSaveUserRequest;
};

const renderSaveUserSection = () => {
	const saveUserSection = document.getElementsByClassName(
		'woopay-save-new-user-container'
	)?.[ 0 ];

	if ( saveUserSection ) {
		return;
	}

	const blocksCheckout =
		document.getElementsByClassName( 'wc-block-checkout' );

	if ( blocksCheckout.length ) {
		if ( ! BlocksCheckoutPageSaveUser ) {
			loadBlocksCheckoutPageSaveUser().then( renderSaveUserSection );
			return;
		}

		let checkoutPageSaveUserContainer =
			document.querySelector( '#remember-me' );

		if ( ! checkoutPageSaveUserContainer ) {
			const paymentOptions = document.getElementsByClassName(
				'wp-block-woocommerce-checkout-payment-block'
			)?.[ 0 ];

			// Nowhere to attach it, so bail rather than root a detached node.
			if ( ! paymentOptions ) {
				return;
			}

			checkoutPageSaveUserContainer =
				document.createElement( 'fieldset' );

			checkoutPageSaveUserContainer.className =
				'wc-block-checkout__payment-method wp-block-woocommerce-checkout-remember-block wc-block-components-checkout-step ';
			checkoutPageSaveUserContainer.id = 'remember-me';

			// Render right after the payment options block, as a sibling element.
			paymentOptions.parentNode.insertBefore(
				checkoutPageSaveUserContainer,
				paymentOptions.nextSibling
			);

			// Fresh container: the cached root is stale, so unmount and drop it.
			blocksCheckoutRoot?.unmount();
			blocksCheckoutRoot = null;
		}

		// Reuse the root across AJAX re-renders; re-rooting the same node would
		// reset the component and warn under React 18.
		if ( ! blocksCheckoutRoot ) {
			blocksCheckoutRoot = createRoot( checkoutPageSaveUserContainer );
		}

		blocksCheckoutRoot.render( <BlocksCheckoutPageSaveUser /> );
	} else {
		const checkoutPageSaveUserContainer = document.createElement( 'div' );
		checkoutPageSaveUserContainer.className =
			'woopay-save-new-user-container';

		const placeOrderButton = document.getElementsByClassName(
			'form-row place-order'
		)?.[ 0 ];
		const buttonParent = placeOrderButton?.parentNode;

		if ( placeOrderButton && buttonParent ) {
			buttonParent.insertBefore(
				checkoutPageSaveUserContainer,
				placeOrderButton
			);

			const root = createRoot( checkoutPageSaveUserContainer );
			root.render( <CheckoutPageSaveUser isBlocksCheckout={ false } /> );
		}
	}
};

window.addEventListener( 'load', () => {
	renderSaveUserSection();
} );

// mount component again if parent fragment if re-rendered after ajax request by woocommerce core
// https://github.com/woocommerce/woocommerce/blob/trunk/plugins/woocommerce/legacy/js/frontend/checkout.js#L372
jQuery( function ( $ ) {
	$( document ).ajaxComplete( function () {
		renderSaveUserSection();
	} );
} );
