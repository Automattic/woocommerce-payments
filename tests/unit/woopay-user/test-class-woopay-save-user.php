<?php
/**
 * Class WooPay_Save_User_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\WooPay\WooPay_Utilities;

/**
 * WooPay_Save_User unit tests.
 */
class WooPay_Save_User_Test extends WCPAY_UnitTestCase {

	/**
	 * Manifest fixture shaped like `dist/woopay.asset.php`.
	 */
	const SCRIPT_FIXTURE = 'tests/unit/fixtures/script-assets/woopay';

	/**
	 * Script registry present before the test.
	 *
	 * @var WP_Scripts|null
	 */
	private $original_scripts;

	/**
	 * Account service before the test.
	 *
	 * @var WC_Payments_Account
	 */
	private $original_account_service;

	/**
	 * System under test.
	 *
	 * @var WooPay_Save_User
	 */
	private $save_user;

	public function set_up() {
		parent::set_up();

		// Loaded only when WooPay is enabled.
		require_once WCPAY_ABSPATH . 'includes/woopay-user/class-woopay-save-user.php';

		$this->original_scripts = $GLOBALS['wp_scripts'] ?? null;
		// A fresh registry: core's default scripts plus what WooCommerce registers for its blocks below, with the
		// dependencies that matter here: its block checkout packages bring `wc-settings`, `wc-blocks-middleware` and
		// `wp-components` (through `wp-notices`).
		$this->set_scripts_registry( new WP_Scripts() );
		$woocommerce_scripts = [
			'wc-settings'          => [],
			'wc-blocks-middleware' => [],
			'wc-blocks-data-store' => [ 'wc-blocks-middleware', 'wc-settings' ],
			'wc-blocks-checkout'   => [ 'wc-blocks-data-store', 'wc-settings', 'wp-components' ],
		];
		foreach ( $woocommerce_scripts as $handle => $deps ) {
			wp_register_script( $handle, 'https://example.org/' . $handle . '.js', $deps, '1', true );
		}

		$this->original_account_service = WC_Payments::get_account_service();
		$mock_account                   = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturn( [] );
		WC_Payments::set_account_service( $mock_account );

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'woocommerce_available_payment_gateways', [ $this, 'available_gateways' ] );

