<?php
/**
 * Class Request_Account_Capability_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Request_Account_Capability;

/**
 * WCPay\Core\Server\Request\Request_Account_Capability unit tests.
 */
class Request_Account_Capability_Test extends WCPAY_UnitTestCase {
	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Http_Interface.
	 *
	 * @var WC_Payments_Http_Interface|MockObject
	 */
	private $mock_wc_payments_http_client;

	public function set_up() {
		parent::set_up();

		$this->mock_api_client              = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_wc_payments_http_client = $this->createMock( WC_Payments_Http_Interface::class );
	}

	public function test_request_carries_capability_and_source() {
		$request = new Request_Account_Capability( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_capability_id( 'card_payments' );
		$request->set_requested( true );
		$request->set_source( 'background_request' );

		$params = $request->get_params();

		$this->assertSame( 'card_payments', $params['capability_id'] );
		$this->assertTrue( $params['requested'] );
		$this->assertSame( 'background_request', $params['source'] );
		$this->assertSame( 'accounts/capabilities', $request->get_api() );
		$this->assertSame( 'POST', $request->get_method() );
		$this->assertTrue( $request->should_use_user_token() );
	}

	public function test_request_sends_requested_false_as_boolean() {
		$request = new Request_Account_Capability( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_capability_id( 'card_payments' );
		$request->set_requested( false );

		$this->assertFalse( $request->get_params()['requested'] );
	}

	public function test_request_without_source_omits_it() {
		$request = new Request_Account_Capability( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_capability_id( 'card_payments' );
		$request->set_requested( true );

		$this->assertArrayNotHasKey( 'source', $request->get_params() );
	}
}
