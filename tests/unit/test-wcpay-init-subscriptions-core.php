<?php
/**
 * Class WCPay_Init_Subscriptions_Core_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Tests for wcpay_init_subscriptions_core() in woocommerce-payments.php.
 */
class WCPay_Init_Subscriptions_Core_Test extends WCPAY_UnitTestCase {
	const ACTIVE_PLUGINS = [ 'woocommerce-subscriptions/woocommerce-subscriptions.php' ];

	public function test_plugin_activity_is_checked_without_reading_plugin_headers() {
		$active_plugins_reads = 0;
		add_filter( 'wcpay_is_wcpay_subscriptions_enabled', '__return_true' );
		add_filter(
			'pre_option_active_plugins',
			static function () use ( &$active_plugins_reads ) {
				++$active_plugins_reads;
				return self::ACTIVE_PLUGINS;
			}
		);

		wcpay_init_subscriptions_core();

		$this->assertGreaterThan( 0, $active_plugins_reads, 'The active plugins option should be consulted.' );
		$this->assertFalse(
			has_filter( 'wc_subscriptions_object_data', 'wcpay_prepare_subscriptions_copied_data' ),
			'WooCommerce Subscriptions is active, so the bundled subscriptions-core should not start.'
		);
		// get_plugins() keeps the list it builds from the plugin headers in this cache group, which set_up() empties.
		$this->assertFalse( (bool) wp_cache_get( 'plugins', 'plugins' ), 'get_plugins() ran, which reads the header of every plugin file.' );
	}

	/**
	 * @dataProvider request_provider
	 *
	 * @param bool   $is_activation Whether the request can activate WooCommerce Subscriptions.
	 * @param string $request_uri   The requested URI.
	 * @param string $method        The request method.
	 * @param string $script        The script that runs, as WordPress detects it.
	 */
	public function test_requests_that_activate_the_extension_skip_the_built_in_engine( bool $is_activation, string $request_uri, string $method = 'POST', string $script = 'index.php' ) {
		$active_plugins_reads = 0;
		add_filter( 'wcpay_is_wcpay_subscriptions_enabled', '__return_true' );
		// Reports the extension as active, so that the requests that do get this far don't start the engine in the tests.
		add_filter(
			'pre_option_active_plugins',
			static function () use ( &$active_plugins_reads ) {
				++$active_plugins_reads;
				return self::ACTIVE_PLUGINS;
			}
		);
		$original_server           = $_SERVER;
		$original_pagenow          = $GLOBALS['pagenow'] ?? null;
		$_SERVER['REQUEST_URI']    = $request_uri;
		$_SERVER['REQUEST_METHOD'] = $method;
		$GLOBALS['pagenow']        = $script;
		wp_parse_str( (string) wp_parse_url( $request_uri, PHP_URL_QUERY ), $_REQUEST );

		wcpay_init_subscriptions_core();

		// A leaked REST URI makes later tests believe they run in a REST request.
		$_SERVER            = $original_server;
		$GLOBALS['pagenow'] = $original_pagenow;

		$this->assertSame( $is_activation, 0 === $active_plugins_reads );
	}

	public function request_provider(): array {
		return [
			'Extensions: activate'          => [ true, '/wp-json/wc/v3/marketplace/subscriptions/activate-plugin?_locale=user' ],
			'Extensions: install'           => [ true, '/wp-json/wc/v3/marketplace/subscriptions/activate' ],
			'Extensions: connect'           => [ true, '/wp-json/wc/v3/marketplace/subscriptions/connect' ],
			'WooCommerce.com installer'     => [ true, '/store/wp-json/wccom-site/v3/installer' ],
			'WordPress plugins endpoint'    => [ true, '/wp-json/wp/v2/plugins/woocommerce-subscriptions/woocommerce-subscriptions' ],
			'another REST route'            => [ false, '/wp-json/wc/v3/orders' ],
			'route named in the query only' => [ false, '/checkout/?x=/wp-json/wccom-site/v3/installer' ],
			'cron with a REST path'         => [ false, '/wp-cron.php/wp-json/wccom-site/v3/installer', 'POST', 'wp-cron.php' ],
			'GET, which can run cron jobs'  => [ false, '/wp-json/wccom-site/v3/installer', 'GET' ],
			'path overridden by rest_route' => [ false, '/wp-json/wccom-site/v3/installer?rest_route=/wc/store/v1/checkout' ],
		];
	}
}
