<?php
/**
 * Class VariableSubscriptionProductPlaceholder
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Product;

use WC_Product_Variable;

/**
 * Stands in for a variable subscription product while no subscriptions extension provides its class.
 *
 * It keeps the product's stored type, attributes and variations, so saving the product does not turn it into a
 * simple product, and it cannot be bought, because nothing would run the subscription. Its variations are blocked
 * by SubscriptionProductGuardService, because WooCommerce loads them as ordinary variations.
 */
class VariableSubscriptionProductPlaceholder extends WC_Product_Variable {
	/**
	 * The stored product type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'variable-subscription';
	}

	/**
	 * Answers as a variable product too, as WooCommerce Subscriptions' own class does, so WooCommerce handles the
	 * variations as it would for a variable product (for example deleting them with the product).
	 *
	 * @param mixed $type A product type, or a list of them.
	 *
	 * @return bool
	 */
	public function is_type( $type ) {
		if ( 'variable' === $type || ( is_array( $type ) && in_array( 'variable', $type, true ) ) ) {
			return true;
		}

		return parent::is_type( $type );
	}

	/**
	 * Subscription products cannot be bought without a subscriptions extension.
	 *
	 * @return bool
	 */
	public function is_purchasable() {
		return false;
	}
}
