<?php
/**
 * Class Payment_Information_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Payment_Information;
use WCPay\Constants\Payment_Type;
use WCPay\Constants\Payment_Initiated_By;
use WCPay\Constants\Payment_Capture_Type;

/**
 * Payment_Information unit tests.
 */
class Payment_Information_Test extends WCPAY_UnitTestCase {
	const PAYMENT_METHOD_REQUEST_KEY     = 'wcpay-payment-method';
	const CONFIRMATION_TOKEN_REQUEST_KEY = 'wcpay-confirmation-token';
	const PAYMENT_METHOD                 = 'pm_mock';
	const CONFIRMATION_TOKEN             = 'ctoken_mock';
	const CARD_TOKEN_REQUEST_KEY         = 'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token';
	const TOKEN                          = 'pm_mock_token';

	/**
	 * Use an in-memory card when payment information already has the token.
	 */
	private function create_card_token(): WC_Payment_Token_CC {
		$token = new WC_Payment_Token_CC();
		$token->set_token( self::TOKEN );
		return $token;
	}

	/**
	 * Log in as a shopper whose first saved card becomes their default.
	 */
	private function create_saved_card_token(): WC_Payment_Token_CC {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		return WC_Helper_Token::create_token( self::TOKEN );
	}

	public function test_requires_payment_method_or_token() {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Invalid or missing payment details. Please ensure the provided payment method is correctly entered.' );

		new Payment_Information( '' );
	}

