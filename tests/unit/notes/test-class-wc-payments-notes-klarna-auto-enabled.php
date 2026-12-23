<?php
/**
 * Class WC_Payments_Notes_Klarna_Auto_Enabled_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Admin\Notes\Notes;

/**
 * Class WC_Payments_Notes_Klarna_Auto_Enabled tests.
 */
class WC_Payments_Notes_Klarna_Auto_Enabled_Test extends WCPAY_UnitTestCase {
	public function set_up() {
		parent::set_up();
		require_once WCPAY_ABSPATH . 'includes/notes/class-wc-payments-notes-klarna-auto-enabled.php';
	}

	public function tear_down() {
		WC_Payments_Notes_Klarna_Auto_Enabled::possibly_delete_note();
		parent::tear_down();
	}

	public function test_note_content() {
		$note = WC_Payments_Notes_Klarna_Auto_Enabled::get_note();

		$this->assertSame( 'Klarna was turned on automatically', $note->get_title() );
		// Decoded, as WordPress versions differ in how kses writes the entities.
		$this->assertSame(
			'Eligible customers can now choose Klarna at checkout, following your store\'s update to WooPayments ' . WCPAY_VERSION_NUMBER . '. You can turn it off anytime in your <a href="http://example.org/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-klarna">WooPayments settings</a>. <a href="https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/klarna-existing-stores-2027/" rel="noopener noreferrer" target="_blank">Learn more ↗</a>',
			html_entity_decode( $note->get_content(), ENT_QUOTES )
		);
		$this->assertSame( 'woocommerce-payments', $note->get_source() );
		$actions = $note->get_actions();
		$this->assertCount( 1, $actions );
		$this->assertSame( 'Review Klarna settings', $actions[0]->label );
		$this->assertSame( 'http://example.org/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-klarna', $actions[0]->query );
	}

	public function test_note_is_added_once() {
		WC_Payments_Notes_Klarna_Auto_Enabled::possibly_add_note();
		WC_Payments_Notes_Klarna_Auto_Enabled::possibly_add_note();

		$this->assertCount( 1, Notes::load_data_store()->get_notes_with_name( 'wc-payments-notes-klarna-auto-enabled' ) );
	}

	public function test_removes_note_on_extension_deactivation() {
		WC_Payments_Notes_Klarna_Auto_Enabled::get_note()->save();
		$this->assertNotSame( [], Notes::load_data_store()->get_notes_with_name( 'wc-payments-notes-klarna-auto-enabled' ) );

		wcpay_deactivated();

		$this->assertSame( [], Notes::load_data_store()->get_notes_with_name( 'wc-payments-notes-klarna-auto-enabled' ) );
	}
}
