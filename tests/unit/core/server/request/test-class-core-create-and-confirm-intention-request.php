<?php
/**
 * Class Create_And_Confirm_Intention_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Exceptions\Server\Request\Immutable_Parameter_Exception;
use WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\WooPay_Create_And_Confirm_Intention;

/**
 * WCPay\Core\Server\Create_And_Confirm_Intention_Test unit tests.
 */
class Create_And_Confirm_Intention_Test extends WCPAY_UnitTestCase {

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

	public function test_exception_will_throw_if_amount_is_negative_number() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_amount( -1 );
	}
	public function test_exception_will_throw_if_amount_is_not_set() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_payment_method( 'pm_1' );
		$request->set_customer( 'cus_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_currency_code( 'usd' );
		$request->get_params();
	}
	public function test_exception_will_throw_if_currency_is_not_set() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_amount( 1 );
		$request->set_customer( 'cus_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_payment_method( 'pm_1' );
		$request->get_params();
	}

	public function test_request_is_valid_with_payment_method() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_amount( 1 );
		$request->set_customer( 'cus_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_currency_code( 'usd' );
		$request->set_payment_method( 'pm_1' );

		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertArrayHasKey( 'payment_method', $params );
		$this->assertSame( 'pm_1', $params['payment_method'] );
	}

	public function test_confirmation_token_can_replace_payment_method() {
		$amount             = 1;
		$currency           = 'usd';
		$confirmation_token = 'ctoken_123';
		$customer           = 'cus_1';

		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_amount( $amount );
		$request->set_currency_code( $currency );
		$request->set_confirmation_token( $confirmation_token );
		$request->set_customer( $customer );
		$request->set_metadata( [ 'order_number' => 1 ] );

		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertArrayHasKey( 'confirmation_token', $params );
		$this->assertSame( $confirmation_token, $params['confirmation_token'] );
		$this->assertArrayNotHasKey( 'payment_method', $params );
	}

	public function test_exception_will_throw_if_payment_method_is_invalid() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_payment_method( '1' );
	}

	public function test_exception_will_throw_if_customer_is_not_set() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_amount( 1 );
		$request->set_payment_method( 'pm_1' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_currency_code( 'usd' );
		$request->get_params();
	}
	public function test_exception_will_throw_if_customer_is_invalid() {
		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$request->set_customer( '1' );
	}

	public function test_exception_will_throw_if_payment_fields_are_changed_when_filter_is_applied() {
		$changes = [
			'amount'         => [ 'set_amount', 3 ],
			'currency'       => [ 'set_currency_code', 'eur' ],
			'payment_method' => [ 'set_payment_method', 'pm_2' ],
		];
		$hook    = 'cac_test_exception_will_throw_if_immutable_parameter_is_changed_when_filter_is_applied';

		foreach ( $changes as $field => [ $setter, $value ] ) {
			$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
			$request->set_amount( 2 );
			$request->set_customer( 'cus_1' );
			$request->set_metadata( [ 'order_number' => 1 ] );
			$request->set_payment_method( 'pm_1' );
			$request->set_currency_code( 'usd' );

			$replacement = clone $request;
			$replace     = static function () use ( $replacement, $setter, $value ) {
				$replacement->$setter( $value );
				return $replacement;
			};
			add_filter( $hook, $replace );

			try {
				$request->apply_filters( $hook ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
				$this->fail( "The filter changed $field." );
			} catch ( Immutable_Parameter_Exception $exception ) {
				$this->assertStringContainsString( "::$field is immutable and cannot be changed.", $exception->getMessage() );
			} finally {
				remove_filter( $hook, $replace );
			}
		}
	}

	public function test_create_intent_request_will_be_created() {
		$amount     = 1;
		$currency   = 'usd';
		$pm         = 'pm_1';
		$cs         = 'cus_1';
		$cvc        = 'cvc';
		$return_url = 'localhost/order-received/';

		$request = new Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_amount( $amount );
		$request->set_currency_code( $currency );
		$request->set_payment_method( $pm );
		$request->set_customer( $cs );
		$request->set_capture_method( true );
		$request->setup_future_usage();
		update_option( 'siteurl', 'https://shop.example.test' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_level3(
			[
				'line_items' => [
					[
						'product_code' => 'sku-1',
						'unit_cost'    => 1,
						'quantity'     => 1,
					],
				],
			]
		);
		$request->set_off_session();
		$request->set_payment_methods( [ 'card' ] );
		$request->set_cvc_confirmation( $cvc );
		$request->set_return_url( $return_url );
		$this->assertInstanceOf( Create_And_Confirm_Intention::class, $request );
		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( $amount, $params['amount'] );
		$this->assertSame( $currency, $params['currency'] );
		$this->assertSame( $pm, $params['payment_method'] );
		$this->assertSame( $cs, $params['customer'] );
		$this->assertSame( 'true', $params['confirm'] );
		$this->assertSame( 'manual', $params['capture_method'] );
		$this->assertSame( 'off_session', $params['setup_future_usage'] );
		$this->assertSame( 'Online Payment for Order #1 for shop.example.test', $params['description'] );
		$this->assertSame( 1, $params['metadata']['order_number'] );
		$this->assertCount( 1, $params['level3']['line_items'] );
		$line = $params['level3']['line_items'][0];
		$this->assertSame( 'sku-1', $line['product_code'] );
		$this->assertSame( 1, $line['quantity'] );
		$this->assertSame( 1, $line['unit_cost'] );
		$this->assertSame( 'true', $params['off_session'] );
		$this->assertSame( [ 'card' ], $params['payment_method_types'] );
		$this->assertSame( $cvc, $params['cvc_confirmation'] );
		$this->assertSame( $return_url, $params['return_url'] );
		$this->assertSame( 'POST', $request->get_method() );
		$this->assertSame( WC_Payments_API_Client::INTENTIONS_API, $request->get_api() );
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
	public function test_woopay_create_intent_request_will_be_created( $payment_method, $customer_id ) {
		$amount     = 1;
		$currency   = 'usd';
		$cvc        = 'cvc';
		$return_url = 'localhost/order-received/';
		$request    = new WooPay_Create_And_Confirm_Intention( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_amount( 1 );
		$request->set_currency_code( 'usd' );
		$request->set_payment_method( $payment_method );
		$request->set_customer( $customer_id );
		$request->set_capture_method( true );
		$request->setup_future_usage();
		update_option( 'siteurl', 'https://shop.example.test' );
		$request->set_metadata( [ 'order_number' => 1 ] );
		$request->set_level3(
			[
				'line_items' => [
					[
						'product_code' => 'sku-1',
						'unit_cost'    => 1,
						'quantity'     => 1,
					],
				],
			]
		);
		$request->set_off_session();
		$request->set_payment_methods( [ 'card' ] );
		$request->set_cvc_confirmation( 'cvc' );
		$request->set_return_url( $return_url );
		$request->set_is_platform_payment_method();
		$request->set_has_woopay_subscription();
		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( $amount, $params['amount'] );
		$this->assertSame( $currency, $params['currency'] );
		$this->assertSame( $payment_method, $params['payment_method'] );
		$this->assertSame( $customer_id, $params['customer'] );
		$this->assertSame( 'true', $params['confirm'] );
		$this->assertSame( 'manual', $params['capture_method'] );
		$this->assertSame( 'off_session', $params['setup_future_usage'] );
		$this->assertSame( 'Online Payment for Order #1 for shop.example.test', $params['description'] );
		$this->assertSame( 1, $params['metadata']['order_number'] );
		$this->assertCount( 1, $params['level3']['line_items'] );
		$line = $params['level3']['line_items'][0];
		$this->assertSame( 'sku-1', $line['product_code'] );
		$this->assertSame( 1, $line['quantity'] );
		$this->assertSame( 1, $line['unit_cost'] );
		$this->assertSame( 'true', $params['off_session'] );
		$this->assertSame( 'true', $params['is_platform_payment_method'] );
		$this->assertSame( 'true', $params['woopay_has_subscription'] );
		$this->assertSame( [ 'card' ], $params['payment_method_types'] );
		$this->assertSame( $cvc, $params['cvc_confirmation'] );
		$this->assertSame( $return_url, $params['return_url'] );
		$this->assertSame( 'POST', $request->get_method() );
		$this->assertSame( WC_Payments_API_Client::INTENTIONS_API, $request->get_api() );
	}
}
