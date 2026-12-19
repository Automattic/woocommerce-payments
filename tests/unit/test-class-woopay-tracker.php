<?php
/**
 * Class WooPay_Tracker_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\WooPay_Tracker;

// Test helpers are not autoloaded.
require_once __DIR__ . '/helpers/trait-wcpay-checkout-endpoint-fixture.php';

/**
 * WooPay_Tracker unit tests.
 */
class WooPay_Tracker_Test extends WCPAY_UnitTestCase {
	use WCPay_Checkout_Endpoint_Fixture;

	/**
	 * @var WooPay_Tracker
	 */
	private $tracker;

	/**
	 * @var WC_Payments_Http
	 */
	private $http_client_stub;

	/**
	 * @var WC_Payments_Account
	 */
	private $mock_account;

	/**
	 * @var WCPay\Database_Cache
	 */
	private $mock_cache;

	/**
	 * @var WCPay\Database_Cache
	 */
	private $cache;

	private const TRACKER_ADMIN_SCREEN = 'wcpay-tracker-admin';

	private const SCREEN_GLOBALS = [
		'current_screen' => true,
		'typenow'        => true,
		'taxnow'         => true,
	];

	/**
	 * @var array
	 */
	private $previous_screen_globals;

	/**
	 * @var ReflectionProperty|null
	 */
	private $screen_registry;

	/**
	 * @var array
	 */
	private $previous_screen_entry;

	private const TRACKS_REQUEST_FIELDS = [
		'tracksNonce'     => true,
		'tracksEvents'    => true,
		'tracksEventName' => true,
		'tracksEventProp' => true,
	];

	private const OTHER_GATEWAY = 'cod';

	private const PAYMENT_TITLE = 'Card';

	private const EVENT_BEFORE_CHECKOUT = 'cart_page_view';

	private const EVENT_AFTER_CHECKOUT = 'order_success_page_view';

	public function setUp(): void {
		$this->previous_screen_globals = array_intersect_key( $GLOBALS, self::SCREEN_GLOBALS );
		parent::setUp();

		$this->http_client_stub = $this->createMock( WC_Payments_Http::class );
		$this->http_client_stub->method( 'is_user_connected' )->willReturn( true );
		$this->http_client_stub->method( 'get_connected_user_data' )->willReturn( [ 'ID' => 1234 ] );

		$this->tracker = new WooPay_Tracker( $this->http_client_stub );
		$this->tracker->init_hooks();

		$this->cache      = WC_Payments::get_database_cache();
		$this->mock_cache = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );
		$gateway = WC_Payments::get_gateway();
		$this->preserve_gateway_settings( $gateway );
		$gateway->enable();

