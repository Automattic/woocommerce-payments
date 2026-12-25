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
 */
class PaymentMethodCapabilityRequestService {
	/**
	 * Action Scheduler hook running the request job. Argument: payment method ID.
	 */
	public const JOB_HOOK = 'wcpay_request_payment_method_capability';

	/**
	 * Action fired once a request chain ends.
	 */
	public const COMPLETED_ACTION = 'wcpay_payment_method_capability_request_completed';

	/**
	 * Prefix of the options holding a request chain's state, suffixed with the payment method ID. Not autoloaded.
	 * Each chain has its own option so that concurrent chains never overwrite each other's state.
	 */
	public const STATE_OPTION_PREFIX = 'wcpay_payment_method_capability_request_';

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

		$existing_state = $this->get_state( $payment_method_id );
		if ( null !== $existing_state && ! $this->is_lost( $payment_method_id, $existing_state ) ) {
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
		$this->action_scheduler_service->schedule_job( time(), self::JOB_HOOK, [ $payment_method_id ] );

		return true;
	}

	/**
	 * Action Scheduler callback: runs one step of the request chain.
	 *
	 * The request is sent even when the capability is already active, so the server records the source,
	 * unless there is no working Jetpack connection, in which case the chain ends without sending it.
	 * An unexpected error counts as a failed attempt, so a step never ends without the chain moving on.
	 *
	 * @param mixed $payment_method_id Payment method ID.
	 *
	 * @return void
	 */
	public function run_job( $payment_method_id ): void {
		if ( ! is_scalar( $payment_method_id ) ) {
			return;
		}

		$payment_method_id = (string) $payment_method_id;
		$state             = $this->get_state( $payment_method_id );

		// A job without a chain is a leftover (e.g. a duplicate of a chain that already ended): ignore it
		// instead of starting a new chain and reporting a second completion.
		if ( null === $state ) {
			$this->logger->info( sprintf( 'Ignoring capability request job for %s: no request in progress.', $payment_method_id ) );
			return;
		}

		// A late job's chain is overdue, so the account refresh in its step could make `schedule_request()` treat it as
		// lost, restart it and queue a duplicate job. Mark the chain as running first, without relying on Action
		// Scheduler reporting this job as running.
		$state['next_run_at'] = time();
		$this->save_state( $payment_method_id, $state );

		try {
			$this->run_step( $payment_method_id, $state );
		} catch ( \Throwable $e ) {
			$this->logger->warning( sprintf( 'Capability request step for %s failed: %s', $payment_method_id, $e->getMessage() ) );

			// The chain may already have ended before the error (e.g. in a listener of the completed action).
			$state = $this->get_state( $payment_method_id );
			if ( null !== $state ) {
				$this->record_failed_attempt( $payment_method_id, $state, $this->get_unverified_status_for( $payment_method_id ) );
			}
		}
	}

