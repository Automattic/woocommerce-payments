<?php
/**
 * Class KlarnaAutoEnablementService
 *
 * @package WooCommerce\Payments
 */

declare( strict_types=1 );

namespace WCPay\Internal\Service;

use WC_Payment_Gateway_WCPay;
use WC_Payments;
use WC_Payments_Account;
use WC_Payments_Notes_Klarna_Auto_Enabled;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Mode;
use WCPay\Internal\Logger;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\MultiCurrency\MultiCurrency;

/**
 * Turns Klarna on for the live accounts the server flags in account data, and tells merchants about it.
 *
 * When refreshed account data carries the flag, the service requests the Klarna capability in the background.
 * Once the capability is active, it enables Klarna at checkout and adds an Inbox note; wp-admin shows notices
 * until the merchant dismisses them. A request that ends without an active capability (it failed, is still under
 * review or was refused) is tried again on a later refresh, up to `MAX_ATTEMPTS` in all.
 *
 * Klarna is enabled at most once: only a requested state can activate, and every outcome other than a retry is
 * stored and never revisited. A merchant who disables Klarna, before or after the service enabled it, keeps it
 * disabled; disabling it also dismisses the notices. When Klarna is already enabled, nothing happens.
 */
class KlarnaAutoEnablementService {
	/**
	 * Account data flag the server sets, also the source of the capability requests this service sends.
	 */
	private const ACCOUNT_FLAG = 'klarna_auto_enablement_promo';

	/**
	 * Option holding the progress: `status`, `reason`, `attempts`, `retry_at` and `plugin_version`.
	 */
	private const STATE_OPTION = 'wcpay_klarna_auto_enablement_promo';

	/**
	 * Option set once the merchant dismissed the notices, through the settings option endpoint or by disabling Klarna.
	 */
	private const DISMISSED_OPTION = 'wcpay_klarna_auto_enablement_promo_dismissed';

	private const STATUS_REQUESTED = 'requested';
	private const STATUS_ACTIVATED = 'activated';
	private const STATUS_SKIPPED   = 'skipped';
	private const STATUS_FAILED    = 'failed';

	/**
	 * Capability request chains to run before giving up.
	 */
	private const MAX_ATTEMPTS = 3;

	/**
	 * Delay before trying again after a request ended without an active capability.
	 */
	private const RETRY_DELAY = DAY_IN_SECONDS;

	/**
	 * Filter allowing the auto-enablement to run outside live mode, for testing with sandbox accounts.
	 */
	private const REQUIRES_LIVE_MODE_FILTER = 'wcpay_klarna_auto_enablement_requires_live_mode';

	/**
	 * Capability request service.
	 *
	 * @var PaymentMethodCapabilityRequestService
	 */
	private $capability_request_service;

	/**
	 * Main (card) gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $gateway;

	/**
	 * Plugin mode.
	 *
	 * @var Mode
	 */
	private $mode;

	/**
	 * Legacy proxy.
	 *
	 * @var LegacyProxy
	 */
	private $legacy_proxy;

	/**
	 * Account service, whose cached account data is fresh when an `active` capability request completes.
	 *
	 * @var WC_Payments_Account
	 */
	private $account;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private $logger;

	/**
	 * Account data from a refresh that came before `wp_loaded`, waiting for it.
	 *
	 * @var array|null
	 */
	private $account_waiting_for_load;

	/**
	 * KlarnaAutoEnablementService constructor.
	 *
	 * @param PaymentMethodCapabilityRequestService $capability_request_service Capability request service.
	 * @param WC_Payment_Gateway_WCPay              $gateway                    Main (card) gateway.
	 * @param WC_Payments_Account                   $account                    Account service.
	 * @param Mode                                  $mode                       Plugin mode.
	 * @param LegacyProxy                           $legacy_proxy               Legacy proxy.
	 * @param Logger                                $logger                     Logger.
	 */
	public function __construct(
		PaymentMethodCapabilityRequestService $capability_request_service,
		WC_Payment_Gateway_WCPay $gateway,
		WC_Payments_Account $account,
		Mode $mode,
		LegacyProxy $legacy_proxy,
		Logger $logger
	) {
		$this->capability_request_service = $capability_request_service;
		$this->gateway                    = $gateway;
		$this->account                    = $account;
		$this->mode                       = $mode;
		$this->legacy_proxy               = $legacy_proxy;
		$this->logger                     = $logger;
	}

