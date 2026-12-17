<?php
/**
 * Class WC_Payments_Action_Scheduler_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Compatibility_Service;
use WCPay\Constants\Order_Mode;
use WCPay\Exceptions\API_Exception;

/**
 * WC_Payments_Action_Scheduler_Service unit tests.
 */
class WC_Payments_Action_Scheduler_Service_Test extends WCPAY_UnitTestCase {
	/**
	 * System under test.
	 *
	 * @var WC_Payments_Action_Scheduler_Service
	 */
	private $action_scheduler_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client&MockObject
	 */
	private $mock_api_client;

	/**
	 * Order service with a stubbed outgoing request.
	 *
	 * @var WC_Payments_Order_Service
	 */
	private $order_service;

	/**
	 * Mock Compatibility_Service.
	 *
	 * @var Compatibility_Service&MockObject
	 */
	private $mock_compatibility_service;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client            = $this->createMock( WC_Payments_API_Client::class );
		$this->order_service              = new WC_Payments_Order_Service( $this->mock_api_client );
		$this->mock_compatibility_service = $this->createMock( Compatibility_Service::class );

		$this->action_scheduler_service = new WC_Payments_Action_Scheduler_Service( $this->mock_api_client, $this->order_service, $this->mock_compatibility_service );
	}

	public function test_update_compatibility_data_hook_registered() {
		$this->action_scheduler_service->init_hooks();

		$this->assertEquals( 10, has_action( Compatibility_Service::UPDATE_COMPATIBILITY_DATA, [ $this->mock_compatibility_service, 'update_compatibility_data_hook' ] ) );
	}

	/**
	 * The Fee details note job and its one-hour backup run on separate hooks, and both write the note.
	 */
	public function test_init_hooks_registers_both_fee_details_note_jobs() {
		$this->action_scheduler_service->init_hooks();
		$callback = [ $this->order_service, 'add_fee_breakdown_to_order_notes' ];

		try {
			$this->assertSame( 10, has_action( 'wcpay_add_fee_breakdown_to_order_notes', $callback ) );
			$this->assertSame( 10, has_action( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $callback ) );
		} finally {
			remove_action( WC_Payments_Order_Service::ADD_FEE_BREAKDOWN_TO_ORDER_NOTES, $callback, 10 );
			remove_action( WC_Payments_Order_Service::ADD_FEE_BREAKDOWN_TO_ORDER_NOTES_FALLBACK, $callback, 10 );
		}
	}

	public function test_init_hooks_registers_dedupe_reset_on_action_scheduler_begin_execute() {
		$this->action_scheduler_service->init_hooks();

		try {
			$this->assertEquals(
				10,
				has_action( 'action_scheduler_begin_execute', [ $this->action_scheduler_service, 'reset_scheduled_in_request' ] ),
				'init_hooks() must register reset_scheduled_in_request() on action_scheduler_begin_execute so the AS queue runner gets a fresh dedupe scope per action.'
			);
		} finally {
			remove_action( 'action_scheduler_begin_execute', [ $this->action_scheduler_service, 'reset_scheduled_in_request' ] );
		}
	}

	public function test_begin_execute_lets_a_subsequent_same_key_call_schedule_again() {
		$this->skip_if_deferred_schedule_path_unavailable();

		global $wp_filter;

		$hook  = 'wcpay_test_reset_dedupe_' . uniqid();
		$args  = [ 55 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;

		$worker_hook   = 'action_scheduler_begin_execute';
		$incoming_hook = $wp_filter[ $worker_hook ] ?? null;
		$worker        = new WP_Hook();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolating the worker listener for this test.
		$wp_filter[ $worker_hook ] = $worker;

		try {
			$this->action_scheduler_service->add_action_scheduler_hooks();
			$this->with_initialized_action_scheduler(
				function () use ( $hook, $args, $group, $worker ) {
					$this->action_scheduler_service->schedule_job( 200, $hook, $args, $group );

					// Dispatch the isolated worker hook without touching global action counts.

					/** This action is documented in ActionScheduler_Abstract_QueueRunner::process_action(). */
					$worker->do_action( [ 1, 'WP Cron' ] );

					$this->action_scheduler_service->schedule_job( 100, $hook, $args, $group );

					$this->assertSame(
						100,
						as_next_scheduled_action( $hook, $args, $group ),
						'After reset, a subsequent same-key schedule_job() with an earlier timestamp must reach the AS store and move the pending action earlier.'
					);
				}
			);
		} finally {
			if ( null === $incoming_hook ) {
				unset( $wp_filter[ $worker_hook ] );
			} else {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the incoming listeners.
				$wp_filter[ $worker_hook ] = $incoming_hook;
			}
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_track_new_order_action() {
		$order = $this->create_trackable_order();

		$this->mock_api_client->expects( $this->once() )
			->method( 'track_order' )
			->with( $this->get_expected_tracked_order_data( $order ), false )
			->willReturn( [ 'result' => 'success' ] );

		$this->assertTrue( $this->action_scheduler_service->track_new_order_action( $order->get_id() ) );
		$this->assertSame( 'yes', wc_get_order( $order->get_id() )->get_meta( '_new_order_tracking_complete' ) );
	}

	public function test_track_new_order_action_with_no_payment_method() {
		$order = new WC_Order();
		$order->save();

		$this->mock_api_client->expects( $this->never() )->method( 'track_order' );

		$this->assertFalse( $this->action_scheduler_service->track_new_order_action( $order ) );
	}

	public function test_track_new_order_action_with_invalid_order_id() {
		$this->assertFalse( $this->action_scheduler_service->track_new_order_action( -4 ) );
	}

	public function test_track_new_order_action_with_invalid_input() {
		$order = new WC_Order();
		$order->save();

		$this->assertFalse( $this->action_scheduler_service->track_new_order_action( $order->get_data() ) );
	}

	public function test_track_update_order_action() {
		$order = $this->create_trackable_order();

		$this->mock_api_client->expects( $this->once() )
			->method( 'track_order' )
			->with( $this->get_expected_tracked_order_data( $order ), true )
			->willReturn( [ 'result' => 'success' ] );

		$this->assertTrue( $this->action_scheduler_service->track_update_order_action( $order->get_id() ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_new_order_tracking_complete' ) );
	}

	public function test_track_update_order_action_will_not_track_order_if_env_is_changed() {
		$order = new WC_Order();
		$order->add_meta_data( '_payment_method_id', 'pm_13153513253', true );
		$order->add_meta_data( '_stripe_customer_id', 'cu_123', true );
		$order->add_meta_data( '_wcpay_mode', 'foo', true );
		$order->save();

		$this->mock_api_client->expects( $this->never() )
			->method( 'track_order' );

		$this->assertFalse( $this->action_scheduler_service->track_update_order_action( $order->get_id() ) );
	}

	public function test_track_update_order_action_with_no_payment_method() {
		$order = new WC_Order();
		$order->save();

		$this->mock_api_client->expects( $this->never() )->method( 'track_order' );

		$this->assertFalse( $this->action_scheduler_service->track_update_order_action( $order ) );
	}

	public function test_track_update_order_action_with_invalid_order_id() {
		$this->assertFalse( $this->action_scheduler_service->track_update_order_action( -4 ) );
	}

	public function test_track_update_order_action_with_invalid_input() {
		$order = new WC_Order();
		$order->save();

		$this->assertFalse( $this->action_scheduler_service->track_update_order_action( $order->get_data() ) );
	}

	public function test_schedule_job_dedupes_deferred_callbacks_for_same_key() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_dedupe_' . uniqid();
		$args  = [ 42 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;

		$this->with_uninitialized_action_scheduler(
			function () use ( $hook, $args, $group ) {
				$this->action_scheduler_service->schedule_job( 100, $hook, $args, $group );
				$this->action_scheduler_service->schedule_job( 200, $hook, $args, $group );
				$this->action_scheduler_service->schedule_job( 300, $hook, $args, $group );

				$this->assertSame(
					1,
					$this->count_action_scheduler_init_callbacks(),
					'Duplicate pre-init schedule_job() calls should register exactly one action_scheduler_init callback.'
				);
			}
		);
	}

	public function test_schedule_job_uses_latest_timestamp_when_action_scheduler_initializes() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook      = 'wcpay_test_latest_ts_' . uniqid();
		$args      = [ 7 ];
		$group     = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$latest_ts = time() + HOUR_IN_SECONDS;

		try {
			$this->with_uninitialized_action_scheduler(
				function () use ( $hook, $args, $group, $latest_ts ) {
					$this->action_scheduler_service->schedule_job( time() + 10, $hook, $args, $group );
					$this->action_scheduler_service->schedule_job( time() + 20, $hook, $args, $group );
					$this->action_scheduler_service->schedule_job( $latest_ts, $hook, $args, $group );

					do_action( 'action_scheduler_init' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Dispatch the existing Action Scheduler init hook in isolation.
				}
			);

			$this->assertSame(
				$latest_ts,
				as_next_scheduled_action( $hook, $args, $group ),
				'The scheduled action should use the latest timestamp from the sequence of deferred calls.'
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_schedule_job_preserves_distinct_deferred_jobs() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_deferred_' . uniqid();
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$jobs  = [
			[ $hook, [ 1 ], $group, 100 ],
			[ $hook . '_other', [ 1 ], $group, 101 ],
			[ $hook, [ 2 ], $group, 102 ],
			[ $hook, [ 1 ], 'another_group', 103 ],
		];

		try {
			$this->with_uninitialized_action_scheduler(
				function () use ( $jobs ) {
					foreach ( $jobs as [ $job_hook, $job_args, $job_group, $timestamp ] ) {
						$this->action_scheduler_service->schedule_job( $timestamp, $job_hook, $job_args, $job_group );
					}

					do_action( 'action_scheduler_init' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Dispatch the existing Action Scheduler init hook in isolation.
				}
			);

			foreach ( $jobs as [ $job_hook, $job_args, $job_group, $timestamp ] ) {
				$this->assertSame( $timestamp, as_next_scheduled_action( $job_hook, $job_args, $job_group ) );
			}
		} finally {
			foreach ( $jobs as [ $job_hook, $job_args, $job_group ] ) {
				as_unschedule_all_actions( $job_hook, $job_args, $job_group );
			}
		}
	}

	public function test_schedule_job_schedules_directly_when_action_scheduler_already_initialized() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_direct_' . uniqid();
		$args  = [];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$ts    = time() + HOUR_IN_SECONDS;

		try {
			$this->with_initialized_action_scheduler(
				function () use ( $ts, $hook, $args, $group ) {
					$this->action_scheduler_service->schedule_job( $ts, $hook, $args, $group );

					$this->assertSame(
						0,
						$this->count_action_scheduler_init_callbacks(),
						'When action_scheduler_init has already fired, schedule_job() should not register any deferred callback.'
					);
					$this->assertSame(
						$ts,
						as_next_scheduled_action( $hook, $args, $group ),
						'Post-init schedule_job() should schedule the action directly.'
					);

					$this->action_scheduler_service->schedule_job( $ts + HOUR_IN_SECONDS, $hook, $args, $group );

					$this->assertSame(
						$ts,
						as_next_scheduled_action( $hook, $args, $group ),
						'Repeat schedule_job() calls in the same request should be no-ops.'
					);

					$canceled = as_get_scheduled_actions(
						[
							'hook'   => $hook,
							'group'  => $group,
							'status' => ActionScheduler_Store::STATUS_CANCELED,
						]
					);
					$this->assertCount(
						0,
						$canceled,
						'A no-op schedule_job() call should not produce a canceled row.'
					);
				}
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_schedule_job_dedupes_repeat_calls_after_init_within_request() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_dedupe_post_init_' . uniqid();
		$args  = [ 42 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;

		try {
			$this->with_initialized_action_scheduler(
				function () use ( $hook, $args, $group ) {
					$this->action_scheduler_service->schedule_job( 100, $hook, $args, $group );
					$this->action_scheduler_service->schedule_job( 200, $hook, $args, $group );
					$this->action_scheduler_service->schedule_job( 300, $hook, $args, $group );

					$this->assertSame(
						100,
						as_next_scheduled_action( $hook, $args, $group ),
						'Repeat schedule_job() calls in the same request should keep the first-scheduled timestamp.'
					);

					$canceled = as_get_scheduled_actions(
						[
							'hook'   => $hook,
							'group'  => $group,
							'status' => ActionScheduler_Store::STATUS_CANCELED,
						]
					);
					$this->assertCount(
						0,
						$canceled,
						'Repeat schedule_job() calls in the same request should not produce canceled rows in the AS table.'
					);
				}
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_schedule_job_dedupes_across_pre_and_post_init_in_same_request() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_pre_post_' . uniqid();
		$args  = [ 7 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$ts    = time() + HOUR_IN_SECONDS;

		try {
			// Step A: schedule while ActionScheduler is "not initialized," then trigger the deferred callback.
			$this->with_uninitialized_action_scheduler(
				function () use ( $ts, $hook, $args, $group ) {
					$this->action_scheduler_service->schedule_job( $ts, $hook, $args, $group );
					do_action( 'action_scheduler_init' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Dispatch the existing Action Scheduler init hook in isolation.
				}
			);

			$this->assertSame(
				$ts,
				as_next_scheduled_action( $hook, $args, $group ),
				'Deferred callback should have scheduled the action at the recorded timestamp.'
			);

			// Step B: now pretend action_scheduler_init has already fired and call schedule_job again.
			$this->with_initialized_action_scheduler(
				function () use ( $ts, $hook, $args, $group ) {
					$this->action_scheduler_service->schedule_job( $ts + HOUR_IN_SECONDS, $hook, $args, $group );

					$this->assertSame(
						$ts,
						as_next_scheduled_action( $hook, $args, $group ),
						'Post-init schedule_job() for a key already scheduled via the deferred branch should be a no-op.'
					);

					$canceled = as_get_scheduled_actions(
						[
							'hook'   => $hook,
							'group'  => $group,
							'status' => ActionScheduler_Store::STATUS_CANCELED,
						]
					);
					$this->assertCount( 0, $canceled );
				}
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_schedule_job_keeps_pending_action_from_a_previous_request_when_it_runs_no_later() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_keep_pending_' . uniqid();
		$args  = [ 11 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$ts    = time() + HOUR_IN_SECONDS;

		try {
			$this->with_initialized_action_scheduler(
				function () use ( $ts, $hook, $args, $group ) {
					$this->action_scheduler_service->schedule_job( $ts, $hook, $args, $group );

					// A later request, e.g. a webhook or the 3DS return saving the order again.
					$this->action_scheduler_service->reset_scheduled_in_request();
					$this->action_scheduler_service->schedule_job( $ts + HOUR_IN_SECONDS, $hook, $args, $group );

					$this->assertSame(
						$ts,
						as_next_scheduled_action( $hook, $args, $group ),
						'A pending action that runs no later than requested should be kept.'
					);
					$this->assertCount( 0, $this->get_actions_with_status( $hook, $group, ActionScheduler_Store::STATUS_CANCELED ) );
					$this->assertCount( 1, $this->get_actions_with_status( $hook, $group, ActionScheduler_Store::STATUS_PENDING ) );
				}
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_schedule_job_moves_pending_action_from_a_previous_request_earlier() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_move_earlier_' . uniqid();
		$args  = [ 12 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$ts    = time() + HOUR_IN_SECONDS;

		try {
			$this->with_initialized_action_scheduler(
				function () use ( $ts, $hook, $args, $group ) {
					$this->action_scheduler_service->schedule_job( $ts + HOUR_IN_SECONDS, $hook, $args, $group );

					$this->action_scheduler_service->reset_scheduled_in_request();
					$this->action_scheduler_service->schedule_job( $ts, $hook, $args, $group );

					$this->assertSame(
						$ts,
						as_next_scheduled_action( $hook, $args, $group ),
						'A pending action that runs later than requested should be replaced by the earlier one.'
					);
					$this->assertCount( 1, $this->get_actions_with_status( $hook, $group, ActionScheduler_Store::STATUS_CANCELED ) );
					$this->assertCount( 1, $this->get_actions_with_status( $hook, $group, ActionScheduler_Store::STATUS_PENDING ) );
				}
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_schedule_job_schedules_new_action_while_an_equivalent_one_is_running() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_running_' . uniqid();
		$args  = [ 13 ];
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		$ts    = time() + HOUR_IN_SECONDS;

		try {
			$this->with_initialized_action_scheduler(
				function () use ( $ts, $hook, $args, $group ) {
					$running_id = as_schedule_single_action( $ts, $hook, $args, $group );
					ActionScheduler::store()->log_execution( $running_id );

					// The running action may already have read the order, so this change needs its own run.
					$this->action_scheduler_service->schedule_job( $ts + HOUR_IN_SECONDS, $hook, $args, $group );

					$this->assertCount( 1, $this->get_actions_with_status( $hook, $group, ActionScheduler_Store::STATUS_RUNNING ) );
					$this->assertCount(
						1,
						$this->get_actions_with_status( $hook, $group, ActionScheduler_Store::STATUS_PENDING ),
						'A running action must not stop a new pending one from being scheduled.'
					);
				}
			);
		} finally {
			as_unschedule_all_actions( $hook, $args, $group );
		}
	}

	public function test_has_scheduled_action_finds_pending_and_running_actions_with_the_args() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_has_scheduled_' . uniqid();
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;

		try {
			$this->with_initialized_action_scheduler(
				function () use ( $hook, $group ) {
					as_schedule_single_action( time() - HOUR_IN_SECONDS, $hook, [ 'pending' ], $group );
					$running_id = as_schedule_single_action( time(), $hook, [ 'running' ], $group );
					ActionScheduler::store()->log_execution( $running_id );
					$completed_id = as_schedule_single_action( time(), $hook, [ 'completed' ], $group );
					ActionScheduler::store()->mark_complete( $completed_id );
					as_schedule_single_action( time(), $hook, [ 'other group' ], 'another_group' );

					$this->assertTrue( $this->action_scheduler_service->has_scheduled_action( $hook, [ 'pending' ] ) );
					$this->assertTrue( $this->action_scheduler_service->has_scheduled_action( $hook, [ 'running' ] ) );
					$this->assertFalse( $this->action_scheduler_service->has_scheduled_action( $hook, [ 'completed' ] ) );
					$this->assertFalse( $this->action_scheduler_service->has_scheduled_action( $hook, [ 'other group' ] ) );
					$this->assertFalse( $this->action_scheduler_service->has_scheduled_action( $hook, [ 'missing' ] ) );
				}
			);
		} finally {
			as_unschedule_all_actions( $hook );
		}
	}

	public function test_has_scheduled_action_is_false_before_action_scheduler_initializes() {
		$this->skip_if_deferred_schedule_path_unavailable();

		$hook  = 'wcpay_test_has_scheduled_' . uniqid();
		$group = WC_Payments_Action_Scheduler_Service::GROUP_ID;
		as_schedule_single_action( time(), $hook, [ 1 ], $group );

		try {
			$this->with_uninitialized_action_scheduler(
				function () use ( $hook ) {
					$this->assertFalse( $this->action_scheduler_service->has_scheduled_action( $hook, [ 1 ] ) );
				}
			);
		} finally {
			as_unschedule_all_actions( $hook );
		}
	}

	/**
	 * Get the IDs of actions for a hook and group with the given status.
	 *
	 * @param string $hook   Hook name.
	 * @param string $group  Group name.
	 * @param string $status Action status.
	 *
	 * @return array
	 */
	private function get_actions_with_status( string $hook, string $group, string $status ): array {
		return as_get_scheduled_actions(
			[
				'hook'     => $hook,
				'group'    => $group,
				'status'   => $status,
				'per_page' => -1,
			],
			'ids'
		);
	}

	/**
	 * Create an order with real line items and shipping for both tracking events.
	 *
	 * @return WC_Order
	 */
	private function create_trackable_order(): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->add_meta_data( '_payment_method_id', 'pm_131535132531', true );
		$order->add_meta_data( '_stripe_customer_id', 'cu_123', true );
		$order->add_meta_data( '_wcpay_mode', WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION, true );
		$order->save_meta_data();
		return $order;
	}

	/**
	 * Build the expected payload from the persisted fixture and independent payment fields.
	 *
	 * @param WC_Order $order Tracked order.
	 * @return array
	 */
	private function get_expected_tracked_order_data( WC_Order $order ): array {
		return array_merge(
			wc_get_order( $order->get_id() )->get_data(),
			[
				'_payment_method_id'  => 'pm_131535132531',
				'_stripe_customer_id' => 'cu_123',
				'_wcpay_mode'         => WC_Payments::mode()->is_test() ? 'test' : 'prod',
			]
		);
	}

	/**
	 * Skip the current test when the WC/ActionScheduler version in use does not expose the
	 * `action_scheduler_init` hook. The deferred-scheduling branch being exercised was introduced
	 * in ActionScheduler 3.5.5 (WC 7.9.0); the CI matrix pins a lower WC_MIN_SUPPORTED_VERSION.
	 */
	private function skip_if_deferred_schedule_path_unavailable() {
		if ( version_compare( WC()->version, '7.9.0', '<' ) ) {
			$this->markTestSkipped( 'schedule_job() deferred-callback path requires WC 7.9.0+ (ActionScheduler 3.5.5+).' );
		}
	}

	/**
	 * Run the given callback while pretending ActionScheduler has not been initialized yet.
	 *
	 * Clears `$wp_actions['action_scheduler_init']` so `did_action()` returns 0, and replaces
	 * `$wp_filter['action_scheduler_init']` with an empty hook so the callbacks registered by
	 * the code under test can be counted and inspected in isolation. State is restored after
	 * the callback returns, even if it throws.
	 */
	private function with_uninitialized_action_scheduler( callable $callback ) {
		global $wp_actions, $wp_filter;

		$had_original_action = array_key_exists( 'action_scheduler_init', $wp_actions );
		$original_action     = $wp_actions['action_scheduler_init'] ?? null;
		$original_filter     = $wp_filter['action_scheduler_init'] ?? null;

		unset( $wp_actions['action_scheduler_init'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolating the hook for the duration of this test.
		$wp_filter['action_scheduler_init'] = new WP_Hook();

		try {
			$callback();
		} finally {
			if ( $had_original_action ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the $wp_actions snapshot taken above.
				$wp_actions['action_scheduler_init'] = $original_action;
			} else {
				unset( $wp_actions['action_scheduler_init'] );
			}
			if ( null !== $original_filter ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the $wp_filter snapshot taken above.
				$wp_filter['action_scheduler_init'] = $original_filter;
			} else {
				unset( $wp_filter['action_scheduler_init'] );
			}
		}
	}

	/**
	 * Run the given callback while pretending ActionScheduler has already been initialized.
	 *
	 * Sets `$wp_actions['action_scheduler_init'] = 1` so `did_action()` returns 1, and replaces
	 * `$wp_filter['action_scheduler_init']` with an empty hook so any callbacks registered by
	 * the code under test can be counted and inspected in isolation. State is restored after
	 * the callback returns, even if it throws.
	 */
	private function with_initialized_action_scheduler( callable $callback ) {
		global $wp_actions, $wp_filter;

		$original_action = $wp_actions['action_scheduler_init'] ?? null;
		$original_filter = $wp_filter['action_scheduler_init'] ?? null;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulating a fired hook for the duration of this test.
		$wp_actions['action_scheduler_init'] = 1;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolating the hook for the duration of this test.
		$wp_filter['action_scheduler_init'] = new WP_Hook();

		try {
			$callback();
		} finally {
			if ( null !== $original_action ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the $wp_actions snapshot taken above.
				$wp_actions['action_scheduler_init'] = $original_action;
			} else {
				unset( $wp_actions['action_scheduler_init'] );
			}
			if ( null !== $original_filter ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the $wp_filter snapshot taken above.
				$wp_filter['action_scheduler_init'] = $original_filter;
			} else {
				unset( $wp_filter['action_scheduler_init'] );
			}
		}
	}

	/**
	 * Count the callbacks currently attached to `action_scheduler_init` across all priorities.
	 */
	private function count_action_scheduler_init_callbacks(): int {
		global $wp_filter;

		if ( ! isset( $wp_filter['action_scheduler_init'] ) ) {
			return 0;
		}

		return array_sum( array_map( 'count', $wp_filter['action_scheduler_init']->callbacks ) );
	}
}
