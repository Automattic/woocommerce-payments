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
		delete_option( 'wcpay_check_subscriptions_eligibility_after_onboarding' );
		remove_all_filters( 'wcpay_is_wcpay_subscriptions_enabled' );
		parent::tear_down();
	}

	public function test_built_in_subscriptions_are_never_enabled_whatever_the_option_or_filter_says() {
		$this->setExpectedDeprecated( 'WC_Payments_Features::is_wcpay_subscriptions_enabled' );
		$this->setExpectedDeprecated( 'wcpay_is_wcpay_subscriptions_enabled' );
		update_option( '_wcpay_feature_subscriptions', '1' );
		$received = null;
		add_filter(
			'wcpay_is_wcpay_subscriptions_enabled',
			function ( $enabled ) use ( &$received ) {
				$received = $enabled;
				return true;
			}
		);

		$this->assertFalse( WC_Payments_Features::is_wcpay_subscriptions_enabled() );
		$this->assertFalse( $received );
	}

	public function test_checking_whether_built_in_subscriptions_are_enabled_no_longer_turns_them_on() {
		$this->setExpectedDeprecated( 'WC_Payments_Features::is_wcpay_subscriptions_enabled' );
		update_option( 'wcpay_check_subscriptions_eligibility_after_onboarding', true );

		WC_Payments_Features::is_wcpay_subscriptions_enabled();

		$this->assertFalse( get_option( '_wcpay_feature_subscriptions' ) );
	}

	public function test_no_store_is_eligible_for_built_in_subscriptions() {
		$this->setExpectedDeprecated( 'WC_Payments_Features::is_wcpay_subscriptions_eligible' );

		$this->assertFalse( WC_Payments_Features::is_wcpay_subscriptions_eligible() );
	}

	public function test_onboarding_no_longer_turns_built_in_subscriptions_on() {
		$this->setExpectedDeprecated( 'WC_Payments_Features::maybe_enable_wcpay_subscriptions_after_onboarding' );

		WC_Payments_Features::maybe_enable_wcpay_subscriptions_after_onboarding( [], [ 'product_types' => [ 'subscriptions' ] ] );

		$this->assertFalse( get_option( '_wcpay_feature_subscriptions' ) );
		$this->assertFalse( has_action( 'woocommerce_onboarding_profile_data_updated', 'WC_Payments_Features::maybe_enable_wcpay_subscriptions_after_onboarding' ) );
	}

	public function test_updates_keep_the_built_in_subscriptions_option() {
		$this->setExpectedDeprecated( 'WC_Payments::maybe_disable_wcpay_subscriptions_on_update' );
		update_option( '_wcpay_feature_subscriptions', '1' );

		WC_Payments::maybe_disable_wcpay_subscriptions_on_update();

		$this->assertSame( '1', get_option( '_wcpay_feature_subscriptions' ) );
		$this->assertFalse( has_action( 'woocommerce_woocommerce_payments_updated', [ WC_Payments::class, 'maybe_disable_wcpay_subscriptions_on_update' ] ) );
	}

	public function test_the_built_in_engine_loader_is_gone() {
		$this->setExpectedDeprecated( 'wcpay_init_subscriptions_core' );
		$this->setExpectedDeprecated( 'wcpay_prepare_subscriptions_copied_data' );
		update_option( '_wcpay_feature_subscriptions', '1' );

		wcpay_init_subscriptions_core();

		$this->assertFalse( class_exists( 'WC_Subscriptions_Core_Plugin', false ) );
		$this->assertFalse( has_action( 'plugins_loaded', 'wcpay_init_subscriptions_core' ) );
		$this->assertSame( [ 'key' => '"quoted"' ], wcpay_prepare_subscriptions_copied_data( [ 'key' => '"quoted"' ] ) );
		$this->assertTrue( defined( 'WCPAY_SUBSCRIPTIONS_ABSPATH' ) );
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
