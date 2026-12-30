<?php
/**
 * Class PluginsScreenTest
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Tests\Internal\PluginManagement;

use DOMDocument;
use DOMElement;
use DOMXPath;
use WCPay\Internal\PluginManagement\PluginsScreen;
use WCPAY_UnitTestCase;

/**
 * Tests for the PluginsScreen class.
 */
class PluginsScreenTest extends WCPAY_UnitTestCase {
	public function tear_down() {
		wp_dequeue_script( 'WCPAY_PLUGINS_PAGE' );
		wp_dequeue_style( 'WCPAY_PLUGINS_PAGE' );

		parent::tear_down();
	}

	public function test_adds_the_settings_link_first() {
		( new PluginsScreen() )->init_hooks();

		$links = apply_filters( 'plugin_action_links_' . plugin_basename( WCPAY_PLUGIN_FILE ), [ '<a href="#some-link">Mock link</a>' ] );

		$this->assertCount( 2, $links );
		$this->assertSame( '<a href="#some-link">Mock link</a>', $links[1] );

		$document = new DOMDocument();
		$document->loadHTML( $links[0] );
		$anchors = $document->getElementsByTagName( 'a' );
		$this->assertCount( 1, $anchors );
		$link = $anchors->item( 0 );
		$this->assertInstanceOf( DOMElement::class, $link );
		$xpath = new DOMXPath( $document );
		$this->assertSame( 'Settings', $xpath->evaluate( 'normalize-space(.)', $link ) );

		$query = explode( '?', $link->getAttribute( 'href' ), 2 )[1] ?? '';
		parse_str( $query, $arguments );
		ksort( $arguments );
		$this->assertSame(
			[
				'page'    => 'wc-settings',
				'section' => 'woocommerce_payments',
				'tab'     => 'checkout',
			],
			$arguments
		);
	}

	/**
	 * @dataProvider provider_survey_loads_only_on_the_plugins_screen
	 */
	public function test_survey_loads_only_on_the_plugins_screen( string $screen, bool $expected ) {
		$plugins_screen = new PluginsScreen();
		set_current_screen( $screen );

		$plugins_screen->enqueue_survey();

		$this->assertSame( $expected, wp_script_is( 'WCPAY_PLUGINS_PAGE' ) );
		$this->assertSame( $expected, (bool) has_action( 'admin_footer', [ $plugins_screen, 'render_survey_container' ] ) );
	}

	public function test_renders_the_element_the_survey_script_looks_for() {
		$this->expectOutputRegex( '/<div id="woopayments-plugins-page-app">/' );

		( new PluginsScreen() )->render_survey_container();
	}

	public function provider_survey_loads_only_on_the_plugins_screen(): array {
		return [
			'plugins screen' => [ 'plugins', true ],
			'another screen' => [ 'dashboard', false ],
		];
	}
}