	public function test_is_merchant_initiated_defaults_to_false() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null );
		$this->assertFalse( $payment_information->is_merchant_initiated() );
	}

	public function test_is_merchant_initiated_returns_true_when_payment_initiated_by_merchant() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null, Payment_Initiated_By::MERCHANT() );
		$this->assertTrue( $payment_information->is_merchant_initiated() );
	}

	public function test_is_merchant_initiated_returns_false_when_payment_initiated_by_customer() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null, Payment_Initiated_By::CUSTOMER() );
		$this->assertFalse( $payment_information->is_merchant_initiated() );
	}

	public function test_is_using_manual_capture_defaults_to_false() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null );
		$this->assertFalse( $payment_information->is_using_manual_capture() );
	}

	public function test_is_using_manual_capture_returns_true_when_set_to_manual_capture() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null, null, Payment_Capture_Type::MANUAL() );
		$this->assertTrue( $payment_information->is_using_manual_capture() );
	}

	public function test_is_using_manual_capture_returns_false_when_set_to_automatic_capture() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null, null, Payment_Capture_Type::AUTOMATIC() );
		$this->assertFalse( $payment_information->is_using_manual_capture() );
	}

	public function test_get_payment_method_returns_payment_method() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), null );
		$this->assertEquals( self::PAYMENT_METHOD, $payment_information->get_payment_method() );
	}

	public function test_get_payment_method_returns_token_if_present() {
		$card_token          = $this->create_card_token();
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), $card_token );
		$this->assertEquals( self::TOKEN, $payment_information->get_payment_method() );
	}

	public function test_is_using_confirmation_token_returns_true_for_confirmation_token() {
		$payment_information = new Payment_Information( self::CONFIRMATION_TOKEN );
		$this->assertTrue( $payment_information->is_using_confirmation_token() );
	}

	public function test_is_using_confirmation_token_returns_false_for_payment_method() {
		$payment_information = new Payment_Information( self::PAYMENT_METHOD );
		$this->assertFalse( $payment_information->is_using_confirmation_token() );
	}

	public function test_get_payment_token_returns_token() {
		$card_token          = $this->create_card_token();
		$payment_information = new Payment_Information( self::PAYMENT_METHOD, null, Payment_Type::SINGLE(), $card_token );
		$this->assertEquals( $card_token, $payment_information->get_payment_token() );
	}

	public function test_set_token_updates_token() {
		$card_token          = $this->create_card_token();
		$payment_information = new Payment_Information( self::PAYMENT_METHOD );
		$this->assertFalse( $payment_information->is_using_saved_payment_method() );

		$payment_information->set_token( $card_token );
		$this->assertEquals( $card_token, $payment_information->get_payment_token() );
		$this->assertTrue( $payment_information->is_using_saved_payment_method() );
	}

	public function test_get_customer_id() {
		$card_token           = $this->create_card_token();
		$expected_customer_id = 'old_customer_id';
		$payment_information  = new Payment_Information(
			self::PAYMENT_METHOD,
			null,
			Payment_Type::SINGLE(),
			$card_token,
			null,
			null,
			null,
			'',
			null,
			$expected_customer_id
		);
		$this->assertEquals( $expected_customer_id, $payment_information->get_customer_id() );
	}

	public function test_get_payment_method_from_request() {
		$payment_method = Payment_Information::get_payment_method_from_request(
			[ self::PAYMENT_METHOD_REQUEST_KEY => self::PAYMENT_METHOD ]
		);
		$this->assertEquals( self::PAYMENT_METHOD, $payment_method );
	}

	public function test_get_payment_method_from_request_with_confirmation_token() {
		$payment_method = Payment_Information::get_payment_method_from_request(
			[ self::CONFIRMATION_TOKEN_REQUEST_KEY => self::CONFIRMATION_TOKEN ]
		);
		$this->assertEquals( self::CONFIRMATION_TOKEN, $payment_method );
	}

	public function test_get_payment_method_from_request_prefers_confirmation_token_over_payment_method() {
		$payment_method = Payment_Information::get_payment_method_from_request(
			[
				self::CONFIRMATION_TOKEN_REQUEST_KEY => self::CONFIRMATION_TOKEN,
				self::PAYMENT_METHOD_REQUEST_KEY     => self::PAYMENT_METHOD,
			]
		);
		$this->assertEquals( self::CONFIRMATION_TOKEN, $payment_method );
	}

	public function test_get_token_from_request_returns_null_when_not_set() {
		$token = Payment_Information::get_token_from_request( [] );
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_when_new() {
		$this->create_saved_card_token();

		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => 'new',
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_when_invalid() {
		$card_token = $this->create_saved_card_token();

		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $card_token->get_id() + 1,
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_when_wrong_gateway() {
		$card_token = $this->create_saved_card_token();

		$card_token->set_gateway_id( 'wrong_gateway' );
		$card_token->save();
		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $card_token->get_id(),
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_when_wrong_customer() {
		$card_token = $this->create_saved_card_token();

		$card_token->set_user_id( get_current_user_id() + 1 );
		$card_token->save();
		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $card_token->get_id(),
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_for_ownerless_token_when_logged_out() {
		wp_set_current_user( 0 );
		$ownerless_token = WC_Helper_Token::create_token( 'pm_ownerless', 0 );

		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $ownerless_token->get_id(),
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_for_ownerless_token_when_logged_in() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$ownerless_token = WC_Helper_Token::create_token( 'pm_ownerless', 0 );

		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $ownerless_token->get_id(),
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_for_owned_token_when_logged_out() {
		$card_token = $this->create_saved_card_token();

		wp_set_current_user( 0 );

		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $card_token->get_id(),
			]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_null_when_missing_payment_method() {
		$card_token = $this->create_saved_card_token();

		$token = Payment_Information::get_token_from_request(
			[ self::CARD_TOKEN_REQUEST_KEY => $card_token->get_id() ]
		);
		$this->assertNull( $token );
	}

	public function test_get_token_from_request_returns_token() {
		$card_token = $this->create_saved_card_token();

		$token = Payment_Information::get_token_from_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $card_token->get_id(),
			]
		);
		$this->assertEquals( $card_token, $token );
	}

	public function test_from_payment_request_with_token() {
		$card_token = $this->create_saved_card_token();

		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                 => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY => self::PAYMENT_METHOD,
				self::CARD_TOKEN_REQUEST_KEY     => $card_token->get_id(),
			],
			null,
			Payment_Type::SINGLE(),
			Payment_Initiated_By::MERCHANT()
		);
		$this->assertEquals( self::TOKEN, $payment_information->get_payment_method() );
		$this->assertTrue( $payment_information->is_using_saved_payment_method() );
		$this->assertEquals( $card_token, $payment_information->get_payment_token() );
		$this->assertTrue( $payment_information->is_merchant_initiated() );
		$this->assertNull( $payment_information->get_error() );
	}

	public function test_from_payment_request_rejects_ownerless_token_when_logged_out() {
		wp_set_current_user( 0 );
		$ownerless_token = WC_Helper_Token::create_token( 'pm_ownerless', 0 );

		$this->expectException( \WCPay\Exceptions\Invalid_Payment_Method_Exception::class );

		Payment_Information::from_payment_request(
			[
				'payment_method'             => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::CARD_TOKEN_REQUEST_KEY => $ownerless_token->get_id(),
			]
		);
	}

	public function test_from_payment_request_ignores_ownerless_token_and_uses_new_payment_method_when_logged_out() {
		wp_set_current_user( 0 );
		$ownerless_token = WC_Helper_Token::create_token( 'pm_ownerless', 0 );

		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                 => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY => self::PAYMENT_METHOD,
				self::CARD_TOKEN_REQUEST_KEY     => $ownerless_token->get_id(),
			]
		);
		$this->assertFalse( $payment_information->is_using_saved_payment_method() );
		$this->assertNull( $payment_information->get_payment_token() );
		$this->assertEquals( 'pm_mock', $payment_information->get_payment_method() );
	}

	public function test_from_payment_request_without_token() {
		$payment_information = Payment_Information::from_payment_request(
			[ self::PAYMENT_METHOD_REQUEST_KEY => self::PAYMENT_METHOD ]
		);
		$this->assertEquals( self::PAYMENT_METHOD, $payment_information->get_payment_method() );
		$this->assertFalse( $payment_information->is_using_saved_payment_method() );
		$this->assertFalse( $payment_information->is_merchant_initiated() );
		$this->assertNull( $payment_information->get_error() );
	}

	public function test_from_payment_request_with_is_woopay_and_no_order() {
		// The add-payment-method path builds the payment information without an order.
		$payment_information = Payment_Information::from_payment_request(
			[
				self::PAYMENT_METHOD_REQUEST_KEY => self::PAYMENT_METHOD,
				'is_woopay'                      => '1',
			]
		);

		$this->assertNull( $payment_information->get_order() );
		$this->assertEquals( self::PAYMENT_METHOD, $payment_information->get_payment_method() );
	}

	public function test_from_payment_request_with_error() {
		$this->create_saved_card_token();

		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                     => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY     => Payment_Information::PAYMENT_METHOD_ERROR,
				'wcpay-payment-method-error-message' => 'Invalid Card',
				'wcpay-payment-method-error-code'    => 'invalid_card',
			]
		);
		$this->assertEquals( Payment_Information::PAYMENT_METHOD_ERROR, $payment_information->get_payment_method() );
		$this->assertFalse( $payment_information->is_using_saved_payment_method() );
		$this->assertFalse( $payment_information->is_merchant_initiated() );

		$error = $payment_information->get_error();
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertEquals( 'Invalid Card', $error->get_error_message() );
		$this->assertEquals( 'invalid_card', $error->get_error_code() );
	}

	public function test_from_payment_request_cleans_error_details() {
		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                     => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY     => Payment_Information::PAYMENT_METHOD_ERROR,
				'wcpay-payment-method-error-message' => "Invalid\nCard",
				'wcpay-payment-method-error-code'    => "invalid\ncard",
			]
		);

		$error = $payment_information->get_error();
		$this->assertSame( 'Invalid Card', $error->get_error_message() );
		$this->assertSame( 'invalid card', $error->get_error_code() );
	}

	public function test_from_payment_request_with_array_error_message_uses_default() {
		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                     => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY     => Payment_Information::PAYMENT_METHOD_ERROR,
				'wcpay-payment-method-error-message' => [ 'Invalid Card' ],
				'wcpay-payment-method-error-code'    => 'invalid_card',
			]
		);

		$this->assertSame( "We're not able to process this payment. Please try again later.", $payment_information->get_error()->get_error_message() );
	}

	public function test_from_payment_request_with_array_error_code_uses_default() {
		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                     => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY     => Payment_Information::PAYMENT_METHOD_ERROR,
				'wcpay-payment-method-error-message' => 'Invalid Card',
				'wcpay-payment-method-error-code'    => [ 'invalid_card' ],
			]
		);

		$this->assertSame( 'unknown-error', $payment_information->get_error()->get_error_code() );
	}

	public function test_from_payment_request_with_error_no_details() {
		$this->create_saved_card_token();

		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                 => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY => Payment_Information::PAYMENT_METHOD_ERROR,
			]
		);
		$this->assertEquals( Payment_Information::PAYMENT_METHOD_ERROR, $payment_information->get_payment_method() );
		$this->assertFalse( $payment_information->is_using_saved_payment_method() );
		$this->assertFalse( $payment_information->is_merchant_initiated() );

		$error = $payment_information->get_error();
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertEquals( "We're not able to process this payment. Please try again later.", $error->get_error_message() );
		$this->assertEquals( 'unknown-error', $error->get_error_code() );
	}

	public function test_from_payment_request_with_error_empty_message() {
		$payment_information = Payment_Information::from_payment_request(
			[
				'payment_method'                     => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				self::PAYMENT_METHOD_REQUEST_KEY     => Payment_Information::PAYMENT_METHOD_ERROR,
				'wcpay-payment-method-error-message' => '',
				'wcpay-payment-method-error-code'    => 'unknown-error',
			]
		);

		$error = $payment_information->get_error();
		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertEquals( "We're not able to process this payment. Please try again later.", $error->get_error_message() );
	}

	public function test_get_cvc_confirmation_from_request_returns_null_if_payment_method_is_empty() {
		$cvc_confirmation = Payment_Information::get_cvc_confirmation_from_request( [ 'payment_method' => null ] );
		$this->assertEquals( null, $cvc_confirmation );
	}

	public function test_get_fingerprint_from_request() {
		$fingerprint = '123abc';
		$result      = Payment_Information::get_fingerprint_from_request( [ 'wcpay-fingerprint' => $fingerprint ] );
		$this->assertEquals( $fingerprint, $result );
	}

	public function test_get_fingerprint_from_request_returns_empty_string_if_invalid() {
		$result = Payment_Information::get_fingerprint_from_request( [ 'wcpay-fingerprint' => [ '123abc' ] ] );
		$this->assertSame( '', $result );
	}

	public function test_get_fingerprint_from_request_returns_empty_string_if_empty() {
		$result = Payment_Information::get_fingerprint_from_request( [] );
		$this->assertEquals( '', $result );
	}
}
