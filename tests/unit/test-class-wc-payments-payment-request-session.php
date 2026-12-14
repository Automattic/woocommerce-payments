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

	/**
	 * @dataProvider provider_session_token_issuers
	 */
	public function test_uses_custom_session_handler_only_for_product_page_tokens( array $issuer_claim, string $expected_handler ) {
		$payload = array_merge(
			[
				'session_id' => 't_session',
				'exp'        => time() + HOUR_IN_SECONDS,
			],
			$issuer_claim
		);

		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION_NONCE'] = wp_create_nonce( WC_Payments_Payment_Request_Session::TOKENIZED_CART_SESSION_NONCE_ACTION );
		$_SERVER['HTTP_X_WOOPAYMENTS_TOKENIZED_CART_SESSION']       = \Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken::create( $payload, '@' . wp_salt() );
		$_SERVER['REQUEST_URI']                                     = '/index.php';
		$_REQUEST['rest_route']                                     = '/wc/store/v1/cart';

		$handler = ( new WC_Payments_Payment_Request_Session() )->add_payment_request_store_api_session_handler( 'WC_Session_Handler' );

		$this->assertSame( $expected_handler, $handler );
	}

	public function provider_session_token_issuers(): array {
		return [
			'product page token'   => [ [ 'iss' => 'woopayments/product-page' ], WC_Payments_Payment_Request_Session_Handler::class ],
			'checkout link token'  => [ [ 'iss' => 'cart-link' ], 'WC_Session_Handler' ],
			'Store API token'      => [ [ 'iss' => 'store-api' ], 'WC_Session_Handler' ],
			'token without issuer' => [ [], 'WC_Session_Handler' ],
		];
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

	/**
	 * @dataProvider provider_marked_receipt_urls
	 */
	public function test_restores_cart_data_on_order_received_page( string $request_uri ) {
		$_SERVER['REQUEST_URI'] = $request_uri;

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

	public function provider_marked_receipt_urls(): array {
		return [
			'default endpoint'                  => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1' ],
			'endpoint renamed by a translation' => [ '/de/kasse/bestellung-erhalten/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1' ],
		];
	}

	/**
	 * @dataProvider provider_order_received_page_urls
	 */
	public function test_keeps_the_regular_cart_unloaded_only_on_marked_receipt_pages( ?string $request_uri, bool $expected ) {
		// null means the key is absent, as in CLI and cron, where init() also runs.
		if ( null === $request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $request_uri;
		}

		( new WC_Payments_Payment_Request_Session() )->init();

		$this->assertSame( $expected, is_int( has_filter( 'woocommerce_cart_session_initialize', '__return_false' ) ) );
		$this->assertSame( $expected, is_int( has_filter( 'woocommerce_persistent_cart_enabled', '__return_false' ) ) );
	}

	public function provider_order_received_page_urls(): array {
		return [
			'default endpoint'                  => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', true ],
			'endpoint renamed in settings'      => [ '/checkout/received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', true ],
			'endpoint renamed by a translation' => [ '/de/kasse/bestellung-erhalten/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', true ],
			'plain permalinks'                  => [ '/?page_id=7&received=1&key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', true ],
			'receipt without the marker'        => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF', false ],
			'marker without an order key'       => [ '/checkout/order-received/1/?woopayments-custom-session=1', false ],
			'empty order key'                   => [ '/checkout/order-received/1/?key=&woopayments-custom-session=1', false ],
			'order key as an array'             => [ '/checkout/order-received/1/?key[]=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', false ],
			'marker text in another query arg'  => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&ref=woopayments-custom-session', false ],
			'marker in the path'                => [ '/woopayments-custom-session/1/?key=wc_order_FFFFFFFFFFFFF', false ],
			'no request URI (CLI, cron)'        => [ null, false ],
			'order pay link'                    => [ '/checkout/order-pay/1/?pay_for_order=true&key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', false ],
			'order pay link, plain permalinks'  => [ '/my-account/?order-pay=1&pay_for_order=true&key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', false ],
			'order pay query arg alone'         => [ '/?page_id=7&order-pay=1&key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1', false ],
			'receipt paying another order'      => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1&pay_for_order=true', false ],
			'receipt ordering again'            => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1&order_again=1', false ],
			'receipt renewing'                  => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1&subscription_renewal=true', false ],
			'receipt renewing early'            => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1&subscription_renewal_early=3', false ],
			'receipt resubscribing'             => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1&resubscribe=3', false ],
			'receipt switching'                 => [ '/checkout/order-received/1/?key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1&switch-subscription=3', false ],
		];
	}

	public function test_empties_cart_on_order_pay_link_carrying_the_marker() {
		$_SERVER['REQUEST_URI'] = '/checkout/order-pay/1/?pay_for_order=true&key=wc_order_FFFFFFFFFFFFF&woopayments-custom-session=1';

		$session = new WC_Payments_Payment_Request_Session();
		$session->init();

		WC()->session->init();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		WC()->cart->empty_cart();

		// WooCommerce empties the cart before filling it from the order, so the cart must not be restored.
		$this->assertCount( 0, WC()->cart->cart_contents );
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
