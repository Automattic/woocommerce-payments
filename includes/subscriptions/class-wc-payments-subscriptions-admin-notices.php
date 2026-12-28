<?php
/**
 * Class WC_Payments_Subscriptions_Admin_Notices
 *
 * @package WooCommerce\Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tells merchants whose active subscriptions run on the subscriptions feature built into WooPayments that it is going away.
 */
class WC_Payments_Subscriptions_Admin_Notices {
	use WC_Payments_Subscriptions_Utilities;

	/**
	 * Name under which WooCommerce remembers, per user, that the notice was dismissed.
	 */
	const NOTICE_NAME = 'wcpay_bundled_subscriptions_removal';

	/**
	 * Initializes this class's WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_notices', [ $this, 'display_stripe_billing_deprecation_notice' ] );
	}

	/**
	 * Displays the notice on the Dashboard, Plugins and Orders screens.
	 *
	 * @return void
	 */
	public function display_stripe_billing_deprecation_notice() {
		if (
			! in_array( $this->get_screen_id(), [ 'dashboard', 'plugins', 'edit-shop_order', 'woocommerce_page_wc-orders' ], true )
			// The order editor shares its screen ID with the list. Dismissing the notice there would reload the page and lose unsaved changes.
			|| ( isset( $_GET['action'] ) && in_array( $_GET['action'], [ 'edit', 'new' ], true ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			|| ! current_user_can( 'manage_woocommerce' )
			|| get_user_meta( get_current_user_id(), 'dismissed_' . self::NOTICE_NAME . '_notice', true )
			|| ! $this->is_bundled_subscriptions_enabled()
			|| ! $this->has_active_subscription()
		) {
			return;
		}

		$message = sprintf(
			/* translators: %1$s: WooCommerce Subscriptions product page URL */
			__( '<strong>WooPayments is removing its built-in subscriptions feature.</strong> Your store has active subscriptions that use this feature, which an upcoming version of WooPayments will remove. After that, your customers may still be charged, but your store won\'t record those payments as orders. To view and manage them, install and activate <a target="_blank" href="%1$s">WooCommerce Subscriptions</a> before then. Once it\'s active, go to WooCommerce &gt; Status &gt; Tools and, if it\'s listed there, run <strong>Migrate Stripe Billing subscriptions</strong>.', 'woocommerce-payments' ),
			'https://woocommerce.com/products/woocommerce-subscriptions/'
		);

		// WC_Admin_Notices::hide_notices() handles this link and saves the dismissal.
		$message .= sprintf(
			'<a class="woocommerce-message-close notice-dismiss" style="text-decoration:none;" href="%1$s"><span class="screen-reader-text">%2$s</span></a>',
			esc_url( wp_nonce_url( add_query_arg( 'wc-hide-notice', self::NOTICE_NAME ), 'woocommerce_hide_notices_nonce', '_wc_notice_nonce' ) ),
			esc_html__( 'Dismiss this notice.', 'woocommerce-payments' )
		);

		printf( '<div class="notice wcpay-notice notice-warning is-dismissible"><p>%s</p></div>', wp_kses_post( $message ) );
	}

	/**
	 * Get the current screen ID.
	 *
	 * @return string|false
	 */
	protected function get_screen_id() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		return $screen->id;
	}

	/**
	 * Whether the built-in subscriptions feature runs this store's subscriptions.
	 *
	 * @return bool
	 */
	protected function is_bundled_subscriptions_enabled() {
		return WC_Payments_Features::is_wcpay_subscriptions_enabled() && ! $this->is_subscriptions_plugin_active();
	}

	/**
	 * Whether the store has an active subscription.
	 *
	 * Other statuses don't count: on-hold subscriptions are usually paused, and the rest have ended or are about to.
	 *
	 * @return bool
	 */
	protected function has_active_subscription() {
		// WooPayments doesn't load the feature when WooCommerce Subscriptions is active but stopped itself.
		if ( ! function_exists( 'wcs_get_subscriptions' ) ) {
			return false;
		}

		$subscriptions = wcs_get_subscriptions(
			[
				'subscriptions_per_page' => 1,
				'subscription_status'    => 'active',
			]
		);

		return ! empty( $subscriptions );
	}
}
