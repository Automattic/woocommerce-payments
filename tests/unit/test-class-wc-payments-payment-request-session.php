<?php
/**
 * Class WC_Payments_Payment_Request_Session_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Payment_Request_Session unit tests.
 */
class WC_Payments_Payment_Request_Session_Test extends WCPAY_UnitTestCase {

	const CART_HASH = 'existing-cart-hash';

	const ORDER_RECEIVED_ENDPOINT_OPTION = 'woocommerce_checkout_order_received_endpoint';

	const RENAMED_ORDER_RECEIVED_ENDPOINT = 'received';

	const GENERIC_ORDER_RECEIVED_ENDPOINT = 'checkout';

	const SHORT_ORDER_RECEIVED_ENDPOINT = 'r';

	// "получен", as typed and as WooCommerce's settings page stores it (sanitize_title() lowercase percent-encoding).
	const TRANSLATED_ORDER_RECEIVED_ENDPOINT_RAW     = 'получен';
	const TRANSLATED_ORDER_RECEIVED_ENDPOINT_ENCODED = '%d0%bf%d0%be%d0%bb%d1%83%d1%87%d0%b5%d0%bd';

	/**
	 * Previous user ID.
	 * @var int
	 */
	private $previous_user_id;

	/**
	 * WooCommerce session paired with the hook map WordPress restores after the test.
	 *
	 * @var WC_Session|null
	 */
	private $previous_session;

	/**
	 * WooCommerce cart before this test's simulated request.
	 *
	 * @var WC_Cart|null
	 */
	private $previous_cart;

	/**
	 * Server, cookie, and request globals before the simulated checkout.
	 *
	 * @var array
	 */
	private $previous_request_globals;

	/**
	 * Names of the cookies WooCommerce tried to set, in order.
	 * @var string[]
	 */
	private $sent_cookies = [];

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->previous_request_globals = [ $_SERVER, $_COOKIE, $_REQUEST ];
		unset(
			$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'],
			$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION'],
			$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_IS_EPHEMERAL_CART'],
			$_COOKIE['woocommerce_items_in_cart'],
			$_COOKIE['woocommerce_cart_hash'],
			$_REQUEST['rest_route']
		);
		$_SERVER['REQUEST_URI'] = '/index.php';

		// Setting the admin as the current user.
		$this->previous_user_id = get_current_user_id();
		wp_set_current_user( 1 );

		$this->previous_session = WC()->session;
		$this->previous_cart    = WC()->cart;
		$this->detach_previous_request_callbacks();
		WC()->session = null;
		WC()->initialize_session();
		WC()->cart = new WC_Cart();

