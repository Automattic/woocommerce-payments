<?php
/**
 * Class WC_Payments_Payment_Request_Session_Handler_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;

require_once WCPAY_ABSPATH . '/includes/class-wc-payments-payment-request-session-handler.php';

/**
 * WC_Payments_Payment_Request_Session_Handler unit tests.
 */
class WC_Payments_Payment_Request_Session_Handler_Test extends WCPAY_UnitTestCase {

	private const CART_COOKIE_ACTION = 'woocommerce_set_cart_cookies';

	private const SESSION_HEADERS = [
		'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION' => true,
		'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_IS_EPHEMERAL_CART' => true,
	];

	/**
	 * Server fields, cookies and user before arranging the test request.
	 *
	 * @var array
	 */
	private $previous_request_state;

	/**
	 * Cart-cookie callbacks registered before the case.
	 *
	 * @var array
	 */
	private $previous_cart_cookie_callbacks;

	/**
	 * Cookies set during the execution of one test.
	 *
	 * @var string[]
	 */
	private $cookies_jar = [];

	/**
	 * The separator used by the WC_Session_Handler, which changes between WC versions.
	 * @var string
	 */
	private $cookies_separator = '||';

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		global $wp_filter;

		$cookie_key                           = 'wp_woocommerce_session_' . COOKIEHASH;
		$this->previous_cart_cookie_callbacks = $wp_filter[ self::CART_COOKIE_ACTION ]->callbacks ?? [];
		$this->previous_request_state         = [
			array_intersect_key( $_SERVER, self::SESSION_HEADERS ),
			array_intersect_key( $_COOKIE, [ $cookie_key => true ] ),
			get_current_user_id(),
			$cookie_key,
		];
		parent::set_up();

		// The real test handler registers on the same action as the suite's session.
		$session = WC()->session;
		if ( $session instanceof WC_Session_Handler ) {
			$callback = [ $session, 'set_customer_session_cookie' ];
			foreach ( array_keys( $wp_filter[ self::CART_COOKIE_ACTION ]->callbacks ?? [] ) as $priority ) {
				remove_action( self::CART_COOKIE_ACTION, $callback, $priority );
			}
		}

		$this->clear_session_request( $cookie_key );
		wp_set_current_user( 0 );
		add_filter( 'woocommerce_set_cookie_enabled', [ $this, '__cookie_handler' ], 10, 3 );

