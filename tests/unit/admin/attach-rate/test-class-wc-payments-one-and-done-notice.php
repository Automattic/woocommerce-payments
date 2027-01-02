<?php
/**
 * Class WC_Payments_One_And_Done_Notice_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Order_Mode;
use WCPay\Core\Mode;

/**
 * WC_Payments_One_And_Done_Notice unit tests.
 *
 * Constants the subclass owns:
 *   - dismissed user_meta:  wcpay_one_and_done_notice_dismissed_at  (legacy, preserved)
 *   - snoozed user_meta:    wcpay_one_and_done_notice_snoozed_at    (legacy, preserved)
 *   - shown user_meta:      wcpay_one_and_done_notice_shown
 *   - eligibility transient: wcpay_one_and_done_eligible
 *   - permanent flag option: wcpay_one_and_done_permanently_ineligible
 */
class WC_Payments_One_And_Done_Notice_Test extends WCPAY_UnitTestCase {

	/** @var WC_Order[] */
	private $created_orders = [];

	/** @var int */
	private $admin_user_id;

	public function set_up(): void {
		parent::set_up();
		WC_Payments::mode()->live();
		$this->admin_user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin_user_id );
	}

	public function tear_down(): void {
		WC_Payments::mode()->live();
		delete_user_meta( get_current_user_id(), 'wcpay_one_and_done_notice_dismissed_at' );
		delete_user_meta( get_current_user_id(), 'wcpay_one_and_done_notice_snoozed_at' );
		delete_user_meta( get_current_user_id(), 'wcpay_one_and_done_notice_shown' );
		delete_transient( 'wcpay_one_and_done_eligible' );
		delete_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE );

		foreach ( $this->created_orders as $order ) {
			$order->delete( true );
		}
		$this->created_orders = [];

		parent::tear_down();
	}

	// ---- should_show: eligibility predicate -----------------------------------

	public function test_should_show_returns_true_when_all_conditions_met(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice();

		$this->assertTrue( $notice->should_show() );
	}

	public function test_should_show_returns_false_when_gateway_not_connected(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice( false );

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_when_account_invalid(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice( true, false );

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_for_test_drive_account(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice( true, true, true );

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_when_payments_not_enabled(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice( true, true, false, false );

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_when_account_not_live(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice( true, true, false, true, false );

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_in_test_mode(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		WC_Payments::mode()->test();
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_in_dev_mode(): void {
		$this->create_wcpay_live_orders( 1, 8 );

		// Mode::dev() also enables test processing, which independently hides the notice.
		$mode_property = new ReflectionProperty( WC_Payments::class, 'mode' );
		$mode_property->setAccessible( true );
		$original_mode = WC_Payments::mode();
		$mode          = new Mode();
		$enable_dev    = static fn (): bool => true;
		$disable_test  = static fn (): bool => false;

		add_filter( 'wcpay_dev_mode', $enable_dev, PHP_INT_MAX );
		add_filter( 'wcpay_test_mode', $disable_test, PHP_INT_MAX );
		try {
			$mode_property->setValue( null, $mode );
			$this->assertTrue( $mode->is_dev() );
			$this->assertFalse( $mode->is_test() );

			$notice = $this->make_notice();
			$this->assertFalse( $notice->should_show() );
		} finally {
			remove_filter( 'wcpay_dev_mode', $enable_dev, PHP_INT_MAX );
			remove_filter( 'wcpay_test_mode', $disable_test, PHP_INT_MAX );
			$mode_property->setValue( null, $original_mode );
		}
	}

	public function test_should_show_returns_false_when_no_live_orders(): void {
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_and_sets_permanent_flag_with_two_live_orders(): void {
		$this->create_wcpay_live_orders( 2, 8 );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
		$this->assertSame(
			'1',
			get_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE ),
			'≥2 live WCPay orders is irreversible — flag must be set.'
		);
	}

	public function test_should_show_returns_false_and_sets_permanent_flag_with_one_wcpay_and_one_non_wcpay(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$this->create_order_with_payment_method( 'cheque' );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
		$this->assertSame(
			'1',
			get_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE ),
			'Non-WCPay order present — also irreversible, flag must be set.'
		);
	}

	public function test_should_show_returns_false_when_only_order_is_non_wcpay(): void {
		$this->create_order_with_payment_method( 'cheque' );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_when_first_order_too_recent(): void {
		$this->create_wcpay_live_orders( 1, 3 );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_ignores_test_mode_orders(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$this->create_wcpay_order( Order_Mode::TEST );
		$notice = $this->make_notice();

		$this->assertTrue( $notice->should_show() );
	}

	public function test_should_show_eligible_even_with_many_test_mode_orders(): void {
		// Regression: previously a 20-row PHP scan could be saturated by test orders.
		// New query filters server-side on _wcpay_mode = PRODUCTION.
		$this->create_wcpay_live_orders( 1, 8 );
		for ( $i = 0; $i < 25; $i++ ) {
			$this->create_wcpay_order( Order_Mode::TEST );
		}
		$notice = $this->make_notice();

		$this->assertTrue( $notice->should_show() );
		$this->assertFalse(
			(bool) get_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE ),
			'Test-mode orders alone must not set the permanent ineligibility flag.'
		);
	}

	// ---- should_show: dismiss / snooze gating --------------------------------

	public function test_should_show_returns_false_when_dismissed(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		update_user_meta( $this->admin_user_id, 'wcpay_one_and_done_notice_dismissed_at', time() );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	public function test_should_show_returns_false_when_snoozed(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		update_user_meta( $this->admin_user_id, 'wcpay_one_and_done_notice_snoozed_at', time() );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	// ---- should_show: permanent flag short-circuits --------------------------

	public function test_permanent_ineligible_flag_short_circuits_eligibility(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		update_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE, '1' );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
	}

	public function test_permanent_flag_not_set_for_reversible_disqualifiers(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		WC_Payments::mode()->dev();
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
		$this->assertFalse(
			(bool) get_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE ),
			'Dev mode is reversible — permanent flag must not be set.'
		);
	}

	public function test_permanent_flag_not_set_for_recent_first_order(): void {
		$this->create_wcpay_live_orders( 1, 3 );
		$notice = $this->make_notice();

		$this->assertFalse( $notice->should_show() );
		$this->assertFalse(
			(bool) get_option( WC_Payments_One_And_Done_Notice::OPTION_PERMANENTLY_INELIGIBLE ),
			'Order age <threshold is reversible — permanent flag must not be set.'
		);
	}

	// ---- should_show: eligibility query shape --------------------------------

	public function test_eligibility_order_queries_use_orderby_none(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice();

		$captured = [];
		$capture  = function ( $args ) use ( &$captured ) {
			$captured[] = $args;
			return $args;
		};
		add_filter( 'woocommerce_order_query_args', $capture );

		$notice->should_show();

		remove_filter( 'woocommerce_order_query_args', $capture );

		// Only assert on the eligibility queries, which always constrain
		// payment_method. WC core's internal refund fetch (triggered by loading the
		// returned order objects) leaves payment_method empty and is out of scope.
		$eligibility_queries = array_filter(
			$captured,
			static function ( $args ) {
				return ! empty( $args['payment_method'] );
			}
		);

		$this->assertNotEmpty( $eligibility_queries, 'Eligibility check should issue at least one order query.' );
		foreach ( $eligibility_queries as $args ) {
			$this->assertSame( 'none', $args['orderby'] ?? null, 'Eligibility order queries must use orderby=none to avoid filesort (WOOPMNT-6240).' );
		}
	}

	public function test_should_show_memoizes_expensive_check(): void {
		$this->create_wcpay_live_orders( 1, 8 );

		$mock_account = $this->getMockBuilder( WC_Payments_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_account->expects( $this->once() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'testDrive'       => false,
					'paymentsEnabled' => true,
				]
			);
		$mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$mock_account->method( 'get_is_live' )->willReturn( true );

		$mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_gateway->method( 'is_connected' )->willReturn( true );

		$notice = new WC_Payments_One_And_Done_Notice( $mock_gateway, $mock_account );

		$this->assertTrue( $notice->should_show() );
		// Drop the eligibility transient so only the memo can stop a second account lookup.
		delete_transient( 'wcpay_one_and_done_eligible' );
		$this->assertTrue( $notice->should_show() );
	}

	// ---- maybe_show ----------------------------------------------------------

	public function test_maybe_show_outputs_mount_div_when_eligible(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice();

		ob_start();
		$notice->maybe_show();
		$this->assertStringContainsString( '<div id="wcpay-one-and-done-notice">', ob_get_clean() );
	}

	public function test_maybe_show_records_the_legacy_impression_marker(): void {
		$this->create_wcpay_live_orders( 1, 8 );
		$notice = $this->make_notice();

		ob_start();
		try {
			$notice->maybe_show();
		} finally {
			ob_end_clean();
		}

		$this->assertSame( '1', get_user_meta( $this->admin_user_id, 'wcpay_one_and_done_notice_shown', true ) );
	}

	// ---- hide_notice / snooze_notice / handle_cta ----------------------------

	public function test_hide_notice_writes_dismissed_meta_and_redirects(): void {
		$_GET['wcpay-hide-one-and-done-notice']   = '1';
		$_GET['_wcpay_one_and_done_notice_nonce'] = wp_create_nonce( 'wcpay_hide_one_and_done_notice_nonce' );

		$this->assert_handler_redirects( fn() => $this->make_notice()->hide_notice() );

		$this->assertNotEmpty( get_user_meta( $this->admin_user_id, 'wcpay_one_and_done_notice_dismissed_at', true ) );

		unset( $_GET['wcpay-hide-one-and-done-notice'], $_GET['_wcpay_one_and_done_notice_nonce'] );
	}

	public function test_snooze_notice_writes_snoozed_meta_and_redirects(): void {
		$_GET['wcpay-snooze-one-and-done-notice']        = '1';
		$_GET['_wcpay_snooze_one_and_done_notice_nonce'] = wp_create_nonce( 'wcpay_snooze_one_and_done_notice_nonce' );

		$this->assert_handler_redirects( fn() => $this->make_notice()->snooze_notice() );

		$this->assertNotEmpty( get_user_meta( $this->admin_user_id, 'wcpay_one_and_done_notice_snoozed_at', true ) );

		unset( $_GET['wcpay-snooze-one-and-done-notice'], $_GET['_wcpay_snooze_one_and_done_notice_nonce'] );
	}

	public function test_handle_cta_redirects_to_marketing_and_suppresses_notice(): void {
		$_GET['wcpay-one-and-done-cta']        = '1';
		$_GET['_wcpay_one_and_done_cta_nonce'] = wp_create_nonce( 'wcpay_one_and_done_cta_nonce' );

		$captured_url       = null;
		$redirect_intercept = function ( $location ) use ( &$captured_url ) {
			$captured_url = $location;
			throw new \Exception( 'redirect' );
		};
		add_filter( 'wp_redirect', $redirect_intercept );
		try {
			$this->make_notice()->handle_cta();
		} catch ( \Exception $e ) {
			$this->assertSame( 'redirect', $e->getMessage() );
		}
		remove_filter( 'wp_redirect', $redirect_intercept );

		$this->assertStringContainsString( 'page=wc-admin', $captured_url );
		$this->assertStringContainsString( 'path=/marketing', $captured_url );
		$this->assertNotEmpty( get_user_meta( $this->admin_user_id, 'wcpay_one_and_done_notice_dismissed_at', true ) );

		unset( $_GET['wcpay-one-and-done-cta'], $_GET['_wcpay_one_and_done_cta_nonce'] );
	}

	// ---- invalidate_cache_on_order -------------------------------------------

	public function test_invalidate_cache_drops_transient_for_live_wcpay_order(): void {
		$order_id = $this->create_wcpay_order( Order_Mode::PRODUCTION );
		set_transient( 'wcpay_one_and_done_eligible', '1', HOUR_IN_SECONDS );
		$this->assertSame( '1', get_transient( 'wcpay_one_and_done_eligible' ) );

		$this->make_notice()->invalidate_cache_on_order( $order_id );

		$this->assertFalse( get_transient( 'wcpay_one_and_done_eligible' ) );
	}

	public function test_invalidate_cache_ignores_test_mode_wcpay_orders(): void {
		$order_id = $this->create_wcpay_order( Order_Mode::TEST );
		set_transient( 'wcpay_one_and_done_eligible', '1', HOUR_IN_SECONDS );
		$this->assertSame( '1', get_transient( 'wcpay_one_and_done_eligible' ) );

		$this->make_notice()->invalidate_cache_on_order( $order_id );

		$this->assertSame( '1', get_transient( 'wcpay_one_and_done_eligible' ) );
	}

	public function test_invalidate_cache_drops_transient_for_non_wcpay_orders(): void {
		// Non-WCPay orders count toward the "one real-customer order" predicate,
		// so they must invalidate the cache.
		$order_id = $this->create_order_with_payment_method( 'cheque' );
		set_transient( 'wcpay_one_and_done_eligible', '1', HOUR_IN_SECONDS );
		$this->assertSame( '1', get_transient( 'wcpay_one_and_done_eligible' ) );

		$this->make_notice()->invalidate_cache_on_order( $order_id );

		$this->assertFalse( get_transient( 'wcpay_one_and_done_eligible' ) );
	}

	// ---- init_hooks / init_global_hooks --------------------------------------

	public function test_init_global_hooks_registers_order_completion_listeners(): void {
		$notice = $this->make_notice();

		$notice->init_global_hooks();

		$this->assertNotFalse( has_action( 'woocommerce_payment_complete', [ $notice, 'invalidate_cache_on_order' ] ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_status_completed', [ $notice, 'invalidate_cache_on_order' ] ) );
		$this->assertNotFalse( has_action( 'woocommerce_order_status_processing', [ $notice, 'invalidate_cache_on_order' ] ) );

		remove_action( 'woocommerce_payment_complete', [ $notice, 'invalidate_cache_on_order' ] );
		remove_action( 'woocommerce_order_status_completed', [ $notice, 'invalidate_cache_on_order' ] );
		remove_action( 'woocommerce_order_status_processing', [ $notice, 'invalidate_cache_on_order' ] );
	}

	public function test_init_hooks_does_not_register_order_completion_listeners(): void {
		// Guards against regressing the global/admin hook split. Order-completion
		// hooks must be registered by init_global_hooks(), not init_hooks().
		$notice = $this->make_notice();

		$notice->init_hooks();

		$this->assertFalse( has_action( 'woocommerce_payment_complete', [ $notice, 'invalidate_cache_on_order' ] ) );
		$this->assertFalse( has_action( 'woocommerce_order_status_completed', [ $notice, 'invalidate_cache_on_order' ] ) );
		$this->assertFalse( has_action( 'woocommerce_order_status_processing', [ $notice, 'invalidate_cache_on_order' ] ) );

		remove_action( 'admin_init', [ $notice, 'hide_notice' ] );
		remove_action( 'admin_init', [ $notice, 'snooze_notice' ] );
		remove_action( 'admin_init', [ $notice, 'handle_cta' ] );
		remove_action( 'admin_enqueue_scripts', [ $notice, 'register_script' ], 9 );
		remove_action( 'admin_enqueue_scripts', [ $notice, 'enqueue_script' ] );
	}

	public function test_init_hooks_registers_sections_hook_on_wc_settings(): void {
		$_GET['page'] = 'wc-settings';
		$_GET['tab']  = 'general';
		$notice       = $this->make_notice();

		$notice->init_hooks();

		$this->assertNotFalse( has_action( 'woocommerce_sections_general', [ $notice, 'maybe_show' ] ) );

		remove_action( 'woocommerce_sections_general', [ $notice, 'maybe_show' ] );
		remove_action( 'admin_init', [ $notice, 'hide_notice' ] );
		remove_action( 'admin_init', [ $notice, 'snooze_notice' ] );
		remove_action( 'admin_init', [ $notice, 'handle_cta' ] );
		remove_action( 'admin_enqueue_scripts', [ $notice, 'register_script' ], 9 );
		remove_action( 'admin_enqueue_scripts', [ $notice, 'enqueue_script' ] );
		unset( $_GET['page'], $_GET['tab'] );
	}

	// ---- Helpers --------------------------------------------------------------

	/**
	 * Builds a notice instance with mocked gateway/account. Defaults satisfy
	 * every eligibility branch except the order-history ones, which are driven
	 * by persisted WooCommerce orders in the test body.
	 *
	 * @param bool $is_connected     Whether the gateway reports as connected.
	 * @param bool $is_account_valid Whether the Stripe account reports as valid.
	 * @param bool $is_test_drive    Whether the account is a test-drive account.
	 * @param bool $payments_enabled Whether payments are enabled on the account.
	 * @param bool $is_live          Whether the account is live.
	 * @return WC_Payments_One_And_Done_Notice
	 */
	private function make_notice(
		bool $is_connected = true,
		bool $is_account_valid = true,
		bool $is_test_drive = false,
		bool $payments_enabled = true,
		bool $is_live = true
	): WC_Payments_One_And_Done_Notice {
		$mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_gateway->method( 'is_connected' )->willReturn( $is_connected );

		$mock_account = $this->getMockBuilder( WC_Payments_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_account->method( 'is_stripe_account_valid' )->willReturn( $is_account_valid );
		$mock_account->method( 'get_account_status_data' )->willReturn(
			[
				'testDrive'       => $is_test_drive,
				'paymentsEnabled' => $payments_enabled,
			]
		);
		$mock_account->method( 'get_is_live' )->willReturn( $is_live );

		return new WC_Payments_One_And_Done_Notice( $mock_gateway, $mock_account );
	}

	/**
	 * Creates $count completed live-mode WooPayments orders, the first of
	 * which is exactly $first_order_age_days old.
	 *
	 * @param int $count                Number of orders to create.
	 * @param int $first_order_age_days Age (days) of the oldest order.
	 * @return void
	 */
	private function create_wcpay_live_orders( int $count, int $first_order_age_days ): void {
		for ( $i = 0; $i < $count; $i++ ) {
			$order = new WC_Order();
			$order->set_payment_method( 'woocommerce_payments' );
			$order->set_status( 'completed' );
			$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
			// Stagger ages so the first (oldest) order is exactly $first_order_age_days old.
			$order->set_date_created( time() - ( $first_order_age_days - $i ) * DAY_IN_SECONDS );
			$order->save();
			$this->created_orders[] = $order;
		}
	}

	/**
	 * Creates a single completed WooPayments order in the requested mode.
	 *
	 * @param string $mode Order_Mode constant value.
	 * @return int Order ID.
	 */
	private function create_wcpay_order( string $mode ): int {
		$order = new WC_Order();
		$order->set_payment_method( 'woocommerce_payments' );
		$order->set_status( 'completed' );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, $mode );
		$order->save();
		$this->created_orders[] = $order;
		return $order->get_id();
	}

	/**
	 * Creates a single completed order paid via a non-WooPayments gateway.
	 *
	 * @param string $payment_method Gateway slug.
	 * @return int Order ID.
	 */
	private function create_order_with_payment_method( string $payment_method ): int {
		$order = new WC_Order();
		$order->set_payment_method( $payment_method );
		$order->set_status( 'completed' );
		$order->save();
		$this->created_orders[] = $order;
		return $order->get_id();
	}

	/**
	 * Runs a handler under a wp_redirect intercept and asserts the handler tried to redirect.
	 *
	 * @param callable $invoke The handler invocation.
	 * @return void
	 */
	private function assert_handler_redirects( callable $invoke ): void {
		$redirected = false;
		$intercept  = function () use ( &$redirected ) {
			$redirected = true;
			throw new \Exception( 'redirect' );
		};
		add_filter( 'wp_redirect', $intercept );
		try {
			$invoke();
		} catch ( \Exception $e ) {
			// The intercept throws to stop the handler before exit(); anything else is a real failure.
			$this->assertSame( 'redirect', $e->getMessage() );
		}
		remove_filter( 'wp_redirect', $intercept );

		$this->assertTrue( $redirected, 'Expected wp_safe_redirect() to be called.' );
	}
}
