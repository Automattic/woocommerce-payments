<?php
/**
 * Class WC_Payments_Non_Reusable_Payment_Methods_Integration_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Tests conversion of a manual renewal after payment with a reusable method.
 */
class WC_Payments_Non_Reusable_Payment_Methods_Integration_Test extends WCPAY_UnitTestCase {

	public function test_reusable_payment_method_with_manual_subscription_converts_to_automatic() {
		$customer_id = 1;
		$token       = WC_Helper_Token::create_token( 'pm_renewal_card', $customer_id );
		$order       = new WC_Order();
		$order->set_customer_id( $customer_id );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->save();
		$order->add_payment_token( $token );

		$subscription = new WC_Subscription();
		$subscription->set_content( 'Subscription with manual renewals' );
		$subscription->set_customer_id( $customer_id );
		$subscription->set_last_order( $order );
		$subscription->set_requires_manual_renewal( true );
		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->update_meta_data( WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY, 'sub_manual_renewal' );
		$subscription->update_meta_data( WC_Payments_Invoice_Service::ORDER_INVOICE_ID_KEY, 'in_manual_renewal' );
		$subscription->save();

		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			static function ( $related_order, $args = [] ) use ( $order, $subscription ) {
				$relations = (array) ( $args['order_type'] ?? [] );
				if ( ! in_array( 'renewal', $relations, true ) && ! in_array( 'any', $relations, true ) ) {
					return [];
				}

				$id = $related_order instanceof WC_Order ? $related_order->get_id() : $related_order;
				if ( ( is_int( $id ) || is_string( $id ) ) && (string) $order->get_id() === ltrim( (string) $id, '0' ) ) {
					return [ $subscription ];
				}
				return [];
			}
		);

		/** @var WC_Payments_API_Client&\PHPUnit\Framework\MockObject\MockObject $api_client */
		$api_client = $this->createMock( WC_Payments_API_Client::class );
		$api_client->expects( $this->once() )
			->method( 'charge_invoice' )
			->with( 'in_manual_renewal', [ 'paid_out_of_band' => 'true' ] )
			->willReturn( [ 'status' => 'paid' ] );
		$invoice_service = new WC_Payments_Invoice_Service( $api_client, new WC_Payments_Order_Service( $api_client ) );

		$invoice_service->maybe_record_invoice_payment( $order->get_id() );

		$this->assertFalse( $subscription->is_manual() );
		$this->assertSame( 'woocommerce_payments', $subscription->get_payment_method() );
		$this->assertSame( [ $token->get_id() ], $subscription->get_payment_tokens() );
		$this->assertSame( 'sub_manual_renewal', get_post_meta( $subscription->get_id(), '_wcpay_subscription_id', true ) );
	}
}
