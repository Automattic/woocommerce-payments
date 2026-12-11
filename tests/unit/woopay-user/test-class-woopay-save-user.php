<?php
/**
 * Class WooPay_Save_User_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WooPay_Save_User unit tests.
 */
class WooPay_Save_User_Test extends WCPAY_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var WooPay_Save_User
	 */
	private $save_user;

	public function set_up() {
		parent::set_up();

		// Loaded only when WooPay is enabled.
		require_once WCPAY_ABSPATH . 'includes/woopay-user/class-woopay-save-user.php';

		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturn( [] );
		WC_Payments::set_account_service( $mock_account );

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'available_gateways' ] );

		// WooPay is available in every country in test mode.
		WC_Payments::mode()->test();
		$this->save_user = new WooPay_Save_User();
	}

	public function tear_down() {
		wp_dequeue_script( 'WCPAY_WOOPAY' );
		wp_dequeue_style( 'WCPAY_WOOPAY' );
		wp_deregister_script( 'WCPAY_WOOPAY' );
		wp_deregister_style( 'WCPAY_WOOPAY' );

		parent::tear_down();
	}

	/**
	 * Makes WooPayments available at checkout.
	 *
	 * @return array
	 */
	public function available_gateways() {
		return [ 'woocommerce_payments' => WC_Payments::get_gateway() ];
	}

	public function test_classic_checkout_loads_wc_settings_without_the_blocks_scripts() {
		$this->save_user->register_checkout_page_scripts();

		$this->assertTrue( wp_script_is( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertContains( 'wc-settings', wp_scripts()->registered['WCPAY_WOOPAY']->deps );
		$this->assertNotContains( 'wc-blocks-checkout', wp_scripts()->registered['WCPAY_WOOPAY']->deps );
	}

	public function test_block_checkout_page_declares_the_blocks_scripts_the_section_reads() {
		$GLOBALS['post'] = $this->factory->post->create_and_get( [ 'post_content' => '<!-- wp:woocommerce/checkout /-->' ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$this->save_user->register_checkout_page_scripts();
		} finally {
			unset( $GLOBALS['post'] );
		}

		$deps = wp_scripts()->registered['WCPAY_WOOPAY']->deps;
		$this->assertContains( 'wc-blocks-checkout', $deps );
		$this->assertContains( 'wc-blocks-data-store', $deps );
	}
}
