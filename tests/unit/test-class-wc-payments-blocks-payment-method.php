<?php
/**
 * Class WC_Payments_Blocks_Payment_Method_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

require_once __DIR__ . '/helpers/trait-wcpay-checkout-endpoint-fixture.php';

/**
 * WC_Payments_Blocks_Payment_Method unit tests.
 */
class WC_Payments_Blocks_Payment_Method_Test extends WCPAY_UnitTestCase {
	use WCPay_Checkout_Endpoint_Fixture;

	/**
	 * @var WC_Payments_Blocks_Payment_Method
	 */
	private $system_under_test;

	public function set_up() {
		parent::set_up();

		$this->system_under_test = new WC_Payments_Blocks_Payment_Method();
		$this->system_under_test->initialize();
		wp_deregister_script( 'stripe' );
	}

	public function tear_down() {
		$this->tear_down_checkout_endpoint_fixture();
		wp_deregister_script( 'stripe' );
		wp_deregister_script( 'WCPAY_BLOCKS_CHECKOUT' );
		delete_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME );

		parent::tear_down();
	}

	public function test_order_received_page_loads_the_checkout_style() {
		// A product offer on the receipt shows the WooPay and express checkout buttons, whose rules ship in this style.
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );

		$styles = $this->with_fresh_styles( [ $this->system_under_test, 'get_payment_method_script_handles' ] );

		$this->assertTrue( $styles->query( 'wc-blocks-checkout-style', 'enqueued' ) );
	}

	/**
	 * Runs a callback against a fresh style registry, so styles other tests enqueued don't count.
	 *
	 * @param callable $callback Callback.
	 * @return WP_Styles The registry the callback used.
	 */
	private function with_fresh_styles( callable $callback ) {
		$original             = $GLOBALS['wp_styles'] ?? null;
		$GLOBALS['wp_styles'] = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		try {
			$callback();
			return $GLOBALS['wp_styles'];
		} finally {
			$GLOBALS['wp_styles'] = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the original.
		}
	}

	public function test_registers_under_gateway_id_before_initialize() {
		$registry = new PaymentMethodRegistry();

		$registry->register( new WC_Payments_Blocks_Payment_Method() );

		$this->assertTrue( $registry->is_registered( 'woocommerce_payments' ) );
		$this->assertFalse( $registry->is_registered( '' ) );
	}

	/**
	 * @dataProvider stripe_js_flag_provider
	 */
	public function test_get_payment_method_script_handles_registers_stripe_js_for_flag( string $flag_value, string $expected_src, $expected_ver ) {
		update_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME, $flag_value );

		$this->system_under_test->get_payment_method_script_handles();

		$this->assertSame( $expected_src, wp_scripts()->registered['stripe']->src );
		$this->assertSame( $expected_ver, wp_scripts()->registered['stripe']->ver );
	}

	public function stripe_js_flag_provider(): array {
		return [
			'flag off' => [ '0', 'https://js.stripe.com/v3/', '3.0' ],
			'flag on'  => [ '1', 'https://js.stripe.com/dahlia/stripe.js', null ],
		];
	}
}
