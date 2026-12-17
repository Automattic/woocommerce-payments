<?php
/**
 * WooCommerce Payments VAT Redirect Service.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay;

use WCPay\Internal\Service\AdminRedirectService;

defined( 'ABSPATH' ) || exit; // block direct access.

/**
 * Service class for handling VAT details redirect functionality.
 *
 * The link follows the same rule as `AdminRedirectService`: a signed link redirects anyone, and an
 * unsigned one only redirects users who can manage WooCommerce. It is signed as type `vat-details`
 * over every query arg except this marker and the signature.
 *
 * @todo This is a temporary solution that will be replaced by a dedicated VAT settings section.
 *       Remove this class when the permanent solution is implemented.
 */
class WC_Payments_VAT_Redirect_Service {
	/**
	 * Query arg that triggers the redirect.
	 */
	const REDIRECT_QUERY_ARG = 'woopayments-vat-details-redirect';

	/**
	 * Destination type the link's signature covers.
	 */
	const SIGNATURE_TYPE = 'vat-details';

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'template_redirect', [ $this, 'maybe_redirect' ], 1 );
	}

	/**
	 * Handles redirection to VAT details modal if needed.
	 *
	 * @return void
	 */
	public function maybe_redirect(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET[ self::REDIRECT_QUERY_ARG ] ) ) {
			return;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// skip REST API calls.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}

		// skip AJAX requests.
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}

		$admin_redirect_service = wcpay_get_container()->get( AdminRedirectService::class );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect, authorized by signature or capability.
		$query = wp_unslash( $_GET );
		unset( $query[ self::REDIRECT_QUERY_ARG ] );

		if ( $admin_redirect_service->redirect( $query, true ) ) {
			return;
		}

		// A login link here would reveal the store's hidden login URL to anyone.
		wp_die(
			esc_html__( 'Sign in with an account that can manage WooCommerce, then open the VAT details link again.', 'woocommerce-payments' ),
			esc_html__( 'WooPayments VAT details', 'woocommerce-payments' ),
			[ 'response' => 200 ]
		);
	}
}
