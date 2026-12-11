/**
 * External dependencies
 */
import React from 'react';
import { useDispatch, useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import {
	WC_STORE_CHECKOUT,
	WC_STORE_PAYMENT,
	WC_STORE_VALIDATION,
} from 'wcpay/checkout/constants';
import CheckoutPageSaveUser from './checkout-page-save-user';

/**
 * The "Save my info" section on the block checkout: reads the WooCommerce Blocks data stores and hands their state
 * to the shared section.
 *
 * It names the stores by key and takes `ValidationInputError` from the global the checkout block has loaded,
 * instead of importing `@woocommerce/block-data` and `@woocommerce/blocks-checkout`. Those imports made the bundle
 * declare the block checkout scripts as dependencies, which put them on every classic checkout too.
 */
const BlocksCheckoutPageSaveUser = () => {
	const { setValidationErrors, clearValidationError } =
		useDispatch( WC_STORE_VALIDATION );

	const checkoutIsProcessing = useSelect( ( select ) =>
		select( WC_STORE_CHECKOUT ).isProcessing()
	);

	const isBillingSameAsShipping = useSelect( ( select ) =>
		select( WC_STORE_CHECKOUT ).getUseShippingAsBilling()
	);

	const isWCPayChosenOnBlocksCheckout = useSelect(
		( select ) =>
			select( WC_STORE_PAYMENT ).getActivePaymentMethod() ===
			'woocommerce_payments'
	);

	return (
		<CheckoutPageSaveUser
			isBlocksCheckout={ true }
			setValidationErrors={ setValidationErrors }
			clearValidationError={ clearValidationError }
			checkoutIsProcessing={ checkoutIsProcessing }
			isBillingSameAsShipping={ isBillingSameAsShipping }
			isWCPayChosenOnBlocksCheckout={ isWCPayChosenOnBlocksCheckout }
			ValidationInputError={
				window.wc?.blocksCheckout?.ValidationInputError
			}
		/>
	);
};

export default BlocksCheckoutPageSaveUser;
