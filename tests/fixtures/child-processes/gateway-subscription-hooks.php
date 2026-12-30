<?php
/**
 * Registers the gateway's hooks next to a current WooCommerce Subscriptions, and prints what they do.
 *
 * @package WooCommerce\Payments\Tests
 */

// phpcs:disable VariableAnalysis -- Globals WordPress reads.

define( 'ABSPATH', $argv[1] );
define( 'WPINC', 'wp-includes' );
define( 'WCPAY_PLUGIN_FILE', $argv[2] . '/woocommerce-payments.php' );
define( 'WP_PLUGIN_DIR', dirname( $argv[2] ) );
define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
define( 'WP_PLUGIN_URL', 'https://example.test/wp-content/plugins' );

foreach ( [ 'compat', 'plugin', 'load', 'functions', 'link-template' ] as $file ) {
	require ABSPATH . WPINC . '/' . $file . '.php';
}
require $argv[2] . '/vendor/autoload.php';
foreach ( array_slice( $argv, 3 ) as $file ) {
	require_once $file;
}

/** Marks a WooCommerce Subscriptions version with the current filters. */
class WC_Subscriptions_Data_Copier {}

$wp_plugin_paths = [];
$options         = [
	'woocommerce_woocommerce_payments_settings' => [
		'enabled'     => 'yes',
		'saved_cards' => 'yes',
	],
	'wcpay_check_subscriptions_eligibility_after_onboarding' => '0',
	'_wcpay_feature_subscriptions'              => '1',
	'_wcpay_feature_stripe_billing'             => '0',
];
foreach ( $options as $option => $value ) {
	add_filter(
		'pre_option_' . $option,
		static function () use ( $value ) {
			return $value;
		}
	);
}

// Registration needs typed collaborators. The metadata callbacks do not use their state.
$dependency    = static function ( string $name ) {
	return ( new ReflectionClass( $name ) )->newInstanceWithoutConstructor();
};
$token_service = $dependency( WC_Payments_Token_Service::class );
$card          = new \WCPay\Payment_Methods\UPE_Payment_Method( $token_service, \WCPay\PaymentMethods\Configs\Definitions\CardDefinition::class );
$gateway       = new WC_Payment_Gateway_WCPay(
	$dependency( WC_Payments_API_Client::class ),
	$dependency( WC_Payments_Account::class ),
	$dependency( WC_Payments_Customer_Service::class ),
	$token_service,
	$dependency( WC_Payments_Action_Scheduler_Service::class ),
	$card,
	[ 'card' => $card ],
	$dependency( WC_Payments_Order_Service::class ),
	$dependency( \WCPay\Duplicate_Payment_Prevention_Service::class ),
	$dependency( WC_Payments_Localization_Service::class ),
	$dependency( WC_Payments_Fraud_Service::class ),
	$dependency( \WCPay\Duplicates_Detection_Service::class )
);
$gateway->init_hooks();

$data         = [
	'_new_order_tracking_complete' => 'yes',
	'_intent_id'                   => 'pi_old_payment',
	'_payment_method_id'           => 'pm_reusable',
];
$renewal_hook = 'wc_subscriptions_renewal_order_data';
$object_hook  = 'wc_subscriptions_object_data';

echo json_encode(
	[
		$gateway->supports( 'subscriptions' ),
		has_action( 'init', [ $gateway, 'maybe_update_properties_with_country' ] ),
		has_filter( $renewal_hook, [ $gateway, 'remove_data_renewal_order' ] ),
		has_filter( $object_hook, [ $gateway, 'remove_single_payment_data' ] ),
		apply_filters( $renewal_hook, $data, null, null ),
		apply_filters( $object_hook, $data ),
	],
	JSON_THROW_ON_ERROR
);
