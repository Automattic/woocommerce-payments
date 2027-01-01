<?php
/**
 * Class Bundled_Subscriptions_Leftovers_Removal_Test
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Migrations;

use Automattic\WooCommerce\Admin\Notes\Note;
use Automattic\WooCommerce\Admin\Notes\Notes;
use WC_Data_Store;
use WC_Payments_Features;
use WCPAY_UnitTestCase;

/**
 * WCPay\Migrations\Bundled_Subscriptions_Leftovers_Removal unit tests.
 */
class Bundled_Subscriptions_Leftovers_Removal_Test extends WCPAY_UnitTestCase {
	const NOTE_NAME = 'wc-payments-notes-stripe-billing-deprecation';

	/**
	 * @var Bundled_Subscriptions_Leftovers_Removal
	 */
	private $migration;

	public function set_up() {
		parent::set_up();

		$this->migration = new Bundled_Subscriptions_Leftovers_Removal();
		Notes::delete_notes_with_name( self::NOTE_NAME );
	}

	public function tear_down() {
		Notes::delete_notes_with_name( self::NOTE_NAME );
		delete_option( 'woocommerce_woocommerce_payments_version' );
		delete_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME );

		parent::tear_down();
	}

	/**
	 * @return array
	 */
	public function provide_previous_versions(): array {
		return [
			'older version'          => [ '10.2.0', 0 ],
			'missing stored version' => [ null, 0 ],
			'migration already ran'  => [ '11.5.0', 1 ],
			'updating from 11.4'     => [ '11.4.0', 0 ],
		];
	}

	/**
	 * @dataProvider provide_previous_versions
	 */
	public function test_removes_the_note_only_when_upgrading_from_before_the_migration( ?string $previous_version, int $expected_notes ) {
		if ( null === $previous_version ) {
			delete_option( 'woocommerce_woocommerce_payments_version' );
		} else {
			update_option( 'woocommerce_woocommerce_payments_version', $previous_version );
		}
		$this->create_note();

		$this->migration->maybe_migrate();

		$this->assertCount( $expected_notes, $this->get_note_ids() );
	}

	public function test_removes_the_note_through_the_plugin_update_hook() {
		// Older than the running plugin, so the update hook fires.
		update_option( 'woocommerce_woocommerce_payments_version', '11.2.0' );
		$this->create_note();

		\WC_Payments::install_actions();

		$this->assertSame( [], $this->get_note_ids() );
	}

	public function test_upgrading_removes_the_onboarding_options_and_keeps_the_built_in_subscriptions_option_for_downgrades() {
		update_option( 'woocommerce_woocommerce_payments_version', '11.3.0' );
		update_option( 'wcpay_check_subscriptions_eligibility_after_onboarding', true );
		update_option( 'wcpay_subscription_onboarding_products', [ 1 ] );
		update_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, '1' );

		$this->migration->maybe_migrate();

		$this->assertFalse( get_option( 'wcpay_check_subscriptions_eligibility_after_onboarding' ) );
		$this->assertFalse( get_option( 'wcpay_subscription_onboarding_products' ) );
		$this->assertSame( '1', get_option( '_wcpay_feature_subscriptions' ) );
	}

	private function create_note() {
		$note = new Note();
		$note->set_name( self::NOTE_NAME );
		$note->save();
	}

	private function get_note_ids() {
		return ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( self::NOTE_NAME );
	}
}
