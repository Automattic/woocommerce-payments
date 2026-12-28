<?php
/**
 * Guarded stub for WooCommerce Core's experimental SettingsScreen class in unit tests.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace Automattic\WooCommerce\Internal\Admin\Screens\Settings;

if ( ! class_exists( SettingsScreen::class ) ) {
	/**
	 * Minimal stub matching the class existence check in SettingsScreenService::is_screen_available().
	 */
	class SettingsScreen {}
}
