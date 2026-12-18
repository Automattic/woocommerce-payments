<?php
/**
 * Class BundledSubscriptionsStateServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\BundledSubscriptionsStateService;
use WCPAY_UnitTestCase;

/**
 * BundledSubscriptionsStateService unit tests.
 *
 * Records are written straight to the order tables, and the counts run against them. The engine is set directly;
 * the storage comes through the mocked legacy proxy.
 */
class BundledSubscriptionsStateServiceTest extends WCPAY_UnitTestCase {
	const STRIPE_ID = 'sub_test_123';

	/**
	 * Service under test, with the running engine under the test's control.
	 *
	 * @var BundledSubscriptionsStateService|MockObject
	 */
	private $service;

	/**
	 * Engine the service reports.
	 *
	 * @var string
	 */
	private $engine = BundledSubscriptionsStateService::ENGINE_WC_SUBSCRIPTIONS;

	/**
	 * Authoritative order store simulated by the legacy proxy.
	 *
	 * @var string
	 */
	private $storage = BundledSubscriptionsStateService::STORAGE_POSTS;

	/**
	 * Next ID for a record that exists only in the HPOS tables.
	 *
	 * @var int
	 */
	private $next_hpos_only_id = 9000000;

	public function set_up() {
		$this->capture_option_cache( BundledSubscriptionsStateService::SNAPSHOT_OPTION, \WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME );
		parent::set_up();
		$this->restore_captured_option_cache_on_tear_down();

		$legacy_proxy = $this->createMock( LegacyProxy::class );
		$legacy_proxy->method( 'call_static' )->willReturnCallback(
			function ( string $class_name, string $method ) {
				if ( \WC_Payments_Utils::class . '::is_hpos_tables_usage_enabled' === $class_name . '::' . $method ) {
					return BundledSubscriptionsStateService::STORAGE_HPOS === $this->storage;
				}
				throw new \LogicException( sprintf( 'Unexpected static call to %s::%s().', $class_name, $method ) );
			}
		);

		$this->service = $this->getMockBuilder( BundledSubscriptionsStateService::class )
			->setConstructorArgs( [ $legacy_proxy ] )
			->onlyMethods( [ 'get_engine' ] )
			->getMock();
		$this->service->method( 'get_engine' )->willReturnCallback(
			function () {
				return $this->engine;
			}
		);

		// Installing the plugin for the test run queues a refresh through the plugin's own instance.
		as_unschedule_all_actions( BundledSubscriptionsStateService::REFRESH_ACTION );
	}

	public function tear_down() {
		as_unschedule_all_actions( BundledSubscriptionsStateService::REFRESH_ACTION );
		parent::tear_down();
	}

	/**
	 * @return array
	 */
	public function provide_loaded_code(): array {
		// The subscriptions API, the WC_Subscriptions class, the core class, a callback on the core's data filter.
		return [
			'WooCommerce Subscriptions'              => [ true, true, true, null, 'wc_subscriptions' ],
			'a core started by WooPayments'          => [ true, false, true, 'wcpay_prepare_subscriptions_copied_data', 'woopayments_core' ],
			'a core started by something else'       => [ true, false, true, null, 'other_core' ],
			'a core with a callback of another name' => [ true, false, true, 'wcpay_prepare_subscriptions_copied_data_elsewhere', 'other_core' ],
			'classes mapped by a plugin that stopped loading' => [ false, true, true, null, 'none' ],
			'the API without a core'                 => [ true, false, false, null, 'none' ],
		];
	}

	/**
	 * @dataProvider provide_loaded_code
	 */
	public function test_detects_the_running_engine_from_what_is_loaded( bool $has_api, bool $has_wcs_class, bool $has_core_class, ?string $data_callback, string $expected ) {
		$answers      = [
			'function_exists' => [ 'wcs_get_subscriptions' => $has_api ],
			'class_exists'    => [
				'WC_Subscriptions'             => $has_wcs_class,
				'WC_Subscriptions_Core_Plugin' => $has_core_class,
			],
		];
		$legacy_proxy = $this->createMock( LegacyProxy::class );
		$legacy_proxy->method( 'call_function' )->willReturnCallback(
			function ( string $name, ...$params ) use ( $answers ) {
				if ( 'has_filter' === $name ) {
					return has_filter( ...$params );
				}
				if ( ! isset( $answers[ $name ][ $params[0] ] ) ) {
					throw new \LogicException( sprintf( 'Unexpected call to %s( %s ).', $name, $params[0] ) );
				}
				return $answers[ $name ][ $params[0] ];
			}
		);
		if ( null !== $data_callback ) {
			add_filter( 'wc_subscriptions_object_data', $data_callback, PHP_INT_MAX );
		}

		try {
			$engine = ( new BundledSubscriptionsStateService( $legacy_proxy ) )->get_engine();
		} finally {
			if ( null !== $data_callback ) {
				remove_filter( 'wc_subscriptions_object_data', $data_callback, PHP_INT_MAX );
			}
		}

		$this->assertSame( $expected, $engine );
	}

