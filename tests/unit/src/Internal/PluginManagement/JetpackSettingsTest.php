<?php
/**
 * Class JetpackSettingsTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\PluginManagement;

use Automattic\Jetpack\Identity_Crisis;
use Jetpack_Options;
use WCPAY_UnitTestCase;
use WCPay\Internal\PluginManagement\JetpackSettings;

/**
 * JetpackSettings unit tests.
 */
class JetpackSettingsTest extends WCPAY_UnitTestCase {
	public function test_init_registers_safe_mode_for_woopayments() {
		remove_all_filters( 'jetpack_idc_consumers' );

		JetpackSettings::init();

		$consumers = apply_filters( 'jetpack_idc_consumers', [] );
		$this->assertCount( 1, $consumers );
		$this->assertSame( 'woocommerce-payments', $consumers[0]['slug'] );
		$this->assertSame( 'Safe Mode', $consumers[0]['customContent']()['headerText'] );
	}

	public function test_sync_settings_add_to_what_jetpack_always_sends() {
		$settings = JetpackSettings::get_sync_settings();

		$this->assertContains( 'Automattic\\Jetpack\\Sync\\Modules\\Callables', $settings['jetpack_sync_modules'] );
		$this->assertContains( 'Automattic\\Jetpack\\Sync\\Modules\\Posts', $settings['jetpack_sync_modules'] );
		$this->assertContains( 'gmt_offset', $settings['jetpack_sync_options_whitelist'] );
	}

	public function test_safe_mode_text_names_both_addresses_of_a_copied_store() {
		Jetpack_Options::update_option( 'id', 123 );
		Jetpack_Options::update_option( 'blog_token', 'token.secret' );
		Jetpack_Options::update_option(
			'sync_error_idc',
			array_merge(
				Identity_Crisis::get_sync_error_idc_option(),
				[
					'error_code'       => 'jetpack_url_mismatch',
					'wpcom_home'       => 'original.example/',
					'wpcom_siteurl'    => 'original.example/',
					// Checked just now, so Jetpack does not ask WordPress.com again.
					'last_checked'     => time(),
					'next_check_delay' => DAY_IN_SECONDS,
				]
			)
		);

		$text = JetpackSettings::get_safe_mode_text();

		$this->assertStringContainsString( 'from <hostname>original.example</hostname> to this site <hostname>example.org</hostname>', $text['migrateCardBodyText'] );
		$this->assertStringContainsString( 'for <hostname>example.org</hostname>', $text['startFreshCardBodyText'] );
	}
}