		$this->sent_cookies = [];
		add_filter( 'woocommerce_set_cookie_enabled', [ $this, 'record_sent_cookie' ], 20, 2 );
	}

	public function tear_down() {
		wp_set_current_user( $this->previous_user_id );
		[ $_SERVER, $_COOKIE, $_REQUEST ] = $this->previous_request_globals;

		WC()->session = $this->previous_session;
		WC()->cart    = $this->previous_cart;

		parent::tear_down();
	}

	/**
	 * Scope WooCommerce callbacks to the new session and cart until WordPress restores the hook map.
	 */
	private function detach_previous_request_callbacks(): void {
		$cart_session = new ReflectionProperty( WC_Cart::class, 'session' );
		$cart_session->setAccessible( true );
		$previous_receivers = [ $this->previous_session, $this->previous_cart ];
		if ( $this->previous_cart ) {
			$previous_receivers[] = $cart_session->getValue( $this->previous_cart );
		}

		global $wp_filter;
		foreach ( $wp_filter as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$receiver = $callback['function'];
					if ( is_array( $receiver ) && in_array( $receiver[0], $previous_receivers, true ) ) {
						remove_filter( $name, $receiver, $priority );
					}
				}
			}
		}
	}

	public function record_sent_cookie( $enabled, $name ) {
		if ( $enabled ) {
			$this->sent_cookies[] = $name;
		}

		// headers were already sent by the test runner's output.
		return false;
	}

	/**
	 * Runs WooCommerce's own cart cookie update.
	 * `maybe_set_cart_cookies()` bails because the test runner has already sent output, so this skips its guards.
	 *
	 * @param bool $set Whether the cookies should be set, or expired.
	 */
	private function set_cart_cookies( $set ) {
		$cart_session = new ReflectionProperty( WC_Cart::class, 'session' );
		$cart_session->setAccessible( true );
		$set_cart_cookies = new ReflectionMethod( WC_Cart_Session::class, 'set_cart_cookies' );
		$set_cart_cookies->setAccessible( true );
		$set_cart_cookies->invoke( $cart_session->getValue( WC()->cart ), $set );
	}

	private function init_store_api_session( $headers ) {
		foreach ( $headers as $name => $value ) {
			$_SERVER[ $name ] = $value;
		}
		$_SERVER['REQUEST_URI'] = '/index.php';
		$_REQUEST['rest_route'] = '/wc/store/v1/cart/add-item';

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		// need to manually call this method, because otherwise WooCommerce hasn't instantiated the session when the request is made.
		WC()->initialize_session();
	}

	public function test_ephemeral_cart_does_not_send_cart_cookies() {
		$this->init_store_api_session(
			[
				'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE' => wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' ),
				'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_IS_EPHEMERAL_CART' => '1',
			]
		);
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );

		$this->set_cart_cookies( true );

		$this->assertInstanceOf( WC_Payments_Payment_Request_Session_Handler::class, WC()->session );
		$this->assertNotContains( 'woocommerce_items_in_cart', $this->sent_cookies );
		$this->assertNotContains( 'woocommerce_cart_hash', $this->sent_cookies );
	}

	public function test_ephemeral_cart_does_not_expire_the_real_cart_cookies() {
		$_COOKIE['woocommerce_items_in_cart'] = '1';
		$_COOKIE['woocommerce_cart_hash']     = self::CART_HASH;
		$this->init_store_api_session(
			[
				'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE' => wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' ),
				'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_IS_EPHEMERAL_CART' => '1',
			]
		);

		$this->set_cart_cookies( false );

		$this->assertNotContains( 'woocommerce_items_in_cart', $this->sent_cookies );
		$this->assertNotContains( 'woocommerce_cart_hash', $this->sent_cookies );
	}

	public function test_regular_cart_sends_cart_cookies() {
		$this->init_store_api_session( [] );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );

		$this->set_cart_cookies( true );

		$this->assertNotInstanceOf( WC_Payments_Payment_Request_Session_Handler::class, WC()->session );
		$this->assertContains( 'woocommerce_items_in_cart', $this->sent_cookies );
		$this->assertContains( 'woocommerce_cart_hash', $this->sent_cookies );
	}

	public function test_adds_tokenized_session_headers() {
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] = wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' );
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']       = '';
		$_SERVER['REQUEST_URI']                                     = '/index.php';
		$_REQUEST['rest_route']                                     = '/wc/store/v1/cart';
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$request->set_header( 'X-WooPayments-Tokenized-Cart-Session-Nonce', wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' ) );
		$request->set_header( 'Content-Type', 'application/json' );

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		// need to manually call this method, because otherwise WooCommerce hasn't instantiated the session when the request is made.
		WC()->initialize_session();

		$response = rest_do_request( $request );
		// manually calling 'rest_post_dispatch' because it is not called within the context of unit tests.
		$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle

		$this->assertSame( WC_Payments_Payment_Request_Session_Handler::class, apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertIsString( $response->get_headers()['X-WooPayments-Tokenized-Cart-Session'] );
	}

	public function test_does_not_add_tokenized_session_headers_on_invalid_nonce() {
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] = 'invalid-nonce';
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']       = '';
		$_SERVER['REQUEST_URI']                                     = '/index.php';
		$_REQUEST['rest_route']                                     = '/wc/store/v1/cart';
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$request->set_header( 'X-WooPayments-Tokenized-Cart-Session-Nonce', 'invalid-nonce' );
		$request->set_header( 'Content-Type', 'application/json' );

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		// need to manually call this method, because otherwise WooCommerce hasn't instantiated the session when the request is made.
		WC()->initialize_session();

		$response = rest_do_request( $request );
		// manually calling 'rest_post_dispatch' because it is not called within the context of unit tests.
		$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle

		$this->assertNotSame( WC_Payments_Payment_Request_Session_Handler::class, apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		$this->assertNotContains( 'X-WooPayments-Tokenized-Cart-Session', array_keys( $response->get_headers() ) );
	}

	public function test_does_not_use_custom_session_handler_on_invalid_nonce() {
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] = 'invalid-nonce';
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']       = '';
		$_SERVER['REQUEST_URI']                                     = '/index.php';
		$_REQUEST['rest_route']                                     = '/wc/store/v1/cart';
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$request->set_header( 'X-WooPayments-Tokenized-Cart-Session-Nonce', 'invalid-nonce' );
		$request->set_header( 'Content-Type', 'application/json' );

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		$this->assertNotSame( WC_Payments_Payment_Request_Session_Handler::class, apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
	}

	public function test_uses_custom_session_handler() {
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] = wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' );
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']       = '';
		$_SERVER['REQUEST_URI']                                     = '/index.php';
		$_REQUEST['rest_route']                                     = '/wc/store/v1/cart';
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$request->set_header( 'X-WooPayments-Tokenized-Cart-Session-Nonce', wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' ) );
		$request->set_header( 'Content-Type', 'application/json' );

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		// need to manually call this method, because otherwise WooCommerce hasn't instantiated the session when the request is made.
		WC()->initialize_session();

		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertCount( 1, WC()->cart->cart_contents );

		rest_do_request( $request );

		$this->assertSame( WC_Payments_Payment_Request_Session_Handler::class, apply_filters( 'woocommerce_session_handler', 'WC_Session_Handler' ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertInstanceOf( WC_Payments_Payment_Request_Session_Handler::class, WC()->session );
		// cart contents are not cleared.
		$this->assertCount( 1, WC()->cart->cart_contents );
	}

	public function test_clears_cart_after_response_when_header_is_provided() {
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] = wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' );
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']       = '';
		$_SERVER['REQUEST_URI']                                     = '/index.php';
		$_REQUEST['rest_route']                                     = '/wc/store/v1/cart';
		$request = new WP_REST_Request( 'GET', '/wc/store/v1/cart' );
		$request->set_header( 'X-WooPayments-Tokenized-Cart-Session-Nonce', wp_create_nonce( 'woopayments_tokenized_cart_session_nonce' ) );
		$request->set_header( 'X-WooPayments-Tokenized-Cart-Is-Ephemeral-Cart', '1' );
		$request->set_header( 'Content-Type', 'application/json' );

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		// need to manually call this method, because otherwise WooCommerce hasn't instantiated the session when the request is made.
		WC()->initialize_session();

		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertCount( 1, WC()->cart->cart_contents );

		$response = rest_do_request( $request );
		// manually calling 'rest_post_dispatch' because it is not called within the context of unit tests.
		apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle

		// cart contents are cleared, because the `X-WooPayments-Tokenized-Cart-Is-Ephemeral-Cart` header has been provided.
		$this->assertCount( 0, WC()->cart->cart_contents );
	}

	public function test_restores_cart_data_on_order_received_page() {
		$_SERVER['REQUEST_URI'] = '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1';

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		WC()->session->init();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertCount( 1, WC()->cart->cart_contents );

		WC()->cart->empty_cart();

		// cart is not cleared.
		$this->assertCount( 1, WC()->cart->cart_contents );
	}

	public function test_restores_cart_data_on_renamed_order_received_endpoint() {
		update_option( self::ORDER_RECEIVED_ENDPOINT_OPTION, self::RENAMED_ORDER_RECEIVED_ENDPOINT );
		$_SERVER['REQUEST_URI'] = '/checkout/received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1';

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		WC()->session->init();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		WC()->cart->empty_cart();

		// cart is not cleared.
		$this->assertCount( 1, WC()->cart->cart_contents );
	}

	/**
	 * @dataProvider provider_order_received_page_urls
	 */
	public function test_is_custom_session_order_received_page( string $endpoint, string $request_uri, bool $expected ) {
		update_option( self::ORDER_RECEIVED_ENDPOINT_OPTION, $endpoint );
		$_SERVER['REQUEST_URI'] = $request_uri;

		$this->assertSame( $expected, WC_Payments_Payment_Request_Session::is_custom_session_order_received_page() );
	}

	public function provider_order_received_page_urls(): array {
		return [
			'pretty permalinks'                           => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/checkout/received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1',
				true,
			],
			'plain permalinks'                            => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/?page_id=7&received=1&key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1',
				true,
			],
			'translated slug, URL as generated'           => [
				self::TRANSLATED_ORDER_RECEIVED_ENDPOINT_ENCODED,
				'/checkout/%d0%bf%d0%be%d0%bb%d1%83%d1%87%d0%b5%d0%bd/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1',
				true,
			],
			'translated slug, URL with uppercase escapes' => [
				self::TRANSLATED_ORDER_RECEIVED_ENDPOINT_ENCODED,
				'/checkout/%D0%BF%D0%BE%D0%BB%D1%83%D1%87%D0%B5%D0%BD/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1',
				true,
			],
			'translated slug stored unencoded'            => [
				self::TRANSLATED_ORDER_RECEIVED_ENDPOINT_RAW,
				'/checkout/%D0%BF%D0%BE%D0%BB%D1%83%D1%87%D0%B5%D0%BD/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1',
				true,
			],
			'default slug while the endpoint is renamed'  => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1',
				true,
			],
			'another page'                                => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/cart/?woopayments-custom-session=1',
				false,
			],
			'endpoint named like the checkout page'       => [
				self::GENERIC_ORDER_RECEIVED_ENDPOINT,
				'/checkout/?woopayments-custom-session=1',
				false,
			],
			'short endpoint inside another slug'          => [
				self::SHORT_ORDER_RECEIVED_ENDPOINT,
				'/product/red-shirt/?woopayments-custom-session=1',
				false,
			],
			'endpoint text in another query value'        => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/cart/?ref=received&woopayments-custom-session=1',
				false,
			],
			'non-numeric order ID in the path'            => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/checkout/received/abc/?woopayments-custom-session=1',
				false,
			],
			'non-numeric order ID in the query arg'       => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/?page_id=7&received=abc&woopayments-custom-session=1',
				false,
			],
			'empty order ID in the query arg'             => [
				self::RENAMED_ORDER_RECEIVED_ENDPOINT,
				'/?page_id=7&received=&woopayments-custom-session=1',
				false,
			],
		];
	}

	public function test_ignores_non_string_endpoint_option() {
		update_option( self::ORDER_RECEIVED_ENDPOINT_OPTION, [ self::RENAMED_ORDER_RECEIVED_ENDPOINT ] );
		$_SERVER['REQUEST_URI'] = '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1';

		// falls back to the default endpoint, without an "Array to string conversion" warning.
		$this->assertTrue( WC_Payments_Payment_Request_Session::is_custom_session_order_received_page() );
	}

	/**
	 * @dataProvider provider_requests_needing_the_session_handler
	 */
	public function test_should_init_for_request( array $server, bool $expected ) {
		update_option( self::ORDER_RECEIVED_ENDPOINT_OPTION, self::RENAMED_ORDER_RECEIVED_ENDPOINT );
		foreach ( $server as $name => $value ) {
			// null means the key is absent, as REQUEST_URI is in CLI and cron.
			if ( null === $value ) {
				unset( $_SERVER[ $name ] );
			} else {
				$_SERVER[ $name ] = $value;
			}
		}

		$this->assertSame( $expected, WC_Payments_Payment_Request_Session::should_init_for_request() );
	}

	public function provider_requests_needing_the_session_handler(): array {
		return [
			'renamed-endpoint receipt with marker' => [ [ 'REQUEST_URI' => '/checkout/received/1/?woopayments-custom-session=1' ], true ],
			'receipt without marker'               => [ [ 'REQUEST_URI' => '/checkout/received/1/' ], false ],
			'Store API request with ECE nonce'     => [
				[
					'REQUEST_URI' => '/wp-json/wc/store/v1/cart',
					'HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE' => 'nonce',
				],
				true,
			],
			'unrelated page'                       => [ [ 'REQUEST_URI' => '/shop/' ], false ],
			'no request URI (CLI, cron)'           => [ [ 'REQUEST_URI' => null ], false ],
		];
	}

	public function test_does_not_restore_cart_data_when_missing_query_parameter() {
		$_SERVER['REQUEST_URI'] = '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF';

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		WC()->session->init();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$this->assertCount( 1, WC()->cart->cart_contents );

		WC()->cart->empty_cart();

		// cart is cleared.
		$this->assertCount( 0, WC()->cart->cart_contents );
	}
}
