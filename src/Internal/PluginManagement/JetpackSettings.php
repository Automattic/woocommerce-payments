<?php
/**
 * Class JetpackSettings
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\PluginManagement;

use Automattic\Jetpack\Config;
use Automattic\Jetpack\Connection\Package_Version;
use Automattic\Jetpack\Identity_Crisis;
use Automattic\Jetpack\Sync\Actions;
use Automattic\Jetpack\Sync\Data_Settings;

/**
 * Sets up the Jetpack packages WooPayments uses.
 */
class JetpackSettings {
	/**
	 * Sets up the connection, Safe Mode and Sync. Jetpack applies this on `plugins_loaded` with priority 2, so call it before.
	 *
	 * @return void
	 */
	public static function init(): void {
		$safe_mode_text = static function () {
			return self::get_safe_mode_text();
		};

		$config = new Config();
		$config->ensure(
			'connection',
			[
				'slug' => 'woocommerce-payments',
				'name' => 'WooPayments',
			]
		);
		$config->ensure(
			'identity_crisis',
			[
				'slug'          => 'woocommerce-payments',
				'customContent' => version_compare( Package_Version::PACKAGE_VERSION, '6.1.0', '>' ) ? $safe_mode_text : $safe_mode_text(),
				'logo'          => plugins_url( 'assets/images/logo.svg', WCPAY_PLUGIN_FILE ),
				'admin_page'    => '/wp-admin/admin.php?page=wc-admin',
				'priority'      => 5,
			]
		);
		$config->ensure( 'sync', self::get_sync_settings() );

		// Trigger the first Jetpack full sync when WooPayments starts on a store for the first time, which has no stored
		// version, and when updating from old versions, which do not have the Jetpack Sync package.
		add_action(
			'woocommerce_woocommerce_payments_updated',
			static function () {
				$version_check = version_compare( '3.8.0', get_option( 'woocommerce_woocommerce_payments_version' ), '>' );
				$method_check  = class_exists( Actions::class ) && method_exists( Actions::class, 'do_only_first_initial_sync' );
				if ( $version_check && $method_check ) {
					Actions::do_only_first_initial_sync();
				}
			}
		);
	}

	/**
	 * The data Jetpack Sync sends to WordPress.com.
	 *
	 * When only WooPayments is active, this keeps it to a minimum. It is tied to the merchant's privacy settings.
	 *
	 * @return array
	 */
	public static function get_sync_settings(): array {
		return array_merge_recursive(
			Data_Settings::MUST_SYNC_DATA_SETTINGS,
			[
				'jetpack_sync_modules'           =>
					[
						'Automattic\Jetpack\Sync\Modules\Full_Sync_Immediately',
						'Automattic\Jetpack\Sync\Modules\Options',
						'Automattic\Jetpack\Sync\Modules\Posts',
						'Automattic\Jetpack\Sync\Modules\Meta',
					],
				'jetpack_sync_options_whitelist' =>
					[
						'active_plugins',
						'blogdescription',
						'blogname',
						'timezone_string',
						'gmt_offset',
					],
			]
		);
	}

