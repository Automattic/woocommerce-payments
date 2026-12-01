<?php
/**
 * Class WC_Payment_Gateway_WCPay_Subscriptions_Trait_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\Constants\Intent_Status;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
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
		$order = new WC_Order();
		$order->set_payment_method( 'bacs' );

		$payment_token = new WC_Payment_Token_CC();
		$payment_token->set_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID );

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
		$order = new WC_Order();
		$order->set_payment_method( 'bacs' );

		$payment_token = new WC_Payment_Token_WCPay_Amazon_Pay();
		$payment_token->set_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . AmazonPayDefinition::get_id() );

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
						'gateway_id' => 'woocommerce_payments_amazon_pay',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_payment_method_calls
			);
			$this->assertSame(
				[
					[
						'order'      => $order,
						'gateway_id' => 'woocommerce_payments_amazon_pay',
					],
				],
				WC_Subscriptions_Change_Payment_Gateway::$update_all_calls
			);
			$this->assertSame( [ 'Payment method updated for all your current subscriptions.' ], array_column( wc_get_notices( 'success' ), 'notice' ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	public function test_amazon_pay_subscription_hooks_charge_the_renewal_and_update_the_subscription() {
		$amazon_pay_gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . AmazonPayDefinition::get_id();
		$customer_id           = self::factory()->user->create( [ 'role' => 'customer' ] );
		$token                 = WC_Helper_Token::create_amazon_pay_token( 'pm_amazon_renewal', $customer_id );

		$renewal_order = new WC_Order();
		$renewal_order->set_customer_id( $customer_id );
		$renewal_order->set_payment_method( $amazon_pay_gateway_id );
		$renewal_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$renewal_order->set_total( '12.34' );
		$renewal_order->save();
		$renewal_order->add_payment_token( $token );
		WC_Payments::get_order_service()->set_customer_id_for_order( $renewal_order, 'cus_amazon_renewal' );

		$subscription = new WC_Order();
		$subscription->set_customer_id( $customer_id );
		$subscription->set_payment_method( $amazon_pay_gateway_id );
		$subscription->save();
		WC_Payments::get_order_service()->set_customer_id_for_order( $subscription, 'cus_previous_amazon' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )->method( 'set_amount' )->with( 1234 )->willReturn( $request );
		$request->expects( $this->once() )->method( 'set_currency_code' )->with( 'usd' )->willReturn( $request );
		$request->expects( $this->once() )->method( 'set_payment_method' )->with( 'pm_amazon_renewal' );
		$request->expects( $this->once() )->method( 'set_customer' )->with( 'cus_amazon_renewal' );
		$request->expects( $this->once() )->method( 'set_off_session' )->with( true );
		$request->expects( $this->once() )->method( 'format_response' )->willReturn(
			WC_Helper_Intention::create_intention(
				[
					'id'                   => 'pi_amazon_renewal',
					'amount'               => 1234,
					'status'               => Intent_Status::REQUIRES_ACTION,
					'customer_id'          => 'cus_amazon_renewal',
					'payment_method_id'    => 'pm_amazon_renewal',
					'payment_method_types' => [ 'amazon_pay' ],
				],
				false
			)
		);

		do_action( 'woocommerce_scheduled_subscription_payment_' . $amazon_pay_gateway_id, $renewal_order->get_total(), $renewal_order ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$saved_renewal = new WC_Order( $renewal_order->get_id() );
		$this->assertSame( 'pi_amazon_renewal', WC_Payments::get_order_service()->get_intent_id_for_order( $saved_renewal ) );
		$this->assertSame( 'failed', $saved_renewal->get_status() );

		do_action( 'woocommerce_subscription_failing_payment_method_updated_' . $amazon_pay_gateway_id, $subscription, $saved_renewal ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$saved_subscription = new WC_Order( $subscription->get_id() );
		$this->assertSame( [ $token->get_id() ], array_map( 'intval', $saved_subscription->get_payment_tokens() ) );
		$this->assertSame( 'cus_amazon_renewal', WC_Payments::get_order_service()->get_customer_id_for_order( $saved_subscription ) );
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
