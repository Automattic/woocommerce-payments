<?php
/**
 * Class WC_Payments_Blocks_Payment_Method_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;

/**
 * WC_Payments_Blocks_Payment_Method unit tests.
 */
class WC_Payments_Blocks_Payment_Method_Test extends WCPAY_UnitTestCase {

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
		wp_deregister_script( 'stripe' );
		wp_deregister_script( 'WCPAY_BLOCKS_CHECKOUT' );
		wp_dequeue_style( 'wc-blocks-checkout-style' );
		wp_deregister_style( 'wc-blocks-checkout-style' );
		delete_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME );

		parent::tear_down();
	}

	public function test_registers_under_gateway_id_before_initialize() {
		$registry = new PaymentMethodRegistry();

		$registry->register( new WC_Payments_Blocks_Payment_Method() );

		$this->assertTrue( $registry->is_registered( 'woocommerce_payments' ) );
		$this->assertFalse( $registry->is_registered( '' ) );
	}

	public function test_editor_uses_the_preview_assets_without_stripe() {
		$handles = $this->system_under_test->get_payment_method_script_handles_for_admin();

		$this->assertSame( [ 'WCPAY_BLOCKS_CHECKOUT' ], $handles );
		$this->assertStringEndsWith( '/dist/blocks-checkout-editor.js', wp_scripts()->registered['WCPAY_BLOCKS_CHECKOUT']->src );
		$this->assertNotContains( 'stripe', wp_scripts()->registered['WCPAY_BLOCKS_CHECKOUT']->deps );
		$this->assertStringEndsWith( '/dist/blocks-checkout-editor.css', wp_styles()->registered['wc-blocks-checkout-style']->src );
	}

	/**
	 * @dataProvider stripe_js_flag_provider
	 */
	public function test_get_payment_method_script_handles_registers_stripe_js_for_flag( string $flag_value, string $expected_src, $expected_ver ) {
		update_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME, $flag_value );

		$this->system_under_test->get_payment_method_script_handles();

		$this->assertStringEndsWith( '/dist/blocks-checkout.js', wp_scripts()->registered['WCPAY_BLOCKS_CHECKOUT']->src );
		$this->assertContains( 'stripe', wp_scripts()->registered['WCPAY_BLOCKS_CHECKOUT']->deps );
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
