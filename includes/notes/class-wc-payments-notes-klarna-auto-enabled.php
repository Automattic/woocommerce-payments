<?php
/**
 * Tells the merchant that Klarna was turned on automatically.
 *
 * @package WooCommerce\Payments\Admin
 */

use Automattic\WooCommerce\Admin\Notes\Note;
use Automattic\WooCommerce\Admin\Notes\NoteTraits;

defined( 'ABSPATH' ) || exit;

/**
 * Class WC_Payments_Notes_Klarna_Auto_Enabled
 *
 * Added once, when the Klarna auto-enablement promotion turns Klarna on. Dismissing it only removes the note;
 * the promotion's other notices are dismissed separately.
 */
class WC_Payments_Notes_Klarna_Auto_Enabled {
	use NoteTraits;

	/**
	 * Name of the note for use in the database.
	 */
	const NOTE_NAME = 'wc-payments-notes-klarna-auto-enabled';

	/**
	 * Explains the change to merchants whose store had Klarna turned on automatically.
	 */
	const LEARN_MORE_URL = 'https://woocommerce.com/document/woopayments/payment-methods/buy-now-pay-later/klarna-existing-stores-2027/';

	/**
	 * Get the note. Added in the request that turns Klarna on, so the running version is the one that did.
	 *
	 * @return Note
	 */
	public static function get_note() {
		$settings_url = WC_Payments_Admin_Settings::get_classic_settings_url( [ 'anchor' => rawurlencode( '#payment-method-klarna' ) ] );

		$note = new Note();

		$note->set_title( __( 'Klarna was turned on automatically', 'woocommerce-payments' ) );
		$note->set_content(
			WC_Payments_Utils::esc_interpolated_html(
				sprintf(
					/* translators: %s: WooPayments version, e.g. 11.4.0. The arrow marks a link that opens in a new tab: notes can't use the ExternalLink icon. */
					__( "Eligible customers can now choose Klarna at checkout, following your store's update to WooPayments %s. You can turn it off anytime in your <settings_link>WooPayments settings</settings_link>. <learn_more_link>Learn more ↗</learn_more_link>", 'woocommerce-payments' ),
					WCPAY_VERSION_NUMBER
				),
				[
					'settings_link'   => '<a href="' . esc_url( $settings_url ) . '">',
					'learn_more_link' => '<a href="' . esc_url( self::LEARN_MORE_URL ) . '" rel="noopener noreferrer" target="_blank">',
				]
			)
		);
		$note->set_content_data( (object) [] );
		$note->set_type( Note::E_WC_ADMIN_NOTE_INFORMATIONAL );
		$note->set_name( self::NOTE_NAME );
		$note->set_source( 'woocommerce-payments' );
		// With a single action, the Inbox also links the note's title to it.
		$note->add_action(
			self::NOTE_NAME,
			__( 'Review Klarna settings', 'woocommerce-payments' ),
			$settings_url,
			Note::E_WC_ADMIN_NOTE_UNACTIONED,
			true
		);

		return $note;
	}
}
