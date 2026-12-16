<?php
/**
 * Class Checkout_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\Constants\Payment_Method;
use WCPay\Constants\Payment_Type;
use WCPay\Core\Exceptions\Server\Request\Extend_Request_Exception;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\Generic;
use WCPay\Core\Server\Request\WooPay_Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\WooPay_Create_And_Confirm_Setup_Intention;
use WCPay\Payment_Information;
use WCPay\WooPay\Service\Checkout_Service;

/**
 * WCPay\Core\Mode unit tests.
 */
class Checkout_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * @var Create_And_Confirm_Intention $request
	 */
	private $request;

	/**
	 * @var Payment_Information $payment_information
	 */
	private $payment_information;

	/**
	 * @var Checkout_Service $checkout_service
	 */
	private $checkout_service;

	/**
	 * @var array $original_gateway_map
	 */
	private $original_gateway_map;

	/**
	 * @var array
	 */
	private $original_express_checkout;

	public function set_up() {
		parent::set_up();

		$this->original_gateway_map      = $this->get_payment_gateway_map();
		$this->original_express_checkout = array_intersect_key( $_POST, [ 'express_payment_type' => true ] ); // phpcs:ignore WordPress.Security.NonceVerification
		unset( $_POST['express_payment_type'] );

		$this->checkout_service    = new Checkout_Service();
		$this->request             = new Create_And_Confirm_Intention( $this->createMock( WC_Payments_API_Client::class ), $this->createMock( WC_Payments_Http_Interface::class ) );
		$this->payment_information = new Payment_Information( 'pm_mock', new WC_Order(), Payment_Type::SINGLE(), null, null, null, null, '', Payment_Method::CARD );
	}

	public function tear_down() {
		$this->set_payment_gateway_map( $this->original_gateway_map );
		unset( $_POST['express_payment_type'] );
		$_POST = array_replace( $_POST, $this->original_express_checkout ); // phpcs:ignore WordPress.Security.NonceVerification

		parent::tear_down();
	}

	public function test_exception_will_throw_if_base_request_parameter_is_invalid() {
		try {
			$this->checkout_service->create_intention_request( new Generic( 'api', 'POST' ), $this->payment_information );
			$this->fail( 'Expected the service to reject the incompatible base request.' );
		} catch ( Extend_Request_Exception $e ) {
			$this->assertSame( 'wcpay_core_extend_class_not_subclass', $e->get_error_code() );
		}
	}

	public function test_exception_will_throw_if_create_intention_request_is_called_directly() {
		try {
			$this->checkout_service->create_intention_request( $this->request, $this->payment_information );
			$this->fail( 'Expected the service to refuse direct request extension.' );
		} catch ( Extend_Request_Exception $e ) {
			$this->assertSame( 'wcpay_core_extend_class_incorrectly', $e->get_error_code() );
		}
	}

	public function test_is_platform_payment_method_will_return_if_saved_payment_method_is_used() {
		$this->set_card_gateway_platform_checkout( true );
		$payment_information = new Payment_Information( 'pm_mock', $this->payment_information->get_order(), Payment_Type::SINGLE(), new WC_Payment_Token_WCPay_SEPA(), null, null, null, '', Payment_Method::CARD );
		$this->assertFalse( $this->checkout_service->is_platform_payment_method( $payment_information ) );
	}
	public function test_is_platform_payment_method_returns_false_when_gateway_does_not_use_platform_checkout() {
		$this->set_card_gateway_platform_checkout( false );
		$this->assertFalse( $this->checkout_service->is_platform_payment_method( $this->payment_information ) );
	}
	public function test_is_platform_payment_method_returns_true_for_new_payment_method_on_platform_checkout() {
		$this->set_card_gateway_platform_checkout( true );
		$this->assertTrue( $this->checkout_service->is_platform_payment_method( $this->payment_information ) );
	}
	public function test_is_platform_payment_method_returns_false_for_express_checkout() {
		$this->set_card_gateway_platform_checkout( true );
		$_POST['express_payment_type'] = 'google_pay';
		$this->assertFalse( $this->checkout_service->is_platform_payment_method( $this->payment_information ) );
	}

	public function test_create_intention_request_for_merchant_account() {
		$this->set_card_gateway_platform_checkout( false );

		$this->assert_payment_intention_request( 'Merchant payment without saving', false, false, false );
	}

	public function test_create_intention_request_for_platform_account() {
		$this->set_card_gateway_platform_checkout( true );

		$this->assert_payment_intention_request( 'Platform payment without saving', true, false, false );
		$this->assert_payment_intention_request( 'Platform subscription without consent', true, true, false );
		$this->assert_payment_intention_request( 'Platform payment with consent', true, false, true );
		$this->assert_payment_intention_request( 'Platform subscription with consent', true, true, true );
	}

	private function assert_payment_intention_request( string $scenario, bool $platform_payment, bool $has_subscription, bool $save_payment_method_to_platform ): void {
		$order = clone $this->payment_information->get_order();
		if ( $has_subscription ) {
			$order->update_meta_data( '_woopay_has_subscription', '1' );
		}

		$payment_information = new Payment_Information( 'pm_mock', $order, Payment_Type::SINGLE(), null, null, null, null, '', Payment_Method::CARD );
		if ( $save_payment_method_to_platform ) {
			$payment_information->must_save_payment_method_to_platform();
		}

		$base_request = clone $this->request;
		$base_request->set_amount( 375 );
		$base_request->set_currency_code( strtolower( Currency_Code::UNITED_STATES_DOLLAR ) );
		$base_request->set_payment_method( 'pm_outgoing' );
		$base_request->set_customer( 'cus_1' );
		$base_request->set_metadata( [ 'order_number' => 42 ] );

		$request = $base_request->apply_filters( 'wcpay_create_and_confirm_intent_request', $payment_information ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertInstanceOf( WooPay_Create_And_Confirm_Intention::class, $request, $scenario );
		$this->assertSame( 375, $request->get_param( 'amount' ), $scenario );
		$this->assertSame( 'usd', $request->get_param( 'currency' ), $scenario );
		$this->assertSame( 'pm_outgoing', $request->get_param( 'payment_method' ), $scenario );
		$this->assertSame( 'cus_1', $request->get_param( 'customer' ), $scenario );
		$this->assertSame( [ 'order_number' => 42 ], $request->get_param( 'metadata' ), $scenario );
		$this->assertSame( $platform_payment, $request->get_param( 'is_platform_payment_method' ), $scenario );
		$this->assertSame( $has_subscription, $request->get_param( 'woopay_has_subscription' ), $scenario );
		$this->assertSame( $save_payment_method_to_platform, $request->get_param( 'save_payment_method_to_platform' ), $scenario );
	}

	public function test_create_and_confirm_setup_intention_request_for_merchant_account() {
		$this->set_card_gateway_platform_checkout( false );

		$this->assert_setup_intention_request( 'Merchant setup without saving', false, false, false );
		$this->assert_setup_intention_request( 'Merchant checkout saves the method to the platform', false, false, true );
		$this->assert_setup_intention_request( 'My Account saves the setup in the platform account', false, true, false );
	}

	public function test_create_and_confirm_setup_intention_request_for_platform_account() {
		$this->set_card_gateway_platform_checkout( true );

		$this->assert_setup_intention_request( 'Platform setup with both save options', true, true, true );
		$this->assert_setup_intention_request( 'Platform free-trial setup without WooPay saving', true, false, false );
	}

	private function assert_setup_intention_request( string $scenario, bool $platform_payment, bool $save_in_platform_account, bool $save_payment_method_to_platform ): void {
		$payment_information = clone $this->payment_information;
		$base_request        = new Create_And_Confirm_Setup_Intention( $this->createMock( WC_Payments_API_Client::class ), $this->createMock( WC_Payments_Http_Interface::class ) );
		$base_request->set_customer( 'cus_1' );
		$base_request->set_metadata( [ 'order_number' => 42 ] );
		$base_request->set_payment_method( $payment_information->get_payment_method() );

		$request = $base_request->apply_filters( 'wcpay_create_and_confirm_setup_intention_request', $payment_information, $save_in_platform_account, $save_payment_method_to_platform ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertInstanceOf( WooPay_Create_And_Confirm_Setup_Intention::class, $request, $scenario );
		$this->assertSame( 'cus_1', $request->get_param( 'customer' ), $scenario );
		$this->assertSame( [ 'order_number' => 42 ], $request->get_param( 'metadata' ), $scenario );
		$this->assertSame( 'pm_mock', $request->get_param( 'payment_method' ), $scenario );
		$this->assertSame( $platform_payment, $request->get_param( 'is_platform_payment_method' ), $scenario );
		$this->assertSame( $save_in_platform_account, $request->get_param( 'save_in_platform_account' ), $scenario );
		$this->assertSame( $save_payment_method_to_platform, $request->get_param( 'save_payment_method_to_platform' ), $scenario );
	}

	/**
	 * Replaces the card gateway with one that reports whether checkout uses the Stripe platform.
	 *
	 * @param bool $should_use_platform What should_use_stripe_platform_on_checkout_page() returns.
	 */
	private function set_card_gateway_platform_checkout( bool $should_use_platform ): void {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'should_use_stripe_platform_on_checkout_page' )->willReturn( $should_use_platform );

		$this->set_payment_gateway_map( array_merge( $this->get_payment_gateway_map(), [ 'card' => $gateway ] ) );
	}
}
