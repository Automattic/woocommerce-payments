<?php
/**
 * Class PaymentMethodCapabilityRequestService
 *
 * @package WooCommerce\Payments
 */

declare( strict_types=1 );

namespace WCPay\Internal\Service;

use Exception;
use WC_Payment_Gateway_WCPay;
use WC_Payments_Account;
use WC_Payments_Action_Scheduler_Service;
use WCPay\Core\Server\Request\Request_Account_Capability;
use WCPay\Internal\Logger;

/**
 * Requests a payment method's Stripe capability in the background and reports the outcome.
 *
 * `schedule_request()` queues an Action Scheduler job that sends the capability request, retries it
 * when it fails, and checks back while Stripe reviews the capability. When the capability turns
 * `active`, is blocked, or the job gives up, it fires `wcpay_payment_method_capability_request_completed`.
 * Callers decide what to do then, e.g. enable the payment method; this service never changes which
 * payment methods are enabled.
 *
 * There is at most one request chain per payment method: scheduling while one is in progress is a no-op.
 *
 * Follow-up jobs are scheduled through `WC_Payments_Action_Scheduler_Service::schedule_job()`, which skips a job
 * with the same hook and arguments that was already scheduled in the current PHP request. A chain must therefore
 * not be scheduled and run in the same request; the next step would not be queued.
 */
class PaymentMethodCapabilityRequestService {
	/**
	 * Action Scheduler hook running the request job. Arguments: payment method ID, request source.
	 */
	public const JOB_HOOK = 'wcpay_request_payment_method_capability';

	/**
	 * Action fired once a request chain ends.
	 */
	public const COMPLETED_ACTION = 'wcpay_payment_method_capability_request_completed';

	/**
	 * Option holding in-progress request chains, keyed by payment method ID. Not autoloaded.
	 */
	public const STATE_OPTION = 'wcpay_payment_method_capability_requests';

	/**
	 * Failed requests tolerated before giving up.
	 */
	public const MAX_REQUEST_ATTEMPTS = 3;

	/**
	 * Delay before retrying a failed request.
	 */
	public const REQUEST_RETRY_DELAY = HOUR_IN_SECONDS;

	/**
	 * Checks of a capability under review before giving up (7 days at the interval below).
	 */
	public const MAX_CAPABILITY_CHECKS = 14;

	/**
	 * Delay between checks of a capability under review.
	 */
	public const CAPABILITY_CHECK_INTERVAL = 12 * HOUR_IN_SECONDS;

	/**
	 * How long past its due time a chain's next run may be before the chain counts as lost and can be restarted.
	 */
	private const LOST_CHAIN_GRACE_PERIOD = HOUR_IN_SECONDS;

	/**
	 * Capability statuses from which the capability cannot become active without merchant or Stripe action.
	 */
	private const BLOCKING_CAPABILITY_STATUSES = [ 'inactive', 'rejected', 'pending_verification', 'disabled' ];

	/**
	 * Main (card) gateway, which holds the capability map and statuses.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $gateway;

	/**
	 * Account service.
	 *
	 * @var WC_Payments_Account
	 */
	private $account;

	/**
	 * Action Scheduler service.
	 *
	 * @var WC_Payments_Action_Scheduler_Service
	 */
	private $action_scheduler_service;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * PaymentMethodCapabilityRequestService constructor.
	 *
	 * @param WC_Payment_Gateway_WCPay             $gateway                  Main (card) gateway.
	 * @param WC_Payments_Account                  $account                  Account service.
	 * @param WC_Payments_Action_Scheduler_Service $action_scheduler_service Action Scheduler service.
	 * @param Logger                               $logger                   Logger.
	 */
	public function __construct(
		WC_Payment_Gateway_WCPay $gateway,
		WC_Payments_Account $account,
		WC_Payments_Action_Scheduler_Service $action_scheduler_service,
		Logger $logger
	) {
		$this->gateway                  = $gateway;
		$this->account                  = $account;
		$this->action_scheduler_service = $action_scheduler_service;
		$this->logger                   = $logger;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( self::JOB_HOOK, [ $this, 'run_job' ], 10, 1 );
	}

