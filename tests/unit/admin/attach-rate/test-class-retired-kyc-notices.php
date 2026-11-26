<?php
/**
 * Tests for retired activation notices.
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Extensions can still depend on the retired notices' asset handles.
 */
class Retired_Kyc_Notices_Test extends WCPAY_UnitTestCase {

	/**
	 * The handles are registered on any admin screen, whatever the user's capabilities, before extensions enqueue.
	 *
	 * @dataProvider retired_asset_handles_provider
	 */
	public function test_extensions_can_depend_on_retired_asset_handles( string $handle ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		remove_all_actions( 'admin_enqueue_scripts' );
		( new WC_Payments_Admin_Notices( WC_Payments::get_gateway(), WC_Payments::get_account_service() ) )->init_global_hooks();
		$previous_scripts = wp_scripts();
		$previous_styles  = wp_styles();
		try {
			$GLOBALS['wp_scripts'] = new WP_Scripts(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate dependency resolution.
			$GLOBALS['wp_styles']  = new WP_Styles(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate dependency resolution.
			$registered_on_enqueue = null;
			add_action(
				'admin_enqueue_scripts',
				static function () use ( $handle, &$registered_on_enqueue ) {
					$registered_on_enqueue = [ wp_script_is( $handle, 'registered' ), wp_style_is( $handle, 'registered' ) ];
					wp_register_script( 'kyc-test-extension', 'https://example.test/extension.js', [ $handle ], '1.0', true );
					wp_register_style( 'kyc-test-extension', 'https://example.test/extension.css', [ $handle ], '1.0' );
				}
			);

			/** Registers and enqueues assets for a WordPress admin screen. */
			do_action( 'admin_enqueue_scripts', 'index.php' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment -- Exercises an existing hook.
			ob_start();
			wp_scripts()->do_items( [ 'kyc-test-extension' ], 1 );
			wp_styles()->do_items( [ 'kyc-test-extension' ] );
			$output = ob_get_clean();

			$this->assertSame( [ true, true ], $registered_on_enqueue );
			$this->assertStringContainsString( 'https://example.test/extension.js', $output );
			$this->assertStringContainsString( 'https://example.test/extension.css', $output );
			$this->assertFalse( wp_scripts()->registered[ $handle ]->src );
			$this->assertFalse( wp_styles()->registered[ $handle ]->src );
		} finally {
			$GLOBALS['wp_scripts'] = $previous_scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original registry.
			$GLOBALS['wp_styles']  = $previous_styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the original registry.
		}
	}

	public function retired_asset_handles_provider(): array {
		return [
			[ 'WCPAY_TEST_TO_LIVE_NOTICE' ],
			[ 'WCPAY_POST_KYC_ACTIVATION_NOTICE' ],
			[ 'wcpay-subscription-product-onboarding-modal' ],
			[ 'wcpay-subscription-product-onboarding-toast' ],
		];
	}
}