	/**
	 * @return array
	 */
	public function provide_storage(): array {
		return [
			'posts authoritative' => [ BundledSubscriptionsStateService::STORAGE_POSTS, 'posts' ],
			'HPOS authoritative'  => [ BundledSubscriptionsStateService::STORAGE_HPOS, 'hpos' ],
		];
	}

	/**
	 * @dataProvider provide_storage
	 */
	public function test_counts_only_live_subscriptions_linked_to_stripe_billing( string $storage, string $expected_storage ) {
		$this->skip_without_hpos_tables_when( $storage );
		$this->storage = $storage;
		$link          = [ BundledSubscriptionsStateService::LINK_META_KEY => self::STRIPE_ID ];
		$active_id     = $this->add_subscription( $storage, 'wc-active', $link );
		// A second link row on the same subscription must not count it twice.
		$this->add_meta( $storage, $active_id, BundledSubscriptionsStateService::LINK_META_KEY, self::STRIPE_ID );
		$this->add_subscription( $storage, 'wc-on-hold', $link );
		$this->add_subscription( $storage, 'wc-pending-cancel', $link );
		$this->add_subscription( $storage, 'wc-cancelled', $link );
		$this->add_subscription( $storage, 'wc-expired', $link );
		$this->add_subscription( $storage, 'wc-pending', $link );
		$this->add_subscription( $storage, 'wc-active', [ BundledSubscriptionsStateService::LINK_META_KEY => '' ] );
		$this->add_subscription( $storage, 'wc-active', [ '_migrated_wcpay_subscription_id' => self::STRIPE_ID ] );
		$this->add_subscription( $storage, 'wc-active', $link, 'shop_order' );

		$this->service->refresh();

		$snapshot = $this->service->get_snapshot();
		$this->assertSame( 3, $snapshot['linked'] );
		$this->assertNull( $snapshot['other_live'] );
		$this->assertFalse( $snapshot['failed'] );
		$this->assertSame( 'wc_subscriptions', $snapshot['engine'] );
		$this->assertSame( $expected_storage, $snapshot['storage'] );
	}

	/**
	 * @return array
	 */
	public function provide_other_live_engines(): array {
		return [
			'built-in engine'                   => [ BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, false, 2, 2 ],
			'built-in engine, every one linked' => [ BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, false, 0, 0 ],
			'no engine, built-in flag on'       => [ BundledSubscriptionsStateService::ENGINE_NONE, true, 2, 2 ],
			'no engine, built-in flag off'      => [ BundledSubscriptionsStateService::ENGINE_NONE, false, 2, null ],
			'WooCommerce Subscriptions'         => [ BundledSubscriptionsStateService::ENGINE_WC_SUBSCRIPTIONS, true, 2, null ],
			'another copy of the core'          => [ BundledSubscriptionsStateService::ENGINE_OTHER_CORE, true, 2, null ],
		];
	}

	/**
	 * @dataProvider provide_other_live_engines
	 */
	public function test_counts_unlinked_subscriptions_only_where_the_built_in_engine_runs_them( string $engine, bool $flag, int $unlinked, ?int $expected ) {
		$this->engine = $engine;
		update_option( \WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, $flag ? '1' : '0' );
		$this->add_subscription( $this->storage, 'wc-active', [ BundledSubscriptionsStateService::LINK_META_KEY => self::STRIPE_ID ] );
		foreach ( array_slice( [ 'wc-active', 'wc-on-hold' ], 0, $unlinked ) as $status ) {
			$this->add_subscription( $this->storage, $status );
		}

		$this->service->refresh();

		$snapshot = $this->service->get_snapshot();
		$this->assertSame( 1, $snapshot['linked'] );
		$this->assertSame( $expected, $snapshot['other_live'] );
	}

	/**
	 * @dataProvider provide_storage
	 */
	public function test_reports_zero_when_no_subscription_is_live( string $storage, string $expected_storage ) {
		$this->skip_without_hpos_tables_when( $storage );
		$this->storage = $storage;
		$this->engine  = BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE;
		$this->add_subscription( $storage, 'wc-cancelled', [ BundledSubscriptionsStateService::LINK_META_KEY => self::STRIPE_ID ] );

		$this->service->refresh();

		$snapshot = $this->service->get_snapshot();
		$this->assertSame( $expected_storage, $snapshot['storage'] );
		$this->assertSame( 0, $snapshot['linked'] );
		$this->assertSame( 0, $snapshot['other_live'] );
		$this->assertFalse( $snapshot['failed'] );
	}

