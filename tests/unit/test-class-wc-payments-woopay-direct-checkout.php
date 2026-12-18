<?php
/**
 * These tests make assertions against class WC_Payments_WooPay_Direct_Checkout.
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Checkout\Helpers\ReserveStock;
use WCPay\WooPay\WooPay_Utilities;

/**
 * WC_Payments_WooPay_Direct_Checkout_Test class.
 */
class WC_Payments_WooPay_Direct_Checkout_Test extends WCPAY_UnitTestCase {

	const OTHER_CART_HASH = 'a-different-cart-hash';
	const STOCK_QUANTITY  = 1;

	/**
	 * System under test.
	 *
	 * @var WC_Payments_WooPay_Direct_Checkout
	 */
	private $direct_checkout;

	/**
	 * Session entries before this fixture.
	 *
	 * @var array
	 */
	private $original_session_entries = [];

	public function set_up() {
		parent::set_up();

		// The filter only runs during checkout. Rather than define the global
		// WOOCOMMERCE_CHECKOUT constant (which cannot be undefined and would leak into other
		// test classes), stub is_checkout_request() to report a checkout request.
		$this->direct_checkout = $this->getMockBuilder( WC_Payments_WooPay_Direct_Checkout::class )
			->setConstructorArgs( [ $this->createMock( WooPay_Utilities::class ) ] )
			->onlyMethods( [ 'is_checkout_request' ] )
			->getMock();
		$this->direct_checkout->method( 'is_checkout_request' )->willReturn( true );

		$session = WC()->session;
		foreach ( [ 'store_api_draft_order', 'order_awaiting_payment' ] as $key ) {
			$this->original_session_entries[ $key ] = $session->get( $key );
			$session->set( $key, null );
		}
	}

	public function tear_down() {
		remove_filter( 'woocommerce_cart_hash', '__return_empty_string', 1000 );
		WC()->cart->empty_cart();
		WC()->session->set( 'store_api_draft_order', null );
		WC()->session->set( 'order_awaiting_payment', null );
		foreach ( $this->original_session_entries as $key => $value ) {
			WC()->session->set( $key, $value );
		}

		parent::tear_down();
	}

	/**
	 * A session pointing at a draft order that no longer exists must not fatal:
	 * the stale pointer is discarded and checkout falls through to normal order creation.
	 */
	public function test_stale_draft_order_id_is_discarded_without_fatal() {
		$non_existent_order_id = 999999999;
		WC()->session->set( 'store_api_draft_order', $non_existent_order_id );

		$result = $this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( 0, $result );
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );
		$this->assertNull( WC()->session->get( 'order_awaiting_payment' ) );
	}

	/**
	 * Under HPOS a reused post ID can make the stale pointer resolve to a non-order post
	 * (e.g. a media attachment). wc_get_order() returns false for such a post, and the
	 * instance check must keep checkout from fataling on set_status().
	 */
	public function test_draft_order_id_resolving_to_non_order_post_is_discarded_without_fatal() {
		$attachment_id = self::factory()->post->create( [ 'post_type' => 'attachment' ] );
		WC()->session->set( 'store_api_draft_order', $attachment_id );

		$result = $this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( 0, $result );
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );
		$this->assertNull( WC()->session->get( 'order_awaiting_payment' ) );
	}

	/**
	 * A valid draft order is still resumed: its status is set to pending and the session
	 * pointer is moved from store_api_draft_order to order_awaiting_payment.
	 */
	public function test_valid_draft_order_is_resumed() {
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$order = WC_Helper_Order::create_order();
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->set_status( 'checkout-draft' );
		$order->save();

		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		$result = $this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( 0, $result );
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );
		$this->assertEquals( $order->get_id(), WC()->session->get( 'order_awaiting_payment' ) );
	}

	/**
	 * A trashed order still resolves to a WC_Order, but is not a resumable draft, so it must be
	 * discarded rather than resumed. Guards against the "just trashed" case raised in review.
	 */
	public function test_trashed_order_is_discarded_and_not_resumed() {
		// A matching cart hash leaves the trashed status as the only reason to discard the order.
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$order = WC_Helper_Order::create_order();
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->set_status( 'checkout-draft' );
		$order->save();
		$order->get_data_store()->delete( $order, [ 'force_delete' => false ] ); // Trash, not force-delete.

		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		$result = $this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( 0, $result );
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );
		$this->assertNull( WC()->session->get( 'order_awaiting_payment' ) );
	}

	/**
	 * The Store API saves a draft before validating it, so a draft that doesn't match the cart may have been refused.
	 * WooCommerce creates a new order for this cart, and the draft must stay unpayable.
	 */
	public function test_draft_order_not_matching_cart_is_discarded_and_stays_draft() {
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$order = WC_Helper_Order::create_order();
		$order->set_cart_hash( self::OTHER_CART_HASH );
		$order->set_status( 'checkout-draft' );
		$order->save();

		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		$result = $this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( 0, $result );
		$this->assertSame( 'checkout-draft', wc_get_order( $order->get_id() )->get_status() );
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );
		$this->assertNull( WC()->session->get( 'order_awaiting_payment' ) );
	}

	public function test_draft_order_with_empty_cart_hash_is_discarded_when_cart_is_empty() {
		// Multi-currency adds the currency to the cart hash, so force the empty hash a store without it gets.
		add_filter( 'woocommerce_cart_hash', '__return_empty_string', 1000 );
		$this->assertSame( '', WC()->cart->get_cart_hash() );
		$order = WC_Helper_Order::create_order();
		$order->set_cart_hash( '' );
		$order->set_status( 'checkout-draft' );
		$order->save();

		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		$result = $this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( 0, $result );
		$this->assertSame( 'checkout-draft', wc_get_order( $order->get_id() )->get_status() );
		$this->assertNull( WC()->session->get( 'store_api_draft_order' ) );
		$this->assertNull( WC()->session->get( 'order_awaiting_payment' ) );
	}

	/**
	 * @dataProvider provider_orders_with_reserved_stock
	 */
	public function test_order_with_reserved_stock_is_resumed_or_discarded_by_cart_hash( string $status, bool $matches_cart, bool $expected_resumed, string $expected_status, int $expected_reserved ) {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( self::STOCK_QUANTITY );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id() );

		$order = wc_create_order();
		$order->add_product( $product, self::STOCK_QUANTITY );
		$order->calculate_totals();
		$order->set_cart_hash( $matches_cart ? WC()->cart->get_cart_hash() : self::OTHER_CART_HASH );
		$order->set_status( $status );
		$order->save();
		( new ReserveStock() )->reserve_stock_for_order( $order );
		$this->assertSame( self::STOCK_QUANTITY, ( new ReserveStock() )->get_reserved_stock( $product ) );

		WC()->session->set( 'store_api_draft_order', $order->get_id() );

		$this->direct_checkout->maybe_use_store_api_draft_order_id( 0 );

		$this->assertSame( $expected_status, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( $expected_resumed ? $order->get_id() : null, WC()->session->get( 'order_awaiting_payment' ) );
		$this->assertSame( $expected_reserved, ( new ReserveStock() )->get_reserved_stock( $product ) );
	}

	public function provider_orders_with_reserved_stock() {
		return [
			'draft matching the cart'   => [ 'checkout-draft', true, true, 'pending', 1 ],
			'draft not matching'        => [ 'checkout-draft', false, false, 'checkout-draft', 0 ],
			'pending matching the cart' => [ 'pending', true, true, 'pending', 1 ],
			'pending not matching'      => [ 'pending', false, false, 'pending', 1 ],
		];
	}
}
