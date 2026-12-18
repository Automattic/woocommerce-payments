<?php
/**
 * Class WC_REST_WooPay_Session_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Platform_Checkout\WooPay_Store_Api_Token;
use WCPay\WooPay\WooPay_Session;
use WCPay\WooPay\WooPay_Utilities;

/**
 * WC_REST_WooPay_Session_Controller unit tests.
 *
 * This route carries the store's own session material and creates a Stripe customer as a
 * side effect, so it must stay closed to callers who cannot prove they are WooPay — even
 * while proxied Store API traffic moves to Cart-Token authorization.
 */
class WC_REST_WooPay_Session_Controller_Test extends WCPAY_UnitTestCase {

	const BLOG_TOKEN = 'test.blog.token';

	/**
	 * The system under test.
	 *
	 * @var WC_REST_WooPay_Session_Controller
	 */
	private $controller;

	/**
	 * The account service to put back after a test swaps it for a mock.
	 *
	 * @var WC_Payments_Account
	 */
	private $original_account_service;

	/**
	 * The caller's cache when the signed-request fixture replaces it.
	 * @var WCPay\Database_Cache|null
	 */
	private $original_cache;

	/**
	 * Attestations resolved before this test's simulated request.
	 *
	 * @var array<string, array|null>
	 */
	private $original_resolved_attestations;

	public function set_up() {
		parent::set_up();

		$attestations                         = $this->resolved_attestations_property();
		$this->original_resolved_attestations = $attestations->getValue();
		$attestations->setValue( null, [] );

		$this->controller               = new WC_REST_WooPay_Session_Controller();
		$this->original_account_service = WC_Payments::get_account_service();

		Jetpack_Options::update_option( 'blog_token', self::BLOG_TOKEN );

		$_SERVER['HTTP_USER_AGENT'] = 'WooPay';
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

		$this->original_cache = $this->original_cache ?? WC_Payments::get_database_cache();
		WC_Payments::set_database_cache( $cache );
	}

	public function tear_down() {
		if ( null !== $this->original_cache ) {
			WC_Payments::set_database_cache( $this->original_cache );
			$this->original_cache = null;
		}

		$this->resolved_attestations_property()->setValue( null, $this->original_resolved_attestations );

		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		unset(
			$_SERVER['HTTP_USER_AGENT'],
			$_SERVER['HTTP_CART_TOKEN']
		);

		parent::tear_down();
	}