	/**
	 * @return array
	 */
	public function provide_failed_counts(): array {
		$wc_subscriptions = BundledSubscriptionsStateService::ENGINE_WC_SUBSCRIPTIONS;
		$posts            = BundledSubscriptionsStateService::STORAGE_POSTS;
		$hpos             = BundledSubscriptionsStateService::STORAGE_HPOS;

		// Engine, authoritative store, the query that fails and what replaces it, then the expected linked and other
		// live counts. The store has one linked live subscription.
		return [
			'every subscription query fails'   => [ $wc_subscriptions, $posts, '/shop_subscription/', 'SELECT * FROM table_that_does_not_exist', [ null, null ] ],
			'the unlinked count has no result' => [ BundledSubscriptionsStateService::ENGINE_WOOPAYMENTS_CORE, $hpos, '/^SELECT COUNT\(\*\) FROM .*shop_subscription/s', 'SELECT NULL', [ 1, null ] ],
			// Unlinked subscriptions are not counted here, so only the linked count can mark the observation failed.
			'the linked count fails'           => [ $wc_subscriptions, $hpos, '/^SELECT COUNT\( DISTINCT o\.id \) FROM \w+wc_orders o\s/', 'SELECT * FROM table_that_does_not_exist', [ null, null ] ],
		];
	}

	/**
	 * @dataProvider provide_failed_counts
	 */
	public function test_a_failed_count_is_stored_as_unknown( string $engine, string $storage, string $failing_query, string $replacement, array $expected_counts ) {
		$this->skip_without_hpos_tables_when( $storage );
		$this->engine  = $engine;
		$this->storage = $storage;
		$this->add_subscription( $storage, 'wc-active', [ BundledSubscriptionsStateService::LINK_META_KEY => self::STRIPE_ID ] );

		$this->refresh_with_failing_query( $failing_query, $replacement );

		$snapshot = $this->service->get_snapshot();
		$this->assertSame( $expected_counts, [ $snapshot['linked'], $snapshot['other_live'] ] );
		$this->assertTrue( $snapshot['failed'] );
	}

