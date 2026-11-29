<?php
/**
 * Class Capture_Intention_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception;
use WCPay\Core\Server\Request\Capture_Intention;

/**
 * WCPay\Core\Server\Capture_Intention_Test unit tests.
 */
class Capture_Intention_Test extends WCPAY_UnitTestCase {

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

	public function test_exception_will_throw_if_intent_is_invalid() {
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		new Capture_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client, '1' );
	}

	public function test_capture_intent_request_will_be_created() {
		$amount    = 1;
		$intent_id = 'pi_1';

		$request = new Capture_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client, $intent_id );
		$request->set_amount_to_capture( $amount );
		$request->set_level3(
			[
				'merchant_reference' => 'order-1',
				'line_items'         => [],
			]
		);
		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( 1, $params['amount_to_capture'] );
		$this->assertSame( 'order-1', $params['level3']['merchant_reference'] );
		$this->assertCount( 1, $params['level3']['line_items'] );
		$line = $params['level3']['line_items'][0];
		$this->assertSame( 'empty-order', $line['product_code'] );
		$this->assertSame( 'The order is empty', $line['product_description'] );
		$this->assertSame( 1, $line['quantity'] );
		$this->assertSame( 0, $line['unit_cost'] );
		$this->assertSame( 0, $line['tax_amount'] );
		$this->assertSame( 0, $line['discount_amount'] );
		$this->assertSame( 'POST', $request->get_method() );
		$this->assertSame( 'intentions/pi_1/capture', $request->get_api() );
	}
}
