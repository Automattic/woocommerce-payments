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
	 * @param string $builtin_option    Value of the built-in feature's option.
	 * @param string $subscription_status Status of the store's only subscription.
	 * @param bool   $has_extension     Whether WooCommerce Subscriptions is active.
	 * @param string $action            The `action` query arg.
	 */
	public function test_notice_is_shown_only_to_merchants_with_active_built_in_subscriptions( bool $expected, string $screen_id, string $role = 'administrator', string $builtin_option = '1', string $subscription_status = 'active', bool $has_extension = false, string $action = '' ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		update_option( '_wcpay_feature_subscriptions', $builtin_option );
		// Stores can have this on without the built-in feature, and off with it.
		update_option( '_wcpay_feature_stripe_billing', '1' === $builtin_option ? '0' : '1' );
		$_GET['action'] = $action;
		WC_Subscriptions::set_wcs_get_subscriptions(
			function ( $args ) use ( $subscription_status ) {
				return $args['subscription_status'] === $subscription_status ? [ new WC_Subscription() ] : [];
			}
		);

		$output = $this->render_notice( $screen_id, $has_extension );

		$this->assertSame( $expected ? 1 : 0, substr_count( $output, 'WooPayments is removing its built-in subscriptions feature.' ) );
	}

	public function test_dismiss_link_hides_the_notice_for_good(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( '_wcpay_feature_subscriptions', '1' );
		WC_Subscriptions::set_wcs_get_subscriptions(
			function () {
				return [ new WC_Subscription() ];
			}
		);
		preg_match( '/notice-dismiss"[^>]* href="([^"]+)"/', $this->render_notice( 'dashboard' ), $link );
		wp_parse_str( wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $_GET );

		WC_Admin_Notices::hide_notices();

		$_GET = [];
		$this->assertSame( '', $this->render_notice( 'dashboard' ) );
	}

	private function render_notice( string $screen_id, bool $has_extension = false ): string {
		$notices = $this->getMockBuilder( WC_Payments_Subscriptions_Admin_Notices::class )
			->onlyMethods( [ 'get_screen_id', 'is_subscriptions_plugin_active' ] )
			->getMock();
		$notices->method( 'get_screen_id' )->willReturn( $screen_id );
		$notices->method( 'is_subscriptions_plugin_active' )->willReturn( $has_extension );

		ob_start();
		$notices->display_stripe_billing_deprecation_notice();
		return ob_get_clean();
	}

	/**
	 * Provider for the notice's conditions.
	 *
	 * @return array
	 */
	public function notice_provider(): array {
		return [
			'active subscription'        => [ true, 'dashboard' ],
			'shop manager on orders'     => [ true, 'woocommerce_page_wc-orders', 'shop_manager' ],
			'order editor'               => [ false, 'woocommerce_page_wc-orders', 'administrator', '1', 'active', false, 'edit' ],
			'other screen'               => [ false, 'edit-post' ],
			'user cannot manage store'   => [ false, 'dashboard', 'editor' ],
			'only Stripe Billing is on'  => [ false, 'dashboard', 'administrator', '0' ],
			'only on-hold subscriptions' => [ false, 'dashboard', 'administrator', '1', 'on-hold' ],
			'extension is active'        => [ false, 'dashboard', 'administrator', '1', 'active', true ],
		];
	}
}