	/**
	 * Initializes hooks.
	 *
	 * @return void
	 */
	public function init_hooks(): void {
		add_action( 'woocommerce_payments_account_refreshed', [ $this, 'maybe_start' ] );
		// Expired account data is usually refreshed while the gateways are built, which happens before this service starts.
		if ( did_action( 'woocommerce_payments_account_refreshed' ) ) {
			$this->maybe_start( $this->account->get_cached_account_data() );
		}
		add_action( PaymentMethodCapabilityRequestService::COMPLETED_ACTION, [ $this, 'handle_capability_request_completed' ], 10, 3 );
		add_action( 'update_option_' . $this->gateway->get_option_key(), [ $this, 'handle_gateway_settings_updated' ], 10, 2 );

		// Klarna's own gateway keeps its `enabled` setting in its own option, which the main gateway's settings do not
		// reflect, so a merchant disabling Klarna there (WC's settings screen, REST API, CLI) needs its own listener.
		$klarna_gateway = $this->legacy_proxy->call_static( WC_Payments::class, 'get_payment_gateway_by_id', Payment_Method::KLARNA );
		if ( $klarna_gateway instanceof WC_Payment_Gateway_WCPay ) {
			add_action( 'update_option_' . $klarna_gateway->get_option_key(), [ $this, 'handle_klarna_gateway_settings_updated' ], 10, 2 );
		}
	}

