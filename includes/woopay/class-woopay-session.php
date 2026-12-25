<?php
/**
 * Class WooPay_Session.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\WooPay;

use Automattic\Jetpack\Connection\Rest_Authentication;
use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Automattic\WooCommerce\StoreApi\RoutesController;
use Automattic\WooCommerce\StoreApi\StoreApi;
use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use Jetpack_Options;
use WCPay\Blocks_Data_Extractor;
use WCPay\Logger;
use WCPay\Platform_Checkout\SessionHandler;
use WCPay\Platform_Checkout\WooPay_Store_Api_Token;
use WCPay\WooPay\WooPay_Scheduler;
use WC_Customer;
use WC_Payments;
use WC_Payments_Customer_Service;
use WC_Payments_Features;
use WCPay\MultiCurrency\MultiCurrency;
use WP_REST_Request;

/**
 * Class responsible for handling woopay sessions.
 * This class should be loaded as soon as possible so the correct session is loaded.
 * So don't load it in the WC_Payments::init() function.
 */
class WooPay_Session {

	const STORE_API_NAMESPACE_PATTERN = '@^(wc/store(/v[\d]+)?|store-api)$@';

	const WOOPAY_SESSION_KEY = 'woopay-user-data';

	/**
	 * Nonce action for saving the blocks checkout "save my information" choice in the session.
	 *
	 * The `woocommerce` prefix is required: WooCommerce binds nonces whose action starts with it
	 * to the shopper's own session.
	 */
	const SAVE_USER_NONCE_ACTION = 'woocommerce_payments_woopay_save_user';

	/**
	 * How old a WooPay attestation envelope may be, in seconds.
	 *
	 * The envelope carries no nonce of its own, so freshness bounds how long a replay of
	 * an observed one stays interesting. Five minutes. Each envelope is also spent on
	 * first use — see `claim_attestation()` — so this bounds the window in which a
	 * *never-delivered* envelope could be raced, not one already used.
	 */
	const ATTESTATION_MAX_AGE = 300;

	/**
	 * Request parameter carrying a WooPay attestation envelope.
	 *
	 * Its own name rather than the `encrypted_data` key `get_user_email()` reads. That is
	 * an older exchange with a different payload and different rules, and one being taken
	 * for the other is the kind of mistake a shared name makes easy.
	 */
	const ATTESTATION_PARAM = 'woopay_attestation';

	/**
	 * Transient prefix recording that an attestation envelope has been spent.
	 */
	const ATTESTATION_CLAIM_PREFIX = 'wcpay_woopay_attestation_';

	/**
	 * Request header carrying the envelope WooPay seals onto proxied checkout requests.
	 */
	const VOUCH_HEADER = 'HTTP_X_WOOPAY_ATTESTATION';

	/**
	 * Action of the nonce that lets WooPay act as a logged-in shopper.
	 *
	 * Separate from `wc_store_api`, the action of the Store API's own nonce.
	 */
	private const SESSION_NONCE_ACTION = 'wcpay_woopay_session';

	/**
	 * Action of the nonce that resolves a guest whose email WooPay verified to the account
	 * behind that email.
	 */
	private const VERIFIED_EMAIL_NONCE_ACTION = 'wcpay_woopay_verified_email';

	/**
	 * The store-minted nonce this request was authenticated with.
	 *
	 * Holds the `nonce` and the `user_id` it was verified for. Null when no nonce
	 * authenticated the request.
	 *
	 * @var array|null
	 */
	private static $verified_nonce = null;

	/**
	 * The user a blog token signature resolved this WooPay request to, or null.
	 *
	 * @var int|null
	 */
	private static $signed_user_id = null;

	/**
	 * Attestations already resolved on this request, keyed by envelope fingerprint.
	 *
	 * The permission check, the email lookup and the nonce gate each ask independently,
	 * and an envelope may only be spent once — so the answer has to be remembered rather
	 * than recomputed, or the second caller would see a replay of the first.
	 *
	 * @var array<string, array|null>
	 */
	private static $resolved_attestations = [];

	/**
	 * Order ID used for error handling.
	 *
	 * @var int|null
	 */
	private static $checkout_error_order_id = null;

	/**
	 * Whether the error handler has been registered.
	 *
	 * @var bool
	 */
	private static $is_error_handler_registered = false;

	/**
	 * Init the hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'determine_current_user', [ __CLASS__, 'determine_current_user_for_woopay' ], 20 );
		add_filter( 'woocommerce_session_handler', [ __CLASS__, 'add_woopay_store_api_session_handler' ], 20 );
		add_action( 'woocommerce_order_payment_status_changed', [ __CLASS__, 'woopay_order_payment_status_changed' ] );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'set_woopay_order_customer_ip' ] );
		add_action( 'woopay_restore_order_customer_id', [ __CLASS__, 'restore_order_customer_id_from_requests_with_verified_email' ] );
		add_filter( 'woocommerce_order_needs_payment', [ __CLASS__, 'woopay_trial_subscriptions_handler' ], 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ __CLASS__, 'catch_woopay_checkout_errors' ], 1, 1 );
		add_action( 'woocommerce_guest_session_to_user_id', [ __CLASS__, 'keep_woopay_user_data_on_login' ], 10, 2 );
		add_filter( 'rest_post_dispatch', [ __CLASS__, 'keep_verified_nonce_on_response' ], 20 );
		add_filter( 'woocommerce_store_api_disable_nonce_check', [ __CLASS__, 'skip_store_api_nonce_check_for_verified_nonce' ] );

		register_deactivation_hook( WCPAY_PLUGIN_FILE, [ __CLASS__, 'run_and_remove_woopay_restore_order_customer_id_schedules' ] );

		add_filter( 'automatewoo/referrals/referred_order_advocate', [ __CLASS__, 'automatewoo_refer_a_friend_referral_from_parameter' ] );

		// Override REMOTE_ADDR early so WooCommerce records the customer's real IP, not the WooPay server IP.
		self::maybe_override_customer_ip();
	}

	/**
	 * This filter is used to add a custom session handler before processing Store API request callbacks.
	 * This is only necessary because the Store API SessionHandler currently doesn't provide an `init_session_cookie` method.
	 *
	 * @param string $default_session_handler The default session handler class name.
	 *
	 * @return string The session handler class name.
	 */
	public static function add_woopay_store_api_session_handler( $default_session_handler ) {
		// WooCommerce signs other tokens with the same secret, such as the link token in a shared checkout URL, so the issuer is checked too.
		if (
		self::is_request_from_woopay() &&
		\WC_Payments_Utils::is_store_api_request() &&
		self::is_valid_request_with_cart_token()
		) {
			return SessionHandler::class;
		}

		return $default_session_handler;
	}

	/**
	 * Sets the current user as the user sent via the api from WooPay if present.
	 *
	 * @param \WP_User|null|int $user user to be used during the request.
	 *
	 * @return \WP_User|null|int
	 */
	public static function determine_current_user_for_woopay( $user ) {
		if ( ! self::is_request_from_woopay() ) {
			return $user;
		}

		$rest_route = self::get_parsed_rest_route();
		if ( null === $rest_route || ! \WC_Payments_Utils::is_store_api_route( $rest_route ) ) {
			return $user;
		}

		if ( ! self::is_woopay_enabled() ) {
			return $user;
		}

		// Validate that the request is authenticated, by a valid Cart-Token or by the blog
		// token signature a store still gets while WooPay is told to sign for it.
		if ( ! self::is_valid_request_with_cart_token() && ! self::is_authenticated_by_blog_token_signature() ) {
			// Settle the user as a guest before anything else on this path reads it. A read while
			// WordPress is still determining the user runs this filter again and recurses until PHP
			// runs out of stack: WordPress 6.3 to 6.7 do that when wp_die() sends its no-cache headers.
			wp_set_current_user( 0 );

			$error = self::get_unauthenticated_request_error();

			$error_data = $error->get_error_data();

			Logger::log( 'WooPay request rejected: ' . $error->get_error_code() );

			// Spelled out rather than passing the WP_Error itself: only handlers that run it
			// through _wp_die_process_input() would unpack the code and status, and the
			// handler is filterable.
			wp_die(
				esc_html( $error->get_error_message() ),
				'',
				[
					'response' => absint( $error_data['status'] ),
					'code'     => esc_html( $error->get_error_code() ),
				]
			);
		}

		$cart_token_user_id = self::get_user_id_from_cart_token();
		if ( null === $cart_token_user_id ) {
			return $user;
		}

		return $cart_token_user_id;
	}

	/**
	 * Returns the user ID from the cart token.
	 *
	 * @return int|null The User ID or null if there's no cart token in the request.
	 */
	public static function get_user_id_from_cart_token() {
		self::$verified_nonce = null;
		self::$signed_user_id = null;

		$payload = self::get_payload_from_cart_token();

		if ( null === $payload ) {
			return null;
		}

		$is_signed = self::is_authenticated_by_blog_token_signature();

		$session_handler = new SessionHandler();
		$session_data    = $session_handler->get_session( $payload->user_id );
		$customer        = maybe_unserialize( $session_data['customer'] );

		/*
		 * If the token is already authenticated, return the customer ID.
		 *
		 * A signed request stands on its own: the blog token proves WooPay composed it.
		 * Unsigned, a Cart-Token alone would resolve the account behind the session, which
		 * is a weaker pairing than this path used to require when every request was signed — so
		 * ask for the same store-minted nonce the verified-email branch below does.
		 *
		 * The nonce is `session_nonce` from the session payload. It is bound to the shopper's
		 * password and to the login session they started WooPay from, so changing the
		 * password or ending that session revokes it, and the store's responses hand the
		 * same value back rather than a fresh one (see keep_verified_nonce_on_response()).
		 * A shopper whose session-creation identity differs from their cart session's falls
		 * back to guest, which detaches the order from their account — logged rather than
		 * silent, since that is the failure worth noticing here.
		 *
		 * The verified-email nonce is accepted here too, for the account WooPay verified the
		 * email of. Once the branch below resolves that account, WooCommerce saves it as the
		 * cart session's customer, so the shopper's later requests arrive here with it.
		 */
		if ( is_numeric( $customer['id'] ) && intval( $customer['id'] ) > 0 ) {
			$customer_id = intval( $customer['id'] );

			if (
				! $is_signed &&
				! self::has_session_nonce_for_user( $customer_id ) &&
				! ( self::is_verified_email_of_user( $customer_id ) && self::has_verified_email_nonce_for_user( $customer_id ) )
			) {
				Logger::log( 'WooPay Cart-Token rejected: no store-minted nonce bound to the session customer. Resolving as guest.' );

				return null;
			}

			if ( $is_signed ) {
				self::$signed_user_id = $customer_id;
			}

			return $customer_id;
		}

		$woopay_verified_email_address = self::get_woopay_verified_email_address();
		$enabled_adapted_extensions    = get_option( WooPay_Scheduler::ENABLED_ADAPTED_EXTENSIONS_OPTION_NAME, [] );

		// If the email is verified on WooPay, matches session email (set during the redirection),
		// and the store has an adapted extension installed,
		// return the user to get extension data without authentication.
		if ( ( is_countable( $enabled_adapted_extensions ) ? count( $enabled_adapted_extensions ) : 0 ) > 0 && null !== $woopay_verified_email_address && ! empty( $customer['email'] ) ) {
			$user = get_user_by( 'email', $woopay_verified_email_address );

			if ( $woopay_verified_email_address === $customer['email'] && $user ) {
				/**
				 * This branch resolves a registered user from a request header, so the header
				 * has to be authenticated. A blog token signature authenticates it as coming
				 * from WooPay on WordPress.com. Without one, require instead the nonce this
				 * store minted for that specific user (email_verified_session_nonce).
				 */
				if ( ! $is_signed && ! self::has_verified_email_nonce_for_user( (int) $user->ID ) ) {
					Logger::log( 'WooPay verified email header rejected: no store-minted nonce bound to the requested user.' );

					return null;
				}

				if ( $is_signed ) {
					self::$signed_user_id = (int) $user->ID;
				}

				// Remove Gift Cards session cache to load account gift cards.
				add_filter( 'woocommerce_gc_account_session_timeout_minutes', '__return_false' );

				return $user->ID;
			}
		}

		return null;
	}

