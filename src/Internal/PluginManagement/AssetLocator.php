<?php
/**
 * Class AssetLocator
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\PluginManagement;

/**
 * Decides where the scripts, styles and images of WooPayments are served from. Nothing else should.
 *
 * Only for the files in `dist/`, `assets/` and `includes/subscriptions/assets/`. This is not an extension point.
 */
class AssetLocator {
	/**
	 * Returns the URL of a file.
	 *
	 * @param string $file Path of the file in the plugin, e.g. `dist/index.js`.
	 * @return string
	 */
	public static function get_url( string $file ): string {
		return plugins_url( $file, WCPAY_PLUGIN_FILE );
	}

	/**
	 * Returns the path of a file on disk.
	 *
	 * @param string $file Path of the file in the plugin, e.g. `dist/index.js`.
	 * @return string
	 */
	public static function get_path( string $file ): string {
		return WCPAY_ABSPATH . $file;
	}
}
