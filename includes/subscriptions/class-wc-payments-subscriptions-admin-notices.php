<?php
/**
 * Class WC_Payments_Subscriptions_Admin_Notices
 *
 * @package WooCommerce\Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Warns merchants who used the subscriptions feature that was built into WooPayments that Stripe may still charge their customers.
 */
class WC_Payments_Subscriptions_Admin_Notices {
	use WC_Payments_Subscriptions_Utilities;

	/**
	 * Name under which WooCommerce remembers, per user, that the warning was dismissed.
	 */
	const NOTICE_NAME = 'wcpay_unrecorded_stripe_billing';

	/**
	 * Transient that keeps the result of the subscriptions lookup, `yes` or `no`, for a day.
	 */
	const LOOKUP_TRANSIENT = 'wcpay_has_chargeable_stripe_billing_subscription';

	/**
	 * Initializes this class's WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( 'admin_notices', [ $this, 'display_stripe_billing_deprecation_notice' ] );
	}

	/**
	 * Displays the warning to people who manage a store with subscriptions that only Stripe still runs.
	 *
	 * @return void
	 */
	public function display_stripe_billing_deprecation_notice() {
		if (
			! in_array( $this->get_screen_id(), [ 'dashboard', 'plugins', 'edit-shop_order', 'woocommerce_page_wc-orders' ], true )
			// The order editor shares its screen ID with the list. Dismissing the warning there would reload the page and lose unsaved changes.
			|| ( isset( $_GET['action'] ) && in_array( $_GET['action'], [ 'edit', 'new' ], true ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			|| ! current_user_can( 'manage_woocommerce' )
			|| get_user_meta( get_current_user_id(), 'dismissed_' . self::NOTICE_NAME . '_notice', true )
			|| ! $this->is_bundled_subscriptions_enabled()
			|| ! $this->has_chargeable_stripe_billing_subscription()
		) {
			return;
		}

		$message = sprintf(
			/* translators: %1$s: WooCommerce Subscriptions product page URL */
			__( '<strong>Stripe may still be charging your customers for subscriptions.</strong> WooPayments no longer includes its built-in subscriptions feature, so your store doesn\'t record these payments as orders. To manage or cancel these subscriptions, install and activate <a target="_blank" href="%1$s">WooCommerce Subscriptions</a>.', 'woocommerce-payments' ),
			'https://woocommerce.com/products/woocommerce-subscriptions/'
		);

		// WC_Admin_Notices::hide_notices() handles this link and saves the dismissal.
		$message .= sprintf(
			'<a class="woocommerce-message-close notice-dismiss" style="text-decoration:none;" href="%1$s"><span class="screen-reader-text">%2$s</span></a>',
			esc_url( wp_nonce_url( add_query_arg( 'wc-hide-notice', self::NOTICE_NAME ), 'woocommerce_hide_notices_nonce', '_wc_notice_nonce' ) ),
			esc_html__( 'Dismiss this notice.', 'woocommerce-payments' )
		);

		WC_Payments::display_admin_notice( $message, 'notice-warning is-dismissible' );
	}

	/**
	 * Get the current screen ID.
	 *
	 * @return string|false
	 */
	protected function get_screen_id() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		return $screen ? $screen->id : false;
	}

	/**
	 * Whether the store still had the built-in subscriptions feature on when it was removed, and WooCommerce Subscriptions isn't active.
	 *
	 * @return bool
	 */
	protected function is_bundled_subscriptions_enabled() {
		return '1' === get_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, '0' ) && ! $this->is_subscriptions_plugin_active();
	}

	/**
	 * Whether the store has at least one subscription that Stripe Billing may still charge for.
	 *
	 * On-hold subscriptions are usually paused at Stripe. After a failed payment they are not: Stripe retries the pending invoice.
	 *
	 * Reads the order store directly, because no code that knows about subscriptions is loaded.
	 *
	 * @return bool
	 */
	private function has_chargeable_stripe_billing_subscription(): bool {
		global $wpdb;

		$result = get_transient( self::LOOKUP_TRANSIENT );
		if ( false !== $result ) {
			return 'yes' === $result;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( WC_Payments_Utils::is_hpos_tables_usage_enabled() ) {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->prefix}wc_orders o INNER JOIN {$wpdb->prefix}wc_orders_meta m ON m.order_id = o.id WHERE o.type = 'shop_subscription' AND m.meta_key = %s AND ( o.status = 'wc-active' OR ( o.status = 'wc-on-hold' AND EXISTS ( SELECT 1 FROM {$wpdb->prefix}wc_orders_meta i WHERE i.order_id = o.id AND i.meta_key = %s AND i.meta_value <> '' ) ) ) LIMIT 1",
					WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY,
					WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY
				)
			);
		} else {
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = 'shop_subscription' AND m.meta_key = %s AND ( p.post_status = 'wc-active' OR ( p.post_status = 'wc-on-hold' AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} i WHERE i.post_id = p.ID AND i.meta_key = %s AND i.meta_value <> '' ) ) ) LIMIT 1",
					WC_Payments_Subscription_Service::SUBSCRIPTION_ID_META_KEY,
					WC_Payments_Invoice_Service::PENDING_INVOICE_ID_KEY
				)
			);
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		set_transient( self::LOOKUP_TRANSIENT, null !== $found ? 'yes' : 'no', DAY_IN_SECONDS );

		return null !== $found;
	}
}