	/**
	 * The text of Safe Mode, which Jetpack turns on when a connected site was copied or moved.
	 *
	 * @return array
	 */
	public static function get_safe_mode_text(): array {
		$custom_content = [
			'headerText'                => __( 'Safe Mode', 'woocommerce-payments' ),
			'mainTitle'                 => __( 'Safe Mode activated', 'woocommerce-payments' ),
			'mainBodyText'              => sprintf(
				/* translators: %s: WooPayments. */
				__( 'We’ve detected that you have duplicate sites connected to %s. When Safe Mode is active, payments will not be interrupted. However, some features may not be available until you’ve resolved this issue below. Safe Mode is most frequently activated when you’re transferring your site from one domain to another, or creating a staging site for testing. <safeModeLink>Learn more</safeModeLink>', 'woocommerce-payments' ),
				'WooPayments'
			),
			'migratedTitle'             => sprintf(
				/* translators: %s: WooPayments. */
				__( '%s connection successfully transferred', 'woocommerce-payments' ),
				'WooPayments'
			),
			'migratedBodyText'          => sprintf(
				/* translators: %s: WooPayments. */
				__( 'Safe Mode has been deactivated and %s is fully functional.', 'woocommerce-payments' ),
				'WooPayments'
			),
			'migrateCardTitle'          => __( 'Transfer connection', 'woocommerce-payments' ),
			'migrateButtonLabel'        => __( 'Transfer your connection', 'woocommerce-payments' ),
			'startFreshCardTitle'       => __( 'Create a new connection', 'woocommerce-payments' ),
			'startFreshButtonLabel'     => __( 'Create a new connection', 'woocommerce-payments' ),
			'nonAdminTitle'             => __( 'Safe Mode activated', 'woocommerce-payments' ),
			'nonAdminBodyText'          => sprintf(
				/* translators: %s: WooPayments. */
				__( 'We’ve detected that you have duplicate sites connected to %s. When Safe Mode is active, payments will not be interrupted. However, some features may not be available until you’ve resolved this issue below. Safe Mode is most frequently activated when you’re transferring your site from one domain to another, or creating a staging site for testing. A site administrator can resolve this issue. <safeModeLink>Learn more</safeModeLink>', 'woocommerce-payments' ),
				'WooPayments'
			),
			'supportURL'                => 'https://woocommerce.com/document/woopayments/testing-and-troubleshooting/safe-mode/',
			'adminBarSafeModeLabel'     => sprintf(
				/* translators: %s: WooPayments. */
				__( '%s Safe Mode', 'woocommerce-payments' ),
				'WooPayments'
			),
			'stayInSafeModeButtonLabel' => __( 'Stay in Safe Mode', 'woocommerce-payments' ),
			'dynamicSiteUrlText'        => sprintf(
				/* translators: %s: WooPayments. */
				__( "<strong>Notice:</strong> It appears that your 'wp-config.php' file might be using dynamic site URL values. Dynamic site URLs could cause %s to enter Safe Mode. <dynamicSiteUrlSupportLink>Learn how to set a static site URL.</dynamicSiteUrlSupportLink>", 'woocommerce-payments' ),
				'WooPayments'
			),
			'dynamicSiteUrlSupportLink' => 'https://woocommerce.com/document/woopayments/testing-and-troubleshooting/safe-mode/#dynamic-site-urls',
		];

		$urls = Identity_Crisis::get_mismatched_urls();
		if ( false !== $urls ) {
			$current_url = untrailingslashit( $urls['current_url'] );
			$wpcom_url   = untrailingslashit( $urls['wpcom_url'] );

			$custom_content['migrateCardBodyText'] = sprintf(
				/* translators: %1$s: The current site domain name. %2$s: The original site domain name. Please keep hostname tags in your translation so that they can be formatted properly. %3$s: WooPayments. */
				__(
					'Transfer your %3$s connection from <hostname>%2$s</hostname> to this site <hostname>%1$s</hostname>. <hostname>%2$s</hostname> will be disconnected from %3$s.',
					'woocommerce-payments'
				),
				$current_url,
				$wpcom_url,
				'WooPayments'
			);

			// Regular "Start Fresh" card body text - used for non-development sites.
			$custom_content['startFreshCardBodyText'] = sprintf(
				/* translators: %1$s: The current site domain name. %2$s: The original site domain name. Please keep hostname tags in your translation so that they can be formatted properly. %3$s: WooPayments. */
				__(
					'Create a new connection to %3$s for <hostname>%1$s</hostname>. You’ll have to re-verify your business details to begin accepting payments. Your <hostname>%2$s</hostname> connection will remain as is.',
					'woocommerce-payments'
				),
				$current_url,
				$wpcom_url,
				'WooPayments'
			);

			// Start Fresh card body text when in the development mode.
			$custom_content['startFreshCardBodyTextDev'] = sprintf(
				/* translators: %1$s: The current site domain name. %2$s: The original site domain name. %3$s: WooPayments. */
				__(
					'<p><strong>Recommended for</strong></p><list><item>development sites</item><item>sites that need access to all %3$s features</item></list><p><strong>Please note</strong> that creating a fresh connection for <hostname>%1$s</hostname> would require restoring the connection on <hostname>%2$s</hostname> if that site is cloned back to production. <safeModeLink>Learn more</safeModeLink>.</p>',
					'woocommerce-payments'
				),
				$current_url,
				$wpcom_url,
				'WooPayments'
			);

			// Safe Mode card body text when in the development mode.
			$custom_content['safeModeCardBodyText'] = sprintf(
				/* translators: %s: WooPayments. */
				__(
					'<p><strong>Recommended for</strong></p><list><item>short-lived test sites</item><item>sites that will be cloned back to production after testing</item></list><p><strong>Please note</strong> that staying in Safe Mode will cause issues for some %s features such as dispute and refund updates, payment confirmations for local payment methods. <safeModeLink>Learn more</safeModeLink>.</p>',
					'woocommerce-payments'
				),
				'WooPayments'
			);

			$custom_content['mainBodyTextDev'] = sprintf(
				/* translators: %1$s: The current site domain name. %2$s: The original site domain name. */
				__(
					'<span>Your site is in Safe Mode because <hostname>%1$s</hostname> appears to be a staging or development copy of <hostname>%2$s</hostname>.</span> Two sites that are telling WooPayments they’re the same site. <safeModeLink>Learn more about Safe Mode issues</safeModeLink>.',
					'woocommerce-payments'
				),
				$current_url,
				$wpcom_url,
			);
		}

		return $custom_content;
	}
}
