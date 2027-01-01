<?php
/**
 * Class SubscriptionProductGuardService
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Service;

use WC_Product;
use WCPay\Internal\Product\SubscriptionProductPlaceholder;
use WCPay\Internal\Product\VariableSubscriptionProductPlaceholder;
use WCPay\Internal\Proxy\LegacyProxy;
use WP_Error;

/**
 * Keeps subscription products intact and unsellable while no subscriptions extension is active.
 *
 * Without a class for a product's type, WooCommerce loads the product as a simple product, sells it as a one-off,
 * and writes `simple` over its stored type on the next save. Then WooCommerce Subscriptions can no longer recognize
 * the product once it is activated. This service gives WooCommerce a placeholder class for the two subscription
 * product types instead, and stops these products and their variations from being sold or added to orders in the admin.
 *
 * It steps in when the class WooCommerce derives for the type does not exist, or when it is WooCommerce Subscriptions'
 * own class but the subscriptions API is not running: WooCommerce Subscriptions registers its autoloader before its
 * dependency checks, so a copy that stopped itself still makes its product classes loadable. A class another
 * extension provides for these types is left alone.
 */
class SubscriptionProductGuardService {
	/**
	 * Placeholder classes by the product type they stand in for.
	 */
	const PLACEHOLDERS = [
		'subscription'          => SubscriptionProductPlaceholder::class,
		'variable-subscription' => VariableSubscriptionProductPlaceholder::class,
	];

	/**
	 * WooCommerce Subscriptions' own classes for the two types, which only work while its API runs.
	 */
	const SUBSCRIPTIONS_CLASSES = [
		'subscription'          => 'WC_Product_Subscription',
		'variable-subscription' => 'WC_Product_Variable_Subscription',
	];

	/**
	 * The legacy proxy, for symbols defined outside `src`.
	 *
	 * @var LegacyProxy
	 */
	private $legacy_proxy;

	/**
	 * Class constructor.
	 *
	 * @param LegacyProxy $legacy_proxy Legacy proxy.
	 */
	public function __construct( LegacyProxy $legacy_proxy ) {
		$this->legacy_proxy = $legacy_proxy;
	}

	/**
	 * Registers the hooks this service needs.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_filter( 'woocommerce_product_class', [ $this, 'filter_product_class' ], 20, 2 );
		add_filter( 'woocommerce_data_stores', [ $this, 'add_data_stores' ], 20 );
		add_filter( 'product_type_selector', [ $this, 'keep_stored_type_selectable' ], 20 );
		add_filter( 'woocommerce_is_purchasable', [ $this, 'filter_is_purchasable' ], 10, 2 );
		add_filter( 'woocommerce_ajax_add_order_item_validation', [ $this, 'validate_admin_order_item' ], 10, 2 );
		add_filter( 'woocommerce_json_search_found_products', [ $this, 'filter_admin_product_search' ] );
	}

	/**
	 * Returns the placeholder class for a subscription product type the store cannot load properly.
	 *
	 * @param mixed $classname    The class WooCommerce derived for the type, as filtered so far.
	 * @param mixed $product_type The product type.
	 *
	 * @return mixed
	 */
	public function filter_product_class( $classname, $product_type ) {
		if ( ! is_string( $product_type ) || ! isset( self::PLACEHOLDERS[ $product_type ] ) ) {
			return $classname;
		}

		if ( is_string( $classname ) && $this->is_usable_class( $classname ) ) {
			return $classname;
		}

		return self::PLACEHOLDERS[ $product_type ];
	}

	/**
	 * Gives variable subscription products the variable product data store, unless an extension registered its own.
	 *
	 * Without it, WooCommerce falls back to the generic product data store, which cannot read variations.
	 *
	 * @param mixed $stores Data store classes by object type.
	 *
	 * @return mixed
	 */
	public function add_data_stores( $stores ) {
		if ( is_array( $stores ) && ! isset( $stores['product-variable-subscription'] ) ) {
			$stores['product-variable-subscription'] = 'WC_Product_Variable_Data_Store_CPT';
		}

		return $stores;
	}

	/**
	 * Keeps the type of the subscription product being edited in the product type selector.
	 *
	 * The classic product editor only lists registered types. Without the stored type in the list, the form would
	 * post the first type, and saving would turn the product into a simple product.
	 *
	 * @param mixed $types Product type labels by product type.
	 *
	 * @return mixed
	 */
	public function keep_stored_type_selectable( $types ) {
		if ( ! is_array( $types ) ) {
			return $types;
		}

		$post = $this->legacy_proxy->has_global( 'post' ) ? $this->legacy_proxy->get_global( 'post' ) : null;
		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return $types;
		}

