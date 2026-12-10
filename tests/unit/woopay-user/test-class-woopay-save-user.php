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

	public function test_order_received_page_registers_the_save_user_assets_without_loading_them() {
		$this->view_checkout_endpoint( [ 'order-received' => '7725' ] );

		[ $scripts, $styles ] = $this->register_checkout_page_scripts();

		$this->assertNotFalse( $scripts->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertNotEmpty( $scripts->get_data( 'WCPAY_WOOPAY', 'data' ) );
		$this->assertNotFalse( $styles->query( 'WCPAY_WOOPAY', 'registered' ) );
		$this->assertFalse( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	public function test_order_pay_page_loads_the_save_user_assets() {
		// WooCommerce renders the payment form when both endpoints are in the request.
		$this->view_checkout_endpoint(
			[
				'order-pay'      => '7727',
				'order-received' => '',
			]
		);

		[ $scripts, $styles ] = $this->register_checkout_page_scripts();

		$this->assertTrue( $scripts->query( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertTrue( $styles->query( 'WCPAY_WOOPAY', 'enqueued' ) );
	}

	/**
	 * Runs the save-user asset registration against fresh registries, so assets other tests enqueued don't count.
	 *
	 * @return array The script and style registries it used.
	 */
	private function register_checkout_page_scripts(): array {
		$original_scripts = $GLOBALS['wp_scripts'] ?? null;
		$original_styles  = $GLOBALS['wp_styles'] ?? null;
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored below.
		$GLOBALS['wp_scripts'] = new WP_Scripts();
		$GLOBALS['wp_styles']  = new WP_Styles();
		try {
			$this->save_user->register_checkout_page_scripts();
			return [ $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] ];
		} finally {
			$GLOBALS['wp_scripts'] = $original_scripts;
			$GLOBALS['wp_styles']  = $original_styles;
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}
}