	/**
	 * Action callback: requests the Klarna capability when refreshed account data carries the flag.
	 *
	 * Runs on every account refresh, so it only reads local state and schedules work; it never calls the server.
	 *
	 * @param mixed $account Refreshed account data, or false when the refresh failed.
	 *
	 * @return void
	 */
	public function maybe_start( $account ): void {
		if ( ! is_array( $account ) || true !== ( $account[ self::ACCOUNT_FLAG ] ?? false ) ) {
			return;
		}

		// An expired account cache is refreshed as early as the gateways' construction, before Multi-Currency, Action
		// Scheduler and the gateway list are ready. Their checks would answer wrongly then.
		if ( ! did_action( 'wp_loaded' ) ) {
			if ( null === $this->account_waiting_for_load ) {
				add_action( 'wp_loaded', [ $this, 'start_after_load' ] );
			}
			$this->account_waiting_for_load = $account;
			return;
		}

		try {
			$this->start( $account );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Klarna auto-enablement: starting failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Action callback: starts the promotion for an account refreshed before `wp_loaded`.
	 *
	 * @return void
	 */
	public function start_after_load(): void {
		$account                        = $this->account_waiting_for_load;
		$this->account_waiting_for_load = null;
		$this->maybe_start( $account );
	}

	/**
	 * Action callback: enables Klarna once the capability request this service sent completed with an active capability.
	 *
	 * @param mixed $payment_method_id Payment method ID.
	 * @param mixed $status            Capability status.
	 * @param mixed $source            Request source, `ACCOUNT_FLAG` for requests sent by this service.
	 *
	 * @return void
	 */
	public function handle_capability_request_completed( $payment_method_id, $status, $source ): void {
		if ( self::ACCOUNT_FLAG !== $source || Payment_Method::KLARNA !== $payment_method_id ) {
			return;
		}

		$state = $this->get_stored_state();
		if ( self::STATUS_REQUESTED !== ( $state['status'] ?? null ) ) {
			return;
		}

		try {
			$this->complete( $state, is_string( $status ) ? $status : '' );
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Klarna auto-enablement: completing failed: ' . $e->getMessage() );
			$this->end( $state, self::STATUS_FAILED, 'error' );
		}
	}

	/**
	 * Action callback: respects the merchant disabling Klarna.
	 *
	 * A requested state is skipped, so Klarna is never enabled, and an activated one has its notices dismissed.
	 * Runs on every save of the main gateway's settings, which hold the enabled payment methods whichever way they
	 * change (settings page, REST API, CLI), so it only compares the two lists and reads options.
	 *
	 * @param mixed $old_settings Previous gateway settings.
	 * @param mixed $settings     New gateway settings.
	 *
	 * @return void
	 */
	public function handle_gateway_settings_updated( $old_settings, $settings ): void {
		if ( ! in_array( Payment_Method::KLARNA, $this->get_enabled_ids_from_settings( $old_settings ), true )
			|| in_array( Payment_Method::KLARNA, $this->get_enabled_ids_from_settings( $settings ), true ) ) {
			return;
		}

		$state  = $this->get_state();
		$status = $state['status'] ?? null;
		if ( self::STATUS_REQUESTED === $status ) {
			$this->end( $state, self::STATUS_SKIPPED, 'disabled_by_merchant' );
		} elseif ( self::STATUS_ACTIVATED === $status ) {
			// Same value the notices' dismiss buttons store through the settings option endpoint.
			update_option( self::DISMISSED_OPTION, '1' );
		}
	}

	/**
	 * Action callback: respects the merchant disabling Klarna through its own gateway's settings.
	 *
	 * The split gateway stores its `enabled` setting in its own option, which the main gateway's settings listener
	 * above does not see. A disable there while the promotion is pending is the merchant's choice, exactly like
	 * disabling through the WooPayments settings. An activated promotion is left alone: its notices keep telling the
	 * merchant about the auto-enablement until they dismiss them or disable Klarna through the WooPayments settings.
	 * Runs on every save of the Klarna gateway's settings (WC's settings screen, REST API, CLI), so it only compares
	 * the two `enabled` values and reads options.
	 *
	 * @param mixed $old_settings Previous gateway settings.
	 * @param mixed $settings     New gateway settings.
	 *
	 * @return void
	 */
	public function handle_klarna_gateway_settings_updated( $old_settings, $settings ): void {
		$was_enabled = is_array( $old_settings ) && 'yes' === ( $old_settings['enabled'] ?? null );
		$is_enabled  = is_array( $settings ) && 'yes' === ( $settings['enabled'] ?? null );
		if ( ! $was_enabled || $is_enabled ) {
			return;
		}

		$state = $this->get_state();
		if ( self::STATUS_REQUESTED !== ( $state['status'] ?? null ) ) {
			return;
		}

		$this->end( $state, self::STATUS_SKIPPED, 'disabled_by_merchant' );
	}

	/**
	 * Returns what wp-admin needs to show the notices, which show after the service enabled Klarna, until the
	 * merchant dismisses them or disables Klarna.
	 *
	 * @return array|null `pluginVersion` (the WooPayments version that enabled Klarna), or null when no notice
	 *                    should show.
	 */
	public function get_notice_data(): ?array {
		// Checked first: the dismissal option is autoloaded once set, the state option never is.
		if ( ! empty( get_option( self::DISMISSED_OPTION, false ) ) ) {
			return null;
		}

		$state = $this->get_state();
		if ( self::STATUS_ACTIVATED !== ( $state['status'] ?? null ) || ! $this->is_klarna_enabled() ) {
			return null;
		}

		return [
			'pluginVersion' => $state['plugin_version'],
		];
	}

	/**
	 * Requests the Klarna capability unless it was already done or cannot be done.
	 *
	 * @param array $account Account data.
	 *
	 * @return void
	 */
	private function start( array $account ): void {
		$state  = $this->get_stored_state();
		$status = $state['status'] ?? null;

		if ( null !== $status && self::STATUS_REQUESTED !== $status ) {
			return;
		}

		// The account or store may still go live, and the merchant may turn WooPayments back on, so both leave the
		// state untouched. Klarna enabled while WooPayments is off would appear at checkout unannounced when it is on.
		if ( ! $this->is_live_environment( $account ) || ! $this->gateway->is_enabled() ) {
			return;
		}

		// Requested before: wait for the retry, then check the store again like the first time.
		if ( self::STATUS_REQUESTED === $status && time() < ( $state['retry_at'] ?? 0 ) ) {
			return;
		}

		if ( $this->is_klarna_enabled() ) {
			$this->end( $state, self::STATUS_SKIPPED, 'already_enabled' );
			return;
		}

		if ( ! in_array( Payment_Method::KLARNA, $this->gateway->get_upe_available_payment_methods(), true ) ) {
			$this->end( $state, self::STATUS_SKIPPED, 'not_available' );
			return;
		}

		if ( ! $this->store_sells_in_account_currency() ) {
			$this->end( $state, self::STATUS_SKIPPED, 'currency_required' );
			return;
		}

		if ( $this->has_other_klarna_gateway() ) {
			$this->end( $state, self::STATUS_SKIPPED, 'duplicate_gateway' );
			return;
		}

		// Sent even when the capability is already active: the server records the promotion from the request. Klarna
		// is enabled only once the request completed, in the job's request, so the server hears of it first. Enabling it
		// here would also clash with a settings save whose own account refresh got here: the save would then disable
		// Klarna again, as its posted list doesn't have it. A no-op while a capability request chain runs.
		$this->capability_request_service->schedule_request( Payment_Method::KLARNA, self::ACCOUNT_FLAG );

		if ( self::STATUS_REQUESTED !== $status ) {
			$state['status'] = self::STATUS_REQUESTED;
			$this->save_state( $state );
		}
	}

	/**
	 * Enables Klarna if the capability is active and the store still qualifies; otherwise ends the promotion or tries again later.
	 *
	 * @param array  $state  Stored state.
	 * @param string $status Capability status.
	 *
	 * @return void
	 */
	private function complete( array $state, string $status ): void {
		if ( 'active' !== $status ) {
			$this->retry_later( $state, 'capability_' . ( '' === $status ? 'unknown' : $status ) );
			return;
		}

		// The account or the store may have changed while the capability was reviewed. The capability service has just
		// refreshed the account data, so the cached copy is current.
		$account = $this->account->get_cached_account_data();
		if ( ! is_array( $account ) ) {
			$this->retry_later( $state, 'no_account_data' );
			return;
		}

		// The server no longer includes the account in the promotion.
		if ( true !== ( $account[ self::ACCOUNT_FLAG ] ?? false ) ) {
			$this->end( $state, self::STATUS_SKIPPED, 'flag_removed' );
			return;
		}

		// Uses an attempt, so a store that background jobs see as not live (a staging clone, test mode, a filter
		// applied only to some requests) stops after `MAX_ATTEMPTS` instead of requesting the capability on every refresh.
		if ( ! $this->is_live_environment( $account ) ) {
			$this->retry_later( $state, 'not_live' );
			return;
		}

		$this->activate( $state );
	}

	/**
	 * Counts an attempt that did not enable Klarna, then waits before the next one or fails when attempts run out.
	 *
	 * @param array  $state  Stored state.
	 * @param string $reason Why the attempt did not enable Klarna.
	 *
	 * @return void
	 */
	private function retry_later( array $state, string $reason ): void {
		$state['attempts'] = ( $state['attempts'] ?? 0 ) + 1;
		if ( $state['attempts'] >= self::MAX_ATTEMPTS ) {
			$this->end( $state, self::STATUS_FAILED, $reason );
			return;
		}

		$state['retry_at'] = time() + self::RETRY_DELAY;
		$this->save_state( $state );
		$this->logger->info( 'Klarna auto-enablement: will try again (' . $reason . ').' );
	}

	/**
	 * Turns Klarna on, ends the promotion as activated and tells the merchant with an Inbox note.
	 *
	 * An activation follows remote calls (the capability request and account fetches), during which the merchant may
	 * have saved gateway settings in another request. The settings are read again from the database right before
	 * writing, so those changes are kept instead of overwritten with what this request read earlier. The callers read
	 * the state the same way.
	 *
	 * @param array $state Stored state, read from the database by the caller.
	 *
	 * @return void
	 */
	private function activate( array $state ): void {
		$klarna_gateway = $this->legacy_proxy->call_static( WC_Payments::class, 'get_payment_gateway_by_id', Payment_Method::KLARNA );
		if ( ! $klarna_gateway instanceof WC_Payment_Gateway_WCPay ) {
			$this->logger->warning( 'Klarna auto-enablement: no Klarna gateway.' );
			$this->end( $state, self::STATUS_FAILED, 'enable_failed' );
			return;
		}

		$gateways = $this->get_gateways_with_current_settings( $klarna_gateway );

		// The merchant may have changed the store meanwhile. Checked after the settings are read again.
		if ( ! $this->gateway->is_enabled() ) {
			$this->retry_later( $state, 'wcpay_disabled' );
			return;
		}
		if ( $this->is_klarna_enabled() ) {
			$this->end( $state, self::STATUS_SKIPPED, 'already_enabled' );
			return;
		}
		if ( ! $this->store_sells_in_account_currency() ) {
			$this->end( $state, self::STATUS_SKIPPED, 'currency_required' );
			return;
		}
		try {
			$has_other_klarna_gateway = $this->has_other_klarna_gateway();
		} catch ( \Throwable $e ) {
			// Other plugins' gateways are built here; one failing in a background request may well work next time.
			$this->logger->warning( 'Klarna auto-enablement: checking other Klarna gateways failed: ' . $e->getMessage() );
			$this->retry_later( $state, 'duplicate_check_failed' );
			return;
		}
		if ( $has_other_klarna_gateway ) {
			$this->end( $state, self::STATUS_SKIPPED, 'duplicate_gateway' );
			return;
		}

		$this->enable_klarna( $klarna_gateway, $gateways );

		// Shown in the notices, which tell merchants which update turned Klarna on.
		$state['plugin_version'] = WCPAY_VERSION_NUMBER;
		$this->end( $state, self::STATUS_ACTIVATED );

		try {
			$this->add_inbox_note();
		} catch ( \Throwable $e ) {
			$this->logger->warning( 'Klarna auto-enablement: adding the Inbox note failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Whether the store runs live: a live account, outside test drive, in live mode.
	 *
	 * @param array $account Account data.
	 *
	 * @return bool
	 */
	private function is_live_environment( array $account ): bool {
		/**
		 * Filters whether the Klarna auto-enablement only runs for live accounts in live mode.
		 *
		 * Meant for testing with sandbox accounts; return false to lift the restriction.
		 *
		 * @since 11.4.0
		 *
		 * @param bool $requires_live_mode Whether a live account in live mode is required. Default true.
		 */
		if ( false === apply_filters( self::REQUIRES_LIVE_MODE_FILTER, true ) ) {
			return true;
		}

		return true === ( $account['is_live'] ?? false )
			&& empty( $account['is_test_drive'] )
			&& $this->mode->is_live();
	}

	/**
	 * Whether Klarna is enabled at checkout.
	 *
	 * @return bool
	 */
	private function is_klarna_enabled(): bool {
		return in_array( Payment_Method::KLARNA, (array) $this->gateway->get_upe_enabled_payment_method_ids(), true );
	}

	/**
	 * Whether the store already sells in the account's currency, the only one Klarna accepts.
	 *
	 * Otherwise Klarna would never show at checkout, and enabling it makes Multi-Currency add that currency to the
	 * store, changing what shoppers see without the merchant choosing it.
	 *
	 * @return bool
	 */
	private function store_sells_in_account_currency(): bool {
		$account_currency = strtoupper( (string) $this->gateway->get_account_domestic_currency() );
		// The stored option, as `get_woocommerce_currency()` returns the shopper's currency with Multi-Currency.
		if ( strtoupper( (string) get_option( 'woocommerce_currency' ) ) === $account_currency ) {
			return true;
		}

		$multi_currency = function_exists( 'WC_Payments_Multi_Currency' ) ? $this->legacy_proxy->call_function( 'WC_Payments_Multi_Currency' ) : null;
		return $multi_currency instanceof MultiCurrency
			&& $multi_currency->is_initialized()
			&& isset( $multi_currency->get_enabled_currencies()[ $account_currency ] );
	}

	/**
	 * Whether another plugin's Klarna gateway is enabled, so shoppers would see Klarna twice.
	 *
	 * @return bool
	 */
	private function has_other_klarna_gateway(): bool {
		return [] !== $this->gateway->find_other_plugin_gateways( Payment_Method::KLARNA );
	}

	/**
	 * Returns every gateway instance an activation reads or writes, with its settings read again from the database:
	 * the main gateway, Klarna's and every gateway holding a copy of the enabled list.
	 *
	 * @param WC_Payment_Gateway_WCPay $klarna_gateway Klarna's gateway.
	 *
	 * @return WC_Payment_Gateway_WCPay[]
	 */
	private function get_gateways_with_current_settings( WC_Payment_Gateway_WCPay $klarna_gateway ): array {
		$gateway_map = (array) $this->legacy_proxy->call_static( WC_Payments::class, 'get_payment_gateway_map' );

		$gateways = [];
		foreach ( array_merge( [ $this->gateway, $klarna_gateway ], array_values( $gateway_map ) ) as $gateway ) {
			$gateways[ spl_object_id( $gateway ) ] = $gateway;
		}

		foreach ( $gateways as $gateway ) {
			$this->forget_cached_option( $gateway->get_option_key() );
			$gateway->init_settings();
		}

		return array_values( $gateways );
	}

	/**
	 * Enables Klarna's gateway and adds Klarna to the enabled list of every gateway instance.
	 *
	 * Mirrors the settings controller, which keeps the per-gateway copies of the list in sync.
	 *
	 * @param WC_Payment_Gateway_WCPay   $klarna_gateway Klarna's gateway.
	 * @param WC_Payment_Gateway_WCPay[] $gateways       Gateways holding a copy of the enabled list.
	 *
	 * @return void
	 */
	private function enable_klarna( WC_Payment_Gateway_WCPay $klarna_gateway, array $gateways ): void {
		// The server emails the merchant about the promotion, so WooCommerce's "Payment gateway enabled" email
		// (WooCommerce 10.7+) would duplicate it. Stores deferring transactional emails still get it: it is
		// queued here and sent later, after the filter is gone. Older WooCommerce versions send it unconditionally.
		$suppress_email = static function ( $enabled, $gateway ) use ( $klarna_gateway ) {
			return $gateway === $klarna_gateway ? false : $enabled;
		};
		add_filter( 'woocommerce_email_enabled_admin_payment_gateway_enabled', $suppress_email, 10, 2 );
		try {
			$klarna_gateway->enable();
		} finally {
			remove_filter( 'woocommerce_email_enabled_admin_payment_gateway_enabled', $suppress_email, 10 );
		}

		foreach ( $gateways as $gateway ) {
			$enabled_ids = (array) $gateway->get_upe_enabled_payment_method_ids();
			if ( in_array( Payment_Method::KLARNA, $enabled_ids, true ) ) {
				continue;
			}

			$enabled_ids[] = Payment_Method::KLARNA;
			$gateway->update_option( 'upe_enabled_payment_method_ids', $enabled_ids );
		}
	}

	/**
	 * Adds the Inbox note telling the merchant that Klarna was turned on.
	 *
	 * @return void
	 */
	private function add_inbox_note(): void {
		require_once WCPAY_ABSPATH . 'includes/notes/class-wc-payments-notes-klarna-auto-enabled.php';
		WC_Payments_Notes_Klarna_Auto_Enabled::possibly_add_note();
	}

	/**
	 * Returns the enabled payment method IDs stored in gateway settings.
	 *
	 * @param mixed $settings Gateway settings.
	 *
	 * @return string[]
	 */
	private function get_enabled_ids_from_settings( $settings ): array {
		$ids = is_array( $settings ) ? ( $settings['upe_enabled_payment_method_ids'] ?? [] ) : [];
		return is_array( $ids ) ? $ids : [];
	}

	/**
	 * Stores the final state.
	 *
	 * @param array  $state  Stored state.
	 * @param string $status Final status.
	 * @param string $reason Why it ended, for skipped and failed states.
	 *
	 * @return void
	 */
	private function end( array $state, string $status, string $reason = '' ): void {
		$state['status'] = $status;
		if ( '' !== $reason ) {
			$state['reason'] = $reason;
		}
		$this->save_state( $state );

		$this->logger->info( 'Klarna auto-enablement: ' . $status . ( '' !== $reason ? ' (' . $reason . ')' : '' ) . '.' );
	}

	/**
	 * Drops an option from this request's option caches, so the next read comes from the database.
	 *
	 * Options read earlier in the request are served from these caches, which would hide a value another request saved
	 * since. The shared lists are force-read before being written back, as core does, so a persistent object cache
	 * doesn't get this request's stale copy of other options.
	 *
	 * @param string $option Option name.
	 *
	 * @return void
	 */
	private function forget_cached_option( string $option ): void {
		wp_cache_delete( $option, 'options' );

		foreach ( [ 'alloptions', 'notoptions' ] as $cache_key ) {
			$options = wp_cache_get( $cache_key, 'options', true );
			if ( is_array( $options ) && array_key_exists( $option, $options ) ) {
				unset( $options[ $option ] );
				wp_cache_set( $cache_key, $options, 'options' );
			}
		}
	}

	/**
	 * Returns the state from the database, bypassing this request's option caches.
	 *
	 * Used where the service decides what to do next: background jobs and account refreshes run after remote calls,
	 * during which another request may have changed the state, e.g. the merchant turned Klarna on and off.
	 *
	 * @return array
	 */
	private function get_stored_state(): array {
		$this->forget_cached_option( self::STATE_OPTION );
		return $this->get_state();
	}

	/**
	 * Returns the stored state.
	 *
	 * @return array
	 */
	private function get_state(): array {
		$state = get_option( self::STATE_OPTION, [] );
		return is_array( $state ) ? $state : [];
	}

	/**
	 * Stores the state. Not autoloaded: it is only read on account refreshes, in background jobs and in wp-admin.
	 *
	 * @param array $state State.
	 *
	 * @return void
	 */
	private function save_state( array $state ): void {
		update_option( self::STATE_OPTION, $state, false );
	}
}
