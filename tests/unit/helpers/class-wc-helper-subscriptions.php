<?php
/**
 * Subscriptions helpers.
 *
 * @package WooCommerce\Payments\Tests
 */

use Symfony\Component\Process\Process;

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

	/**
	 * Exercise an extension-presence variant in a PHP process that loads only the classes it uses.
	 * Starting a WordPress test process would install tables and clear uploads in the parent's fixture.
	 *
	 * @param string $code Standalone PHP source.
	 * @param string ...$arguments Paths to the source files to load.
	 * @return string Output from the child.
	 * @throws \Symfony\Component\Process\Exception\ExceptionInterface If PHP did not complete the probe successfully.
	 */
	public static function run_in_fresh_process( string $code, string ...$arguments ): string {
		$environment = array_fill_keys( array_keys( getenv() + $_ENV ), false );
		// PHP 7.4 can load JSON through php.ini. Keep configured extensions available to the child.
		$environment['XDEBUG_MODE'] = 'off';
		$process                    = new Process( [ PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', ...$arguments ], null, $environment );
		$process->mustRun();

		return $process->getOutput();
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
}
