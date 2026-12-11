<?php
/**
 * Class WooPay_Save_User_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\WooPay\WooPay_Utilities;

/**
 * WooPay_Save_User unit tests.
 */
class WooPay_Save_User_Test extends WCPAY_UnitTestCase {

	/**
	 * Account service before the test.
	 *
	 * @var WC_Payments_Account
	 */
	private $original_account_service;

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

		$this->original_account_service = WC_Payments::get_account_service();
		$mock_account                   = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturn( [] );
		WC_Payments::set_account_service( $mock_account );

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'available_gateways' ] );

		$woopay_utilities = $this->createMock( WooPay_Utilities::class );
		$woopay_utilities->method( 'is_country_available' )->willReturn( true );
		$this->save_user = new WooPay_Save_User();
		$property        = new ReflectionProperty( WooPay_Save_User::class, 'woopay_util' );
		$property->setAccessible( true );
		$property->setValue( $this->save_user, $woopay_utilities );
	}

	public function tear_down() {
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		remove_filter( 'woocommerce_available_payment_gateways', [ $this, 'available_gateways' ] );
		WC_Payments::set_account_service( $this->original_account_service );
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

	public function test_checkout_loads_wc_settings_with_the_save_user_script() {
		$this->save_user->register_checkout_page_scripts();

		$this->assertTrue( wp_script_is( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertContains( 'wc-settings', wp_scripts()->registered['WCPAY_WOOPAY']->deps );
	}
}
