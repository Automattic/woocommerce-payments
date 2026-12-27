<?php
/**
 * Class WC_Payments_Payment_Method_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Payment_Method;
use WCPay\Exceptions\API_Exception;
use WCPay\Logger;

/**
 * WC_Payments_Payment_Method_Service unit tests.
 */
class WC_Payments_Payment_Method_Service_Test extends WCPAY_UnitTestCase {
	/**
	 * System under test.
	 *
	 * @var WC_Payments_Payment_Method_Service
	 */
	private $payment_method_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service|MockObject
	 */
	private $mock_order_service;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client    = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_order_service = $this->createMock( WC_Payments_Order_Service::class );

		$this->payment_method_service = new WC_Payments_Payment_Method_Service(
			$this->mock_api_client,
			$this->mock_order_service
		);
	}

	/**
	 * Test get_card_info returns original card_info when order payment method is not WCPay.
	 */
	public function test_get_card_info_returns_original_when_not_wcpay_order() {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( 'some_other_gateway' );

		$original_card_info = [
			'brand' => 'visa',
			'last4' => '1234',
		];

		$result = $this->payment_method_service->get_card_info( $original_card_info, $order );

		$this->assertEquals( $original_card_info, $result );
	}

	/**
	 * Test get_card_info returns original card_info when payment method details are not available.
	 */
	public function test_get_card_info_returns_original_when_no_payment_method_details() {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->mock_order_service
			->method( 'get_payment_method_details' )
			->willReturn( null );

		$order->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( null );

		$original_card_info = [
			'brand' => 'visa',
			'last4' => '1234',
		];

		$result = $this->payment_method_service->get_card_info( $original_card_info, $order );

		$this->assertEquals( $original_card_info, $result );
	}

	/**
	 * @dataProvider provider_missing_or_stale_card_details
	 */
	public function test_get_card_info_handles_api_exception( $cached_details ) {
		$order = new WC_Order();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_ID_META_KEY, 'pm_test_123' );

		$this->mock_order_service->method( 'get_payment_method_details' )->willReturn( $cached_details );
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_test_123' )
			->willThrowException( new API_Exception( 'API Error', 'api_error', 500 ) );

		$original_card_info = [
			'brand' => 'visa',
			'last4' => '0012',
		];

		$result = $this->payment_method_service->get_card_info( $original_card_info, $order );
		ksort( $result );

		$this->assertSame(
			[
				'brand' => 'visa',
				'last4' => '0012',
			],
			$result
		);
	}

	/**
	 * Test get_card_info processes card payment method correctly.
	 */
	public function test_get_card_info_processes_card_payment_method() {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$payment_method_details = [
			'type' => 'card',
			'card' => [
				'brand' => 'visa',
				'last4' => '4242',
			],
		];

		$this->mock_order_service
			->method( 'get_payment_method_details' )
			->willReturn( $payment_method_details );

		$original_card_info = [];

		$result = $this->payment_method_service->get_card_info( $original_card_info, $order );

		$expected = [
			'brand' => 'visa',
			'last4' => '4242',
		];

		$this->assertEquals( $expected, $result );
	}

	/**
	 * Test get_card_info processes card_present payment method correctly.
	 *
	 * Also tests cache.
	 */
	public function test_get_card_info_processes_card_present_payment_method() {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$payment_method_details = [
			'type'         => 'card_present',
			'card_present' => [
				'brand'   => 'visa',
				'last4'   => '4242',
				'receipt' => [
					'account_type'               => 'credit',
					'dedicated_file_name'        => 'A0000000031010',
					'application_preferred_name' => 'VISA',
				],
			],
		];

		$this->mock_order_service
			->method( 'get_payment_method_details' )
			->willReturn( $payment_method_details );

		$original_card_info = [];

		$result = $this->payment_method_service->get_card_info( $original_card_info, $order );

		$expected = [
			'brand'        => 'visa',
			'last4'        => '4242',
			'account_type' => 'credit',
			'aid'          => 'A0000000031010',
			'app_name'     => 'VISA',
		];

		$this->assertEquals( $expected, $result );
	}

	public function test_get_card_info_prefers_terminal_network_for_card_present_payment_method() {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$payment_method_details = [
			'type'         => 'card_present',
			'card_present' => [
				'brand'   => 'visa',
				'network' => 'eftpos_au',
				'last4'   => '0978',
			],
		];

		$this->mock_order_service
			->method( 'get_payment_method_details' )
			->willReturn( $payment_method_details );

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame( 'eftpos_au', $result['brand'] );
		$this->assertSame( '0978', $result['last4'] );
		$this->assertSame( WC_Payments_Utils::get_terminal_card_brand_icon_base64( 'eftpos_au' ), $result['icon'] );
	}

	public function test_get_card_info_uses_brand_for_unsupported_card_present_network() {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$payment_method_details = [
			'type'         => 'card_present',
			'card_present' => [
				'brand'   => 'visa',
				'network' => 'unsupported_network',
				'last4'   => '0978',
			],
		];

		$this->mock_order_service
			->method( 'get_payment_method_details' )
			->willReturn( $payment_method_details );

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame( 'visa', $result['brand'] );
		$this->assertSame( '0978', $result['last4'] );
		$this->assertArrayNotHasKey( 'icon', $result );
	}

	/**
	 * @dataProvider provider_missing_or_stale_card_details
	 */
	public function test_get_card_info_caches_payment_method_details( $cached_details ) {
		$order = new WC_Order();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_ID_META_KEY, 'pm_test_123' );
		if ( $cached_details ) {
			$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_DETAILS_META_KEY, wp_json_encode( $cached_details ) );
		}
		$order_id = $order->save();
		$service  = new WC_Payments_Payment_Method_Service( $this->mock_api_client, WC_Payments::get_order_service() );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_test_123' )
			->willReturn(
				[
					'id'   => 'pm_test_123',
					'type' => Payment_Method::CARD,
					'card' => [
						'brand' => 'visa',
						'last4' => '0042',
					],
				]
			);

		$result = $service->get_card_info( [], $order );
		ksort( $result );

		$this->assertSame(
			[
				'brand' => 'visa',
				'last4' => '0042',
			],
			$result
		);

		// Read the backing store so an in-process metadata cache cannot satisfy the persistence assertion.
		$stored_json = $this->get_stored_meta( $order_id, '_wcpay_payment_method_details' );

		$this->assertNotNull( $stored_json );

		$stored = json_decode( $stored_json, true, 512, JSON_THROW_ON_ERROR );
		ksort( $stored );
		ksort( $stored['card'] );

		$this->assertSame(
			[
				'card' => [
					'brand' => 'visa',
					'last4' => '0042',
				],
				'id'   => 'pm_test_123',
				'type' => 'card',
			],
			$stored
		);

		$reloaded_order = new WC_Order( $order_id );
		$cached_result  = $service->get_card_info( [], $reloaded_order );
		ksort( $cached_result );

		$this->assertSame(
			[
				'brand' => 'visa',
				'last4' => '0042',
			],
			$cached_result
		);
	}

	public function provider_missing_or_stale_card_details(): array {
		return [
			'no cached details' => [ null ],
			'replaced card'     => [
				[
					'id'   => 'pm_old_card',
					'type' => Payment_Method::CARD,
					'card' => [
						'brand' => 'mastercard',
						'last4' => '4444',
					],
				],
			],
		];
	}

	/**
	 * @dataProvider provider_failed_card_refresh
	 */
	public function test_failed_refresh_returns_blank_card_details( $response ) {
		$order = new WC_Order();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_ID_META_KEY, 'pm_new_card' );
		$this->mock_order_service->method( 'get_payment_method_details' )->willReturn( [ 'id' => 'pm_old_card' ] );
		$this->mock_order_service->expects( $this->never() )->method( 'store_payment_method_details' );
		$lookup = $this->mock_api_client->expects( $this->once() )->method( 'get_payment_method' )->with( 'pm_new_card' );
		if ( $response instanceof API_Exception ) {
			$lookup->willThrowException( $response );
		} else {
			$lookup->willReturn( $response );
		}

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame(
			[
				'brand' => '',
				'last4' => '',
			],
			$result
		);
	}

	public function provider_failed_card_refresh(): array {
		return [
			'API error'             => [ new API_Exception( 'API Error', 'api_error', 503 ) ],
			'HTML response'         => [ '<html>Service unavailable</html>' ],
			'missing type'          => [ [ 'id' => 'pm_new_card' ] ],
			'typed without payload' => [
				[
					'id'   => 'pm_new_card',
					'type' => 'card',
				],
			],
		];
	}

	public function test_subscription_refreshes_copied_charge_details_from_the_active_token() {
		$order = $this->subscription_with_active_card( 'pm_old_card' );
		$this->mock_order_service->method( 'get_payment_method_details' )->willReturn(
			[
				'type' => Payment_Method::CARD,
				'card' => [
					'brand' => 'mastercard',
					'last4' => '4444',
				],
			]
		);
		$this->mock_api_client->expects( $this->once() )->method( 'get_payment_method' )->with( 'pm_active' )->willReturn(
			[
				'id'   => 'pm_active',
				'type' => Payment_Method::CARD,
				'card' => [
					'brand' => 'visa',
					'last4' => '4242',
				],
			]
		);

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame( 'visa', $result['brand'] );
		$this->assertSame( '4242', $result['last4'] );
	}

	public function test_subscription_consults_the_active_token_when_the_cache_is_empty() {
		$order = $this->subscription_with_active_card( 'pm_declined' );
		$this->mock_order_service->method( 'get_payment_method_details' )->willReturn( null );
		$this->mock_api_client->expects( $this->once() )->method( 'get_payment_method' )->with( 'pm_active' )->willReturn(
			[
				'id'   => 'pm_active',
				'type' => Payment_Method::CARD,
				'card' => [
					'brand' => 'visa',
					'last4' => '4242',
				],
			]
		);

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame( 'visa', $result['brand'] );
		$this->assertSame( '4242', $result['last4'] );
	}

	public function test_declined_subscription_change_keeps_the_active_card() {
		$order = $this->subscription_with_active_card( 'pm_declined' );
		$this->mock_order_service->method( 'get_payment_method_details' )->willReturn(
			[
				'id'   => 'pm_active',
				'type' => Payment_Method::CARD,
				'card' => [
					'brand' => 'visa',
					'last4' => '4242',
				],
			]
		);
		$this->mock_api_client->expects( $this->never() )->method( 'get_payment_method' );

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame( '4242', $result['last4'] );
	}

	/**
	 * @dataProvider provider_cached_details_kept
	 */
	public function test_get_card_info_keeps_cached_details( $cached_payment_method_id, $payment_method_id ) {
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( $payment_method_id );

		$payment_method_details = [
			'type' => Payment_Method::CARD,
			'card' => [
				'brand' => 'visa',
				'last4' => '4242',
			],
		];
		if ( null !== $cached_payment_method_id ) {
			$payment_method_details['id'] = $cached_payment_method_id;
		}

		$this->mock_order_service
			->method( 'get_payment_method_details' )
			->willReturn( $payment_method_details );

		$this->mock_api_client
			->expects( $this->never() )
			->method( 'get_payment_method' );

		$result = $this->payment_method_service->get_card_info( [], $order );

		$this->assertSame(
			[
				'brand' => 'visa',
				'last4' => '4242',
			],
			$result
		);
	}

	public function provider_cached_details_kept(): array {
		return [
			'same payment method'          => [ 'pm_current_card', 'pm_current_card' ],
			'charge details without an ID' => [ null, 'pm_current_card' ],
			'missing order method ID'      => [ 'pm_current_card', '' ],
			'invalid order method ID'      => [ 'pm_current_card', [ 'pm_invalid' ] ],
		];
	}

	private function subscription_with_active_card( string $payment_method_id ): WC_Order {
		$token = WC_Helper_Token::create_token( 'pm_active' );
		$order = $this->createMock( WC_Order::class );
		$order->method( 'get_type' )->willReturn( 'shop_subscription' );
		$order->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->method( 'get_payment_tokens' )->willReturn( [ $token->get_id() ] );
		$order->method( 'get_meta' )->with( '_payment_method_id' )->willReturn( $payment_method_id );

		return $order;
	}
}
