<?php
/**
 * Class WC_Payments_Subscriptions_Admin_Notices_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Subscriptions_Admin_Notices unit tests.
 */
class WC_Payments_Subscriptions_Admin_Notices_Test extends WCPAY_UnitTestCase {

	public function set_up() {
		parent::set_up();
		require_once WCPAY_ABSPATH . 'includes/subscriptions/class-wc-payments-subscriptions-admin-notices.php';
	}

	/**
	 * @dataProvider warning_provider
	 *
	 * @param bool   $expected     Whether the warning is shown.
	 * @param array  $subscription Status and meta of the store's only subscription.
	 * @param string $hpos         Whether orders live in their own tables, `yes` or `no`.
	 * @param string $screen_id    Current admin screen.
	 * @param string $role         Role of the current user.
	 * @param string $builtin_option Value of the built-in feature's option.
	 * @param bool   $has_extension Whether WooCommerce Subscriptions is active.
	 * @param string $action       The `action` query arg.
	 */
	public function test_warning_is_shown_only_while_stripe_may_bill_subscriptions_the_store_cannot_record( bool $expected, array $subscription, string $hpos = 'yes', string $screen_id = 'dashboard', string $role = 'administrator', string $builtin_option = '1', bool $has_extension = false, string $action = '' ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
		update_option( '_wcpay_feature_subscriptions', $builtin_option );
		$_GET['action'] = $action;
		add_filter(
			'pre_option_woocommerce_custom_orders_table_enabled',
			static function () use ( $hpos ) {
				return $hpos;
			}
		);
		// Older WooCommerce versions also need the HPOS feature flag to be on.
		add_filter(
			'pre_option_woocommerce_feature_custom_order_tables_enabled',
			static function () {
				return 'yes';
			}
		);
		$this->store_subscription( 'yes' === $hpos, ...$subscription );

		$output = $this->render_warning( $screen_id, $has_extension );

		$this->assertSame( $expected ? 1 : 0, substr_count( $output, 'Stripe may still be charging your customers for subscriptions.' ) );
	}

	public function warning_provider(): array {
		$billed = [ 'wc-active', [ '_wcpay_subscription_id' => 'sub_test' ] ];
		// The pending invoice of a failed payment is emptied once it is paid.
		$paused         = [
			'wc-on-hold',
			[
				'_wcpay_subscription_id'    => 'sub_test',
				'_wcpay_pending_invoice_id' => '',
			],
		];
		$payment_failed = [
			'wc-on-hold',
			[
				'_wcpay_subscription_id'    => 'sub_test',
				'_wcpay_pending_invoice_id' => 'in_test',
			],
		];

		return [
			'active, in the order tables'  => [ true, $billed ],
			'active, in the posts table'   => [ true, $billed, 'no' ],
			'shop manager on Orders'       => [ true, $billed, 'yes', 'woocommerce_page_wc-orders', 'shop_manager' ],
			'on hold, in the order tables' => [ false, $paused ],
			'on hold, in the posts table'  => [ false, $paused, 'no' ],
			'payment failed, order tables' => [ true, $payment_failed ],
			'payment failed, posts table'  => [ true, $payment_failed, 'no' ],
			'failed, then other gateway'   => [ false, [ 'wc-on-hold', [ '_wcpay_pending_invoice_id' => 'in_test' ] ] ],
			'not billed by Stripe'         => [ false, [ 'wc-active', [ '_migrated_wcpay_subscription_id' => 'sub_test' ] ] ],
			'other admin screen'           => [ false, $billed, 'yes', 'edit-post' ],
			'user cannot manage store'     => [ false, $billed, 'yes', 'dashboard', 'editor' ],
			'built-in feature not used'    => [ false, $billed, 'yes', 'dashboard', 'administrator', '0' ],
			'extension is active'          => [ false, $billed, 'yes', 'dashboard', 'administrator', '1', true ],
			'order editor'                 => [ false, $billed, 'yes', 'woocommerce_page_wc-orders', 'administrator', '1', false, 'edit' ],
		];
	}

	public function test_dismiss_link_hides_the_warning_for_good(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( '_wcpay_feature_subscriptions', '1' );
		$this->store_subscription( WC_Payments_Utils::is_hpos_tables_usage_enabled(), 'wc-active', [ '_wcpay_subscription_id' => 'sub_test' ] );
		preg_match( '/notice-dismiss"[^>]* href="([^"]+)"/', $this->render_warning( 'dashboard' ), $link );
		wp_parse_str( wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $_GET );

		WC_Admin_Notices::hide_notices();

		$_GET = [];
		$this->assertSame( '', $this->render_warning( 'dashboard' ) );
	}

	public function test_subscriptions_are_not_looked_up_again_when_none_were_found(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( '_wcpay_feature_subscriptions', '1' );
		$this->render_warning( 'dashboard' );
		$this->store_subscription( WC_Payments_Utils::is_hpos_tables_usage_enabled(), 'wc-active', [ '_wcpay_subscription_id' => 'sub_test' ] );

		$this->assertSame( '', $this->render_warning( 'dashboard' ) );
	}

	private function render_warning( string $screen_id, bool $has_extension = false ): string {
		$notices = $this->getMockBuilder( WC_Payments_Subscriptions_Admin_Notices::class )
			->onlyMethods( [ 'get_screen_id', 'is_subscriptions_plugin_active' ] )
			->getMock();
		$notices->method( 'get_screen_id' )->willReturn( $screen_id );
		$notices->method( 'is_subscriptions_plugin_active' )->willReturn( $has_extension );

		ob_start();
		$notices->display_stripe_billing_deprecation_notice();
		return ob_get_clean();
	}

	private function store_subscription( bool $in_order_tables, string $status, array $meta ): void {
		global $wpdb;

		if ( $in_order_tables ) {
			$id = 987654;
			$wpdb->insert(
				$wpdb->prefix . 'wc_orders',
				[
					'id'     => $id,
					'type'   => 'shop_subscription',
					'status' => $status,
				]
			);
		} else {
			$wpdb->insert(
				$wpdb->posts,
				[
					'post_type'   => 'shop_subscription',
					'post_status' => $status,
				]
			);
			$id = $wpdb->insert_id;
		}

		foreach ( $meta as $key => $value ) {
			$wpdb->insert(
				$in_order_tables ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
				[
					$in_order_tables ? 'order_id' : 'post_id' => $id,
					'meta_key'   => $key,
					'meta_value' => $value,
				]
			);
		}
	}
}
