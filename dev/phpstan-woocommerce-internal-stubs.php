<?php
/**
 * PHPStan stubs for WooCommerce classes that the published WooCommerce stubs leave out.
 *
 * The `php-stubs/woocommerce-stubs` package skips WooCommerce's `Internal` namespace. Code that
 * calls an internal class must cope with it changing or going away.
 *
 * Consumers: PHPStan only (`phpstan.neon` → `scanFiles`). PHPUnit and production load the real classes.
 *
 * @package WooCommerce\Payments
 */

namespace Automattic\WooCommerce\Internal\Utilities;

/**
 * Stub of WooCommerce's user utilities. should_user_verify_order_email() exists from WooCommerce 8.6.
 */
class Users {
	/**
	 * Whether a visitor must confirm an order's billing email before seeing the order.
	 *
	 * @param int         $order_id       The order ID.
	 * @param string|null $supplied_email The email the visitor submitted, if any.
	 * @param string      $context        Where the check runs, such as 'order-pay' or 'order-received'.
	 *
	 * @return bool
	 */
	public static function should_user_verify_order_email( $order_id, $supplied_email = null, $context = 'view' ) {
		return true;
	}
}

namespace Automattic\WooCommerce\EmailEditor\Engine\PersonalizationTags;

/**
 * The email editor ships as a separate package inside WooCommerce.
 *
 * @method string get_name()
 * @method string get_token()
 * @method string get_category()
 * @method array get_attributes()
 * @method string get_value_to_insert()
 * @method array get_post_types()
 * @method string get_value_type()
 * @method string execute_callback(array $context, array $args)
 */
class Personalization_Tag {
	public function __construct( string $name, string $token, string $category, callable $callback, array $attributes, ?string $value_to_insert, array $post_types, string $value_type ) {}
}

/**
 * @method Personalization_Tag|null unregister(string $token)
 * @method void register(Personalization_Tag $tag)
 */
class Personalization_Tags_Registry {}
