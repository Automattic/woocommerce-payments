<?php
/**
 * Subscriptions helpers.
 *
 * @package WooCommerce\Payments\Tests
 */

// Set up subscriptions mocks.

function wcs_order_contains_subscription( $order ) {
	if ( ! WC_Subscriptions::$wcs_order_contains_subscription ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_order_contains_subscription )( $order );
}

function wcs_get_subscriptions_for_order( $order, $args = [] ) {
	if ( ! WC_Subscriptions::$wcs_get_subscriptions_for_order ) {
		return [];
	}
	return ( WC_Subscriptions::$wcs_get_subscriptions_for_order )( $order, $args );
}

// Same as subscriptions-core: the 'resubscribe' relation lookup.
function wcs_get_subscriptions_for_resubscribe_order( $order ) {
	return wcs_get_subscriptions_for_order( $order, [ 'order_type' => 'resubscribe' ] );
}

function wcs_get_subscriptions_for_renewal_order( $order ) {
	if ( ! WC_Subscriptions::$wcs_get_subscriptions_for_renewal_order ) {
		return [];
	}
	return ( WC_Subscriptions::$wcs_get_subscriptions_for_renewal_order )( $order );
}

function wcs_is_subscription( $order ) {
	if ( ! WC_Subscriptions::$wcs_is_subscription ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_is_subscription )( $order );
}

function wcs_get_subscription( $subscription ) {
	if ( ! WC_Subscriptions::$wcs_get_subscription ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_get_subscription )( $subscription );
}

function wcs_cart_contains_renewal() {
	if ( ! WC_Subscriptions::$wcs_cart_contains_renewal ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_cart_contains_renewal )();
}

function wcs_get_order_type_cart_items( $order_type ) {
	if ( ! WC_Subscriptions::$wcs_get_order_type_cart_items ) {
		return [];
	}
	return ( WC_Subscriptions::$wcs_get_order_type_cart_items )( $order_type );
}

function wcs_cart_contains_resubscribe() {
	if ( ! WC_Subscriptions::$wcs_cart_contains_resubscribe ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_cart_contains_resubscribe )();
}

function wcs_cart_contains_switches() {
	if ( ! WC_Subscriptions::$wcs_cart_contains_switches ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_cart_contains_switches )();
}

function wcs_create_renewal_order( $subscription ) {
	if ( ! WC_Subscriptions::$wcs_create_renewal_order ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_create_renewal_order )( $subscription );
}

function wcs_get_subscriptions( $args ) {
	if ( ! WC_Subscriptions::$wcs_get_subscriptions ) {
		return [];
	}
	return ( WC_Subscriptions::$wcs_get_subscriptions )( $args );
}

function wcs_order_contains_renewal( $order ) {
	if ( ! WC_Subscriptions::$wcs_order_contains_renewal ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_order_contains_renewal )( $order );
}

function wcs_order_contains_resubscribe( $order ) {
	if ( ! WC_Subscriptions::$wcs_order_contains_resubscribe ) {
		return false;
	}
	return ( WC_Subscriptions::$wcs_order_contains_resubscribe )( $order );
}

function wcs_order_contains_early_renewal( $order ) {
	if ( ! WC_Subscriptions::$wcs_order_contains_early_renewal ) {
		return false;
	}
	return ( WC_Subscriptions::$wcs_order_contains_early_renewal )( $order );
}

function wcs_get_orders_with_meta_query( $args ) {
	if ( ! WC_Subscriptions::$wcs_get_orders_with_meta_query ) {
		return [];
	}
	return ( WC_Subscriptions::$wcs_get_orders_with_meta_query )( $args );
}

function wcs_is_manual_renewal_required() {
	if ( ! WC_Subscriptions::$wcs_is_manual_renewal_required ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_is_manual_renewal_required )();
}

function wcs_is_manual_renewal_enabled() {
	if ( ! WC_Subscriptions::$wcs_is_manual_renewal_enabled ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_is_manual_renewal_enabled )();
}

function wcs_is_checkout_blocks_api_request( $endpoint = '' ) {
	if ( ! WC_Subscriptions::$wcs_is_checkout_blocks_api_request ) {
		return;
	}
	return ( WC_Subscriptions::$wcs_is_checkout_blocks_api_request )( $endpoint );
}

/**
 * Class WC_Subscriptions.
 *
 * This helper class should ONLY be used for unit tests!.
 */
class WC_Subscriptions {
	/**
	 * Subscriptions version, defaults to 4.0.0
	 *
	 * @var string
	 */
	public static $version = '4.0.0';

	/**
	 * wcs_order_contains_subscription mock.
	 *
	 * @var function
	 */
	public static $wcs_order_contains_subscription = null;

	/**
	 * wcs_get_subscriptions_for_order mock.
	 *
	 * @var function
	 */
	public static $wcs_get_subscriptions_for_order = null;

	/**
	 * wcs_get_subscriptions_for_renewal_order mock.
	 *
	 * @var function
	 */
	public static $wcs_get_subscriptions_for_renewal_order = null;

	/**
	 * wcs_is_subscription mock.
	 *
	 * @var function
	 */
	public static $wcs_is_subscription = null;

	/**
	 * wcs_get_subscription mock.
	 *
	 * @var function
	 */
	public static $wcs_get_subscription = null;

	/**
	 * wcs_get_subscriptions mock.
	 *
	 * @var function
	 */
	public static $wcs_get_subscriptions = null;

	/**
	 * wcs_cart_contains_renewal mock.
	 *
	 * @var function
	 */
	public static $wcs_cart_contains_renewal = null;

