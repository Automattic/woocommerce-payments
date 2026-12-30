<?php
/**
 * Class PluginsScreen
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\PluginManagement;

use WC_Payments;
use WC_Payments_Admin_Settings;
use WC_Payments_Utils;

/**
 * What WooPayments adds to its own row on the Plugins screen: the "Settings" link, and the survey that opens
 * when a merchant deactivates it.
 */
class PluginsScreen {
	/**
	 * Initializes this class's WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_filter( 'plugin_action_links_' . plugin_basename( WCPAY_PLUGIN_FILE ), [ $this, 'add_settings_link' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_survey' ], 9 );
	}

	/**
	 * Adds the "Settings" link to the plugin's row.
	 *
	 * @param array $links The existing links.
	 * @return array The links, with ours first.
	 */
	public function add_settings_link( $links ) {
		$settings_link = '<a href="' . esc_attr( WC_Payments_Admin_Settings::get_settings_url() ) . '">' . esc_html__( 'Settings', 'woocommerce-payments' ) . '</a>';

		return array_merge( [ $settings_link ], $links );
	}

	/**
	 * Loads the deactivation survey on the Plugins screen.
	 *
	 * @return void
	 */
	public function enqueue_survey() {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}

		WC_Payments::register_script_with_dependencies( 'WCPAY_PLUGINS_PAGE', 'dist/plugins-page', [ 'wp-api-request', 'wp-components' ] );
		WC_Payments_Utils::enqueue_style(
			'WCPAY_PLUGINS_PAGE',
			plugins_url( 'dist/plugins-page.css', WCPAY_PLUGIN_FILE ),
			[ 'wp-components', 'wc-components' ],
			WC_Payments::get_file_version( 'dist/plugins-page.css' ),
			'all'
		);

		$settings = [
			'exitSurveyLastShown' => get_option( 'wcpay_exit_survey_last_shown', null ),
		];

		/**
		 * Filter the plugins page settings.
		 *
		 * @since 7.8.0
		 */
		wp_localize_script( 'WCPAY_PLUGINS_PAGE', 'wcpayPluginsSettings', apply_filters( 'wcpay_plugins_page_js_settings', $settings ) );

		wp_enqueue_script( 'WCPAY_PLUGINS_PAGE' );

		add_action( 'admin_footer', [ $this, 'render_survey_container' ] );
	}

	/**
	 * Outputs the element that the survey script renders into.
	 *
	 * @return void
	 */
	public function render_survey_container() {
		wc_get_template( 'plugins-page/plugins-page-wrapper.php', [], '', WCPAY_ABSPATH . 'templates/' );
	}
}