		$type = $this->legacy_proxy->call_static( \WC_Product_Factory::class, 'get_product_type', $post->ID );
		if ( ! is_string( $type ) || isset( $types[ $type ] ) || ! $this->loads_as_placeholder( $post->ID, $type ) ) {
			return $types;
		}

		$types[ $type ] = 'subscription' === $type
			? __( 'Simple subscription (needs WooCommerce Subscriptions)', 'woocommerce-payments' )
			: __( 'Variable subscription (needs WooCommerce Subscriptions)', 'woocommerce-payments' );

		return $types;
	}

	/**
	 * Makes variations of a variable subscription product unpurchasable while the product uses a placeholder.
	 *
	 * WooCommerce loads those variations as ordinary variations, which would otherwise be sold as one-offs.
	 * The placeholders themselves already report that they cannot be bought.
	 *
	 * @param mixed $purchasable Whether the product can be bought.
	 * @param mixed $product     The product.
	 *
	 * @return mixed
	 */
	public function filter_is_purchasable( $purchasable, $product ) {
		if ( $product instanceof WC_Product && $this->is_unavailable( $product ) ) {
			return false;
		}

		return $purchasable;
	}

	/**
	 * Stops a subscription product, or one of its variations, from being added to an order in the admin.
	 *
	 * @param mixed $validation_error The error WooCommerce collects for the item.
	 * @param mixed $product          The product being added.
	 *
	 * @return mixed
	 */
	public function validate_admin_order_item( $validation_error, $product ) {
		if ( ! $product instanceof WC_Product || ! $this->is_unavailable( $product ) ) {
			return $validation_error;
		}

		return new WP_Error(
			'wcpay_subscription_product_unavailable',
			__( 'Subscription products cannot be added to orders. Please install WooCommerce Subscriptions to manage subscriptions.', 'woocommerce-payments' )
		);
	}

	/**
	 * Leaves subscription products the store cannot sell out of the admin's product search for order items.
	 *
	 * @param mixed $products Product names by product ID.
	 *
	 * @return mixed
	 */
	public function filter_admin_product_search( $products ) {
		if ( ! is_array( $products ) ) {
			return $products;
		}

		foreach ( array_keys( $products ) as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( $product instanceof WC_Product && $this->is_unavailable( $product ) ) {
				unset( $products[ $product_id ] );
			}
		}

		return $products;
	}

	/**
	 * Whether a product is a subscription product, or a variation of one, that loads as a placeholder.
	 *
	 * @param WC_Product $product The product.
	 *
	 * @return bool
	 */
	public function is_unavailable( WC_Product $product ): bool {
		if ( $product instanceof SubscriptionProductPlaceholder || $product instanceof VariableSubscriptionProductPlaceholder ) {
			return true;
		}

		$parent_id = $product->get_parent_id();
		if ( ! $product->is_type( 'variation' ) || ! $parent_id ) {
			return false;
		}

		$parent_type = $this->legacy_proxy->call_static( \WC_Product_Factory::class, 'get_product_type', $parent_id );

		return is_string( $parent_type ) && $this->loads_as_placeholder( $parent_id, $parent_type );
	}

	/**
	 * Whether WooCommerce would load a product of this type through a placeholder.
	 *
	 * @param int    $product_id   The product ID.
	 * @param string $product_type The stored product type.
	 *
	 * @return bool
	 */
	private function loads_as_placeholder( int $product_id, string $product_type ): bool {
		if ( ! isset( self::PLACEHOLDERS[ $product_type ] ) ) {
			return false;
		}

		$classname = $this->legacy_proxy->call_static( \WC_Product_Factory::class, 'get_product_classname', $product_id, $product_type );

		return is_string( $classname ) && is_a( $classname, self::PLACEHOLDERS[ $product_type ], true );
	}

	/**
	 * Whether a product class can stand for its type: it exists, and if it is WooCommerce Subscriptions' own class,
	 * the subscriptions API is running.
	 *
	 * A stopped WooCommerce Subscriptions still has autoloadable classes, but not its API.
	 *
	 * @param string $classname The class name.
	 *
	 * @return bool
	 */
	private function is_usable_class( string $classname ): bool {
		if ( '' === $classname || ! $this->legacy_proxy->call_function( 'class_exists', $classname ) ) {
			return false;
		}

		if ( ! in_array( $classname, self::SUBSCRIPTIONS_CLASSES, true ) ) {
			return true;
		}

		return (bool) $this->legacy_proxy->call_function( 'function_exists', 'wcs_get_subscriptions' );
	}
}