	/**
	 * Whether WooPay's verified email header names the given user, on a store where the
	 * verified-email nonce applies: one with an adapted extension enabled.
	 *
	 * @param int $uid The user ID.
	 * @return bool
	 */
	private static function is_verified_email_of_user( int $uid ): bool {
		$enabled_adapted_extensions = get_option( WooPay_Scheduler::ENABLED_ADAPTED_EXTENSIONS_OPTION_NAME, [] );

		if ( ( is_countable( $enabled_adapted_extensions ) ? count( $enabled_adapted_extensions ) : 0 ) === 0 ) {
			return false;
		}

		$verified_email_address = self::get_woopay_verified_email_address();
		$user                   = null !== $verified_email_address ? get_user_by( 'email', $verified_email_address ) : false;

		return $user && (int) $user->ID === $uid;
	}

	/**
	 * Hands the nonce that authenticated a WooPay request back in the response's Nonce header.
	 *
	 * WooPay replaces its nonce with the one each response carries. The Store API's own is
	 * for the `wc_store_api` action, so without this the shopper would be a guest from the
	 * second request on. It is the same value rather than a new one, so the nonce keeps its
	 * original lifetime.
	 *
	 * @param mixed $response The REST response.
	 * @return mixed The response.
	 */
	public static function keep_verified_nonce_on_response( $response ) {
		if (
			! $response instanceof \WP_HTTP_Response ||
			null === self::$verified_nonce ||
			! self::is_request_from_woopay() ||
			get_current_user_id() !== self::$verified_nonce['user_id']
		) {
			return $response;
		}

		$headers = $response->get_headers();

		if ( isset( $headers['Nonce'] ) ) {
			$response->header( 'Nonce', self::$verified_nonce['nonce'] );
		}

		return $response;
	}

	/**
	 * Skips the Store API's `wc_store_api` nonce check on a WooPay request a store-minted nonce
	 * or a blog token signature authenticated as a user.
	 *
	 * WooCommerce 9.3 and later skip that check on every request with a valid Cart-Token, which
	 * WooPay's always have. Earlier versions check the Nonce header on writes against the
	 * `wc_store_api` action, while the nonce WooPay sends for a logged-in shopper has its own,
	 * signed request or not. That check guards against cross-site requests made with the shopper's cookie, and
	 * WooPay's carry none.
	 *
	 * @param bool $disable_nonce_check Whether the nonce check is already disabled.
	 * @return bool
	 */
	public static function skip_store_api_nonce_check_for_verified_nonce( $disable_nonce_check ) {
		if ( ! self::is_request_from_woopay() ) {
			return $disable_nonce_check;
		}

		$current_user_id = get_current_user_id();

		if (
			( null !== self::$verified_nonce && $current_user_id === self::$verified_nonce['user_id'] ) ||
			( null !== self::$signed_user_id && $current_user_id === self::$signed_user_id )
		) {
			return true;
		}

		return $disable_nonce_check;
	}

