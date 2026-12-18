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

		$this->connect_test_mode_account();
		$this->turn_on_woopay( WC_Payments::get_gateway() );
		$this->save_user = new WooPay_Save_User();
	}

	public function tear_down() {
		$this->tear_down_checkout_endpoint_fixture();
		parent::tear_down();
	}

	public function test_classic_checkout_declares_wc_settings_without_the_blocks_scripts() {
		$this->view_checkout_endpoint( [], '<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->' );

		[ $scripts ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertSame( [ 'wc-settings' ], $this->get_dependencies_declared_beyond_the_build( $scripts ) );
	}

	public function test_block_checkout_page_declares_the_blocks_scripts_the_section_reads() {
		$this->view_checkout_endpoint( [] );

		[ $scripts ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertSame( [ 'wc-settings', 'wc-blocks-checkout', 'wc-blocks-data-store' ], $this->get_dependencies_declared_beyond_the_build( $scripts ) );
	}

	public function test_pay_for_order_on_the_block_checkout_page_declares_no_blocks_scripts() {
		$this->view_checkout_endpoint( [ 'order-pay' => '7727' ] );

		[ $scripts ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertSame( [ 'wc-settings' ], $this->get_dependencies_declared_beyond_the_build( $scripts ) );
	}

	public function test_checkout_block_loads_save_user_for_the_old_receipt_slug() {
		$this->rename_receipt_endpoint();
		$this->view_checkout_endpoint( [ 'order-received' => '' ] );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertSame( [ 'wc-settings', 'wc-blocks-checkout', 'wc-blocks-data-store' ], $this->get_dependencies_declared_beyond_the_build( $scripts ) );
	}

	public function test_checkout_block_skips_save_user_on_the_renamed_receipt() {
		$this->rename_receipt_endpoint();
		$this->view_checkout_endpoint( [ 'thanks' => '7725' ] );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_classic_checkout_still_treats_the_old_receipt_slug_as_a_receipt() {
		$this->rename_receipt_endpoint();
		$this->view_checkout_endpoint( [ 'order-received' => '' ], '[woocommerce_checkout]' );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_order_received_page_registers_the_save_user_assets_without_loading_them() {
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertNotEmpty( $scripts->get_data( 'WCPAY_WOOPAY', 'data' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_order_pay_page_loads_the_save_user_assets() {
		// With both endpoints in the request the assets still load: the shortcode checkout gives order-pay priority and can show the payment form.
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
		$this->view_checkout_endpoint( [] );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		[ $scripts, $styles ] = $this->run_in_fresh_registries( [ $this->save_user, 'register_checkout_page_scripts' ] );

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	private function rename_receipt_endpoint() {
		add_filter(
			'woocommerce_get_query_vars',
			static function ( $vars ) {
				$vars['order-received'] = 'thanks';
				return $vars;
			}
		);
		add_filter(
			'query_vars',
			static function ( $vars ) {
				$vars[] = 'thanks';
				return $vars;
			}
		);
	}

	/**
	 * Returns the dependencies `WCPAY_WOOPAY` declares after the ones its built asset file lists.
	 *
	 * The built list depends on whatever `dist/` holds (none in CI, the blocks scripts in a build from before this
	 * change), so it is read the way WooPayments reads it, under a handle of its own, and left out. On WordPress 6.3
	 * and older WooPayments may append `wp-polyfill` to every bundle's list, after the declared ones, so it is left out
	 * of both lists.
	 *
	 * @param WP_Scripts $scripts The registry the section's script was registered in.
	 * @return array
	 */
	private function get_dependencies_declared_beyond_the_build( WP_Scripts $scripts ): array {
		[ $build_only ]     = $this->run_in_fresh_registries(
			static function () {
				WC_Payments::register_script_with_dependencies( 'woopay-build-only', 'dist/woopay' );
			}
		);
		$build_dependencies = array_diff( $build_only->registered['woopay-build-only']->deps, [ 'wp-polyfill' ] );

		$dependencies = array_diff( $scripts->registered['WCPAY_WOOPAY']->deps, [ 'wp-polyfill' ] );

		return array_slice( $dependencies, count( $build_dependencies ) );
	}
}
