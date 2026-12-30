<?php
/**
 * Class TracksRuntimeServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use WCPay\Internal\Service\TracksRuntimeService;
use WCPAY_UnitTestCase;

/**
 * TracksRuntimeService unit tests. They go through the filters, as WooCommerce does for every event.
 */
class TracksRuntimeServiceTest extends WCPAY_UnitTestCase {
	public function set_up() {
		parent::set_up();

		wcpay_get_container()->get( TracksRuntimeService::class )->init_hooks();
	}

	/**
	 * @dataProvider provider_server_events
	 */
	public function test_marks_only_the_server_events_of_woopayments( $event_name, ?string $expected ) {
		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce's filter.
		$properties = apply_filters( 'woocommerce_tracks_event_properties', [], $event_name );

		$this->assertSame( $expected, $properties['wcpay_runtime'] ?? null );
	}

	public function provider_server_events(): array {
		return [
			'WooPayments event'                => [ 'wcadmin_wcpay_first_live_sale', 'extension' ],
			"WooCommerce's own event"          => [ 'wcadmin_orders_view', null ],
			'properties of all browser events' => [ false, null ],
		];
	}

	public function test_hands_the_value_to_the_browser() {
		$dependency = wp_scripts()->registered['wp-hooks'];
		$original   = $dependency->extra;

		try {
			wcpay_get_container()->get( TracksRuntimeService::class )->mark_browser_events();
			$this->assertStringContainsString( 'window.wcpayTracksRuntime = "extension";', implode( "\n", $dependency->extra['after'] ) );
		} finally {
			$dependency->extra = $original;
		}
	}
}
