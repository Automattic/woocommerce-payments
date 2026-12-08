<?php
/**
 * Class WC_Payments_Payment_Request_Session
 *
 * @package WooCommerce\Payments
 */

use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Payments_Payment_Request_Session class.
 */
class WC_Payments_Payment_Request_Session {
	/**
	 * Nonce action that lets product-page requests use their own isolated tokenized cart session.
	 * It lives here because this class loads even when WC_Payments::init() bails early.
	 */
	const TOKENIZED_CART_SESSION_NONCE_ACTION = 'woopayments_tokenized_cart_session_nonce';

	/**
	 * Name of the parameter added to the "order received" page for orders placed with the custom session handler on product pages.
	 *
	 * @var string Name of the parameter.
	 */
	private static $prevent_empty_cart_parameter = 'woopayments-custom-session';

	/**
	 * Used as a temporary reference to cart data, so it can be restored later.
	 *
	 * @var null|WC_Cart Temporary reference to cart data.
	 */
	private $cart_clone = null;

	/**
	 * Init the hooks.
	 *
	 * @return void
	 */
	public function init() {
		// adding this filter with a higher priority than the session handler of the Store API.
		add_filter( 'woocommerce_session_handler', [ $this, 'add_payment_request_store_api_session_handler' ], 20 );

		// checking to ensure we're not erasing the cart on the "order received" page.
		if ( self::is_custom_session_order_received_page() ) {
			add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
			add_filter( 'woocommerce_cart_session_initialize', '__return_false' );
			add_action(
				'woocommerce_before_cart_emptied',
				[ $this, 'save_old_cart_data_for_restore' ]
			);
			add_action(
				'woocommerce_cart_emptied',
				[ $this, 'restore_old_cart_data' ]
			);
		}
	}

	/**
	 * Saves an instance of the current cart, so it can be restored later.
	 * Used on the "order received" page for orders placed with the PRB. The "order received" page empties the cart, otherwise.
	 *
	 * @return void
	 */
	public function save_old_cart_data_for_restore() {
		$this->cart_clone = clone WC()->cart;
	}

	/**
	 * Restores the cart saved previously.
	 *
	 * @return void
	 */
	public function restore_old_cart_data() {
		if ( ! $this->cart_clone ) {
			return;
		}

		WC()->cart->cart_contents         = $this->cart_clone->cart_contents;
		WC()->cart->removed_cart_contents = $this->cart_clone->removed_cart_contents;
		WC()->cart->applied_coupons       = $this->cart_clone->applied_coupons;

		$this->cart_clone = null;
	}

	/**
	 * Mark the order-received URL so a purchase from the isolated product cart leaves the shopper's regular cart intact.
	 *
	 * @param string $return_url The URL for the "Order received" page.
	 *
	 * @return string
	 */
	public function store_api_order_received_return_url( $return_url ) {
		return add_query_arg( self::$prevent_empty_cart_parameter, '1', $return_url );
	}

