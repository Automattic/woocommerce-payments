<?php
/**
 * Class Order_Fraud_And_Risk_Meta_Box_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Fraud_Meta_Box_Type;
use WCPay\Fraud_Prevention\Order_Fraud_And_Risk_Meta_Box;

/**
 * Fraud_Prevention_Service_Test unit tests.
 */
class Order_Fraud_And_Risk_Meta_Box_Test extends WCPAY_UnitTestCase {
	/**
	 * Order_Fraud_And_Risk_Meta_Box object.
	 *
	 * @var Order_Fraud_And_Risk_Meta_Box
	 */
	private $order_fraud_and_risk_meta_box;

	/**
	 * WC_Payments_Order_Service mock object.
	 *
	 * @var PHPUnit_Framework_MockObject_MockObject|WC_Payments_Order_Service
	 */
	private $mock_order_service;

	public function set_up() {
		parent::set_up();

		// Create the mock Order Service and the Fraud and Risk meta box objects.
		$this->mock_order_service            = $this->createMock( WC_Payments_Order_Service::class );
		$this->order_fraud_and_risk_meta_box = new Order_Fraud_And_Risk_Meta_Box( $this->mock_order_service );
	}

	public function test_registers_action_properly() {
		global $current_screen, $wp_meta_boxes;

		$screen_id       = wc_get_page_screen_id( 'shop-order' );
		$callback        = [ $this->order_fraud_and_risk_meta_box, 'maybe_add_meta_box' ];
		$incoming_boxes  = $wp_meta_boxes;
		$incoming_screen = $current_screen;

		try {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Require an explicit order screen.
			$current_screen = null;
			unset( $wp_meta_boxes[ $screen_id ] );
			$this->order_fraud_and_risk_meta_box->init_hooks();
			$this->assertNotFalse( has_action( 'add_meta_boxes', $callback ) );

			$callback();
			$this->assertSame(
				[ $this->order_fraud_and_risk_meta_box, 'display_order_fraud_and_risk_meta_box_message' ],
				$wp_meta_boxes[ $screen_id ]['side']['default']['wcpay-order-fraud-and-risk-meta-box']['callback'] ?? null
			);
		} finally {
			remove_action( 'add_meta_boxes', $callback );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the incoming boxes.
			$wp_meta_boxes = $incoming_boxes;
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the incoming screen.
			$current_screen = $incoming_screen;
		}
	}

	/**
	 * Save the order the admin renderer reloads.
	 *
	 * @param string $payment_method The stored payment method ID.
	 * @param string $payment_method_title The stored payment method title.
	 * @return WC_Order
	 */
	private function create_order( string $payment_method = 'woocommerce_payments', string $payment_method_title = '' ): WC_Order {
		$order = new WC_Order();
		$order->set_payment_method( $payment_method );
		$order->set_payment_method_title( $payment_method_title );
		$order->save();
		return $order;
	}