	/**
	 * Update order data for extensions which uses cookies,
	 * also prevent set order customer ID on requests with
	 * email verified to skip the login screen on the TYP.
	 * After 10 minutes, the customer ID will be restored
	 * and the user will need to login to access the TYP.
	 *
	 * @param int $order_id The order ID being updated.
	 */
	public static function woopay_order_payment_status_changed( $order_id ) {
		if ( ! self::is_woopay_enabled() ) {
			return;
		}

		if ( ! self::is_request_from_woopay() || ! \WC_Payments_Utils::is_store_api_request() ) {
			return;
		}

		$woopay_adapted_extensions = new WooPay_Adapted_Extensions();
		$woopay_adapted_extensions->update_order_extension_data( $order_id );

		$woopay_verified_email_address = self::get_woopay_verified_email_address();

		if ( null === $woopay_verified_email_address ) {
			return;
		}

		$enabled_adapted_extensions = get_option( WooPay_Scheduler::ENABLED_ADAPTED_EXTENSIONS_OPTION_NAME, [] );

		if ( ( is_countable( $enabled_adapted_extensions ) ? count( $enabled_adapted_extensions ) : 0 ) === 0 ) {
			return;
		}

		$payload = self::get_payload_from_cart_token();

		if ( null === $payload ) {
			return;
		}

		$order = wc_get_order( $order_id );

		// Guest users user_id on the cart token payload looks like "t_hash" and the order
		// customer id is 0, logged in users is the real user id in both cases.
		$user_is_logged_in = $payload->user_id === $order->get_customer_id();

		if ( ! $user_is_logged_in && $woopay_verified_email_address === $order->get_billing_email() ) {
			$order->add_meta_data( 'woopay_merchant_customer_id', $order->get_customer_id(), true );
			$order->set_customer_id( 0 );
			$order->save();

			wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'woopay_restore_order_customer_id', [ $order_id ] );
		}
	}

	/**
	 * Restore the order customer ID after 10 minutes
	 * on requests with email verified.
	 *
	 * @param \WC_Order $order_id The order ID being updated.
	 */
	public static function restore_order_customer_id_from_requests_with_verified_email( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $order->meta_exists( 'woopay_merchant_customer_id' ) ) {
			return;
		}

		$order->set_customer_id( $order->get_meta( 'woopay_merchant_customer_id' ) );
		$order->delete_meta_data( 'woopay_merchant_customer_id' );
		$order->save();
	}

	/**
	 * Restore all WooPay verified email orders customer ID
	 * and disable the schedules when plugin is disabled.
	 */
	public static function run_and_remove_woopay_restore_order_customer_id_schedules() {
		// WooCommerce is disabled when disabling WCPay.
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return;
		}

		$args = [
			'meta_key' => 'woopay_merchant_customer_id', //phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
		'return'       => 'ids',
		];

		$order_ids = wc_get_orders( $args );

		if ( ! empty( $order_ids ) ) {
			foreach ( $order_ids as $order_id ) {
				self::restore_order_customer_id_from_requests_with_verified_email( $order_id );
			}
		}

		wp_clear_scheduled_hook( 'woopay_restore_order_customer_id' );
	}

	/**
	 * Fix for AutomateWoo - Refer A Friend Add-on
	 * plugin when using link referrals.
	 *
	 * @param int $advocate_id The advocate ID.
	 *
	 * @return false|int|mixed The advocate ID or false if the request is not from WooPay.
	 */
	public static function automatewoo_refer_a_friend_referral_from_parameter( $advocate_id ) {
		if ( ! self::is_request_from_woopay() || ! \WC_Payments_Utils::is_store_api_request() ) {
			return $advocate_id;
		}

		if ( ! self::is_woopay_enabled() ) {
			return $advocate_id;
		}

		if ( empty( $_GET['automatewoo_referral_id'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return false;
		}

		$automatewoo_referral = (int) wc_clean( wp_unslash( $_GET['automatewoo_referral_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification

		return $automatewoo_referral;
	}

	/**
	 * Process trial subscriptions for WooPay.
	 *
	 * @param bool      $needs_payment If the order needs payment.
	 * @param \WC_Order $order The order.
	 * @param array     $valid_order_statuses The valid order statuses.
	 */
	public static function woopay_trial_subscriptions_handler( $needs_payment, $order, $valid_order_statuses ) {
		if ( ! self::is_request_from_woopay() || ! \WC_Payments_Utils::is_store_api_request() ) {
			return $needs_payment;
		}

		if ( ! self::is_woopay_enabled() ) {
			return $needs_payment;
		}

		if ( ! class_exists( 'WC_Subscriptions_Cart' ) || $order->get_total() > 0 ) {
			return $needs_payment;
		}

		// Only an order still awaiting payment and placed from this cart may borrow the cart's answer.
		$cart_hash = WC()->cart instanceof \WC_Cart ? WC()->cart->get_cart_hash() : '';
		if ( ! $order->has_status( $valid_order_statuses ) || '' === $cart_hash || ! $order->has_cart_hash( $cart_hash ) ) {
			return $needs_payment;
		}

		if ( \WC_Subscriptions_Cart::cart_contains_subscription() ) {
			return true;
		}

		return $needs_payment;
	}

	/**
	 * Returns the payload from a cart token.
	 *
	 * @return object|null The cart token payload if it's valid.
	 */
	private static function get_payload_from_cart_token() {
		if ( ! isset( $_SERVER['HTTP_CART_TOKEN'] ) ) {
			return null;
		}

		if ( ! class_exists( JsonWebToken::class ) ) {
			return null;
		}

		$cart_token = wc_clean( wp_unslash( $_SERVER['HTTP_CART_TOKEN'] ) );

		if ( $cart_token && JsonWebToken::validate( $cart_token, '@' . wp_salt() ) ) {
			$payload = JsonWebToken::get_parts( $cart_token )->payload;

			if ( empty( $payload ) ) {
				return null;
			}

			// Store API namespace is used as the token issuer.
			if ( ! isset( $payload->iss ) || ! is_string( $payload->iss ) || ! preg_match( self::STORE_API_NAMESPACE_PATTERN, $payload->iss ) ) {
				return null;
			}

			return $payload;
		}

		return null;
	}

	/**
	 * Returns the encrypted session request for the frontend.
	 *
	 * @return array|\WP_Error The encrypted session request, an empty array if the server is not eligible
	 *                         for encryption, or the error from get_init_session_request().
	 */
	public static function get_frontend_init_session_request() {
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_encrypt' ) ) {
			return [];
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$order_id      = ! empty( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : null;
		$key           = ! empty( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : null;
		$billing_email = ! empty( $_POST['billing_email'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_email'] ) ) : null;
		// phpcs:enable
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, Generic.Arrays.DisallowLongArraySyntax.Found
		$appearance = ! empty( $_POST['appearance'] ) ? self::array_map_recursive( array( __CLASS__, 'sanitize_string' ), $_POST['appearance'] ) : null;

		$session = self::get_init_session_request( $order_id, $key, $billing_email, null, $appearance );

		if ( is_wp_error( $session ) ) {
			return $session;
		}

		return WooPay_Utilities::encrypt_and_sign_data( $session, WooPay_Utilities::SESSION_KEY_PURPOSE );
	}

	/**
	 * Retrieves cart data from the current session.
	 *
	 * If the request doesn't come from WooPay, this uses the same strategy in
	 * `hydrate_from_api` on the Checkout Block to retrieve cart data.
	 *
	 * @param bool                 $is_pay_for_order Whether the request is for a pay-for-order session.
	 * @param int|null             $order_id Pay-for-order order ID.
	 * @param string|null          $key Pay-for-order key.
	 * @param string|null          $billing_email Pay-for-order billing email.
	 * @param WP_REST_Request|null $woopay_request The WooPay request object.
	 *
	 * @return array|null The cart data, or null when the Store API refused the pay-for-order order.
	 */
	private static function get_cart_data( $is_pay_for_order, $order_id, $key, $billing_email, $woopay_request ) {
		if ( ! $woopay_request ) {
			if ( ! $is_pay_for_order ) {
				return rest_preload_api_request( [], '/wc/store/v1/cart' )['/wc/store/v1/cart']['body'];
			}

			$order_path = '/wc/store/v1/order/' . rawurlencode( (string) $order_id ) . '?key=' . rawurlencode( (string) $key ) . '&billing_email=' . rawurlencode( (string) $billing_email );

			// The preload keeps only 200 responses, so a refused order leaves no entry.
			return rest_preload_api_request( [], $order_path )[ $order_path ]['body'] ?? null;
		}

		$cart_request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$cart_request->set_header( 'Cart-Token', $woopay_request->get_header( 'cart_token' ) );
		return rest_do_request( $cart_request )->get_data();
	}

	/**
	 * Retrieves checkout data from the current session.
	 *
	 * If the request doesn't come from WooPay, this uses the same strategy in
	 * `hydrate_from_api` on the Checkout Block to retrieve checkout data.
	 *
	 * @param WP_REST_Request $woopay_request The WooPay request object.
	 * @return mixed The checkout data.
	 */
	private static function get_checkout_data( $woopay_request ) {
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

		if ( ! $woopay_request ) {
			$preloaded_checkout_data = rest_preload_api_request( [], '/wc/store/v1/checkout' );
			$checkout_data           = isset( $preloaded_checkout_data['/wc/store/v1/checkout'] ) ? $preloaded_checkout_data['/wc/store/v1/checkout']['body'] : '';
		} else {
			$checkout_request = new WP_REST_Request( 'GET', '/wc/store/v1/checkout' );
			$checkout_request->set_header( 'Cart-Token', $woopay_request->get_header( 'cart_token' ) );
			$checkout_data = rest_do_request( $checkout_request )->get_data();
		}

		remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );

		return $checkout_data;
	}

	/**
	 * Retrieves the user email from the current session.
	 *
	 * @param \WP_User             $user    The user object.
	 * @param WP_REST_Request|null $request The request that may carry an attestation envelope.
	 * @return string The user email.
	 */
	public static function get_user_email( $user, ?WP_REST_Request $request = null ) {
		// An email WooPay attested to outranks anything a caller can put in a plain request
		// parameter, and is the only source here that carries any proof of origin.
		$attested_email = self::get_woopay_attested_account_email( $request );

		if ( null !== $attested_email ) {
			return $attested_email;
		}

		if ( ! empty( $_POST['email'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			return sanitize_email( wp_unslash( $_POST['email'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}

		// Only the REST route passes a request.
		if ( null !== $request ) {
			$request_email = $request->get_param( 'email' );

			if ( ! empty( $request_email ) ) {
				// Already unslashed by the REST server.
				return sanitize_email( $request_email );
			}
		}

		if ( ! empty( $_POST['encrypted_data'] ) && is_array( $_POST['encrypted_data'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
			// The connect page's envelope. WooPay seals it with the undifferentiated blog token
			// for every store, so that is listed alongside the derived key it will move to --
			// this side has to accept the new one before that side can start sending it. The
			// null entry is what the follow-up deletes.
			$decrypted_data = WooPay_Utilities::decrypt_signed_data(
				$_POST['encrypted_data'],
				[ WooPay_Utilities::CONNECT_KEY_PURPOSE, null ]
			);

			if ( ! empty( $decrypted_data['user_email'] ) ) {
				return sanitize_email( wp_unslash( $decrypted_data['user_email'] ) );
			}
		}

		// Get the email from the customer object if it's available.
		if ( ! empty( WC()->customer ) ) {
			$billing_email = WC()->customer->get_billing_email();

			if ( ! empty( $billing_email ) ) {
				return $billing_email;
			}

			$customer_email = WC()->customer->get_email();

			if ( ! empty( $customer_email ) ) {
				return $customer_email;
			}
		}

		// As a last resort, we try to get the email from the customer logged in the store.
		if ( $user->exists() ) {
			return $user->user_email;
		}

		return '';
	}

	/**
	 * Returns the initial session request data.
	 *
	 * For a pay-for-order request, returns an error when the caller is not authorized
	 * to pay the given order.
	 *
	 * @param int|null             $order_id Pay-for-order order ID.
	 * @param string|null          $key Pay-for-order key.
	 * @param string|null          $billing_email Pay-for-order billing email.
	 * @param WP_REST_Request|null $woopay_request The WooPay request object.
	 * @param array|null           $appearance Merchant appearance, or null to use server-stored fallback.
	 * @param array                $font_rules Font CDN stylesheet URLs.
	 * @return array|\WP_Error The initial session request data without email and user_session,
	 *                         or a 403 error when the caller may not pay the given order.
	 */
	public static function get_init_session_request( $order_id = null, $key = null, $billing_email = null, $woopay_request = null, $appearance = null, $font_rules = [] ) {
		// Fall back to server-stored appearance when no appearance was provided,
		// but only if global theme support is enabled.
		if ( null === $appearance && WC_Payments::get_gateway()->is_woopay_global_theme_support_enabled() ) {
			$appearance = \WC_Payments_Styles_Cache::get_woopay_appearance();
			$font_rules = \WC_Payments_Styles_Cache::get_woopay_font_rules();
		}

		// Fall back to server-extracted font rules when none were provided by the client.
		if ( empty( $font_rules ) && WC_Payments::get_gateway()->is_woopay_global_theme_support_enabled() ) {
			$font_rules = \WC_Payments_Styles_Cache::get_woopay_font_rules();
		}

		$user             = wp_get_current_user();
		$is_pay_for_order = null !== $order_id;
		$order            = null;

		if ( $is_pay_for_order ) {
			// Only a caller holding the order's payment link may open a session for it.
			$order = \WC_Payments_Utils::get_authorized_pay_for_order( $order_id, $key );

			if ( null === $order ) {
				return new \WP_Error(
					'woopay_pay_for_order_not_authorized',
					__( 'You aren’t authorized to do that.', 'woocommerce-payments' ),
					[ 'status' => 403 ]
				);
			}
		}

		$customer_id = WC_Payments::get_customer_service()->get_customer_id_by_user_id( $user->ID );
		if ( null === $customer_id ) {
			// create customer.
			$customer_data = WC_Payments_Customer_Service::map_customer_data( null, new WC_Customer( $user->ID ) );
			$customer_id   = WC_Payments::get_customer_service()->create_customer_for_user( $user, $customer_data );
		}

		if ( WC_Payments_Features::is_customer_multi_currency_enabled() && 0 !== $user->ID ) {
			// Multicurrency selection is stored on user meta when logged in and WC session when logged out.
			// This code just makes sure that currency selection is available on WC session for WooPay.
			$currency      = get_user_meta( $user->ID, MultiCurrency::CURRENCY_META_KEY, true );
			$currency_code = strtoupper( $currency );

			if ( ! empty( $currency_code ) && WC()->session ) {
				WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $currency_code );
			}
		}

		$account_id = WC_Payments::get_account_service()->get_stripe_account_id();

		$site_logo_id      = get_theme_mod( 'custom_logo' );
		$site_logo_url     = $site_logo_id ? ( wp_get_attachment_image_src( $site_logo_id, 'full' )[0] ?? '' ) : '';
		$woopay_store_logo = WC_Payments::get_gateway()->get_option( 'platform_checkout_store_logo' );

		$store_logo = $site_logo_url;
		if ( ! empty( $woopay_store_logo ) ) {
			$store_logo = get_rest_url( null, 'wc/v3/payments/file/' . $woopay_store_logo );
		}

		include_once WCPAY_ABSPATH . 'includes/compat/blocks/class-blocks-data-extractor.php';
		$blocks_data_extractor = new Blocks_Data_Extractor();

		$cart_data = self::get_cart_data( $is_pay_for_order, $order_id, $key, $billing_email, $woopay_request );

		// WooPay rejects a session without the order, and would leave the shopper with no explanation.
		if ( $is_pay_for_order && null === $cart_data ) {
			Logger::log( sprintf( 'WooPay session refused: the Store API did not return order %d (billing email sent: %s).', $order_id, '' === (string) $billing_email ? 'no' : 'yes' ) );

			return new \WP_Error(
				'woopay_pay_for_order_unavailable',
				__( 'WooPay couldn’t load this order. Please reload the page and try again.', 'woocommerce-payments' ),
				[ 'status' => 403 ]
			);
		}

		$checkout_data = self::get_checkout_data( $woopay_request );

		$email = self::get_user_email( $user, $woopay_request );

		if ( $woopay_request ) {
			$order_id = $checkout_data['order_id'] ?? null;
		}

		$request = [
			'wcpay_version'        => WCPAY_VERSION_NUMBER,
			'user_id'              => $user->ID,
			'customer_id'          => $customer_id,
			'session_nonce'        => self::create_woopay_nonce( $user->ID ),
			'store_api_token'      => self::init_store_api_token(),
			'email'                => $email,
			'store_data'           => [
				'store_name'                     => get_bloginfo( 'name' ),
				'store_logo'                     => $store_logo,
				'custom_message'                 => self::get_formatted_custom_terms(),
				'blog_id'                        => Jetpack_Options::get_option( 'id' ),
				'blog_url'                       => get_site_url(),
				'blog_checkout_url'              => ! $is_pay_for_order ? wc_get_checkout_url() : $order->get_checkout_payment_url(),
				'blog_shop_url'                  => get_permalink( wc_get_page_id( 'shop' ) ),
				'blog_timezone'                  => wp_timezone_string(),
				'store_api_url'                  => self::get_store_api_url(),
				'account_id'                     => $account_id,
				'test_mode'                      => WC_Payments::mode()->is_test(),
				'capture_method'                 => empty( WC_Payments::get_gateway()->get_option( 'manual_capture' ) ) || 'no' === WC_Payments::get_gateway()->get_option( 'manual_capture' ) ? 'automatic' : 'manual',
				'is_subscriptions_plugin_active' => WC_Payments::get_gateway()->is_subscriptions_plugin_active(),
				'woocommerce_tax_display_cart'   => get_option( 'woocommerce_tax_display_cart' ),
				'ship_to_billing_address_only'   => wc_ship_to_billing_address_only(),
				'return_url'                     => ! $is_pay_for_order ? wc_get_cart_url() : $order->get_checkout_payment_url(),
				'blocks_data'                    => $blocks_data_extractor->get_data(),
				'checkout_schema_namespaces'     => $blocks_data_extractor->get_checkout_schema_namespaces(),
				'optional_fields_status'         => self::get_option_fields_status(),
				'checkout_phone_field'           => self::get_checkout_phone_field(),
			],
			'user_session'         => null,
			'preloaded_requests'   => ! $is_pay_for_order ? [
				'cart'     => $cart_data,
				'checkout' => $checkout_data,
			] : [
				'cart'     => $cart_data,
				'checkout' => [
					'order_id' => $order_id, // This is a workaround for the checkout order error. https://github.com/woocommerce/woocommerce-blocks/blob/04f36065b34977f02079e6c2c8cb955200a783ff/assets/js/blocks/checkout/block.tsx#L81-L83.
				],
			],
			'tracks_user_identity' => WC_Payments::woopay_tracker()->tracks_get_identity(),
			'appearance'           => $appearance,
			'font_rules'           => $font_rules,
		];

		$woopay_adapted_extensions = new WooPay_Adapted_Extensions();
		$request['extension_data'] = $woopay_adapted_extensions->get_extension_data();

		if ( ! empty( $email ) ) {
			// Save email in session to skip TYP verify email and check if
			// WooPay verified email matches.
			WC()->customer->set_billing_email( $email );
			WC()->customer->save();

			/*
			 * Which email the extensions describe is a narrower question than which email
			 * this shopper appears to be. `$email` answers the second, and has to: it is how
			 * WooPay recognises a returning shopper and decides to ask for an OTP, and it
			 * legitimately comes from the store's own view of the cart.
			 *
			 * Adapted extension data is Points & Rewards and Gift Card balances for whoever
			 * owns the address, and the REST route hands its array straight back to the
			 * caller. So on that route the address selecting it has to be one WooPay named,
			 * not one the caller did — otherwise naming someone's address is enough to read
			 * their balance. WooPay names it in the attestation envelope or, for a store the
			 * platform keeps on the signed path, in a request it signed, which carries no
			 * envelope. The other two callers encrypt the payload or POST it to WooPay
			 * server-side, never return it to the shopper, and keep the address they were
			 * given.
			 */
			$extensions_email = null === $woopay_request || self::is_authenticated_by_blog_token_signature()
				? $email
				: ( self::get_woopay_attested_account_email( $woopay_request ) ?? '' );

			if ( empty( $extensions_email ) ) {
				return $request;
			}

			$woopay_adapted_extensions->init();
			$request['adapted_extensions'] = $woopay_adapted_extensions->get_adapted_extensions_data( $extensions_email );

			// $woopay_request is set only on the REST route, which hands this array straight
			// back to the caller in plaintext. The other two callers either encrypt the
			// payload or POST it to WooPay server-side, so the nonce is never disclosed to
			// whoever triggered them and no attestation is needed.
			// Belt and braces since `$extensions_email` is already one WooPay named on that
			// route: this cannot currently be reached with an address WooPay did not name. It
			// stays because it states the property directly — no nonce is minted for an account
			// WooPay did not vouch for — whatever a later change makes that variable mean.
			$nonce_would_be_disclosed = null !== $woopay_request;

			if (
				! is_user_logged_in() &&
				count( $request['adapted_extensions'] ) > 0 &&
				( ! $nonce_would_be_disclosed || self::is_email_attested_by_woopay( $extensions_email, $woopay_request ) )
			) {
				$store_user_email_registered = get_user_by( 'email', $extensions_email );

				if ( $store_user_email_registered ) {
					$request['email_verified_session_nonce'] = self::create_verified_email_nonce( $store_user_email_registered->ID );
				}
			}
		}

		return $request;
	}

	/**
	 * Recursively map an array.
	 *
	 * @param callable $callback The sanitize_text_field function.
	 * @param array    $data     The nested array.
	 *
	 * @return array A new appearance array.
	 */
	private static function array_map_recursive( $callback, $data ) {
		$func = function ( $item ) use ( &$func, &$callback ) {
			return is_array( $item ) ? array_map( $func, $item ) : call_user_func( $callback, $item );
		};

		return array_map( $func, $data );
	}

	/**
	 * Sanitize a string.
	 *
	 * @param string $item A string.
	 *
	 * @return string The sanitized string.
	 */
	private static function sanitize_string( $item ) {
		return sanitize_text_field( wp_unslash( $item ) );
	}

	/**
	 * Sanitize font rules from the client.
	 *
	 * Font rules are an array of external font CDN stylesheet references sent alongside
	 * the WooPay appearance. Each rule is an associative array with a single key:
	 *
	 *   [ 'cssSrc' => 'https://fonts.googleapis.com/css2?family=...' ]
	 *
	 * Validation:
	 * - Each entry must have a string `cssSrc` key.
	 * - The URL must use HTTPS (enforced via esc_url_raw).
	 * - The host must be in WC_Payments_Styles_Cache::ALLOWED_FONT_DOMAINS.
	 * - Capped at 10 entries to prevent payload abuse.
	 *
	 * @param array $raw_rules Raw font rules array from the client.
	 * @return array Sanitized font rules, each as [ 'cssSrc' => string ].
	 */
	private static function sanitize_font_rules( $raw_rules ): array {
		if ( ! is_array( $raw_rules ) ) {
			return [];
		}

		$sanitized = [];
		foreach ( array_slice( $raw_rules, 0, 10 ) as $rule ) {
			if ( ! isset( $rule['cssSrc'] ) || ! is_string( $rule['cssSrc'] ) ) {
				continue;
			}
			$url  = esc_url_raw( $rule['cssSrc'], [ 'https' ] );
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( $host && in_array( $host, \WC_Payments_Styles_Cache::ALLOWED_FONT_DOMAINS, true ) ) {
				$sanitized[] = [ 'cssSrc' => $url ];
			}
		}
		return $sanitized;
	}

	/**
	 * Whether a WooPay session AJAX request comes from outside the store's own pages.
	 *
	 * The checkout scripts only POST to these actions, so anything else is refused. A POST passes
	 * if the browser marks it same-origin, has no `Origin` (browsers always send one on POST), or
	 * its `Origin` matches the store's scheme, host and port.
	 *
	 * @return bool True when the request must be refused.
	 */
	private static function is_disallowed_session_request(): bool {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';

		if ( 'POST' !== $method ) {
			return true;
		}

		$fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';

		if ( 'same-origin' === $fetch_site ) {
			return false;
		}

		$origin_header = isset( $_SERVER['HTTP_ORIGIN'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';

		if ( '' === $origin_header ) {
			return false;
		}

		$origin = self::normalize_origin( $origin_header );

		if ( '' === $origin ) {
			return true;
		}

		/**
		 * Filters the origins allowed to call the WooPay session AJAX actions.
		 *
		 * For checkouts also served from another domain, like a translation proxy that drops
		 * `Sec-Fetch-Site`. List full origins: scheme, host and any non-default port.
		 *
		 * @since 11.3.0
		 *
		 * @param string[] $allowed_origins The origins of `home_url()` and `admin_url()`.
		 */
		$allowed_origins = apply_filters( 'wcpay_woopay_session_allowed_origins', [ home_url(), admin_url() ] );

		foreach ( (array) $allowed_origins as $allowed_origin ) {
			if ( self::normalize_origin( $allowed_origin ) === $origin ) {
				return false;
			}
		}

		Logger::log( 'WooPay session request rejected: origin ' . $origin . ' is not allowed. See the wcpay_woopay_session_allowed_origins filter.' );

		return true;
	}

	/**
	 * Reduces a URL to a lowercase `scheme://host:port`, filling in the default port.
	 *
	 * @param mixed $url The URL or origin. Mixed, since filter callbacks can return anything.
	 *
	 * @return string The origin, or '' when there is no http(s) origin.
	 */
	private static function normalize_origin( $url ): string {
		if ( ! is_string( $url ) ) {
			return '';
		}

		$default_ports = [
			'http'  => 80,
			'https' => 443,
		];

		$parts  = wp_parse_url( $url );
		$scheme = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';

		if ( ! isset( $default_ports[ $scheme ] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$port = isset( $parts['port'] ) ? (int) $parts['port'] : $default_ports[ $scheme ];

		return $scheme . '://' . strtolower( $parts['host'] ) . ':' . $port;
	}

	/**
	 * Sends a 403 when is_disallowed_session_request() refuses the request.
	 *
	 * @return void
	 */
	private static function reject_disallowed_session_request() {
		if ( self::is_disallowed_session_request() ) {
			wp_send_json_error(
				__( 'You aren’t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}
	}

	/**
	 * Sends a refused session request as a JSON error.
	 *
	 * Like wp_send_json_error(), plus the error code, so the button can tell which messages are
	 * written for the shopper.
	 *
	 * @param \WP_Error $error The reason the session can't be created.
	 */
	private static function send_session_error( \WP_Error $error ): void {
		wp_send_json(
			[
				'success' => false,
				'data'    => $error->get_error_message(),
				'code'    => $error->get_error_code(),
			],
			403
		);
	}

	/**
	 * Used to initialize woopay session.
	 *
	 * @return void
	 */
	public static function ajax_init_woopay() {
		self::reject_disallowed_session_request();

		$is_nonce_valid = check_ajax_referer( 'wcpay_init_woopay_nonce', false, false );

		if ( ! $is_nonce_valid ) {
			wp_send_json_error(
				__( 'You aren’t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}

		$order_id      = ! empty( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : null;
		$key           = ! empty( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : null;
		$billing_email = ! empty( $_POST['billing_email'] ) ? sanitize_text_field( wp_unslash( $_POST['billing_email'] ) ) : null;
		$appearance    = ! empty( $_POST['appearance'] ) ? self::array_map_recursive( array( __CLASS__, 'sanitize_string' ), $_POST['appearance'] ) : null; // phpcs:disable WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, Generic.Arrays.DisallowLongArraySyntax.Found
		$font_rules    = ! empty( $_POST['font_rules'] ) ? self::sanitize_font_rules( wp_unslash( $_POST['font_rules'] ) ) : []; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitize_font_rules.

		$body = self::get_init_session_request( $order_id, $key, $billing_email, null, $appearance, $font_rules );

		if ( is_wp_error( $body ) ) {
			self::send_session_error( $body );
		}

		$body['user_session'] = isset( $_REQUEST['user_session'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['user_session'] ) ) : null;

		$args = [
			'url'     => WooPay_Utilities::get_woopay_rest_url( 'init' ),
			'method'  => 'POST',
			'timeout' => 30,
			'body'    => wp_json_encode( $body ),
			'headers' => [
				'Content-Type' => 'application/json',
			],
		];

		$response = \Automattic\Jetpack\Connection\Client::remote_request( $args, wp_json_encode( $body ) );

		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			Logger::error( 'HTTP_REQUEST_ERROR ' . var_export( $response, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			// Respond with same message platform would respond with on failure.
			$response_body_json = wp_json_encode( [ 'result' => 'failure' ] );
		} else {
			$response_body_json = wp_remote_retrieve_body( $response );
		}

		$response_body = json_decode( $response_body_json );
		$result        = $response_body->result ?? null;

		Logger::log( 'WooPay init result: ' . ( is_string( $result ) ? $result : 'unexpected response' ) );
		wp_send_json( $response_body );
	}

	/**
	 * Used to initialize woopay session on frontend
	 *
	 * @return void
	 */
	public static function ajax_get_woopay_session() {
		self::reject_disallowed_session_request();

		$is_nonce_valid = check_ajax_referer( 'woopay_session_nonce', false, false );

		if ( ! $is_nonce_valid ) {
			wp_send_json_error(
				__( 'You aren’t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}

		$blog_id = Jetpack_Options::get_option( 'id' );
		if ( empty( $blog_id ) ) {
			wp_send_json_error(
				__( 'Could not determine the blog ID.', 'woocommerce-payments' ),
				503
			);
		}

		$session = self::get_frontend_init_session_request();

		if ( is_wp_error( $session ) ) {
			self::send_session_error( $session );
		}

		wp_send_json( $session );
	}

	/**
	 * Save the blocks checkout phone number in session.
	 *
	 * @return void
	 */
	public static function ajax_set_woopay_phone_number() {
		self::reject_disallowed_session_request();

		$is_nonce_valid = check_ajax_referer( self::SAVE_USER_NONCE_ACTION, false, false );

		if ( ! $is_nonce_valid ) {
			wp_send_json_error(
				__( 'You aren’t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}

		// A shopper on the checkout page already has a session; only record the choice in an
		// existing one, never start a session here.
		if ( ! isset( WC()->session ) || ! WC()->session->has_session() ) {
			wp_send_json_error(
				__( 'Could not find the shopper session.', 'woocommerce-payments' ),
				403
			);
		}

		if ( ! empty( $_POST['empty'] ) && filter_var( wp_unslash( $_POST['empty'] ), FILTER_VALIDATE_BOOLEAN ) ) {
			WC()->session->__unset( self::WOOPAY_SESSION_KEY );

			wp_send_json_success();

			return;
		}

		$data = [
			'session_customer_id'     => (string) WC()->session->get_customer_id(),
			'save_user_in_woopay'     => filter_var( wp_unslash( $_POST['save_user_in_woopay'] ), FILTER_VALIDATE_BOOLEAN ),
			'woopay_source_url'       =>
			wc_clean( wp_unslash( $_POST['woopay_source_url'] ) ),
			'woopay_is_blocks'        => filter_var( wp_unslash( $_POST['woopay_is_blocks'] ), FILTER_VALIDATE_BOOLEAN ),
			'woopay_viewport'         => wc_clean( wp_unslash( $_POST['woopay_viewport'] ) ),
			'woopay_user_phone_field' => [
				'full' => wc_clean( wp_unslash( $_POST['woopay_user_phone_field']['full'] ) ),
			],
		];

		WC()->session->set( self::WOOPAY_SESSION_KEY, $data );

		wp_send_json_success();
	}

	/**
	 * Keeps the blocks checkout "save my information" choice with the shopper who made it as a guest,
	 * when WooCommerce moves their session to their account, e.g. when creating it during checkout.
	 *
	 * @param string $guest_session_id The former session ID.
	 * @param string $user_session_id  The ID of the session the guest session was moved to.
	 *
	 * @return void
	 */
	public static function keep_woopay_user_data_on_login( $guest_session_id, $user_session_id ) {
		$data = WC()->session->get( self::WOOPAY_SESSION_KEY );

		if ( isset( $data['session_customer_id'] ) && (string) $guest_session_id === $data['session_customer_id'] ) {
			$data['session_customer_id'] = (string) $user_session_id;

			WC()->session->set( self::WOOPAY_SESSION_KEY, $data );
		}
	}

	/**
	 * Used to initialize woopay session on frontend
	 *
	 * @return void
	 */
	public static function ajax_get_woopay_minimum_session_data() {
		$is_nonce_valid = check_ajax_referer( 'woopay_session_nonce', false, false );

		if ( ! $is_nonce_valid ) {
			wp_send_json_error(
				__( 'You aren’t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}

		$blog_id = Jetpack_Options::get_option( 'id' );
		if ( empty( $blog_id ) ) {
			wp_send_json_error(
				__( 'Could not determine the blog ID.', 'woocommerce-payments' ),
				503
			);
		}

		wp_send_json( self::get_woopay_minimum_session_data() );
	}

	/**
	 * Return WooPay minimum session data.
	 *
	 * @return array Array of minimum session data used by WooPay or false on failures.
	 */
	public static function get_woopay_minimum_session_data() {
		if ( ! extension_loaded( 'openssl' ) || ! function_exists( 'openssl_encrypt' ) ) {
			return [];
		}

		$blog_id = Jetpack_Options::get_option( 'id' );
		if ( empty( $blog_id ) ) {
			return [];
		}

		$data = [
			'wcpay_version'     => WCPAY_VERSION_NUMBER,
			'blog_id'           => $blog_id,
			'blog_rest_url'     => get_rest_url(),
			'blog_checkout_url' => wc_get_checkout_url(),
			'session_nonce'     => self::create_woopay_nonce( get_current_user_id() ),
			'store_api_token'   => self::init_store_api_token(),
		];

		return WooPay_Utilities::encrypt_and_sign_data( $data, WooPay_Utilities::SESSION_KEY_PURPOSE );
	}

	/**
	 * Returns true if the request that's currently being processed is from WooPay, false
	 * otherwise.
	 *
	 * @return bool True if request is from WooPay.
	 */
	public static function is_request_from_woopay(): bool {
		return isset( $_SERVER['HTTP_USER_AGENT'] ) && 'WooPay' === $_SERVER['HTTP_USER_AGENT'];
	}

	/**
	 * Returns the REST route WordPress parsed for the current request, or null if there is none.
	 *
	 * WordPress sets this query var in `parse_request` to the route it is about to serve, with
	 * pretty and plain permalinks alike. WooCommerce's Store API authentication reads it too.
	 *
	 * @return string|null The route without its trailing slash, as WordPress serves it, or null.
	 */
	private static function get_parsed_rest_route(): ?string {
		$wp = $GLOBALS['wp'] ?? null;

		if (
			! $wp instanceof \WP
			|| ! isset( $wp->query_vars['rest_route'] )
			|| ! is_string( $wp->query_vars['rest_route'] )
		) {
			return null;
		}

		$rest_route = untrailingslashit( $wp->query_vars['rest_route'] );

		return '' === $rest_route ? null : $rest_route;
	}

	/**
	 * Whether the current request is authenticated by this store's blog token signature.
	 *
	 * Two things have to hold, and the platform's answer is asked first. It names which
	 * credential WooPay presents to this store — the signature every release used to
	 * require, or the attestation envelope that replaced it — and a store it has moved off
	 * the signed path does not accept a signature at all, however well formed. Deciding
	 * instead on whether a signature happens to be present would leave the old credential
	 * live on every store for as long as anything can produce one.
	 *
	 * @return bool True if this store is on the signed path and the signature is valid.
	 */
	public static function is_authenticated_by_blog_token_signature(): bool {
		if ( ! WC_Payments_Features::is_woopay_force_signed_requests_enabled() ) {
			return false;
		}

		/**
		 * Filters whether the current request is signed with the store's blog token.
		 *
		 * Exists so PHPUnit can stand in for a signed request, which is not otherwise
		 * reproducible in a test: `Rest_Authentication` reads a real Jetpack connection.
		 * Not an extension point — a plugin answering true here would hand whatever called
		 * it the credential WooPay uses.
		 *
		 * @internal
		 *
		 * @since 5.9.0
		 *
		 * @param bool $is_signed Whether the request signature was verified against the blog token.
		 */
		return (bool) apply_filters( 'wcpay_woopay_is_signed_with_blog_token', Rest_Authentication::is_signed_with_blog_token() );
	}

	/**
	 * Whether the current request carries a valid Cart-Token.
	 *
	 * A Cart-Token proves the caller holds that cart, which any shopper legitimately does
	 * for their own. It is therefore enough for proxied Store API traffic and not enough
	 * for anything that grants authority over an account — those paths ask for a
	 * store-minted nonce or an attestation on top of it.
	 *
	 * @return bool
	 */
	public static function is_valid_request_with_cart_token(): bool {
		return null !== self::get_payload_from_cart_token();
	}

	/**
	 * Returns the payload WooPay attested to on this request, or null if it did not.
	 *
	 * WooPay proves it composed this payload by encrypting it under the store blog token
	 * (`WooPay_Utilities::decrypt_signed_data()`) rather than by signing the HTTP request
	 * with it. The distinction matters: a signature authenticates the sender of whatever
	 * request it is attached to, while an encrypted envelope is bound to its own contents
	 * and confers nothing beyond them.
	 *
	 * A fresh timestamp is required, since the envelope carries no nonce of its own and
	 * would otherwise stay valid indefinitely. It is also spent on first use and refused
	 * thereafter. See `claim_attestation()`.
	 *
	 * Read from the request body only. Keeping it out of access logs, browser history and
	 * Referer headers is a property of the request WooPay sends, and reading the query
	 * string as well would hand that property back: it is the store's own access log that
	 * would then record valid envelopes.
	 *
	 * Carried under its own parameter, deliberately not the `encrypted_data` key
	 * `get_user_email()` reads: that is an older exchange with a different shape and
	 * different rules, and sharing a name would invite one to be mistaken for the other.
	 *
	 * @param WP_REST_Request|null $request The request that may carry the envelope.
	 *
	 * @return array|null The attested payload, or null when absent, malformed, stale, or spent.
	 */
	public static function get_woopay_attestation( ?WP_REST_Request $request = null ): ?array {
		if ( null === $request ) {
			return null;
		}

		// Body params only, never the query string.
		$envelope = null;

		foreach ( [ $request->get_json_params(), $request->get_body_params() ] as $params ) {
			if ( is_array( $params ) && array_key_exists( self::ATTESTATION_PARAM, $params ) ) {
				$envelope = $params[ self::ATTESTATION_PARAM ];

				break;
			}
		}

		if ( ! is_array( $envelope ) ) {
			// Carrying no envelope is ordinary — proxied Store API traffic never does — so
			// only say something when one was presented and could not be used.
			if ( null !== $envelope ) {
				Logger::log( 'WooPay attestation rejected: ' . self::ATTESTATION_PARAM . ' is not an envelope.' );
			}

			return null;
		}

		$parts = [];

		// decrypt_signed_data() refuses a malformed envelope too, but silently; checking here
		// says which field was unusable.
		foreach ( [ 'data', 'iv', 'hash' ] as $key ) {
			if ( ! isset( $envelope[ $key ] ) || ! is_string( $envelope[ $key ] ) ) {
				Logger::log( 'WooPay attestation rejected: envelope has no usable "' . $key . '" field.' );

				return null;
			}

			$parts[ $key ] = sanitize_text_field( wp_unslash( $envelope[ $key ] ) );
		}

		// The HMAC covers the IV and the ciphertext, and WooPay seals each envelope under a
		// fresh IV, so it identifies this one envelope and nothing else.
		// Fingerprint the bytes, not the base64 text: one envelope has several spellings that
		// all verify -- padding dropped, whitespace inserted -- so keying single use on the
		// text would let a spent envelope be respelled into a fresh claim.
		$decoded_hash = base64_decode( $parts['hash'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		if ( false === $decoded_hash ) {
			Logger::log( 'WooPay attestation rejected: envelope "hash" field is not base64.' );

			return null;
		}

		$fingerprint = hash( 'sha256', $decoded_hash );

		if ( array_key_exists( $fingerprint, self::$resolved_attestations ) ) {
			return self::$resolved_attestations[ $fingerprint ];
		}

		$decrypted = WooPay_Utilities::decrypt_signed_data( $parts, [ WooPay_Utilities::ATTESTATION_KEY_PURPOSE ] );

		if ( ! is_array( $decrypted ) || ! isset( $decrypted['timestamp'] ) ) {
			// Distinguished from the other rejections because a bad rollout looks like this
			// from here, and is otherwise indistinguishable from a forgery. What to check
			// when it happens belongs with the sender, not in a public log line.
			Logger::log( 'WooPay attestation rejected: envelope did not open, or carries no timestamp.' );

			return null;
		}

		if ( ! is_numeric( $decrypted['timestamp'] ) || abs( time() - (int) $decrypted['timestamp'] ) > self::ATTESTATION_MAX_AGE ) {
			Logger::log( 'WooPay attestation rejected: envelope timestamp is missing or stale.' );

			return null;
		}

		if ( ! self::claim_attestation( $fingerprint ) ) {
			Logger::log( 'WooPay attestation rejected: envelope has already been used, or its claim could not be recorded.' );

			self::$resolved_attestations[ $fingerprint ] = null;

			return null;
		}

		self::$resolved_attestations[ $fingerprint ] = $decrypted;

		return $decrypted;
	}

	/**
	 * Returns the WooPay account email this request was sealed for, or null if it named none.
	 *
	 * Not to be confused with the `X-WooPay-Verified-Email-Address` header, which carries
	 * the shopper's own claim to an address and is gated separately where it is read. This
	 * is WooPay stating who the shopper is, and it is the account's own email rather than
	 * anything the shopper typed at checkout.
	 *
	 * An attestation need not name one — a guest shopper has no account — so this being null
	 * does not mean the request is unattested. Use `get_woopay_attestation()` for that.
	 *
	 * Prefer this over `get_user_email()` wherever the email decides what the request may
	 * do, such as which user a nonce is minted for: this one is bound to a fresh envelope
	 * WooPay sealed, and the sources that one accepts are not all equivalent.
	 *
	 * @param WP_REST_Request|null $request The request that may carry the envelope.
	 *
	 * @return string|null The attested account email, or null when the attestation names none.
	 */
	public static function get_woopay_attested_account_email( ?WP_REST_Request $request = null ): ?string {
		$attestation = self::get_woopay_attestation( $request );

		if ( null === $attestation || empty( $attestation['user_email'] ) ) {
			return null;
		}

		$email = sanitize_email( $attestation['user_email'] );

		return is_email( $email ) ? $email : null;
	}

	/**
	 * Whether WooPay vouched for this email.
	 *
	 * Gates anything that grants authority over the account behind an email — chiefly
	 * minting `email_verified_session_nonce`, which authorizes promoting a guest session
	 * to that user. The email must therefore come from an authenticated source: do not
	 * relax this to `get_user_email()`, which also accepts plain request parameters.
	 *
	 * Two things vouch for one: the attestation envelope, and a blog token signature — what
	 * a store is sent while WooPay is told to keep signing for it.
	 *
	 * @param string               $email   The email to check.
	 * @param WP_REST_Request|null $request The request that may carry the envelope.
	 *
	 * @return bool True if WooPay attested to this email.
	 */
	public static function is_email_attested_by_woopay( string $email, ?WP_REST_Request $request = null ): bool {
		if ( self::is_authenticated_by_blog_token_signature() ) {
			return true;
		}

		$attested_email = self::get_woopay_attested_account_email( $request );

		return null !== $attested_email && 0 === strcasecmp( $attested_email, $email );
	}

	/**
	 * Records the address the shopper actually checked out from on their order.
	 *
	 * WooPay places the order by calling this store's Store API from WordPress.com, so
	 * WC_Geolocation::get_ip_address() answers with one of WooPay's servers and the order
	 * records that. Merchants read the field for fraud rules, IP allow and deny lists and
	 * audit, where a datacenter address is worse than an empty one: it reads as a real
	 * shopper who happens to be in Texas.
	 *
	 * The address comes out of the sealed envelope rather than a header of its own. A header
	 * would need a gate to decide whether to believe it, and the only gate available said
	 * "this request carries a Cart-Token", which any visitor can arrange — so any visitor
	 * could have stamped an address of their choosing on their own order and walked past
	 * whatever IP rules the merchant relies on. Reading it from inside the envelope removes
	 * the question: the value cannot be there unless WooPay put it there.
	 *
	 * Absent on WooPay releases that do not seal one yet, and on every request that is not
	 * the checkout POST. The order then keeps whatever the request itself resolved to, which
	 * is what it had before.
	 *
	 * @param \WC_Order $order Order being updated from the checkout request.
	 */
	public static function set_woopay_order_customer_ip( \WC_Order $order ) {
		if ( ! self::is_woopay_enabled() ) {
			return;
		}

		$vouch = self::get_woopay_vouch();

		if ( null === $vouch || empty( $vouch['customer_ip'] ) ) {
			return;
		}

		// Sealed by WooPay, so this says the address did not arrive from anywhere else. It
		// still has to be an address before it goes on an order.
		$customer_ip_address = rest_is_ip_address( sanitize_text_field( $vouch['customer_ip'] ) );

		if ( false === $customer_ip_address ) {
			Logger::log( 'WooPay vouch carried a customer IP that does not parse; the order keeps the address the request arrived from.' );

			return;
		}

		$order->set_customer_ip_address( $customer_ip_address );
	}

	/**
	 * The payload WooPay sealed onto this proxied request, or null if it sealed none.
	 *
	 * A Cart-Token only says the request belongs to the cart it names, and any visitor
	 * holds one for their own cart. Controls that need "WooPay composed this request" get
	 * it from here instead: an envelope only WooPay can seal, on the one request those
	 * controls run on.
	 *
	 * Deliberately not spent on arrival, unlike the session route's envelope. WooPay
	 * re-sends an identical request when the first attempt fails, and a checkout has
	 * already been charged by then, so a single-use claim would refuse the retry of a
	 * payment that must not be dropped. Freshness carries it instead, bounded by
	 * `ATTESTATION_MAX_AGE`.
	 *
	 * Not memoized either, for the same reason: opening it has no side effect, so callers
	 * asking twice get the same answer rather than a replay of the first one.
	 *
	 * Rides a header rather than the body, because the Store API reads a JSON body and PHP
	 * only fills `$_POST` for form bodies. Headers are not in access logs, browser history
	 * or Referer, which is what kept the session envelope out of the query string.
	 *
	 * @return array|null The sealed payload, or null when absent, malformed or stale.
	 */
	public static function get_woopay_vouch(): ?array {
		if ( ! isset( $_SERVER[ self::VOUCH_HEADER ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$raw = trim( wp_unslash( $_SERVER[ self::VOUCH_HEADER ] ) );

		if ( ! preg_match( '#^[A-Za-z0-9+/=]+$#', $raw ) ) {
			Logger::log( 'WooPay vouch rejected: header is not base64.' );

			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$envelope = json_decode( (string) base64_decode( $raw ), true );

		if ( ! is_array( $envelope ) ) {
			Logger::log( 'WooPay vouch rejected: header does not decode to an envelope.' );

			return null;
		}

		$parts = [];

		foreach ( [ 'data', 'iv', 'hash' ] as $key ) {
			if ( ! isset( $envelope[ $key ] ) || ! is_string( $envelope[ $key ] ) ) {
				Logger::log( 'WooPay vouch rejected: envelope has no usable "' . $key . '" field.' );

				return null;
			}

			$parts[ $key ] = $envelope[ $key ];
		}

		// Its own derived key, so the session route's envelope cannot be presented here and
		// this cannot be presented there. The two are governed by different rules, and a
		// shared key would let either stand in for the other.
		$payload = WooPay_Utilities::decrypt_signed_data( $parts, [ WooPay_Utilities::VOUCH_KEY_PURPOSE ] );

		if ( ! is_array( $payload ) || ! isset( $payload['timestamp'] ) ) {
			Logger::log( 'WooPay vouch rejected: envelope did not open, or carries no timestamp.' );

			return null;
		}

		if ( ! is_numeric( $payload['timestamp'] ) || abs( time() - (int) $payload['timestamp'] ) > self::ATTESTATION_MAX_AGE ) {
			Logger::log( 'WooPay vouch rejected: envelope timestamp is missing or stale.' );

			return null;
		}

		// Freshness says the envelope is recent. It does not say the caller presenting it is
		// the one WooPay sealed it for, and without that anyone holding a copy has what it
		// grants: card-testing protection skipped, and the address it names written onto the
		// order. WooPay binds each envelope to the Cart-Token it travels with, so a captured
		// one is worth nothing to a caller carrying a different cart.
		// Compared as a hash because that is what is sealed -- the merchant already holds the
		// token itself, so there is no reason for a second copy of it to exist in the payload.
		$cart_token = isset( $_SERVER['HTTP_CART_TOKEN'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CART_TOKEN'] ) )
			: '';

		if ( '' === $cart_token ) {
			Logger::log( 'WooPay vouch rejected: request carries no cart to bind the envelope to.' );

			return null;
		}

		if ( ! isset( $payload['cart_token'] ) || ! is_string( $payload['cart_token'] ) || '' === $payload['cart_token'] ) {
			Logger::log( 'WooPay vouch rejected: envelope names no cart.' );

			return null;
		}

		if ( ! hash_equals( $payload['cart_token'], hash( 'sha256', $cart_token ) ) ) {
			Logger::log( 'WooPay vouch rejected: envelope was sealed for a different cart.' );

			return null;
		}

		return $payload;
	}

	/**
	 * Whether WooPay proved it composed this request.
	 *
	 * What the fraud-prevention bypass keys on. Naming the credential rather than reading a
	 * filter, so the check cannot quietly come to mean something weaker than it did when it
	 * was written.
	 *
	 * @return bool True if the request carries a fresh envelope WooPay sealed.
	 */
	public static function is_request_vouched_by_woopay(): bool {
		return null !== self::get_woopay_vouch();
	}

	/**
	 * Says why the current request could not be authenticated.
	 *
	 * Rejecting is not negotiable, so the useful thing is to name the cause rather than fail
	 * both the same way. Each maps to a distinct code, in the log and in the response body,
	 * so a store owner and WooPay can tell them apart:
	 *
	 * - `woopay_invalid_cart_token`: a Cart-Token arrived but does not validate. Either it
	 *   expired mid-checkout, or the two ends disagree about `wp_salt()`.
	 * - `woopay_request_not_authenticated`: nothing was presented at all.
	 *
	 * @return \WP_Error The error to end the request with.
	 */
	private static function get_unauthenticated_request_error(): \WP_Error {
		if ( isset( $_SERVER['HTTP_CART_TOKEN'] ) ) {
			return new \WP_Error(
				'woopay_invalid_cart_token',
				__( 'The Cart-Token on this WooPay request is invalid or expired.', 'woocommerce-payments' ),
				[ 'status' => 401 ]
			);
		}

		return new \WP_Error(
			'woopay_request_not_authenticated',
			__( 'WooPay request is not signed correctly.', 'woocommerce-payments' ),
			[ 'status' => 401 ]
		);
	}

	/**
	 * Spends an attestation envelope, returning false if it was already spent.
	 *
	 * This route mints session material for the account the envelope names, so freshness
	 * alone is not enough: one use is all an envelope may ever get, and spending it on
	 * arrival is what enforces that.
	 *
	 * The write decides, and there is no read before it. Reading first lets two requests
	 * carrying the same envelope both pass — each sees nothing recorded, each then records
	 * it, and both are told they won. Asking the store to refuse a key it already holds
	 * collapses that into one operation. Both backends below do that; keep the stored
	 * value constant, since the database path counts writing a different value as a
	 * successful update and would hand the race back.
	 *
	 * Fails closed: an envelope whose claim cannot be recorded is refused rather than
	 * accepted on the assumption the guard is in place.
	 *
	 * @param string $fingerprint Fingerprint of the envelope being spent.
	 *
	 * @return bool True if this call spent the envelope, false if it was already spent or
	 *              the claim could not be recorded.
	 */
	private static function claim_attestation( string $fingerprint ): bool {
		$key = self::ATTESTATION_CLAIM_PREFIX . $fingerprint;

		// Twice the freshness window, so the claim outlives it on both sides: envelopes
		// dated slightly ahead of the store are admitted too.
		$expiration = 2 * self::ATTESTATION_MAX_AGE;

		// The group and key `set_transient()` would have used, so `get_transient()` still
		// reads the claim back. On an object cache `set_transient()` is `wp_cache_set()`,
		// which overwrites and answers true either way, so a replay would claim the
		// envelope again; `wp_cache_add()` is the one that refuses an existing key.
		if ( wp_using_ext_object_cache() ) {
			return wp_cache_add( $key, 1, 'transient', $expiration );
		}

		return (bool) set_transient( $key, 1, $expiration );
	}

	/**
	 * Get the WooPay verified email address from the header.
	 *
	 * @return string|null The WooPay verified email address if it's set.
	 */
	private static function get_woopay_verified_email_address() {
		$has_woopay_verified_email_address = isset( $_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] );

		return $has_woopay_verified_email_address ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] ) ) : null;
	}

	/**
	 * Override REMOTE_ADDR with the customer's real IP for WooPay requests.
	 *
	 * When WooPay proxies a checkout request to the merchant's Store API,
	 * $_SERVER['REMOTE_ADDR'] contains the WooPay server IP instead of the
	 * customer's real IP. WooPay forwards the customer's real IP via the
	 * X-Forwarded-For or X-Real-IP header.
	 *
	 * This method overrides REMOTE_ADDR early in the request lifecycle so
	 * WooCommerce core (and any other IP-dependent code) records the correct
	 * customer IP on the order.
	 *
	 * Security: Only executes when the request is confirmed from WooPay
	 * (User-Agent check) AND the request carries a valid blog token signature.
	 *
	 * @since 9.4.0
	 * @return void
	 */
	public static function maybe_override_customer_ip() {
		if ( ! self::is_request_from_woopay() ) {
			return;
		}

		if ( ! self::has_valid_request_signature() ) {
			return;
		}

		$customer_ip = self::get_customer_ip_from_headers();

		if ( null === $customer_ip ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated -- IP is validated above.
		$_SERVER['REMOTE_ADDR'] = $customer_ip;
	}

	/**
	 * Extract the customer's real IP address from proxy headers.
	 *
	 * Checks X-Forwarded-For and X-Real-IP headers (in that order).
	 * For X-Forwarded-For, the leftmost (first) IP is used because it
	 * represents the originating client before any intermediate proxies.
	 *
	 * Only valid IPv4 and IPv6 addresses are returned.
	 *
	 * @since 9.4.0
	 * @return string|null A validated IP address, or null if none found.
	 */
	private static function get_customer_ip_from_headers() {
		// X-Forwarded-For can contain a comma-separated list: "client, proxy1, proxy2".
		if ( ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$forwarded_ips = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
			$client_ip     = trim( $forwarded_ips[0] );

			if ( false !== filter_var( $client_ip, FILTER_VALIDATE_IP ) ) {
				return $client_ip;
			}
		}

		// Fallback to X-Real-IP (single IP, typically set by Nginx reverse proxies).
		if ( ! empty( $_SERVER['HTTP_X_REAL_IP'] ) ) {
			$real_ip = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REAL_IP'] ) );

			if ( false !== filter_var( $real_ip, FILTER_VALIDATE_IP ) ) {
				return $real_ip;
			}
		}

		return null;
	}

	/**
	 * Returns true if WooPay is enabled, false otherwise.
	 *
	 * @return bool True if WooPay is enabled, false otherwise.
	 */
	private static function is_woopay_enabled(): bool {
		// There were previously instances of this function being called too early. While those should be resolved, adding this defensive check as well.
		if ( ! class_exists( WC_Payments_Features::class ) || ! class_exists( WC_Payments::class ) || is_null( WC_Payments::get_gateway() ) ) {
			return false;
		}

		return WC_Payments_Features::is_woopay_eligible() && 'yes' === WC_Payments::get_gateway()->get_option( 'platform_checkout', 'no' );
	}

	/**
	 * Initializes the WooPay_Store_Api_Token class and returns the Cart token.
	 *
	 * @return string The Cart Token.
	 */
	private static function init_store_api_token() {
		$cart_route = WooPay_Store_Api_Token::init();

		return $cart_route->get_cart_token();
	}

	/**
	 * Retrieves the Store API URL.
	 *
	 * @return string
	 */
	private static function get_store_api_url() {
		if ( class_exists( StoreApi::class ) && class_exists( RoutesController::class ) ) {
			try {
				$cart          = StoreApi::container()->get( RoutesController::class )->get( 'cart' );
				$store_api_url = method_exists( $cart, 'get_namespace' ) ? $cart->get_namespace() : 'wc/store';
			} catch ( \Exception $e ) {
				$store_api_url = 'wc/store';
			}
		}

		return get_rest_url( null, $store_api_url ?? 'wc/store' );
	}

	/**
	 * Creates the nonce WooPay sends to act as this user on the Store API.
	 *
	 * WooPay's requests carry no cookie, so the nonce cannot be checked against the login
	 * session the way wp_verify_nonce() does. Instead it is bound to the user's password and
	 * to the login session the shopper started WooPay from: a password change, logging out,
	 * or destroying the user's sessions revokes it.
	 *
	 * On a WooPay request that a nonce authenticated as this user, it is that same nonce, so
	 * refreshing a session through WooPay's session route keeps its original lifetime.
	 *
	 * A guest gets the cookieless `wc_store_api` nonce, as before, since
	 * WooCommerce before 9.3 checks it as the Store API's own nonce on WooPay's cart writes.
	 * So does a user with no login session to bind to, who is resolved as a guest.
	 *
	 * @param int $uid The user ID, or 0 for a guest.
	 * @return string
	 */
	private static function create_woopay_nonce( int $uid ): string {
		if ( $uid > 0 && null !== self::$verified_nonce && $uid === self::$verified_nonce['user_id'] ) {
			return self::$verified_nonce['nonce'];
		}

		$user          = $uid > 0 ? get_userdata( $uid ) : false;
		$token         = $user && get_current_user_id() === $uid ? wp_get_session_token() : '';
		$login_session = '' !== $token ? \WP_Session_Tokens::get_instance( $uid )->get( $token ) : null;
		$binding       = self::get_login_session_binding( $login_session );

		if ( ! $user || null === $binding ) {
			return self::hash_nonce( wp_nonce_tick( 'wc_store_api' ), 'wc_store_api', '0|' );
		}

		return self::hash_nonce(
			wp_nonce_tick( self::SESSION_NONCE_ACTION ),
			self::SESSION_NONCE_ACTION,
			$user->ID . '|' . $user->user_pass . '|' . $binding
		);
	}

	/**
	 * Creates the nonce that lets WooPay resolve a guest it verified the email of to the
	 * account behind that email.
	 *
	 * That account has no login session in the shopper's browser to bind to, so this one is
	 * bound to the password only.
	 *
	 * @param int $uid The ID of the user who owns the verified email.
	 * @return string The nonce, or an empty string when there is no such user.
	 */
	private static function create_verified_email_nonce( int $uid ): string {
		$user = get_userdata( $uid );

		if ( ! $user ) {
			return '';
		}

		return self::hash_nonce(
			wp_nonce_tick( self::VERIFIED_EMAIL_NONCE_ACTION ),
			self::VERIFIED_EMAIL_NONCE_ACTION,
			$user->ID . '|' . $user->user_pass
		);
	}

	/**
	 * Hashes a nonce the way wp_create_nonce() does, with the user binding in place of the
	 * user ID and session token.
	 *
	 * @param int|float $tick    The nonce tick.
	 * @param string    $action  The nonce action.
	 * @param string    $binding What the nonce is bound to.
	 * @return string
	 */
	private static function hash_nonce( $tick, string $action, string $binding ): string {
		return substr( wp_hash( $tick . '|' . $action . '|' . $binding, 'nonce' ), -12, 10 );
	}

	/**
	 * Returns what identifies a login session in the nonce: when it started and when it ends.
	 *
	 * WordPress sets both when it creates a login session and never changes them, and they can
	 * be read back without the login cookie, which WooPay's requests don't carry. Two of the
	 * user's sessions started in the same second with the same expiry share them.
	 *
	 * @param mixed $login_session A login session's data, as WP_Session_Tokens returns it.
	 * @return string|null The binding, or null when the data has no start and end time.
	 */
	private static function get_login_session_binding( $login_session ): ?string {
		if ( ! is_array( $login_session ) || ! isset( $login_session['login'], $login_session['expiration'] ) ) {
			return null;
		}

		return (int) $login_session['login'] . '|' . (int) $login_session['expiration'];
	}

	/**
	 * Whether the request carries a session nonce this store minted for the given user.
	 *
	 * Mirrors wp_verify_nonce()'s two-tick tolerance, checked against each of the user's
	 * live login sessions, so a nonce whose login session has ended no longer verifies.
	 *
	 * Note the Store API's own nonce check does not do this for us: requires_nonce() in
	 * AbstractCartRoute skips verification entirely whenever a valid Cart-Token is
	 * present, which is always the case for WooPay traffic.
	 *
	 * On success it records the nonce as this request's ($verified_nonce), which hands it back
	 * in the response, skips the Store API's own nonce check, and makes create_woopay_nonce()
	 * return it for this user.
	 *
	 * @param int $uid The user ID the nonce must be bound to.
	 * @return bool True if the Nonce header is valid for that user.
	 */
	private static function has_session_nonce_for_user( int $uid ): bool {
		$nonce = self::get_request_nonce();
		$user  = $uid > 0 ? get_userdata( $uid ) : false;

		if ( '' === $nonce || ! $user ) {
			return false;
		}

		foreach ( \WP_Session_Tokens::get_instance( $uid )->get_all() as $login_session ) {
			$binding = self::get_login_session_binding( $login_session );

			if ( null !== $binding && self::matches_nonce( $nonce, self::SESSION_NONCE_ACTION, $user->ID . '|' . $user->user_pass . '|' . $binding ) ) {
				self::$verified_nonce = [
					'nonce'   => $nonce,
					'user_id' => $uid,
				];

				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the request carries the verified-email nonce this store minted for the given user.
	 *
	 * On success it records the nonce as this request's, as has_session_nonce_for_user() does.
	 *
	 * @param int $uid The user ID the nonce must be bound to.
	 * @return bool True if the Nonce header is valid for that user.
	 */
	private static function has_verified_email_nonce_for_user( int $uid ): bool {
		$nonce = self::get_request_nonce();
		$user  = $uid > 0 ? get_userdata( $uid ) : false;

		if ( '' === $nonce || ! $user ) {
			return false;
		}

		if ( ! self::matches_nonce( $nonce, self::VERIFIED_EMAIL_NONCE_ACTION, $user->ID . '|' . $user->user_pass ) ) {
			return false;
		}

		self::$verified_nonce = [
			'nonce'   => $nonce,
			'user_id' => $uid,
		];

		return true;
	}

	/**
	 * Whether a nonce was minted for this action and binding in the current or previous tick,
	 * the tolerance wp_verify_nonce() allows.
	 *
	 * @param string $nonce   The nonce to check.
	 * @param string $action  The nonce action.
	 * @param string $binding What the nonce is bound to.
	 * @return bool
	 */
	private static function matches_nonce( string $nonce, string $action, string $binding ): bool {
		$tick = wp_nonce_tick( $action );

		foreach ( [ $tick, $tick - 1 ] as $nonce_tick ) {
			if ( hash_equals( self::hash_nonce( $nonce_tick, $action, $binding ), $nonce ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the request's Nonce header.
	 *
	 * @return string The nonce, or an empty string when the request has none.
	 */
	private static function get_request_nonce(): string {
		return isset( $_SERVER['HTTP_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_NONCE'] ) ) : '';
	}

	/**
	 * Gets the custom message from the settings and replaces the placeholders with the correct links.
	 *
	 * @return string The custom message with the placeholders replaced.
	 */
	private static function get_formatted_custom_terms() {
		$custom_message = WC_Payments::get_gateway()->get_option( 'platform_checkout_custom_message' );

		$terms_value          = wc_terms_and_conditions_page_id() ?
			'<a href="' . get_permalink( wc_terms_and_conditions_page_id() ) . '">' . __( 'Terms of Service', 'woocommerce-payments' ) . '</a>' :
			__( 'Terms of Service', 'woocommerce-payments' );
		$privacy_policy_value = wc_privacy_policy_page_id() ?
			'<a href="' . get_permalink( wc_privacy_policy_page_id() ) . '">' . __( 'Privacy Policy', 'woocommerce-payments' ) . '</a>' :
			__( 'Privacy Policy', 'woocommerce-payments' );

		$replacement_map = [
			'[terms_of_service_link]' => $terms_value,
			'[terms]'                 => $terms_value,
			'[privacy_policy_link]'   => $privacy_policy_value,
			'[privacy_policy]'        => $privacy_policy_value,
		];

		return str_replace( array_keys( $replacement_map ), array_values( $replacement_map ), $custom_message );
	}

	/**
	 * Returns the phone field setting the store's checkout validates against: required, optional or hidden.
	 *
	 * `optional_fields_status` reads the Checkout block's attributes, which WooCommerce no longer
	 * uses for this setting, so they can be stale.
	 *
	 * @return string|null The setting, or null on WooCommerce versions without it.
	 */
	private static function get_checkout_phone_field(): ?string {
		if ( ! method_exists( CartCheckoutUtils::class, 'get_phone_field_visibility' ) ) { // @phpstan-ignore function.alreadyNarrowedType (the stubs describe the latest WooCommerce only)
			return null;
		}

		return CartCheckoutUtils::get_phone_field_visibility();
	}

	/**
	 * Returns the status of checkout optional/required address fields.
	 *
	 * @return array The status of the checkout fields.
	 */
	private static function get_option_fields_status() {
		// Shortcode checkout options.
		$company                              = get_option( 'woocommerce_checkout_company_field', 'optional' );
		$address_2                            = get_option( 'woocommerce_checkout_address_2_field', 'optional' );
		$phone                                = get_option( 'woocommerce_checkout_phone_field', 'required' );
		$has_terms_and_condition_page         = ! empty( get_option( 'woocommerce_terms_page_id', null ) );
		$terms_and_conditions                 = wp_kses_post( wc_replace_policy_page_link_placeholders( wc_get_terms_and_conditions_checkbox_text() ) );
		$has_privacy_policy_page              = ! empty( get_option( 'wp_page_for_privacy_policy', null ) );
		$custom_below_place_order_button_text = self::get_formatted_custom_terms();
		$below_place_order_button_text        = $custom_below_place_order_button_text;
		$show_terms_checkbox                  = false;

		// Blocks checkout options. To get the blocks checkout options, we need
		// to parse the checkout page content because the options are stored
		// in the blocks HTML as a JSON.
		$checkout_page_id = get_option( 'woocommerce_checkout_page_id' );
		$checkout_page    = get_post( $checkout_page_id );

		/*
		 * Will show the terms checkbox if the terms page is set.
		 * Will show the checkbox even when the text is loaded from the custom field or the policy page field.
		 */
		if ( $has_terms_and_condition_page && $terms_and_conditions ) {
			$show_terms_checkbox = true;
			if ( ! $below_place_order_button_text ) {
				$below_place_order_button_text = $terms_and_conditions;
			}
		}

		if ( ! $below_place_order_button_text && $has_privacy_policy_page ) {
			$show_terms_checkbox           = false;
			$below_place_order_button_text = wp_kses_post( wc_replace_policy_page_link_placeholders( wc_get_privacy_policy_text( 'checkout' ) ) );
		}

		if ( empty( $checkout_page ) ) {
			return [
				'company'        => $company,
				'address_2'      => $address_2,
				'phone'          => $phone,
				'terms_checkbox' => $show_terms_checkbox,
				'custom_terms'   => $below_place_order_button_text,
			];
		}

		$checkout_page_blocks = parse_blocks( $checkout_page->post_content );
		$checkout_block_index = array_search( 'woocommerce/checkout', array_column( $checkout_page_blocks, 'blockName' ), true );

		// If we can find the index, it means the merchant checkout page is using blocks checkout.
		if ( false !== $checkout_block_index ) {
			$company   = 'optional';
			$address_2 = 'optional';
			$phone     = 'optional';

			if ( ! empty( $checkout_page_blocks[ $checkout_block_index ]['attrs'] ) ) {
				$checkout_block_attrs = $checkout_page_blocks[ $checkout_block_index ]['attrs'];

				if ( ! empty( $checkout_block_attrs['requireCompanyField'] ) ) {
					$company = 'required';
				}

				if ( ! empty( $checkout_block_attrs['requirePhoneField'] ) ) {
					$phone = 'required';
				}

				// showCompanyField is undefined by default.
				if ( empty( $checkout_block_attrs['showCompanyField'] ) ) {
					$company = 'hidden';
				}

				if ( isset( $checkout_block_attrs['showApartmentField'] ) && false === $checkout_block_attrs['showApartmentField'] ) {
					$address_2 = 'hidden';
				}

				if ( isset( $checkout_block_attrs['showPhoneField'] ) && false === $checkout_block_attrs['showPhoneField'] ) {
					$phone = 'hidden';
				}
			}

			$fields_block                  = self::get_inner_block( $checkout_page_blocks[ $checkout_block_index ], 'woocommerce/checkout-fields-block' );
			$terms_block                   = self::get_inner_block( $fields_block, 'woocommerce/checkout-terms-block' );
			$show_terms_checkbox           = false;
			$below_place_order_button_text = '';

			if ( $terms_block ) {
				$show_terms_checkbox           = isset( $terms_block['attrs']['checkbox'] ) && $terms_block['attrs']['checkbox'];
				$below_place_order_button_text = self::get_blocks_terms_and_conditions_text( $terms_block, $show_terms_checkbox );
			}
		}

		return [
			'company'        => $company,
			'address_2'      => $address_2,
			'phone'          => $phone,
			'terms_checkbox' => $show_terms_checkbox,
			'custom_terms'   => $below_place_order_button_text,
		];
	}

	/**
	 * Gets the blocks terms and conditions text.
	 *
	 * @param array $terms_block the terms block.
	 * @param bool  $show_terms_checkbox whether the terms checkbox is shown.
	 * @return string
	 */
	private static function get_blocks_terms_and_conditions_text( $terms_block, $show_terms_checkbox ) {
		if ( isset( $terms_block['attrs']['text'] ) && ! empty( $terms_block['attrs']['text'] ) ) {
			return $terms_block['attrs']['text'];
		}

		$privacy_page_link = get_privacy_policy_url();
		$privacy_page_link = $privacy_page_link ? '<a href="' . $privacy_page_link . '" target="_blank">' . __( 'Privacy Policy', 'woocommerce-payments' ) . '</a>' : __( 'Privacy Policy', 'woocommerce-payments' );

		$terms_page_id   = wc_terms_and_conditions_page_id();
		$terms_page_link = '';
		if ( $terms_page_id ) {
			$terms_page_link = get_permalink( $terms_page_id );
		}

		$terms_page_link = $terms_page_link ? '<a href="' . $terms_page_link . '" target="_blank">' . __( 'Terms and Conditions', 'woocommerce-payments' ) . '</a>' : __( 'Terms and Conditions', 'woocommerce-payments' );

		if ( $show_terms_checkbox ) {
			return sprintf(
			/* translators: %1$s terms page link, %2$s privacy page link. */
				__( 'You must accept our %1$s and %2$s to continue with your purchase.', 'woocommerce-payments' ),
				$terms_page_link,
				$privacy_page_link
			);
		}

		return sprintf(
			/* translators: %1$s terms page link, %2$s privacy page link. */
			__( 'By proceeding with your purchase you agree to our %1$s and %2$s', 'woocommerce-payments' ),
			$terms_page_link,
			$privacy_page_link
		);
	}

	/**
	 * Searches for an inner block with the given name.
	 *
	 * @param array  $current_block A block that contains child blocks.
	 * @param string $inner_block_name The name of a child block.
	 * @return array|null
	 */
	private static function get_inner_block( $current_block, $inner_block_name ) {

		if ( ! isset( $current_block['innerBlocks'] ) ) {
			return;
		}

		$inner_block_index = array_search(
			$inner_block_name,
			array_column(
				$current_block['innerBlocks'],
				'blockName'
			),
			true
		);

		if ( ! $inner_block_index || ! isset( $current_block['innerBlocks'][ $inner_block_index ] ) ) {
			return;
		}

		return $current_block['innerBlocks'][ $inner_block_index ];
	}

	/**
	 * Catches and logs errors that occur during WooPay checkout processing.
	 * This is particularly important for third-party plugin compatibility issues
	 * (e.g., calling methods that don't exist on the WooPay SessionHandler).
	 *
	 * This method sets up an error handler that will catch PHP errors and add
	 * them as order notes for debugging purposes.
	 *
	 * @param \WC_Order $order The order being processed.
	 * @return void
	 */
	public static function catch_woopay_checkout_errors( $order ) {
		if ( ! self::is_request_from_woopay() || ! ( $order instanceof \WC_Order ) ) {
			return;
		}

		// Store the order ID so the error handler can access it.
		self::$checkout_error_order_id = $order->get_id();

		if ( self::$is_error_handler_registered ) {
			return;
		}

		// Register shutdown function to catch fatal errors and restore previous handler.
		register_shutdown_function(
			function () {
				$error = error_get_last();
				if ( ! $error || ! self::is_request_from_woopay() ) {
					return;
				}

				// Only handle fatal errors.
				if ( ! in_array( $error['type'], [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ], true ) ) {
					return;
				}

				// Log the fatal error.
				Logger::error(
					sprintf(
						'WooPay checkout fatal error: %s in %s on line %d',
						$error['message'],
						$error['file'],
						$error['line']
					)
				);

				// Add order note with the error details.
				if ( self::$checkout_error_order_id ) {
					$woopay_order = wc_get_order( self::$checkout_error_order_id );
					if ( $woopay_order ) {
						// Extract only the first line of the error message.
						$error_first_line = strtok( $error['message'], "\n" );
						$note             = sprintf(
							/* translators: %s: error message */
							__( 'WooPay checkout encountered a fatal error: %s', 'woocommerce-payments' ),
							esc_html( $error_first_line )
						);
						$woopay_order->add_order_note( $note );
					}
				}
			}
		);

		self::$is_error_handler_registered = true;
	}

	/**
	 * AJAX handler: admin stores the WooPay checkout appearance.
	 *
	 * Requires manage_woocommerce capability. Always accepts the write,
	 * overwriting any existing value. Used from the checkout customizer.
	 *
	 * @return void
	 */
	public static function ajax_admin_set_woopay_appearance() {
		check_ajax_referer( 'wcpay_admin_woopay_appearance_nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				__( 'You aren\'t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}

		if ( ! \WC_Payments::get_gateway()->is_woopay_global_theme_support_enabled() ) {
			wp_send_json_error(
				__( 'This action is not available.', 'woocommerce-payments' ),
				403
			);
		}

		if ( empty( $_POST['appearance'] ) || ! is_array( $_POST['appearance'] ) ) {
			wp_send_json_error(
				__( 'Missing or invalid appearance data.', 'woocommerce-payments' ),
				400
			);
		}

		$appearance = self::array_map_recursive( [ __CLASS__, 'sanitize_string' ], $_POST['appearance'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! \WC_Payments_Styles_Cache::validate_appearance_schema( $appearance ) ) {
			wp_send_json_error(
				__( 'Invalid appearance schema.', 'woocommerce-payments' ),
				400
			);
		}

		$font_rules = [];
		if ( ! empty( $_POST['font_rules'] ) ) {
			$raw_font_rules = json_decode( wp_unslash( $_POST['font_rules'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded values are sanitized by sanitize_font_rules().
			$font_rules     = is_array( $raw_font_rules ) ? self::sanitize_font_rules( $raw_font_rules ) : [];
		}

		\WC_Payments_Styles_Cache::set_woopay_appearance( $appearance, $font_rules );

		wp_send_json_success();
	}

	/**
	 * AJAX handler: shopper conditionally stores the WooPay checkout appearance.
	 *
	 * Only accepts the write if no valid appearance exists for the current
	 * styles cache version. Once the slot is filled (by admin or first shopper),
	 * subsequent writes are rejected until the next theme change.
	 *
	 * @return void
	 */
	public static function ajax_shopper_set_woopay_appearance() {
		$is_nonce_valid = check_ajax_referer( 'woopay_session_nonce', false, false );

		if ( ! $is_nonce_valid ) {
			wp_send_json_error(
				__( 'You aren\'t authorized to do that.', 'woocommerce-payments' ),
				403
			);
		}

		if ( ! \WC_Payments::get_gateway()->is_woopay_global_theme_support_enabled() ) {
			wp_send_json_error(
				__( 'This action is not available.', 'woocommerce-payments' ),
				403
			);
		}

		if ( empty( $_POST['appearance'] ) || ! is_array( $_POST['appearance'] ) ) {
			wp_send_json_error(
				__( 'Missing or invalid appearance data.', 'woocommerce-payments' ),
				400
			);
		}

		$appearance = self::array_map_recursive( [ __CLASS__, 'sanitize_string' ], $_POST['appearance'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( ! \WC_Payments_Styles_Cache::validate_appearance_schema( $appearance ) ) {
			wp_send_json_error(
				__( 'Invalid appearance schema.', 'woocommerce-payments' ),
				400
			);
		}

		$font_rules = [];
		if ( ! empty( $_POST['font_rules'] ) ) {
			$raw_font_rules = json_decode( wp_unslash( $_POST['font_rules'] ), true ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded values are sanitized by sanitize_font_rules().
			$font_rules     = is_array( $raw_font_rules ) ? self::sanitize_font_rules( $raw_font_rules ) : [];
		}

		$stored = \WC_Payments_Styles_Cache::maybe_set_woopay_appearance( $appearance, $font_rules );

		if ( ! $stored ) {
			wp_send_json_success( [ 'stored' => false ] );
			return;
		}

		wp_send_json_success( [ 'stored' => true ] );
	}
}
