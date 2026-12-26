<?php
/**
 * Class Bundled_Subscriptions_Leftovers_Removal
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Migrations;

use Automattic\WooCommerce\Admin\Notes\Notes;

defined( 'ABSPATH' ) || exit;

/**
 * Removes what the retired built-in subscriptions feature left in the store and no code reads any more.
 *
 * The `_wcpay_feature_subscriptions` option stays: it records that the store used the feature, and a downgrade
 * reads it to load the feature again.
 *
 * @since 11.5.0
 */
class Bundled_Subscriptions_Leftovers_Removal {

	/**
	 * Version in which this migration was introduced.
	 *
	 * @var string
	 */
	const VERSION_SINCE = '11.5.0';

	/**
	 * Name of the inbox note that pointed merchants to WooCommerce Subscriptions in WooPayments 10.2.
	 *
	 * @var string
	 */
	const NOTE_NAME = 'wc-payments-notes-stripe-billing-deprecation';

	/**
	 * Only execute the migration if it was not applied yet.
	 */
	public function maybe_migrate() {
		$previous_version = get_option( 'woocommerce_woocommerce_payments_version' );
		if ( version_compare( self::VERSION_SINCE, $previous_version, '>' ) ) {
			$this->migrate();
		}
	}

	/**
	 * Deletes the leftovers. Running it again changes nothing.
	 */
	private function migrate() {
		if ( class_exists( Notes::class ) ) {
			Notes::delete_notes_with_name( self::NOTE_NAME );
		}

		// Set on activation from the WooCommerce onboarding wizard, so a later request could turn the feature on.
		delete_option( 'wcpay_check_subscriptions_eligibility_after_onboarding' );

		// Subscription products saved as drafts, to publish once the store finished onboarding.
		delete_option( 'wcpay_subscription_onboarding_products' );
	}
}
