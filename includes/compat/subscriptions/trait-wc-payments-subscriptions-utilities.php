<?php
/**
 * Trait WC_Payments_Subscriptions_Utilities
 *
 * @package WooCommerce\Payments
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Utility functions related to WC Subscriptions.
 */
trait WC_Payments_Subscriptions_Utilities {

	/**
	 * WooCommerce Subscriptions classes that were not found, each with the number of autoloaders registered and of
	 * plugin activations at the time.
	 *
	 * @var array<string, int[]>
	 */
	private static $wcpay_missing_subscriptions_classes = [];

	/**
	 * Checks if subscriptions are enabled on the site.
	 *
	 * Subscriptions functionality is enabled if the WC Subscriptions plugin is active and greater than v 2.2, or the base feature is turned on.
	 *
	 * @return bool Whether subscriptions is enabled or not.
	 */
	public function is_subscriptions_enabled() {
		if ( $this->is_subscriptions_plugin_active() ) {
			return version_compare( $this->get_subscriptions_plugin_version(), '2.2.0', '>=' );
		}

		// TODO update this once we know how the base library feature will be enabled.
		return self::wcpay_subscriptions_class_exists( 'WC_Subscriptions_Core_Plugin' );
	}

	/**
	 * Returns whether this user is changing the payment method for a subscription.
	 *
	 * @param WC_Order|WC_Subscription|int|null $order Optional. The order being processed, or its ID.
	 *                                                 When it is a subscription, the request is always a
	 *                                                 payment method change.
	 *
	 * @return bool
	 */
	public function is_changing_payment_method_for_subscription( $order = null ) {
		// A subscription only ever reaches the gateway to change its payment method.
		if ( null !== $order && function_exists( 'wcs_is_subscription' ) && wcs_is_subscription( $order ) ) {
			return true;
		}

		if ( isset( $_GET['change_payment_method'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return wcs_is_subscription( wc_clean( wp_unslash( $_GET['change_payment_method'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		return false;
	}

	/**
	 * Returns boolean value indicating whether payment for an order will be recurring,
	 * as opposed to single.
	 *
	 * @param int $order_id ID for corresponding WC_Order in process.
	 *
	 * @return bool
	 */
	public function is_payment_recurring( $order_id ) {
		if ( ! $this->is_subscriptions_enabled() ) {
			return false;
		}

		// `wcs_order_contains_subscription()` defaults to the 'parent', 'resubscribe' and 'switch' order
		// types and deliberately excludes renewals. A customer manually paying a (failed or pending)
		// renewal order through the checkout must still be treated as a recurring payment so the card is
		// vaulted and saved (setup_future_usage), otherwise the subscription keeps the old payment method
		// and the next automatic renewal fails. See WOOPMNT-2882.
		return $this->is_changing_payment_method_for_subscription()
			|| wcs_order_contains_subscription( $order_id )
			|| ( function_exists( 'wcs_order_contains_renewal' ) && wcs_order_contains_renewal( $order_id ) );
	}

	/**
	 * Returns a boolean value indicating whether the save payment checkbox should be
	 * displayed during checkout.
	 *
	 * Returns `false` if the cart currently has a subscriptions or if the request has a
	 * `change_payment_method` GET parameter. Returns the value in `$display` otherwise.
	 *
	 * @param bool $display Bool indicating whether to show the save payment checkbox in the absence of subscriptions.
	 *
	 * @return bool Indicates whether the save payment method checkbox should be displayed or not.
	 */
	public function display_save_payment_method_checkbox( $display ) {
		if ( ! class_exists( 'WC_Subscriptions_Cart' ) ) {
			return false;
		}
		if ( WC_Subscriptions_Cart::cart_contains_subscription() || $this->is_changing_payment_method_for_subscription() ) {
			return false;
		}
		// Only render the "Save payment method" checkbox if there are no subscription products in the cart.
		return $display;
	}

	/**
	 * Returns boolean on whether current WC_Cart or WC_Subscriptions_Cart
	 * contains a subscription or subscription renewal item
	 *
	 * @return bool
	 */
	public function is_subscription_item_in_cart() {
		if ( self::wcpay_subscriptions_class_exists( 'WC_Subscriptions_Cart' ) && $this->is_subscriptions_enabled() ) {
			return WC_Subscriptions_Cart::cart_contains_subscription() || $this->cart_contains_renewal();
		}
		return false;
	}

	/**
	 * Checks the cart to see if it contains a subscription product renewal.
	 *
	 * @return mixed The cart item containing the renewal as an array, else false.
	 */
	public function cart_contains_renewal() {
		if ( ! function_exists( 'wcs_cart_contains_renewal' ) ) {
			return false;
		}
		return wcs_cart_contains_renewal();
	}

	/**
	 * Checks if the WC Subscriptions plugin is active.
	 *
	 * @return bool Whether the plugin is active or not.
	 */
	public function is_subscriptions_plugin_active() {
		return self::wcpay_subscriptions_class_exists( 'WC_Subscriptions' );
	}

	/**
	 * Gets the version of WooCommerce Subscriptions that is active.
	 *
	 * @return null|string The plugin version. Returns null when WC Subscriptions is not active/loaded.
	 */
	public function get_subscriptions_plugin_version() {
		return class_exists( 'WC_Subscriptions' ) ? WC_Subscriptions::$version : null;
	}

	/**
	 * Checks whether a WooCommerce Subscriptions class exists, without repeating a lookup that already failed.
	 *
	 * Stores without WooCommerce Subscriptions ask hundreds of times per request, and every failed class_exists()
	 * runs all registered autoloaders. A failed lookup is remembered until the class is declared, the number of
	 * registered autoloaders changes or a plugin is activated. This assumes that a class which becomes loadable after
	 * plugins have loaded brings a new autoloader: WooCommerce Subscriptions and the bundled subscriptions-core each
	 * register their own. The Jetpack autoloader can gain classes without a new registration, when a plugin is
	 * activated in the request.
	 *
	 * @param string $class_name The class name.
	 *
	 * @return bool Whether the class exists.
	 */
	private static function wcpay_subscriptions_class_exists( string $class_name ): bool {
		if ( class_exists( $class_name, false ) ) {
			return true;
		}

		// Nothing is remembered before plugins_loaded fires; from then on, the autoloader and activation counts decide.
		if ( ! did_action( 'plugins_loaded' ) ) {
			return class_exists( $class_name );
		}

		$signal = [ count( spl_autoload_functions() ), did_action( 'activated_plugin' ) ];
		if ( ( self::$wcpay_missing_subscriptions_classes[ $class_name ] ?? null ) === $signal ) {
			return false;
		}

		self::$wcpay_missing_subscriptions_classes[ $class_name ] = $signal;

		return class_exists( $class_name );
	}

	/**
	 * Gets the version of the subscriptions-core library.
	 *
	 * @return null|string The version number of subscriptions-core or null if not active.
	 */
	public function get_subscriptions_core_version() {
		$subscriptions_core_instance = WC_Subscriptions_Core_Plugin::instance();

		// For backwards compatibility with older versions of WC Subscriptions, we need to do an existence check.
		if ( method_exists( $subscriptions_core_instance, 'get_library_version' ) ) {
			return $subscriptions_core_instance->get_library_version();
		}
		return $subscriptions_core_instance ? $subscriptions_core_instance->get_plugin_version() : null;
	}

	/**
	 * Gets the total number of subscriptions that have already been migrated.
	 *
	 * @return int The total number of subscriptions migrated.
	 */
	public function get_subscription_migrated_count() {
		if ( ! function_exists( 'wcs_get_orders_with_meta_query' ) ) {
			return 0;
		}

		return count(
			wcs_get_orders_with_meta_query(
				[
					'status'     => 'any',
					'return'     => 'ids',
					'type'       => 'shop_subscription',
					'limit'      => -1,
					'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
						[
							'key'     => '_migrated_wcpay_subscription_id',
							'compare' => 'EXISTS',
						],
					],
				]
			)
		);
	}
}