	/**
	 * Runs one step of the request chain.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param array  $state             Chain state.
	 *
	 * @return void
	 */
	private function run_step( string $payment_method_id, array $state ): void {
		$capability_key = $this->get_capability_key( $payment_method_id );
		if ( null === $capability_key ) {
			$this->complete( $payment_method_id, $state, 'unrequested', 'no capability for this payment method' );
			return;
		}

		if ( ! $this->account->has_working_jetpack_connection() ) {
			$this->complete( $payment_method_id, $state, $this->get_unverified_status_for( $payment_method_id ), 'no working Jetpack connection' );
			return;
		}

		// Decide on fresh account data: the cached copy can be a day old in background requests, and the
		// gateway's own status lookup reports `card_payments` as active when there is no data at all.
		$account_data = $this->fetch_fresh_account_data();
		if ( null === $account_data ) {
			$this->logger->warning( sprintf( 'Capability request for %s: could not get fresh account data.', $payment_method_id ) );
			$this->record_failed_attempt( $payment_method_id, $state, $this->get_unverified_status_for( $payment_method_id ), 'no fresh account data' );
			return;
		}

		$status = $this->get_status_from_account_data( $account_data, $capability_key );

		if ( $this->is_blocking( $status ) ) {
			$this->complete( $payment_method_id, $state, $status, 'capability is ' . $status );
			return;
		}

		if ( empty( $state['requested'] ) ) {
			$requested_status = $this->send_request( $capability_key, (string) ( $state['source'] ?? '' ) );
			if ( null === $requested_status ) {
				$this->record_failed_attempt( $payment_method_id, $state, $status );
				return;
			}

			$state['requested'] = true;
			$status             = $requested_status;

			// Let the rest of the plugin see the requested capability. The request went through, so a
			// failure here must not fail the step.
			try {
				$this->account->refresh_account_data();
			} catch ( \Throwable $e ) {
				$this->logger->warning( sprintf( 'Refreshing account data after the capability request for %s failed: %s', $payment_method_id, $e->getMessage() ) );
			}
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
	 * Counts a failed attempt, then retries later or ends the chain when attempts run out.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param array  $state             Chain state.
	 * @param string $status            Last known capability status.
	 * @param string $reason            Why the chain ends when attempts run out, for the log.
	 *
	 * @return void
	 */
	private function record_failed_attempt( string $payment_method_id, array $state, string $status, string $reason = 'request failed' ): void {
		$state['attempts'] = ( $state['attempts'] ?? 0 ) + 1;
		if ( $state['attempts'] >= self::MAX_REQUEST_ATTEMPTS ) {
			$this->complete( $payment_method_id, $state, $status, $reason );
		} else {
			$this->schedule_next( $payment_method_id, $state, self::REQUEST_RETRY_DELAY );
		}
	}

	/**
	 * Returns the status to report when the chain ends without having verified the capability with fresh data.
	 *
	 * It is the cached status, except that a cached `active` is reported as `pending`: `active` is reserved for
	 * a status verified with fresh data, because listeners act on it. `unrequested` when there is no capability or data.
	 *
	 * @param string $payment_method_id Payment method ID.
	 *
	 * @return string
	 */
	private function get_unverified_status_for( string $payment_method_id ): string {
		$capability_key = $this->get_capability_key( $payment_method_id );
		$account_data   = $this->account->get_cached_account_data();
		if ( null === $capability_key || ! is_array( $account_data ) ) {
			return 'unrequested';
		}

		$status = $this->get_status_from_account_data( $account_data, $capability_key );
		return 'active' === $status ? 'pending' : $status;
	}

	/**
	 * Sends the capability request.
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

		try {
			/**
			 * Fires when a background capability request chain ends.
			 *
			 * @since 11.4.0
			 *
			 * @param string $payment_method_id Payment method ID.
			 * @param string $status            Last known capability status. `active` only when it was verified with fresh
			 *                                  account data; anything else means the capability is blocked, still under
			 *                                  review, or could not be verified (e.g. the request or the account fetch kept failing).
			 * @param string $source            Source passed to `schedule_request()`, empty when none.
			 */
			do_action( self::COMPLETED_ACTION, $payment_method_id, $status, (string) ( $state['source'] ?? '' ) );
		} catch ( \Throwable $e ) {
			// The chain has ended; a failing listener must not be counted against it or against a chain it started.
			$this->logger->warning( sprintf( 'A listener of %s failed for %s: %s', self::COMPLETED_ACTION, $payment_method_id, $e->getMessage() ) );
		}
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
			[ $payment_method_id ]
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
	 * Fetches account data from the server and returns it only when the fetch succeeded.
	 *
	 * When the fetch fails, `refresh_account_data()` falls back to the previously cached account, which may be
	 * outdated. The account service fires `woocommerce_payments_account_refreshed` only after a successful fetch,
	 * so that is used to tell the two apart.
	 *
	 * @return array|null Account data, or null when it could not be fetched.
	 */
	private function fetch_fresh_account_data(): ?array {
		$fetched  = false;
		$listener = function () use ( &$fetched ) {
			$fetched = true;
		};

		add_action( 'woocommerce_payments_account_refreshed', $listener );
		try {
			$account_data = $this->account->refresh_account_data();
		} finally {
			remove_action( 'woocommerce_payments_account_refreshed', $listener );
		}

		return $fetched && is_array( $account_data ) && ! empty( $account_data ) ? $account_data : null;
	}

	/**
	 * Returns the capability status from account data. A never-requested capability is absent and reads as `unrequested`.
	 *
	 * @param array  $account_data   Account data.
	 * @param string $capability_key Stripe capability key.
	 *
	 * @return string
	 */
	private function get_status_from_account_data( array $account_data, string $capability_key ): string {
		$status = $account_data['capabilities'][ $capability_key ] ?? 'unrequested';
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
	 * Whether the chain's scheduled action was lost: its next run is long overdue and no action is pending or running.
	 *
	 * On quiet stores Action Scheduler can run hours late, and an account refresh before it does must not restart a
	 * chain whose action is still queued. Before Action Scheduler is initialized only the time is checked.
	 *
	 * @param string $payment_method_id Payment method ID.
	 * @param array  $state             Chain state.
	 *
	 * @return bool
	 */
	private function is_lost( string $payment_method_id, array $state ): bool {
		return (int) ( $state['next_run_at'] ?? 0 ) + self::LOST_CHAIN_GRACE_PERIOD < time()
			&& ! $this->action_scheduler_service->has_scheduled_action( self::JOB_HOOK, [ $payment_method_id ] );
	}

	/**
	 * Returns a chain's state, or null when no chain is in progress.
	 *
	 * @param string $payment_method_id Payment method ID.
	 *
	 * @return array|null
	 */
	private function get_state( string $payment_method_id ): ?array {
		$state = get_option( self::STATE_OPTION_PREFIX . $payment_method_id, null );
		return is_array( $state ) ? $state : null;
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
		update_option( self::STATE_OPTION_PREFIX . $payment_method_id, $state, false );
	}

	/**
	 * Removes a chain's state.
	 *
	 * @param string $payment_method_id Payment method ID.
	 *
	 * @return void
	 */
	private function delete_state( string $payment_method_id ): void {
		delete_option( self::STATE_OPTION_PREFIX . $payment_method_id );
	}
}