		if ( version_compare( WC_VERSION, '10.0.0', '>=' ) ) {
			$this->cookies_separator = '|';
		}
	}

	public function tear_down() {
		global $wp_filter;

		remove_filter( 'woocommerce_set_cookie_enabled', [ $this, '__cookie_handler' ] );
		try {
			parent::tear_down();
		} finally {
			// WordPress restores the suite snapshot. Put back the callbacks this case received.
			if ( ( $wp_filter[ self::CART_COOKIE_ACTION ]->callbacks ?? [] ) !== $this->previous_cart_cookie_callbacks ) {
				remove_all_actions( self::CART_COOKIE_ACTION );
				foreach ( $this->previous_cart_cookie_callbacks as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						add_action( self::CART_COOKIE_ACTION, $callback['function'], $priority, $callback['accepted_args'] );
					}
				}
			}
			[ $headers, $cookies, $user_id, $cookie_key ] = $this->previous_request_state;
			$this->clear_session_request( $cookie_key );
			$_SERVER += $headers;
			$_COOKIE += $cookies;
			wp_set_current_user( $user_id );

			$this->previous_request_state         = [];
			$this->previous_cart_cookie_callbacks = [];
			$this->cookies_jar                    = [];
		}
	}

	/**
	 * Clear the token headers and WooCommerce session cookie owned by the fixture.
	 *
	 * @param string $cookie_key Name of WooCommerce's session cookie.
	 */
	private function clear_session_request( string $cookie_key ): void {
		foreach ( self::SESSION_HEADERS as $header => $_ ) {
			unset( $_SERVER[ $header ] );
		}
		unset( $_COOKIE[ $cookie_key ] );
	}

	public function __cookie_handler( $_, $name, $value ) {
		$this->cookies_jar[ $name ] = $value;

		return false;
	}

	/**
	 * This function is meant to mock the value expected by `WC_Session_Handler->get_session_cookie()`.
	 *
	 * @param string $customer_id A fake customer id;
	 * @param int    $session_expiring When WooCommerce should extend the session.
	 *
	 * @return void
	 */
	private function __create_fake_session_cookie( $customer_id, $session_expiring = null ) {
		$session_expiration = time() + HOUR_IN_SECONDS;

		// WooCommerce hashes with a single `|` in every version, even when the cookie separator is `||`.
		$to_hash     = $customer_id . '|' . $session_expiration;
		$cookie_hash = hash_hmac( 'md5', $to_hash, wp_hash( $to_hash ) );

		$_COOKIE[ 'wp_woocommerce_session_' . COOKIEHASH ] = implode(
			$this->cookies_separator,
			[
				$customer_id,
				$session_expiration,
				$session_expiring ?? time() + HOUR_IN_SECONDS,
				$cookie_hash,
			]
		);
	}

	/**
	 * Code outside the handler, like Multi-Currency switching the currency from a `?currency=` param,
	 * can ask for the session cookie directly. An ephemeral cart must not send it either way.
	 */
	public function test_ephemeral_cart_does_not_send_session_cookie_when_asked_directly() {
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']           = '';
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_IS_EPHEMERAL_CART'] = '1';

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$session_handler->set_customer_session_cookie( true );

		$this->assertArrayNotHasKey( 'wp_woocommerce_session_' . COOKIEHASH, $this->cookies_jar );
		$this->assertFalse( $session_handler->has_session() );
	}

	/**
	 * When a request is sent without cookies and without a token header, the session should be saved in the DB, and the cookies should be sent.
	 */
	public function test_anonymous_session_saved_and_cookie_sent_without_token() {
		global $wpdb;

		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION'] = '';

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$session_handler->set( 'test_key', 'test_value' );
		$session_handler->set( 'cart_key', 'cart_data' );

		$this->assertEquals( 'test_value', $session_handler->get( 'test_key' ) );
		$this->assertEquals( 'cart_data', $session_handler->get( 'cart_key' ) );

		$session_id = $session_handler->session_id;
		$this->assertStringStartsWith( 't_', $session_id );
		$this->assertArrayNotHasKey( 'wp_woocommerce_session_' . COOKIEHASH, $this->cookies_jar );

		$session_handler->save_data();
		do_action( 'woocommerce_set_cart_cookies', true ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$session_data = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s",
				$session_id
			)
		);

		$this->assertNotNull( $session_data );
		$unserialized_data = maybe_unserialize( $session_data->session_value );
		$this->assertEquals( 'test_value', $unserialized_data['test_key'] );
		$this->assertEquals( 'cart_data', $unserialized_data['cart_key'] );
		$this->assertArrayHasKey( 'wp_woocommerce_session_' . COOKIEHASH, $this->cookies_jar );

		list( $cookie_customer_id ) = explode( $this->cookies_separator, $this->cookies_jar[ 'wp_woocommerce_session_' . COOKIEHASH ] );
		$this->assertNotEquals( $session_id, $cookie_customer_id );
		$this->assertEquals( $session_handler->get_customer_id(), $cookie_customer_id );
	}

	/**
	 * When a request is sent without cookies and without a token header, the session should be saved in the DB, and the cookies should be sent.
	 */
	public function test_session_saved_and_cookie_sent_without_token() {
		global $wpdb;

		wp_set_current_user( 1 );

		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION'] = '';

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$session_handler->set( 'test_key', 'test_value' );
		$session_handler->set( 'cart_key', 'cart_data' );

		$this->assertEquals( 'test_value', $session_handler->get( 'test_key' ) );
		$this->assertEquals( 'cart_data', $session_handler->get( 'cart_key' ) );

		$session_id = $session_handler->session_id;
		$this->assertStringStartsWith( 't_', $session_id );
		$this->assertArrayNotHasKey( 'wp_woocommerce_session_' . COOKIEHASH, $this->cookies_jar );

		$session_handler->save_data();
		do_action( 'woocommerce_set_cart_cookies', true ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$session_data = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s",
				$session_id
			)
		);

		$this->assertNotNull( $session_data );
		$unserialized_data = maybe_unserialize( $session_data->session_value );
		$this->assertEquals( 'test_value', $unserialized_data['test_key'] );
		$this->assertEquals( 'cart_data', $unserialized_data['cart_key'] );
		$this->assertArrayHasKey( 'wp_woocommerce_session_' . COOKIEHASH, $this->cookies_jar );

		list( $cookie_customer_id ) = explode( $this->cookies_separator, $this->cookies_jar[ 'wp_woocommerce_session_' . COOKIEHASH ] );
		$this->assertNotEquals( $session_id, $cookie_customer_id );
		$this->assertEquals( $session_handler->get_customer_id(), $cookie_customer_id );
	}

	/**
	 * When a request is received with cookies and with a token header, the session returns the session value from the DB.
	 */
	public function test_session_retrieved_with_token_header() {
		global $wpdb;

		wp_set_current_user( 1 );

		// creating some mocked values for the session identified by the header.
		$mock_header_session_id  = 't_' . substr( md5( 'test_session_' . time() ), 0, 30 );
		$mock_header_session_exp = time() + HOUR_IN_SECONDS;
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			[
				'session_key'    => $mock_header_session_id,
				// using "maybe_serialize" instead of just "serialize" because otherwise phpcs isn't happy.
				'session_value'  => maybe_serialize(
					[
						'token_customer_id' => strval( get_current_user_id() ),
						'test_key'          => 'header_session_value',
					]
				),
				'session_expiry' => $mock_header_session_exp,
			]
		);
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION'] = JsonWebToken::create(
			[
				'session_id' => $mock_header_session_id,
				'exp'        => $mock_header_session_exp,
				'iss'        => 'woopayments/product-page',
			],
			'@' . wp_salt()
		);

		// creating some mocked values for the session identified by the cookie.
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			[
				'session_key'    => get_current_user_id(),
				// using "maybe_serialize" instead of just "serialize" because otherwise phpcs isn't happy.
				'session_value'  => maybe_serialize(
					[
						'test_key' => 'another_value',
					]
				),
				'session_expiry' => time() + HOUR_IN_SECONDS,
			]
		);
		$this->__create_fake_session_cookie( get_current_user_id() );

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$this->assertEquals( $mock_header_session_id, $session_handler->session_id );
		$this->assertEquals( 'header_session_value', $session_handler->get( 'test_key' ) );
		$this->assertEquals( '1', $session_handler->get( 'token_customer_id' ) );
		$this->assertEquals( 1, $session_handler->get_customer_id() );
	}

	/**
	 * A logged-in shopper without a session cookie gets their user ID, not a `t_` guest ID.
	 */
	public function test_logged_in_user_without_session_cookie_gets_user_id() {
		wp_set_current_user( 1 );

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$this->assertEquals( '1', $session_handler->get_customer_id() );
		$this->assertEquals( '1', $session_handler->get( 'token_customer_id' ) );
	}

	/**
	 * The Store API creates the account in the middle of checkout and calls `init_session_cookie()` again.
	 * The token session must survive, or checkout fails with "Sorry, this order requires a shipping option".
	 */
	public function test_session_data_kept_when_account_is_created_during_checkout() {
		global $wpdb;

		$guest_customer_id       = 't_' . substr( md5( 'guest_' . time() ), 0, 30 );
		$mock_header_session_id  = 't_' . substr( md5( 'test_session_' . time() ), 0, 30 );
		$mock_header_session_exp = time() + HOUR_IN_SECONDS;
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			[
				'session_key'    => $mock_header_session_id,
				'session_value'  => maybe_serialize(
					[
						'token_customer_id'       => $guest_customer_id,
						'chosen_shipping_methods' => [ 'flat_rate:1' ],
					]
				),
				'session_expiry' => $mock_header_session_exp,
			]
		);
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION'] = JsonWebToken::create(
			[
				'session_id' => $mock_header_session_id,
				'exp'        => $mock_header_session_exp,
				'iss'        => 'woopayments/product-page',
			],
			'@' . wp_salt()
		);
		$this->__create_fake_session_cookie( $guest_customer_id );

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();
		$session_handler->set( 'customer', [ 'email' => 'shopper@example.com' ] );

		$new_customer_id = self::factory()->user->create();
		wp_set_current_user( $new_customer_id );
		$session_handler->init_session_cookie();

		$this->assertEquals( $mock_header_session_id, $session_handler->session_id );
		$this->assertEquals( (string) $new_customer_id, $session_handler->get_customer_id() );
		$this->assertEquals( [ 'flat_rate:1' ], $session_handler->get( 'chosen_shipping_methods' ) );
		$this->assertEquals( [ 'email' => 'shopper@example.com' ], $session_handler->get( 'customer' ) );
		$this->assertEquals( (string) $new_customer_id, $session_handler->get( 'token_customer_id' ) );
	}

	/**
	 * A shopper who just logged in still has a guest cookie, and their regular cart lives in that guest session.
	 * Before the token session loads, it must move to their user ID, the same way WooCommerce does on login.
	 */
	public function test_guest_session_moved_to_user_before_token_session_loads() {
		global $wpdb;

		$guest_customer_id = 't_' . substr( md5( 'guest_' . time() ), 0, 30 );
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			[
				'session_key'    => $guest_customer_id,
				'session_value'  => maybe_serialize( [ 'cart' => 'regular_cart' ] ),
				'session_expiry' => time() + HOUR_IN_SECONDS,
			]
		);
		$this->__create_fake_session_cookie( $guest_customer_id );
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$sessions = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT session_key, session_value FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key IN ( %s, %s, '' )",
				$guest_customer_id,
				(string) $user_id
			),
			OBJECT_K
		);
		$this->assertSame( [ $user_id ], array_keys( $sessions ) );
		$this->assertSame( 'regular_cart', maybe_unserialize( $sessions[ $user_id ]->session_value )['cart'] );
		$this->assertStringStartsWith( 't_', $session_handler->session_id );
		$this->assertEquals( (string) $user_id, $session_handler->get( 'token_customer_id' ) );
	}

	/**
	 * Before the token session loads, WooCommerce extends a cookie session that is close to expiring.
	 * The new expiry must land on the cookie's row.
	 */
	public function test_expiring_cookie_session_extended_before_token_session_loads() {
		global $wpdb;

		$guest_customer_id = 't_' . substr( md5( 'guest_' . time() ), 0, 30 );
		$wpdb->insert(
			$wpdb->prefix . 'woocommerce_sessions',
			[
				'session_key'    => $guest_customer_id,
				'session_value'  => maybe_serialize( [ 'cart' => 'regular_cart' ] ),
				'session_expiry' => time() + HOUR_IN_SECONDS,
			]
		);
		$this->__create_fake_session_cookie( $guest_customer_id, time() - 1 );

		$session_handler = new WC_Payments_Payment_Request_Session_Handler();
		$session_handler->init();

		$session_expiry = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT session_expiry FROM {$wpdb->prefix}woocommerce_sessions WHERE session_key = %s",
				$guest_customer_id
			)
		);
		$this->assertGreaterThan( time() + DAY_IN_SECONDS, (int) $session_expiry );
	}
}
