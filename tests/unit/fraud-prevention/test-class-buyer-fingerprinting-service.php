<?php
/**
 * Class Buyer_Fingerprinting_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Country_Code;
use WCPay\Fraud_Prevention\Buyer_Fingerprinting_Service;

/**
 * Buyer_Fingerprinting_Service_Test unit tests.
 */
class Buyer_Fingerprinting_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * The service under test.
	 *
	 * @var Buyer_Fingerprinting_Service
	 */
	private $buyer_fingerprinting_service;

	public function set_up() {
		parent::set_up();

		$this->buyer_fingerprinting_service = new Buyer_Fingerprinting_Service();

		// Pin strict mode so existing coverage holds; proxy-aware tests override this filter.
		add_filter( 'wcpay_fraud_prevention_proxy_support', '__return_false' );
	}

	public function tear_down() {
		remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );

		parent::tear_down();
	}

	public function test_it_hashes_using_sha512() {
		$result = $this->buyer_fingerprinting_service->hash_data_for_fraud_prevention( 'test_string' );

		$this->assertSame( '9cbd73facddd854bd7f34709152c50b0f07a39fbe40c69a566332742fae4aef205587ae18b3ab2441aa63a81571789d181f1aed46e752fa6fc9b86cefd10a4ca', $result );
	}

	public function test_it_hashes_order_info() {
		$original_server = $_SERVER;
		$geolocate       = static function () {
			return Country_Code::UNITED_KINGDOM;
		};
		add_filter( 'woocommerce_geolocate_ip', $geolocate );

		try {
			unset( $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
			$_SERVER['REMOTE_ADDR'] = '192.0.2.40';

			$order_hashes = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'abc123' );
			$this->assertSame(
				[
					'fraud_prevention_data_shopper_ip_hash' => 'a7915d5937d619cff2f6b0f7b0f63cbd22c3452f0eb329935d9867d57583992850a4c8960c033eb5dec73ebd30b6afbd9f19c0fabaf45e9c47e80456441c862f',
					'fraud_prevention_data_shopper_ua_hash' => 'abc123',
					'fraud_prevention_data_ip_country' => 'GB',
				],
				$order_hashes
			);
		} finally {
			$_SERVER = $original_server;
			remove_filter( 'woocommerce_geolocate_ip', $geolocate );
		}
	}

	/**
	 * @dataProvider order_context_provider
	 */
	public function test_request_order_identifiers_do_not_supply_item_count( $context, $cart_quantity ) {
		global $wp;
		$original_cart       = WC()->cart;
		$original_query_vars = $wp->query_vars;
		$original_post       = $_POST;
		$order               = WC_Helper_Order::create_order( 0 );
		try {
			$cart = $this->createMock( WC_Cart::class );
			$cart->method( 'get_cart_contents_count' )->willReturn( $cart_quantity );
			WC()->cart = $cart;
			unset( $wp->query_vars['order-pay'], $_POST['wcpay_order_id'] );
			if ( 'query' === $context ) {
				$wp->query_vars['order-pay'] = $order->get_id();
			} else {
				$_POST['wcpay_order_id'] = $order->get_id();
			}

			$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'test-fingerprint' );
			$this->assertArrayNotHasKey( 'fraud_prevention_data_cart_contents', $data );
		} finally {
			WC()->cart      = $original_cart;
			$wp->query_vars = $original_query_vars;
			$_POST          = $original_post;
			$order->delete( true );
		}
	}

	public function order_context_provider() {
		return [
			'query ID with nonempty cart' => [ 'query', 1 ],
			'query ID with empty cart'    => [ 'query', 0 ],
			'POST ID with nonempty cart'  => [ 'post', 1 ],
			'POST ID with empty cart'     => [ 'post', 0 ],
		];
	}

	public function test_item_count_is_omitted_without_order_context() {
		global $wp;
		$original_cart       = WC()->cart;
		$original_query_vars = $wp->query_vars;
		$original_post       = $_POST;
		try {
			unset( $wp->query_vars['order-pay'], $_POST['wcpay_order_id'] );
			$cart = $this->createMock( WC_Cart::class );
			$cart->expects( $this->never() )->method( 'get_cart_contents_count' );
			WC()->cart = $cart;

			$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'test-fingerprint' );
			$this->assertArrayNotHasKey( 'fraud_prevention_data_cart_contents', $data );
		} finally {
			WC()->cart      = $original_cart;
			$wp->query_vars = $original_query_vars;
			$_POST          = $original_post;
		}
	}

	public function test_explicit_order_quantity_does_not_read_cart() {
		$original_cart = WC()->cart;
		$order         = WC_Helper_Order::create_order( 0 );
		try {
			$cart = $this->createMock( WC_Cart::class );
			$cart->expects( $this->never() )->method( 'get_cart_contents_count' );
			WC()->cart = $cart;

			$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'test-fingerprint', $order );
			$this->assertSame( 4, $data['fraud_prevention_data_cart_contents'] );
		} finally {
			WC()->cart = $original_cart;
			$order->delete( true );
		}
	}

	/**
	 * @dataProvider proxy_header_provider
	 */
	public function test_proxy_request_headers_do_not_change_ip_hash_or_country( string $header, string $value ) {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
				$header              => $value,
			],
			function () {
				$geolocated_countries = [];
				add_filter(
					'woocommerce_geolocate_ip',
					function ( $country, $ip_address ) use ( &$geolocated_countries ) {
						$geolocated_countries[] = $ip_address;
						return Country_Code::UNITED_STATES;
					},
					10,
					2
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertSame( hash( 'sha512', '198.51.100.20', false ), $data['fraud_prevention_data_shopper_ip_hash'] );
				$this->assertSame( Country_Code::UNITED_STATES, $data['fraud_prevention_data_ip_country'] );
				$this->assertSame( [ '198.51.100.20' ], $geolocated_countries );
			}
		);
	}

	public function proxy_header_provider() {
		return [
			'CF-IPCountry'    => [ 'HTTP_CF_IPCOUNTRY', 'DE' ],
			'X-Country-Code'  => [ 'HTTP_X_COUNTRY_CODE', 'DE' ],
			'X-Real-IP'       => [ 'HTTP_X_REAL_IP', '203.0.113.5' ],
			'X-Forwarded-For' => [ 'HTTP_X_FORWARDED_FOR', '203.0.113.5' ],
		];
	}

	/**
	 * @dataProvider server_country_variable_provider
	 */
	public function test_server_country_variables_are_respected( string $header ) {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
				$header              => 'fr',
			],
			function () {
				$geolocated = false;
				add_filter(
					'woocommerce_geolocate_ip',
					function () use ( &$geolocated ) {
						$geolocated = true;
						return Country_Code::UNITED_STATES;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertSame( Country_Code::FRANCE, $data['fraud_prevention_data_ip_country'] );
				$this->assertFalse( $geolocated, 'Geolocation lookup should be skipped when a server-set country variable is present.' );
			}
		);
	}

	public function server_country_variable_provider() {
		return [
			'MM_COUNTRY_CODE'    => [ 'MM_COUNTRY_CODE' ],
			'GEOIP_COUNTRY_CODE' => [ 'GEOIP_COUNTRY_CODE' ],
		];
	}

	public function test_country_is_omitted_when_remote_addr_missing_and_no_server_header() {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'          => null,
				'HTTP_X_REAL_IP'       => '203.0.113.5',
				'HTTP_X_FORWARDED_FOR' => '203.0.113.5',
				'HTTP_CF_IPCOUNTRY'    => 'DE',
				'MM_COUNTRY_CODE'      => null,
				'GEOIP_COUNTRY_CODE'   => null,
			],
			function () {
				$geolocated = false;
				add_filter(
					'woocommerce_geolocate_ip',
					function ( $country ) use ( &$geolocated ) {
						$geolocated = true;
						return $country;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertFalse( $geolocated, 'Geolocation should not run when REMOTE_ADDR is unset.' );
				$this->assertArrayNotHasKey( 'fraud_prevention_data_shopper_ip_hash', $data );
				$this->assertArrayNotHasKey( 'fraud_prevention_data_ip_country', $data );
			}
		);
	}

	public function test_invalid_remote_addr_is_discarded() {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => 'not-an-ip',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );

				$this->assertArrayNotHasKey( 'fraud_prevention_data_shopper_ip_hash', $data );
				$this->assertArrayNotHasKey( 'fraud_prevention_data_ip_country', $data );
			}
		);
	}

	public function test_geolocate_ip_keeps_api_fallback_but_not_store_ip_fallback() {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				$captured_args = null;
				add_filter(
					'woocommerce_geolocate_ip',
					function ( $country, $ip_address, $fallback, $api_fallback ) use ( &$captured_args ) {
						$captured_args = compact( 'ip_address', 'fallback', 'api_fallback' );
						return $country;
					},
					10,
					4
				);

				try {
					$this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertNotNull( $captured_args, 'woocommerce_geolocate_ip filter should fire.' );
				$this->assertFalse( $captured_args['fallback'], 'geolocate_ip $fallback must be false so the store IP is never used as a shopper fallback.' );
				$this->assertTrue( $captured_args['api_fallback'], 'geolocate_ip $api_fallback must be true so stores without MaxMind still get a country.' );
			}
		);
	}

	public function test_country_is_omitted_when_geolocation_returns_empty() {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				add_filter(
					'woocommerce_geolocate_ip',
					function () {
						return '';
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertArrayNotHasKey( 'fraud_prevention_data_ip_country', $data );
			}
		);
	}

	public function test_proxy_mode_discards_invalid_x_real_ip() {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'HTTP_X_REAL_IP'     => 'not-an-ip',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				add_filter( 'wcpay_fraud_prevention_proxy_support', '__return_true' );
				add_filter(
					'woocommerce_geolocate_ip',
					function () {
						return Country_Code::GERMANY;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
					remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );
				}

				$this->assertArrayNotHasKey( 'fraud_prevention_data_shopper_ip_hash', $data );
			}
		);
	}

	/**
	 * @dataProvider invalid_country_code_provider
	 */
	public function test_invalid_country_codes_are_discarded( string $returned_country ) {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () use ( $returned_country ) {
				add_filter(
					'woocommerce_geolocate_ip',
					function () use ( $returned_country ) {
						return $returned_country;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertArrayNotHasKey( 'fraud_prevention_data_ip_country', $data );
			}
		);
	}

	public function invalid_country_code_provider() {
		return [
			'three-letter code' => [ 'USA' ],
			'three-char mix'    => [ 'XX1' ],
			'single letter'     => [ 'U' ],
			'placeholder --'    => [ '--' ],
			'empty'             => [ '' ],
		];
	}

	/**
	 * @dataProvider normalizable_country_code_provider
	 */
	public function test_normalizable_country_codes_are_accepted( string $returned_country ) {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () use ( $returned_country ) {
				add_filter(
					'woocommerce_geolocate_ip',
					function () use ( $returned_country ) {
						return $returned_country;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertSame(
					strtoupper( trim( $returned_country ) ),
					$data['fraud_prevention_data_ip_country']
				);
			}
		);
	}

	public function normalizable_country_code_provider() {
		return [
			'lowercase code'     => [ 'us' ],
			'padded code'        => [ '  US  ' ],
			'mixed case'         => [ 'uS' ],
			'Tor T1'             => [ 'T1' ],
			'anonymous proxy A1' => [ 'A1' ],
			'satellite A2'       => [ 'A2' ],
			'regional AP'        => [ 'AP' ],
		];
	}

	/**
	 * @dataProvider server_variable_country_normalization_provider
	 */
	public function test_server_variable_countries_are_normalized( string $raw, string $expected ) {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => $raw,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () use ( $expected ) {
				$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );

				if ( '' === $expected ) {
					$this->assertArrayNotHasKey( 'fraud_prevention_data_ip_country', $data );
				} else {
					$this->assertSame( $expected, $data['fraud_prevention_data_ip_country'] );
				}
			}
		);
	}

	public function server_variable_country_normalization_provider() {
		return [
			'lowercase'      => [ 'fr', 'FR' ],
			'padded'         => [ '  DE  ', 'DE' ],
			'placeholder --' => [ '--', '' ],
			'three-letter'   => [ 'USA', '' ],
		];
	}

	/**
	 * @dataProvider shopper_ip_normalization_provider
	 */
	public function test_shopper_ip_is_normalized( string $header_name, string $raw, string $expected ) {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				$header_name         => $raw,
				'MM_COUNTRY_CODE'    => 'US',
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () use ( $expected ) {
				add_filter( 'wcpay_fraud_prevention_proxy_support', '__return_true' );

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );
				}

				$this->assertSame(
					hash( 'sha512', $expected, false ),
					$data['fraud_prevention_data_shopper_ip_hash']
				);
			}
		);
	}

	public function shopper_ip_normalization_provider() {
		return [
			'X-Real-IP with port'        => [ 'HTTP_X_REAL_IP', '203.0.113.5:443', '203.0.113.5' ],
			'X-Real-IP with comma list'  => [ 'HTTP_X_REAL_IP', '203.0.113.5, 10.0.0.1', '203.0.113.5' ],
			'X-Forwarded-For comma list' => [ 'HTTP_X_FORWARDED_FOR', '203.0.113.5, 10.0.0.1, 10.0.0.2', '203.0.113.5' ],
			'bracketed IPv6 with port'   => [ 'HTTP_X_REAL_IP', '[2001:db8::1]:8443', '2001:db8::1' ],
		];
	}

	/**
	 * @dataProvider proxy_header_country_provider
	 */
	public function test_proxy_mode_reads_country_from_server_headers( string $header, string $value ) {
		// Exercises WooCommerce's own get_country_code_from_headers() end-to-end, without
		// hooking woocommerce_geolocate_ip (which would short-circuit the header lookup).
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
				$header              => $value,
			],
			function () use ( $value ) {
				add_filter( 'wcpay_fraud_prevention_proxy_support', '__return_true' );

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );
				}

				$this->assertSame(
					strtoupper( $value ),
					$data['fraud_prevention_data_ip_country']
				);
			}
		);
	}

	public function proxy_header_country_provider() {
		return [
			'CF-IPCountry'   => [ 'HTTP_CF_IPCOUNTRY', 'US' ],
			'X-Country-Code' => [ 'HTTP_X_COUNTRY_CODE', 'FR' ],
		];
	}

	public function test_proxy_mode_falls_through_to_cleaned_ip_when_headers_empty() {
		// No country header is set; the proxy branch returns empty and falls through to
		// geolocate the cleaned shopper IP via the single API-backed lookup.
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'HTTP_X_REAL_IP'     => '203.0.113.5:443',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				add_filter( 'wcpay_fraud_prevention_proxy_support', '__return_true' );

				$geolocated_ips = [];
				add_filter(
					'woocommerce_geolocate_ip',
					function ( $country, $ip_address, $fallback, $api_fallback ) use ( &$geolocated_ips ) {
						$geolocated_ips[] = [
							'ip'           => $ip_address,
							'api_fallback' => $api_fallback,
						];
						// Return a country only when the lookup is given the cleaned IP.
						return '203.0.113.5' === $ip_address ? Country_Code::GERMANY : '';
					},
					10,
					4
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
					remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );
				}

				$this->assertSame( Country_Code::GERMANY, $data['fraud_prevention_data_ip_country'] );
				$this->assertCount( 2, $geolocated_ips, 'Expected one header-only call and one cleaned-IP call.' );
				$this->assertSame( '', $geolocated_ips[0]['ip'] );
				$this->assertFalse(
					$geolocated_ips[0]['api_fallback'],
					'Header-only branch must not hit the WooCommerce geolocation API.'
				);
				$this->assertSame( '203.0.113.5', $geolocated_ips[1]['ip'] );
				$this->assertTrue(
					$geolocated_ips[1]['api_fallback'],
					'Fall-through must allow the API lookup so stores without MaxMind still resolve.'
				);
			}
		);
	}

	public function test_strict_mode_normalizes_remote_addr_comma_list() {
		// WooCommerce's proxy-aware lookup pre-splits REMOTE_ADDR lists, but the strict path
		// reads the raw value, so this exercises normalize_ip's own split.
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '203.0.113.5, 10.0.0.1',
				'MM_COUNTRY_CODE'    => 'US',
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );

				$this->assertSame(
					hash( 'sha512', '203.0.113.5', false ),
					$data['fraud_prevention_data_shopper_ip_hash']
				);
			}
		);
	}

	public function test_stored_option_no_runs_strict_lookup() {
		// Drop the setUp filter so the stored option alone decides the mode.
		remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );

		$gateway  = \WC_Payments::get_gateway();
		$original = $gateway->get_option( 'fraud_prevention_proxy_support' );
		$gateway->update_option( 'fraud_prevention_proxy_support', 'no' );

		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'HTTP_X_REAL_IP'     => '203.0.113.5',
				'HTTP_CF_IPCOUNTRY'  => 'DE',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () use ( $gateway, $original ) {
				add_filter(
					'woocommerce_geolocate_ip',
					function () {
						return 'US';
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
					$gateway->update_option( 'fraud_prevention_proxy_support', $original );
				}

				$this->assertSame( hash( 'sha512', '198.51.100.20', false ), $data['fraud_prevention_data_shopper_ip_hash'] );
				$this->assertSame( 'US', $data['fraud_prevention_data_ip_country'] );
			}
		);
	}

	public function test_proxy_support_filter_uses_proxy_aware_lookup() {
		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'HTTP_X_REAL_IP'     => '203.0.113.5',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				add_filter( 'wcpay_fraud_prevention_proxy_support', '__return_true' );
				add_filter(
					'woocommerce_geolocate_ip',
					function () {
						return Country_Code::GERMANY;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
					remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );
				}

				$this->assertSame( hash( 'sha512', '203.0.113.5', false ), $data['fraud_prevention_data_shopper_ip_hash'] );
				$this->assertSame( Country_Code::GERMANY, $data['fraud_prevention_data_ip_country'] );
			}
		);
	}

	public function test_default_without_filter_override_is_proxy_aware() {
		// Drop the setUp filter so the stored-option default (proxy-aware) decides.
		remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );

		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'HTTP_X_REAL_IP'     => '203.0.113.5',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				add_filter(
					'woocommerce_geolocate_ip',
					function () {
						return Country_Code::GERMANY;
					}
				);

				try {
					$data = $this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}

				$this->assertSame( hash( 'sha512', '203.0.113.5', false ), $data['fraud_prevention_data_shopper_ip_hash'] );
				$this->assertSame( Country_Code::GERMANY, $data['fraud_prevention_data_ip_country'] );
			}
		);
	}

	public function test_filter_receives_stored_option_as_its_default() {
		// Capture the default the service passes to the filter.
		remove_all_filters( 'wcpay_fraud_prevention_proxy_support' );

		$captured_default = null;
		add_filter(
			'wcpay_fraud_prevention_proxy_support',
			function ( $filter_default ) use ( &$captured_default ) {
				$captured_default = $filter_default;
				return $filter_default;
			}
		);

		$this->with_server_vars(
			[
				'REMOTE_ADDR'        => '198.51.100.20',
				'MM_COUNTRY_CODE'    => null,
				'GEOIP_COUNTRY_CODE' => null,
			],
			function () {
				add_filter(
					'woocommerce_geolocate_ip',
					function () {
						return Country_Code::GERMANY;
					}
				);

				try {
					$this->buyer_fingerprinting_service->get_hashed_data_for_customer( 'fp' );
				} finally {
					remove_all_filters( 'woocommerce_geolocate_ip' );
				}
			}
		);

		// Pins the contract that the filter default comes from the stored option.
		// With no option saved in tests, that default is `true`.
		$this->assertTrue( $captured_default );
	}

	/**
	 * Replaces the named `$_SERVER` keys for the duration of the callback and restores the previous state.
	 *
	 * Pass `null` as the value to force the key to be unset.
	 *
	 * @param array    $overrides Map of $_SERVER keys to override. Null values unset the key.
	 * @param callable $callback  Test body.
	 */
	private function with_server_vars( array $overrides, callable $callback ) {
		$originals = [];
		foreach ( $overrides as $key => $value ) {
			$originals[ $key ] = array_key_exists( $key, $_SERVER ) ? $_SERVER[ $key ] : null;
			if ( null === $value ) {
				unset( $_SERVER[ $key ] );
			} else {
				$_SERVER[ $key ] = $value;
			}
		}

		try {
			$callback();
		} finally {
			foreach ( $originals as $key => $value ) {
				if ( null === $value ) {
					unset( $_SERVER[ $key ] );
				} else {
					$_SERVER[ $key ] = $value;
				}
			}
		}
	}
}
