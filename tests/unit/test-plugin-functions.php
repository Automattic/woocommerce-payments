<?php
/**
 * Class Plugin_Functions_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Admin\Notes\DataStore;
use WCPay\Fraud_Prevention\Fraud_Risk_Tools;
use WCPay\MultiCurrency\Notes\NoteMultiCurrencyAvailable;
use WCPay\Tracker;

/**
 * Global functions that only code outside WooPayments calls.
 */
class Plugin_Functions_Test extends WCPAY_UnitTestCase {
	public function test_wcpay_multi_currency_onboarding_check_is_true_on_the_setup_page() {
		$original_server         = $_SERVER;
		$_SERVER['HTTP_REFERER'] = 'https://example.org/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fmulti-currency-setup';
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );

		try {
			$this->assertTrue( wcpay_multi_currency_onboarding_check() );
		} finally {
			$_SERVER = $original_server;
		}
	}

	public function test_wcpay_multi_currency_deactivated_removes_the_note() {
		NoteMultiCurrencyAvailable::get_note()->save();

		wcpay_multi_currency_deactivated();

		$this->assertSame( [], ( new DataStore() )->get_notes_with_name( 'wc-payments-notes-multi-currency-available' ) );
	}

	public function test_wc_payments_fraud_risk_tools_returns_the_instance() {
		$this->assertSame( Fraud_Risk_Tools::instance(), WC_Payments_Fraud_Risk_Tools() );
	}

	public function test_record_tracker_events_empties_the_queue() {
		Tracker::track_admin( 'wcpay_test_event' );

		\WCPay\record_tracker_events();

		$this->assertSame( [], Tracker::get_admin_events() );
	}
}
