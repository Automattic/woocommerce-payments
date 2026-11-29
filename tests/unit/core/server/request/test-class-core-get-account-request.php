<?php
/**
 * Class Get_Account_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception;
use WCPay\Core\Server\Request\Get_Account;

/**
 * WCPay\Core\Server\Get_Account_Test unit tests.
 */
class Get_Account_Test extends WCPAY_UnitTestCase {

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

	public function test_get_account_will_be_request_with_correct_method_and_endpoint() {
		$request = new Get_Account( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->assertSame( WC_Payments_API_Client::ACCOUNTS_API, $request->get_api() );
		$this->assertSame( 'GET', $request->get_method() );
	}

	public function test_set_woocommerce_store_id() {
		$request  = new Get_Account( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$store_id = 'test-store-uuid-1234';

		$request->set_woocommerce_store_id( $store_id );

		$params = $request->get_params();
		$this->assertSame( $store_id, $params['woocommerce_store_id'] );
	}

	public function test_set_woocommerce_store_id_empty_string() {
		$request = new Get_Account( $this->mock_api_client, $this->mock_wc_payments_http_client );

		$request->set_woocommerce_store_id( '' );

		$params = $request->get_params();
		$this->assertSame( '', $params['woocommerce_store_id'] );
	}

	public function test_get_account_will_be_requested_as_test_mode_only_in_test_mode_onboarding() {
		$modes = [
			'test'                 => false,
			'live'                 => false,
			'test_mode_onboarding' => true,
			'dev'                  => true,
		];

		foreach ( $modes as $mode => $expected ) {
			WC_Payments::mode()->live();
			WC_Payments::mode()->$mode();
			$request = new Get_Account( $this->mock_api_client, $this->mock_wc_payments_http_client );
			parse_str( http_build_query( $request->get_params() ), $query );
			$test_mode = $query['test_mode'] ?? null;
			$this->assertTrue( rest_is_boolean( $test_mode ), "$mode must send an explicit boolean test_mode flag." );
			$this->assertSame( $expected, rest_sanitize_boolean( $test_mode ), $mode );
		}
	}
}
