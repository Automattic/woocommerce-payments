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
	 * Arguments of each `wcpay_payment_method_capability_request_completed` call.
	 *
	 * @var array
	 */
	private $completed_calls;

	public function set_up() {
		parent::set_up();

		$this->capability_status      = null;
		$this->has_jetpack_connection = true;
		$this->completed_calls        = [];

		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn(
			[
				'card'               => 'card_payments',
				self::PAYMENT_METHOD => self::CAPABILITY_KEY,
			]
		);
		$mock_gateway->method( 'get_upe_enabled_payment_method_statuses' )->willReturnCallback(
			function () {
				return null === $this->capability_status ? [] : [ self::CAPABILITY_KEY => [ 'status' => $this->capability_status ] ];
			}
		);

		$this->mock_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturnCallback(
			function () {
				return $this->has_jetpack_connection;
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

	public function test_schedule_request_schedules_job_with_payment_method_and_source() {
		$this->mock_action_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with( $this->isType( 'int' ), 'wcpay_request_payment_method_capability', [ 'ideal' ] );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
		$this->assertIsArray( $this->get_saved_state() );
	}

	public function test_schedule_request_rejects_payment_method_without_capability() {
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->assertFalse( $this->sut->schedule_request( self::NO_CAPABILITY_PM ) );
		$this->assertNull( $this->get_saved_state() );
	}

	public function test_schedule_request_while_in_progress_does_not_schedule_again() {
		$this->save_state( [ 'next_run_at' => time() + HOUR_IN_SECONDS ] );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
	}

	public function test_schedule_request_restarts_lost_chain() {
		$this->save_state( [ 'next_run_at' => time() - 2 * HOUR_IN_SECONDS ] );
		$this->mock_action_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->assertTrue( $this->sut->schedule_request( self::PAYMENT_METHOD, self::SOURCE ) );
		$state = $this->get_saved_state();
		$this->assertFalse( $state['requested'] );
		$this->assertSame( 0, $state['attempts'] );
	}

	public function test_job_requests_capability_with_source_and_completes_when_active() {
		$this->save_state();
		$request = $this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'active' ] );
		$request->expects( $this->once() )->method( 'set_capability_id' )->with( 'ideal_payments' );
		$request->expects( $this->once() )->method( 'set_requested' )->with( true );
		$request->expects( $this->once() )->method( 'set_source' )->with( 'test_source' );
		$this->mock_account->expects( $this->once() )->method( 'refresh_account_data' );
		$this->mock_action_scheduler->expects( $this->never() )->method( 'schedule_job' );

		$this->sut->run_job( self::PAYMENT_METHOD );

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
		$this->capability_status = 'pending';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );
		$this->mock_account->expects( $this->once() )
			->method( 'refresh_account_data' )
			->willReturnCallback(
				function () {
					$this->capability_status = 'active';
					return [];
				}
			);

		$this->sut->run_job( self::PAYMENT_METHOD );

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

	public function test_job_does_not_request_blocked_capability() {
		$this->save_state();
		$this->capability_status = 'rejected';
		$this->mock_wcpay_request( Request_Account_Capability::class, 0 );

		$this->sut->run_job( self::PAYMENT_METHOD );

		$this->assertSame( [ [ 'ideal', 'rejected', 'test_source' ] ], $this->completed_calls );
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
		$this->mock_account->method( 'refresh_account_data' )->willThrowException( new \RuntimeException( 'boom' ) );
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
		$this->mock_account->method( 'refresh_account_data' )->willThrowException( new \RuntimeException( 'boom' ) );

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
	 * Returns the stored state of the test payment method's chain.
	 *
	 * @return array|null
	 */
	private function get_saved_state(): ?array {
		$state = get_option( PaymentMethodCapabilityRequestService::STATE_OPTION_PREFIX . self::PAYMENT_METHOD, null );
		return is_array( $state ) ? $state : null;
	}
}
