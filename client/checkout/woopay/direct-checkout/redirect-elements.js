/**
 * The checkout buttons whose clicks WooPay Direct Checkout sends to WooPay.
 *
 * In a module of their own so the cart bundle can read them without bundling Direct Checkout.
 */
export const DIRECT_CHECKOUT_REDIRECT_ELEMENTS = {
	CLASSIC_CART_PROCEED_BUTTON: '.wc-proceed-to-checkout .checkout-button',
	BLOCKS_CART_PROCEED_BUTTON:
		'.wp-block-woocommerce-proceed-to-checkout-block',
	BLOCKS_MINI_CART_PROCEED_BUTTON:
		'a.wp-block-woocommerce-mini-cart-checkout-button-block',
	BLOCKS_FOOTER_MINI_CART_PROCEED_BUTTON:
		'a.wc-block-mini-cart__footer-checkout',
	CLASSIC_MINI_CART_PROCEED_BUTTON: '.widget_shopping_cart a.button.checkout',
};
