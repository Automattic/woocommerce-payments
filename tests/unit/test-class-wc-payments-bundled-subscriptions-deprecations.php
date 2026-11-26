<?php
/**
 * Class WC_Payments_Bundled_Subscriptions_Deprecations_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Symbols kept as deprecated shims after the built-in subscriptions feature was removed.
 *
 * Each one still exists for code that calls it, says it is deprecated, and does nothing.
 */
class WC_Payments_Bundled_Subscriptions_Deprecations_Test extends WCPAY_UnitTestCase {
	public function tear_down() {
		delete_option( '_wcpay_feature_subscriptions' );
		parent::tear_down();
	}

	public function test_stripe_billing_note_methods_are_deprecated_and_change_nothing() {
		$this->setExpectedDeprecated( 'WC_Payments::maybe_remove_stripe_billing_deprecation_note' );
		$this->setExpectedDeprecated( 'WC_Payments::maybe_update_stripe_billing_deprecation_note' );

		WC_Payments::maybe_remove_stripe_billing_deprecation_note( 'woocommerce-subscriptions/woocommerce-subscriptions.php' );
		WC_Payments::maybe_update_stripe_billing_deprecation_note();

		$this->assertFalse( has_action( 'activated_plugin', [ WC_Payments::class, 'maybe_remove_stripe_billing_deprecation_note' ] ) );
		$this->assertFalse( has_action( 'woocommerce_woocommerce_payments_updated', [ WC_Payments::class, 'maybe_update_stripe_billing_deprecation_note' ] ) );
	}
}