	/**
	 * @dataProvider display_order_fraud_and_risk_meta_box_message_provider
	 */
	public function test_display_order_fraud_and_risk_meta_box_message_with_provider( $meta_box_type, $expected_output ) {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( $meta_box_type );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( $expected_output ) );
	}

	public function display_order_fraud_and_risk_meta_box_message_provider() {
		return [
			'Fraud_Meta_Box_Type_ALLOW'            => [
				'meta_box_type'   => Fraud_Meta_Box_Type::ALLOW,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>',
			],
			'Fraud_Meta_Box_Type_PAYMENT_STARTED'  => [
				'meta_box_type'   => Fraud_Meta_Box_Type::PAYMENT_STARTED,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-review"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> No action taken</p><p>The payment for this order has not yet been passed to the fraud and risk filters to determine its outcome status.</p>',
			],
			'Fraud_Meta_Box_Type_REVIEW'           => [
				'meta_box_type'   => Fraud_Meta_Box_Type::REVIEW,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-review"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Held for review</p><p>The payment for this order was held for review by your risk filtering. You can review the details and determine whether to approve or block the payment.</p><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock&#038;status_is=review&#038;type_is=meta_box" target="_blank" rel="noopener noreferrer">Review payment</a></p>',
			],
			'Fraud_Meta_Box_Type_REVIEW_ALLOWED'   => [
				'meta_box_type'   => Fraud_Meta_Box_Type::REVIEW_ALLOWED,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> Approved</p><p>The payment for this order was held for review by your risk filtering and manually approved.</p>',
			],
			'Fraud_Meta_Box_Type_REVIEW_BLOCKED'   => [
				'meta_box_type'   => Fraud_Meta_Box_Type::REVIEW_BLOCKED,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-blocked"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-red.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Held for review</p><p>This transaction was held for review by your risk filters, and the charge was manually blocked after review.</p><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock" target="_blank" rel="noopener noreferrer">Review payment</a></p>',
			],
			'Fraud_Meta_Box_Type_REVIEW_EXPIRED'   => [
				'meta_box_type'   => Fraud_Meta_Box_Type::REVIEW_EXPIRED,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-review"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Held for review</p><p>The payment for this order was held for review by your risk filtering. The authorization for the charge appears to have expired.</p><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock" target="_blank" rel="noopener noreferrer">Review payment</a></p>',
			],
			'Fraud_Meta_Box_Type_REVIEW_FAILED'    => [
				'meta_box_type'   => Fraud_Meta_Box_Type::REVIEW_FAILED,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-review"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Held for review</p><p>The payment for this order was held for review by your risk filtering. The authorization for the charge appears to have failed.</p><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock" target="_blank" rel="noopener noreferrer">Review payment</a></p>',
			],
			'Fraud_Meta_Box_Type_TERMINAL_PAYMENT' => [
				'meta_box_type'   => Fraud_Meta_Box_Type::TERMINAL_PAYMENT,
				'expected_output' => '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order was done in person and has bypassed your risk filtering.</p>',
			],
		];
	}

	public function test_display_order_fraud_and_risk_meta_box_message_exits_if_no_order() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->never() )
			->method( 'get_intent_id_for_order' );

		$this->mock_order_service
			->expects( $this->never() )
			->method( 'get_charge_id_for_order' );

		$this->mock_order_service
			->expects( $this->never() )
			->method( 'get_fraud_meta_box_type_for_order' );

		$this->mock_order_service
			->expects( $this->never() )
			->method( 'get_charge_risk_level_for_order' );

		// Act: Call the method to display the meta box.
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( 'fake_order' );

		// Assert: Check to make sure the expected string has been output.
		$this->expectOutputString( '' );
	}

	public function test_display_order_fraud_and_risk_meta_box_message_block() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::BLOCK );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-blocked"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-red.svg', WCPAY_PLUGIN_FILE ) . '" alt="Red shield outline"> Blocked</p><p>The payment for this order was blocked by your risk filtering. There is no pending authorization, and the order can be cancelled to reduce any held stock.</p><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=' . $order->get_id() . '&#038;status_is=block&#038;type_is=meta_box" target="_blank" rel="noopener noreferrer">View more details</a></p>' ) );
	}

	public function test_display_order_fraud_and_risk_meta_box_message_block_with_ruleset_results() {
		// Arrange: Set the return results for the order service methods, including the stored ruleset results.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::BLOCK );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_ruleset_results_for_order' )
			->willReturn(
				[
					'international_ip_address' => 'block',
					'purchase_price_threshold' => 'block',
				]
			);

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string, including the fired risk filters, has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-blocked"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-red.svg', WCPAY_PLUGIN_FILE ) . '" alt="Red shield outline"> Blocked</p><p>The payment for this order was blocked by your risk filtering. There is no pending authorization, and the order can be cancelled to reduce any held stock.</p><p>Triggered risk filters:</p><ul class="wcpay-fraud-risk-triggered-filters"><li>Block if the country resolved from customer IP is not listed in your selling countries</li><li>Block if the purchase price is not in your defined range</li></ul><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=' . $order->get_id() . '&#038;status_is=block&#038;type_is=meta_box" target="_blank" rel="noopener noreferrer">View more details</a></p>' ) );
	}

	public function test_display_order_fraud_and_risk_meta_box_message_review_with_ruleset_results() {
		// Arrange: Set the return results for the order service methods, including the stored ruleset results.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::REVIEW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_ruleset_results_for_order' )
			->willReturn( [ 'order_items_threshold' => 'review' ] );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string, including the fired risk filter, has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-review"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Held for review</p><p>The payment for this order was held for review by your risk filtering. You can review the details and determine whether to approve or block the payment.</p><p>Triggered risk filters:</p><ul class="wcpay-fraud-risk-triggered-filters"><li>Place in review if the items count is not in your defined range</li></ul><p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock&#038;status_is=review&#038;type_is=meta_box" target="_blank" rel="noopener noreferrer">Review payment</a></p>' ) );
	}

	/**
	 * Simulates different possibilities for when legacy or split UPE are used and the method is not a card.
	 *
	 * @dataProvider display_order_fraud_and_risk_meta_box_message_not_card_provider
	 */
	public function test_display_order_fraud_and_risk_meta_box_message_not_card_with_provider( $payment_method_id, $payment_method_title, $expected_output ) {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::NOT_CARD );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order( $payment_method_id, $payment_method_title );
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( $expected_output, false ) );
	}

	public function display_order_fraud_and_risk_meta_box_message_not_card_provider() {
		return [
			'simulate legacy UPE Popular payment methods' => [
				'payment_method_id'    => 'woocommerce_payments',
				'payment_method_title' => 'Popular payment methods',
				'expected_output'      => '<p>Risk filtering is only available for orders processed using credit cards with WooPayments.</p><p><a href="https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/?status_is=fraud-meta-box-not-wcpay-learn-more" target="_blank" rel="noopener noreferrer">Learn more</a></p>',
			],
			'simulate legacy UPE Bancontact'              => [
				'payment_method_id'    => 'woocommerce_payments',
				'payment_method_title' => 'Bancontact',
				'expected_output'      => '<p>Risk filtering is only available for orders processed using credit cards with WooPayments. This order was processed with Bancontact.</p><p><a href="https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/?status_is=fraud-meta-box-not-wcpay-learn-more" target="_blank" rel="noopener noreferrer">Learn more</a></p>',
			],
			'simulate split UPE Bancontact'               => [
				'payment_method_id'    => 'woocommerce_payments_bancontact',
				'payment_method_title' => 'Bancontact',
				'expected_output'      => '<p>Risk filtering is only available for orders processed using credit cards with WooPayments. This order was processed with Bancontact.</p><p><a href="https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/?status_is=fraud-meta-box-not-wcpay-learn-more" target="_blank" rel="noopener noreferrer">Learn more</a></p>',
			],
		];
	}

	public function test_display_order_fraud_and_risk_meta_box_message_not_wcpay() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order( 'bacs', 'Direct bank transfer' );
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( '<p>Risk filtering is only available for orders processed using credit cards with WooPayments. This order was processed with Direct bank transfer.</p><p><a href="https://woocommerce.com/document/woopayments/fraud-and-disputes/fraud-protection/?status_is=fraud-meta-box-not-wcpay-learn-more" target="_blank" rel="noopener noreferrer">Learn more</a></p>', false ) );
	}

	public function test_display_order_fraud_and_risk_meta_box_message_default() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( '' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$this->expectOutputString( $this->compose_fraud_and_risk_actions_block( '<p>Risk filtering through WooPayments was not found on this order, it may have been created while filtering was not enabled.</p>' ) );
	}

	public function test_display_risk_level_normal_in_order_fraud_and_risk_meta_box() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( 'normal' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$risk_level_block   = $this->compose_fraud_and_risk_level_block( 'normal', 'Normal', 'This payment shows a lower than normal risk of fraudulent activity.' );
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $risk_level_block . $risk_actions_block );
	}

	public function test_display_risk_level_elevated_in_order_fraud_and_risk_meta_box() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( 'elevated' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$risk_level_block   = $this->compose_fraud_and_risk_level_block( 'elevated', 'Elevated', 'This order has a moderate risk of being fraudulent. We suggest contacting the customer to confirm their details before fulfilling it.' );
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $risk_level_block . $risk_actions_block );
	}

	public function test_display_risk_level_highest_in_order_fraud_and_risk_meta_box() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( 'highest' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$risk_level_block   = $this->compose_fraud_and_risk_level_block( 'highest', 'High', 'This order has a high risk of being fraudulent. We suggest contacting the customer to confirm their details before fulfilling it.' );
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $risk_level_block . $risk_actions_block );
	}

	public function test_do_not_display_risk_level_in_order_fraud_and_risk_meta_box_with_invalid_risk_level() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( 'unknown' );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the expected string has been output.
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $risk_actions_block );
	}

	public function test_display_early_fraud_warning_actionable_in_order_fraud_and_risk_meta_box() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( 'normal' );

		// Arrange: The order has an actionable early fraud warning stored.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_early_fraud_warning_for_order' )
			->willReturn(
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => true,
					'efw_type'       => 'made_with_stolen_card',
					'created'        => 1719800000,
				]
			);

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: The amber block with the refund CTA leads the metabox, before the risk level.
		$efw_block          = '<div class="wcpay-fraud-risk-efw wcpay-fraud-risk-efw--actionable">'
			. '<p class="wcpay-fraud-risk-efw__title"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Early fraud warning</p>'
			. '<p class="wcpay-fraud-risk-efw__reason">Reported reason: Made with stolen card</p>'
			. '<p>The card issuer flagged this payment as likely fraudulent. Refunding it now can prevent a dispute.</p>'
			. '<p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock" class="wcpay-efw-refund-link" target="_blank" rel="noopener noreferrer">Refund this payment</a></p>'
			. '</div>';
		$risk_level_block   = $this->compose_fraud_and_risk_level_block( 'normal', 'Normal', 'This payment shows a lower than normal risk of fraudulent activity.' );
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $efw_block . $risk_level_block . $risk_actions_block );
	}

	public function test_display_early_fraud_warning_with_unknown_fraud_type_omits_reason_line() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Arrange: The stored warning carries a fraud type we have no label for.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_early_fraud_warning_for_order' )
			->willReturn(
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => true,
					'efw_type'       => 'brand_new_stripe_enum',
					'created'        => 1719800000,
				]
			);

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: The amber block is output without the "Reported reason" paragraph.
		$efw_block          = '<div class="wcpay-fraud-risk-efw wcpay-fraud-risk-efw--actionable">'
			. '<p class="wcpay-fraud-risk-efw__title"><img src="' . plugins_url( 'assets/images/icons/shield-stroke-orange.svg', WCPAY_PLUGIN_FILE ) . '" alt="Orange shield outline"> Early fraud warning</p>'
			. '<p>The card issuer flagged this payment as likely fraudulent. Refunding it now can prevent a dispute.</p>'
			. '<p><a href="http://example.org/wp-admin/admin.php?page=wc-admin&#038;path=%2Fpayments%2Ftransactions%2Fdetails&#038;id=pi_mock" class="wcpay-efw-refund-link" target="_blank" rel="noopener noreferrer">Refund this payment</a></p>'
			. '</div>';
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $efw_block . $risk_actions_block );
	}

	public function test_display_early_fraud_warning_resolved_in_order_fraud_and_risk_meta_box() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Arrange: The order has a resolved early fraud warning stored.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_early_fraud_warning_for_order' )
			->willReturn(
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => false,
					'efw_type'       => 'made_with_stolen_card',
					'created'        => 1719800000,
				]
			);

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure the muted block without a refund CTA has been output.
		$efw_block          = '<div class="wcpay-fraud-risk-efw wcpay-fraud-risk-efw--resolved">'
			. '<p class="wcpay-fraud-risk-efw__title"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> Early fraud warning resolved</p>'
			. '<p class="wcpay-fraud-risk-efw__reason">Reported reason: Made with stolen card</p>'
			. '<p>This payment was refunded or disputed, so the warning is no longer actionable.</p>'
			. '</div>';
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $efw_block . $risk_actions_block );
	}

	public function test_do_not_display_early_fraud_warning_in_order_fraud_and_risk_meta_box_without_one() {
		// Arrange: Set the return results for the order service methods.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_intent_id_for_order' )
			->willReturn( 'pi_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_id_for_order' )
			->willReturn( 'ch_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_fraud_meta_box_type_for_order' )
			->willReturn( Fraud_Meta_Box_Type::ALLOW );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_charge_risk_level_for_order' )
			->willReturn( '' );

		// Arrange: The order has no early fraud warning stored.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_early_fraud_warning_for_order' )
			->willReturn( null );

		// Act: Call the method to display the meta box.
		$order = $this->create_order();
		$this->order_fraud_and_risk_meta_box->display_order_fraud_and_risk_meta_box_message( $order );

		// Assert: Check to make sure no early fraud warning markup has been output.
		$risk_actions_block = $this->compose_fraud_and_risk_actions_block( '<p class="wcpay-fraud-risk-meta-allow"><img src="' . plugins_url( 'assets/images/icons/check-green.svg', WCPAY_PLUGIN_FILE ) . '" alt="Green check mark"> No action taken</p><p>The payment for this order passed your risk filtering.</p>' );

		$this->expectOutputString( $risk_actions_block );
	}

	private function compose_fraud_and_risk_level_block( $risk_level, $title, $description ) {
		$output  = '<div class="wcpay-fraud-risk-level wcpay-fraud-risk-level--' . $risk_level . '">';
		$output .= '<p class="wcpay-fraud-risk-level__title">' . $title . '</p>';
		$output .= '<div class="wcpay-fraud-risk-level__bar"></div>';
		$output .= '<p>' . $description . '</p>';
		$output .= '</div>';

		return $output;
	}

	private function compose_fraud_and_risk_actions_block( $content, $show_adjust_risk_filters_link = true ) {
		$output  = '<div class="wcpay-fraud-risk-action">';
		$output .= $content;

		if ( $show_adjust_risk_filters_link ) {
			$output .= '<p><a href="http://example.org/wp-admin/admin.php?page=wc-settings&#038;tab=checkout&#038;section=woocommerce_payments&#038;anchor=%23fp-settings" target="_blank" rel="noopener noreferrer">Adjust risk filters</a></p>';
		}

		$output .= '</div>';

		return $output;
	}
}
