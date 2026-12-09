<?php
/**
 * WooCommerce inbox remote note service.
 *
 * @package WooCommerce\Payments\Admin
 */

use Automattic\WooCommerce\Admin\Notes\Note;
use WCPay\Exceptions\Rest_Request_Exception;

defined( 'ABSPATH' ) || exit;

/**
 * Class WC_Payments_Remote_Note_Service
 */
class WC_Payments_Remote_Note_Service {
	const NOTE_NAME_PREFIX = 'wc-payments-remote-notes-';

	/**
	 * Domains that note actions may link to outside of WP Admin, including their subdomains.
	 * Notes arrive from the server, so the lists are not filterable.
	 *
	 * @var string[]
	 */
	const ALLOWED_EXTERNAL_DOMAINS = [ 'woo.com', 'woocommerce.com' ];

	/**
	 * Hosts that note actions may link to, matched exactly. Subdomains of wordpress.com are
	 * user sites, so only the listed hosts are allowed.
	 *
	 * @var string[]
	 */
	const ALLOWED_EXTERNAL_HOSTS = [ 'wordpress.com', 'public-api.wordpress.com' ];

	/**
	 * Notes data store.
	 *
	 * @var WC_Data_Store
	 */
	private $note_data_store;

	/**
	 * Class constructor.
	 *
	 * @param WC_Data_Store $note_data_store WC Admin note data store.
	 */
	public function __construct( WC_Data_Store $note_data_store ) {
		$this->note_data_store = $note_data_store;
	}

	/**
	 * Puts the given note data in the inbox if it hasn't been added before.
	 *
	 * @param  array $note_data  Note data from the API.
	 *
	 * @return bool True if the note has been added.
	 *
	 * @throws Rest_Request_Exception If note data is invalid.
	 */
	public function put_note( array $note_data ): bool {
		$note = $this->create_note( $note_data );

		if ( ! $this->can_note_be_added( $note->get_name() ) ) {
			return false;
		}

		$this->note_data_store->create( $note );
		return true;
	}

	/**
	 * Creates a new instance of a note from API note data.
	 *
	 * @param array $note_data The note data to process.
	 *
	 * @return Automattic\WooCommerce\Admin\Notes\WC_Admin_Note|Automattic\WooCommerce\Admin\Notes\Note Note object.
	 *
	 * @throws Rest_Request_Exception If note data is invalid.
	 */
	private function create_note( array $note_data ) {
		if ( ! isset( $note_data['title'], $note_data['content'] ) ) {
			throw new Rest_Request_Exception( 'Invalid note.' );
		}

		$title     = $note_data['title'];
		$content   = $note_data['content'];
		$note_name = self::NOTE_NAME_PREFIX . ( $note_data['name'] ?? md5( $title . $content ) );

		$note = new Note();

		$note->set_title( $title );
		$note->set_content( $content );
		$note->set_content_data( (object) [] );
		$note->set_type( Note::E_WC_ADMIN_NOTE_INFORMATIONAL );
		$note->set_name( $note_name );
		$note->set_source( 'woocommerce-payments' );

		if ( isset( $note_data['actions'] ) && is_array( $note_data['actions'] ) ) {
			foreach ( $note_data['actions'] as $action_key => $action ) {
				if ( ! isset( $action['label'], $action['url'] ) ) {
					throw new Rest_Request_Exception( 'Invalid note.' );
				}

				if ( 'wcpay_settings' === $action['url'] ) {
					$url = WC_Payments_Admin_Settings::get_settings_url();
				} elseif ( isset( $action['url_is_admin'] ) && (bool) $action['url_is_admin'] ) {
					$url = admin_url( $action['url'] );
				} elseif ( $this->is_allowed_external_url( $action['url'] ) ) {
					$url = $action['url'];
				} else {
					throw new Rest_Request_Exception( 'Invalid note.' );
				}

				$note->add_action(
					$note_name . '-' . $action_key,
					$action['label'],
					$url,
					$action['status'] ?? Note::E_WC_ADMIN_NOTE_ACTIONED,
					$action['primary'] ?? false
				);
			}
		}

		return $note;
	}

	/**
	 * Checks whether the URL is an HTTPS URL on an allowed host, or on an allowed domain or its subdomains.
	 *
	 * @param mixed $url URL from the note action.
	 *
	 * @return bool True if the note action may link to the URL.
	 */
	private function is_allowed_external_url( $url ): bool {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if (
			! is_array( $parts )
			// Lowercase only: WooCommerce treats other action URLs as WP Admin paths.
			|| 'https' !== ( $parts['scheme'] ?? '' )
			|| empty( $parts['host'] )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			// Reject URLs that esc_url_raw() would alter, e.g. with whitespace or control characters.
			|| esc_url_raw( $url ) !== $url
		) {
			return false;
		}

		$host = strtolower( $parts['host'] );
		if ( in_array( $host, self::ALLOWED_EXTERNAL_HOSTS, true ) ) {
			return true;
		}

		foreach ( self::ALLOWED_EXTERNAL_DOMAINS as $domain ) {
			if ( $host === $domain || str_ends_with( $host, '.' . $domain ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Deletes all of the notes where names are prefixed with the value of the NOTE_NAME_PREFIX constant.
	 *
	 * @return void
	 */
	public function delete_notes() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_admin_note_actions WHERE name LIKE %s", $wpdb->esc_like( self::NOTE_NAME_PREFIX ) . '%' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}wc_admin_notes WHERE name LIKE %s", $wpdb->esc_like( self::NOTE_NAME_PREFIX ) . '%' ) );
	}

	/**
	 * Checks if the note can be added.
	 *
	 * @param string $note_name Name of the note to add.
	 *
	 * @return boolean True if the note can be added.
	 */
	private function can_note_be_added( string $note_name ): bool {
		$note_ids = $this->note_data_store->get_notes_with_name( $note_name );
		return empty( $note_ids );
	}
}
