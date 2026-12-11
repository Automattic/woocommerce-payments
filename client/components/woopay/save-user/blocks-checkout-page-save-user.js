/**
 * External dependencies
 */
import React from 'react';
import { useDispatch, useSelect } from '@wordpress/data';
import { ValidationInputError } from '@woocommerce/blocks-checkout'; // eslint-disable-line import/no-unresolved
import {
	VALIDATION_STORE_KEY,
	CHECKOUT_STORE_KEY,
	PAYMENT_STORE_KEY,
} from '@woocommerce/block-data'; // eslint-disable-line import/no-unresolved

/**
 * Internal dependencies
 */
import CheckoutPageSaveUser from './checkout-page-save-user';

/**
 * The "Save my info" section on block checkout: reads the WooCommerce Blocks data stores and hands their state to the
 * shared section. Only block checkout imports it, so classic checkout does not need the block checkout scripts.
 */
const BlocksCheckoutPageSaveUser = () => {
	const { setValidationErrors, clearValidationError } =
		useDispatch( VALIDATION_STORE_KEY );

	const checkoutIsProcessing = useSelect( ( select ) =>
		select( CHECKOUT_STORE_KEY ).isProcessing()
	);

	const isBillingSameAsShipping = useSelect( ( select ) =>
		select( CHECKOUT_STORE_KEY ).getUseShippingAsBilling()
	);

	const isWCPayChosenOnBlocksCheckout = useSelect(
		( select ) =>
			select( PAYMENT_STORE_KEY ).getActivePaymentMethod() ===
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
			ValidationInputError={ ValidationInputError }
		/>
	);
};

export default BlocksCheckoutPageSaveUser;