	/**
	 * Schedules a background request for the payment method's capability.
	 *
	 * @param string $payment_method_id Payment method ID, e.g. `card`.
	 * @param string $source            Optional source sent to the server, so it can tell this request from a merchant one.
	 *
	 * @return bool Whether a request is now scheduled or already in progress. False when the payment method has no capability.
	 */
	public function schedule_request( string $payment_method_id, string $source = '' ): bool {
		if ( null === $this->get_capability_key( $payment_method_id ) ) {
			return false;
		}

		$states = $this->get_states();
		if ( isset( $states[ $payment_method_id ] ) && ! $this->is_lost( $states[ $payment_method_id ] ) ) {
			return true;
		}

		$this->save_state(
			$payment_method_id,
			[
				'source'      => $source,
				'requested'   => false,
				'attempts'    => 0,
				'checks'      => 0,
				'next_run_at' => time(),
			]
		);
		$this->action_scheduler_service->schedule_job( time(), self::JOB_HOOK, [ $payment_method_id, $source ] );

		return true;
	}

	/**
	 * Action Scheduler callback: runs one step of the request chain.
	 *
	 * The request is sent even when the capability is already active, so the server records the source,
	 * unless there is no working Jetpack connection, in which case the chain ends without sending it.
	 *
	 * The source is part of the job's arguments only to keep jobs of different sources apart; the chain's
	 * state holds the source used for the request.
	 *
	 * @param mixed $payment_method_id Payment method ID.
	 *
	 * @return void
	 */
	public function run_job( $payment_method_id ): void {
		$payment_method_id = (string) $payment_method_id;
		$state             = $this->get_states()[ $payment_method_id ] ?? null;

		// A job without a chain is a leftover (e.g. a duplicate of a chain that already ended): ignore it
		// instead of starting a new chain and reporting a second completion.
		if ( null === $state ) {
			$this->logger->info( sprintf( 'Ignoring capability request job for %s: no request in progress.', $payment_method_id ) );
			return;
		}

		$capability_key = $this->get_capability_key( $payment_method_id );
		if ( null === $capability_key ) {
			$this->complete( $payment_method_id, $state, 'unrequested', 'no capability for this payment method' );
			return;
		}

		$status = $this->get_capability_status( $capability_key );

		if ( ! $this->account->has_working_jetpack_connection() ) {
			$this->complete( $payment_method_id, $state, $status, 'no working Jetpack connection' );
			return;
		}

		if ( $this->is_blocking( $status ) ) {
			$this->complete( $payment_method_id, $state, $status, 'capability is ' . $status );
			return;
		}

		if ( empty( $state['requested'] ) ) {
			$requested_status = $this->send_request( $capability_key, (string) ( $state['source'] ?? '' ) );
			if ( null === $requested_status ) {
				$state['attempts'] = ( $state['attempts'] ?? 0 ) + 1;
				if ( $state['attempts'] >= self::MAX_REQUEST_ATTEMPTS ) {
					$this->complete( $payment_method_id, $state, $status, 'request failed' );
				} else {
					$this->schedule_next( $payment_method_id, $state, self::REQUEST_RETRY_DELAY );
				}
				return;
			}

			$state['requested'] = true;
			$status             = $requested_status;
		} else {
			// Stripe may have decided since the last check, so read fresh account data.
			$this->account->refresh_account_data();
			$status = $this->get_capability_status( $capability_key );
		}

		if ( 'active' === $status || $this->is_blocking( $status ) ) {
			$this->complete( $payment_method_id, $state, $status, 'capability is ' . $status );
			return;
		}

		$state['checks'] = ( $state['checks'] ?? 0 ) + 1;
		if ( $state['checks'] > self::MAX_CAPABILITY_CHECKS ) {
			$this->complete( $payment_method_id, $state, $status, 'capability still ' . $status );
			return;
		}

		$this->schedule_next( $payment_method_id, $state, self::CAPABILITY_CHECK_INTERVAL );
	}

	/**
	 * Sends the capability request and refreshes the cached account data.
	 *
	 * @param string $capability_key Stripe capability key.
	 * @param string $source         Request source, omitted when empty.
	 *
	 * @return string|null Resulting capability status, or null when the request failed.
	 */
	private function send_request( string $capability_key, string $source ): ?string {
		try {
			$request = Request_Account_Capability::create();
			$request->set_capability_id( $capability_key );
			$request->set_requested( true );
			if ( '' !== $source ) {
				$request->set_source( $source );
			}
			$response = $request->send();
		} catch ( Exception $e ) {
			$this->logger->warning( sprintf( 'Capability request for %s failed: %s', $capability_key, $e->getMessage() ) );
			return null;
		}

		$this->account->refresh_account_data();

		$status = $response['status'] ?? null;
		return is_string( $status ) ? $status : 'pending';
	}

