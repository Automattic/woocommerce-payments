<?php
/**
 * Class SubscriptionProductPlaceholder
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Product;

use WC_Product_Simple;

/**
 * Stands in for a simple subscription product while no subscriptions extension provides its class.
 *
 * It keeps the product's stored type, so saving the product does not turn it into a simple product, and it cannot
 * be bought, because nothing would run the subscription.
 */
class SubscriptionProductPlaceholder extends WC_Product_Simple {
	/**
	 * The stored product type.
	 *
	 * @return string
	 */
	public function get_type() {
		return 'subscription';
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