	public function test_a_signed_request_is_refused_when_the_store_is_not_on_the_signed_path() {
		// The signature is real; this store is simply not one WooPay signs for any more.
		// Accepting it on the strength of being signed would leave the old credential live
		// on every store, which is what moving off it was for.
		$this->set_forced_signed_requests( false );
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$request = new WP_REST_Request( 'GET', '/payments/woopay/session' );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_granted_for_a_signed_request() {
		$this->set_forced_signed_requests();
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		// Nothing is attested here. A signature is what WooPay sends while it is told to
		// keep signing for this store, and the route has to keep answering it or that
		// rollback does not work.
		$request = new WP_REST_Request( 'GET', '/payments/woopay/session' );

		$this->assertTrue( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_granted_for_an_attested_email() {
		$request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

		$this->assertTrue( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_granted_for_a_guest_envelope_naming_no_email() {
		$request = $this->attested_request( $this->build_envelope() );

		// A guest shopper has no account to name, so the envelope carries no email. It
		// still proves WooPay composed the request, which is what this route asks for.
		$this->assertTrue( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_granted_for_a_form_encoded_body() {
		$request = new WP_REST_Request( 'POST', '/payments/woopay/session' );
		$request->set_body_params( [ WooPay_Session::ATTESTATION_PARAM => $this->build_envelope( 'shopper@example.com' ) ] );

		$this->assertTrue( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_an_unauthenticated_request() {
		$request = new WP_REST_Request( 'POST', '/payments/woopay/session' );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_a_cart_token_only_request() {
		$_SERVER['HTTP_CART_TOKEN'] = WooPay_Store_Api_Token::init()->get_cart_token();

		$request = new WP_REST_Request( 'POST', '/payments/woopay/session' );

		// A Cart-Token authorizes proxied Store API traffic, but never this route: any
		// visitor can obtain one for their own cart, so it establishes too little here.
		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_an_envelope_sent_in_the_query_string() {
		$request = new WP_REST_Request( 'POST', '/payments/woopay/session' );
		$request->set_query_params( [ WooPay_Session::ATTESTATION_PARAM => $this->build_envelope( 'shopper@example.com' ) ] );

		// The envelope travels in a POST body so it stays out of access logs, browser
		// history and Referer headers — a property the sender provides and the receiver
		// would hand straight back by reading the query string too. It is this store's own
		// access log that would record valid envelopes. WooPay only ever POSTs, so nothing
		// legitimate is turned away here.
		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_an_envelope_under_the_old_parameter() {
		$request = $this->json_request( [ 'encrypted_data' => $this->build_envelope( 'shopper@example.com' ) ] );

		// `encrypted_data` is an older exchange that get_user_email() reads, with a
		// different payload and different rules. Giving the attestation its own name is
		// what stops one being mistaken for the other.
		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_an_envelope_sealed_with_the_wrong_key() {
		$request = $this->attested_request( $this->build_envelope( 'shopper@example.com', null, 'not.the.blog.token' ) );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_an_envelope_sealed_with_the_undifferentiated_blog_token() {
		// The bare blog token seals other exchanges. This route takes only an envelope
		// sealed under the attestation key, so none of those can stand in for one.
		$request = $this->attested_request( $this->build_envelope( 'shopper@example.com', null, self::BLOG_TOKEN ) );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_a_stale_envelope() {
		$request = $this->attested_request( $this->build_envelope( 'shopper@example.com', time() - 3600 ) );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_for_a_replayed_envelope() {
		$request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

		$this->assertTrue( $this->controller->check_permission( $request ) );

		// The body keeps the envelope out of logs and history, but not out of anything
		// that saw the request itself. Once delivered it has to be worthless to replay.
		$this->reset_resolved_attestations();

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	/**
	 * @dataProvider provider_other_spellings_of_one_envelope
	 *
	 * @param callable $respell Rewrites the `hash` field as another spelling of itself.
	 */
	public function test_permission_is_denied_for_a_replay_spelled_differently( callable $respell ) {
		$envelope = $this->build_envelope( 'shopper@example.com' );

		$request = $this->attested_request( $envelope );

		$this->assertTrue( $this->controller->check_permission( $request ) );

		$this->reset_resolved_attestations();

		// One sealed envelope has several spellings that all verify, so single use has to
		// recognise them as the same envelope -- otherwise replaying costs only a rewrite.
		$replayed         = $envelope;
		$replayed['hash'] = $respell( $envelope['hash'] );

		$this->assertNotSame( $envelope['hash'], $replayed['hash'], 'The spelling under test changed nothing.' );

		$request = $this->attested_request( $replayed );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function provider_other_spellings_of_one_envelope() {
		return [
			'padding dropped'     => [ fn( $hash ) => rtrim( $hash, '=' ) ],
			'whitespace inserted' => [ fn( $hash ) => substr( $hash, 0, 8 ) . ' ' . substr( $hash, 8 ) ],
		];
	}

	public function test_permission_is_denied_for_an_envelope_whose_hash_is_not_base64() {
		$envelope         = $this->build_envelope( 'shopper@example.com' );
		$envelope['hash'] = 'not base64 at all!';

		$request = $this->attested_request( $envelope );

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	public function test_permission_is_denied_when_the_user_agent_is_not_woopay() {
		$request = $this->attested_request( $this->build_envelope( 'shopper@example.com' ) );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

		$this->assertFalse( $this->controller->check_permission( $request ) );
	}

	/**
	 * Builds a POST to the session route carrying the envelope in a JSON body.
	 *
	 * @param array $envelope The sealed envelope.
	 *
	 * @return WP_REST_Request
	 */
	private function attested_request( array $envelope ): WP_REST_Request {
		return $this->json_request( [ WooPay_Session::ATTESTATION_PARAM => $envelope ] );
	}

	/**
	 * Builds a POST to the session route with the given JSON body.
	 *
	 * @param array $body The body, before encoding.
	 *
	 * @return WP_REST_Request
	 */
	private function json_request( array $body ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/payments/woopay/session' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $body ) );

		return $request;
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
	 * Seals an envelope the way WooPay does, so these tests fail if the two ends drift.
	 *
	 * Note the shape `decrypt_signed_data()` expects is not the one `encrypt_and_sign_data()`
	 * produces — the two directions are separate protocols. This mirrors the decrypt side.
	 *
	 * @param string|null $email     The email to attest to, or null for a guest shopper.
	 * @param int|null    $timestamp Envelope timestamp. Defaults to now.
	 * @param string|null $key       Key to seal with. Defaults to the attestation key, which
	 *                               is the only one WooPay seals an attestation with.
	 *
	 * @return array The base64-encoded envelope.
	 */
	private function build_envelope( ?string $email = null, ?int $timestamp = null, ?string $key = null ): array {
		$key     = $key ?? WooPay_Utilities::derive_key_for( WooPay_Utilities::ATTESTATION_KEY_PURPOSE );
		$payload = [ 'timestamp' => $timestamp ?? time() ];

		if ( null !== $email ) {
			$payload['user_email'] = $email;
		}

		$payload = wp_json_encode( $payload );

		$iv         = openssl_random_pseudo_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
		$ciphertext = openssl_encrypt( $payload, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );

		return [
			'data' => base64_encode( $ciphertext ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'iv'   => base64_encode( $iv ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
			'hash' => base64_encode( hash_hmac( 'sha256', $iv . $ciphertext, $key ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		];
	}
}
