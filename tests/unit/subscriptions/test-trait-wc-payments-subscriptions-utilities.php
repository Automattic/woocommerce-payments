<?php
/**
 * Class WC_Payments_Subscriptions_Utilities_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Subscriptions_Utilities unit tests.
 *
 * The lookup memo is tested through is_subscriptions_enabled() and a wrapper only: the test bootstrap declares
 * WC_Subscriptions and WC_Subscriptions_Cart, so the two other methods that use it never reach an autoloader here.
 */
class WC_Payments_Subscriptions_Utilities_Test extends WCPAY_UnitTestCase {

	/**
	 * An object using the trait, with a way to ask about any class name.
	 *
	 * @var object
	 */
	private $utilities;

	/**
	 * A class name nothing has asked about before.
	 *
	 * @var string
	 */
	private $class_name;

	/**
	 * Class names the autoloaders were asked for during the test.
	 *
	 * @var string[]
	 */
	private $autoload_requests = [];

	/**
	 * Autoloaders registered by the test, removed in tear_down.
	 *
	 * @var callable[]
	 */
	private $test_autoloaders = [];

	public function set_up() {
		parent::set_up();

		$this->utilities = new class() {
			use WC_Payments_Subscriptions_Utilities;

			public function is_subscriptions_plugin_active() {
				return false;
			}

			public function has_class( string $class_name ): bool {
				return self::wcpay_subscriptions_class_exists( $class_name );
			}
		};

		$this->class_name = uniqid( 'WCPay_Test_Subscriptions_Class_' );
		$this->register_test_autoloader(
			function ( $class_name ) {
				$this->autoload_requests[] = $class_name;
			}
		);
	}

	public function tear_down() {
		foreach ( $this->test_autoloaders as $autoloader ) {
			spl_autoload_unregister( $autoloader );
		}

		parent::tear_down();
	}

	public function test_is_subscriptions_enabled_does_not_repeat_a_failed_class_lookup() {
		$this->utilities->is_subscriptions_enabled();
		$this->autoload_requests = [];

		$this->assertFalse( $this->utilities->is_subscriptions_enabled() );
		$this->assertSame( [], $this->autoload_requests );
	}

	public function test_a_class_from_an_autoloader_registered_after_a_failed_lookup_is_found() {
		$this->assertFalse( $this->utilities->has_class( $this->class_name ) );

		// A plugin that registers its autoloader later in the request, as WooCommerce Subscriptions does when activated.
		$this->register_test_autoloader(
			function ( $class_name ) {
				if ( $class_name === $this->class_name ) {
					class_alias( self::class, $class_name );
				}
			}
		);

		$this->assertTrue( $this->utilities->has_class( $this->class_name ) );
	}

	public function test_a_class_an_existing_autoloader_starts_to_serve_is_found_after_a_plugin_activation() {
		global $wp_actions;

		$serves_class = false;
		$this->register_test_autoloader(
			function ( $class_name ) use ( &$serves_class ) {
				if ( $serves_class && $class_name === $this->class_name ) {
					class_alias( self::class, $class_name );
				}
			}
		);
		$this->assertFalse( $this->utilities->has_class( $this->class_name ) );

		// The Jetpack autoloader serves a plugin activated in the request without registering a new autoloader.
		$serves_class = true;
		$this->assertFalse( $this->utilities->has_class( $this->class_name ) );

		$wp_actions['activated_plugin'] = ( $wp_actions['activated_plugin'] ?? 0 ) + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertTrue( $this->utilities->has_class( $this->class_name ) );
	}

	public function test_a_class_declared_after_a_failed_lookup_is_found() {
		$this->assertFalse( $this->utilities->has_class( $this->class_name ) );

		class_alias( self::class, $this->class_name );

		$this->assertTrue( $this->utilities->has_class( $this->class_name ) );
	}

	public function test_a_failed_lookup_before_plugins_loaded_is_not_remembered() {
		global $wp_actions;

		$plugins_loaded_count = $wp_actions['plugins_loaded'];
		unset( $wp_actions['plugins_loaded'] );
		try {
			$this->assertFalse( $this->utilities->has_class( $this->class_name ) );
		} finally {
			$wp_actions['plugins_loaded'] = $plugins_loaded_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertFalse( $this->utilities->has_class( $this->class_name ) );
		$this->assertCount( 2, $this->autoload_requests );
	}

	/**
	 * Registers an autoloader for the duration of the test.
	 *
	 * @param callable $autoloader The autoloader.
	 */
	private function register_test_autoloader( callable $autoloader ) {
		spl_autoload_register( $autoloader );
		$this->test_autoloaders[] = $autoloader;
	}
}
