<?php
/**
 * Class Create_And_Confirm_Setup_Intention_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Exceptions\Server\Request\Immutable_Parameter_Exception;
use WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\WooPay_Create_And_Confirm_Setup_Intention;

/**
 * WCPay\Core\Server\Create_And_Confirm_Setup_Intention_Test unit tests.
 */
class Create_And_Confirm_Setup_Intention_Test extends WCPAY_UnitTestCase {

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;
	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_Http_Interface|MockObject
	 */
	private $mock_wc_payments_http_client;


	/**
	 * Set up the unit tests objects.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client              = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_wc_payments_http_client = $this->createMock( WC_Payments_Http_Interface::class );
	}

	public function test_exception_will_throw_if_payment_method_is_invalid() {
		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_payment_method( '1' );
	}

	public function test_exception_will_throw_if_customer_is_not_set() {
		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_payment_method( 'pm_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->get_params();
	}
	public function test_exception_will_throw_if_customer_is_invalid() {
		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_customer( '1' );
	}


	public function create_intent_request_provider() {
		return [
			[ 'pm_1', 'cus_1' ],
			[ 'src_2', 'cus_3' ],
			[ 'card_1', 'cus_1' ],
		];
	}

	/**
	 *   * @dataProvider create_intent_request_provider
	 */
	public function test_create_intent_request_will_be_created( $payment_method, $customer_id ) {

		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_payment_method( $payment_method );
		$request->set_customer( $customer_id );
		$this->assertInstanceOf( Create_And_Confirm_Setup_Intention::class, $request );
		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( $payment_method, $params['payment_method'] );
		$this->assertSame( $customer_id, $params['customer'] );
		$this->assertArrayHasKey( 'metadata', $params );
		$this->assertSame( 'POST', $request->get_method() );
		$this->assertSame( WC_Payments_API_Client::SETUP_INTENTS_API, $request->get_api() );
	}

	public function test_woopay_create_intent_request_will_be_created() {
		$request = new WooPay_Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_payment_method( 'pm_1' );
		$request->set_customer( 'cus_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$choices = [
			'save in platform account' => [ true, false, true, [ 'true', false, true ] ],
			'save to WooPay'           => [ false, true, true, [ false, true, true ] ],
			'merchant payment method'  => [ false, false, false, [ false, false, false ] ],
		];

		foreach ( $choices as $scenario => [ $save_in_account, $save_to_platform, $platform_method, $expected ] ) {
			$request->set_save_in_platform_account( $save_in_account );
			$request->set_save_payment_method_to_platform( $save_to_platform );
			$request->set_is_platform_payment_method( $platform_method );
			$params = $request->get_params();

			$this->assertSame(
				$expected,
				[
					$params['save_in_platform_account'],
					filter_var( $params['save_payment_method_to_platform'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ),
					filter_var( $params['is_platform_payment_method'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE ),
				],
				$scenario
			);
		}
		$this->assertSame( 'pm_1', $params['payment_method'] );
		$this->assertSame( 'cus_1', $params['customer'] );
		$this->assertSame( 1, $params['metadata']['order_number'] );
		$this->assertSame( 'POST', $request->get_method() );
		// The server route must match the endpoint used by API clients.
		$this->assertSame( 'setup_intents', $request->get_api() );
	}

	public function test_set_fingerprint_without_prior_metadata_does_not_throw() {
		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_customer( 'cus_1' );
		$request->set_payment_method( 'pm_1' );

		// set_fingerprint() must work without a prior set_metadata() call.
		$request->set_fingerprint( 'visitor-fingerprint' );

		$params = $request->get_params();
		$this->assertArrayHasKey( 'metadata', $params );
		$this->assertTrue( $params['metadata']['fraud_prevention_data_available'] );
		$this->assertArrayNotHasKey( 'fraud_prevention_data_cart_contents', $params['metadata'] );
	}

	public function test_set_fingerprint_preserves_existing_metadata() {
		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_customer( 'cus_1' );
		$request->set_payment_method( 'pm_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_fingerprint( 'visitor-fingerprint' );

		$params = $request->get_params();
		$this->assertSame( 1, $params['metadata']['order_number'] );
		$this->assertTrue( $params['metadata']['fraud_prevention_data_available'] );
		$this->assertArrayNotHasKey( 'fraud_prevention_data_cart_contents', $params['metadata'] );
	}

	public function test_exception_will_throw_if_confirmation_token_is_invalid() {
		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_confirmation_token( 'invalid_token' );
	}

	public function test_create_intent_request_with_confirmation_token() {
		$confirmation_token = 'ctoken_1234567890';
		$customer_id        = 'cus_1';

		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_confirmation_token( $confirmation_token );
		$request->set_customer( $customer_id );

		$this->assertInstanceOf( Create_And_Confirm_Setup_Intention::class, $request );
		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( $confirmation_token, $params['confirmation_token'] );
		$this->assertSame( $customer_id, $params['customer'] );
		$this->assertArrayNotHasKey( 'payment_method', $params );
		$this->assertSame( 'POST', $request->get_method() );
		$this->assertSame( WC_Payments_API_Client::SETUP_INTENTS_API, $request->get_api() );
	}

	public function test_create_intent_request_with_confirmation_token_and_metadata() {
		$confirmation_token = 'ctoken_abcdefghij';
		$customer_id        = 'cus_2';
		$order_number       = 12345;

		$request = new Create_And_Confirm_Setup_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_confirmation_token( $confirmation_token );
		$request->set_customer( $customer_id );
		update_option( 'siteurl', 'https://shop.example.test' );
		$request->set_metadata( [ 'order_number' => $order_number ] );

		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( $confirmation_token, $params['confirmation_token'] );
		$this->assertSame( $customer_id, $params['customer'] );
		$this->assertArrayHasKey( 'metadata', $params );
		$this->assertSame( 12345, $params['metadata']['order_number'] );
		$this->assertSame( 'true', $params['confirm'] );
		$this->assertSame( 'Online Payment for Order #12345 for shop.example.test', $params['description'] );
	}
}
