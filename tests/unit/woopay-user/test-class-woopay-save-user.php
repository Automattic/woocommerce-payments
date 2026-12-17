<?php
/**
 * Class WooPay_Save_User_Test
 *
 * @package WooCommerce\Payments\Tests
 */

// Test helpers are not autoloaded.
require_once __DIR__ . '/../helpers/trait-wcpay-checkout-endpoint-fixture.php';

/**
 * WooPay_Save_User unit tests.
 */
class WooPay_Save_User_Test extends WCPAY_UnitTestCase {
	use WCPay_Checkout_Endpoint_Fixture;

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
	}

	public function tear_down() {
		wp_dequeue_script( 'WCPAY_WOOPAY' );
		wp_dequeue_style( 'WCPAY_WOOPAY' );
		wp_deregister_script( 'WCPAY_WOOPAY' );
		wp_deregister_style( 'WCPAY_WOOPAY' );

		$this->tear_down_checkout_endpoint_fixture();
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

	public function test_order_received_page_registers_the_save_user_assets_without_loading_them() {
		$this->set_up_store_with_woopay_on();
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertNotEmpty( $scripts->get_data( 'WCPAY_WOOPAY', 'data' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_order_pay_page_loads_the_save_user_assets() {
		$this->set_up_store_with_woopay_on();
		// WooCommerce renders the payment form when both endpoints are in the request.
		$this->view_checkout_endpoint(
			[
				'order-pay'      => '7727',
				'order-received' => '',
			]
		);

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	/**
	 * Some plugins that show the checkout form elsewhere (a community profile tab, for one) filter WooCommerce's
	 * order-received check to true on that form.
	 */
	public function test_checkout_form_another_plugin_reports_as_order_received_loads_the_save_user_assets() {
		$this->set_up_store_with_woopay_on();
		$this->view_checkout_endpoint( [] );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_classic_checkout_declares_wc_settings_without_the_blocks_scripts() {
		$this->set_up_checkout_with_mock_account();

		$this->save_user->register_checkout_page_scripts();

		$this->assertTrue( wp_script_is( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertSame( [ 'wc-settings' ], $this->get_dependencies_declared_beyond_the_build() );
	}

	public function test_block_checkout_page_declares_the_blocks_scripts_the_section_reads() {
		$this->set_up_checkout_with_mock_account();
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
		$this->set_up_checkout_with_mock_account();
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
	 * The setup of the order-received tests (#12662): a store connected to a test-mode account, with WooPay on.
	 */
	private function set_up_store_with_woopay_on() {
		$this->connect_test_mode_account();
		$this->turn_on_woopay( WC_Payments::get_gateway() );
		$this->save_user = new WooPay_Save_User();
	}

	/**
	 * The setup of the dependency tests (#12684): a checkout request with WooPayments available and a mocked account.
	 */
	private function set_up_checkout_with_mock_account() {
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturn( [] );
		WC_Payments::set_account_service( $mock_account );

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'available_gateways' ] );

		// WooPay is available in every country in test mode.
		WC_Payments::mode()->test();
		$this->save_user = new WooPay_Save_User();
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
