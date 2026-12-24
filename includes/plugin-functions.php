<?php
/**
 * Global functions kept for code outside WooPayments that calls them. WooPayments itself uses the methods.
 *
 * @package WooCommerce\Payments
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether this is the Multi-Currency setup flow.
 *
 * @return bool
 */
function wcpay_multi_currency_onboarding_check() {
	return WC_Payments_Features::is_multi_currency_setup();
}

/**
 * Removes the Multi-Currency notes.
 */
function wcpay_multi_currency_deactivated() {
	WCPay\MultiCurrency\MultiCurrency::remove_woo_admin_notes();
}

/**
 * Returns the main instance of Fraud and Risk tools.
 *
 * @return WCPay\Fraud_Prevention\Fraud_Risk_Tools
 */
function WC_Payments_Fraud_Risk_Tools() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.FunctionNameInvalid
	return WCPay\Fraud_Prevention\Fraud_Risk_Tools::instance();
}