	/**
	 * Whether this request is the "order received" page of an order placed from the isolated product-page cart.
	 *
	 * Reads REQUEST_URI because it runs at `plugins_loaded`, before WordPress parses the URL, so `is_order_received_page()` isn't usable yet.
	 * WooCommerce builds the receipt URL from the configured endpoint slug, which stores can rename, so the default slug alone isn't enough.
	 * The slug must be followed by the order ID, as a path segment (`/<slug>/<id>`) or a plain-permalink query arg (`<slug>=<id>`), so a short
	 * or generic slug doesn't match other pages. Both sides are URL-decoded because a translated slug can be stored percent-encoded (lowercase,
	 * by sanitize_title()) or as raw UTF-8, while browsers and proxies may send it with uppercase escapes.
	 *
	 * @return bool
	 **/
	public static function is_custom_session_order_received_page() {
		// ignoring because we're not storing the value anywhere, just checking its existence.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$request_uri = (string) ( $_SERVER['REQUEST_URI'] ?? '' );
		if ( false === strpos( $request_uri, self::$prevent_empty_cart_parameter ) ) {
			return false;
		}

		$configured_endpoint = get_option( 'woocommerce_checkout_order_received_endpoint', 'order-received' );
		$endpoints           = [ 'order-received' ];
		if ( is_string( $configured_endpoint ) && '' !== $configured_endpoint ) {
			$endpoints[] = $configured_endpoint;
		}

		$path       = rawurldecode( (string) wp_parse_url( $request_uri, PHP_URL_PATH ) );
		$query_args = [];
		wp_parse_str( (string) wp_parse_url( $request_uri, PHP_URL_QUERY ), $query_args );
		foreach ( array_unique( $endpoints ) as $endpoint ) {
			$endpoint = rawurldecode( $endpoint );
			if ( preg_match( '#/' . preg_quote( $endpoint, '#' ) . '/\d+(/|$)#', $path ) ) {
				return true;
			}
			if ( isset( $query_args[ $endpoint ] ) && is_string( $query_args[ $endpoint ] ) && ctype_digit( $query_args[ $endpoint ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether this request needs the product-page express checkout session handling at all.
	 *
	 * Called from `wcpay_init()` so the handler only loads for its own requests and doesn't interfere with other payment methods
	 * (see https://github.com/Automattic/woocommerce-payments/pull/9021): the custom-session receipt page, which restores the regular cart,
	 * and Store API requests carrying the product-page session nonce header.
	 *
	 * @return bool
	 */
	public static function should_init_for_request() {
		return self::is_custom_session_order_received_page() || ! empty( $_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] );
	}

	/**
	 * Generates a session token for the response headers.
	 *
	 * @return string
	 */
	protected function get_session_token() {
		return JsonWebToken::create(
			[
				'session_id' => WC()->session->session_id,
				'exp'        => time() + intval( apply_filters( 'wc_session_expiration', DAY_IN_SECONDS * 2 ) ), // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core hook, not defined by WooPayments.
				'iss'        => 'woopayments/product-page',
			],
			'@' . wp_salt()
		);
	}

	/**
	 * Adding the session key to the Store API response, to ensure the session can be retrieved later.
	 *
	 * @param mixed $response Response to replace the requested version with.
	 *
	 * @return mixed
	 */
	public function store_api_headers( $response ) {
		$response->header( 'X-WooPayments-Tokenized-Cart-Session', $this->get_session_token() );

		return $response;
	}

	/**
	 * Adding the session key to the Store API response, to ensure the session can be retrieved later.
	 *
	 * @param mixed            $response Response to replace the requested version with.
	 * @param \WP_REST_Server  $server Server instance.
	 * @param \WP_REST_Request $request Request used to generate the response.
	 *
	 * @return mixed
	 */
	public function maybe_clear_cart_data( $response, $server, $request ) {
		if ( $request->get_header( 'X-WooPayments-Tokenized-Cart-Is-Ephemeral-Cart' ) === '1' ) {
			// the customer id value doesn't matter.
			// in this case, we'll be using the `WC_Payments_Payment_Request_Session_Handler` session handler,
			// which will use the correct customer ID to delete.
			// I am specifically calling `delete_session` instead of `forget_session` or `destroy_session`,
			// because those methods might delete the customer's cookies (which we want to keep).
			WC()->session->delete_session( 0 );
			WC()->cart->empty_cart();
		}

		return $response;
	}

	/**
	 * This filter is used to add a custom session handler before processing Store API request callbacks.
	 * This is only necessary because the Store API SessionHandler currently doesn't provide an `init_session_cookie` method.
	 *
	 * @param string $default_session_handler The default session handler class name.
	 *
	 * @return string The session handler class name.
	 */
	public function add_payment_request_store_api_session_handler( $default_session_handler ) {
		$nonce = wc_clean( wp_unslash( $_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] ?? null ) );
		if ( ! wp_verify_nonce( $nonce, self::TOKENIZED_CART_SESSION_NONCE_ACTION ) ) {
			return $default_session_handler;
		}

		if ( ! \WC_Payments_Utils::is_store_api_request() ) {
			return $default_session_handler;
		}

		if ( ! class_exists( JsonWebToken::class ) ) {
			return $default_session_handler;
		}

		// checking if the token is valid, if it's provided.
		// there can also be a case where the token is not provided, but we should still use the custom session handler.
		$cart_token = wc_clean( wp_unslash( $_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION'] ?? null ) );
		if (
			$cart_token && ! JsonWebToken::validate( $cart_token, '@' . wp_salt() )
		) {
			return $default_session_handler;
		}

		// ensures cart contents aren't merged across different sessions for the same customer.
		add_filter( 'woocommerce_persistent_cart_enabled', '__return_false' );
		// when an order is placed via the Store API on product pages, we need to slightly modify the "order received" URL.
		add_filter( 'woocommerce_get_return_url', [ $this, 'store_api_order_received_return_url' ] );
		// ensuring that the `X-WooPayments-Tokenized-Cart-Session` response header is added to the response.
		add_filter( 'rest_post_dispatch', [ $this, 'store_api_headers' ] );
		// clearing the cart contents if the request is made just to fetch product attributes and prices.
		add_filter( 'rest_post_dispatch', [ $this, 'maybe_clear_cart_data' ], 10, 3 );

		require_once WCPAY_ABSPATH . '/includes/class-wc-payments-payment-request-session-handler.php';

		return WC_Payments_Payment_Request_Session_Handler::class;
	}
}