		$woopay_utilities = $this->createMock( WooPay_Utilities::class );
		$woopay_utilities->method( 'is_country_available' )->willReturn( true );
		$this->save_user = new WooPay_Save_User();
		$this->set_private( 'woopay_util', $woopay_utilities );
		// A manifest fixture, so the tests don't depend on a client build (PHP CI runs without one).
		$this->use_script( self::SCRIPT_FIXTURE );
	}

	public function tear_down() {
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		remove_filter( 'woocommerce_available_payment_gateways', [ $this, 'available_gateways' ] );
		WC_Payments::set_account_service( $this->original_account_service );
		$this->set_scripts_registry( $this->original_scripts );
		unset( $GLOBALS['post'] );

		parent::tear_down();
	}

	/**
	 * Swaps the script registry, so each test starts from core's scripts and its own registrations.
	 *
	 * @param WP_Scripts|null $scripts Registry.
	 */
	private function set_scripts_registry( $scripts ) {
		$GLOBALS['wp_scripts'] = $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restored in tear_down().
	}

	/**
	 * Sets a private property of the system under test.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value.
	 */
	private function set_private( $name, $value ) {
		$property = new ReflectionProperty( WooPay_Save_User::class, $name );
		$property->setAccessible( true );
		$property->setValue( $this->save_user, $value );
	}

	/**
	 * Points the save-user script at a fixture (its `.asset.php` manifest supplies the dependencies).
	 *
	 * @param string $script Script path relative to the plugin, without extension.
	 */
	private function use_script( $script ) {
		$this->set_private( 'script', $script );
	}

	/**
	 * Dependencies of the registered save-user script.
	 *
	 * @return array
	 */
	private function save_user_deps() {
		return wp_scripts()->registered['WCPAY_WOOPAY']->deps;
	}

	/**
	 * Makes a page with the given content the current post, which has_block() reads.
	 *
	 * @param string $content Post content.
	 */
	private function view_page( $content ) {
		$GLOBALS['post'] = self::factory()->post->create_and_get( [ 'post_content' => $content ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Unset in tear_down().
	}

	/**
	 * Makes WooPayments available at checkout.
	 *
	 * @return array
	 */
	public function available_gateways() {
		return [ 'woocommerce_payments' => WC_Payments::get_gateway() ];
	}

	public function test_classic_checkout_does_not_load_the_block_checkout_packages() {
		$this->view_page( '[woocommerce_checkout]' );

		$this->save_user->register_checkout_page_scripts();

		$this->assertTrue( wp_script_is( 'WCPAY_WOOPAY', 'enqueued' ) );
		$this->assertSame(
			[ 'react', 'react-dom', 'react-jsx-runtime', 'wp-data', 'wp-dom-ready', 'wp-i18n', 'wp-polyfill', 'wc-settings', 'wc-blocks-middleware' ],
			$this->save_user_deps()
		);
	}

	public function test_classic_checkout_prints_the_classic_dependencies_instead_of_the_block_checkout_packages() {
		$this->view_page( '[woocommerce_checkout]' );

		$this->save_user->register_checkout_page_scripts();
		$output = get_echo( 'wp_print_scripts' );

		$this->assertStringContainsString( 'script-assets/woopay.js', $output );
		$this->assertStringContainsString( 'example.org/wc-settings.js', $output );
		$this->assertStringContainsString( 'example.org/wc-blocks-middleware.js', $output );
		$this->assertStringNotContainsString( 'example.org/wc-blocks-checkout.js', $output );
		$this->assertStringNotContainsString( 'example.org/wc-blocks-data-store.js', $output );
	}

	public function test_block_checkout_keeps_the_bundle_dependencies() {
		$this->view_page( '<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout"></div><!-- /wp:woocommerce/checkout -->' );

		$this->save_user->register_checkout_page_scripts();

		$this->assertSame(
			[ 'react', 'react-dom', 'react-jsx-runtime', 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-data', 'wp-dom-ready', 'wp-i18n', 'wp-polyfill' ],
			$this->save_user_deps()
		);
	}

	/**
	 * @dataProvider registrations_by_another_plugin
	 *
	 * @param string $src Source of the other plugin's registration.
	 */
	public function test_classic_checkout_leaves_another_plugins_registration_alone( $src ) {
		wp_register_script( 'WCPAY_WOOPAY', $src, [ 'wc-blocks-checkout', 'other-plugin-dependency' ], '1', true );
		$this->view_page( '[woocommerce_checkout]' );

		$this->save_user->register_checkout_page_scripts();

		$this->assertSame( [ 'wc-blocks-checkout', 'other-plugin-dependency' ], $this->save_user_deps() );
	}

	public function registrations_by_another_plugin() {
		return [
			'another script'                         => [ 'https://example.org/other.js' ],
			'another plugin with the same file name' => [ 'https://example.org/wp-content/plugins/other-plugin/dist/woopay.js' ],
			'the WooPayments file itself'            => [ plugins_url( 'dist/woopay.js', WCPAY_PLUGIN_FILE ) ],
		];
	}

	/**
	 * @dataProvider classic_dependencies
	 *
	 * @param string $handle A script the classic list adds.
	 */
	public function test_classic_checkout_prints_a_classic_dependency_registered_after_the_save_user_script( $handle ) {
		wp_deregister_script( $handle );
		$this->view_page( '[woocommerce_checkout]' );

		$this->save_user->register_checkout_page_scripts();
		// Registered later in `wp_enqueue_scripts`, before the page prints its scripts.
		wp_register_script( $handle, 'https://example.org/' . $handle . '.js', [], '1', true );
		$output = get_echo( 'wp_print_scripts' );

		$this->assertSame(
			[ 'react', 'react-dom', 'react-jsx-runtime', 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-data', 'wp-dom-ready', 'wp-i18n', 'wp-polyfill' ],
			$this->save_user_deps()
		);
		$this->assertStringContainsString( 'script-assets/woopay.js', $output );
		$this->assertStringContainsString( 'example.org/wc-settings.js', $output );
		$this->assertStringContainsString( 'example.org/wc-blocks-middleware.js', $output );
	}

	public function test_classic_checkout_prints_a_block_checkout_package_that_a_later_callback_enqueues_when_it_is_not_enqueued() {
		$this->view_page( '[woocommerce_checkout]' );

		$this->save_user->register_checkout_page_scripts();
		// An extension's `wp_enqueue_scripts` callback at priority 20, after WooPayments' at 10.
		if ( ! wp_script_is( 'wp-components', 'enqueued' ) ) {
			wp_enqueue_script( 'wp-components' );
		}
		wp_add_inline_script( 'wp-components', 'window.extensionReady = true;' );
		$output = get_echo( 'wp_print_scripts' );

		$this->assertStringContainsString( 'script-assets/woopay.js', $output );
		$this->assertStringContainsString( 'id="wp-components-js"', $output );
		$this->assertStringContainsString( 'window.extensionReady = true;', $output );
	}

	/**
	 * @dataProvider classic_dependencies
	 *
	 * @param string $handle A script the classic list adds.
	 */
	public function test_classic_checkout_keeps_the_block_checkout_packages_when_a_classic_dependency_is_never_registered( $handle ) {
		wp_deregister_script( $handle );
		$this->view_page( '[woocommerce_checkout]' );

		$this->save_user->register_checkout_page_scripts();

		$this->assertSame(
			[ 'react', 'react-dom', 'react-jsx-runtime', 'wc-blocks-checkout', 'wc-blocks-data-store', 'wp-data', 'wp-dom-ready', 'wp-i18n', 'wp-polyfill' ],
			$this->save_user_deps()
		);
	}

	public function classic_dependencies() {
		return [
			'wc-settings'          => [ 'wc-settings' ],
			'wc-blocks-middleware' => [ 'wc-blocks-middleware' ],
		];
	}
}