	public function test_registers_the_background_refresh_and_the_admin_checks() {
		// An engine the plugin's own instance never reports, so the snapshot shows which instance counted.
		$this->engine = BundledSubscriptionsStateService::ENGINE_OTHER_CORE;
		$this->service->init_hooks();

		/** This action is documented in src/Internal/Service/BundledSubscriptionsStateService.php */
		do_action( 'wcpay_bundled_subscriptions_refresh' );

		$this->assertSame( 'other_core', $this->service->get_snapshot()['engine'] );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->service, 'maybe_schedule_refresh' ] ) );
		$this->assertNotFalse( has_action( 'woocommerce_woocommerce_payments_updated', [ $this->service, 'schedule_refresh' ] ) );
	}

	public function test_stores_the_snapshot_without_autoloading_it() {
		global $wpdb;

		$this->service->refresh();

		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", 'wcpay_bundled_subscriptions_snapshot' ) );
		$this->assertContains( $autoload, [ 'no', 'off' ] );
	}

	public function test_an_upgrade_queues_one_refresh_and_counts_nothing() {
		$this->service->init_hooks();
		$this->add_subscription( $this->storage, 'wc-active', [ BundledSubscriptionsStateService::LINK_META_KEY => self::STRIPE_ID ] );

		// Twice, as when two requests both run the update.
		/** This action is documented in includes/class-wc-payments.php */
		do_action( 'woocommerce_woocommerce_payments_updated' );
		/** This action is documented in includes/class-wc-payments.php */
		do_action( 'woocommerce_woocommerce_payments_updated' );

		$this->assertNull( $this->service->get_snapshot() );
		$pending = as_get_scheduled_actions(
			[
				'hook'   => 'wcpay_bundled_subscriptions_refresh',
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			],
			'ids'
		);
		$this->assertCount( 1, $pending );
	}

	/**
	 * @return array
	 */
	public function provide_refresh_schedules(): array {
		$failed = [
			'linked' => null,
			'failed' => true,
		];

		return [
			'nothing stored'                        => [ null, 0, true ],
			'counted today'                         => [ [], 20 * HOUR_IN_SECONDS, false ],
			'counted over a day ago'                => [ [], DAY_IN_SECONDS + 60, true ],
			'counted today, but the engine changed' => [ [ 'engine' => BundledSubscriptionsStateService::ENGINE_NONE ], 60, true ],
			// A failed count waits for the daily refresh rather than queueing one on every admin request.
			'failed today'                          => [ $failed, HOUR_IN_SECONDS, false ],
			'failed over a day ago'                 => [ $failed, DAY_IN_SECONDS + 60, true ],
		];
	}

	/**
	 * @dataProvider provide_refresh_schedules
	 */
	public function test_admin_requests_queue_a_refresh_only_when_due( ?array $changes, int $age, bool $expected ) {
		$this->login_as_store_manager();
		if ( null !== $changes ) {
			$this->store_snapshot( $changes, $age );
		}

		$this->service->maybe_schedule_refresh();

		$this->assertSame( $expected, as_has_scheduled_action( 'wcpay_bundled_subscriptions_refresh' ) );
	}

	public function test_admin_requests_by_other_users_queue_nothing() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->service->maybe_schedule_refresh();

		$this->assertFalse( as_has_scheduled_action( 'wcpay_bundled_subscriptions_refresh' ) );
	}

	/**
	 * @return array
	 */
	public function provide_snapshot_ages(): array {
		return [
			'checked a day ago'             => [ [ 'checked_at' => time() - DAY_IN_SECONDS ], true ],
			'checked over a week ago'       => [ [ 'checked_at' => time() - WEEK_IN_SECONDS - HOUR_IN_SECONDS ], false ],
			'without a time it was checked' => [ [], false ],
		];
	}

	/**
	 * @dataProvider provide_snapshot_ages
	 */
	public function test_a_snapshot_is_shown_for_a_week_after_its_count( array $snapshot, bool $expected ) {
		$this->assertSame( $expected, $this->service->is_fresh( $snapshot ) );
	}

	public function test_a_switched_site_is_neither_counted_nor_reported() {
		$this->store_snapshot(
			[
				'linked'     => 3,
				'other_live' => 2,
			],
			60
		);
		$stored       = get_option( BundledSubscriptionsStateService::SNAPSHOT_OPTION );
		$legacy_proxy = $this->createMock( LegacyProxy::class );
		$legacy_proxy->method( 'call_function' )->willReturnMap(
			[
				[ 'is_multisite', true ],
				[ 'ms_is_switched', true ],
			]
		);
		$service = new BundledSubscriptionsStateService( $legacy_proxy );

		$service->schedule_refresh();
		$service->refresh();
		$report = $service->get_report();

		$this->assertFalse( as_has_scheduled_action( BundledSubscriptionsStateService::REFRESH_ACTION ) );
		$this->assertSame( $stored, get_option( BundledSubscriptionsStateService::SNAPSHOT_OPTION ) );
		$this->assertSame(
			[
				'engine'     => null,
				'storage'    => null,
				'flag'       => null,
				'checked_at' => null,
				'linked'     => null,
				'other_live' => null,
			],
			$report
		);
	}

	/**
	 * @return array
	 */
	public function provide_reports(): array {
		$no_counts = [ null, null ];

		return [
			'a current observation'       => [ [], 60, [ 3, 2 ] ],
			'over a week old'             => [ [], 8 * DAY_IN_SECONDS, $no_counts ],
			'nothing stored'              => [ null, 0, $no_counts ],
			'a failed count'              => [ [ 'failed' => true ], 60, $no_counts ],
			'the engine changed'          => [ [ 'engine' => BundledSubscriptionsStateService::ENGINE_NONE ], 60, $no_counts ],
			'the order store changed'     => [ [ 'storage' => BundledSubscriptionsStateService::STORAGE_HPOS ], 60, $no_counts ],
			'the built-in option changed' => [ [ 'flag' => true ], 60, $no_counts ],
		];
	}

	/**
	 * @dataProvider provide_reports
	 */
	public function test_report_sends_counts_only_from_an_observation_it_can_vouch_for( ?array $changes, int $age, array $expected_counts ) {
		$checked_at = null;
		if ( null !== $changes ) {
			$counts     = [
				'linked'     => 3,
				'other_live' => 2,
			];
			$checked_at = $this->store_snapshot( $changes + $counts, $age );
		}

		$report = $this->service->get_report();

		$this->assertSame( $expected_counts, [ $report['linked'], $report['other_live'] ] );
		$this->assertSame( $checked_at, $report['checked_at'] );
		// The site itself is described as it is now, whatever the stored observation says.
		$this->assertSame( [ 'wc_subscriptions', 'posts', false ], [ $report['engine'], $report['storage'], $report['flag'] ] );
	}

	/**
	 * Adds a subscription (or another order type) to one order store.
	 *
	 * @param string $storage Store to write to.
	 * @param string $status  Status.
	 * @param array  $meta    Meta to add.
	 * @param string $type    Order type.
	 *
	 * @return int The record ID.
	 */
	private function add_subscription( string $storage, string $status, array $meta = [], string $type = 'shop_subscription' ): int {
		global $wpdb;

		if ( BundledSubscriptionsStateService::STORAGE_HPOS === $storage ) {
			$id = $this->next_hpos_only_id++;
			$this->add_hpos_row( $id, $status, $meta, $type );
			return $id;
		}

		$wpdb->insert(
			$wpdb->posts,
			[
				'post_type'             => $type,
				'post_status'           => $status,
				'post_title'            => 'Subscription',
				'post_content'          => '',
				'post_excerpt'          => '',
				'to_ping'               => '',
				'pinged'                => '',
				'post_content_filtered' => '',
			]
		);
		$id = (int) $wpdb->insert_id;
		foreach ( $meta as $key => $value ) {
			$this->add_meta( $storage, $id, $key, $value );
		}

		return $id;
	}

	/**
	 * Adds a row with a given ID to the HPOS tables.
	 *
	 * @param int    $id     Record ID.
	 * @param string $status Status.
	 * @param array  $meta   Meta.
	 * @param string $type   Order type.
	 */
	private function add_hpos_row( int $id, string $status, array $meta, string $type = 'shop_subscription' ) {
		global $wpdb;
		$wpdb->insert(
			$wpdb->prefix . 'wc_orders',
			[
				'id'     => $id,
				'type'   => $type,
				'status' => $status,
			]
		);
		foreach ( $meta as $key => $value ) {
			$this->add_meta( BundledSubscriptionsStateService::STORAGE_HPOS, $id, $key, $value );
		}
	}

	/**
	 * Adds one meta row to a record in one order store.
	 *
	 * @param string $storage Store to write to.
	 * @param int    $id      Record ID.
	 * @param string $key     Meta key.
	 * @param string $value   Meta value.
	 */
	private function add_meta( string $storage, int $id, string $key, string $value ) {
		global $wpdb;
		$is_hpos = BundledSubscriptionsStateService::STORAGE_HPOS === $storage;

		$wpdb->insert(
			$is_hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
			[
				( $is_hpos ? 'order_id' : 'post_id' ) => $id,
				'meta_key'                            => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'                          => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
	}

	/**
	 * Refreshes while queries matching a pattern are replaced, as when the database fails them.
	 *
	 * @param string $pattern     Regular expression for the queries to replace.
	 * @param string $replacement Query run in their place.
	 */
	private function refresh_with_failing_query( string $pattern, string $replacement ) {
		global $wpdb;
		$fail = function ( $query ) use ( $pattern, $replacement ) {
			return preg_match( $pattern, $query ) ? $replacement : $query;
		};
		add_filter( 'query', $fail );
		$suppressed = $wpdb->suppress_errors( true );

		try {
			$this->service->refresh();
		} finally {
			remove_filter( 'query', $fail );
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Stores a snapshot that matches the simulated site, with nothing found, taken some time ago.
	 *
	 * @param array $changes Values that differ from that snapshot.
	 * @param int   $age     Seconds since it was taken.
	 *
	 * @return int When it was taken.
	 */
	private function store_snapshot( array $changes, int $age ): int {
		$checked_at = time() - $age;
		update_option(
			BundledSubscriptionsStateService::SNAPSHOT_OPTION,
			array_merge(
				[
					'checked_at' => $checked_at,
					'engine'     => $this->engine,
					'storage'    => $this->storage,
					'flag'       => false,
					'linked'     => 0,
					'other_live' => null,
					'failed'     => false,
				],
				$changes
			),
			false
		);

		return $checked_at;
	}

	/**
	 * Logs in a user who manages WooCommerce.
	 */
	private function login_as_store_manager() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Skips the test when it needs the HPOS tables and they are not installed.
	 *
	 * @param string $storage The storage the test needs.
	 */
	private function skip_without_hpos_tables_when( string $storage ) {
		if ( BundledSubscriptionsStateService::STORAGE_HPOS === $storage && ! $this->hpos_tables_exist() ) {
			$this->markTestSkipped( 'The HPOS tables are not installed.' );
		}
	}

	/**
	 * Whether the HPOS tables exist in the test database.
	 *
	 * @return bool
	 */
	private function hpos_tables_exist(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'wc_orders';
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}
}
