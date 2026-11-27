<?php
/**
 * Class BundledSubscriptionsStateService
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Service;

use WCPay\Internal\Proxy\LegacyProxy;

/**
 * Observes whether the store's subscriptions still depend on the subscriptions feature built into WooPayments.
 *
 * The observation is advisory: it feeds a merchant notice and the store setup report, and nothing else.
 * It never decides whether the built-in subscriptions engine loads.
 *
 * Counts read the order tables directly, because once no subscriptions engine is active the subscription
 * order type is not registered and the order CRUD cannot see these records. They only run in a background
 * action, never inside a page request.
 */
class BundledSubscriptionsStateService {
	/**
	 * Option holding the latest observation for this site. Not autoloaded.
	 */
	const SNAPSHOT_OPTION = 'wcpay_bundled_subscriptions_snapshot';

	/**
	 * Action Scheduler hook that refreshes the observation.
	 */
	const REFRESH_ACTION = 'wcpay_bundled_subscriptions_refresh';

	/**
	 * Action Scheduler group, shared with WooPayments' other actions.
	 */
	const ACTION_GROUP = 'woocommerce_payments';

	const ENGINE_WC_SUBSCRIPTIONS = 'wc_subscriptions';
	const ENGINE_WOOPAYMENTS_CORE = 'woopayments_core';
	const ENGINE_OTHER_CORE       = 'other_core';
	const ENGINE_NONE             = 'none';

	const STORAGE_HPOS  = 'hpos';
	const STORAGE_POSTS = 'posts';

	/**
	 * Subscription statuses in which the Stripe Billing subscription is left alive.
	 * Cancelled and expired subscriptions are cancelled at Stripe; pending ones are usually abandoned checkouts.
	 */
	const LIVE_STATUSES = [ 'wc-active', 'wc-on-hold', 'wc-pending-cancel' ];

	/**
	 * Meta key linking a subscription to its Stripe Billing subscription.
	 */
	const LINK_META_KEY = '_wcpay_subscription_id';

	/**
	 * How often the counts are taken again, failed counts included.
	 */
	const REFRESH_INTERVAL = DAY_IN_SECONDS;

	/**
	 * How long counts stay usable for the notice and the report, in case refreshes stop running.
	 */
	const MAX_AGE = 7 * DAY_IN_SECONDS;

	/**
	 * The legacy proxy, for symbols defined outside `src`.
	 *
	 * @var LegacyProxy
	 */
	private $legacy_proxy;

	/**
	 * Class constructor.
	 *
	 * @param LegacyProxy $legacy_proxy Legacy proxy.
	 */
	public function __construct( LegacyProxy $legacy_proxy ) {
		$this->legacy_proxy = $legacy_proxy;
	}

	/**
	 * Registers the hooks this service needs.
	 *
	 * @return void
	 */
	public function init_hooks() {
		add_action( self::REFRESH_ACTION, [ $this, 'refresh' ] );
		// Upgrades can run on a storefront request, so they only queue a refresh.
		add_action( 'woocommerce_woocommerce_payments_updated', [ $this, 'schedule_refresh' ] );
		add_action( 'admin_init', [ $this, 'maybe_schedule_refresh' ] );
	}

	/**
	 * Which subscriptions engine runs on this request.
	 *
	 * @return string One of the ENGINE_* constants.
	 */
	public function get_engine(): string {
		if ( ! $this->legacy_proxy->call_function( 'function_exists', 'wcs_get_subscriptions' ) ) {
			// An autoloadable class is not a running engine: WooCommerce Subscriptions maps the core classes
			// in its autoloader even when it then stops because a dependency is missing.
			return self::ENGINE_NONE;
		}

		if ( $this->legacy_proxy->call_function( 'class_exists', 'WC_Subscriptions' ) ) {
			return self::ENGINE_WC_SUBSCRIPTIONS;
		}

		if ( ! $this->legacy_proxy->call_function( 'class_exists', 'WC_Subscriptions_Core_Plugin' ) ) {
			return self::ENGINE_NONE;
		}

		// WooPayments' loader registered this filter right after it started the core. WooPayments 11.5.0 removed the
		// loader, so a core that runs now was started by something else.
		if ( false !== $this->legacy_proxy->call_function( 'has_filter', 'wc_subscriptions_object_data', 'wcpay_prepare_subscriptions_copied_data' ) ) {
			return self::ENGINE_WOOPAYMENTS_CORE;
		}

		return self::ENGINE_OTHER_CORE;
	}

