<?php
/**
 * Class PaymentMethodCapabilityRequestServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use PHPUnit\Framework\MockObject\MockObject;
use WC_Payment_Gateway_WCPay;
use WC_Payments_Account;
use WC_Payments_Action_Scheduler_Service;
use WC_Payments_API_Client;
use WC_Payments_Order_Service;
use WCPay\Compatibility_Service;
use WCPay\Core\Server\Request\Request_Account_Capability;
use WCPay\Exceptions\API_Exception;
use WCPay\Internal\Logger;
use WCPay\Internal\Service\PaymentMethodCapabilityRequestService;
use WCPAY_UnitTestCase;

/**
 * PaymentMethodCapabilityRequestService unit tests.
 */
class PaymentMethodCapabilityRequestServiceTest extends WCPAY_UnitTestCase {
	const PAYMENT_METHOD    = 'ideal';
	const CAPABILITY_KEY    = 'ideal_payments';
	const SOURCE            = 'test_source';
	const NO_CAPABILITY_PM  = 'woopay';
	const EMPTY_KEY_PM      = 'empty_key_method';
	const CHECK_TOLERANCE_S = 5;

	/**
	 * Service under test.
	 *
	 * @var PaymentMethodCapabilityRequestService
	 */
	private $sut;

	/**
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_account;

	/**
	 * @var WC_Payments_Action_Scheduler_Service|MockObject
	 */
	private $mock_action_scheduler;

	/**
	 * Capability status the gateway mock reports; null when the capability is absent.
	 *
	 * @var string|null
	 */
	private $capability_status;

	/**
	 * Whether the account mock reports a working Jetpack connection.
	 *
	 * @var bool
	 */
	private $has_jetpack_connection;

	/**
	 * Whether the account mock returns account data; false simulates a failed refresh.
	 *
	 * @var bool
	 */
	private $account_data_available;

	/**
	 * Capability status the account reports once it has been refreshed, applied on every refresh; null keeps it.
	 *
	 * @var string|null
	 */
	private $status_after_refresh;

	/**
	 * Whether a refresh falls back to the cached (stale) account data, as the account service does when the fetch fails.
	 *
	 * @var bool
	 */
	private $refresh_returns_stale_data;

	/**
	 * Number of `refresh_account_data()` calls.
	 *
	 * @var int
	 */
	private $refresh_count;

	/**
	 * Number of refreshes after which `refresh_account_data()` throws; null never throws.
	 *
	 * @var int|null
	 */
	private $throw_on_refresh_after;

	/**
	 * Arguments of each `wcpay_payment_method_capability_request_completed` call.
	 *
	 * @var array
	 */
	private $completed_calls;

	public function set_up() {
		parent::set_up();

		$this->capability_status          = null;
		$this->has_jetpack_connection     = true;
		$this->completed_calls            = [];
		$this->account_data_available     = true;
		$this->status_after_refresh       = null;
		$this->refresh_count              = 0;
		$this->refresh_returns_stale_data = false;
		$this->throw_on_refresh_after     = null;

		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[
				'card'               => 'card_payments',
				self::PAYMENT_METHOD => self::CAPABILITY_KEY,
				self::EMPTY_KEY_PM   => '',
			]
		);

		$this->mock_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturnCallback(
			function () {
				return $this->has_jetpack_connection;
			}
		);

