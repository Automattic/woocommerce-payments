<?php
/**
 * Class WC_Payments_Email_IPP_Receipt_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Email_IPP_Receipt unit tests.
 */
class WC_Payments_Email_IPP_Receipt_Test extends WCPAY_UnitTestCase {
	/**
	 * System under test.
	 *
	 * @var WC_Payments_Email_IPP_Receipt
	 */
	private $email;

	/**
	 * Setup test.
	 */
	public function set_up() {
		parent::set_up();

		// Load the email class - it extends WC_Email which requires WooCommerce to be initialized.
		if ( ! class_exists( 'WC_Payments_Email_IPP_Receipt' ) ) {
			require_once WCPAY_ABSPATH . 'includes/emails/class-wc-payments-email-ipp-receipt.php';
		}

		$this->email = new WC_Payments_Email_IPP_Receipt();
		$this->email->init_hooks();
	}

	/**
	 * Test that get_preview_order returns false when passed false.
	 *
	 * This ensures the method handles third-party plugin email previews gracefully,
	 * where WooCommerce may pass false instead of a WC_Order object.
	 *
	 * @see https://linear.app/a8c/issue/WOOPMNT-5617
	 */
	public function test_get_preview_order_returns_false_when_passed_false() {
		$result = $this->email->get_preview_order( false );
		$this->assertFalse( $result );
	}

	/**
	 * Test that get_preview_order returns null when passed null.
	 */
	public function test_get_preview_order_returns_null_when_passed_null() {
		$result = $this->email->get_preview_order( null );
		$this->assertNull( $result );
	}

	/**
	 * Test that get_preview_order sets payment method title when passed a valid order.
	 */
	public function test_get_preview_order_sets_payment_method_title_for_valid_order() {
		$order = WC_Helper_Order::create_order();

		$result = $this->email->get_preview_order( $order );

		$this->assertInstanceOf( WC_Order::class, $result );
		$this->assertSame( $order, $result );
		$this->assertSame( 'WooCommerce In-Person Payments', $result->get_payment_method_title() );
	}

	/**
	 * Test that trigger skips sending when the order has mobile_pos ipp_channel.
	 */
	public function test_trigger_skips_sending_for_pos_order() {
		$order = new WC_Order();
		$order->set_billing_email( 'ipp-receipt@example.org' );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_total( '10' );
		$order->update_meta_data( WC_Payments_Order_Service::IPP_CHANNEL_META_KEY, 'mobile_pos' );
		$order->save();

		$recipients = $this->trigger_receipt_and_capture_recipients( $order );

		$this->assertSame( [], $recipients );
		$this->assertSame( '', ( new WC_Order( $order->get_id() ) )->get_meta( '_new_receipt_email_sent' ) );
	}

	/**
	 * Test that trigger does not skip for mobile_store_management ipp_channel.
	 */
	public function test_trigger_sends_for_store_management_order() {
		$order = $this->create_receipt_order( 'mobile_store_management' );

		$recipients = $this->trigger_receipt_and_capture_recipients( $order );

		$this->assertSame( [ 'ipp-receipt@example.org' ], $recipients );
		$this->assertSame( 'true', ( new WC_Order( $order->get_id() ) )->get_meta( '_new_receipt_email_sent' ) );
	}

	/**
	 * Test that trigger sends the email for non-POS card-present orders.
	 */
	public function test_trigger_sends_for_non_pos_card_present_order() {
		$order = $this->create_receipt_order();

		$recipients = $this->trigger_receipt_and_capture_recipients( $order );

		$this->assertSame( [ 'ipp-receipt@example.org' ], $recipients );
		$this->assertSame( 'true', ( new WC_Order( $order->get_id() ) )->get_meta( '_new_receipt_email_sent' ) );
	}

	/**
	 * Create an order with a shopper eligible to receive the receipt.
	 *
	 * @param string $channel The IPP channel, if recorded.
	 */
	private function create_receipt_order( string $channel = '' ): WC_Order {
		$order = WC_Helper_Order::create_order();
		if ( '' !== $channel ) {
			$order->update_meta_data( WC_Payments_Order_Service::IPP_CHANNEL_META_KEY, $channel );
		}
		$order->set_billing_email( 'ipp-receipt@example.org' );
		$order->save();

		return $order;
	}