	/**
	 * Which order store is authoritative on this request.
	 *
	 * @return string One of the STORAGE_* constants.
	 */
	public function get_storage(): string {
		return $this->legacy_proxy->call_static( \WC_Payments_Utils::class, 'is_hpos_tables_usage_enabled' )
			? self::STORAGE_HPOS
			: self::STORAGE_POSTS;
	}

	/**
	 * Whether the built-in subscriptions option is on, read raw so a filter cannot hide it.
	 *
	 * @return bool
	 */
	public function get_flag(): bool {
		return '1' === get_option( \WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, '0' );
	}

	/**
	 * The stored observation, or null when there is none.
	 *
	 * @return array|null
	 */
	public function get_snapshot(): ?array {
		$snapshot = get_option( self::SNAPSHOT_OPTION, null );
		if ( ! is_array( $snapshot ) || empty( $snapshot['checked_at'] ) ) {
			return null;
		}

		return $snapshot;
	}

	/**
	 * Whether a snapshot describes this site as it is now: same engine, storage and option, no failed count.
	 *
	 * @param array $snapshot A snapshot from get_snapshot().
	 *
	 * @return bool
	 */
	public function is_current( array $snapshot ): bool {
		return empty( $snapshot['failed'] )
			&& ( $snapshot['engine'] ?? null ) === $this->get_engine()
			&& ( $snapshot['storage'] ?? null ) === $this->get_storage()
			&& ( $snapshot['flag'] ?? null ) === $this->get_flag();
	}

	/**
	 * Whether a snapshot is recent enough to show the merchant.
	 *
	 * Refreshes run in the background; if they stop running, an old count must not stay on screen.
	 *
	 * @param array $snapshot A snapshot from get_snapshot().
	 *
	 * @return bool
	 */
	public function is_fresh( array $snapshot ): bool {
		return ( time() - (int) ( $snapshot['checked_at'] ?? 0 ) ) <= self::MAX_AGE;
	}

	/**
	 * Queues a refresh when the stored observation is missing, stale or no longer describes this site.
	 *
	 * Runs on admin requests by store managers only; it reads one option and never counts.
	 *
	 * @return void
	 */
	public function maybe_schedule_refresh() {
		if ( wp_doing_ajax() || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$snapshot = $this->get_snapshot();
		// A failed count is retried with the next daily refresh, not on every admin request.
		$due = null === $snapshot
			|| time() - (int) $snapshot['checked_at'] > self::REFRESH_INTERVAL
			|| ( empty( $snapshot['failed'] ) && ! $this->is_current( $snapshot ) );
		if ( $due ) {
			$this->schedule_refresh();
		}
	}

	/**
	 * Queues one refresh for this site, unless one is already queued.
	 *
	 * @return void
	 */
	public function schedule_refresh() {
		if ( $this->is_switched_site() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::REFRESH_ACTION, [], self::ACTION_GROUP ) ) {
			return;
		}

		as_enqueue_async_action( self::REFRESH_ACTION, [], self::ACTION_GROUP, true );
	}

	/**
	 * Counts the records and stores the observation. Runs from the background action.
	 *
	 * @return void
	 */
	public function refresh() {
		if ( $this->is_switched_site() ) {
			return;
		}

		$engine  = $this->get_engine();
		$storage = $this->get_storage();
		$flag    = $this->get_flag();
		// Unlinked subscriptions only matter where the built-in engine runs them.
		$counts_other_live = $this->counts_other_live( $engine, $flag );

		$linked     = null;
		$other_live = null;

		$tables  = $this->get_tables( $storage );
		$has_any = $this->has_live_subscription( $tables );

		if ( false === $has_any ) {
			$linked     = 0;
			$other_live = $counts_other_live ? 0 : null;
		} elseif ( true === $has_any ) {
			$linked = $this->count_live( $tables, true );
			if ( null !== $linked && $counts_other_live ) {
				$total      = $this->count_live( $tables, false );
				$other_live = null === $total ? null : max( 0, $total - $linked );
			}
		}

		// A failed existence check leaves `linked` unknown too.
		$failed = null === $linked || ( $counts_other_live && null === $other_live );

		update_option(
			self::SNAPSHOT_OPTION,
			[
				'checked_at' => time(),
				'engine'     => $engine,
				'storage'    => $storage,
				'flag'       => $flag,
				'linked'     => $linked,
				'other_live' => $other_live,
				'failed'     => $failed,
			],
			false
		);
	}

