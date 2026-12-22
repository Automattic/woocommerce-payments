<?php
/**
 * Class WC_Payments_Subscriptions_Admin_Notices_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Class WC_Payments_Subscriptions_Admin_Notices tests.
 */
class WC_Payments_Subscriptions_Admin_Notices_Test extends WCPAY_UnitTestCase {
	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();
		require_once WCPAY_ABSPATH . 'includes/subscriptions/class-wc-payments-subscriptions-admin-notices.php';
	}

	/**
	 * @dataProvider notice_provider
	 *
	 * @param bool   $expected          Whether the notice is shown.
	 * @param string $screen_id         Current admin screen.
	 * @param string $role              Role of the current user.
	 * @param bool   $uses_builtin      Whether the built-in feature runs the store's subscriptions.
	 * @param string $subscription_status Status of the store's only subscription.
	 * @param bool   $dismissed         Whether the current user dismissed the notice.
	 */
	public function test_notice_is_shown_only_to_merchants_with_active_built_in_subscriptions( bool $expected, string $screen_id, string $role, bool $uses_builtin, string $subscription_status, bool $dismissed = false ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		if ( $dismissed ) {
			update_user_meta( get_current_user_id(), 'dismissed_wcpay_bundled_subscriptions_removal_notice', true );
		}
		WC_Subscriptions::set_wcs_get_subscriptions(
			function ( $args ) use ( $subscription_status ) {
				return $args['subscription_status'] === $subscription_status ? [ new WC_Subscription() ] : [];
			}
		);

		$notices = $this->getMockBuilder( WC_Payments_Subscriptions_Admin_Notices::class )
			->onlyMethods( [ 'get_screen_id', 'is_bundled_subscriptions_enabled' ] )
			->getMock();
		$notices->method( 'get_screen_id' )->willReturn( $screen_id );
		$notices->method( 'is_bundled_subscriptions_enabled' )->willReturn( $uses_builtin );

		ob_start();
		$notices->display_stripe_billing_deprecation_notice();
		$output = ob_get_clean();

		$this->assertSame( $expected ? 1 : 0, substr_count( $output, 'WooPayments is removing its built-in subscriptions feature.' ) );
	}

	/**
	 * Provider for the notice's conditions.
	 *
	 * @return array
	 */
	public function notice_provider(): array {
		return [
			'active subscription'        => [ true, 'dashboard', 'administrator', true, 'active' ],
			'shop manager on orders'     => [ true, 'woocommerce_page_wc-orders', 'shop_manager', true, 'active' ],
			'other screen'               => [ false, 'edit-post', 'administrator', true, 'active' ],
			'user cannot manage store'   => [ false, 'dashboard', 'editor', true, 'active' ],
			'built-in feature not used'  => [ false, 'dashboard', 'administrator', false, 'active' ],
			'only on-hold subscriptions' => [ false, 'dashboard', 'administrator', true, 'on-hold' ],
			'dismissed by the user'      => [ false, 'dashboard', 'administrator', true, 'active', true ],
		];
	}
}
