<?php
/**
 * Class WC_Payments_Webhook_Reliability_Service
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Exceptions\API_Exception;


/**
 * WC_Payments_Webhook_Reliability_Service unit tests.
 */
class WC_Payments_Webhook_Reliability_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Webhook_Reliability_Service
	 */
	private $webhook_reliability_service;

	/**
	 * @var MockObject|WC_Payments_API_Client
	 */
	private $mock_api_client;

	/**
	 * @var MockObject|WC_Payments_Action_Scheduler_Service
	 */
	private $mock_action_scheduler_service;

	/**
	 * @var MockObject|WC_Payments_Webhook_Processing_Service
	 */
	private $mock_webhook_processing_service;

	/**
	 * @var array Sample event data for mocking.
	 */
	private $sample_event = [
		'id'       => 'evt_111',
		'object'   => 'event',
		'account'  => 'acct_12345',
		'livemode' => false,
		'type'     => 'wcpay.notification',
		'data'     => [
			'title'   => 'Test report',
			'content' => 'Your test report is ready.',
		],
	];

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->setMethods( [ 'get_failed_webhook_events' ] )
			->getMock();

		$this->mock_action_scheduler_service = $this->getMockBuilder( WC_Payments_Action_Scheduler_Service::class )
			->disableOriginalConstructor()
			->setMethods( [ 'schedule_job' ] )
			->getMock();

		$this->mock_webhook_processing_service = $this->createMock( WC_Payments_Webhook_Processing_Service::class );

		$this->webhook_reliability_service = new WC_Payments_Webhook_Reliability_Service(
			$this->mock_api_client,
			$this->mock_action_scheduler_service,
			$this->mock_webhook_processing_service
		);
		$this->webhook_reliability_service->init_hooks();
	}
	/**
	 * Test that necessary filters are added when the WC_Payments_Webhook_Reliability_Service instance is created.
	 *
	 * @return void
	 */
	public function test_filters_registered_properly() {
		$this->assertNotFalse( has_filter( 'woocommerce_payments_account_refreshed', [ $this->webhook_reliability_service, 'maybe_schedule_fetch_events' ] ) );
		$this->assertNotFalse(
			has_filter(
				WC_Payments_Webhook_Reliability_Service::WEBHOOK_FETCH_EVENTS_ACTION,
				[
					$this->webhook_reliability_service,
					'fetch_events_and_schedule_processing_jobs',
				]
			)
		);
		$this->assertNotFalse( has_filter( WC_Payments_Webhook_Reliability_Service::WEBHOOK_PROCESS_EVENT_ACTION, [ $this->webhook_reliability_service, 'process_event' ] ) );
	}

	/**
	 * Test properly scheduling fetch_events job.
	 *
	 * @param  mixed|array $account_data  Account data retrieved from WooCommerce Payments server.
	 * @param  bool        $will_schedule Whether schedule fetch_events.
	 *
	 * @dataProvider provider_maybe_schedule_events
	 * @return void
	 */
	public function test_maybe_schedule_events( $account_data, $will_schedule ) {
		$this->assert_fetch_job_during(
			function () use ( $account_data ) {
				$this->webhook_reliability_service->maybe_schedule_fetch_events( $account_data );
			},
			$will_schedule
		);
	}

	public function provider_maybe_schedule_events(): array {
		return [
			'Account data has nothing'               => [ null, false ],
			'Account data is empty'                  => [ [], false ],
			'Account data has schedule flag - false' => [
				[ WC_Payments_Webhook_Reliability_Service::CONTINUOUS_FETCH_FLAG_ACCOUNT_DATA => false ],
				false,
			],
			'Account data has schedule flag - true'  => [
				[ WC_Payments_Webhook_Reliability_Service::CONTINUOUS_FETCH_FLAG_ACCOUNT_DATA => true ],
				true,
			],
		];
	}

	public function test_init_hooks_handles_an_account_refresh_from_earlier_in_the_request() {
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'get_cached_account_data' )->willReturn( [ 'has_more_failed_events' => true ] );
		WC_Payments::set_account_service( $mock_account );
		// The service from the test setup hears this one, and it asks for nothing.
		do_action( 'woocommerce_payments_account_refreshed', [] );

		$this->assert_fetch_job_during( [ $this->webhook_reliability_service, 'init_hooks' ], true );
	}

	public function test_fetch_events_gets_api_error() {
		// Prepare.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_failed_webhook_events' )
			->willThrowException( $this->createMock( API_Exception::class ) );

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		// Act.
		$this->webhook_reliability_service->fetch_events_and_schedule_processing_jobs();
	}

	/**
	 * Test ensuring to schedule another fetch_events
	 *
	 * @param  array $payload       Payload from the API response.
	 * @param  bool  $will_schedule Whether continue scheduling the next fetch_events.
	 *
	 * @dataProvider provider_fetch_events_schedule_next_fetch_events
	 * @return void
	 */
	public function test_fetch_events_schedule_next_fetch_events( $payload, $will_schedule ) {
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_failed_webhook_events' )
			->willReturn( $payload );

		$this->assert_fetch_job_during(
			function () {
				$this->webhook_reliability_service->fetch_events_and_schedule_processing_jobs();
			},
			$will_schedule
		);
	}

	/**
	 * Verify the fetch job is scheduled for the time of the service call when requested.
	 *
	 * @param callable $fetch         Service call that may schedule a fetch.
	 * @param bool     $will_schedule Whether the call should schedule a fetch.
	 */
	private function assert_fetch_job_during( callable $fetch, bool $will_schedule ): void {
		$scheduled_at = null;
		// Existing scheduled jobs use this hook name and group.
		$this->mock_action_scheduler_service
			->expects( $this->exactly( $will_schedule ? 1 : 0 ) )
			->method( 'schedule_job' )
			->with( $this->anything(), 'wcpay_webhook_fetch_events', [], 'woocommerce_payments' )
			->willReturnCallback(
				static function ( int $timestamp ) use ( &$scheduled_at ) {
					$scheduled_at = $timestamp;
				}
			);

		$before = time();
		$fetch();
		$after = time();

		if ( $will_schedule ) {
			$this->assertNotNull( $scheduled_at );
			$this->assertGreaterThanOrEqual( $before, $scheduled_at );
			$this->assertLessThanOrEqual( $after, $scheduled_at );
		}
	}

	public function provider_fetch_events_schedule_next_fetch_events(): array {
		return [
			'has_more flag does not exist' => [ [ '' ], false ],
			'has_more flag is false'       => [ [ 'has_more' => false ], false ],
			'has_more flag is true'        => [ [ 'has_more' => true ], true ],
		];
	}

	/**
	 * Schedule one job per valid event and preserve its complete payload for the retry.
	 *
	 * @param array   $payload         Payload from the API response.
	 * @param array[] $expected_events Event payloads keyed by scheduled event ID.
	 *
	 * @dataProvider provider_fetch_events_save_data_and_schedule_jobs
	 */
	public function test_fetch_events_save_data_and_schedule_process_jobs( array $payload, array $expected_events ) {
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_failed_webhook_events' )
			->willReturn( $payload );

		$scheduled_args = [];
		$this->mock_action_scheduler_service
			->expects( $this->exactly( count( $expected_events ) ) )
			->method( 'schedule_job' )
			->with( $this->greaterThanOrEqual( time() ), 'wcpay_webhook_process_event', $this->anything(), 'woocommerce_payments' )
			->willReturnCallback(
				static function ( int $timestamp, string $hook, array $args ) use ( &$scheduled_args ) {
					$scheduled_args[] = $args;
				}
			);

		$this->webhook_reliability_service->fetch_events_and_schedule_processing_jobs();

		$expected_args = [];
		foreach ( $expected_events as $event_id => $event ) {
			$expected_args[] = [ 'event_id' => $event_id ];
			$stored_event    = $this->webhook_reliability_service->get_event_data( $event_id );
			$this->assertJsonStringEqualsJsonString( wp_json_encode( $event ), wp_json_encode( $stored_event ) );
		}

		sort( $scheduled_args );
		sort( $expected_args );
		$this->assertSame( $expected_args, $scheduled_args );
	}

	public function provider_fetch_events_save_data_and_schedule_jobs(): array {
		$event_1 = $this->sample_event;

		$event_2 = [
			'id'       => 'evt_222',
			'object'   => 'event',
			'account'  => 'acct_12345',
			'livemode' => true,
			'type'     => 'wcpay.notification',
			'data'     => [
				'title'   => 'Store update',
				'content' => 'Your live report is ready.',
			],
		];

		$event_without_id = $event_2;
		unset( $event_without_id['id'] );
		$events_by_id = [
			'evt_111' => $event_1,
			'evt_222' => $event_2,
		];

		return [
			'Payload has no data'          => [
				[ 'no_data_property' => [] ],
				[],
			],
			'Payload has empty data'       => [
				[ 'data' => [] ],
				[],
			],
			'Payload has two valid events' => [
				[ 'data' => [ $event_1, $event_2 ] ],
				$events_by_id,
			],
			'Payload has two valid events and one event without ID' => [
				[ 'data' => [ $event_without_id, $event_1, $event_2 ] ],
				$events_by_id,
			],
		];
	}

	/**
	 * Deliver and consume the requested event, or preserve the unrelated event.
	 *
	 * @param array  $event_data   Event data exists in the Db.
	 * @param string $event_id     Event ID will be processed.
	 * @param bool   $will_process Whether to dispatch to Webhook Processing Service.
	 *
	 * @dataProvider provider_process_event
	 * @return void
	 */
	public function test_process_event( $event_data, $event_id, $will_process ) {
		// Prepare.
		$this->webhook_reliability_service->set_event_data( $event_data );

		$forwarded = null;
		$this->mock_webhook_processing_service
			->expects( $this->exactly( $will_process ? 1 : 0 ) )
			->method( 'process' )
			->willReturnCallback(
				static function ( array $event ) use ( &$forwarded ): void {
					$forwarded = $event;
				}
			);

		// Act.
		$this->webhook_reliability_service->process_event( $event_id );

		$this->assertNull( $this->webhook_reliability_service->get_event_data( $event_id ) );
		$actual = $will_process ? $forwarded : $this->webhook_reliability_service->get_event_data( 'evt_111' );
		$this->assertJsonStringEqualsJsonString( wp_json_encode( $event_data ), wp_json_encode( $actual ) );
	}

	public function provider_process_event() {
		return [
			'Provided event ID does not have data' => [ $this->sample_event, 'evt_not_exist', false ],
			'Process event successfully'           => [ $this->sample_event, 'evt_111', true ],
		];
	}
}
