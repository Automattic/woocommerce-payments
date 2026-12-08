/* global jQuery */

import DOMPurify from 'dompurify';

// Show error notice at top of checkout form.
const showErrorCheckout = (
	errorMessage,
	isFirst = false,
	validateFields = true,
	customId = null
) => {
	let messageWrapper = '';
	if ( errorMessage.includes( 'woocommerce-error' ) ) {
		messageWrapper = errorMessage;
	} else {
		messageWrapper =
			'<ul class="woocommerce-error" role="alert"' +
			( customId ? ' id="' + customId + '"' : '' ) +
			'>' +
			errorMessage +
			'</ul>';
	}
	const noticesSelector =
		'.woocommerce-NoticeGroup-checkout, .woocommerce-error, .woocommerce-message';

	// Skip wrappers that are, or sit inside, a notice. Old notices are removed
	// below, and WooCommerce removes its update_order_review notice group on
	// the next order review refresh, so a notice prepended to either is lost.
	const skippedSelector = noticesSelector + ', .woocommerce-NoticeGroup';
	let $container = jQuery(
		'.woocommerce-notices-wrapper, form.checkout'
	).filter( ( index, element ) => ! element.closest( skippedSelector ) );

	if ( isFirst ) {
		$container = $container.first();
	} else {
		$container = $container.last();
	}

	if ( ! $container.length ) {
		return;
	}

	// Adapted from WooCommerce core @ ea9aa8c, assets/js/frontend/checkout.js#L514-L529
	jQuery( noticesSelector ).remove();
	$container.prepend(
		'<div class="woocommerce-NoticeGroup woocommerce-NoticeGroup-checkout">' +
			DOMPurify.sanitize( messageWrapper ) +
			'</div>'
	);
	if ( validateFields ) {
		$container
			.find( '.input-text, select, input:checkbox' )
			.trigger( 'validate' )
			.blur();
	}

	let scrollElement = jQuery( '.woocommerce-NoticeGroup-checkout' );
	if ( ! scrollElement.length ) {
		scrollElement = $container;
	}

	jQuery.scroll_to_notices( scrollElement );
	jQuery( document.body ).trigger( 'checkout_error' );
};

export default showErrorCheckout;
