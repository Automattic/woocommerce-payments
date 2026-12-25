<?php
/**
 * Class WooPay_Session_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use PHPUnit\Framework\MockObject\MockObject;
use Automattic\WooCommerce\StoreApi\Utilities\JsonWebToken;
use WCPay\Constants\Order_Status;
use WCPay\WooPay\WooPay_Session;
use WCPay\Platform_Checkout\WooPay_Store_Api_Token;
use WCPay\Platform_Checkout\SessionHandler;
use WCPay\WooPay\WooPay_Scheduler;
use WCPay\WooPay\WooPay_Utilities;
use WCPay\MultiCurrency\MultiCurrency;

/**
 * WooPay_Session unit tests.
 */
class WooPay_Session_Test extends WCPAY_UnitTestCase {

	private const DEFAULT_SESSION_HANDLER = 'WC_Session_Handler';
	private const GUEST_SESSION_ID        = 't_0123456789abcdef0123456789abcd';
	private const ORDER_TOTAL             = '50';
	private const FREE_ORDER_TOTAL        = '0';
	private const OTHER_CART_HASH         = 'other-cart-hash';
	private const GUEST_BILLING_EMAIL     = 'guest-6691@example.com';
	private const WRONG_BILLING_EMAIL     = 'someone-else@example.com';
	private const CHECKOUT_IP_ADDRESS     = '192.0.91.172';
	private const NEW_PASSWORD            = 'a-new-password';
	private const STORE_API_NONCE         = 'store-api-nonce';
	private const REJECTED_NONCE          = 'not-a-nonce';
	private const SHORT_NONCE_LIFE        = 60;

	/**
	 * @var Database_Cache|MockObject
	 */
	protected $mock_cache;

	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|MockObject
	 */
	private $mock_customer_service;

	/**
	 * WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service
	 */
	private $original_customer_service;

	/**
	 * Snapshot of $_SERVER, restored on tear down.
	 *
	 * @var array
	 */
	private $original_server;

	/**
	 * Request data after the parent fixture has initialized it.
	 *
	 * @var array{array, array, array}
	 */
	private $original_request;

	/**
	 * @var WC_Customer
	 */
	private $original_customer;

	/**
	 * @var WCPay\Database_Cache
	 */
	private $original_cache;

	/**
	 * @var array|null
	 */
	private $original_session_customer;

	/**
	 * WooPay data from the caller's session before the test starts.
	 *
	 * @var mixed
	 */
	private $original_woopay_session;

	/**
	 * Attestations resolved before this test's simulated request.
	 *
	 * @var array<string, array|null>
	 */
	private $original_resolved_attestations;

	/**
	 * Whether the test filled the cart.
	 *
	 * @var bool
	 */
	private $fills_cart = false;

	/**
	 * Whether the test routed WooPayments logging to a mock.
	 *
	 * @var bool
	 */
	private $replaced_logging = false;

	public function set_up() {
		parent::set_up();

		$attestations                         = $this->resolved_attestations_property();
		$this->original_resolved_attestations = $attestations->getValue();
		$attestations->setValue( null, [] );
		$this->original_server  = $_SERVER;
		$this->original_request = [ $_GET, $_POST, $_REQUEST ];
		unset( $_SERVER[ WooPay_Session::VOUCH_HEADER ] );

		$this->preserve_gateway_settings( WC_Payments::get_gateway() );

		$this->original_customer         = WC()->customer;
		$this->original_session_customer = WC()->session->get( 'customer' );
		$this->original_woopay_session   = WC()->session->get( WooPay_Session::WOOPAY_SESSION_KEY );
		WC()->customer                   = clone $this->original_customer;
		WC()->session->__unset( WooPay_Session::WOOPAY_SESSION_KEY );

		// Mock the main class's cache service.
		$this->original_cache = WC_Payments::get_database_cache();
		$this->mock_cache     = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );

		// Enable woopay.
		$this->set_is_woopay_eligible( true );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );

		$_SERVER['HTTP_USER_AGENT'] = 'WooPay';
		$_SERVER['REQUEST_URI']     = '/wp-json/wc/store/v1/checkout';

		// What WordPress parses from that URL when it routes the request to the REST API. The
		// parent tear_down() replaces $wp, so this doesn't outlive the test.
		$this->set_rest_route_query_var( '/wc/store/v1/checkout' );

		$this->mock_customer_service     = $this->createMock( WC_Payments_Customer_Service::class );
		$this->original_customer_service = WC_Payments::get_customer_service();
		WC_Payments::set_customer_service( $this->mock_customer_service );

		// Needed as the key for attested-email envelopes; see build_envelope().
		Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );
	}

	public function tear_down() {
		$this->resolved_attestations_property()->setValue( null, $this->original_resolved_attestations );
		if ( $this->fills_cart ) {
			WC()->cart->empty_cart();
		}
		if ( $this->replaced_logging ) {
			wcpay_get_test_container()->reset_replacement( WCPay\Internal\Logger::class );
			wcpay_get_test_container()->reset_replacement( WCPay\Internal\LoggerContext::class );
		}

		// The request context this class fakes must not outlive it: suites that run later
		// read $_SERVER['REQUEST_URI'] to decide whether they are serving the Store API.
		$_SERVER                     = $this->original_server;
		[ $_GET, $_POST, $_REQUEST ] = $this->original_request;

		WC_Payments::set_customer_service( $this->original_customer_service );

		wp_set_current_user( 0 );

		remove_filter( 'pre_option_home', [ $this, 'serve_home_on_port_8052' ] );
		remove_all_filters( 'wcpay_woopay_session_allowed_origins' );
		remove_filter( 'woocommerce_cart_hash', '__return_empty_string', 1000 );

		if ( null === $this->original_woopay_session ) {
			WC()->session->__unset( WooPay_Session::WOOPAY_SESSION_KEY );
		} else {
			WC()->session->set( WooPay_Session::WOOPAY_SESSION_KEY, $this->original_woopay_session );
		}

		// Here rather than after each assertion, so a failing test cannot leave every later
		// one authenticated by a signature.
		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		// The nonce a request was authenticated with is request state, kept in a static.
		$verified_nonce = new ReflectionProperty( WooPay_Session::class, 'verified_nonce' );
		$verified_nonce->setAccessible( true );
		$verified_nonce->setValue( null, null );
		$signed_user_id = new ReflectionProperty( WooPay_Session::class, 'signed_user_id' );
		$signed_user_id->setAccessible( true );
		$signed_user_id->setValue( null, null );
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );

		WC_Payments::set_database_cache( $this->original_cache );
		WC()->customer = $this->original_customer;
		WC()->session->set( 'customer', $this->original_session_customer );

		// Clean up IP-related headers that tests may have set.
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		unset( $_SERVER['HTTP_X_REAL_IP'] );

		parent::tear_down();
	}

	/**
	 * Puts this store on the signed path, as the platform's account payload does.
	 *
	 * A signature only authenticates a request for a store the platform says WooPay still
	 * signs for, so every test of the signed path has to say which kind of store this is.
	 *
	 * @param bool $forced Whether the platform has this store on the signed path.
	 */
	private function set_forced_signed_requests( bool $forced = true ): void {
		$cache = $this->createMock( WCPay\Database_Cache::class );
		$cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => $forced ] );

		WC_Payments::set_database_cache( $cache );
	}

	public function test_a_sealed_shopper_ip_is_recorded_on_the_order() {
		$shopper = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $shopper );

		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header( [ 'customer_ip' => '203.0.113.10' ] );

		$address = $this->get_address_after_store_api_checkout_update();

		// The address WooPay saw the shopper arrive from, rather than the WordPress.com
		// address this request left from.
		$this->assertSame( '203.0.113.10', $address );
	}

	public function test_an_ipv6_shopper_address_is_recorded_on_the_order() {
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header( [ 'customer_ip' => '2001:db8::8a2e:370:7334' ] );

		$address = $this->get_address_after_store_api_checkout_update();

		$this->assertSame( '2001:db8::8a2e:370:7334', $address );
	}

	public function test_an_order_keeps_its_own_address_when_the_vouch_seals_none() {
		// A vouch with no address in it, as on a WooPay release that seals none yet.
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header();

		$address = $this->get_address_after_store_api_checkout_update();

		$this->assertSame( '192.0.91.172', $address );
	}

	public function test_an_order_keeps_its_own_address_when_the_sealed_one_does_not_parse() {
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header( [ 'customer_ip' => 'not-an-ip-address' ] );

		$address = $this->get_address_after_store_api_checkout_update();

		$this->assertSame( '192.0.91.172', $address );
	}

	/**
	 * The vouch is what turns card-testing protection off and what puts an address on the
	 * order, so holding a copy of one cannot be enough -- it has to belong to the request
	 * presenting it. WooPay binds each envelope to the Cart-Token it travels with.
	 */
	public function test_a_vouch_sealed_for_another_cart_is_refused() {
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header();

		// A captured envelope, presented by a caller carrying their own cart.
		$_SERVER['HTTP_CART_TOKEN'] = 'someone.elses.cart';

		$this->assertNull( WooPay_Session::get_woopay_vouch() );
		$this->assertFalse( WooPay_Session::is_request_vouched_by_woopay() );
	}

	public function test_a_vouch_presented_without_a_cart_is_refused() {
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header();

		unset( $_SERVER['HTTP_CART_TOKEN'] );

		$this->assertNull( WooPay_Session::get_woopay_vouch() );
	}

	public function test_a_vouch_naming_no_cart_is_refused() {
		// What a WooPay release that predates the binding would send. Accepting it would
		// leave the envelope exactly as transferable as before.
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header( [ 'cart_token' => null ] );

		$this->assertNull( WooPay_Session::get_woopay_vouch() );
	}

	/**
	 * The one the hash comparison cannot catch on its own: an envelope sealed with an empty
	 * token names `hash( 'sha256', '' )`, which is exactly what a request carrying no
	 * Cart-Token hashes to -- so it would be accepted from any caller that sends none, which
	 * is what an ordinary checkout on this store looks like.
	 */
	public function test_a_vouch_bound_to_no_cart_at_all_is_refused() {
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header( [ 'cart_token' => hash( 'sha256', '' ) ] );

		unset( $_SERVER['HTTP_CART_TOKEN'] );

		$this->assertNull( WooPay_Session::get_woopay_vouch() );
		$this->assertFalse( WooPay_Session::is_request_vouched_by_woopay() );
	}

	public function test_a_vouch_naming_an_empty_cart_is_refused() {
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header( [ 'cart_token' => '' ] );

		$this->assertNull( WooPay_Session::get_woopay_vouch() );
	}

	public function test_a_vouch_sealed_for_this_cart_is_accepted() {
		// The control: the binding must not close on the request it was made for, or every
		// WooPay checkout runs the fraud check.
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_vouch_header();

		$this->assertTrue( WooPay_Session::is_request_vouched_by_woopay() );
	}

	public function test_an_unsealed_address_cannot_be_stamped_on_an_order() {
		// Everything a visitor can arrange for themselves: the User-Agent, a Cart-Token, and
		// a header naming whatever address they like. None of it may reach the order — the
		// address counts only when it comes out of the sealed envelope.
		$_SERVER['HTTP_USER_AGENT']           = 'WooPay';
		$_SERVER['HTTP_X_WOOPAY_CUSTOMER_IP'] = '203.0.113.10';
		$_SERVER['HTTP_CART_TOKEN']           = WooPay_Store_Api_Token::init()->get_cart_token();

		try {
			$address = $this->get_address_after_store_api_checkout_update();

			$this->assertSame( '192.0.91.172', $address );
		} finally {
			unset( $_SERVER['HTTP_X_WOOPAY_CUSTOMER_IP'] );
		}
	}

	/**
	 * The Store API checkout POST updates an already saved draft order.
	 */
	private function get_address_after_store_api_checkout_update(): string {
		$order = new WC_Order();
		$order->set_status( 'checkout-draft' );
		$order->set_created_via( 'store-api' );
		$order->set_customer_id( get_current_user_id() );
		$order->set_customer_ip_address( self::CHECKOUT_IP_ADDRESS );
		$order->save();

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		/** This action is documented in WooCommerce's StoreApi/Utilities/CheckoutTrait.php. */
		do_action( 'woocommerce_store_api_checkout_update_order_from_request', $order, $request );
		$order->save();

		return ( new WC_Order( $order->get_id() ) )->get_customer_ip_address();
	}

	/**
	 * Seals a vouch envelope the way WooPay does, and encodes it for the header.
	 *
	 * @param array $extra Payload fields to seal alongside the timestamp.
	 *
	 * @return string The header value.
	 */
	private function build_vouch_header( array $extra = [] ): string {
		// Bound to the cart the request carries, as WooPay seals it.
		$_SERVER['HTTP_CART_TOKEN'] = 'the.cart.token';

		$key        = WooPay_Utilities::derive_key_for( WooPay_Utilities::VOUCH_KEY_PURPOSE );
		$iv         = openssl_random_pseudo_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
		$plaintext  = wp_json_encode(
			array_merge(
				[
					'timestamp'  => time(),
					'cart_token' => hash( 'sha256', $_SERVER['HTTP_CART_TOKEN'] ),
				],
				$extra
			)
		);
		$ciphertext = openssl_encrypt( $plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );

		$envelope = array_map(
			'base64_encode',
			[
				'data' => $ciphertext,
				'iv'   => $iv,
				'hash' => hash_hmac( 'sha256', $iv . $ciphertext, $key ),
			]
		);

		return base64_encode( wp_json_encode( $envelope ) );
	}

	public function test_get_user_id_from_cart_token_with_guest_user() {
		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$cart                   = WC()->cart;
		$cart_properties        = get_object_vars( $cart );
		try {
			$guest_cart_token = $woopay_store_api_token->get_cart_token();
		} finally {
			if ( array_key_exists( 'cart_context', $cart_properties ) ) {
				$cart->cart_context = $cart_properties['cart_context'];
			} else {
				unset( $cart->cart_context );
			}
		}

		$_SERVER['HTTP_CART_TOKEN'] = $guest_cart_token;

		$this->setup_session( 0 );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_get_user_id_from_cart_token_with_non_numeric_customer_id() {
		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$guest_cart_token       = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN'] = $guest_cart_token;

		$this->setup_session( 'abc' );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_get_user_id_from_cart_token_with_logged_in_user() {
		$user = self::factory()->user->create_and_get();

		wp_set_current_user( $user->ID );

		$woopay_store_api_token   = WooPay_Store_Api_Token::init();
		$authenticated_cart_token = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN'] = $authenticated_cart_token;
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $user->ID );

		$this->setup_session( $user->ID );
		$this->setup_adapted_extensions();

		$this->assertEquals( WooPay_Session::get_user_id_from_cart_token(), $user->ID );
	}

	public function test_get_user_id_from_cart_token_with_verified_user_email_address_header_without_email_in_session() {
		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$guest_cart_token       = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN']                      = $guest_cart_token;
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = 'test@example.com';

		$this->setup_session( 0 );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_get_user_id_from_cart_token_with_verified_user_store_api_token_without_adapted_extensions() {
		$verified_user = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$guest_cart_token       = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN']                      = $guest_cart_token;
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;

		$this->setup_session(
			0,
			$verified_user->user_email
		);

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_woopay_order_payment_status_changed_with_verified_user_store_api_token_without_adapted_extensions() {
		$verified_user = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$guest_cart_token       = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN']                      = $guest_cart_token;
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;

		$order = $this->create_saved_order( $verified_user->ID, $verified_user->user_email );
		WooPay_Session::woopay_order_payment_status_changed( $order->get_id() );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEmpty( $updated_order->get_meta( 'woopay_merchant_customer_id' ) );
		$this->assertEquals( $updated_order->get_customer_id(), $verified_user->ID );
	}

	public function test_woopay_order_payment_status_changed_with_verified_user_store_api_token_with_non_matching_order_billing_email() {
		$verified_user = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$guest_cart_token       = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN']                      = $guest_cart_token;
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;

		$this->setup_adapted_extensions();

		$order = $this->create_saved_order( $verified_user->ID, 'test@example.com' );
		WooPay_Session::woopay_order_payment_status_changed( $order->get_id() );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEmpty( $updated_order->get_meta( 'woopay_merchant_customer_id' ) );
		$this->assertEquals( $updated_order->get_customer_id(), $verified_user->ID );
	}

	public function test_woopay_order_payment_status_changed_with_verified_user_store_api_token() {
		$verified_user = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();
		$guest_cart_token       = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN']                      = $guest_cart_token;
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;
		$_SERVER['HTTP_NONCE']                           = $this->create_verified_email_nonce( $verified_user->ID );

		$this->setup_adapted_extensions();

		$order = $this->create_saved_order( $verified_user->ID, $verified_user->user_email );
		WooPay_Session::woopay_order_payment_status_changed( $order->get_id() );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEquals( $updated_order->get_meta( 'woopay_merchant_customer_id' ), $verified_user->ID );
		$this->assertEquals( $updated_order->get_customer_id(), 0 );
	}

	public function test_session_currency_set_for_multi_currency_enabled() {
		$user_id = 1;
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( $user_id )
			->willReturn( $user_id );

		// For multi-currency enabled.
		update_option( '_wcpay_feature_customer_multi_currency', '1' );

		// Set mismatched user and session currency codes.
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, 'ABC' );
		wp_set_current_user( $user_id );
		update_user_meta( $user_id, MultiCurrency::CURRENCY_META_KEY, 'DEF' );

		WooPay_Session::get_frontend_init_session_request();

		// Currency in session should have been modified.
		$this->assertSame(
			'DEF',
			WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY )
		);

		// Destroy session data.
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, null );
	}

	public function test_session_currency_not_set_for_multi_currency_disabled() {
		$user_id = 1;
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( $user_id )
			->willReturn( $user_id );

		// For multi-currency disabled.
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		// Set mismatched user and session currency codes.
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, 'ABC' );
		wp_set_current_user( $user_id );
		update_user_meta( $user_id, MultiCurrency::CURRENCY_META_KEY, 'DEF' );

		WooPay_Session::get_frontend_init_session_request();

		// Currency in session should NOT have been modified.
		$this->assertSame(
			'ABC',
			WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY )
		);

		// Destroy session data.
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, null );
	}

	public function test_determine_current_user_is_request_woopay_false() {
		$_SERVER['HTTP_USER_AGENT'] = 'NotWooPay';

		$guest_user = 0;
		self::factory()->user->create_and_get();

		$this->assertEquals( WooPay_Session::determine_current_user_for_woopay( $guest_user ), 0 );
	}

	public function test_determine_current_user_is_store_api_request_false() {
		$_SERVER['REQUEST_URI'] = '/another/store/url';
		$this->set_rest_route_query_var( null );

		$guest_user = 0;
		self::factory()->user->create_and_get();

		$this->assertEquals( WooPay_Session::determine_current_user_for_woopay( $guest_user ), 0 );
	}

	public function test_determine_current_user_is_store_api_request_true_using_uri() {
		$guest_user  = 0;
		$woopay_user = self::factory()->user->create_and_get();

		wp_set_current_user( $woopay_user->ID );

		$woopay_store_api_token   = WooPay_Store_Api_Token::init();
		$authenticated_cart_token = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN'] = $authenticated_cart_token;
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $woopay_user->ID );

		$this->setup_session( $woopay_user->ID );

		$this->assertEquals( WooPay_Session::determine_current_user_for_woopay( $guest_user ), $woopay_user->ID );
	}

	public function test_determine_current_user_is_store_api_request_true_using_rest_route_parameter() {
		$_SERVER['REQUEST_URI'] = '/index.php';
		$_REQUEST['rest_route'] = '/wc/store/v1/checkout';

		$guest_user  = 0;
		$woopay_user = self::factory()->user->create_and_get();

		wp_set_current_user( $woopay_user->ID );

		$woopay_store_api_token   = WooPay_Store_Api_Token::init();
		$authenticated_cart_token = $woopay_store_api_token->get_cart_token();

		$_SERVER['HTTP_CART_TOKEN'] = $authenticated_cart_token;
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $woopay_user->ID );

		$this->setup_session( $woopay_user->ID );

		$this->assertEquals( WooPay_Session::determine_current_user_for_woopay( $guest_user ), $woopay_user->ID );
	}

	/**
	 * @dataProvider provider_requests_whose_parsed_rest_route_is_the_store_api
	 *
	 * @param string      $request_uri       The request URI.
	 * @param string|null $rest_route_param  The `rest_route` request parameter, if any.
	 * @param string      $parsed_rest_route The REST route WordPress parsed.
	 */
	public function test_determine_current_user_resolves_the_customer_when_the_parsed_rest_route_is_the_store_api(
		string $request_uri,
		?string $rest_route_param,
		string $parsed_rest_route
	) {
		$_SERVER['REQUEST_URI'] = $request_uri;
		if ( null !== $rest_route_param ) {
			$_REQUEST['rest_route'] = $rest_route_param;
		}
		$this->set_rest_route_query_var( $parsed_rest_route );

		$woopay_user = $this->set_up_cart_token_request_for_a_customer();

		$this->assertSame( $woopay_user->ID, WooPay_Session::determine_current_user_for_woopay( 0 ) );
	}

	public function provider_requests_whose_parsed_rest_route_is_the_store_api(): array {
		return [
			// Plain permalinks: WordPress serves `?rest_route=` on any front-end URL as REST.
			'rest_route parameter on a page URL' => [ '/some-page/', '/wc/store/v1/cart', '/wc/store/v1/cart' ],
			// WordPress serves the route without its trailing slash, so the lookup reads it that way too.
			'parsed route with a trailing slash' => [ '/wp-json/wc/store/v1/cart/', null, '/wc/store/v1/cart/' ],
		];
	}

	/**
	 * @dataProvider provider_requests_whose_parsed_rest_route_is_not_the_store_api
	 *
	 * @param mixed $parsed_rest_route The REST route WordPress parsed, or null for none.
	 */
	public function test_determine_current_user_keeps_the_guest_when_the_parsed_rest_route_is_not_the_store_api( $parsed_rest_route ) {
		$this->set_rest_route_query_var( $parsed_rest_route );

		$this->set_up_cart_token_request_for_a_customer();

		$this->assertSame( 0, WooPay_Session::determine_current_user_for_woopay( 0 ) );
	}

	public function provider_requests_whose_parsed_rest_route_is_not_the_store_api(): array {
		return [
			'no parsed route'                   => [ null ],
			'empty parsed route'                => [ '' ],
			'parsed route that is not a string' => [ [ '/wc/store/v1/checkout' ] ],
			'another REST route'                => [ '/wc/v3/orders' ],
		];
	}

	public function test_determine_current_user_keeps_the_user_before_wordpress_sets_up_its_query() {
		// The filter is attached on plugins_loaded, before WordPress creates $wp.
		$wp = $GLOBALS['wp'];
		unset( $GLOBALS['wp'] );

		$this->set_up_cart_token_request_for_a_customer();

		try {
			$this->assertSame( 0, WooPay_Session::determine_current_user_for_woopay( 0 ) );
		} finally {
			$GLOBALS['wp'] = $wp; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the WP object this test removed.
		}
	}

	public function test_determine_current_user_does_not_end_a_request_without_a_parsed_rest_route() {
		$this->set_rest_route_query_var( null );

		$this->assertSame( 0, WooPay_Session::determine_current_user_for_woopay( 0 ) );
	}

	/**
	 * Sends a valid Cart-Token and store nonce for a customer's cart session, as WooPay does.
	 *
	 * @return WP_User The customer the cart session belongs to.
	 */
	private function set_up_cart_token_request_for_a_customer() {
		$woopay_user = self::factory()->user->create_and_get();

		wp_set_current_user( $woopay_user->ID );

		$woopay_store_api_token     = WooPay_Store_Api_Token::init();
		$_SERVER['HTTP_CART_TOKEN'] = $woopay_store_api_token->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $woopay_user->ID );

		$this->setup_session( $woopay_user->ID );

		wp_set_current_user( 0 );

		return $woopay_user;
	}

	public function test_is_valid_request_with_cart_token_is_true_for_a_valid_cart_token() {
		$woopay_store_api_token     = WooPay_Store_Api_Token::init();
		$_SERVER['HTTP_CART_TOKEN'] = $woopay_store_api_token->get_cart_token();

		$this->assertTrue( WooPay_Session::is_valid_request_with_cart_token() );
	}

	/**
	 * @dataProvider provider_checkout_phone_fields
	 */
	public function test_session_payload_carries_the_stores_phone_setting( string $phone_field ) {
		$this->skip_without_the_phone_setting();
		update_option( 'woocommerce_checkout_phone_field', $phone_field );

		try {
			$request = WooPay_Session::get_init_session_request();
		} finally {
			delete_option( 'woocommerce_checkout_phone_field' );
		}

		$this->assertSame( $phone_field, $request['store_data']['checkout_phone_field'] );
	}

	public function provider_checkout_phone_fields(): array {
		return [
			'required' => [ 'required' ],
			'optional' => [ 'optional' ],
			'hidden'   => [ 'hidden' ],
		];
	}

	public function test_session_payload_carries_the_phone_setting_over_stale_checkout_block_attributes() {
		$this->skip_without_the_phone_setting();
		$this->capture_option_cache(
			'woocommerce_checkout_page_id',
			'woocommerce_checkout_phone_field',
			'woocommerce_checkout_company_field',
			'woocommerce_checkout_address_2_field'
		);
		$this->restore_captured_option_cache_on_tear_down();

		$checkout_page_id = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => '<!-- wp:woocommerce/checkout {"requirePhoneField":true,"showPhoneField":true} /-->',
			]
		);
		update_option( 'woocommerce_checkout_page_id', $checkout_page_id );
		// Model a checkout whose visibility settings have already been saved.
		update_option( 'woocommerce_checkout_company_field', 'hidden' );
		update_option( 'woocommerce_checkout_address_2_field', 'optional' );
		update_option( 'woocommerce_checkout_phone_field', 'hidden' );

		$request = WooPay_Session::get_init_session_request();

		$this->assertSame( 'required', $request['store_data']['optional_fields_status']['phone'] );
		$this->assertSame( 'hidden', $request['store_data']['checkout_phone_field'] );
	}

	public function test_session_payload_has_no_phone_setting_on_woocommerce_without_it() {
		if ( method_exists( CartCheckoutUtils::class, 'get_phone_field_visibility' ) ) {
			$this->markTestSkipped( 'This WooCommerce version has the phone setting.' );
		}

		update_option( 'woocommerce_checkout_phone_field', 'required' );

		try {
			$request = WooPay_Session::get_init_session_request();
		} finally {
			delete_option( 'woocommerce_checkout_phone_field' );
		}

		$this->assertNull( $request['store_data']['checkout_phone_field'] );
	}

	/**
	 * Skips a test on WooCommerce versions before the Checkout block's phone setting (9.5).
	 */
	private function skip_without_the_phone_setting(): void {
		if ( ! method_exists( CartCheckoutUtils::class, 'get_phone_field_visibility' ) ) {
			$this->markTestSkipped( 'This WooCommerce version has no phone setting.' );
		}
	}

	public function test_session_payload_carries_the_store_version() {
		// WooPay decides whether to sign by comparing this against its own minimum, and
		// treats a payload without it as too old. Dropping it would leave every store on
		// signed requests with nothing failing to say so.
		$request = WooPay_Session::get_init_session_request();

		$this->assertArrayHasKey( 'wcpay_version', $request );
		$this->assertSame( WCPAY_VERSION_NUMBER, $request['wcpay_version'] );
	}

	public function test_is_valid_request_with_cart_token_is_false_when_cart_token_is_invalid() {
		$_SERVER['HTTP_CART_TOKEN'] = 'not-a-valid-cart-token';

		$this->assertFalse( WooPay_Session::is_valid_request_with_cart_token() );
	}

	public function test_woopay_store_api_session_handler_is_used_for_a_store_api_cart_token() {
		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->assertSame( SessionHandler::class, WooPay_Session::add_woopay_store_api_session_handler( self::DEFAULT_SESSION_HANDLER ) );
	}

	/**
	 * @dataProvider provider_non_store_api_issuers
	 */
	public function test_woopay_store_api_session_handler_is_not_used_for_a_token_from_another_issuer( array $issuer_claim ) {
		$_SERVER['HTTP_CART_TOKEN'] = JsonWebToken::create(
			array_merge(
				[
					'user_id' => self::GUEST_SESSION_ID,
					'exp'     => time() + HOUR_IN_SECONDS,
				],
				$issuer_claim
			),
			'@' . wp_salt()
		);

		$this->assertSame( 'WC_Session_Handler', WooPay_Session::add_woopay_store_api_session_handler( self::DEFAULT_SESSION_HANDLER ) );
	}

	public function provider_non_store_api_issuers() {
		return [
			'cart link'      => [ [ 'iss' => 'cart-link' ] ],
			'missing issuer' => [ [] ],
			'array issuer'   => [ [ 'iss' => [ 'store-api' ] ] ],
			'integer issuer' => [ [ 'iss' => 1 ] ],
		];
	}

	public function test_verified_email_is_rejected_under_cart_token_auth_without_store_minted_nonce() {
		$verified_user = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();

		$_SERVER['HTTP_CART_TOKEN']                      = $woopay_store_api_token->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;

		$this->setup_session( 0, $verified_user->user_email );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_verified_email_is_rejected_under_cart_token_auth_with_nonce_for_another_user() {
		$verified_user = self::factory()->user->create_and_get();
		$other_user    = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();

		$_SERVER['HTTP_CART_TOKEN']                      = $woopay_store_api_token->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;
		$_SERVER['HTTP_NONCE']                           = $this->create_verified_email_nonce( $other_user->ID );

		$this->setup_session( 0, $verified_user->user_email );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_verified_email_is_accepted_under_cart_token_auth_with_store_minted_nonce() {
		$verified_user = self::factory()->user->create_and_get();

		$woopay_store_api_token = WooPay_Store_Api_Token::init();

		$_SERVER['HTTP_CART_TOKEN']                      = $woopay_store_api_token->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;
		$_SERVER['HTTP_NONCE']                           = $this->create_verified_email_nonce( $verified_user->ID );

		$this->setup_session( 0, $verified_user->user_email );
		$this->setup_adapted_extensions();

		$this->assertEquals( $verified_user->ID, WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_a_signed_request_vouches_for_the_email_it_names() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		// A signed request is WooPay by definition, so the email needs no envelope. This is
		// the pre-11.2.0 behaviour, kept for stores WooPay is told to keep signing for.
		$this->assertTrue( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com' ) );

		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
	}

	public function test_a_signed_request_resolves_the_session_customer_without_a_nonce() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->setup_session( $shopper->ID );

		// No HTTP_NONCE: the signature is what pairs the request with the account, the way
		// it did before the store started asking for a store-minted nonce.
		$this->assertEquals( $shopper->ID, WooPay_Session::get_user_id_from_cart_token() );

		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
	}

	public function test_a_signed_request_resolves_the_verified_email_without_a_nonce() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$verified_user = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN']                      = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;

		$this->setup_session( 0, $verified_user->user_email );
		$this->setup_adapted_extensions();

		// No HTTP_NONCE: the signature authenticates the verified email header, as it did
		// before the store started asking for email_verified_session_nonce.
		$this->assertEquals( $verified_user->ID, WooPay_Session::get_user_id_from_cart_token() );

		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
	}

	public function test_email_is_not_attested_without_an_envelope() {
		$woopay_request = $this->attested_request();

		$this->assertFalse( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
	}

	public function test_email_is_attested_by_a_fresh_envelope_for_that_email() {
		$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

		$this->assertTrue( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
	}

	public function test_envelope_does_not_attest_to_a_different_email() {
		// The envelope is valid, but names someone else, so it vouches only for that address.
		$woopay_request = $this->attested_request( $this->build_envelope( 'other@example.com' ) );

		$this->assertFalse( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
	}

	public function test_stale_envelope_does_not_attest() {
		$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com', time() - 3600 ) );

		$this->assertFalse( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
	}

	/**
	 * @dataProvider provider_malformed_envelopes
	 *
	 * @param mixed $envelope The malformed value arriving as the attestation param.
	 */
	public function test_malformed_envelope_does_not_attest( $envelope ) {
		$woopay_request = $this->attested_request( $envelope );

		// decrypt_signed_data() indexes data/iv/hash directly, so these have to be refused
		// here rather than reaching it and warning on an undefined index.
		$this->assertNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
	}

	public function provider_malformed_envelopes() {
		return [
			'not an array'      => [ 'just-a-string' ],
			'empty array'       => [ [] ],
			'missing hash'      => [
				[
					'data' => 'x',
					'iv'   => 'y',
				],
			],
			'missing iv'        => [
				[
					'data' => 'x',
					'hash' => 'z',
				],
			],
			'missing data'      => [
				[
					'iv'   => 'y',
					'hash' => 'z',
				],
			],
			'non-string member' => [
				[
					'data' => [ 'nested' ],
					'iv'   => 'y',
					'hash' => 'z',
				],
			],
			'null member'       => [
				[
					'data' => null,
					'iv'   => 'y',
					'hash' => 'z',
				],
			],
			'empty strings'     => [
				[
					'data' => '',
					'iv'   => '',
					'hash' => '',
				],
			],
		];
	}

	public function test_guest_envelope_attests_without_naming_an_email() {
		$woopay_request = $this->attested_request( $this->build_envelope() );

		// A guest shopper has no account to name. The attestation still stands — it is
		// what admits the request — but there is no email for it to vouch for.
		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
		$this->assertNull( WooPay_Session::get_woopay_attested_account_email( $woopay_request ) );
		$this->assertFalse( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
	}

	public function test_absent_envelope_does_not_attest() {
		$woopay_request = $this->attested_request();

		// Carrying no envelope at all is the ordinary case, not a malformed one.
		$this->assertNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
	}

	public function test_envelope_is_refused_on_a_second_request() {
		$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );

		// A second request replaying the same envelope is the attack: it is still fresh,
		// still sealed correctly, and would otherwise mint a nonce for that shopper.
		$this->reset_resolved_attestations();

		$this->assertNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
		$this->assertFalse( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
	}

	public function test_envelope_serves_every_caller_within_one_request() {
		$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

		// The permission check, the email lookup and the nonce gate each resolve the
		// envelope independently. Spending it on the first of them would break checkout.
		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
		$this->assertSame( 'shopper@example.com', WooPay_Session::get_woopay_attested_account_email( $woopay_request ) );
		$this->assertTrue( WooPay_Session::is_email_attested_by_woopay( 'shopper@example.com', $woopay_request ) );
		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
	}

	public function test_envelope_is_refused_on_a_second_request_under_a_persistent_object_cache() {
		// Stores at this size normally run Redis or Memcached, and transients behave
		// differently there: set_transient() becomes wp_cache_set(), which stores
		// unconditionally and reports success either way. The claim has to be made with an
		// operation that refuses a key already present, or the guard is only as good as the
		// read in front of it — and two requests arriving together both pass that read.
		//
		// Honest about what this does and does not prove: the race is not reproducible in a
		// unit test, and this passes against the read-then-write version too, since a
		// sequential replay is caught by the read. It is here so the object cache path is
		// exercised at all — nothing else covers it — and so a change that leaves the claim
		// working only on the database path fails.
		$had_cache_mode      = array_key_exists( '_wp_using_ext_object_cache', $GLOBALS );
		$previous_cache_mode = $GLOBALS['_wp_using_ext_object_cache'] ?? null;
		wp_using_ext_object_cache( true );

		try {
			$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

			$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );

			$this->reset_resolved_attestations();

			$this->assertNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
		} finally {
			if ( null === $previous_cache_mode ) {
				unset( $GLOBALS['_wp_using_ext_object_cache'] );
			}
			if ( $had_cache_mode ) {
				// A null argument reads an unset flag and WordPress initializes it to null.
				wp_using_ext_object_cache( $previous_cache_mode );
			}
		}
	}

	public function test_the_recorded_claim_does_not_carry_a_timestamp() {
		$envelope = $this->build_envelope( 'shopper@example.com' );

		$woopay_request = $this->attested_request( $envelope );

		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );

		// On the database path a duplicate claim is refused by MySQL reporting zero affected
		// rows for an INSERT that changes nothing, which only holds while every request
		// writes the same value. A timestamp here would make two requests either side of a
		// second boundary look like a change, and both would be told they spent the envelope.
		$this->assertEquals( 1, get_transient( $this->attestation_claim_key( $envelope['hash'] ) ) );
	}

	public function test_spending_one_envelope_does_not_affect_another() {
		$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );
		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );

		// A shopper's envelope being spent must not lock anyone else out.
		$this->reset_resolved_attestations();
		$woopay_request = $this->attested_request( $this->build_envelope( 'other@example.com' ) );

		$this->assertNotNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
	}

	public function test_stale_envelope_is_not_spent_before_it_is_rejected() {
		// A stale envelope is refused on freshness, so it never reaches the claim — the
		// rejection reason stays 'stale' rather than turning into 'already used'.
		$envelope       = $this->build_envelope( 'shopper@example.com', time() - 3600 );
		$woopay_request = $this->attested_request( $envelope );

		$this->assertNull( WooPay_Session::get_woopay_attestation( $woopay_request ) );
		$this->assertFalse( $this->attestation_was_claimed( $envelope['hash'] ) );
	}

	public function test_attested_account_email_outranks_a_caller_supplied_email() {
		$woopay_request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );
		$woopay_request->set_query_params( [ 'email' => 'other@example.com' ] );

		$this->assertSame( 'shopper@example.com', WooPay_Session::get_user_email( wp_get_current_user(), $woopay_request ) );
	}

	public function test_authenticated_cart_token_is_accepted_with_a_store_minted_nonce() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );

		$this->assertEquals( $shopper->ID, WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_authenticated_cart_token_is_rejected_without_a_nonce() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->setup_session( $shopper->ID );

		// A Cart-Token on its own no longer resolves the account behind the session.
		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_authenticated_cart_token_is_rejected_with_a_nonce_for_another_user() {
		$shopper = self::factory()->user->create_and_get();
		$other   = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $other->ID );

		$this->setup_session( $shopper->ID );

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_session_nonce_is_revoked_by_a_password_change() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );

		wp_set_password( self::NEW_PASSWORD, $shopper->ID );

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_session_nonce_is_revoked_when_the_users_login_sessions_are_destroyed() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );

		WP_Session_Tokens::get_instance( $shopper->ID )->destroy_all();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_session_nonce_is_revoked_when_its_login_session_is_destroyed_from_another() {
		$shopper = self::factory()->user->create_and_get();

		// Another device's login session, which started or ends at another time.
		$other_token = WP_Session_Tokens::get_instance( $shopper->ID )->create( time() + DAY_IN_SECONDS );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );

		// "Log Out Everywhere Else" from another login session.
		WP_Session_Tokens::get_instance( $shopper->ID )->destroy_others( $other_token );

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_verified_email_nonce_is_revoked_by_a_password_change() {
		$verified_user = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN']                      = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;
		$_SERVER['HTTP_NONCE']                           = $this->create_verified_email_nonce( $verified_user->ID );

		$this->setup_session( 0, $verified_user->user_email );
		$this->setup_adapted_extensions();

		wp_set_password( self::NEW_PASSWORD, $verified_user->ID );

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_verified_email_nonce_does_not_resolve_the_session_customer_without_the_verified_email() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_verified_email_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_verified_email_nonce_does_not_resolve_the_session_customer_for_another_verified_email() {
		$shopper       = self::factory()->user->create_and_get();
		$verified_user = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN']                      = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;
		$_SERVER['HTTP_NONCE']                           = $this->create_verified_email_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		$this->setup_adapted_extensions();

		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_verified_email_shopper_stays_resolved_once_the_session_customer_is_their_account() {
		$verified_user = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN']                      = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_X_WOOPAY_VERIFIED_EMAIL_ADDRESS'] = $verified_user->user_email;
		$_SERVER['HTTP_NONCE']                           = $this->create_verified_email_nonce( $verified_user->ID );

		$this->setup_adapted_extensions();

		// First request: a guest cart carrying the verified email.
		$this->setup_session( 0, $verified_user->user_email );
		$this->assertEquals( $verified_user->ID, WooPay_Session::get_user_id_from_cart_token() );

		// WooCommerce then saves the account as the cart session's customer, and the next
		// request carries the same nonce, handed back by the store's response.
		$this->setup_session( $verified_user->ID, $verified_user->user_email );
		$this->assertEquals( $verified_user->ID, WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_guest_nonce_is_the_cookieless_store_api_nonce() {
		wp_set_current_user( 0 );

		// WooCommerce before 9.3 checks this value as its own nonce on WooPay's guest writes.
		$this->assertSame( wp_create_nonce( 'wc_store_api' ), $this->invoke_create_woopay_nonce( 0 ) );
	}

	public function test_user_without_a_login_session_is_given_the_guest_nonce() {
		$shopper = self::factory()->user->create_and_get();

		wp_set_current_user( 0 );
		$guest_nonce = $this->invoke_create_woopay_nonce( 0 );

		// Logged in without a cookie, so there is no login session to bind the nonce to.
		wp_set_current_user( $shopper->ID );

		$this->assertSame( $guest_nonce, $this->invoke_create_woopay_nonce( $shopper->ID ) );
	}

	public function test_nonce_minted_on_a_request_it_authenticated_is_that_nonce() {
		$shopper = self::factory()->user->create_and_get();
		$nonce   = $this->create_woopay_nonce( $shopper->ID );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $nonce;

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		// WooPay's session route mints session_nonce without a cookie: it gets the nonce it
		// came with, so it keeps its original lifetime.
		$this->assertSame( $nonce, $this->invoke_create_woopay_nonce( $shopper->ID ) );
	}

	public function test_response_hands_back_the_nonce_that_authenticated_the_request() {
		$shopper = self::factory()->user->create_and_get();
		$nonce   = $this->create_woopay_nonce( $shopper->ID );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $nonce;

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		$response = $this->store_api_response_with_nonce( self::STORE_API_NONCE );
		$response = WooPay_Session::keep_verified_nonce_on_response( $response );

		$this->assertSame( $nonce, $response->get_headers()['Nonce'] );
	}

	public function test_response_keeps_its_nonce_when_no_nonce_authenticated_the_request() {
		$response = $this->store_api_response_with_nonce( self::STORE_API_NONCE );
		$response = WooPay_Session::keep_verified_nonce_on_response( $response );

		$this->assertSame( 'store-api-nonce', $response->get_headers()['Nonce'] );
	}

	public function test_response_keeps_its_nonce_on_a_request_not_from_woopay() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		$_SERVER['HTTP_USER_AGENT'] = 'NotWooPay';

		$response = $this->store_api_response_with_nonce( self::STORE_API_NONCE );
		$response = WooPay_Session::keep_verified_nonce_on_response( $response );

		$this->assertSame( 'store-api-nonce', $response->get_headers()['Nonce'] );
	}

	public function test_response_without_a_nonce_is_not_given_one() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		$response = WooPay_Session::keep_verified_nonce_on_response( new WP_REST_Response() );

		$this->assertArrayNotHasKey( 'Nonce', $response->get_headers() );
	}

	public function test_store_api_nonce_check_is_skipped_for_a_request_a_nonce_authenticated() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		$this->assertTrue( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_store_api_nonce_check_is_skipped_for_a_signed_request_resolved_to_a_user() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		// WooCommerce before 9.3 would otherwise check the browser-minted nonce WooPay
		// still sends as a `wc_store_api` one.
		$this->assertTrue( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_store_api_nonce_check_is_left_alone_for_a_signed_request_resolved_to_a_guest() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->setup_session( 0 );
		WooPay_Session::get_user_id_from_cart_token();

		$this->assertFalse( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_signed_request_does_not_change_the_response_nonce() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		$response = $this->store_api_response_with_nonce( self::STORE_API_NONCE );
		$response = WooPay_Session::keep_verified_nonce_on_response( $response );

		// No nonce authenticated it, so WooPay keeps rotating from the Store API's own.
		$this->assertSame( 'store-api-nonce', $response->get_headers()['Nonce'] );
	}

	public function test_session_nonce_verifies_while_the_user_has_other_login_sessions() {
		$shopper = self::factory()->user->create_and_get();

		WP_Session_Tokens::get_instance( $shopper->ID )->create( time() + HOUR_IN_SECONDS );
		$nonce = $this->create_woopay_nonce( $shopper->ID );
		WP_Session_Tokens::get_instance( $shopper->ID )->create( time() + HOUR_IN_SECONDS );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $nonce;

		$this->setup_session( $shopper->ID );

		$this->assertEquals( $shopper->ID, WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_session_nonce_outlives_its_login_session_while_an_identical_one_is_live() {
		$shopper       = self::factory()->user->create_and_get();
		$login_manager = WP_Session_Tokens::get_instance( $shopper->ID );
		$token         = $login_manager->create( time() + HOUR_IN_SECONDS );
		$twin_token    = $login_manager->create( time() + HOUR_IN_SECONDS );

		// Copied rather than relying on both being created in the same second.
		$login_manager->update( $twin_token, $login_manager->get( $token ) );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce_in_login_session( $shopper->ID, $token );

		$this->setup_session( $shopper->ID );

		// The nonce is bound to the start and end times, which the two login sessions share.
		$login_manager->destroy( $token );
		$this->assertEquals( $shopper->ID, WooPay_Session::get_user_id_from_cart_token() );

		$login_manager->destroy( $twin_token );
		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_session_nonce_minted_twice_in_one_login_session_is_the_same_and_valid() {
		$shopper = self::factory()->user->create_and_get();
		$token   = WP_Session_Tokens::get_instance( $shopper->ID )->create( time() + HOUR_IN_SECONDS );

		$first_nonce  = $this->create_woopay_nonce_in_login_session( $shopper->ID, $token );
		$second_nonce = $this->create_woopay_nonce_in_login_session( $shopper->ID, $token );

		$this->assertSame( $first_nonce, $second_nonce );

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $first_nonce;

		$this->setup_session( $shopper->ID );

		$this->assertEquals( $shopper->ID, WooPay_Session::get_user_id_from_cart_token() );
	}

	public function test_minting_a_session_nonce_does_not_write_to_the_login_session() {
		$shopper = self::factory()->user->create_and_get();
		$token   = WP_Session_Tokens::get_instance( $shopper->ID )->create( time() + HOUR_IN_SECONDS );
		$before  = WP_Session_Tokens::get_instance( $shopper->ID )->get( $token );

		$this->create_woopay_nonce_in_login_session( $shopper->ID, $token );

		$this->assertSame( $before, WP_Session_Tokens::get_instance( $shopper->ID )->get( $token ) );
	}

	public function test_session_nonce_from_an_older_tick_is_rejected() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );

		// A much shorter nonce life moves the current tick far past the one the nonce was
		// minted in, as if that many ticks had gone by: only the current and previous count.
		$short_nonce_life = static function () {
			return self::SHORT_NONCE_LIFE;
		};
		add_filter( 'nonce_life', $short_nonce_life );

		try {
			$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );
		} finally {
			remove_filter( 'nonce_life', $short_nonce_life );
		}
	}

	public function test_a_rejected_request_after_an_authenticated_one_leaves_the_nonce_filters_off() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		$this->assertEquals( $shopper->ID, WooPay_Session::get_user_id_from_cart_token() );

		$_SERVER['HTTP_NONCE'] = self::REJECTED_NONCE;
		$this->assertNull( WooPay_Session::get_user_id_from_cart_token() );

		wp_set_current_user( $shopper->ID );

		$response = $this->store_api_response_with_nonce( self::STORE_API_NONCE );
		$response = WooPay_Session::keep_verified_nonce_on_response( $response );

		$this->assertSame( 'store-api-nonce', $response->get_headers()['Nonce'] );
		$this->assertFalse( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_store_api_nonce_check_is_left_alone_on_a_request_not_from_woopay() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		wp_set_current_user( WooPay_Session::get_user_id_from_cart_token() );

		$_SERVER['HTTP_USER_AGENT'] = 'NotWooPay';

		$this->assertFalse( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_store_api_nonce_check_is_left_alone_when_another_user_is_current() {
		$shopper = self::factory()->user->create_and_get();
		$other   = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$_SERVER['HTTP_NONCE']      = $this->create_woopay_nonce( $shopper->ID );

		$this->setup_session( $shopper->ID );
		WooPay_Session::get_user_id_from_cart_token();

		wp_set_current_user( $other->ID );

		$this->assertFalse( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_store_api_nonce_check_is_left_alone_when_no_nonce_authenticated_the_request() {
		$shopper = self::factory()->user->create_and_get();

		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$this->setup_session( $shopper->ID );
		WooPay_Session::get_user_id_from_cart_token();

		$this->assertFalse( WooPay_Session::skip_store_api_nonce_check_for_verified_nonce( false ) );
	}

	public function test_unauthenticated_request_is_rejected_as_carrying_nothing() {
		$this->expect_woopay_request_to_die( 'WooPay request is not signed correctly.' );
	}

	public function test_signed_request_without_a_cart_token_is_let_through() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		// No Cart-Token, which is refused above when unsigned. Signed, the request is not
		// refused, and with no Cart-Token to resolve an account from it keeps the user it had.
		$this->assertSame( 0, WooPay_Session::determine_current_user_for_woopay( 0 ) );

		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
	}

	public function test_invalid_cart_token_is_rejected_as_invalid() {
		$_SERVER['HTTP_CART_TOKEN'] = 'not.a.valid.token';

		$this->expect_woopay_request_to_die( 'The Cart-Token on this WooPay request is invalid or expired.' );
	}

	public function test_rejected_request_dies_once_with_401_while_logging() {
		$wc_logger = $this->capture_woopay_logs();
		$wc_logger->expects( $this->once() )
			->method( 'log' )
			->with( 'info', 'WooPay request rejected: woopay_request_not_authenticated', $this->anything() );
		// WordPress 6.3 to 6.7 read the current user while wp_die() sends its no-cache headers.
		$read_user_in_wp_die = static function ( $handler ) {
			is_user_logged_in();
			return $handler;
		};
		add_filter( 'wp_die_handler', $read_user_in_wp_die, 11 );

		$runs = 0;
		try {
			$this->detect_current_user_through_woopay( $runs );
			$this->fail( 'Expected the request to be refused, but it was allowed through.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 401, $e->getCode() );
		} finally {
			remove_filter( 'wp_die_handler', $read_user_in_wp_die, 11 );
		}

		$this->assertSame( 1, $runs );
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_cart_token_without_a_nonce_resolves_once_as_guest_while_logging() {
		$shopper                    = self::factory()->user->create_and_get();
		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();
		$this->setup_session( $shopper->ID );
		$wc_logger = $this->capture_woopay_logs();
		$wc_logger->expects( $this->once() )
			->method( 'log' )
			->with( 'info', $this->stringStartsWith( 'WooPay Cart-Token rejected:' ), $this->anything() );

		$runs = 0;
		$this->detect_current_user_through_woopay( $runs );

		$this->assertSame( 1, $runs );
		$this->assertSame( 0, get_current_user_id() );
	}

	/**
	 * Routes WooPayments log entries to a mock, through a logger context that is not built yet, as at the start of a request.
	 *
	 * @return WC_Logger_Interface&MockObject
	 */
	private function capture_woopay_logs() {
		$wc_logger = $this->createMock( WC_Logger_Interface::class );
		$mode      = $this->createMock( WCPay\Core\Mode::class );
		$mode->method( 'is_dev' )->willReturn( true );

		$container = wcpay_get_test_container();
		$container->replace( WCPay\Internal\Logger::class, new WCPay\Internal\Logger( $wc_logger, $mode ) );
		$container->replace( WCPay\Internal\LoggerContext::class, new WCPay\Internal\LoggerContext() );
		$this->replaced_logging = true;

		return $wc_logger;
	}

	/**
	 * Lets WordPress determine the current user with only WooPay's own filter in front of it.
	 *
	 * The filter bails on re-entry, so a regression fails the run count instead of exhausting the stack.
	 *
	 * @param int $runs Set to the number of times the filter ran.
	 */
	private function detect_current_user_through_woopay( int &$runs ) {
		$hook          = 'determine_current_user';
		$woopay_filter = [ WooPay_Session::class, 'determine_current_user_for_woopay' ];
		$guarded       = static function ( $user ) use ( &$runs ) {
			if ( ++$runs > 1 ) {
				return $user;
			}
			return WooPay_Session::determine_current_user_for_woopay( $user );
		};
		$was_hooked    = remove_filter( $hook, $woopay_filter, 20 );
		add_filter( $hook, $guarded, 20 );
		// Forget the current user so WordPress runs `determine_current_user` again; tear_down() resets it.
		$GLOBALS['current_user'] = null;

		try {
			wp_get_current_user();
		} finally {
			remove_filter( $hook, $guarded, 20 );
			if ( $was_hooked ) {
				add_filter( $hook, $woopay_filter, 20 );
			}
		}
	}

	/**
	 * Asserts the current request is refused by determine_current_user_for_woopay().
	 *
	 * @param string $expected_message The message the request should be refused with.
	 */
	private function expect_woopay_request_to_die( string $expected_message ) {
		try {
			WooPay_Session::determine_current_user_for_woopay( null );
		} catch ( WPDieException $e ) {
			$this->assertSame( $expected_message, $e->getMessage() );
			$this->assertSame( 401, $e->getCode() );

			return;
		}

		$this->fail( 'Expected the request to be refused, but it was allowed through.' );
	}

	public function test_nonce_is_withheld_from_the_rest_route_when_the_email_is_not_attested() {
		$woopay_request = $this->attested_request();

		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		// Names the shopper in a plain parameter, which anyone can do.
		$woopay_request->set_query_params( [ 'email' => $shopper->user_email ] );

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		// The REST route hands this array back in plaintext, so an unattested caller must
		// not be able to name an email and be given a nonce minted for that account.
		$this->assertArrayNotHasKey( 'email_verified_session_nonce', $request );
	}

	public function test_session_payload_includes_nonce_for_an_attested_email() {
		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		$woopay_request = $this->attested_request( $this->build_envelope( $shopper->user_email ) );

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		$this->assertArrayHasKey( 'email_verified_session_nonce', $request );
		$this->assertIsString( $request['email_verified_session_nonce'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{10}$/D', $request['email_verified_session_nonce'] );
	}

	public function test_nonce_is_minted_without_an_attestation_when_it_is_not_disclosed() {
		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		$_POST['email'] = $shopper->user_email;

		// No WP_REST_Request means the frontend or redirect caller, which encrypts the
		// payload or POSTs it server-side. Nothing is disclosed, so nothing is withheld —
		// gating these too would break the paths that never leaked the nonce.
		$request = WooPay_Session::get_init_session_request();

		$this->assertArrayHasKey( 'email_verified_session_nonce', $request );

		unset( $_POST['email'] );
	}

	public function test_rest_route_withholds_extension_data_for_an_email_it_was_only_told_about() {
		$woopay_request = $this->attested_request();

		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		// Names the shopper in a plain parameter, which anyone can do.
		$woopay_request->set_query_params( [ 'email' => $shopper->user_email ] );

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		// The nonce was already withheld here, but the balance it guards was not: this route
		// returns adapted extension data in plaintext, so naming an address must not be enough
		// to read that account's Points & Rewards and Gift Card data.
		$this->assertArrayNotHasKey( 'adapted_extensions', $request );

		// The email itself still travels. It is how WooPay recognises a returning shopper and
		// decides to ask for an OTP, so withholding it signs nobody in — a narrower question
		// than whose balances to hand back, and answered separately.
		$this->assertSame( $shopper->user_email, $request['email'] );
	}

	public function test_a_guest_envelope_does_not_let_the_caller_name_someone_elses_email() {
		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		// A guest shopper has no account to name, so their envelope carries no email — and it
		// still authorizes the route. That combination is the one worth pinning: the envelope
		// gets the caller in, and the parameter must not then decide whose data comes back.
		$woopay_request = $this->attested_request( $this->build_envelope() );
		$_POST['email'] = $shopper->user_email;

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		$this->assertArrayNotHasKey( 'adapted_extensions', $request );
		$this->assertArrayNotHasKey( 'email_verified_session_nonce', $request );

		// Still named to WooPay, so the shopper can still be asked for an OTP.
		$this->assertSame( $shopper->user_email, $request['email'] );

		unset( $_POST['email'] );
	}

	public function test_session_payload_includes_extension_data_for_an_attested_email() {
		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		$woopay_request = $this->attested_request( $this->build_envelope( $shopper->user_email ) );

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		$this->assertSame( $shopper->user_email, $request['email'] );
		$this->assert_points_and_rewards_payload( $shopper, $request['adapted_extensions'] );
	}

	public function test_session_payload_includes_extension_data_for_the_email_a_signed_request_names() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		// What WooPay sends a store the platform keeps on the signed path: a signed GET
		// naming the shopper in the query string, with no envelope.
		$woopay_request = $this->attested_request();
		$woopay_request->set_query_params( [ 'email' => $shopper->user_email ] );

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		$this->assertSame( $shopper->user_email, $request['email'] );
		$this->assert_points_and_rewards_payload( $shopper, $request['adapted_extensions'] );
		$this->assertArrayHasKey( 'email_verified_session_nonce', $request );
		$this->assertIsString( $request['email_verified_session_nonce'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{10}$/D', $request['email_verified_session_nonce'] );
	}

	/**
	 * Verify the synthetic registered shopper's balance and redemption terms in the payload.
	 *
	 * @param WP_User $shopper Shopper whose fixture points equal their user ID.
	 * @param array   $extensions Adapted extension data returned to WooPay.
	 */
	private function assert_points_and_rewards_payload( WP_User $shopper, array $extensions ): void {
		$this->assertSame( [ 'points-and-rewards' ], array_keys( $extensions ) );
		$rewards = $extensions['points-and-rewards'];
		ksort( $rewards );
		ksort( $rewards['points_ratio'] );

		$this->assertSame(
			[
				'minimum_points_amount'                 => 0,
				'partial_redemption_enabled'            => true,
				'points_available'                      => $shopper->ID,
				'points_label_plural'                   => 'Points',
				'points_label_singular'                 => 'Point',
				'points_ratio'                          => [
					'monetary_value' => 1.0,
					'points'         => 100.0,
				],
				'should_verify_email'                   => true,
				'woocommerce-points-and-rewards-blocks' => 'active',
			],
			$rewards
		);
	}

	public function test_rest_route_withholds_extension_data_for_a_signature_off_the_signed_path() {
		$this->set_forced_signed_requests( false );
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$shopper = $this->setup_shopper_with_adapted_extension_balance();

		$woopay_request = $this->attested_request();
		$woopay_request->set_query_params( [ 'email' => $shopper->user_email ] );

		$request = WooPay_Session::get_init_session_request( null, null, null, $woopay_request );

		// A store the platform moved off the signed path refuses a signature however well
		// formed, so it names nobody, and the plain parameter is all that is left.
		$this->assertArrayNotHasKey( 'adapted_extensions', $request );
		$this->assertArrayNotHasKey( 'email_verified_session_nonce', $request );
	}

	public function test_ajax_caller_ignores_the_email_in_the_query_string() {
		// A logged-out shopper who typed their email at checkout.
		wp_set_current_user( 0 );
		WC()->customer->set_billing_email( 'shopper@example.com' );
		WC()->customer->save();

		// AJAX callers pass no request, so this must be ignored.
		$_GET['email'] = 'other@example.com';

		$request = WooPay_Session::get_init_session_request();

		$this->assertSame( 'shopper@example.com', $request['email'] );
		$this->assertSame( 'shopper@example.com', WC()->customer->get_billing_email() );
	}

	public function test_ajax_get_woopay_session_refuses_a_get_request() {
		wp_set_current_user( 0 );
		WC()->customer->set_billing_email( 'shopper@example.com' );
		WC()->customer->save();

		// A GET with a valid nonce.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_REQUEST['_ajax_nonce']   = wp_create_nonce( 'woopay_session_nonce' );
		$_GET['email']             = 'other@example.com';

		$response = $this->call_ajax_handler( 'ajax_get_woopay_session' );

		$this->assertSame(
			[
				'success' => false,
				'data'    => 'You aren’t authorized to do that.',
			],
			$response
		);
		$this->assertSame( 'shopper@example.com', WC()->customer->get_billing_email() );
	}

	public function test_ajax_get_woopay_session_lets_a_first_party_post_past_the_guard() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = home_url();
		$_REQUEST['_ajax_nonce']   = wp_create_nonce( 'woopay_session_nonce' );
		Jetpack_Options::delete_option( 'id' );

		$response = $this->call_ajax_handler( 'ajax_get_woopay_session' );

		// Reaching the blog ID check means the guard and the nonce passed.
		$this->assertSame(
			[
				'success' => false,
				'data'    => 'Could not determine the blog ID.',
			],
			$response
		);
	}

	public function test_ajax_init_woopay_refuses_a_cross_origin_post() {
		wp_set_current_user( 0 );
		WC()->customer->set_billing_email( 'shopper@example.com' );
		WC()->customer->save();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://elsewhere.example';
		$_REQUEST['_ajax_nonce']   = wp_create_nonce( 'wcpay_init_woopay_nonce' );
		$_POST['email']            = 'other@example.com';

		$response = $this->call_ajax_handler( 'ajax_init_woopay' );

		$this->assertSame(
			[
				'success' => false,
				'data'    => 'You aren’t authorized to do that.',
			],
			$response
		);
		$this->assertSame( 'shopper@example.com', WC()->customer->get_billing_email() );
	}

	public function test_pay_for_order_session_is_refused_with_the_wrong_key() {
		$order = $this->create_saved_order();

		$this->assert_pay_for_order_session_refused( $order->get_id(), 'wc_order_not_the_real_key' );
	}

	public function test_pay_for_order_session_is_refused_without_a_key() {
		$order = $this->create_saved_order();

		$this->assert_pay_for_order_session_refused( $order->get_id(), null );
	}

	public function test_pay_for_order_session_is_refused_for_another_customers_order() {
		$owner   = self::factory()->user->create( [ 'role' => 'customer' ] );
		$shopper = self::factory()->user->create( [ 'role' => 'customer' ] );
		$order   = $this->create_saved_order( $owner );
		wp_set_current_user( $shopper );

		// The key alone does not let one customer pay another's order.
		$this->assert_pay_for_order_session_refused( $order->get_id(), $order->get_order_key() );
	}

	public function test_pay_for_order_session_is_refused_for_an_unknown_order() {
		$this->assert_pay_for_order_session_refused( 999999, 'wc_order_any_key' );
	}

	public function test_pay_for_order_session_opens_for_the_key_holder() {
		$order = $this->create_saved_order();

		$this->assert_pay_for_order_session_links_back_to( $order );
	}

	public function test_pay_for_order_session_opens_for_the_customer_who_owns_the_order() {
		$owner = self::factory()->user->create( [ 'role' => 'customer' ] );
		$order = $this->create_saved_order( $owner );
		wp_set_current_user( $owner );

		$this->assert_pay_for_order_session_links_back_to( $order );
	}

	public function test_pay_for_order_session_returns_an_error_when_the_store_api_refuses_the_order() {
		$order           = $this->create_saved_order( 0, self::GUEST_BILLING_EMAIL );
		$received_emails = [];

		[ $response, $sent ] = $this->post_pay_for_order_session( $order->get_id(), $order->get_order_key(), self::WRONG_BILLING_EMAIL, $this->guest_order_route( $order, $received_emails ) );

		$this->assertSame( [ 'someone-else@example.com' ], $received_emails );
		$this->assertSame(
			[
				'success' => false,
				'data'    => 'WooPay couldn’t load this order. Please reload the page and try again.',
				'code'    => 'woopay_pay_for_order_unavailable',
			],
			$response
		);
		$this->assertSame( [], $sent );
	}

	public function test_pay_for_order_session_loads_the_order_with_the_billing_email_the_page_sends() {
		$order           = $this->create_saved_order( 0, self::GUEST_BILLING_EMAIL );
		$received_emails = [];

		[ , $sent ] = $this->post_pay_for_order_session( $order->get_id(), $order->get_order_key(), self::GUEST_BILLING_EMAIL, $this->guest_order_route( $order, $received_emails ) );

		$this->assertSame( [ 'guest-6691@example.com' ], $received_emails );
		$this->assertCount( 1, $sent );
		$this->assertSame( [ 'id' => $order->get_id() ], $sent[0]['preloaded_requests']['cart'] );
	}

	public function test_get_init_session_request_returns_an_error_when_the_store_api_refuses_the_order() {
		$order           = $this->create_saved_order( 0, self::GUEST_BILLING_EMAIL );
		$received_emails = [];
		$order_route     = $this->guest_order_route( $order, $received_emails );
		add_filter( 'rest_pre_dispatch', $order_route, 10, 3 );

		try {
			$result = WooPay_Session::get_init_session_request( $order->get_id(), $order->get_order_key(), self::WRONG_BILLING_EMAIL );
		} finally {
			remove_filter( 'rest_pre_dispatch', $order_route, 10 );
		}

		$this->assertWPError( $result );
		$this->assertSame( 'woopay_pay_for_order_unavailable', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function test_get_init_session_request_returns_an_error_for_an_unauthorized_pay_for_order() {
		$order = $this->create_saved_order();
		$this->mock_customer_service->expects( $this->never() )->method( 'get_customer_id_by_user_id' );

		// A caller outside AJAX keeps control and gets nothing printed.
		$this->expectOutputString( '' );

		$result = WooPay_Session::get_init_session_request( $order->get_id(), 'wc_order_not_the_real_key' );

		$this->assertWPError( $result );
		$this->assertSame( 'woopay_pay_for_order_not_authorized', $result->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $result->get_error_data() );
	}

	public function test_ajax_get_woopay_session_refuses_a_pay_for_order_with_the_wrong_key() {
		$order = $this->create_saved_order();

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = home_url();
		$_REQUEST['_ajax_nonce']   = wp_create_nonce( 'woopay_session_nonce' );
		$_POST['order_id']         = (string) $order->get_id();
		$_POST['key']              = 'wc_order_not_the_real_key';
		$original_blog_id          = Jetpack_Options::get_option( 'id' );
		Jetpack_Options::update_option( 'id', 1234 );

		try {
			$response = $this->call_ajax_handler( 'ajax_get_woopay_session' );
		} finally {
			false === $original_blog_id ? Jetpack_Options::delete_option( 'id' ) : Jetpack_Options::update_option( 'id', $original_blog_id );
			unset( $_POST['order_id'], $_POST['key'] );
		}

		$this->assertSame(
			[
				'success' => false,
				'data'    => 'You aren’t authorized to do that.',
				'code'    => 'woopay_pay_for_order_not_authorized',
			],
			$response
		);
	}

	public function test_ajax_init_woopay_logs_the_result_but_not_the_redirect_url() {
		$redirect_url = 'https://pay.woo.com/woopay/?platform_checkout_key=checkout-key&user_session=shopper-user-session';

		WC_Payments::mode()->dev();

		// The Jetpack client signs with a `key.secret` token, so the request reaches the HTTP layer.
		Jetpack_Options::update_option( 'blog_token', 'test.secret' );

		$messages = [];
		add_filter(
			'woocommerce_logger_log_message',
			function ( $message ) use ( &$messages ) {
				$messages[] = $message;

				return $message;
			}
		);

		// Runs after the handler helper's request block, so WooPay answers.
		add_filter(
			'pre_http_request',
			function () use ( $redirect_url ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'result' => 'success',
							'url'    => $redirect_url,
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			20
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = home_url();
		$_REQUEST['_ajax_nonce']   = wp_create_nonce( 'wcpay_init_woopay_nonce' );

		$response = $this->call_ajax_handler( 'ajax_init_woopay' );

		$this->assertSame(
			[
				'result' => 'success',
				'url'    => 'https://pay.woo.com/woopay/?platform_checkout_key=checkout-key&user_session=shopper-user-session',
			],
			$response
		);
		$this->assertContains( 'WooPay init result: success', $messages );
		$this->assertStringNotContainsString( 'checkout-key', implode( "\n", $messages ) );
		$this->assertStringNotContainsString( 'shopper-user-session', implode( "\n", $messages ) );
	}

	public function test_ajax_set_woopay_phone_number_refuses_a_cross_origin_post() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://elsewhere.example';
		$_REQUEST['_ajax_nonce']   = wp_create_nonce( WooPay_Session::SAVE_USER_NONCE_ACTION );

		$response = $this->call_ajax_handler( 'ajax_set_woopay_phone_number' );

		$this->assertSame(
			[
				'success' => false,
				'data'    => 'You aren’t authorized to do that.',
			],
			$response
		);
	}

	/**
	 * @dataProvider provider_foreign_origins
	 *
	 * @param string $origin The Origin header, with `%s` standing for the store's host.
	 */
	public function test_is_disallowed_session_request_blocks_a_post_from_a_foreign_origin( string $origin ) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = sprintf( $origin, wp_parse_url( home_url(), PHP_URL_HOST ) );

		$this->assertTrue( $this->is_disallowed_session_request() );
	}

	public function provider_foreign_origins() {
		return [
			'a subdomain of the store'       => [ 'https://blog.%s' ],
			'another port on the store host' => [ 'http://%s:9999' ],
			'the store host over https'      => [ 'https://%s' ],
			// Sent by sandboxed iframes and some redirects.
			'an opaque origin'               => [ 'null' ],
		];
	}

	public function test_is_disallowed_session_request_allows_a_post_without_an_origin() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		unset( $_SERVER['HTTP_ORIGIN'] );

		// Browsers always send an Origin on POST.
		$this->assertFalse( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_compares_hosts_case_insensitively() {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'http://' . strtoupper( wp_parse_url( home_url(), PHP_URL_HOST ) );

		$this->assertFalse( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_allows_the_store_on_its_configured_port() {
		add_filter( 'pre_option_home', [ $this, 'serve_home_on_port_8052' ] );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'http://store.example:8052';

		$this->assertFalse( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_allows_an_origin_added_by_the_filter() {
		add_filter( 'wcpay_woopay_session_allowed_origins', [ $this, 'allow_shop_example_origin' ] );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://shop.example';

		$this->assertFalse( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_blocks_another_port_of_an_origin_added_by_the_filter() {
		add_filter( 'wcpay_woopay_session_allowed_origins', [ $this, 'allow_shop_example_origin' ] );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://shop.example:8443';

		$this->assertTrue( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_blocks_when_the_filter_returns_non_string_origins() {
		add_filter(
			'wcpay_woopay_session_allowed_origins',
			function () {
				return [ null, [ 'https://shop.example' ] ];
			}
		);

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://shop.example';

		$this->assertTrue( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_allows_a_same_origin_fetch_from_a_host_home_url_does_not_name() {
		// Like a language subdomain, which home_url() doesn't name.
		$_SERVER['REQUEST_METHOD']      = 'POST';
		$_SERVER['HTTP_ORIGIN']         = 'https://de.shop.example';
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';

		$this->assertFalse( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_blocks_a_same_site_fetch() {
		$_SERVER['REQUEST_METHOD']      = 'POST';
		$_SERVER['HTTP_ORIGIN']         = sprintf( 'https://blog.%s', wp_parse_url( home_url(), PHP_URL_HOST ) );
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-site';

		$this->assertTrue( $this->is_disallowed_session_request() );
	}

	public function test_is_disallowed_session_request_logs_the_rejected_origin() {
		WC_Payments::mode()->dev();

		$messages = [];
		$capture  = function ( $message ) use ( &$messages ) {
			$messages[] = $message;

			return $message;
		};
		add_filter( 'woocommerce_logger_log_message', $capture );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['HTTP_ORIGIN']    = 'https://shop.example';

		$this->is_disallowed_session_request();

		$this->assertContains(
			'WooPay session request rejected: origin https://shop.example:443 is not allowed. See the wcpay_woopay_session_allowed_origins filter.',
			$messages
		);
	}

	/**
	 * Stands in for a store whose home URL carries a non-default port.
	 *
	 * @return string
	 */
	public function serve_home_on_port_8052() {
		return 'http://store.example:8052';
	}

	/**
	 * Stands in for a store that serves its checkout on a second domain.
	 *
	 * @param string[] $origins The allowed origins.
	 *
	 * @return string[]
	 */
	public function allow_shop_example_origin( $origins ) {
		$origins[] = 'https://shop.example';

		return $origins;
	}

	public function test_save_user_choice_is_saved_with_the_session_it_was_made_in() {
		wp_set_current_user( self::factory()->user->create() );

		$response = $this->post_save_user_choice( wp_create_nonce( WooPay_Session::SAVE_USER_NONCE_ACTION ) );
		$data     = WC()->session->get( WooPay_Session::WOOPAY_SESSION_KEY );

		$this->assertTrue( $response['success'] );
		$this->assertTrue( $data['save_user_in_woopay'] );
		$this->assertSame( '+14155550123', $data['woopay_user_phone_field']['full'] );
		$this->assertSame( (string) WC()->session->get_customer_id(), $data['session_customer_id'] );
	}

	public function test_save_user_choice_does_not_start_a_session() {
		// A caller with neither a session cookie nor an account.
		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();

		try {
			$response = $this->post_save_user_choice( wp_create_nonce( WooPay_Session::SAVE_USER_NONCE_ACTION ) );

			$this->assertFalse( $response['success'] );
			$this->assertSame( 'Could not find the shopper session.', $response['data'] );
			$this->assertFalse( WC()->session->has_session() );
			$this->assertNull( WC()->session->get( WooPay_Session::WOOPAY_SESSION_KEY ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	public function test_save_user_choice_is_refused_with_the_woopay_session_nonce() {
		wp_set_current_user( self::factory()->user->create() );

		$response = $this->post_save_user_choice( wp_create_nonce( 'woopay_session_nonce' ) );

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'You aren’t authorized to do that.', $response['data'] );
		$this->assertNull( WC()->session->get( WooPay_Session::WOOPAY_SESSION_KEY ) );
	}

	public function test_save_user_nonce_of_a_guest_is_tied_to_their_session() {
		$original_session = WC()->session;
		$original_cookies = $_COOKIE;
		$original_user_id = get_current_user_id();
		$first_session    = new WC_Session_Handler();
		$second_session   = new WC_Session_Handler();
		$disable_cookies  = static function () {
			return false;
		};

		wp_set_current_user( 0 );
		unset( $_COOKIE[ 'wp_woocommerce_session_' . COOKIEHASH ] );
		add_filter( 'woocommerce_set_cookie_enabled', $disable_cookies );

		try {
			// Initialize session identity and nonce handling without registering unrelated lifecycle hooks.
			WC()->session = $first_session;
			$first_session->init_session_cookie();
			$first_session->set_customer_session_cookie( true );
			add_filter( 'nonce_user_logged_out', [ $first_session, 'maybe_update_nonce_user_logged_out' ], 10, 2 );

			$first_nonce = wp_create_nonce( WooPay_Session::SAVE_USER_NONCE_ACTION );
			$response    = $this->post_save_user_choice( $first_nonce );
			$this->assertTrue( $response['success'] );

			remove_filter( 'nonce_user_logged_out', [ $first_session, 'maybe_update_nonce_user_logged_out' ] );
			WC()->session = $second_session;
			$second_session->init_session_cookie();
			$second_session->set_customer_session_cookie( true );
			add_filter( 'nonce_user_logged_out', [ $second_session, 'maybe_update_nonce_user_logged_out' ], 10, 2 );

			$response = $this->post_save_user_choice( $first_nonce );
			$this->assertFalse( $response['success'] );
			$this->assertNull( $second_session->get( WooPay_Session::WOOPAY_SESSION_KEY ) );

			$second_nonce = wp_create_nonce( WooPay_Session::SAVE_USER_NONCE_ACTION );
			$response     = $this->post_save_user_choice( $second_nonce );
			$this->assertTrue( $response['success'] );
		} finally {
			remove_filter( 'woocommerce_set_cookie_enabled', $disable_cookies );
			remove_filter( 'nonce_user_logged_out', [ $first_session, 'maybe_update_nonce_user_logged_out' ] );
			remove_filter( 'nonce_user_logged_out', [ $second_session, 'maybe_update_nonce_user_logged_out' ] );
			WC()->session = $original_session;
			$_COOKIE      = $original_cookies;
			wp_set_current_user( $original_user_id );
		}
	}

	public function test_save_user_choice_follows_the_guest_who_made_it_to_their_account() {
		WC()->session->set( WooPay_Session::WOOPAY_SESSION_KEY, [ 'session_customer_id' => 't_guest' ] );

		WooPay_Session::keep_woopay_user_data_on_login( 't_guest', '123' );

		$this->assertSame( '123', WC()->session->get( WooPay_Session::WOOPAY_SESSION_KEY )['session_customer_id'] );
	}

	public function test_save_user_choice_of_another_session_does_not_follow_a_guest_to_their_account() {
		WC()->session->set( WooPay_Session::WOOPAY_SESSION_KEY, [ 'session_customer_id' => 't_another_guest' ] );

		WooPay_Session::keep_woopay_user_data_on_login( 't_guest', '123' );

		$this->assertSame( 't_another_guest', WC()->session->get( WooPay_Session::WOOPAY_SESSION_KEY )['session_customer_id'] );
	}

	/**
	 * @dataProvider provider_free_order_statuses
	 */
	public function test_free_order_of_a_subscription_cart_needs_payment_only_while_awaiting_it( string $status, bool $expected ) {
		$order = $this->create_free_order_of_subscription_cart( $status );

		$this->assertSame( $expected, $order->needs_payment() );
	}

	public function provider_free_order_statuses(): array {
		return [
			'pending'        => [ Order_Status::PENDING, true ],
			'checkout draft' => [ 'checkout-draft', true ],
			'cancelled'      => [ Order_Status::CANCELLED, false ],
		];
	}

	public function test_free_order_of_another_cart_does_not_need_payment_for_a_subscription_cart() {
		$order = $this->create_free_order_of_subscription_cart( Order_Status::PENDING );
		$order->set_cart_hash( self::OTHER_CART_HASH );
		$order->save();

		$this->assertFalse( $order->needs_payment() );
	}

	public function test_free_order_without_a_cart_hash_does_not_need_payment_for_an_empty_cart() {
		// Multi-currency adds the currency to the cart hash, so force the empty hash a store without it gets.
		// An order with no cart hash would match it.
		add_filter( 'woocommerce_cart_hash', '__return_empty_string', 1000 );
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );
		$order = $this->create_free_order( Order_Status::PENDING );

		$this->assertFalse( $order->needs_payment() );
	}

	public function test_free_order_does_not_need_payment_without_a_cart() {
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );
		$order = $this->create_free_order( Order_Status::PENDING );

		// Store API order reads run without a cart.
		$cart      = WC()->cart;
		WC()->cart = null;

		try {
			$this->assertFalse( $order->needs_payment() );
		} finally {
			WC()->cart = $cart;
		}
	}

	/**
	 * Creates a free order placed from a cart that holds a subscription.
	 *
	 * @param string $status The order status.
	 * @return WC_Order
	 */
	private function create_free_order_of_subscription_cart( string $status ): WC_Order {
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$this->fills_cart = true;
		WC_Subscriptions_Cart::set_cart_contains_subscription( true );

		$order = $this->create_free_order( $status );
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->save();

		return $order;
	}

	/**
	 * Creates a free order with no cart hash.
	 *
	 * @param string $status The order status.
	 * @return WC_Order
	 */
	private function create_free_order( string $status ): WC_Order {
		$order = new WC_Order();
		$order->set_status( $status );
		$order->set_total( self::FREE_ORDER_TOTAL );
		$order->save();

		return $order;
	}

	/**
	 * Sends what the blocks checkout sends when a shopper ticks "save my information".
	 *
	 * @param string $nonce The nonce sent with the request.
	 *
	 * @return array The decoded response.
	 */
	private function post_save_user_choice( string $nonce ): array {
		$original_server  = $_SERVER;
		$original_request = $_REQUEST;
		$original_post    = $_POST;

		// wp_send_json_*() only goes through wp_die(), which can be intercepted, on AJAX requests.
		$doing_ajax  = static fn () => true;
		$die_handler = function () {
			return function () {
				throw new WPDieException();
			};
		};
		add_filter( 'wp_doing_ajax', $doing_ajax );
		add_filter( 'wp_die_ajax_handler', $die_handler );

		ob_start();
		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_REQUEST['_ajax_nonce']   = $nonce;
			$_POST                     = [
				'save_user_in_woopay'     => '1',
				'woopay_source_url'       => 'https://example.org/checkout/',
				'woopay_is_blocks'        => '1',
				'woopay_viewport'         => '1280x720',
				'woopay_user_phone_field' => [ 'full' => '+14155550123' ],
			];
			WooPay_Session::ajax_set_woopay_phone_number();
		} catch ( WPDieException $e ) {
			unset( $e );
		} finally {
			$_SERVER  = $original_server;
			$_REQUEST = $original_request;
			$_POST    = $original_post;
			$response = json_decode( ob_get_clean(), true );
			remove_filter( 'wp_doing_ajax', $doing_ajax );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
		}

		return $response;
	}

	/**
	 * Puts a guest shopper in front of a store carrying a redeemable balance for them.
	 *
	 * The nonce is only minted for a logged-out shopper who holds an account on the store
	 * and has adapted extension data, so all three have to be true before the attestation
	 * gate is the thing being tested.
	 *
	 * @return WP_User The shopper's store account.
	 */
	private function setup_shopper_with_adapted_extension_balance() {
		$this->setup_adapted_extensions();

		add_action(
			'woocommerce_blocks_checkout_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new WC_Points_Rewards_Integration() );
			}
		);

		update_option( 'wc_points_rewards_redeem_points_ratio', '100:1' );

		// get_users_points() returns the user ID, so any real user has a balance.
		$shopper = self::factory()->user->create_and_get();

		wp_set_current_user( 0 );

		return $shopper;
	}

	/**
	 * Forgets attestations resolved so far, standing in for a fresh request.
	 *
	 * The per-request memo is what lets several callers share one envelope, so replay has
	 * to be asserted across requests rather than within one.
	 */
	private function reset_resolved_attestations() {
		$this->resolved_attestations_property()->setValue( null, [] );
	}

	/**
	 * Accesses the request memo so the fixture can start a fresh simulated request.
	 */
	private function resolved_attestations_property(): ReflectionProperty {
		$property = new ReflectionProperty( WooPay_Session::class, 'resolved_attestations' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * Whether an envelope has been recorded as spent.
	 *
	 * @param string $hash The envelope's `hash` field.
	 *
	 * @return bool True if the envelope was claimed.
	 */
	private function attestation_was_claimed( string $hash ): bool {
		return false !== get_transient( $this->attestation_claim_key( $hash ) );
	}

	/**
	 * The transient key an envelope's claim is recorded under.
	 *
	 * Keyed on the decoded bytes, so respelling a spent envelope buys no second claim.
	 *
	 * @param string $hash The envelope's `hash` field.
	 *
	 * @return string The claim key.
	 */
	private function attestation_claim_key( string $hash ): string {
		return WooPay_Session::ATTESTATION_CLAIM_PREFIX . hash( 'sha256', base64_decode( $hash, true ) );
	}

	/**
	 * Seals an envelope the way WooPay does, so these tests fail if the two ends drift.
	 *
	 * Mirrors what decrypt_signed_data() expects, which is not the shape
	 * encrypt_and_sign_data() produces — the two directions are separate protocols.
	 *
	 * @param string|null $email     The email to attest to, or null for a guest shopper.
	 * @param int|null $timestamp Envelope timestamp. Defaults to now.
	 * @param string|null $key       Key to seal with. Defaults to the attestation key, which
	 *                               is the only one WooPay seals an attestation with.
	 *
	 * @return array The base64-encoded envelope.
	 */
	private function build_envelope( ?string $email = null, ?int $timestamp = null, ?string $key = null ): array {
		$key = $key ?? \WCPay\WooPay\WooPay_Utilities::derive_key_for( \WCPay\WooPay\WooPay_Utilities::ATTESTATION_KEY_PURPOSE );

		$payload = [ 'timestamp' => $timestamp ?? time() ];

		if ( null !== $email ) {
			$payload['user_email'] = $email;
		}

		$payload = wp_json_encode( $payload );

		$iv         = openssl_random_pseudo_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
		$ciphertext = openssl_encrypt( $payload, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );

		return [
			'data' => base64_encode( $ciphertext ),
			'iv'   => base64_encode( $iv ),
			'hash' => base64_encode( hash_hmac( 'sha256', $iv . $ciphertext, $key ) ),
		];
	}

	/**
	 * Builds a POST to the session route carrying the envelope in a JSON body, or a bare
	 * POST when there is none.
	 *
	 * @param mixed $envelope The sealed envelope, or null for a bare request.
	 *
	 * @return WP_REST_Request
	 */
	private function attested_request( $envelope = null ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/payments/woopay/session' );

		if ( null !== $envelope ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( [ WooPay_Session::ATTESTATION_PARAM => $envelope ] ) );
		}

		return $request;
	}

	/**
	 * Calls the private guard the AJAX handlers share.
	 */
	private function is_disallowed_session_request(): bool {
		$method = new ReflectionMethod( WooPay_Session::class, 'is_disallowed_session_request' );
		$method->setAccessible( true );

		return $method->invoke( null );
	}

	/**
	 * Runs a WooPay_Session AJAX handler and returns the JSON it sent.
	 *
	 * The die handler throws, so the handler stops at its first response.
	 *
	 * @param string $handler The handler method name.
	 *
	 * @return array|null The decoded response.
	 *
	 * @throws RuntimeException When the handler fails for any reason other than responding.
	 */
	private function call_ajax_handler( string $handler ) {
		$doing_ajax  = static fn () => true;
		$die_handler = function () {
			return function () {
				throw new RuntimeException( 'wp_die' );
			};
		};

		add_filter( 'wp_doing_ajax', $doing_ajax );
		add_filter( 'wp_die_ajax_handler', $die_handler );
		// Handlers that pass the guard must not call WooPay.
		add_filter( 'pre_http_request', [ $this, 'block_http_request' ] );

		ob_start();

		try {
			call_user_func( [ WooPay_Session::class, $handler ] );
		} catch ( RuntimeException $e ) {
			if ( 'wp_die' !== $e->getMessage() ) {
				throw $e;
			}
		} finally {
			$output = ob_get_clean();

			remove_filter( 'wp_doing_ajax', $doing_ajax );
			remove_filter( 'wp_die_ajax_handler', $die_handler );
			remove_filter( 'pre_http_request', [ $this, 'block_http_request' ] );
		}

		return json_decode( $output, true );
	}

	/**
	 * Posts a pay-for-order session request to wcpay_init_woopay, as the checkout does.
	 *
	 * @param int           $order_id      The order ID the caller sends.
	 * @param string|null   $key           The order key the caller sends, or null to send none.
	 * @param string|null   $billing_email The billing email the caller sends.
	 * @param callable|null $order_route   A `rest_pre_dispatch` callback to answer the Store API
	 *                                     order route with, instead of an empty 200.
	 *
	 * @return array The decoded response, and the bodies of the session requests sent to WooPay.
	 */
	private function post_pay_for_order_session( int $order_id, ?string $key, ?string $billing_email = null, ?callable $order_route = null ): array {
		$original_server  = $_SERVER;
		$original_request = $_REQUEST;
		$original_post    = $_POST;
		$origin           = home_url();
		$nonce            = wp_create_nonce( 'wcpay_init_woopay_nonce' );

		// Jetpack only sends the request for a connected site, with a blog token in its
		// key.secret form.
		$original_blog_id    = Jetpack_Options::get_option( 'id' );
		$original_blog_token = Jetpack_Options::get_option( 'blog_token' );
		Jetpack_Options::update_option( 'id', 1234 );
		Jetpack_Options::update_option( 'blog_token', 'blogkey.blogsecret' );

		$sent   = [];
		$record = function ( $preempt, $args, $url ) use ( &$sent ) {
			if ( 0 === strpos( $url, WooPay_Utilities::get_woopay_rest_url( 'init' ) ) ) {
				$sent[] = json_decode( $args['body'], true );
			}

			return $preempt;
		};
		add_filter( 'pre_http_request', $record, 1, 3 );

		// A pay-for-order session preloads the order from the Store API, whose order route
		// WooCommerce only has from 8.1. Unless a test passes its own, it isn't about that preload.
		$stub_order_route = $order_route ?? function ( $result, $server, $request ) {
			return 0 === strpos( $request->get_route(), '/wc/store/v1/order/' ) ? new WP_REST_Response( [], 200 ) : $result;
		};
		add_filter( 'rest_pre_dispatch', $stub_order_route, 10, 3 );

		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['HTTP_ORIGIN']    = $origin;
			$_REQUEST['_ajax_nonce']   = $nonce;
			$_POST                     = array_filter(
				[
					'order_id'      => (string) $order_id,
					'key'           => $key,
					'billing_email' => $billing_email,
				]
			);
			$response                  = $this->call_ajax_handler( 'ajax_init_woopay' );
		} finally {
			$_SERVER  = $original_server;
			$_REQUEST = $original_request;
			$_POST    = $original_post;
			remove_filter( 'pre_http_request', $record, 1 );
			remove_filter( 'rest_pre_dispatch', $stub_order_route, 10 );
			false === $original_blog_id ? Jetpack_Options::delete_option( 'id' ) : Jetpack_Options::update_option( 'id', $original_blog_id );
			Jetpack_Options::update_option( 'blog_token', $original_blog_token );
		}

		return [ $response, $sent ];
	}

	/**
	 * Returns a stand-in for the Store API order route that applies WooCommerce's rule for guest
	 * orders: answer only when the request carries the order's billing email. Guest orders only:
	 * the real route answers a logged-in owner whatever the email.
	 *
	 * @param WC_Order $order           The order the route serves.
	 * @param array    $received_emails Collects the billing email of each request to the route.
	 *
	 * @return callable A `rest_pre_dispatch` callback.
	 */
	private function guest_order_route( WC_Order $order, array &$received_emails ): callable {
		return function ( $result, $server, $request ) use ( $order, &$received_emails ) {
			if ( 0 !== strpos( $request->get_route(), '/wc/store/v1/order/' ) ) {
				return $result;
			}

			$received_emails[] = $request->get_param( 'billing_email' );

			if ( 0 !== strcasecmp( (string) $request->get_param( 'billing_email' ), $order->get_billing_email() ) ) {
				// A response, as the REST server makes of the real route's error: WordPress 6.0's
				// preload reads the status straight off whatever rest_pre_dispatch returns.
				return rest_convert_error_to_response( new WP_Error( 'woocommerce_rest_invalid_billing_email', 'Invalid billing email provided.', [ 'status' => 401 ] ) );
			}

			return new WP_REST_Response( [ 'id' => $order->get_id() ], 200 );
		};
	}

	/**
	 * Saves a payable order for flows that look it up by ID.
	 *
	 * @param int    $customer_id   Owner of the order, or zero for a guest.
	 * @param string $billing_email Email carried through the order and preload requests.
	 * @return WC_Order
	 */
	private function create_saved_order( int $customer_id = 0, string $billing_email = 'admin@example.org' ): WC_Order {
		$order = new WC_Order();
		$order->set_status( Order_Status::PENDING );
		$order->set_customer_id( $customer_id );
		$order->set_billing_email( $billing_email );
		$order->set_total( self::ORDER_TOTAL );
		$order->save();

		return $order;
	}

	/**
	 * Asserts a pay-for-order session is refused before any shopper data is gathered for it
	 * and before WooPay is contacted.
	 *
	 * @param int         $order_id The order ID the caller sends.
	 * @param string|null $key      The order key the caller sends.
	 */
	private function assert_pay_for_order_session_refused( int $order_id, ?string $key ): void {
		$this->mock_customer_service->expects( $this->never() )->method( 'get_customer_id_by_user_id' );
		$this->mock_customer_service->expects( $this->never() )->method( 'create_customer_for_user' );

		[ $response, $sent ] = $this->post_pay_for_order_session( $order_id, $key );

		$this->assertSame(
			[
				'success' => false,
				'data'    => 'You aren’t authorized to do that.',
				'code'    => 'woopay_pay_for_order_not_authorized',
			],
			$response
		);
		$this->assertSame( [], $sent );
	}

	/**
	 * Asserts the session sent to WooPay returns the shopper to the order's own payment link.
	 *
	 * @param WC_Order $order The order being paid.
	 */
	private function assert_pay_for_order_session_links_back_to( WC_Order $order ): void {
		[ , $sent ] = $this->post_pay_for_order_session( $order->get_id(), $order->get_order_key(), $order->get_billing_email() );

		$this->assertCount( 1, $sent );

		$store_data = $sent[0]['store_data'];
		parse_str( (string) wp_parse_url( $store_data['return_url'], PHP_URL_QUERY ), $query );

		$this->assertSame( $order->get_order_key(), $query['key'] ?? null );
		$this->assertSame( $store_data['return_url'], $store_data['blog_checkout_url'] );
	}

	/**
	 * Short-circuits outgoing HTTP requests.
	 *
	 * @return WP_Error
	 */
	public function block_http_request() {
		return new WP_Error( 'http_request_blocked', 'Outgoing requests are blocked in this test.' );
	}

	/**
	 * Sets the REST route WordPress parsed for the current request, or clears it.
	 *
	 * @param mixed $rest_route The route, or null when WordPress is not serving REST.
	 */
	private function set_rest_route_query_var( $rest_route ) {
		if ( null === $rest_route ) {
			unset( $GLOBALS['wp']->query_vars['rest_route'] );

			return;
		}

		$GLOBALS['wp']->query_vars['rest_route'] = $rest_route;
	}

	/**
	 * Mints a nonce the same way the store does, via the private producer, so these
	 * tests fail if the producer and verifier ever drift apart.
	 *
	 * The store mints it in the shopper's browser, logged in, and WooPay presents it later
	 * without a cookie. So this logs the user in to a new login session for the mint, and
	 * puts the request back as it was afterwards.
	 *
	 * @param int $uid The user to mint the nonce for.
	 * @return string
	 */
	private function create_woopay_nonce( int $uid ): string {
		$previous_user = get_current_user_id();
		$token         = WP_Session_Tokens::get_instance( $uid )->create( time() + HOUR_IN_SECONDS );

		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $uid, time() + HOUR_IN_SECONDS, 'logged_in', $token );
		wp_set_current_user( $uid );

		$nonce = $this->invoke_create_woopay_nonce( $uid );

		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( $previous_user );

		return $nonce;
	}

	/**
	 * Mints a nonce in a given login session of the user, as a browser logged in to it would.
	 *
	 * @param int    $uid   The user to mint the nonce for.
	 * @param string $token The login session's token.
	 * @return string
	 */
	private function create_woopay_nonce_in_login_session( int $uid, string $token ): string {
		$previous_user = get_current_user_id();

		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $uid, time() + HOUR_IN_SECONDS, 'logged_in', $token );
		wp_set_current_user( $uid );

		$nonce = $this->invoke_create_woopay_nonce( $uid );

		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		wp_set_current_user( $previous_user );

		return $nonce;
	}

	/**
	 * Calls the private producer as the current request is.
	 *
	 * @param int $uid The user to mint the nonce for.
	 * @return string
	 */
	private function invoke_create_woopay_nonce( int $uid ): string {
		$method = new ReflectionMethod( WooPay_Session::class, 'create_woopay_nonce' );
		$method->setAccessible( true );

		return $method->invoke( null, $uid );
	}

	/**
	 * Mints the verified-email nonce the same way the store does.
	 *
	 * @param int $uid The user who owns the verified email.
	 * @return string
	 */
	private function create_verified_email_nonce( int $uid ): string {
		$method = new ReflectionMethod( WooPay_Session::class, 'create_verified_email_nonce' );
		$method->setAccessible( true );

		return $method->invoke( null, $uid );
	}

	/**
	 * Builds a response carrying a Nonce header, as the Store API's cart routes send.
	 *
	 * @param string $nonce The Nonce header.
	 * @return WP_REST_Response
	 */
	private function store_api_response_with_nonce( string $nonce ): WP_REST_Response {
		$response = new WP_REST_Response();
		$response->header( 'Nonce', $nonce );

		return $response;
	}

	/**
	 * Tests for maybe_override_customer_ip().
	 */

	public function test_maybe_override_customer_ip_sets_remote_addr_from_x_forwarded_for() {
		$original_remote_addr            = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']          = '192.0.91.172';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50';

		WooPay_Session::maybe_override_customer_ip();

		$this->assertEquals( '203.0.113.50', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	public function test_maybe_override_customer_ip_uses_first_ip_from_x_forwarded_for_chain() {
		$original_remote_addr            = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']          = '192.0.91.172';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50, 198.51.100.10, 192.0.89.12';

		WooPay_Session::maybe_override_customer_ip();

		$this->assertEquals( '203.0.113.50', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	public function test_maybe_override_customer_ip_falls_back_to_x_real_ip() {
		$original_remote_addr      = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']    = '192.0.91.172';
		$_SERVER['HTTP_X_REAL_IP'] = '198.51.100.25';

		WooPay_Session::maybe_override_customer_ip();

		$this->assertEquals( '198.51.100.25', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	public function test_maybe_override_customer_ip_prefers_x_forwarded_for_over_x_real_ip() {
		$original_remote_addr            = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']          = '192.0.91.172';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50';
		$_SERVER['HTTP_X_REAL_IP']       = '198.51.100.25';

		WooPay_Session::maybe_override_customer_ip();

		$this->assertEquals( '203.0.113.50', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	public function test_maybe_override_customer_ip_ignores_non_woopay_requests() {
		$_SERVER['HTTP_USER_AGENT']      = 'Mozilla/5.0';
		$original_remote_addr            = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']          = '192.0.91.172';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.50';

		WooPay_Session::maybe_override_customer_ip();

		// REMOTE_ADDR should NOT be changed.
		$this->assertEquals( '192.0.91.172', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR']     = $original_remote_addr;
		$_SERVER['HTTP_USER_AGENT'] = 'WooPay';
	}

	public function test_maybe_override_customer_ip_ignores_invalid_ip() {
		$original_remote_addr            = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']          = '192.0.91.172';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = 'not-an-ip-address';

		WooPay_Session::maybe_override_customer_ip();

		// REMOTE_ADDR should NOT be changed when the header has an invalid IP.
		$this->assertEquals( '192.0.91.172', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	public function test_maybe_override_customer_ip_no_change_when_no_ip_headers() {
		$original_remote_addr   = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR'] = '192.0.91.172';

		// No X-Forwarded-For or X-Real-IP set.
		unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
		unset( $_SERVER['HTTP_X_REAL_IP'] );

		WooPay_Session::maybe_override_customer_ip();

		// REMOTE_ADDR should remain unchanged.
		$this->assertEquals( '192.0.91.172', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	public function test_maybe_override_customer_ip_handles_ipv6() {
		$original_remote_addr            = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
		$_SERVER['REMOTE_ADDR']          = '192.0.91.172';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '2001:db8::1';

		WooPay_Session::maybe_override_customer_ip();

		$this->assertEquals( '2001:db8::1', $_SERVER['REMOTE_ADDR'] );

		$_SERVER['REMOTE_ADDR'] = $original_remote_addr;
	}

	private function setup_session( $customer_id, $customer_email = null ) {
		$session_handler = new SessionHandler();

		$session_handler->init();
		$session_handler->set( 'cart', 'fake cart' );
		$session_handler->set(
			'customer',
			[
				'id'    => $customer_id,
				'email' => $customer_email,
			]
		);

		$session_handler->save_data();
	}

	private function setup_adapted_extensions() {
		update_option( WooPay_Scheduler::ENABLED_ADAPTED_EXTENSIONS_OPTION_NAME, [ 'woocommerce-points-and-rewards' ] );
	}

	private function set_is_woopay_eligible( $is_woopay_eligible ) {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => $is_woopay_eligible ] );
	}
}
