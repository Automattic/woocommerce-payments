<?php
/**
 * Class SubscriptionProductGuardService
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Service;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WC_REST_Exception;
use WCPay\Internal\Product\SubscriptionProductPlaceholder;
use WCPay\Internal\Product\VariableSubscriptionProductPlaceholder;
use WCPay\Internal\Proxy\LegacyProxy;
use WP_Error;
use WP_REST_Request;

/**
 * Keeps subscription products intact and unsellable while no subscriptions extension is active.
 *
 * Without a class for a product's type, WooCommerce loads the product as a simple product, sells it as a one-off,
 * and writes `simple` over its stored type on the next save. Then WooCommerce Subscriptions can no longer recognize
 * the product once it is activated. This service gives WooCommerce a placeholder class for the two subscription
 * product types instead, and stops these products and their variations from being sold or added to orders.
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
	 * REST controllers whose create, update and batch requests are screened, by kind. Subclasses count too.
	 */
	const REST_CONTROLLERS = [
		'product' => [ 'WC_REST_Products_V1_Controller', 'WC_REST_Products_V2_Controller' ],
		'order'   => [ 'WC_REST_Orders_V1_Controller', 'WC_REST_Orders_V2_Controller' ],
	];

	/**
	 * Subclasses of those controllers that handle other objects and are not screened.
	 */
	const UNSCREENED_REST_CONTROLLERS = [
		'WC_REST_Product_Variations_V2_Controller',
		'WC_REST_Order_Refunds_V1_Controller',
		'WC_REST_Order_Refunds_V2_Controller',
	];

	/**
	 * Parameter that marks a batch item the screening rejected. The item keeps its place, its ID and WooCommerce's
	 * own handling (batch limit, permission check, per-item error); the insert checks then reject it.
	 */
	const REJECTED_PARAM = 'wcpay_subscription_product_unavailable';

	/**
	 * Error code for requests that would sell or store a subscription product the store cannot run.
	 */
	const ERROR_CODE = 'wcpay_subscription_product_unavailable';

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
		add_filter( 'rest_dispatch_request', [ $this, 'screen_rest_request' ], 10, 4 );
		add_filter( 'woocommerce_rest_pre_insert_product', [ $this, 'check_rest_v1_product' ], 10, 2 );
		add_filter( 'woocommerce_rest_pre_insert_product_object', [ $this, 'check_rest_product' ], 10, 2 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order', [ $this, 'check_rest_v1_order_items' ], 10, 2 );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ $this, 'check_rest_order_items' ], 10, 2 );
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
			self::ERROR_CODE,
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
	 * Screens product and order REST requests before the controller writes anything.
	 *
	 * Runs once the route is matched and the request authorized, and recognizes the controller by its class, whatever
	 * the route looks like. The later insert checks run only after the controllers have sideloaded images, adjusted
	 * stock for changed order lines, or saved earlier batch items, so this is where requests are stopped:
	 *
	 * - A product request naming a subscription type the store cannot load is rejected, unless it names the product's
	 *   stored type: that type is redundant, so it is dropped and the product loads through its placeholder.
	 * - An order request adding a line for, or moving a line to, a subscription product the store cannot sell is
	 *   rejected.
	 *
	 * In a batch, an offending item is replaced by a marked item with only its ID. WooCommerce still counts it towards
	 * the batch limit, checks its permission in turn, and reports the insert check's rejection as that item's error,
	 * while the other items run as usual. When the same product is updated more than once in a batch, a later entry
	 * naming a subscription type is rejected rather than having its type dropped, because the earlier entry may have
	 * changed the stored type by the time it runs.
	 *
	 * @param mixed $result  Dispatch result so far; anything other than null means another callback answered.
	 * @param mixed $request The request.
	 * @param mixed $route   The matched route.
	 * @param mixed $handler The matched handler.
	 *
	 * @return mixed
	 */
	public function screen_rest_request( $result, $request, $route, $handler ) {
		if ( null !== $result || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		$callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
		if ( ! is_array( $callback ) || ! is_object( $callback[0] ?? null ) || ! is_string( $callback[1] ?? null ) ) {
			return $result;
		}

		$kind = $this->get_rest_controller_kind( $callback[0] );
		if ( null === $kind ) {
			return $result;
		}

		switch ( $callback[1] ) {
			case 'create_item':
			case 'update_item':
				$outcome = $this->screen_rest_item( $request->get_params(), $kind );
				if ( $outcome instanceof WP_Error ) {
					return $outcome;
				}
				if ( true === $outcome ) {
					$request->offsetUnset( 'type' );
				}
				break;
			case 'batch_items':
				$this->screen_rest_batch( $request, $kind );
				break;
		}

		return $result;
	}

	/**
	 * Rejects a REST API v1 request that names a subscription type the store cannot load.
	 *
	 * Version 1 builds the product from the requested type and falls back to a simple product, without the
	 * product class filter, so the request would store `simple`. Its callers turn this exception into an error.
	 *
	 * @param mixed $product The product about to be saved.
	 * @param mixed $request The request.
	 *
	 * @return mixed
	 *
	 * @throws WC_REST_Exception When the request would store a subscription product as another type.
	 */
	public function check_rest_v1_product( $product, $request ) {
		if ( $this->is_rejected_item( $request ) || $this->would_store_another_type( $product, $request ) ) {
			throw new WC_REST_Exception( self::ERROR_CODE, $this->get_rest_error_message(), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as REST error data, not printed.
		}

		return $product;
	}

	/**
	 * Rejects a REST API v2 or v3 request that names a subscription type the store cannot load.
	 *
	 * @param mixed $product The product about to be saved.
	 * @param mixed $request The request.
	 *
	 * @return mixed
	 */
	public function check_rest_product( $product, $request ) {
		if ( $this->is_rejected_item( $request ) || $this->would_store_another_type( $product, $request ) ) {
			return new WP_Error( self::ERROR_CODE, $this->get_rest_error_message(), [ 'status' => 400 ] );
		}

		return $product;
	}

	/**
	 * Rejects a REST API v1 order request that adds a subscription product the store cannot sell.
	 *
	 * @param mixed $order   The order about to be saved.
	 * @param mixed $request The request.
	 *
	 * @return mixed
	 *
	 * @throws WC_REST_Exception When a new line item is such a product. The controller turns it into an error.
	 */
	public function check_rest_v1_order_items( $order, $request = null ) {
		if ( $this->is_rejected_item( $request ) || ( $order instanceof WC_Order && $this->adds_unavailable_item( $order ) ) ) {
			throw new WC_REST_Exception( self::ERROR_CODE, $this->get_order_item_error_message(), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Returned as REST error data, not printed.
		}

		return $order;
	}

	/**
	 * Rejects a REST API v2 or v3 order request that adds a subscription product the store cannot sell.
	 *
	 * Existing line items stay editable, as WooCommerce keeps items whose product is gone editable.
	 *
	 * @param mixed $order   The order about to be saved.
	 * @param mixed $request The request.
	 *
	 * @return mixed
	 */
	public function check_rest_order_items( $order, $request = null ) {
		if ( $this->is_rejected_item( $request ) || ( $order instanceof WC_Order && $this->adds_unavailable_item( $order ) ) ) {
			return new WP_Error( self::ERROR_CODE, $this->get_order_item_error_message(), [ 'status' => 400 ] );
		}

		return $order;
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
	 * Whether saving the product would store a type other than the subscription type the request names.
	 *
	 * @param mixed $product The product about to be saved.
	 * @param mixed $request The request.
	 *
	 * @return bool
	 */
	private function would_store_another_type( $product, $request ): bool {
		if ( ! $product instanceof WC_Product || ! $request instanceof WP_REST_Request ) {
			return false;
		}

		$type = $request->get_param( 'type' );
		if ( ! is_string( $type ) || ! isset( self::PLACEHOLDERS[ $type ] ) ) {
			return false;
		}

		// The type would change, or WooCommerce built WooCommerce Subscriptions' own class while its API is not running.
		return $product->get_type() !== $type || ! $this->is_usable_class( get_class( $product ) );
	}

	/**
	 * Which kind of screened REST controller this is, if any.
	 *
	 * @param object $controller The controller.
	 *
	 * @return string|null `product`, `order` or null.
	 */
	private function get_rest_controller_kind( $controller ): ?string {
		foreach ( self::UNSCREENED_REST_CONTROLLERS as $class ) {
			if ( is_a( $controller, $class ) ) {
				return null;
			}
		}

		foreach ( self::REST_CONTROLLERS as $kind => $classes ) {
			foreach ( $classes as $class ) {
				if ( is_a( $controller, $class ) ) {
					return $kind;
				}
			}
		}

		return null;
	}

	/**
	 * Marks the items a batch must not process, and drops redundant subscription types, without changing the batch's
	 * size or order.
	 *
	 * @param WP_REST_Request $request The batch request.
	 * @param string          $kind    `product` or `order`.
	 *
	 * @return void
	 */
	private function screen_rest_batch( WP_REST_Request $request, string $kind ) {
		$updated_ids = [];

		foreach ( [ 'create', 'update' ] as $action ) {
			$items = $request->get_param( $action );
			if ( ! is_array( $items ) ) {
				continue;
			}

			$changed = false;
			foreach ( $items as $key => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}

				$outcome    = $this->screen_rest_item( $item, $kind );
				$product_id = 'update' === $action ? absint( $item['id'] ?? 0 ) : 0;
				if ( true === $outcome && isset( $updated_ids[ $product_id ] ) ) {
					$outcome = new WP_Error( self::ERROR_CODE, $this->get_rest_error_message(), [ 'status' => 400 ] );
				}
				if ( $product_id ) {
					$updated_ids[ $product_id ] = true;
				}

				if ( $outcome instanceof WP_Error ) {
					// No images: WooCommerce copies the batch's query parameters into each created item.
					$items[ $key ] = array_filter( [ 'id' => $product_id ] ) + [
						self::REJECTED_PARAM => $kind,
						'images'             => [],
					];
					$changed       = true;
				} elseif ( true === $outcome ) {
					unset( $items[ $key ]['type'] );
					$changed = true;
				}
			}

			if ( $changed ) {
				$request->set_param( $action, $items );
			}
		}
	}

	/**
	 * Whether a request is a batch item the screening marked as rejected.
	 *
	 * @param mixed $request The request.
	 *
	 * @return bool
	 */
	private function is_rejected_item( $request ): bool {
		return $request instanceof WP_REST_Request && null !== $request->get_param( self::REJECTED_PARAM );
	}

	/**
	 * Screens one product or order from a REST request.
	 *
	 * @param array  $item The item's data.
	 * @param string $kind `product` or `order`.
	 *
	 * @return WP_Error|bool An error to reject it, true to drop its redundant type, false to let it through.
	 */
	private function screen_rest_item( array $item, string $kind ) {
		if ( 'order' === $kind ) {
			return $this->adds_unavailable_line( $item )
				? new WP_Error( self::ERROR_CODE, $this->get_order_item_error_message(), [ 'status' => 400 ] )
				: false;
		}

		$type = $item['type'] ?? null;
		if ( ! is_string( $type ) || ! isset( self::PLACEHOLDERS[ $type ] ) ) {
			return false;
		}

		// The REST controllers build the class from a named type without the product class filter.
		$classname = $this->legacy_proxy->call_static( \WC_Product_Factory::class, 'get_classname_from_product_type', $type );
		if ( is_string( $classname ) && $this->is_usable_class( $classname ) ) {
			return false;
		}

		$product_id = absint( $item['id'] ?? 0 );
		if ( $product_id && $this->legacy_proxy->call_static( \WC_Product_Factory::class, 'get_product_type', $product_id ) === $type ) {
			return true;
		}

		return new WP_Error( self::ERROR_CODE, $this->get_rest_error_message(), [ 'status' => 400 ] );
	}

	/**
	 * Whether an order request adds a line for, or moves a line to, a subscription product the store cannot sell.
	 *
	 * Lines are read the way the orders controllers read them: SKU first, then the variation, then the product.
	 * Lines that keep their product, and lines being removed, are left alone.
	 *
	 * @param array $order_data The order's data from the request.
	 *
	 * @return bool
	 */
	private function adds_unavailable_line( array $order_data ): bool {
		$lines = $order_data['line_items'] ?? null;
		if ( ! is_array( $lines ) ) {
			return false;
		}

		foreach ( $lines as $line ) {
			// Removals, as WC_REST_Orders_V2_Controller recognizes them: only an integer 0 quantity removes a line.
			if ( ! is_array( $line ) || ( isset( $line['quantity'] ) && 0 === $line['quantity'] ) ) {
				continue;
			}

			$product_id = $this->get_posted_product_id( $line );
			if ( ! $product_id ) {
				continue;
			}

			// Most lines name an available product: only lines naming an unavailable one need the stored line read.
			// A posted product and its variations are available or unavailable together, so the resolution below can
			// only lead from an unavailable product to the stored line's own product.
			$product = wc_get_product( $product_id );
			if ( ! $product instanceof WC_Product || ! $this->is_unavailable( $product ) ) {
				continue;
			}

			$item_id  = absint( $line['id'] ?? 0 );
			$existing = $item_id ? $this->legacy_proxy->call_static( \WC_Order_Factory::class, 'get_order_item', $item_id ) : null;
			if ( ! $existing instanceof WC_Order_Item_Product ) {
				return true;
			}

			$stored_product   = (int) $existing->get_product_id();
			$stored_variation = (int) $existing->get_variation_id();
			// As WooCommerce does: naming the line's parent product, with its parent or variation resolved (by ID or
			// SKU), keeps the variation, unless `variation_id` is posted as 0, which moves the line to the parent.
			$names_parent = $stored_variation && isset( $line['product_id'] ) && $stored_product === (int) $line['product_id'] && in_array( $product_id, [ $stored_product, $stored_variation ], true );
			if ( $names_parent ) {
				$clears_variation = array_key_exists( 'variation_id', $line ) && 0 === (int) $line['variation_id'];
				$product_id       = $clears_variation ? $stored_product : $stored_variation;
			}
			$stored_line_product = $stored_variation ? $stored_variation : $stored_product;
			if ( $stored_line_product !== $product_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The product a posted order line names, read as WC_REST_Orders_V2_Controller::get_product_id() reads it.
	 *
	 * @param array $line The posted line.
	 *
	 * @return int The product or variation ID, or 0 when the line names none.
	 */
	private function get_posted_product_id( array $line ): int {
		if ( ! empty( $line['sku'] ) && is_scalar( $line['sku'] ) ) {
			return (int) wc_get_product_id_by_sku( $line['sku'] );
		}

		if ( ! empty( $line['variation_id'] ) ) {
			return absint( $line['variation_id'] );
		}

		return absint( $line['product_id'] ?? 0 );
	}

	/**
	 * Whether a product class can stand for its type: it exists, and if it is WooCommerce Subscriptions' own class,
	 * the subscriptions API is running.
	 *
	 * The API check matches BundledSubscriptionsStateService::get_engine().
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

	/**
	 * Whether an order is about to gain, or move a line item to, a subscription product the store cannot sell.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return bool
	 */
	private function adds_unavailable_item( WC_Order $order ): bool {
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$changes = $item instanceof WC_Order_Item_Product ? $item->get_changes() : [];
			// A line keeps its product unless its product changes or it moves to another variation; dropping the
			// variation of a line keeps it on the same product.
			if ( ! $item instanceof WC_Order_Item_Product || ( $item->get_id() && ! isset( $changes['product_id'] ) && empty( $changes['variation_id'] ) ) ) {
				continue;
			}

			$product = $item->get_product();
			if ( $product instanceof WC_Product && $this->is_unavailable( $product ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The error REST order requests get when they add a subscription product the store cannot sell.
	 *
	 * @return string
	 */
	private function get_order_item_error_message(): string {
		return __( 'Subscription products cannot be added to orders. Please install WooCommerce Subscriptions to manage subscriptions.', 'woocommerce-payments' );
	}

	/**
	 * The error REST requests get when they name a subscription type the store cannot load.
	 *
	 * @return string
	 */
	private function get_rest_error_message(): string {
		return __( 'Subscription products need WooCommerce Subscriptions. Install and activate it to create or change subscription products.', 'woocommerce-payments' );
	}
}