		$this->mock_account = $this->createMock( WC_Payments_Account::class );
		update_option( 'woocommerce_allow_tracking', 'yes' );
	}

	public function tearDown(): void {
		try {
			$this->tear_down_checkout_endpoint_fixture();
			WC_Payments::set_database_cache( $this->cache );
			parent::tearDown();
		} finally {
			if ( $this->screen_registry ) {
				$registry = $this->screen_registry->getValue();
				unset( $registry[ self::TRACKER_ADMIN_SCREEN ] );
				$this->screen_registry->setValue( null, $registry + $this->previous_screen_entry );
			}

			foreach ( self::SCREEN_GLOBALS as $name => $unused ) {
				if ( array_key_exists( $name, $this->previous_screen_globals ) ) {
					$GLOBALS[ $name ] = $this->previous_screen_globals[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	public function test_tracks_obeys_woopay_flag(): void {
		$is_woopay_eligible   = false;
		$is_account_connected = true;

		$this->setup_woopay_environment( $is_woopay_eligible, $is_account_connected );
		$this->assertFalse( $this->tracker->should_enable_tracking() );
	}

	public function test_does_not_track_admin_pages(): void {
		$is_woopay_eligible   = true;
		$is_account_connected = true;
		$is_admin_page        = true;
		$this->setup_woopay_environment( $is_woopay_eligible, $is_account_connected, $is_admin_page );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );
		wp_set_current_user( 0 );

		$this->assertFalse( $this->tracker->should_enable_tracking() );
	}

	public function test_does_track_non_admins(): void {
		$is_woopay_eligible   = true;
		$is_account_connected = true;
		$this->setup_woopay_environment( $is_woopay_eligible, $is_account_connected );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );

		global $wp_roles;
		$all_roles = array_diff( array_keys( $wp_roles->get_names() ), [ 'administrator' ] );

		foreach ( $all_roles as $role ) {
			wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );
			$this->assertTrue( $this->tracker->should_enable_tracking(), "Tracking should be enabled for the $role role." );
		}
	}

	public function test_does_not_track_when_account_not_connected(): void {
		$is_woopay_eligible   = true;
		$is_account_connected = false;
		$this->setup_woopay_environment( $is_woopay_eligible, $is_account_connected );
		$this->assertFalse( $this->tracker->should_enable_tracking() );
	}

	public function test_shopper_tracking_config_is_enabled_when_woopay_is_not_eligible(): void {
		$is_woopay_eligible   = false;
		$is_account_connected = true;
		$this->setup_woopay_environment( $is_woopay_eligible, $is_account_connected );

		$config = $this->tracker->add_tracking_config_to_payment_fields( [] );
		$params = $this->tracker->add_tracking_config_to_express_checkout( [] );

		$this->assertTrue( $config['isShopperTrackingEnabled'] );
		$this->assertTrue( $params['is_shopper_tracking_enabled'] );
	}

	public function test_shopper_tracking_config_is_disabled_when_store_opts_out(): void {
		$is_woopay_eligible   = true;
		$is_account_connected = true;
		$this->setup_woopay_environment( $is_woopay_eligible, $is_account_connected );
		update_option( 'woocommerce_allow_tracking', 'no' );

		$config = $this->tracker->add_tracking_config_to_payment_fields( [] );
		$params = $this->tracker->add_tracking_config_to_express_checkout( [] );

		$this->assertFalse( $config['isShopperTrackingEnabled'] );
		$this->assertFalse( $params['is_shopper_tracking_enabled'] );
	}

	public function test_ajax_tracks_records_each_batched_event(): void {
		$recorded = [];
		$tracker  = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->exactly( 2 ) )
			->method( 'maybe_record_event' )
			->willReturnCallback(
				function ( $event, $data ) use ( &$recorded ) {
					$recorded[] = [ $event, $data ];
					return true;
				}
			);
		$events = wp_slash(
			wp_json_encode(
				[
					[
						'name'       => 'product_page_view',
						'properties' => [ 'record_event_data' => [ 'track_on_all_stores' => true ] ],
					],
					[
						'name'       => 'gpay_button_load',
						'properties' => [ 'source' => 'product' ],
					],
				]
			)
		);

		$this->call_ajax_tracks( $tracker, [ 'tracksEvents' => $events ] );

		$this->assertSame(
			[
				[ 'product_page_view', [ 'record_event_data' => [ 'track_on_all_stores' => true ] ] ],
				[ 'gpay_button_load', [ 'source' => 'product' ] ],
			],
			$recorded
		);
	}

	public function test_ajax_tracks_skips_invalid_batched_events(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->once() )
			->method( 'maybe_record_event' )
			->with( 'cart_page_view', [] );
		$events = wp_slash(
			wp_json_encode(
				[
					'not an event',
					[ 'properties' => [ 'source' => 'cart' ] ],
					[ 'name' => [ 'not', 'a', 'string' ] ],
					[
						'name'       => 'cart_page_view',
						'properties' => 'not an array',
					],
				]
			)
		);

		$this->call_ajax_tracks( $tracker, [ 'tracksEvents' => $events ] );
	}

	public function test_ajax_tracks_limits_the_number_of_batched_events(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->exactly( 20 ) )->method( 'maybe_record_event' );
		$request = [ 'tracksEvents' => wp_slash( wp_json_encode( array_fill( 0, WooPay_Tracker::MAX_BATCHED_EVENTS + 5, [ 'name' => 'cart_page_view' ] ) ) ) ];

		$this->call_ajax_tracks( $tracker, $request );
	}

	public function test_ajax_tracks_rejects_batched_events_that_are_not_an_array(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->never() )->method( 'maybe_record_event' );
		$request = [
			'tracksEvents'    => 'not json',
			// A valid single event, so falling through to the single-event path would record it and succeed.
			'tracksEventName' => 'cart_page_view',
		];

		$response = $this->call_ajax_tracks( $tracker, $request );

		$this->assertSame(
			[
				'success' => false,
				'data'    => 'No valid event name or type.',
			],
			$response
		);
	}

	public function test_ajax_tracks_records_a_single_event(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->once() )
			->method( 'maybe_record_event' )
			->with( 'cart_page_view', [ 'source' => 'cart' ] );
		$request = [
			'tracksEventName' => 'cart_page_view',
			'tracksEventProp' => wp_slash( wp_json_encode( [ 'source' => 'cart' ] ) ),
		];

		$this->call_ajax_tracks( $tracker, $request );
	}

	public function test_ajax_tracks_does_not_record_alias_user_events_from_the_browser(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->once() )
			->method( 'maybe_record_event' )
			->with( 'cart_page_view', [] );
		$events = wp_slash(
			wp_json_encode(
				[
					[
						'name'       => '_aliasUser',
						'properties' => [ 'anonId' => 'someone-else' ],
					],
					[ 'name' => 'cart_page_view' ],
				]
			)
		);

		$this->call_ajax_tracks( $tracker, [ 'tracksEvents' => $events ] );
	}

	public function test_ajax_tracks_does_not_record_a_single_alias_user_event_from_the_browser(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->never() )->method( 'maybe_record_event' );
		$request = [ 'tracksEventName' => '_aliasUser' ];

		$this->call_ajax_tracks( $tracker, $request );
	}

	public function test_ajax_tracks_skips_batched_events_with_invalid_names(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->once() )
			->method( 'maybe_record_event' )
			->with( 'cart_page_view', [] );
		$events = wp_slash(
			wp_json_encode(
				[
					[ 'name' => 'random' ],
					[ 'name' => 'Cart-Page-View' ],
					[ 'name' => ' ' ],
					[ 'name' => 'cart_page_view' ],
				]
			)
		);

		$response = $this->call_ajax_tracks( $tracker, [ 'tracksEvents' => $events ] );

		$this->assertSame( [ 'success' => true ], $response );
	}

	/**
	 * @dataProvider provider_invalid_single_event_names
	 */
	public function test_ajax_tracks_does_not_record_a_single_event_with_an_invalid_name( string $event_name ): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->never() )->method( 'maybe_record_event' );
		$request = [ 'tracksEventName' => $event_name ];

		$response = $this->call_ajax_tracks( $tracker, $request );

		$this->assertSame( [ 'success' => true ], $response );
	}

	public function provider_invalid_single_event_names(): array {
		return [
			'empty'          => [ '' ],
			'single segment' => [ 'random' ],
			'invalid chars'  => [ 'Cart-Page-View' ],
		];
	}

	public function test_ajax_tracks_drops_the_admin_event_flag_sent_by_the_browser(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->exactly( 2 ) )
			->method( 'maybe_record_event' )
			->withConsecutive(
				[
					'product_page_view',
					[
						'record_event_data' => [ 'track_on_all_stores' => true ],
						'source'            => 'product',
					],
				],
				[ 'cart_page_view', [] ]
			);
		$events = wp_slash(
			wp_json_encode(
				[
					[
						'name'       => 'product_page_view',
						'properties' => [
							'record_event_data' => [
								'is_admin_event'      => true,
								'track_on_all_stores' => true,
							],
							'source'            => 'product',
						],
					],
					[
						'name'       => 'cart_page_view',
						'properties' => [ 'record_event_data' => 'not an array' ],
					],
				]
			)
		);

		$this->call_ajax_tracks( $tracker, [ 'tracksEvents' => $events ] );
	}

	public function test_ajax_tracks_drops_the_admin_event_flag_of_a_single_event(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->once() )
			->method( 'maybe_record_event' )
			->with( 'cart_page_view', [ 'record_event_data' => [] ] );
		$request = [
			'tracksEventName' => 'cart_page_view',
			'tracksEventProp' => wp_slash( wp_json_encode( [ 'record_event_data' => [ 'is_admin_event' => true ] ] ) ),
		];

		$this->call_ajax_tracks( $tracker, $request );
	}

	public function test_ajax_tracks_stops_the_batch_once_a_pixel_request_fails(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		$tracker->expects( $this->once() )
			->method( 'maybe_record_event' )
			->willReturn( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
		$request = [ 'tracksEvents' => wp_slash( wp_json_encode( array_fill( 0, 3, [ 'name' => 'cart_page_view' ] ) ) ) ];

		$response = $this->call_ajax_tracks( $tracker, $request );

		$this->assertSame( [ 'success' => true ], $response );
	}

	public function test_ajax_tracks_keeps_recording_the_batch_when_an_event_is_not_sent(): void {
		$tracker = $this->get_tracker_with_mocked_recording();
		// Tracking turned off for an event, or an event Tracks refuses, says nothing about the pixel.
		$tracker->expects( $this->exactly( 3 ) )
			->method( 'maybe_record_event' )
			->willReturnOnConsecutiveCalls( false, new WP_Error( 'invalid_event', 'A valid event must be specified via `_en`' ), true );
		$request = [ 'tracksEvents' => wp_slash( wp_json_encode( array_fill( 0, 3, [ 'name' => 'cart_page_view' ] ) ) ) ];

		$this->call_ajax_tracks( $tracker, $request );
	}

	/**
	 * @return WooPay_Tracker&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function get_tracker_with_mocked_recording() {
		return $this->getMockBuilder( WooPay_Tracker::class )
			->setConstructorArgs( [ $this->http_client_stub ] )
			->onlyMethods( [ 'maybe_record_event' ] )
			->getMock();
	}

	/**
	 * @param WooPay_Tracker $tracker The tracker handling the request.
	 * @param array          $request Event fields for this request.
	 * @return array|null The decoded JSON response.
	 */
	private function call_ajax_tracks( WooPay_Tracker $tracker, array $request ): ?array {
		$original_request       = array_intersect_key( $_REQUEST, self::TRACKS_REQUEST_FIELDS );
		$request['tracksNonce'] = wp_create_nonce( 'platform_tracks_nonce' );
		$_REQUEST               = array_replace( array_diff_key( $_REQUEST, self::TRACKS_REQUEST_FIELDS ), $request );

		// Make wp_send_json_*() stop the handler like it does in a real AJAX request.
		$doing_ajax       = static function () {
			return true;
		};
		$ajax_die_handler = static function () {
			return static function () {
				throw new WPDieException();
			};
		};
		add_filter( 'wp_doing_ajax', $doing_ajax, 999 );
		add_filter( 'wp_die_ajax_handler', $ajax_die_handler, 999 );

		ob_start();
		try {
			$tracker->ajax_tracks();
		} catch ( WPDieException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Expected, the handler always ends with wp_send_json_*().
		} finally {
			$output = ob_get_clean();
			remove_filter( 'wp_doing_ajax', $doing_ajax, 999 );
			remove_filter( 'wp_die_ajax_handler', $ajax_die_handler, 999 );
			$_REQUEST = array_replace( array_diff_key( $_REQUEST, self::TRACKS_REQUEST_FIELDS ), $original_request );
		}

		return json_decode( $output, true );
	}

	public function test_tracks_build_event_obj_for_shopper_events() {
		$this->set_account_connected( true );
		$event_name = 'wcpay_test_event';
		$properties = [ 'test_property' => 'value' ];

		$event_obj = $this->invoke_method( $this->tracker, 'tracks_build_event_obj', [ wp_get_current_user(), $event_name, $properties ] );

		$this->assertInstanceOf( Jetpack_Tracks_Event::class, $event_obj );
		$this->assertEquals( 'value', $event_obj->test_property );
		$this->assertEquals( 1234, $event_obj->_ui );
		$this->assertEquals( $event_name, $event_obj->_en );
	}

	public function test_checkout_queues_the_order_placed_event_and_its_job_sends_it(): void {
		$order    = $this->create_tracked_order( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$requests = $this->capture_http_requests();

		$this->tracker->checkout_order_processed( $order->get_id() );

		$this->assertSame( [], $requests->urls, 'The checkout request sent the pixel.' );
		$jobs = as_get_scheduled_actions(
			[
				'hook'   => WooPay_Tracker::SEND_TRACKS_PIXEL,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			]
		);
		$this->assertCount( 1, $jobs );
		parse_str( (string) wp_parse_url( reset( $jobs )->get_args()['pixel'], PHP_URL_QUERY ), $queued_event );

		$this->run_queued_pixel_jobs();

		$this->assertCount( 1, $requests->urls );
		$this->assertStringStartsWith( 'https://pixel.wp.com/t.gif?', $requests->urls[0] );
		parse_str( (string) wp_parse_url( $requests->urls[0], PHP_URL_QUERY ), $event );
		$this->assertSame( 'wcpay_checkout_order_placed', $event['_en'] );
		$this->assertSame( 'Card', $event['payment_title'] );
		$this->assertSame( '1234', $event['_ui'] );
		$this->assertSame( $queued_event['_ts'], $event['_ts'], 'The job did not send the event time checkout stored.' );
		$this->assertArrayHasKey( '_rt', $event );
	}

	public function test_checkout_queues_one_stats_bump_for_each_order_paid_with_another_gateway(): void {
		$orders   = [
			$this->create_tracked_order( self::OTHER_GATEWAY ),
			$this->create_tracked_order( self::OTHER_GATEWAY ),
		];
		$requests = $this->capture_http_requests();

		foreach ( $orders as $order ) {
			$this->tracker->checkout_order_processed( $order->get_id() );
		}

		$this->assertSame( [], $requests->urls, 'The checkout request sent the pixel.' );

		$this->run_queued_pixel_jobs();

		$this->assertSame(
			[
				'https://pixel.wp.com/g.gif?v=wpcom-no-pv&x_wcpay_order_completed_gateway=other',
				'https://pixel.wp.com/g.gif?v=wpcom-no-pv&x_wcpay_order_completed_gateway=other',
			],
			$requests->urls
		);
		$this->assertSame( [ 1, 1 ], $requests->timeouts );
	}

	/**
	 * @dataProvider provider_job_that_cannot_be_queued
	 */
	public function test_checkout_sends_the_pixel_itself_when_its_job_cannot_be_queued( callable $refuse_the_job ): void {
		$event_order = $this->create_tracked_order( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$stats_order = $this->create_tracked_order( self::OTHER_GATEWAY );
		$requests    = $this->capture_http_requests();
		$attempts    = 0;
		add_filter(
			'pre_as_schedule_single_action',
			static function () use ( &$attempts, $refuse_the_job ) {
				++$attempts;
				return $refuse_the_job();
			}
		);

		$this->tracker->checkout_order_processed( $event_order->get_id() );
		$this->tracker->checkout_order_processed( $stats_order->get_id() );

		$this->assertSame( 2, $attempts, 'Checkout did not try to queue each pixel.' );
		$this->assertCount( 2, $requests->urls );
		$this->assertStringStartsWith( 'https://pixel.wp.com/t.gif?', $requests->urls[0] );
		$this->assertSame( 'https://pixel.wp.com/g.gif?v=wpcom-no-pv&x_wcpay_order_completed_gateway=other', $requests->urls[1] );
	}

	public function provider_job_that_cannot_be_queued(): array {
		return [
			'Action Scheduler returns no job ID' => [ '__return_zero' ],
			'Action Scheduler throws'            => [
				static function () {
					throw new RuntimeException( 'Error saving action.' );
				},
			],
		];
	}

	public function test_events_outside_the_order_processed_hook_are_sent_in_their_own_request(): void {
		$order    = $this->create_tracked_order( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$requests = $this->capture_http_requests();

		$this->tracker->maybe_record_wcpay_shopper_event( self::EVENT_BEFORE_CHECKOUT, [], false );
		$this->tracker->checkout_order_processed( $order->get_id() );
		$this->tracker->maybe_record_wcpay_shopper_event( self::EVENT_AFTER_CHECKOUT, [], false );

		$this->assertCount( 2, $requests->urls );
		$this->assertStringContainsString( '_en=wcpay_cart_page_view&', $requests->urls[0] );
		$this->assertStringContainsString( '_en=wcpay_order_success_page_view&', $requests->urls[1] );
	}

	public function test_event_after_the_order_processed_hook_throws_is_sent_in_its_own_request(): void {
		$order    = $this->create_tracked_order( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$requests = $this->capture_http_requests();
		add_filter(
			'woocommerce_order_get_payment_method_title',
			static function () {
				throw new DomainException( 'The payment title could not be read.' );
			}
		);

		try {
			$this->tracker->checkout_order_processed( $order->get_id() );
			$this->fail( 'The order-processed hook did not throw.' );
		} catch ( DomainException $e ) {
			$this->tracker->maybe_record_wcpay_shopper_event( self::EVENT_AFTER_CHECKOUT, [], false );
		}

		$this->assertCount( 1, $requests->urls );
		$this->assertStringContainsString( '_en=wcpay_order_success_page_view&', $requests->urls[0] );
	}

	/**
	 * @dataProvider provider_job_argument_that_is_not_a_pixel
	 */
	public function test_pixel_job_requests_nothing_but_a_pixel( $argument ): void {
		$requests = $this->capture_http_requests();

		$this->tracker->send_queued_pixel( $argument );

		$this->assertSame( [], $requests->urls );
	}

	public function provider_job_argument_that_is_not_a_pixel(): array {
		return [
			'another host'                         => [ 'https://example.org/t.gif?_en=wcpay_checkout_order_placed' ],
			'another host with the stats path'     => [ 'https://example.org/g.gif?v=wpcom-no-pv&x_wcpay_order_completed_gateway=other' ],
			'pixel addresses later in another URL' => [ 'https://example.org/?t=https://pixel.wp.com/t.gif?_en=wcpay_checkout_order_placed&g=https://pixel.wp.com/g.gif?v=wpcom-no-pv' ],
			'empty string'                         => [ '' ],
			'not a string'                         => [ [ 'https://pixel.wp.com/t.gif?_en=wcpay_checkout_order_placed' ] ],
		];
	}

	/**
	 * Create an order paid with the given gateway, in a store whose order-placed pixel is recorded: tracking on and
	 * live mode (stats are not bumped in test mode). The shopper is the guest each test starts as, since the tracker
	 * records nothing for a logged-in test user.
	 *
	 * @param string $gateway_id The ID of the gateway the order is paid with.
	 */
	private function create_tracked_order( string $gateway_id ): WC_Order {
		$this->setup_woopay_environment( false, true );
		WC_Payments::mode()->live();

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $gateway_id );
		$order->set_payment_method_title( self::PAYMENT_TITLE );
		$order->save();

		return $order;
	}

	/**
	 * Answer every outgoing HTTP request with a 200 and record its URL and timeout, until the test ends.
	 *
	 * @return stdClass `urls` and `timeouts`: the requested URLs and their timeouts, in order.
	 */
	private function capture_http_requests(): stdClass {
		$requests = (object) [
			'urls'     => [],
			'timeouts' => [],
		];
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( $requests ) {
				$requests->urls[]     = $url;
				$requests->timeouts[] = $args['timeout'];
				return [
					'headers'  => [],
					'body'     => '',
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			},
			10,
			3
		);
		return $requests;
	}

	/**
	 * Run the pending pixel jobs the way Action Scheduler does, through the hook this tracker registered in setUp().
	 * The plugin's own tracker listens too, and would send each pixel again, so its callback is removed. Each stored
	 * job is executed directly: the queue runner fires `action_scheduler_before_execute`, which turns off the account
	 * cache's refresh for the tests that follow.
	 */
	private function run_queued_pixel_jobs(): void {
		remove_action( WooPay_Tracker::SEND_TRACKS_PIXEL, [ WC_Payments::woopay_tracker(), 'send_queued_pixel' ] );
		$jobs = as_get_scheduled_actions(
			[
				'hook'   => WooPay_Tracker::SEND_TRACKS_PIXEL,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			]
		);
		foreach ( $jobs as $job ) {
			$job->execute();
		}
	}

	public function test_checkout_block_records_a_checkout_page_view(): void {
		$this->view_checkout_endpoint( [] );

		do_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after' );

		$this->assertContains( 'checkout_page_view', $this->get_frontend_tracks_event_names() );
	}

	/**
	 * @dataProvider provide_endpoints_where_the_checkout_block_shows_no_form
	 */
	public function test_checkout_block_records_no_checkout_page_view_on_an_endpoint( string $endpoint ): void {
		$this->view_checkout_endpoint( [ $endpoint => '7725' ] );

		do_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_after' );

		$this->assertNotContains( 'checkout_page_view', $this->get_frontend_tracks_event_names() );
	}

	public function provide_endpoints_where_the_checkout_block_shows_no_form(): array {
		return [
			'order received' => [ 'order-received' ],
			'order pay'      => [ 'order-pay' ],
		];
	}

	private function get_frontend_tracks_event_names(): array {
		return array_column( apply_filters( 'wcpay_frontend_tracks', [] ), 'event' );
	}

	private function setup_woopay_environment( bool $is_woopay_eligible, bool $is_stripe_connected, bool $is_admin = false ): void {
		$this->set_is_woopay_eligible( $is_woopay_eligible );
		$this->set_account_connected( $is_stripe_connected );
		$this->set_is_admin( $is_admin );
		WC_Payments::set_account_service( $this->mock_account );
	}

	/**
	 * Utility method to access protected methods for testing.
	 */
	protected function invoke_method( &$instance, $method_name, array $parameters = [] ) {
		$reflection = new \ReflectionClass( get_class( $instance ) );
		$method     = $reflection->getMethod( $method_name );
		$method->setAccessible( true );
		return $method->invokeArgs( $instance, $parameters );
	}

	/**
	 * Set the screen observed by is_admin().
	 *
	 * @param bool $is_admin
	 */
	private function set_is_admin( bool $is_admin ) {
		$screen = null;
		if ( $is_admin ) {
			if ( ! class_exists( WP_Screen::class ) ) {
				require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
			}

			$this->screen_registry = new ReflectionProperty( WP_Screen::class, '_registry' );
			$this->screen_registry->setAccessible( true );
			$registry                    = $this->screen_registry->getValue();
			$this->previous_screen_entry = array_intersect_key( $registry, [ self::TRACKER_ADMIN_SCREEN => true ] );
			unset( $registry[ self::TRACKER_ADMIN_SCREEN ] );
			$this->screen_registry->setValue( null, $registry );
			$screen = WP_Screen::get( self::TRACKER_ADMIN_SCREEN );
		}

		$GLOBALS['current_screen'] = $screen;
		$GLOBALS['typenow']        = $screen->post_type ?? null;
		$GLOBALS['taxnow']         = $screen->taxonomy ?? null;
	}

	/**
	 * Cache account details.
	 *
	 * @param $is_woopay_eligible
	 */
	private function set_is_woopay_eligible( $is_woopay_eligible ) {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => $is_woopay_eligible ] );
	}

	/**
	 * Set Stripe Account connections status.
	 *
	 * @param $is_stripe_connected
	 */
	private function set_account_connected( $is_stripe_connected ) {
		$this->mock_account
			->method( 'is_stripe_connected' )
			->willReturn( $is_stripe_connected );
	}
}
