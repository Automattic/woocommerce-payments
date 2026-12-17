<?php
/**
 * Class WCPay_Multi_Currency_Admin_Notices_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WCPay\MultiCurrency\AdminNotices unit tests.
 */
class WCPay_Multi_Currency_Admin_Notices_Tests extends WCPAY_UnitTestCase {
	/**
	 * WCPay\MultiCurrency\AdminNotices instance.
	 *
	 * @var WCPay\MultiCurrency\AdminNotices
	 */
	private $admin_notices;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->admin_notices = new WCPay\MultiCurrency\AdminNotices();
		$this->admin_notices->init_hooks();
	}

	public function test_admin_notices_displays_currency_changed_notice() {
		wp_set_current_user( 1 );

		$currencies = [ 'Canadian dollar', 'Euro', 'Monopoly money' ];
		update_option( 'wcpay_multi_currency_show_store_currency_changed_notice', $currencies );
		$regex = '/The following currencies are set to manual rates and may need updates: Canadian dollar, Euro, Monopoly money/';

		$original_server        = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=wc-settings';
		try {
			$this->admin_notices->admin_notices();
			$this->expectOutputRegex( $regex );
		} finally {
			$_SERVER = $original_server;
		}
	}

	public function test_admin_notices_hides_currency_changed_notice() {
		wp_set_current_user( 1 );

		$currencies = [ 'Canadian dollar', 'Euro', 'Monopoly money' ];
		update_option( 'wcpay_multi_currency_show_store_currency_changed_notice', $currencies );
		$_GET['_wcpay_multi_currency_notice_nonce'] = wp_create_nonce( 'wcpay_multi_currency_hide_notices_nonce' );
		$_GET['wcpay-multi-currency-hide-notice']   = 'currency_changed';

		$this->admin_notices->hide_notices();
		$this->admin_notices->admin_notices();
		$this->expectOutputString( '' );
	}
}