	/**
	 * The observation as reported to the Transact Platform in the store setup snapshot.
	 *
	 * Counts are only sent when the stored observation still describes this site. Reading it runs no count.
	 *
	 * @return array
	 */
	public function get_report(): array {
		if ( $this->is_switched_site() ) {
			return [
				'engine'     => null,
				'storage'    => null,
				'flag'       => null,
				'checked_at' => null,
				'linked'     => null,
				'other_live' => null,
			];
		}

		$snapshot = $this->get_snapshot();
		$usable   = null !== $snapshot
			&& $this->is_current( $snapshot )
			&& $this->is_fresh( $snapshot );

		return [
			'engine'     => $this->get_engine(),
			'storage'    => $this->get_storage(),
			'flag'       => $this->get_flag(),
			'checked_at' => null !== $snapshot ? (int) $snapshot['checked_at'] : null,
			'linked'     => $usable ? $snapshot['linked'] : null,
			'other_live' => $usable ? $snapshot['other_live'] : null,
		];
	}

	/**
	 * Whether unlinked live subscriptions are counted for this engine.
	 *
	 * @param string $engine The engine.
	 * @param bool   $flag   Whether the built-in subscriptions option is on.
	 *
	 * @return bool
	 */
	private function counts_other_live( string $engine, bool $flag ): bool {
		return self::ENGINE_WOOPAYMENTS_CORE === $engine || ( self::ENGINE_NONE === $engine && $flag );
	}

	/**
	 * Whether this request runs inside switch_to_blog(), where the loaded plugins belong to another site.
	 *
	 * @return bool
	 */
	private function is_switched_site(): bool {
		return $this->legacy_proxy->call_function( 'is_multisite' ) && $this->legacy_proxy->call_function( 'ms_is_switched' );
	}

	/**
	 * Physical table and column names for an order store.
	 *
	 * Never taken from WooCommerce's order table helpers, which name the posts table when posts are authoritative.
	 *
	 * @param string $storage One of the STORAGE_* constants.
	 *
	 * @return array
	 */
	private function get_tables( string $storage ): array {
		global $wpdb;

		if ( self::STORAGE_HPOS === $storage ) {
			return [
				'orders' => $wpdb->prefix . 'wc_orders',
				'meta'   => $wpdb->prefix . 'wc_orders_meta',
				'id'     => 'id',
				'type'   => 'type',
				'status' => 'status',
				'fk'     => 'order_id',
			];
		}

		return [
			'orders' => $wpdb->posts,
			'meta'   => $wpdb->postmeta,
			'id'     => 'ID',
			'type'   => 'post_type',
			'status' => 'post_status',
			'fk'     => 'post_id',
		];
	}

	/**
	 * Whether any live subscription exists in an order store.
	 *
	 * @param array $tables From get_tables().
	 *
	 * @return bool|null Null when the query failed.
	 */
	private function has_live_subscription( array $tables ): ?bool {
		global $wpdb;

		$statuses = $this->status_placeholders();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1 FROM {$tables['orders']} WHERE {$tables['type']} = 'shop_subscription' AND {$tables['status']} IN ( $statuses ) LIMIT 1",
				self::LIVE_STATUSES
			)
		);
		// phpcs:enable

		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return null !== $found;
	}

	/**
	 * Counts live subscriptions in an order store.
	 *
	 * @param array $tables      From get_tables().
	 * @param bool  $linked_only Count only subscriptions linked to Stripe Billing.
	 *
	 * @return int|null Null when the query failed.
	 */
	private function count_live( array $tables, bool $linked_only ): ?int {
		global $wpdb;

		$statuses = $this->status_placeholders();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		if ( $linked_only ) {
			$count = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT( DISTINCT o.{$tables['id']} ) FROM {$tables['orders']} o
					INNER JOIN {$tables['meta']} m ON m.{$tables['fk']} = o.{$tables['id']}
					WHERE o.{$tables['type']} = 'shop_subscription' AND o.{$tables['status']} IN ( $statuses )
					AND m.meta_key = %s AND m.meta_value <> ''",
					array_merge( self::LIVE_STATUSES, [ self::LINK_META_KEY ] )
				)
			);
		} else {
			$count = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$tables['orders']} WHERE {$tables['type']} = 'shop_subscription' AND {$tables['status']} IN ( $statuses )",
					self::LIVE_STATUSES
				)
			);
		}
		// phpcs:enable

		if ( '' !== $wpdb->last_error || null === $count ) {
			return null;
		}

		return (int) $count;
	}

	/**
	 * Placeholders for the live statuses in a prepared statement.
	 *
	 * @return string
	 */
	private function status_placeholders(): string {
		return implode( ', ', array_fill( 0, count( self::LIVE_STATUSES ), '%s' ) );
	}
}
