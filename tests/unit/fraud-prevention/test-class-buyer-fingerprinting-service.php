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
}
