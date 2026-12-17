<?php
/**
 * Class WC_Payments_Admin_Notices_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Tests the order and admin hooks registered by the notice coordinator.
 */
class WC_Payments_Admin_Notices_Test extends WCPAY_UnitTestCase {

	private const ELIGIBILITY_TRANSIENT = 'wcpay_one_and_done_eligible';

	public function set_up() {
		$this->capture_option_cache( '_transient_' . self::ELIGIBILITY_TRANSIENT, '_transient_timeout_' . self::ELIGIBILITY_TRANSIENT );
		parent::set_up();
	}

	public function test_only_one_and_done_is_registered(): void {
		$inventory = new ReflectionProperty( WC_Payments_Admin_Notices::class, 'notices' );
		$inventory->setAccessible( true );

		$this->assertSame( [ 'WC_Payments_One_And_Done_Notice' ], array_map( 'get_class', $inventory->getValue( $this->make_coordinator() ) ) );
	}

	public function test_order_events_clear_notice_eligibility(): void {
		$this->restore_captured_option_cache_on_tear_down();
		$order = new WC_Order();
		$order->save();
		$actions = [ 'woocommerce_payment_complete', 'woocommerce_order_status_completed', 'woocommerce_order_status_processing' ];

		// Avoid counting a cache invalidation from the coordinator created during plugin bootstrap.
		foreach ( $actions as $action ) {
			remove_all_actions( $action );
		}
		$this->make_coordinator()->init_global_hooks();

		foreach ( $actions as $action ) {
			set_transient( self::ELIGIBILITY_TRANSIENT, '1', HOUR_IN_SECONDS );
			$this->assertSame( '1', get_transient( 'wcpay_one_and_done_eligible' ) );

			/** Each WooCommerce order action receives the order ID first. */
			do_action( $action, $order->get_id(), $order ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Exercises an existing hook.

			$this->assertFalse( get_transient( 'wcpay_one_and_done_eligible' ), $action );
		}
	}

	public function test_admin_hooks_dismiss_notice_and_register_retired_assets(): void {
		$merchant_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $merchant_id );
		remove_all_actions( 'admin_init' );
		remove_all_actions( 'admin_enqueue_scripts' );
		$this->make_coordinator()->init_hooks();
		$this->assert_retired_assets_are_available_to_admin_enqueue_consumers();

		$redirect          = new RuntimeException( 'Notice redirect' );
		$redirect_location = null;
		// Interrupt the real redirect before its handler exits the test process.
		add_filter(
			'wp_redirect',
			static function ( string $location ) use ( $redirect, &$redirect_location ): string {
				$redirect_location = $location;
				return self::interrupt_redirect( $redirect );
			}
		);

		$previous_get    = $_GET;
		$had_request_uri = array_key_exists( 'REQUEST_URI', $_SERVER );
		$previous_uri    = $_SERVER['REQUEST_URI'] ?? null;
		try {
			$_GET = [
				'page'                             => 'wc-settings',
				'tab'                              => 'checkout',
				'wcpay-hide-one-and-done-notice'   => '1',
				'_wcpay_one_and_done_notice_nonce' => wp_create_nonce( 'wcpay_hide_one_and_done_notice_nonce' ),
			];

			$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?' . http_build_query( $_GET, '', '&' );

			/** Initializes a WordPress admin request. */
			do_action( 'admin_init' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Exercises an existing hook.
			$this->fail( 'Dismissing the notice should redirect.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( $redirect, $exception );
		} finally {
			$_GET = $previous_get;
			if ( $had_request_uri ) {
				$_SERVER['REQUEST_URI'] = $previous_uri;
			} else {
				unset( $_SERVER['REQUEST_URI'] );
			}
		}

		$this->assertSame( '/wp-admin/admin.php?page=wc-settings&tab=checkout', $redirect_location );
		$this->assertGreaterThan( 0, (int) get_user_meta( $merchant_id, 'wcpay_one_and_done_notice_dismissed_at', true ) );
	}

	private static function interrupt_redirect( RuntimeException $redirect ): string {
		throw $redirect;
	}

	private function assert_retired_assets_are_available_to_admin_enqueue_consumers(): void {
		$registry_keys       = [ 'wp_scripts', 'wp_styles' ];
		$previous_registries = [];
		foreach ( $registry_keys as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$previous_registries[ $key ] = $GLOBALS[ $key ];
			}
		}

		try {
			$GLOBALS['wp_scripts'] = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate asset registration.
			$GLOBALS['wp_styles']  = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate asset registration.

			$available = [];
			add_action(
				'admin_enqueue_scripts',
				static function () use ( &$available ) {
					foreach ( [ 'WCPAY_TEST_TO_LIVE_NOTICE', 'WCPAY_POST_KYC_ACTIVATION_NOTICE' ] as $handle ) {
						$available[ $handle ] = [ wp_script_is( $handle, 'registered' ), wp_style_is( $handle, 'registered' ) ];
					}
				},
				9
			);
			/** Registers and enqueues assets for a WordPress admin screen. */
			do_action( 'admin_enqueue_scripts', 'index.php' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Exercises an existing hook.

			$this->assertSame(
				[
					'WCPAY_TEST_TO_LIVE_NOTICE'        => [ true, true ],
					'WCPAY_POST_KYC_ACTIVATION_NOTICE' => [ true, true ],
				],
				$available
			);
		} finally {
			foreach ( $registry_keys as $key ) {
				if ( array_key_exists( $key, $previous_registries ) ) {
					$GLOBALS[ $key ] = $previous_registries[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	private function make_coordinator(): WC_Payments_Admin_Notices {
		return new WC_Payments_Admin_Notices( WC_Payments::get_gateway(), WC_Payments::get_account_service() );
	}
}
