<?php
/**
 * Starts the Fraud & Risk tools class.
 *
 * @package WooCommerce\Payments
 */

defined( 'ABSPATH' ) || exit;

add_action( 'plugins_loaded', [ WCPay\Fraud_Prevention\Fraud_Risk_Tools::class, 'instance' ], 12 );
