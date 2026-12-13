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

	private const ORDER_ID = '123';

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

	public function test_classic_checkout_declares_wc_settings_without_the_blocks_scripts() {
		$this->save_user->register_checkout_page_scripts();

		$this->assertTrue( wp_script_is( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertSame( [ 'wc-settings' ], $this->get_dependencies_declared_beyond_the_build() );
	}

	public function test_block_checkout_page_declares_the_blocks_scripts_the_section_reads() {
		$GLOBALS['post'] = $this->factory->post->create_and_get( [ 'post_content' => '<!-- wp:woocommerce/checkout /-->' ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$this->save_user->register_checkout_page_scripts();
		} finally {
			unset( $GLOBALS['post'] );
		}

		$this->assertSame( [ 'wc-settings', 'wc-blocks-checkout', 'wc-blocks-data-store' ], $this->get_dependencies_declared_beyond_the_build() );
	}

	public function test_pay_for_order_on_the_block_checkout_page_declares_no_blocks_scripts() {
		global $wp;
		$GLOBALS['post']             = $this->factory->post->create_and_get( [ 'post_content' => '<!-- wp:woocommerce/checkout /-->' ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$wp->query_vars['order-pay'] = self::ORDER_ID;

		try {
			$this->save_user->register_checkout_page_scripts();
		} finally {
			unset( $GLOBALS['post'], $wp->query_vars['order-pay'] );
		}

		$this->assertSame( [ 'wc-settings' ], $this->get_dependencies_declared_beyond_the_build() );
	}

	/**
	 * Returns the dependencies `WCPAY_WOOPAY` declares after the ones its built asset file lists.
	 *
	 * The built list depends on whatever `dist/` holds (none in CI, the blocks scripts in a build from before this
	 * change), so it is read the way WooPayments reads it, under a handle of its own, and left out. On WordPress 6.3
	 * and older WooPayments may append `wp-polyfill` to every bundle's list, after the declared ones, so it is left out
	 * of both lists.
	 *
	 * @return array
	 */
	private function get_dependencies_declared_beyond_the_build(): array {
		WC_Payments::register_script_with_dependencies( 'woopay-build-only', 'dist/woopay' );
		$build_dependencies = array_diff( wp_scripts()->registered['woopay-build-only']->deps, [ 'wp-polyfill' ] );
		wp_deregister_script( 'woopay-build-only' );

		$dependencies = array_diff( wp_scripts()->registered['WCPAY_WOOPAY']->deps, [ 'wp-polyfill' ] );

		return array_slice( $dependencies, count( $build_dependencies ) );
	}
}