	/**
	 * Capture this order's receipt at WooCommerce's delivery boundary.
	 *
	 * @param WC_Order $order The order being receipted.
	 * @return string[] Recipients from the delivery callback invocations.
	 */
	private function trigger_receipt_and_capture_recipients( WC_Order $order ): array {
		$merchant_settings = [
			'business_name' => 'Test Store',
			'support_info'  => [
				'address' => [],
				'phone'   => '',
				'email'   => '',
			],
		];
		$charge            = [
			'amount_captured'        => 1000,
			'payment_method_details' => [
				'card_present' => [
					'brand'   => 'visa',
					'last4'   => '4242',
					'receipt' => [
						'application_preferred_name' => 'Test',
						'dedicated_file_name'        => 'Test',
						'account_type'               => 'credit',
					],
				],
			],
		];

		$recipients       = [];
		$email            = $this->email;
		$order_id         = $order->get_id();
		$receipt_number   = 'fixture-receipt-order-' . $order_id . '-end';
		$use_order_number = static function ( $number, $candidate ) use ( $order_id, $receipt_number ) {
			return $candidate instanceof WC_Order && $candidate->get_id() === $order_id ? $receipt_number : $number;
		};
		$select_mailer    = static function ( $callback, $candidate ) use ( $email, $receipt_number, &$recipients ): callable {
			if ( $candidate !== $email ) {
				return $callback;
			}

			return static function ( $to, $subject, $message, ...$arguments ) use ( $callback, $receipt_number, &$recipients ) {
				// Both receipt templates include the order number. Match the final body even if a caller changes the subject or recipient.
				if ( false === strpos( $message, $receipt_number ) ) {
					return $callback( $to, $subject, $message, ...$arguments );
				}

				$recipients[] = $to;
				return true;
			};
		};

		add_filter( 'woocommerce_order_number', $use_order_number, PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_mail_callback', $select_mailer, PHP_INT_MAX, 2 );
		try {
			$email->trigger( $order, $merchant_settings, $charge );
		} finally {
			remove_filter( 'woocommerce_mail_callback', $select_mailer, PHP_INT_MAX );
			remove_filter( 'woocommerce_order_number', $use_order_number, PHP_INT_MAX );
		}

		return $recipients;
	}

	public function test_compliance_details_displays_terminal_card_brand_name() {
		$charge = [
			'payment_method_details' => [
				'card_present' => [
					'brand'   => 'eftpos_au',
					'last4'   => '0978',
					'receipt' => [
						'application_preferred_name' => 'Test',
						'dedicated_file_name'        => 'Test 42',
						'account_type'               => 'debit',
					],
				],
			],
		];

		ob_start();
		$this->email->compliance_details( $charge, false );
		$result = ob_get_clean();

		$this->assertStringNotContainsString( '<img', $result );
		$this->assertStringContainsString( 'eftpos - 0978', $result );
	}

	public function test_compliance_details_prefers_card_network_for_brand_name() {
		$charge = [
			'payment_method_details' => [
				'card_present' => [
					'brand'   => 'visa',
					'network' => 'eftpos_au',
					'last4'   => '0978',
					'receipt' => [
						'application_preferred_name' => 'Test',
						'dedicated_file_name'        => 'Test 42',
						'account_type'               => 'debit',
					],
				],
			],
		];

		ob_start();
		$this->email->compliance_details( $charge, false );
		$result = ob_get_clean();

		$this->assertStringNotContainsString( '<img', $result );
		$this->assertStringContainsString( 'eftpos - 0978', $result );
	}

	public function test_compliance_details_uses_card_brand_for_unsupported_network() {
		$charge = [
			'payment_method_details' => [
				'card_present' => [
					'brand'   => 'visa',
					'network' => 'unsupported_network',
					'last4'   => '0978',
					'receipt' => [
						'application_preferred_name' => 'Test',
						'dedicated_file_name'        => 'Test 42',
						'account_type'               => 'debit',
					],
				],
			],
		];

		ob_start();
		$this->email->compliance_details( $charge, false );
		$result = ob_get_clean();

		$this->assertStringContainsString( 'Visa - 0978', $result );
		$this->assertStringNotContainsString( 'Unsupported_network - 0978', $result );
	}
}
