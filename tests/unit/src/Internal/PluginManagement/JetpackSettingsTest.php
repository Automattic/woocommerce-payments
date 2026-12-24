<?php
/**
 * Class JetpackSettingsTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\PluginManagement;

use WCPAY_UnitTestCase;
use WCPay\Internal\PluginManagement\JetpackSettings;

/**
 * JetpackSettings unit tests.
 */
class JetpackSettingsTest extends WCPAY_UnitTestCase {
	public function test_sync_settings_add_to_what_jetpack_always_sends() {
		$settings = JetpackSettings::get_sync_settings();

		$this->assertContains( 'Automattic\\Jetpack\\Sync\\Modules\\Callables', $settings['jetpack_sync_modules'] );
		$this->assertContains( 'Automattic\\Jetpack\\Sync\\Modules\\Posts', $settings['jetpack_sync_modules'] );
		$this->assertContains( 'gmt_offset', $settings['jetpack_sync_options_whitelist'] );
	}
}