	/**
	 * wcs_get_order_type_cart_items mock.
	 *
	 * @var function
	 */
	public static $wcs_get_order_type_cart_items = null;

	/**
	 * wcs_cart_contains_resubscribe mock.
	 *
	 * @var function
	 */
	public static $wcs_cart_contains_resubscribe = null;

	/**
	 * wcs_cart_contains_switches mock.
	 *
	 * @var function
	 */
	public static $wcs_cart_contains_switches = null;

	/**
	 * wcs_create_renewal_order mock.
	 *
	 * @var function
	 */
	public static $wcs_create_renewal_order = null;

	/**
	 * wcs_get_orders_with_meta_query mock.
	 *
	 * @var function
	 */
	public static $wcs_get_orders_with_meta_query = null;

	/**
	 * wcs_order_contains_renewal mock.
	 *
	 * @var function
	 */
	public static $wcs_order_contains_renewal = null;

	/**
	 * wcs_order_contains_resubscribe mock.
	 *
	 * @var function
	 */
	public static $wcs_order_contains_resubscribe = null;

	/**
	 * wcs_order_contains_early_renewal mock.
	 *
	 * @var function
	 */
	public static $wcs_order_contains_early_renewal = null;

	/**
	 * wcs_is_manual_renewal_required mock.
	 *
	 * @var function
	 */
	public static $wcs_is_manual_renewal_required = null;

	/**
	 * wcs_is_manual_renewal_enabled mock.
	 *
	 * @var function
	 */
	public static $wcs_is_manual_renewal_enabled = null;

	/**
	 * wcs_is_checkout_blocks_api_request mock.
	 *
	 * @var function
	 */
	public static $wcs_is_checkout_blocks_api_request = null;

	/**
	 * Finds the slot of the card gateway that registered a Subscriptions callback.
	 *
	 * @param string $hook Hook name.
	 * @param string $method Gateway method.
	 * @return string|null Callback slot on the integration's default priority.
	 */
	public static function find_gateway_hook_slot( string $hook, string $method ): ?string {
		foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks[10] ?? [] as $slot => $entry ) {
			$callback = $entry['function'];
			if ( is_array( $callback ) && $callback[0] instanceof WC_Payment_Gateway_WCPay &&
				WC_Payment_Gateway_WCPay::GATEWAY_ID === $callback[0]->id && $method === $callback[1] ) {
				return $slot;
			}
		}

		return null;
	}

	public static function set_wcs_order_contains_subscription( $callback ) {
		self::$wcs_order_contains_subscription = $callback;
	}

	public static function set_wcs_get_subscriptions_for_order( $callback ) {
		self::$wcs_get_subscriptions_for_order = $callback;
	}

	public static function set_wcs_get_subscriptions_for_renewal_order( $callback ) {
		self::$wcs_get_subscriptions_for_renewal_order = $callback;
	}

	public static function set_wcs_is_subscription( $callback ) {
		self::$wcs_is_subscription = $callback;
	}

	public static function set_wcs_get_subscription( $callback ) {
		self::$wcs_get_subscription = $callback;
	}

	public static function set_wcs_get_subscriptions( $callback ) {
		self::$wcs_get_subscriptions = $callback;
	}

	public static function wcs_cart_contains_renewal( $callback ) {
		self::$wcs_cart_contains_renewal = $callback;
	}

	public static function wcs_get_order_type_cart_items( $callback ) {
		self::$wcs_get_order_type_cart_items = $callback;
	}

	public static function wcs_cart_contains_resubscribe( $callback ) {
		self::$wcs_cart_contains_resubscribe = $callback;
	}

	public static function wcs_cart_contains_switches( $callback ) {
		self::$wcs_cart_contains_switches = $callback;
	}

	public static function wcs_create_renewal_order( $callback ) {
		self::$wcs_create_renewal_order = $callback;
	}

	public static function wcs_order_contains_renewal( $callback ) {
		self::$wcs_order_contains_renewal = $callback;
	}

	public static function wcs_order_contains_resubscribe( $callback ) {
		self::$wcs_order_contains_resubscribe = $callback;
	}

	public static function wcs_order_contains_early_renewal( $callback ) {
		self::$wcs_order_contains_early_renewal = $callback;
	}

	public static function is_duplicate_site() {
		return false;
	}

	public static function set_wcs_is_manual_renewal_required( $callback ) {
		self::$wcs_is_manual_renewal_required = $callback;
	}

	public static function set_wcs_is_manual_renewal_enabled( $callback ) {
		self::$wcs_is_manual_renewal_enabled = $callback;
	}

	public static function set_wcs_is_checkout_blocks_api_request( $callback ) {
		self::$wcs_is_checkout_blocks_api_request = $callback;
	}

	/**
	 * Makes wcs_get_subscriptions_for_order() return the subscription for this order only, and only when the requested
	 * order types name the relation (the real function defaults to parent and switch).
	 *
	 * @param WC_Order        $order        The related order.
	 * @param string          $relation     The relation type, such as 'renewal'.
	 * @param WC_Subscription $subscription The subscription to return.
	 */
	public static function mock_related_subscription( WC_Order $order, string $relation, $subscription ) {
		self::set_wcs_get_subscriptions_for_order(
			function ( $order_or_id, $args = [] ) use ( $order, $relation, $subscription ) {
				$order_id   = $order_or_id instanceof WC_Order ? $order_or_id->get_id() : (int) $order_or_id;
				$order_type = (array) ( $args['order_type'] ?? [ 'parent', 'switch' ] );

				return $order_id === $order->get_id() && in_array( $relation, $order_type, true ) ? [ 1 => $subscription ] : [];
			}
		);
	}
}
