<?php
/**
 * Class WC_Payments_DB_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_DB unit tests.
 */
class WC_Payments_DB_Test extends WCPAY_UnitTestCase {

	/**
	 * @var WC_Payments_DB
	 */
	private $wcpay_db;


	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->wcpay_db = new WC_Payments_DB();
	}

	public function test_get_orders_with_charge_id_from_charge_ids() {
		$existing_charge_ids = [
			'ch_1',
			'ch_2',
			'ch_3',
			'ch_4',
			'ch_5',
			'ch_6',
			'ch_7',
			'ch_8',
			'ch_9',
			'ch_10',
			'ch_11',
		];

		// Eleven matching orders cross the default ten-order query limit.
		$expected = [];
		foreach ( $existing_charge_ids as $charge_id ) {
			$order = new WC_Order();
			$order->update_meta_data( '_charge_id', $charge_id );
			$expected[ $charge_id ] = $order->save();
		}

		$unrequested = new WC_Order();
		$unrequested->update_meta_data( '_charge_id', 'ch_13' );
		$unrequested->save();

		$orders_with_charge_ids = $this->wcpay_db->orders_with_charge_id_from_charge_ids( array_merge( $existing_charge_ids, [ 'ch_12' ] ) );
		$this->assertCount( 11, $orders_with_charge_ids );
		$this->assertContainsOnly( 'array', $orders_with_charge_ids );

		$actual = [];
		foreach ( $orders_with_charge_ids as $result ) {
			$actual[ $result['charge_id'] ] = $result['order']->get_id();
		}
		ksort( $expected );
		ksort( $actual );

		$this->assertSame( $expected, $actual );
	}

	public function test_order_from_charge_id() {
		$charge_id = 'ch_123';
		$order     = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->save();

		$result = $this->wcpay_db->order_from_charge_id( $charge_id );
		$this->assertSame( $order->get_id(), $result->get_id() );
	}
	public function test_order_from_charge_id_will_return_false_if_value_is_empty() {
		$order = new WC_Order();
		$order->update_meta_data( '_charge_id', 'ch_123' );
		$order->save();

		$result = $this->wcpay_db->order_from_charge_id( '' );
		$this->assertFalse( $result );

		$result = $this->wcpay_db->order_from_charge_id( null );
		$this->assertFalse( $result );
	}
}
