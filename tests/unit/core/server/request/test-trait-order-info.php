<?php
/**
 * Class Trait_Order_Info_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Core\Server\Request\Order_Info;

/**
 * WCPay\Core\Server\Order_Info unit tests.
 */
class Trait_Order_Info_Test extends WCPAY_UnitTestCase {
	use Order_Info;

	public function test_build_order_info() {
		$this->set_order_storage( false );
		$order = new WC_Order();
		$order->set_customer_id( 1 );
		$order_id = $order->save();

		$result = $this->build_order_info( $order );
		ksort( $result );

		$this->assertSame(
			[
				'customer_url'  => null,
				'id'            => $order_id,
				'number'        => (string) $order_id,
				'subscriptions' => [],
				'url'           => "http://example.org/wp-admin/post.php?post=$order_id&action=edit",
			],
			$result
		);
	}

	public function test_build_order_info_with_subscriptions() {
		$this->set_order_storage( false );
		$order = new WC_Order();
		$order->set_customer_id( 1 );
		$order_id              = $order->save();
		$subscription_id       = $order_id + 1;
		$edit_subscription_url = "http://example.org/wp-admin/post.php?post=$subscription_id&action=edit";
		$subscription          = new class() extends WC_Subscription {
			/** @var string */
			public $order_number = 'SUB-409';

			/** @var string */
			public $edit_order_url;
		};
		$subscription->set_parent( $order );
		$subscription->edit_order_url = $edit_subscription_url;

		$original_lookup = WC_Subscriptions::$wcs_get_subscriptions_for_order;
		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			static function ( WC_Order $requested_order ) use ( $order_id, $subscription ) {
				return $requested_order->get_id() === $order_id ? [ $subscription ] : [];
			}
		);

		try {
			$result = $this->build_order_info( $order );
		} finally {
			WC_Subscriptions::set_wcs_get_subscriptions_for_order( $original_lookup );
		}

		ksort( $result );
		$this->assertCount( 1, $result['subscriptions'] );
		ksort( $result['subscriptions'][0] );
		$this->assertSame(
			[
				'customer_url'  => null,
				'id'            => $order_id,
				'number'        => (string) $order_id,
				'subscriptions' => [
					[
						'number' => 'SUB-409',
						'url'    => $edit_subscription_url,
					],
				],
				'url'           => "http://example.org/wp-admin/post.php?post=$order_id&action=edit",
			],
			$result
		);
	}
}