	/**
	 * Ends the chain and reports the outcome.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param array  $state             Chain state.
	 * @param string $status            Last known capability status.
	 * @param string $reason            Why the chain ended, for the log.
	 *
	 * @return void
	 */
	private function complete( string $payment_method_id, array $state, string $status, string $reason ): void {
		$this->delete_state( $payment_method_id );

		$this->logger->info( sprintf( 'Capability request for %s ended: %s.', $payment_method_id, $reason ) );

		/**
		 * Fires when a background capability request chain ends.
		 *
		 * @since 11.4.0
		 *
		 * @param string $payment_method_id Payment method ID.
		 * @param string $status            Last known capability status: `active` on success; anything else means the
		 *                                  capability is blocked, still under review, or the request kept failing.
		 * @param string $source            Source passed to `schedule_request()`, empty when none.
		 */
		do_action( self::COMPLETED_ACTION, $payment_method_id, $status, (string) ( $state['source'] ?? '' ) );
	}

	/**
	 * Stores the chain state and schedules its next run.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param array  $state             Chain state.
	 * @param int    $delay             Seconds until the next run.
	 *
	 * @return void
	 */
	private function schedule_next( string $payment_method_id, array $state, int $delay ): void {
		$state['next_run_at'] = time() + $delay;
		$this->save_state( $payment_method_id, $state );

		$this->action_scheduler_service->schedule_job(
			$state['next_run_at'],
			self::JOB_HOOK,
			[ $payment_method_id, (string) ( $state['source'] ?? '' ) ]
		);
	}

	/**
	 * Returns the Stripe capability key for the payment method.
	 *
	 * @param string $payment_method_id Payment method ID.
	 *
	 * @return string|null
	 */
	private function get_capability_key( string $payment_method_id ): ?string {
		$key = $this->gateway->get_payment_method_capability_key_map()[ $payment_method_id ] ?? null;
		return is_string( $key ) && '' !== $key ? $key : null;
	}

	/**
	 * Returns the cached capability status. A never-requested capability is absent and reads as `unrequested`.
	 *
	 * @param string $capability_key Stripe capability key.
	 *
	 * @return string
	 */
	private function get_capability_status( string $capability_key ): string {
		$status = $this->gateway->get_upe_enabled_payment_method_statuses()[ $capability_key ]['status'] ?? 'unrequested';
		return is_string( $status ) ? $status : 'unrequested';
	}

	/**
	 * Whether the capability cannot become active without merchant or Stripe action.
	 *
	 * @param string $status Capability status.
	 *
	 * @return bool
	 */
	private function is_blocking( string $status ): bool {
		return in_array( $status, self::BLOCKING_CAPABILITY_STATUSES, true );
	}

	/**
	 * Whether the chain's next run is long overdue, meaning its scheduled action was lost.
	 *
	 * @param array $state Chain state.
	 *
	 * @return bool
	 */
	private function is_lost( array $state ): bool {
		return (int) ( $state['next_run_at'] ?? 0 ) + self::LOST_CHAIN_GRACE_PERIOD < time();
	}

	/**
	 * Returns all in-progress chains.
	 *
	 * @return array<string, array>
	 */
	private function get_states(): array {
		$states = get_option( self::STATE_OPTION, [] );
		return is_array( $states ) ? $states : [];
	}

	/**
	 * Stores a chain's state.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param array  $state             Chain state.
	 *
	 * @return void
	 */
	private function save_state( string $payment_method_id, array $state ): void {
		$states                       = $this->get_states();
		$states[ $payment_method_id ] = $state;
		update_option( self::STATE_OPTION, $states, false );
	}

	/**
	 * Removes a chain's state, and the option once no chain is left.
	 *
	 * @param string $payment_method_id Payment method ID.
	 *
	 * @return void
	 */
	private function delete_state( string $payment_method_id ): void {
		$states = $this->get_states();
		unset( $states[ $payment_method_id ] );

		if ( empty( $states ) ) {
			delete_option( self::STATE_OPTION );
		} else {
			update_option( self::STATE_OPTION, $states, false );
		}
	}
}
