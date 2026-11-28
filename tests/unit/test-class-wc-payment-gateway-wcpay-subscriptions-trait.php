<?php
/**
 * Class WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition;

/**
 * WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test unit tests.
 */
class WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test extends WCPAY_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay_Subscriptions_Trait|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_wcpay_subscriptions_trait;

	public function set_up() {
		parent::set_up();

		$this->mock_wcpay_subscriptions_trait = $this->getMockForTrait(
			WC_Payment_Gateway_WCPay_Subscriptions_Trait::class,
			[],
			'',
			true,
			true,
			true,
			[
				'is_subscriptions_enabled',
				'is_subscriptions_plugin_active',
			]
		);

		$this->mock_wcpay_subscriptions_trait->supports = [];
		$this->mock_wcpay_subscriptions_trait->id       = 'woocommerce_payments';
	}

	public function test_maybe_init_subscriptions_with_subscriptions_disabled() {
		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_enabled' )
			->willReturn( false );

		$this->mock_wcpay_subscriptions_trait->maybe_init_subscriptions();

		$expected = [];

		$this->assertSame( $expected, $this->mock_wcpay_subscriptions_trait->supports );
	}

	public function test_maybe_init_subscriptions_with_wcs_enabled() {
		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_enabled' )
			->willReturn( true );

		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_plugin_active' )
			->willReturn( true );

		$this->mock_wcpay_subscriptions_trait->maybe_init_subscriptions();

		$expected = [
			'multiple_subscriptions',
			'subscription_cancellation',
			'subscription_payment_method_change_admin',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change',
			'subscription_reactivation',
			'subscription_suspension',
			'subscriptions',
			'subscription_amount_changes',
			'subscription_date_changes',
		];

		$this->assertSame( $expected, $this->mock_wcpay_subscriptions_trait->supports );
	}

	public function test_maybe_init_subscriptions_with_stripe_billing_enabled() {
		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_enabled' )
			->willReturn( true );

		$this->mock_wcpay_subscriptions_trait
			->method( 'is_subscriptions_plugin_active' )
			->willReturn( false );

		update_option( '_wcpay_feature_stripe_billing', '1' );

		$this->mock_wcpay_subscriptions_trait->maybe_init_subscriptions();

		$expected = [
			'multiple_subscriptions',
			'subscription_cancellation',
			'subscription_payment_method_change_admin',
			'subscription_payment_method_change_customer',
			'subscription_payment_method_change',
			'subscription_reactivation',
			'subscription_suspension',
			'subscriptions',
			'gateway_scheduled_payments',
		];

		$this->assertSame( $expected, $this->mock_wcpay_subscriptions_trait->supports );

		delete_option( '_wcpay_feature_stripe_billing' );
	}

	public function test_maybe_update_subscription_payment_method_updates_single_subscription() {
		$order         = WC_Helper_Order::create_order();
		$payment_token = WC_Helper_Token::create_token( 'pm_mock' );

		$this->mock_wcpay_subscriptions_trait
			->method( 'get_payment_token' )
			->with( $order )
			->willReturn( $payment_token );

		WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls = [];
		WC_Subscriptions_Change_Payment_Gateway::$update_all_calls            = [];
		WC_Subscriptions_Change_Payment_Gateway::$will_update_all_return      = false;

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();

		try {
			$this->mock_wcpay_subscriptions_trait->maybe_update_subscription_payment_method( $order );

			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls
			);
			$this->assertSame( [], WC_Subscriptions_Change_Payment_Gateway::$update_all_calls );
			$this->assertSame( [ 'Payment method updated.' ], array_column( wc_get_notices( 'success' ), 'notice' ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	public function test_maybe_update_subscription_payment_method_updates_all_subscriptions() {
		$order         = WC_Helper_Order::create_order();
		$payment_token = WC_Helper_Token::create_token( 'pm_mock' );

		$this->mock_wcpay_subscriptions_trait
			->method( 'get_payment_token' )
			->with( $order )
			->willReturn( $payment_token );

		WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls = [];
		WC_Subscriptions_Change_Payment_Gateway::$update_all_calls            = [];
		WC_Subscriptions_Change_Payment_Gateway::$will_update_all_return      = true;
		WC_Subscriptions_Change_Payment_Gateway::$update_all_return           = true;

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();

		try {
			$this->mock_wcpay_subscriptions_trait->maybe_update_subscription_payment_method( $order );

			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls
			);
			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_all_calls
			);
			$this->assertSame( [ 'Payment method updated for all your current subscriptions.' ], array_column( wc_get_notices( 'success' ), 'notice' ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * Test that Amazon Pay subscription hooks are registered.
	 */
	public function test_amazon_pay_subscription_hooks_are_registered() {
		$amazon_pay_gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . AmazonPayDefinition::get_id();

		// Verify that the scheduled payment hook is registered for Amazon Pay gateway.
		$this->assertNotFalse(
			has_action( 'woocommerce_scheduled_subscription_payment_' . $amazon_pay_gateway_id ),
			'Amazon Pay scheduled subscription payment hook should be registered'
		);

		// Verify that the failing payment method hook is registered for Amazon Pay gateway.
		$this->assertNotFalse(
			has_action( 'woocommerce_subscription_failing_payment_method_updated_' . $amazon_pay_gateway_id ),
			'Amazon Pay failing payment method hook should be registered'
		);
	}

	public function test_is_changing_payment_method_for_subscription_is_true_for_a_subscription_object() {
		// With no change_payment_method in the query string, the decision must come from the object.
		unset( $_GET['change_payment_method'] );

		$subscription = new WC_Subscription();
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) use ( $subscription ) {
				return $order === $subscription;
			}
		);

		// A subscription handed to the gateway is always a payment method change.
		$this->assertTrue( $this->mock_wcpay_subscriptions_trait->is_changing_payment_method_for_subscription( $subscription ) );
		// With no order and no query arg, nothing marks it as a change-payment request.
		$this->assertFalse( $this->mock_wcpay_subscriptions_trait->is_changing_payment_method_for_subscription() );

		WC_Subscriptions::set_wcs_is_subscription( null );
	}
}