		$this->mock_account->method( 'get_cached_account_data' )->willReturnCallback(
			function () {
				return $this->account_data();
			}
		);
		$this->mock_account->method( 'refresh_account_data' )->willReturnCallback(
			function () {
				++$this->refresh_count;
				if ( null !== $this->throw_on_refresh_after && $this->refresh_count > $this->throw_on_refresh_after ) {
					throw new \RuntimeException( 'refresh failed' );
				}
				if ( $this->refresh_returns_stale_data ) {
					return $this->account_data();
				}
				if ( null !== $this->status_after_refresh ) {
					$this->capability_status = $this->status_after_refresh;
				}
				$account_data = $this->account_data();
				if ( false !== $account_data ) {
					do_action( 'woocommerce_payments_account_refreshed', $account_data ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- The account service fires this only after a successful fetch.
				}
				return $account_data;
			}
		);

		$this->mock_action_scheduler = $this->createMock( WC_Payments_Action_Scheduler_Service::class );

		$this->sut = new PaymentMethodCapabilityRequestService(
			$mock_gateway,
			$this->mock_account,
			$this->mock_action_scheduler,
			$this->createMock( Logger::class )
		);

		add_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, [ $this, 'record_completed' ], 10, 3 );
	}

	public function tear_down() {
		remove_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, [ $this, 'record_completed' ], 10 );
		delete_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::PAYMENT_METHOD );
		delete_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::NO_CAPABILITY_PM );
		delete_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::EMPTY_KEY_PM );
		delete_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . 'card' );

		parent::tear_down();
	}

	/**
	 * Records a completed-action call.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param string $status            Capability status.
	 * @param string $source            Request source.
	 */
	public function record_completed( $payment_method_id, $status, $source ) {
		$this->completed_calls[] = [ $payment_method_id, $status, $source ];
	}

	public function test_init_hooks_registers_the_job_callback() {
		$callback = [ $this->sut, 'run_job' ];
		$this->assertFalse( has_action( PaymentMethodCapabilityRequestService::JOB_HOOK, $callback ) );

		$this->sut->init_hooks();

		$this->assertSame( 10, has_action( PaymentMethodCapabilityRequestService::JOB_HOOK, $callback ) );
		remove_action( PaymentMethodCapabilityRequestService::JOB_HOOK, $callback, 10 );
	}

	public function test_schedule_request_schedules_job_with_payment_method_and_source() {
		$this->mock_action_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with( $this->isType( 'int' ), 'wcpay_request_payment_method_capability', [ 'ideal' ] );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
		$state = $this->get_saved_state();
		$this->assertSame( self::SOURCE, $state['source'] );
		$this->assertFalse( $state['requested'] );
		$this->assertSame( 0, $state['attempts'] );
		$this->assertSame( 0, $state['checks'] );
	}

	/**
	 * @dataProvider provider_payment_methods_without_capability
	 *
	 * @param string $payment_method_id Payment method ID.
	 */
	public function test_schedule_request_rejects_payment_method_without_capability( string $payment_method_id ) {
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->assertFalse( $this->sut->schedule_request( $payment_method_id ) );
		$this->assertFalse( get_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . $payment_method_id ) );
	}

	public function provider_payment_methods_without_capability(): array {
		return [
			'not in the capability map' => [ self::NO_CAPABILITY_PM ],
			'empty capability key'      => [ self::EMPTY_KEY_PM ],
		];
	}

	public function test_schedule_request_while_in_progress_does_not_schedule_again() {
		$this->save_state( [ 'next_run_at' => time() + HOUR_IN_SECONDS ] );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
	}

	public function test_schedule_request_restarts_lost_chain() {
		$this->save_state(
			[
				'source'      => 'old_source',
				'requested'   => true,
				'attempts'    => 2,
				'checks'      => 5,
				'next_run_at' => time() - 2 * HOUR_IN_SECONDS,
			]
		);
		$this->mock_action_scheduler->method( 'has_scheduled_action' )->willReturn( false );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );

		$state = $this->get_saved_state();
		$this->assertSame( self::SOURCE, $state['source'] );
		$this->assertFalse( $state['requested'] );
		$this->assertSame( 0, $state['attempts'] );
		$this->assertSame( 0, $state['checks'] );
		$this->assertEqualsWithDelta( time(), $state['next_run_at'], self::CHECK_TOLERANCE_S );
	}

	public function test_job_requests_capability_with_source_and_completes_when_active() {
		$this->save_state();
		$request = $this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'active' ] );
		$request->expects( $this->once() )->method( 'set_capability_id' )->with( 'ideal_payments' );
		$request->expects( $this->once() )->method( 'set_requested' )->with( true );
		$request->expects( $this->once() )->method( 'set_source' )->with( 'test_source' );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		// Once to decide on fresh data, once after the request so the plugin sees the requested capability.
		$this->assertSame( 2, $this->refresh_count );
		$this->assertSame( [ [ 'ideal', 'active', 'test_source' ] ], $this->completed_calls );
		$this->assertNull( $this->get_saved_state() );
	}

	public function test_job_without_source_omits_it() {
		$this->save_state( [ 'source' => '' ] );
		$request = $this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'active' ] );
		$request->expects( $this->never() )->method( 'set_source' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'active', '' ] ], $this->completed_calls );
	}

	public function test_job_sends_request_even_when_capability_already_active() {
		$this->save_state();
		$this->capability_status = 'active';
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'active' ] );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'active', 'test_source' ] ], $this->completed_calls );
	}

	public function test_job_schedules_check_while_capability_pending() {
		$this->save_state();
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );
		$this->mock_action_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->callback(
					function ( $timestamp ) {
						return abs( $timestamp - ( time() + 12 * HOUR_IN_SECONDS ) ) <= self::CHECK_TOLERANCE_S;
					}
				),
				'wcpay_request_payment_method_capability',
				[ 'ideal' ]
			);

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$state = $this->get_saved_state();
		$this->assertTrue( $state['requested'] );
		$this->assertSame( 1, $state['checks'] );
	}

	public function test_check_completes_once_refreshed_capability_is_active() {
		$this->save_state( [ 'requested' => true ] );
		$this->capability_status    = 'pending';
		$this->status_after_refresh = 'active';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( 1, $this->refresh_count );
		$this->assertSame( [ [ 'ideal', 'active', 'test_source' ] ], $this->completed_calls );
	}

	public function test_check_gives_up_after_max_checks() {
		$this->save_state(
			[
				'requested' => true,
				'checks'    => PaymentMethodCapabilityRequestService::MAX_CAPABILITY_CHECKS,
			]
		);
		$this->capability_status = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'pending', 'test_source' ] ], $this->completed_calls );
		$this->assertNull( $this->get_saved_state() );
	}

	public function test_failed_request_schedules_retry() {
		$this->save_state();
		$request = $this->mock_wcpay_request( Request_Account_Capability::class );
		$request->method( 'format_response' )->willThrowException( new API_Exception( 'Server error', 'server_error', 500 ) );
		$this->mock_action_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->callback(
					function ( $timestamp ) {
						return abs( $timestamp - ( time() + HOUR_IN_SECONDS ) ) <= self::CHECK_TOLERANCE_S;
					}
				),
				'wcpay_request_payment_method_capability',
				[ 'ideal' ]
			);

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$state = $this->get_saved_state();
		$this->assertFalse( $state['requested'] );
		$this->assertSame( 1, $state['attempts'] );
	}

	public function test_failed_request_gives_up_after_max_attempts() {
		$this->save_state( [ 'attempts' => PaymentMethodCapabilityRequestService::MAX_REQUEST_ATTEMPTS - 1 ] );
		$request = $this->mock_wcpay_request( Request_Account_Capability::class );
		$request->method( 'format_response' )->willThrowException( new API_Exception( 'Server error', 'server_error', 500 ) );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'unrequested', 'test_source' ] ], $this->completed_calls );
	}

	/**
	 * @dataProvider provider_blocking_statuses
	 */
	public function test_job_does_not_request_blocked_capability( string $blocking_status ) {
		$this->save_state();
		$this->capability_status = $blocking_status;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', $blocking_status, 'test_source' ] ], $this->completed_calls );
	}

	public function provider_blocking_statuses(): array {
		return [
			'inactive'             => [ 'inactive' ],
			'rejected'             => [ 'rejected' ],
			'pending_verification' => [ 'pending_verification' ],
			'disabled'             => [ 'disabled' ],
		];
	}

	public function test_job_does_not_request_without_working_jetpack_connection() {
		$this->save_state();
		$this->has_jetpack_connection = false;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'unrequested', 'test_source' ] ], $this->completed_calls );
	}

	public function test_job_without_chain_state_is_ignored() {
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertNull( $this->get_saved_state() );
	}

	public function test_job_with_corrupted_chain_state_is_ignored() {
		update_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::PAYMENT_METHOD, 'garbage' );
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
	}

	public function test_schedule_request_replaces_corrupted_chain_state() {
		update_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::PAYMENT_METHOD, 'garbage' );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
		$this->assertIsArray( $this->get_saved_state() );
	}

	public function test_job_with_non_scalar_argument_is_ignored() {
		$this->save_state();
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( [ self::PAYMENT_METHOD ] );

		$this->assertSame( [], $this->completed_calls );
		$this->assertIsArray( $this->get_saved_state() );
	}

	public function test_unexpected_error_counts_as_failed_attempt_and_schedules_retry() {
		$this->save_state( [ 'requested' => true ] );
		$this->capability_status = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->throw_on_refresh_after = 0;
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertSame( 1, $this->get_saved_state()['attempts'] );
	}

	public function test_unexpected_error_completes_chain_when_attempts_run_out() {
		$this->save_state(
			[
				'requested' => true,
				'attempts'  => PaymentMethodCapabilityRequestService::MAX_REQUEST_ATTEMPTS - 1,
			]
		);
		$this->capability_status = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->throw_on_refresh_after = 0;

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'pending', 'test_source' ] ], $this->completed_calls );
		$this->assertNull( $this->get_saved_state() );
	}

	public function test_completing_one_chain_keeps_another_payment_methods_chain() {
		$this->save_state();
		$this->save_state( [], self::NO_CAPABILITY_PM );
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::NO_CAPABILITY_PM );

		$this->assertSame( [ [ 'woopay', 'unrequested', 'test_source' ] ], $this->completed_calls );
		$this->assertIsArray( $this->get_saved_state() );
	}

	public function test_job_decides_on_refreshed_status_not_cached_one() {
		$this->save_state();
		$this->capability_status    = 'inactive';
		$this->status_after_refresh = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertTrue( $this->get_saved_state()['requested'] );
	}

	public function test_unavailable_account_data_counts_as_failed_attempt() {
		$this->save_state();
		$this->account_data_available = false;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertSame( 1, $this->get_saved_state()['attempts'] );
	}

	public function test_stale_fallback_data_is_not_used_to_decide() {
		$this->save_state();
		$this->capability_status          = 'inactive';
		$this->refresh_returns_stale_data = true;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertSame( 1, $this->get_saved_state()['attempts'] );
	}

	public function test_exhausted_refresh_failures_do_not_report_a_cached_active_capability_as_active() {
		$this->save_state( [ 'attempts' => PaymentMethodCapabilityRequestService::MAX_REQUEST_ATTEMPTS - 1 ] );
		$this->capability_status          = 'active';
		$this->refresh_returns_stale_data = true;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'pending', 'test_source' ] ], $this->completed_calls );
	}

	public function test_no_connection_does_not_report_a_cached_active_capability_as_active() {
		$this->save_state();
		$this->capability_status      = 'active';
		$this->has_jetpack_connection = false;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'pending', 'test_source' ] ], $this->completed_calls );
	}

	public function test_unexpected_errors_do_not_report_a_cached_active_capability_as_active() {
		$this->save_state(
			[
				'requested' => true,
				'attempts'  => PaymentMethodCapabilityRequestService::MAX_REQUEST_ATTEMPTS - 1,
			]
		);
		$this->capability_status      = 'active';
		$this->throw_on_refresh_after = 0;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'pending', 'test_source' ] ], $this->completed_calls );
	}

	public function test_stale_fallback_data_does_not_report_active_while_checking() {
		$this->save_state( [ 'requested' => true ] );
		$this->capability_status          = 'active';
		$this->refresh_returns_stale_data = true;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
	}

	public function test_documented_limits_are_pinned() {
		$this->assertSame( 3, PaymentMethodCapabilityRequestService::MAX_REQUEST_ATTEMPTS );
		$this->assertSame( 3600, PaymentMethodCapabilityRequestService::REQUEST_RETRY_DELAY );
		$this->assertSame( 14, PaymentMethodCapabilityRequestService::MAX_CAPABILITY_CHECKS );
		$this->assertSame( 43200, PaymentMethodCapabilityRequestService::CAPABILITY_CHECK_INTERVAL );
	}

	public function test_unavailable_account_data_never_reports_card_capability_active() {
		$this->save_state( [ 'attempts' => PaymentMethodCapabilityRequestService::MAX_REQUEST_ATTEMPTS - 1 ], 'card' );
		$this->account_data_available = false;
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( 'card' );

		$this->assertSame( [ [ 'card', 'unrequested', 'test_source' ] ], $this->completed_calls );
	}

	public function test_failed_refresh_after_request_does_not_fail_the_step() {
		$this->save_state();
		$this->throw_on_refresh_after = 1;
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$state = $this->get_saved_state();
		$this->assertTrue( $state['requested'] );
		$this->assertSame( 0, $state['attempts'] );
		$this->assertSame( 1, $state['checks'] );
	}

	public function test_failing_completed_listener_does_not_touch_a_chain_started_by_another_listener() {
		$this->save_state();
		$this->capability_status = 'active';
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'active' ] );
		$reschedule = function () {
			$this->sut->schedule_request( self::PAYMENT_METHOD, 'again' );
		};
		$throw      = function () {
			throw new \RuntimeException( 'listener failed' );
		};
		add_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, $reschedule, 15 );
		add_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, $throw, 20 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		remove_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, $reschedule, 15 );
		remove_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, $throw, 20 );
		$this->assertSame( [ [ 'ideal', 'active', 'test_source' ] ], $this->completed_calls );
		$state = $this->get_saved_state();
		$this->assertSame( 'again', $state['source'] );
		$this->assertSame( 0, $state['attempts'] );
	}

	public function test_malformed_response_status_is_treated_as_pending() {
		$this->save_state();
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 123 ] );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertTrue( $this->get_saved_state()['requested'] );
	}

	public function test_check_below_the_limit_schedules_the_next_one() {
		$this->save_state(
			[
				'requested' => true,
				'checks'    => PaymentMethodCapabilityRequestService::MAX_CAPABILITY_CHECKS - 1,
			]
		);
		$this->capability_status = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [], $this->completed_calls );
		$this->assertSame( PaymentMethodCapabilityRequestService::MAX_CAPABILITY_CHECKS, $this->get_saved_state()['checks'] );
	}

	public function test_chain_steps_are_queued_with_the_real_action_scheduler_service() {
		$scheduler = new WC_Payments_Action_Scheduler_Service(
			$this->createMock( WC_Payments_API_Client::class ),
			$this->createMock( WC_Payments_Order_Service::class ),
			$this->createMock( Compatibility_Service::class )
		);
		$hook      = PaymentMethodCapabilityRequestService::JOB_HOOK;
		as_unschedule_all_actions( $hook );

		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_payment_method_capability_key_map' )->willReturn( [ self::PAYMENT_METHOD => self::CAPABILITY_KEY ] );
		$sut = new PaymentMethodCapabilityRequestService( $gateway, $this->mock_account, $scheduler, $this->createMock( Logger::class ) );

		$this->assertTrue( $sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
		$this->assertTrue( $sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
		$this->assertCount(
			1,
			as_get_scheduled_actions(
				[
					'hook'   => $hook,
					'status' => 'pending',
				],
				'ids'
			)
		);

		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );
		// Action Scheduler claims the due action (it is no longer pending) and resets the in-request set before running it.
		as_unschedule_all_actions( $hook );
		$scheduler->reset_scheduled_in_request();
		$sut->run_job( self::PAYMENT_METHOD );

		$pending = as_get_scheduled_actions(
			[
				'hook'    => $hook,
				'status'  => 'pending',
				'args'    => [ self::PAYMENT_METHOD ],
				'orderby' => 'date',
				'order'   => 'DESC',
			]
		);
		$this->assertCount( 1, $pending );
		$this->assertEqualsWithDelta( time() + 12 * HOUR_IN_SECONDS, reset( $pending )->get_schedule()->get_date()->getTimestamp(), self::CHECK_TOLERANCE_S );

		as_unschedule_all_actions( $hook );
	}

	public function test_late_job_is_not_restarted_by_a_request_made_during_its_account_refresh() {
		$scheduler = new WC_Payments_Action_Scheduler_Service(
			$this->createMock( WC_Payments_API_Client::class ),
			$this->createMock( WC_Payments_Order_Service::class ),
			$this->createMock( Compatibility_Service::class )
		);
		$hook      = PaymentMethodCapabilityRequestService::JOB_HOOK;
		as_unschedule_all_actions( $hook );

		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_payment_method_capability_key_map' )->willReturn( [ self::PAYMENT_METHOD => self::CAPABILITY_KEY ] );
		$sut = new PaymentMethodCapabilityRequestService( $gateway, $this->mock_account, $scheduler, $this->createMock( Logger::class ) );

		$this->save_state(
			[
				'requested'   => true,
				'checks'      => 3,
				'next_run_at' => time() - 2 * HOUR_IN_SECONDS,
			]
		);
		$this->capability_status = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		// A listener of the account refresh asks for the capability again, as a promotion does.
		$request_again = function () use ( $sut ) {
			$sut->schedule_request( self::PAYMENT_METHOD, 'again' );
		};
		add_action( 'woocommerce_payments_account_refreshed', $request_again );

		$sut->run_job( self::PAYMENT_METHOD );

		remove_action( 'woocommerce_payments_account_refreshed', $request_again );
		$pending = as_get_scheduled_actions(
			[
				'hook'   => $hook,
				'status' => 'pending',
				'args'   => [ self::PAYMENT_METHOD ],
			]
		);
		$this->assertCount( 1, $pending );
		$this->assertEqualsWithDelta( time() + 12 * HOUR_IN_SECONDS, reset( $pending )->get_schedule()->get_date()->getTimestamp(), self::CHECK_TOLERANCE_S );
		$state = $this->get_saved_state();
		$this->assertSame( 'test_source', $state['source'] );
		$this->assertSame( 4, $state['checks'] );

		as_unschedule_all_actions( $hook );
	}

	public function test_overdue_chain_whose_action_is_still_queued_is_not_restarted() {
		$scheduler = new WC_Payments_Action_Scheduler_Service(
			$this->createMock( WC_Payments_API_Client::class ),
			$this->createMock( WC_Payments_Order_Service::class ),
			$this->createMock( Compatibility_Service::class )
		);
		$hook      = PaymentMethodCapabilityRequestService::JOB_HOOK;
		as_unschedule_all_actions( $hook );

		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_payment_method_capability_key_map' )->willReturn( [ self::PAYMENT_METHOD => self::CAPABILITY_KEY ] );
		$sut = new PaymentMethodCapabilityRequestService( $gateway, $this->mock_account, $scheduler, $this->createMock( Logger::class ) );

		// On a quiet store Action Scheduler hasn't run the check yet when an account refresh asks again.
		$overdue_at = time() - 2 * HOUR_IN_SECONDS;
		as_schedule_single_action( $overdue_at, $hook, [ self::PAYMENT_METHOD ], WC_Payments_Action_Scheduler_Service::GROUP_ID );
		$this->save_state(
			[
				'requested'   => true,
				'checks'      => 5,
				'next_run_at' => $overdue_at,
			]
		);

		$this->assertTrue( $sut->schedule_request( self::PAYMENT_METHOD, 'again' ) );

		$state = $this->get_saved_state();
		$this->assertSame( 'test_source', $state['source'] );
		$this->assertTrue( $state['requested'] );
		$this->assertSame( 5, $state['checks'] );
		$pending = as_get_scheduled_actions(
			[
				'hook'   => $hook,
				'status' => 'pending',
				'args'   => [ self::PAYMENT_METHOD ],
			]
		);
		$this->assertCount( 1, $pending );
		$this->assertSame( $overdue_at, reset( $pending )->get_schedule()->get_date()->getTimestamp() );

		as_unschedule_all_actions( $hook );
	}

	public function test_job_for_payment_method_without_capability_completes_without_request() {
		$this->save_state( [], self::NO_CAPABILITY_PM );
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::NO_CAPABILITY_PM );

		$this->assertSame( [ [ 'woopay', 'unrequested', 'test_source' ] ], $this->completed_calls );
	}

	/**
	 * Stores an in-progress chain for the test payment method.
	 *
	 * @param array  $overrides         State overrides.
	 * @param string $payment_method_id Payment method the chain belongs to.
	 */
	private function save_state( array $overrides = [], string $payment_method_id = self::PAYMENT_METHOD ): void {
		update_option(
			PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . $payment_method_id,
			array_merge(
				[
					'source'      => self::SOURCE,
					'requested'   => false,
					'attempts'    => 0,
					'checks'      => 0,
					'next_run_at' => time(),
				],
				$overrides
			)
		);
	}

	/**
	 * Account data as the account mock returns it, `false` when a refresh is simulated to fail.
	 *
	 * @return array|false
	 */
	private function account_data() {
		if ( ! $this->account_data_available ) {
			return false;
		}

		return [
			'account_id'   => 'acct_test',
			'capabilities' => null === $this->capability_status ? [] : [ self::CAPABILITY_KEY => $this->capability_status ],
		];
	}

	/**
	 * Returns the stored state of the test payment method's chain.
	 *
	 * @return array|null
	 */
	private function get_saved_state(): ?array {
		$state = get_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::PAYMENT_METHOD, null );
		return is_array( $state ) ? $state : null;
	}
}
