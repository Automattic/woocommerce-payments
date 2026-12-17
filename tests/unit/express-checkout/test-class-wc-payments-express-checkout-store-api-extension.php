<?php
/**
 * Class WC_Payments_Express_Checkout_Store_API_Extension_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;

/**
 * Unit tests for the Store API cart extension that surfaces the ECE method
 * list filtered against the cart's currency.
 */
class WC_Payments_Express_Checkout_Store_API_Extension_Test extends WCPAY_UnitTestCase {

	/**
	 * Mock helper.
	 *
	 * @var WC_Payments_Express_Checkout_Button_Helper|MockObject
	 */
	private $mock_helper;

	/**
	 * Mock gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_gateway;

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Express_Checkout_Store_API_Extension
	 */
	private $extension;

	public function set_up() {
		parent::set_up();
		$this->mock_helper  = $this->createMock( WC_Payments_Express_Checkout_Button_Helper::class );
		$this->mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$this->extension    = new WC_Payments_Express_Checkout_Store_API_Extension(
			$this->mock_helper,
			$this->mock_gateway
		);
	}

	public function test_extend_cart_data_includes_payment_request_when_enabled() {
		$this->mock_gateway->method( 'is_payment_request_enabled' )->willReturn( true );
		$this->mock_helper->method( 'can_use_amazon_pay' )->willReturn( false );

		$result = $this->extension->extend_cart_data();

		$this->assertSame(
			[
				'express_checkout_methods' => [ 'payment_request' ],
				'setup_future_usage'       => null,
			],
			$result
		);
	}

	public function test_extend_cart_data_includes_amazon_pay_when_can_use() {
		$this->mock_gateway->method( 'is_payment_request_enabled' )->willReturn( false );
		$this->mock_helper->method( 'can_use_amazon_pay' )->willReturn( true );

		$result = $this->extension->extend_cart_data();

		$this->assertSame(
			[
				'express_checkout_methods' => [ 'amazon_pay' ],
				'setup_future_usage'       => null,
			],
			$result
		);
	}

	public function test_extend_cart_data_includes_both_when_both_pass() {
		$this->mock_gateway->method( 'is_payment_request_enabled' )->willReturn( true );
		$this->mock_helper->method( 'can_use_amazon_pay' )->willReturn( true );

		$result = $this->extension->extend_cart_data();

		$this->assertSame(
			[
				'express_checkout_methods' => [ 'payment_request', 'amazon_pay' ],
				'setup_future_usage'       => null,
			],
			$result
		);
	}

	public function test_extend_cart_data_returns_empty_list_when_neither_passes() {
		$this->mock_gateway->method( 'is_payment_request_enabled' )->willReturn( false );
		$this->mock_helper->method( 'can_use_amazon_pay' )->willReturn( false );

		$result = $this->extension->extend_cart_data();

		$this->assertSame(
			[
				'express_checkout_methods' => [],
				'setup_future_usage'       => null,
			],
			$result
		);
	}

	public function test_extend_cart_data_carries_the_setup_future_usage_for_the_cart() {
		$this->mock_gateway->method( 'is_payment_request_enabled' )->willReturn( false );
		$extension = new WC_Payments_Express_Checkout_Store_API_Extension(
			WC_Payments::get_express_checkout_helper(),
			$this->mock_gateway
		);

		// Store API cart requests have no cart or checkout page context.
		$previous_subscription_state = WC_Subscriptions_Cart::cart_contains_subscription();
		$contexts                    = [];
		$record_context              = static function ( $usage, $context ) use ( &$contexts ) {
			$contexts[] = $context;
			return $usage;
		};
		add_filter( 'wcpay_express_checkout_setup_future_usage', $record_context, 10, 2 );
		try {
			WC_Subscriptions_Cart::set_cart_contains_subscription( true );
			$subscription_data = $extension->extend_cart_data();
			WC_Subscriptions_Cart::set_cart_contains_subscription( false );
			$plain_cart_data = $extension->extend_cart_data();
		} finally {
			remove_filter( 'wcpay_express_checkout_setup_future_usage', $record_context );
			WC_Subscriptions_Cart::set_cart_contains_subscription( $previous_subscription_state );
		}

		$this->assertSame( 'off_session', $subscription_data['setup_future_usage'] );
		$this->assertNull( $plain_cart_data['setup_future_usage'] );
		$this->assertSame( [ 'cart', 'cart' ], $contexts );
	}

	public function test_extend_cart_schema_describes_the_methods_field() {
		$schema = $this->extension->extend_cart_schema();

		$this->assertArrayHasKey( 'express_checkout_methods', $schema );
		$this->assertSame( 'array', $schema['express_checkout_methods']['type'] );
		$this->assertSame( 'string', $schema['express_checkout_methods']['items']['type'] );
		$this->assertTrue( $schema['express_checkout_methods']['readonly'] );
	}

	public function test_extend_cart_schema_describes_the_setup_future_usage_field() {
		$schema = $this->extension->extend_cart_schema();

		$this->assertArrayHasKey( 'setup_future_usage', $schema );
		$this->assertSame( [ 'string', 'null' ], $schema['setup_future_usage']['type'] );
		$this->assertSame( [ 'off_session', null ], $schema['setup_future_usage']['enum'] );
		$this->assertTrue( $schema['setup_future_usage']['readonly'] );
	}
}
