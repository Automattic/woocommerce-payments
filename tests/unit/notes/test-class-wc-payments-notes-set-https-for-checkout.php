<?php
/**
 * Class WC_Payments_Notes_Set_Https_For_Checkout_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Admin\Notes\DataStore;

/**
 * Class WC_Payments_Notes_Set_Https_For_Checkout tests.
 */
class WC_Payments_Notes_Set_Https_For_Checkout_Test extends WCPAY_UnitTestCase {
	public function test_removes_note_on_extension_deactivation() {
		if ( version_compare( WC_VERSION, '4.4.0', '>=' ) ) {
			require_once WCPAY_ABSPATH . 'includes/notes/class-wc-payments-notes-set-https-for-checkout.php';
			$note_id = WC_Payments_Notes_Set_Https_For_Checkout::NOTE_NAME;
			WC_Payments_Notes_Set_Https_For_Checkout::get_note()->save();
			$this->assertNotSame( [], ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( $note_id ) );

			// Trigger WCPay extension deactivation callback.
			wcpay_deactivated();

			$this->assertSame( [], ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( $note_id ) );
		} else {
			$this->markTestSkipped( 'The used WC components are not backward compatible' );
		}
	}

	public function test_adds_note_in_hook() {
		if ( version_compare( WC_VERSION, '4.4.0', '<' ) ) {
			$this->markTestSkipped( 'The used WC components are not backward compatible' );
		}

		require_once WCPAY_ABSPATH . 'includes/notes/class-wc-payments-notes-set-https-for-checkout.php';
		$data_store = new DataStore();
		$note_name  = WC_Payments_Notes_Set_Https_For_Checkout::NOTE_NAME;
		$this->assertSame( [], $data_store->get_notes_with_name( $note_name ) );

		$this->add_notes_for_checkout( 'https://example.org', 'no' );
		$this->assertSame( [], $data_store->get_notes_with_name( $note_name ) );

		$this->add_notes_for_checkout( 'http://example.org', 'yes' );
		$this->assertSame( [], $data_store->get_notes_with_name( $note_name ) );

		$this->add_notes_for_checkout( 'http://example.org', 'no' );
		$this->assertCount( 1, $data_store->get_notes_with_name( $note_name ) );
	}

	/**
	 * Run the notes hook with the supplied checkout settings.
	 *
	 * @param string $home The storefront home URL.
	 * @param string $force_ssl The force SSL checkout option.
	 */
	private function add_notes_for_checkout( string $home, string $force_ssl ): void {
		$home_url = static fn () => $home;
		$ssl      = static fn () => $force_ssl;
		add_filter( 'pre_option_home', $home_url, PHP_INT_MAX );
		add_filter( 'pre_option_woocommerce_force_ssl_checkout', $ssl, PHP_INT_MAX );

		try {
			WC_Payments::add_woo_admin_notes();
		} finally {
			remove_filter( 'pre_option_home', $home_url, PHP_INT_MAX );
			remove_filter( 'pre_option_woocommerce_force_ssl_checkout', $ssl, PHP_INT_MAX );
		}
	}
}
