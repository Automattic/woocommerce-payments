<?php
/**
 * Class WC_Payments_Subscription_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Mode;
use WCPay\Core\Mode;
use WCPay\Exceptions\Subscription_Mode_Mismatch_Exception;

/**
 * WC_Payments_Subscription_Service_Test unit tests.
 */
class WC_Payments_Subscription_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * Subscription meta key used to store WCPay subscription's ID.
	 *
	 * @const string
	 */
	const SUBSCRIPTION_ID_META_KEY = '_wcpay_subscription_id';

	/**
	 * Subscription meta key used to store WCPay subscription item's ID.
	 *
	 * @const string
	 */
	const SUBSCRIPTION_ITEM_ID_META_KEY = '_wcpay_subscription_item_id';

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock WC_Payments_Product_Service.
	 *
	 * @var WC_Payments_Product_Service|MockObject
	 */
	private $mock_product_service;

	/**
	 * Mock WC_Payments_Invoice_Service.
	 *
	 * @var WC_Payments_Invoice_Service|MockObject
	 */
	private $mock_invoice_service;

	/**
	 * Mock WC_Payments_Subscription_Service
	 *
	 * @var WC_Payments_Subscription_Service
	 */
	private $subscription_service;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client       = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_customer_service = $this->createMock( WC_Payments_Customer_Service::class );
		$this->mock_product_service  = $this->createMock( WC_Payments_Product_Service::class );
		$this->mock_invoice_service  = $this->createMock( WC_Payments_Invoice_Service::class );

		$this->subscription_service = new WC_Payments_Subscription_Service( $this->mock_api_client, $this->mock_customer_service, $this->mock_product_service, $this->mock_invoice_service );
	}

	public function tear_down() {
		global $theorder;

		// Reset the global function stubs and global state so they cannot leak into other tests.
		WC_Subscriptions::set_wcs_get_subscriptions_for_order( null );
		WC_Subscriptions::set_wcs_is_subscription( null );
		$theorder = null;

		parent::tear_down();
	}

	/**
	 * Mock get_period static method.
	 *
	 * @param string $period Subscription period.
	 */
	private function mock_get_period( $period ) {
		WC_Subscriptions_Product::set_period( $period );
	}

	/**
	 * Mock get_interval static method.
	 *
	 * @param int $interval Subscription interval.
	 */
	private function mock_get_interval( $interval ) {
		WC_Subscriptions_Product::set_interval( $interval );
	}

	/**
	 * Test WC_Payments_Subscription_Service->get_wcpay_subscription().
	 */
	public function test_get_wcpay_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_subscription_id_12345';

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_subscription' )
			->with( $mock_wcpay_subscription_id )
			->willReturn( [ 'subscription_id' => $mock_wcpay_subscription_id ] );

		// Check subscription that isn't a WCPay Subscription.
		$this->assertEquals( $this->subscription_service->get_wcpay_subscription( $mock_subscription ), false );

		// set WCPay Subscription ID.
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );
		$this->assertEquals( $this->subscription_service->get_wcpay_subscription( $mock_subscription ), [ 'subscription_id' => $mock_wcpay_subscription_id ] );
	}

	/**
	 * Test WC_Payments_Subscription_Service->create_subscription()
	 */
	public function test_create_subscription() {
		$mock_subscription_product = new WC_Subscriptions_Product();
		$this->mock_get_period( 'month' );
		$this->mock_get_interval( 1 );
		$mock_subscription_product->set_props(
			[
				'regular_price' => 10,
				'price'         => 10,
			]
		);

		$mock_subscription_product->save();
		$mock_order         = WC_Helper_Order::create_order( 1, 50, $mock_subscription_product );
		$mock_line_item     = array_values( $mock_order->get_items() )[0];
		$mock_shipping_item = array_values( $mock_order->get_items( 'shipping' ) )[0];
		$mock_subscription  = new WC_Subscription();
		$mock_subscription->set_parent( $mock_order );
		$mock_subscription->set_props( [ 'payment_method' => WC_Payment_Gateway_WCPay::GATEWAY_ID ] );
		$mock_wcpay_product_id           = 'wcpay_prod_test123';
		$mock_wcpay_subscription_id      = 'wcpay_subscription_test12345';
		$mock_wcpay_subscription_item_id = 'wcpay_subscription_item_test12345';
		$mock_subscription_data          = [
			'customer' => '1',
			'items'    => [
				[
					'quantity'   => 4,
					'metadata'   => [
						'wc_item_id' => $mock_line_item->get_id(),
					],
					'price_data' => [
						'currency'            => 'USD',
						'product'             => $mock_wcpay_product_id,
						'unit_amount_decimal' => 1000.0,
						'recurring'           => [
							'interval'       => 'month',
							'interval_count' => 1,
						],
					],
				],
				[
					'price_data' => [
						'product'             => $mock_wcpay_product_id,
						'currency'            => 'USD',
						'unit_amount_decimal' => 1000.0,
						'recurring'           => [
							'interval'       => 'month',
							'interval_count' => 1,
						],
					],
					'metadata'   => [
						'wc_item_id' => $mock_shipping_item->get_id(),
						'method'     => $mock_shipping_item->get_name(),
					],
				],
			],
			'metadata' => [
				'subscription_source' => 'woo_subscriptions',
			],
		];

		$this->assertNotEquals( $mock_subscription->get_meta( self::SUBSCRIPTION_ID_META_KEY ), $mock_wcpay_subscription_id );

		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_for_order' )
			->with( $mock_subscription )
			->willReturn( $mock_subscription_data['customer'] );

		$this->mock_product_service->expects( $this->once() )
			->method( 'get_wcpay_product_id_for_item' )
			->willReturn( $mock_wcpay_product_id );

		$this->mock_product_service->expects( $this->once() )
			->method( 'get_or_create_wcpay_product_id' )
			->willReturn( $mock_wcpay_product_id );

		$this->mock_product_service->method( 'is_valid_billing_cycle' )->willReturn( true );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_subscription' )
			->with( $mock_subscription_data )
			->willReturn(
				[
					'id'             => $mock_wcpay_subscription_id,
					'latest_invoice' => 'mock_wcpay_invoice_id',
					'items'          => [
						'data' => [
							[
								'id'       => $mock_wcpay_subscription_item_id,
								'metadata' => [
									'wc_item_id' => $mock_line_item->get_id(),
								],
							],
							[
								'id'       => $mock_wcpay_subscription_item_id,
								'metadata' => [
									'wc_item_id' => $mock_shipping_item->get_id(),
								],
							],
						],
					],
				]
			);

		$this->subscription_service->create_subscription( $mock_subscription );

		// check the subscription was created and the create_subscription() correctly stored the wcpay subscription ID on the subscription.
		$this->assertEquals( $mock_subscription->get_meta( self::SUBSCRIPTION_ID_META_KEY ), $mock_wcpay_subscription_id );

		// check whether create_subscription() correctly stored the wcpay subscription item IDs on the subscription items.
		foreach ( $mock_order->get_items( 'line_item', 'shipping' ) as $item ) {
			$this->assertEquals( $item->get_meta( self::SUBSCRIPTION_ITEM_ID_META_KEY ), $mock_wcpay_subscription_item_id );
		}
	}

	/**
	 * Test WC_Payments_Subscription_Service->create_subscription_for_manual_renewal()
	 */
	public function test_create_subscription_for_manual_renewal() {
		$mock_subscription_product = new WC_Subscriptions_Product();
		$mock_subscription_product->set_props(
			[
				'regular_price' => 10,
				'price'         => 10,
			]
		);
		$mock_subscription_product->save();

		$mock_order        = WC_Helper_Order::create_order( 1, 50, $mock_subscription_product );
		$mock_subscription = new WC_Subscription();

		$mock_subscription->set_requires_manual_renewal( true );
		$mock_subscription->set_parent( $mock_order );
		$mock_subscription->set_props( [ 'payment_method' => WC_Payment_Gateway_WCPay::GATEWAY_ID ] );
		$mock_subscription->payment_tokens = [ uniqid( 'pm_' ) ];

		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order(
			function ( $_unused_id ) use ( $mock_subscription ) {
				return [ '1' => $mock_subscription ];
			}
		);

		$this->mock_product_service->method( 'is_valid_billing_cycle' )->willReturn( true );

		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_for_order' )
			->with( $mock_subscription )
			->willReturn( 'wcpay_cus_test123' );

		$this->mock_product_service->expects( $this->once() )
			->method( 'get_wcpay_product_id_for_item' )
			->willReturn( 'wcpay_prod_test123' );

		$this->mock_product_service->expects( $this->once() )
			->method( 'get_or_create_wcpay_product_id' )
			->willReturn( 'wcpay_prod_test123' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_subscription' )
			->willReturn(
				[
					'id'             => 'wcpay_sub_test123',
					'items'          => [
						'data' => [],
					],
					'latest_invoice' => 'wcpay_in_test123',
				]
			);

		$this->subscription_service->create_subscription_for_manual_renewal( $mock_order->get_id() );
	}

	/**
	 * Test WC_Payments_Subscription_Service->create_subscription_for_manual_renewal() run on existing WCPay subscription.
	 */
	public function test_create_subscription_for_manual_renewal_on_existing_wcpay_subscription() {
		$mock_order        = WC_Helper_Order::create_order();
		$mock_subscription = new WC_Subscription();
		$mock_subscription->set_requires_manual_renewal( true );
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );
		$mock_subscription->set_parent( $mock_order );

		WC_Subscriptions::set_wcs_get_subscriptions_for_renewal_order(
			function ( $_unused_id ) use ( $mock_subscription ) {
				return [ '1' => $mock_subscription ];
			}
		);

		$this->mock_customer_service->expects( $this->never() )
			->method( 'get_customer_id_for_order' );

		$this->mock_product_service->expects( $this->never() )
			->method( 'get_wcpay_price_id' );

		$this->mock_product_service->expects( $this->never() )
			->method( 'get_wcpay_product_id_for_item' );

		$this->mock_api_client->expects( $this->never() )
			->method( 'create_subscription' );

		$this->subscription_service->create_subscription_for_manual_renewal( $mock_order->get_id() );
	}

	/**
	 * Test WC_Payments_Subscription_Service->cancel_subscription()
	 */
	public function test_cancel_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_canceled_test12345';

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->mock_api_client->expects( $this->once() )
			->method( 'cancel_subscription' )
			->with( $mock_wcpay_subscription_id )
			->willReturn( [ 'id' => $mock_wcpay_subscription_id ] );

		$this->subscription_service->cancel_subscription( $mock_subscription );
	}

	/**
	 * Test WC_Payments_Subscription_Service->suspend_subscription()
	 */
	public function test_suspend_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_suspended_test12345';
		$input_data                 = [ 'pause_collection' => [ 'behavior' => 'void' ] ];

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );
		$mock_subscription->payment_method = 'woocommerce_payments';

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, $input_data )
			->willReturn( [ 'id' => $mock_wcpay_subscription_id ] );

		$this->subscription_service->suspend_subscription( $mock_subscription );
	}

	/**
	 * Test WC_Payments_Subscription_Service->reactivate_subscription()
	 */
	public function test_reactivate_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_activated_test12345';
		$input_data                 = [
			'cancel_at_period_end' => 'false',
			'pause_collection'     => '',
		];

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, $input_data )
			->willReturn( [ 'id' => $mock_wcpay_subscription_id ] );

		$this->subscription_service->reactivate_subscription( $mock_subscription );
	}

	/**
	 * Test WC_Payments_Subscription_Service->set_pending_cancel_for_subscription()
	 */
	public function test_set_pending_cancel_for_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_pending_canceled_test12345';
		$input_data                 = [ 'cancel_at_period_end' => 'true' ];

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, $input_data )
			->willReturn( [ 'id' => $mock_wcpay_subscription_id ] );

		$this->subscription_service->set_pending_cancel_for_subscription( $mock_subscription );
	}

	/**
	 * Test WC_Payments_Subscription_Service->update_wcpay_subscription_payment_method()
	 */
	public function test_update_wcpay_subscription_payment_method() {
		$mock_order                 = WC_Helper_Order::create_order();
		$subscription               = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_subscription_test12345';
		$mock_wcpay_token_id        = 'wcpay_test_token1234';
		$token                      = WC_Helper_Token::create_token( $mock_wcpay_token_id, 1 );
		$subscription->set_parent( $mock_order );

		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $_unused_id ) use ( $subscription ) {
				return $subscription;
			}
		);

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, [ 'default_payment_method' => $mock_wcpay_token_id ] )
			->willReturn( [ 'id' => $mock_wcpay_subscription_id ] );

		$this->subscription_service->update_wcpay_subscription_payment_method( 1, $token->get_id(), $token );
	}

	/**
	 * Test WC_Payments_Subscription_Service->prepare_wcpay_subscription_data()
	 */
	public function test_prepare_wcpay_subscription_data() {
		$mock_wcpay_customer_id       = 'wcpay_prepare_cus12345';
		$mock_subscription            = new WC_Subscription();
		$mock_subscription->trial_end = 0;
		$mock_subscription_product    = new WC_Subscriptions_Product();
		$this->mock_get_period( 'month' );
		$this->mock_get_interval( 1 );
		$mock_subscription_product->set_props(
			[
				'regular_price' => 10,
				'price'         => 10,
			]
		);
		$mock_subscription_product->save();
		$mock_order         = WC_Helper_Order::create_order( 1, 50, $mock_subscription_product );
		$mock_line_item     = array_values( $mock_order->get_items() )[0];
		$mock_shipping_item = array_values( $mock_order->get_items( 'shipping' ) )[0];
		$mock_coupon_item   = new WC_Order_Item_Coupon();
		$mock_coupon_item->set_props(
			[
				'code'     => 'test_coupon',
				'discount' => 5,
			]
		);
		$mock_order->add_item( $mock_coupon_item );
		$mock_tax_item = new WC_Order_Item_Tax();
		$mock_tax_item->set_props(
			[
				'rate_id'            => 1,
				'tax_total'          => 5,
				'shipping_tax_total' => 3,
				'rate_code'          => 'tax',
				'label'              => 'tax',
				'compound'           => false,
				'rate_percent'       => 10,
			]
		);
		$mock_order->add_item( $mock_tax_item );

		$mock_subscription->set_parent( $mock_order );

		update_user_option( 1, WC_Payments_Customer_Service::WCPAY_LIVE_CUSTOMER_ID_OPTION, $mock_wcpay_customer_id );

		$this->mock_product_service->expects( $this->exactly( 2 ) )
			->method( 'get_wcpay_product_id_for_item' )
			->willReturnOnConsecutiveCalls( 'wcpay_prod_test123', 'wcpay_prod_test456' );

		$expected_result = [
			'customer'  => $mock_wcpay_customer_id,
			'discounts' => [
				[
					'amount_off' => 500,
					'currency'   => 'USD',
					'duration'   => 'once',
					'name'       => 'Coupon - test_coupon',
				],
			],
			'items'     => [
				[
					'metadata'   => [
						'wc_item_id' => $mock_line_item->get_id(),
					],
					'quantity'   => 4,
					'price_data' => [
						'currency'            => 'USD',
						'product'             => '',
						'unit_amount_decimal' => 1000.0,
						'recurring'           => [
							'interval'       => 'month',
							'interval_count' => 1,
						],
					],
				],
				[
					'price_data' => [
						'product'             => 'wcpay_prod_test123',
						'currency'            => 'USD',
						'unit_amount_decimal' => 1000.0,
						'recurring'           => [
							'interval'       => 'month',
							'interval_count' => 1,
						],
					],
					'metadata'   => [
						'wc_item_id' => $mock_shipping_item->get_id(),
						'method'     => $mock_shipping_item->get_name(),
					],
				],
				[
					'price_data' => [
						'product'             => 'wcpay_prod_test456',
						'currency'            => 'USD',
						'unit_amount_decimal' => 800.0,
						'recurring'           => [
							'interval'       => 'month',
							'interval_count' => 1,
						],
					],
					'metadata'   => [
						'wc_item_id'  => $mock_tax_item->get_id(),
						'rate'        => $mock_tax_item->get_rate_percent(),
						'is_compound' => 'no',
						'wc_rate_id'  => $mock_tax_item->get_rate_id(),
						'code'        => $mock_tax_item->get_rate_code(),
					],
				],
			],
		];

		$actual_result = PHPUnit_Utils::call_method(
			$this->subscription_service,
			'prepare_wcpay_subscription_data',
			[ $mock_wcpay_customer_id, $mock_subscription ]
		);

		$this->assertEquals( $expected_result, $actual_result );
	}

	public function test_zero_quantity_item_is_kept_with_a_zero_unit_amount() {
		$mock_order = WC_Helper_Order::create_order();
		array_values( $mock_order->get_items() )[0]->set_quantity( 0 );
		$mock_subscription = new WC_Subscription();
		$mock_subscription->set_parent( $mock_order );

		$recurring_items = $this->subscription_service->get_recurring_item_data_for_subscription( $mock_subscription );

		$this->assertSame( 0, $recurring_items[0]['quantity'] );
		$this->assertSame( 0.0, $recurring_items[0]['price_data']['unit_amount_decimal'] );
	}

	/**
	 * Test WC_Payments_Subscription_Service->update_subscription()
	 */
	public function test_update_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_update_subscription_test12345';

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );
		$mock_data = [ 'trial_end' => 0 ];

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, $mock_data )
			->willReturn( [ 'updated' => $mock_wcpay_subscription_id ] );

		$actual_result = PHPUnit_Utils::call_method(
			$this->subscription_service,
			'update_subscription',
			[ $mock_subscription, $mock_data ]
		);

		$this->assertEquals( [ 'updated' => $mock_wcpay_subscription_id ], $actual_result );
	}

	/**
	 * Test WC_Payments_Subscription_Service->set_trial_end_for_subscription()
	 */
	public function test_set_trial_end_for_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_set_trial12345';
		$mock_trial_end             = time();

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, [ 'trial_end' => $mock_trial_end ] )
			->willReturn( [ 'updated_trial_end' => $mock_trial_end ] );

		PHPUnit_Utils::call_method(
			$this->subscription_service,
			'set_trial_end_for_subscription',
			[ $mock_subscription, $mock_trial_end ]
		);
	}

	/**
	 * Test WC_Payments_Subscription_Service->set_trial_end_for_subscription() with empty trial end
	 */
	public function test_set_empty_trial_end_for_subscription() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_set_trial12345';
		$mock_trial_end             = 0;

		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_subscription' )
			->with( $mock_wcpay_subscription_id, [ 'trial_end' => 'now' ] );

		PHPUnit_Utils::call_method(
			$this->subscription_service,
			'set_trial_end_for_subscription',
			[ $mock_subscription, $mock_trial_end ]
		);
	}

	/**
	 * Test WC_Payments_Subscription_Service->maybe_attempt_payment_for_subscription()
	 */
	public function test_maybe_attempt_payment_for_subscription() {
		$mock_subscription       = new WC_Subscription();
		$mock_pending_invoice_id = 'wcpay_pending_invoice_idtest123';

		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service_Test::PENDING_INVOICE_ID_KEY, $mock_pending_invoice_id );
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_123' );
		$mock_subscription->payment_method = 'woocommerce_payments';
		$mock_subscription->save();

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_subscription ) {
				return true;
			}
		);

		$this->mock_api_client->method( 'get_subscription' )
			->willReturn( [ 'default_payment_method' => 'pm_new_card' ] );
		$this->mock_api_client->expects( $this->once() )
			->method( 'charge_invoice' )
			->with( $mock_pending_invoice_id )
			->willReturn( [ 'invoice_paid' ] );

		PHPUnit_Utils::call_method(
			$this->subscription_service,
			'maybe_attempt_payment_for_subscription',
			[ $mock_subscription, WC_Helper_Token::create_token( 'pm_new_card' ) ]
		);
	}

	/**
	 * Paying the invoice charges the remote default, so an unsynced default must not be charged.
	 *
	 * @testWith [true]
	 *           [false]
	 */
	public function test_maybe_attempt_payment_for_subscription_does_not_charge_without_the_new_remote_default( bool $read_fails ) {
		$mock_subscription = new WC_Subscription();
		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, 'in_pending' );
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_123' );
		$mock_subscription->payment_method = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$mock_subscription->save();

		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );

		$get_subscription = $this->mock_api_client->method( 'get_subscription' );
		if ( $read_fails ) {
			$get_subscription->willThrowException( new \WCPay\Exceptions\API_Exception( 'Server error.', 'server_error', 500 ) );
		} else {
			$get_subscription->willReturn( [ 'default_payment_method' => 'pm_old_card' ] );
		}
		$this->mock_api_client->expects( $this->never() )->method( 'charge_invoice' );

		$this->expectExceptionMessage( 'Your payment method was updated, but we could not retry the renewal payment. Please try again.' );
		$this->subscription_service->maybe_attempt_payment_for_subscription( $mock_subscription, WC_Helper_Token::create_token( 'pm_new_card' ) );
	}

	/**
	 * Keeps the successful token without completing an order the paid invoice does not match.
	 *
	 * @dataProvider provider_invoice_payments_that_cannot_complete_order
	 *
	 * @param array $response The paid invoice response.
	 */
	public function test_maybe_attempt_payment_for_subscription_does_not_complete_order_without_matching_invoice( array $response ) {
		$mock_subscription       = new WC_Subscription();
		$mock_pending_invoice_id = 'wcpay_pending_invoice_idtest123';

		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY, $mock_pending_invoice_id );
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_123' );
		$mock_subscription->payment_method = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$mock_subscription->save();

		$mock_renewal_order = WC_Helper_Order::create_order( 1, 50 );
		$mock_renewal_order->update_meta_data( WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, $mock_pending_invoice_id );
		$mock_renewal_order->save();
		$new_token = WC_Helper_Token::create_token( 'pm_new_card' );

		$invoice_service      = new WC_Payments_Invoice_Service( $this->mock_api_client, $this->createMock( WC_Payments_Order_Service::class ) );
		$subscription_service = new WC_Payments_Subscription_Service( $this->mock_api_client, $this->mock_customer_service, $this->mock_product_service, $invoice_service );

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_subscription ) {
				return true;
			}
		);

		$this->mock_api_client->method( 'get_subscription' )
			->willReturn( [ 'default_payment_method' => 'pm_new_card' ] );
		$this->mock_api_client->expects( $this->once() )
			->method( 'charge_invoice' )
			->with( 'wcpay_pending_invoice_idtest123' )
			->willReturn( $response );

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();

		try {
			$subscription_service->maybe_attempt_payment_for_subscription( $mock_subscription, $new_token );

			$stored_order = wc_get_order( $mock_renewal_order->get_id() );
			$this->assertSame( 'pending', $stored_order->get_status() );
			$this->assertFalse( $stored_order->is_paid() );
			$this->assertSame( [ $new_token->get_id() ], $stored_order->get_payment_tokens() );
			$this->assertSame( '', $mock_subscription->get_meta( '_wcpay_pending_invoice_id', true ) );
			$this->assertSame( [], wc_get_notices( 'success' ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * Paid invoices that cannot establish whether the 50 USD order is covered.
	 *
	 * @return array
	 */
	public function provider_invoice_payments_that_cannot_complete_order(): array {
		return [
			'amount below order total' => [
				[
					'status'      => 'paid',
					'amount_paid' => 1000,
					'currency'    => 'usd',
				],
			],
			'missing amount'           => [
				[
					'status'   => 'paid',
					'currency' => 'usd',
				],
			],
			'missing currency'         => [
				[
					'status'      => 'paid',
					'amount_paid' => 5000,
				],
			],
			'missing both fields'      => [ [ 'status' => 'paid' ] ],
		];
	}

	/**
	 * Test WC_Payments_Subscription_Service->maybe_attempt_payment_for_subscription() completes the
	 * order when the invoice collected the order total.
	 */
	public function test_maybe_attempt_payment_for_subscription_completes_order_when_amount_matches() {
		$mock_subscription       = new WC_Subscription();
		$mock_pending_invoice_id = 'wcpay_pending_invoice_idtest123';

		$mock_subscription->update_meta_data( WC_Payments_Invoice_Service_Test::PENDING_INVOICE_ID_KEY, $mock_pending_invoice_id );
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_123' );
		$mock_subscription->payment_method = 'woocommerce_payments';
		$mock_subscription->save();

		$mock_renewal_order = WC_Helper_Order::create_order( 1, 50 );
		$mock_renewal_order->update_meta_data( WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, $mock_pending_invoice_id );
		$mock_renewal_order->save();

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_subscription ) {
				return true;
			}
		);

		$this->mock_api_client->method( 'get_subscription' )
			->willReturn( [ 'default_payment_method' => 'pm_new_card' ] );
		$this->mock_api_client->expects( $this->once() )
			->method( 'charge_invoice' )
			->with( $mock_pending_invoice_id )
			->willReturn(
				[
					'status'      => 'paid',
					'amount_paid' => 5000,
					'currency'    => 'usd',
				]
			);

		PHPUnit_Utils::call_method(
			$this->subscription_service,
			'maybe_attempt_payment_for_subscription',
			[ $mock_subscription, WC_Helper_Token::create_token( 'pm_new_card' ) ]
		);

		$stored_order = wc_get_order( $mock_renewal_order->get_id() );
		$this->assertSame( 'processing', $stored_order->get_status() );
		$this->assertTrue( $stored_order->is_paid() );
	}

	/**
	 * Test WC_Payments_Subscription_Service->prevent_wcpay_subscription_changes()
	 */
	public function test_prevent_wcpay_subscription_changes() {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_prevent_changes12345';

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'random_feature', $mock_subscription ) );

		$mock_subscription->payment_method = 'woocommerce_payments';
		$mock_subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->assertFalse( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'random_feature', $mock_subscription ) );

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( false, 'subscriptions', $mock_subscription ) );
		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'subscriptions', $mock_subscription ) );

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( false, 'gateway_scheduled_payments', $mock_subscription ) );
		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'gateway_scheduled_payments', $mock_subscription ) );

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( false, 'subscriptions', $mock_subscription ) );
		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'subscriptions', $mock_subscription ) );

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( false, 'subscription_suspension', $mock_subscription ) );
		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'subscription_suspension', $mock_subscription ) );

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( false, 'subscription_reactivation', $mock_subscription ) );
		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'subscription_reactivation', $mock_subscription ) );

		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( false, 'subscription_cancellation', $mock_subscription ) );
		$this->assertTrue( $this->subscription_service->prevent_wcpay_subscription_changes( true, 'subscription_cancellation', $mock_subscription ) );
	}

	/**
	 * Test WC_Payments_Subscription_Service->has_delayed_payment()
	 */
	public function test_has_delayed_payment() {
		$mock_subscription = new WC_Subscription();
		$order             = WC_Helper_Order::create_order();

		$mock_subscription->set_parent( $order );
		$mock_subscription->trial_end = 0;

		$this->assertFalse( WC_Payments_Subscription_Service::has_delayed_payment( $mock_subscription ) );

		$mock_subscription->trial_end = time() + 1000;

		$this->assertTrue( WC_Payments_Subscription_Service::has_delayed_payment( $mock_subscription ) );
	}

	/**
	 * Test WC_Payments_Subscription_Service->prevent_wcpay_manual_renewal()
	 */
	public function test_prevent_wcpay_manual_renewal() {
		global $theorder;

		$theorder                 = new WC_Subscription();
		$theorder->payment_method = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$theorder->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'wcpay_subscription_id_12345' );
		$theorder->save();

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);

		$actions = [
			'wcs_create_pending_parent'  => 'Create pending parent order',
			'wcs_create_pending_renewal' => 'Create pending renewal order',
			'wcs_process_renewal'        => 'Process renewal',
			'unrelated_action'           => 'Unrelated action',
		];

		$result = $this->subscription_service->prevent_wcpay_manual_renewal( $actions );

		$this->assertSame( [ 'unrelated_action' => 'Unrelated action' ], $result );
	}

	/**
	 * Test WC_Payments_Subscription_Service->prevent_wcpay_manual_renewal() when a third party has made
	 * wcs_is_subscription() return true for an object that isn't actually a WC_Subscription instance.
	 */
	public function test_prevent_wcpay_manual_renewal_with_non_subscription_theorder() {
		global $theorder;

		// $theorder is a plain WC_Order here, not a WC_Subscription, even though wcs_is_subscription()
		// below is stubbed to claim otherwise - this can happen with third-party filters/plugins.
		$theorder = WC_Helper_Order::create_order();

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);

		$actions = [
			'wcs_create_pending_parent'  => 'Create pending parent order',
			'wcs_create_pending_renewal' => 'Create pending renewal order',
			'wcs_process_renewal'        => 'Process renewal',
		];

		$result = $this->subscription_service->prevent_wcpay_manual_renewal( $actions );

		$this->assertSame( $actions, $result );
	}

	/**
	 * Test WC_Payments_Subscription_Service->show_wcpay_subscription_id() when a third party has made
	 * wcs_is_subscription() return true for an object that isn't actually a WC_Subscription instance.
	 */
	public function test_show_wcpay_subscription_id_with_non_subscription_order() {
		// A plain WC_Order, even though wcs_is_subscription() below is stubbed to claim otherwise.
		$order = WC_Helper_Order::create_order();

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);

		$this->expectOutputString( '' );

		$this->subscription_service->show_wcpay_subscription_id( $order );
	}

	/**
	 * Test WC_Payments_Subscription_Service->get_wcpay_subscription_id()
	 */
	public function test_get_wcpay_subscription_id() {
		$subscription               = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_subscription_test111';

		$this->assertEquals( '', WC_Payments_Subscription_Service::get_wcpay_subscription_id( $subscription ) );

		$subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, $mock_wcpay_subscription_id );

		$this->assertEquals( $mock_wcpay_subscription_id, WC_Payments_Subscription_Service::get_wcpay_subscription_id( $subscription ) );
	}

	/**
	 * Test WC_Payments_Subscription_Service->set_wcpay_subscription_id()
	 */
	public function test_set_wcpay_subscription_id() {
		$subscription                 = new WC_Subscription();
		$mock_wcpay_subscription_id_1 = 'wcpay_subscription_test1';
		$mock_wcpay_subscription_id_2 = 'wcpay_subscription_test2';

		// Test a subscription with no WCPay subscription ID is set.
		$this->assertNotEquals( $mock_wcpay_subscription_id_1, $subscription->get_meta( self::SUBSCRIPTION_ID_META_KEY ) );

		PHPUnit_Utils::call_method(
			$this->subscription_service,
			'set_wcpay_subscription_id',
			[ $subscription, $mock_wcpay_subscription_id_1 ]
		);

		$this->assertEquals( $mock_wcpay_subscription_id_1, $subscription->get_meta( self::SUBSCRIPTION_ID_META_KEY ) );

		// Test overriding an existing WCPay Subscription ID.
		PHPUnit_Utils::call_method(
			$this->subscription_service,
			'set_wcpay_subscription_id',
			[ $subscription, $mock_wcpay_subscription_id_2 ]
		);

		$this->assertEquals( $mock_wcpay_subscription_id_2, $subscription->get_meta( self::SUBSCRIPTION_ID_META_KEY ) );
	}

	/**
	 * Test WC_Payments_Subscription_Service->is_wcpay_subscription().
	 */
	public function test_is_wcpay_subscription() {
		$subscription = new WC_Subscription();
		$this->assertFalse( WC_Payments_Subscription_Service::is_wcpay_subscription( $subscription ) );

		$subscription->payment_method = 'woocommerce_payments';
		$this->assertFalse( WC_Payments_Subscription_Service::is_wcpay_subscription( $subscription ) );

		$subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'test_is_wcpay_subscription' );

		$this->assertTrue( WC_Payments_Subscription_Service::is_wcpay_subscription( $subscription ) );
	}

	/**
	 * An order whose subscription is billed through Stripe Billing.
	 */
	public function test_is_wcpay_subscription_order_with_stripe_billed_subscription() {
		$subscription                 = new WC_Subscription();
		$subscription->payment_method = 'woocommerce_payments';
		$subscription->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_test123' );

		$this->mock_wcs_get_subscriptions_for_order( [ $subscription ] );

		$this->assertTrue( WC_Payments_Subscription_Service::is_wcpay_subscription_order( WC_Helper_Order::create_order() ) );
	}

	/**
	 * A tokenised subscription renews on-site, so its order must not be treated as
	 * Stripe-billed even though the store may have the Stripe Billing feature enabled.
	 */
	public function test_is_wcpay_subscription_order_with_tokenised_subscription() {
		$subscription                 = new WC_Subscription();
		$subscription->payment_method = 'woocommerce_payments';
		// No _wcpay_subscription_id: never created in Stripe Billing.

		$this->mock_wcs_get_subscriptions_for_order( [ $subscription ] );

		$this->assertFalse( WC_Payments_Subscription_Service::is_wcpay_subscription_order( WC_Helper_Order::create_order() ) );
	}

	/**
	 * Mixed relations: any Stripe-billed subscription is enough, matching
	 * is_wcpay_subscription_renewal_order() in the subscriptions gateway trait.
	 */
	public function test_is_wcpay_subscription_order_with_mixed_subscriptions() {
		$tokenised                 = new WC_Subscription();
		$tokenised->payment_method = 'woocommerce_payments';

		$stripe_billed                 = new WC_Subscription();
		$stripe_billed->payment_method = 'woocommerce_payments';
		$stripe_billed->update_meta_data( self::SUBSCRIPTION_ID_META_KEY, 'sub_test456' );

		$this->mock_wcs_get_subscriptions_for_order( [ $tokenised, $stripe_billed ] );

		$this->assertTrue( WC_Payments_Subscription_Service::is_wcpay_subscription_order( WC_Helper_Order::create_order() ) );
	}

	/**
	 * An order with no related subscriptions is never Stripe-billed.
	 */
	public function test_is_wcpay_subscription_order_without_subscriptions() {
		$this->mock_wcs_get_subscriptions_for_order( [] );

		$this->assertFalse( WC_Payments_Subscription_Service::is_wcpay_subscription_order( WC_Helper_Order::create_order() ) );
	}

	/**
	 * Stubs wcs_get_subscriptions_for_order() for the duration of a test.
	 *
	 * @param array $subscriptions Subscriptions the stub should return.
	 */
	private function mock_wcs_get_subscriptions_for_order( array $subscriptions ) {
		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			function ( $_unused_order, $_unused_args = [] ) use ( $subscriptions ) {
				return $subscriptions;
			}
		);
	}

	/**
	 * Test WC_Payments_Subscription_Service->update_dates_to_match_wcpay_subscription().
	 */
	public function test_update_dates_to_match_wcpay_subscription() {
		$subscription      = new WC_Subscription();
		$next_payment_time = time() + 10000;
		$wcpay_dates       = [ 'current_period_end' => $next_payment_time ];

		$this->subscription_service->update_dates_to_match_wcpay_subscription( $wcpay_dates, $subscription );

		$this->assertEquals( $next_payment_time, $subscription->get_time( 'next_payment' ) );
	}

	/**
	 * Test WC_Payments_Subscription_Service::format_item_price_data().
	 */
	public function test_format_item_price_data() {
		$expected = [
			'currency'            => 'USD',
			'product'             => '',
			'unit_amount_decimal' => 1033.33,
		];

		$actual = WC_Payments_Subscription_Service::format_item_price_data( Currency_Code::UNITED_STATES_DOLLAR, '', 10.3333 );

		$this->assertEquals( $expected, $actual );
	}

	public function provider_check_wcpay_mode_for_subscription_matching_modes(): array {
		return [
			'test subscription in test mode' => [ Order_Mode::TEST, true ],
			'live subscription in live mode' => [ Order_Mode::PRODUCTION, false ],
		];
	}

	/**
	 * Test WC_Payments_Subscription_Service->check_wcpay_mode_for_subscription() when the modes match.
	 *
	 * @dataProvider provider_check_wcpay_mode_for_subscription_matching_modes
	 *
	 * @param string $subscription_mode Mode stored on the parent order.
	 * @param bool   $is_test_mode      Whether WooPayments runs in test mode.
	 */
	public function test_check_wcpay_mode_for_subscription_returns_items_when_modes_match( string $subscription_mode, bool $is_test_mode ) {
		$mock_order        = WC_Helper_Order::create_order();
		$mock_subscription = new WC_Subscription();
		$mock_subscription->set_parent( $mock_order );
		$mock_order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, $subscription_mode );

		$is_test_mode ? WC_Payments::mode()->test() : WC_Payments::mode()->live();

		$items  = [ 'item1', 'item2' ];
		$result = $this->subscription_service->check_wcpay_mode_for_subscription( $items, $mock_order, $mock_subscription );
		$this->assertEquals( [ 'item1', 'item2' ], $result );
	}

	public function provider_check_wcpay_mode_for_subscription_mismatched_modes(): array {
		return [
			'test subscription in live mode' => [
				Order_Mode::TEST,
				false,
				'Subscription was made when WooPayments was in the test mode and cannot be renewed in the live mode.',
			],
			'live subscription in test mode' => [
				Order_Mode::PRODUCTION,
				true,
				'Subscription was made when WooPayments was in the live mode and cannot be renewed in the test mode.',
			],
		];
	}

	/**
	 * Test WC_Payments_Subscription_Service->check_wcpay_mode_for_subscription() when the modes differ.
	 *
	 * @dataProvider provider_check_wcpay_mode_for_subscription_mismatched_modes
	 *
	 * @param string $subscription_mode Mode stored on the parent order.
	 * @param bool   $is_test_mode      Whether WooPayments runs in test mode.
	 * @param string $expected_message  Expected exception message.
	 */
	public function test_check_wcpay_mode_for_subscription_throws_when_modes_differ( string $subscription_mode, bool $is_test_mode, string $expected_message ) {
		$mock_order        = WC_Helper_Order::create_order();
		$mock_subscription = new WC_Subscription();
		$mock_subscription->set_parent( $mock_order );
		$mock_order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, $subscription_mode );

		$is_test_mode ? WC_Payments::mode()->test() : WC_Payments::mode()->live();

		$this->expectException( Subscription_Mode_Mismatch_Exception::class );
		$this->expectExceptionMessage( $expected_message );
		$this->subscription_service->check_wcpay_mode_for_subscription( [ 'item1', 'item2' ], $mock_order, $mock_subscription );
	}
}
