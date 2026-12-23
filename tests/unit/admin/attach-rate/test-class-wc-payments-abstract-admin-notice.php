<?php
/**
 * Class WC_Payments_Abstract_Admin_Notice_Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Abstract_Admin_Notice unit tests.
 *
 * The slug for the inline fixture is `'fixture'`. Tests assert against literal
 * derived strings (e.g. `'wcpay_fixture_notice_dismissed'`) so the slug-to-key
 * mapping is verified end-to-end without an explicit derivation test.
 */
class WC_Payments_Abstract_Admin_Notice_Test extends WCPAY_UnitTestCase {

	/** @var WC_Payments_Abstract_Admin_Notice */
	private $notice;

	/** @var int */
	private $admin_user_id;

	public function set_up(): void {
		parent::set_up();
		$this->admin_user_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin_user_id );
		$this->notice = $this->make_fixture();
	}

	public function tear_down(): void {
		delete_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_dismissed' );
		delete_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_snoozed' );
		delete_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_shown' );
		delete_transient( 'wcpay_fixture_eligible' );
		parent::tear_down();
	}

	// ---- Slug-derived naming -------------------------------------------------

	public function test_multi_word_slug_derives_kebab_and_camel_correctly(): void {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$account = $this->createMock( WC_Payments_Account::class );
		$multi   = new class( $gateway, $account ) extends WC_Payments_Abstract_Admin_Notice {
			/** @return string */
			protected function get_slug(): string {
				return 'multi_word_thing';
			}
			/** @return bool */
			protected function compute_eligibility(): bool {
				return true;
			}
			/** @return void */
			public function handle_cta(): void {}
			/** @return string */
			public function expose_mount_div_id(): string {
				return $this->naming()->mount_div_id();
			}
			/** @return string */
			public function expose_localize_var(): string {
				return $this->naming()->localize_var_name();
			}
		};

		$this->assertSame( 'wcpay-multi-word-thing-notice', $multi->expose_mount_div_id() );
		$this->assertSame( 'wcpayMultiWordThingNoticeSettings', $multi->expose_localize_var() );
	}

	// ---- should_show ---------------------------------------------------------

	public function test_should_show_returns_true_when_eligible(): void {
		$this->assertTrue( $this->notice->should_show() );
	}

	public function test_should_show_returns_false_when_user_lacks_capability(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );
		$this->assertFalse( $this->notice->should_show() );
	}

	public function test_should_show_returns_false_when_dismissed(): void {
		update_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_dismissed', time() );
		$this->assertFalse( $this->notice->should_show() );
	}

	public function test_should_show_returns_false_within_snooze_window(): void {
		update_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_snoozed', time() );
		$this->assertFalse( $this->notice->should_show() );
	}

	public function test_should_show_returns_true_after_snooze_window_expires(): void {
		update_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_snoozed', time() - 8 * DAY_IN_SECONDS );
		$this->assertTrue( $this->notice->should_show() );
	}

	public function test_should_show_ignores_snooze_when_notice_opts_out(): void {
		$this->notice->allow_snooze = false;
		update_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_snoozed', time() );
		$this->assertTrue( $this->notice->should_show() );
	}

	public function test_should_show_memoizes_compute_within_request(): void {
		$this->assertTrue( $this->notice->should_show() );

		// Drop the eligibility transient and flip the predicate so only the memo can keep the answer.
		delete_transient( 'wcpay_fixture_eligible' );
		$this->notice->eligibility = false;

		$this->assertTrue( $this->notice->should_show() );
		$this->assertSame( 1, $this->notice->compute_calls );
	}

	// ---- Eligibility transient cache -----------------------------------------

	public function test_eligibility_transient_caches_across_instances(): void {
		$this->notice->should_show();
		$this->assertSame( '1', get_transient( 'wcpay_fixture_eligible' ) );

		// Fresh instance with the predicate flipped — cached '1' wins.
		$other              = $this->make_fixture();
		$other->eligibility = false;
		$this->assertTrue( $other->should_show() );
		$this->assertSame( 0, $other->compute_calls, 'compute_eligibility() must not run when the transient is populated.' );
	}

	// ---- maybe_show ----------------------------------------------------------

	public function test_maybe_show_outputs_mount_div_when_eligible(): void {
		ob_start();
		$this->notice->maybe_show();
		$this->assertSame( '<div id="wcpay-fixture-notice"></div>', ob_get_clean() );
	}

	public function test_maybe_show_emits_nothing_when_ineligible(): void {
		update_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_dismissed', time() );

		ob_start();
		$this->notice->maybe_show();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_maybe_show_records_impression_once_per_user(): void {
		$impressions = 0;
		$record      = static function ( string $event ) use ( &$impressions ): void {
			if ( 'wcpay_fixture_notice_shown' === $event ) {
				++$impressions;
			}
		};

		ob_start();
		try {
			$this->make_fixture( $record )->maybe_show();
			$first_view_impressions = $impressions;

			$this->make_fixture( $record )->maybe_show();
		} finally {
			ob_end_clean();
		}

		$this->assertSame( [ 1, 1 ], [ $first_view_impressions, $impressions ] );
		$this->assertNotEmpty( get_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_shown', true ) );
	}

	// ---- hide_notice ---------------------------------------------------------

	public function test_hide_notice_writes_dismissed_meta_and_redirects(): void {
		$_GET['wcpay-hide-fixture-notice']   = '1';
		$_GET['_wcpay_fixture_notice_nonce'] = wp_create_nonce( 'wcpay_hide_fixture_notice_nonce' );

		$this->assert_handler_redirects( fn() => $this->notice->hide_notice() );

		$this->assertNotEmpty( get_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_dismissed', true ) );
		unset( $_GET['wcpay-hide-fixture-notice'], $_GET['_wcpay_fixture_notice_nonce'] );
	}

	public function test_hide_notice_bails_without_marker_query_arg(): void {
		$this->notice->hide_notice();
		$this->assertSame( '', get_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_dismissed', true ) );
	}

	public function test_hide_notice_bails_on_bad_nonce(): void {
		$_GET['wcpay-hide-fixture-notice']   = '1';
		$_GET['_wcpay_fixture_notice_nonce'] = 'not-a-valid-nonce';

		$this->notice->hide_notice();

		$this->assertSame( '', get_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_dismissed', true ) );
		unset( $_GET['wcpay-hide-fixture-notice'], $_GET['_wcpay_fixture_notice_nonce'] );
	}

	public function test_hide_notice_bails_without_capability(): void {
		$subscriber = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber );

		$_GET['wcpay-hide-fixture-notice']   = '1';
		$_GET['_wcpay_fixture_notice_nonce'] = wp_create_nonce( 'wcpay_hide_fixture_notice_nonce' );

		$this->notice->hide_notice();

		$this->assertSame( '', get_user_meta( $subscriber, 'wcpay_fixture_notice_dismissed', true ) );
		unset( $_GET['wcpay-hide-fixture-notice'], $_GET['_wcpay_fixture_notice_nonce'] );
	}

	// ---- snooze_notice -------------------------------------------------------

	public function test_snooze_notice_writes_snoozed_meta_and_redirects(): void {
		$_GET['wcpay-snooze-fixture-notice']        = '1';
		$_GET['_wcpay_snooze_fixture_notice_nonce'] = wp_create_nonce( 'wcpay_snooze_fixture_notice_nonce' );

		$this->assert_handler_redirects( fn() => $this->notice->snooze_notice() );

		$this->assertNotEmpty( get_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_snoozed', true ) );
		unset( $_GET['wcpay-snooze-fixture-notice'], $_GET['_wcpay_snooze_fixture_notice_nonce'] );
	}

	public function test_snooze_notice_is_no_op_when_notice_opts_out(): void {
		$this->notice->allow_snooze                 = false;
		$_GET['wcpay-snooze-fixture-notice']        = '1';
		$_GET['_wcpay_snooze_fixture_notice_nonce'] = wp_create_nonce( 'wcpay_snooze_fixture_notice_nonce' );

		$this->notice->snooze_notice();

		$this->assertSame( '', get_user_meta( $this->admin_user_id, 'wcpay_fixture_notice_snoozed', true ) );
		unset( $_GET['wcpay-snooze-fixture-notice'], $_GET['_wcpay_snooze_fixture_notice_nonce'] );
	}

	// ---- init_hooks / init_global_hooks --------------------------------------

	public function test_init_hooks_registers_admin_init_and_enqueue_handlers(): void {
		$this->notice->init_hooks();

		$this->assertNotFalse( has_action( 'admin_init', [ $this->notice, 'hide_notice' ] ) );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->notice, 'snooze_notice' ] ) );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->notice, 'handle_cta' ] ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', [ $this->notice, 'register_script' ] ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', [ $this->notice, 'enqueue_script' ] ) );

		$this->cleanup_admin_init_hooks( $this->notice );
	}

	public function test_init_hooks_skips_snooze_for_notices_that_opt_out(): void {
		$this->notice->allow_snooze = false;
		$this->notice->init_hooks();

		$this->assertFalse( has_action( 'admin_init', [ $this->notice, 'snooze_notice' ] ) );

		$this->cleanup_admin_init_hooks( $this->notice );
	}

	public function test_init_hooks_registers_sections_hook_on_wc_settings(): void {
		$_GET['page'] = 'wc-settings';
		$_GET['tab']  = 'checkout';

		$this->notice->init_hooks();

		$this->assertNotFalse( has_action( 'woocommerce_sections_checkout', [ $this->notice, 'maybe_show' ] ) );

		remove_action( 'woocommerce_sections_checkout', [ $this->notice, 'maybe_show' ] );
		$this->cleanup_admin_init_hooks( $this->notice );
		unset( $_GET['page'], $_GET['tab'] );
	}

	// ---- Helpers --------------------------------------------------------------

	/**
	 * Returns a fresh anonymous-class fixture with `eligibility`, `compute_calls`,
	 * and `allow_snooze` knobs the tests mutate. Slug is `'fixture'` so every
	 * derived key follows the predictable `wcpay_fixture_*` shape.
	 *
	 * @param Closure|null $observe Optional observer for outgoing Tracks events.
	 * @return WC_Payments_Abstract_Admin_Notice
	 */
	private function make_fixture( ?Closure $observe = null ): WC_Payments_Abstract_Admin_Notice {
		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$account = $this->createMock( WC_Payments_Account::class );
		$fixture = new class( $gateway, $account ) extends WC_Payments_Abstract_Admin_Notice {
			/** @var bool */
			public $eligibility = true;

			/** @var int */
			public $compute_calls = 0;

			/** @var bool */
			public $allow_snooze = true;

			/** @var Closure|null */
			public $observe_tracks_event;

			/**
			 * Capture attempts at the Tracks boundary. WooCommerce skips delivery for test users.
			 *
			 * @param string $event The event name.
			 * @param array  $properties The event properties.
			 */
			protected function record_tracks_event( string $event, array $properties = [] ): void {
				if ( null !== $this->observe_tracks_event ) {
					( $this->observe_tracks_event )( $event );
				}
				parent::record_tracks_event( $event, $properties );
			}

			/** @return string */
			protected function get_slug(): string {
				return 'fixture';
			}

			/** @return bool */
			protected function compute_eligibility(): bool {
				++$this->compute_calls;
				return $this->eligibility;
			}

			/** @return bool */
			protected function supports_snooze(): bool {
				return $this->allow_snooze;
			}

			/** @return void */
			public function handle_cta(): void {}
		};

		$fixture->observe_tracks_event = $observe;
		return $fixture;
	}

	/** @return void */
	private function cleanup_admin_init_hooks( WC_Payments_Abstract_Admin_Notice $notice ): void {
		remove_action( 'admin_init', [ $notice, 'hide_notice' ] );
		remove_action( 'admin_init', [ $notice, 'snooze_notice' ] );
		remove_action( 'admin_init', [ $notice, 'handle_cta' ] );
		remove_action( 'admin_enqueue_scripts', [ $notice, 'register_script' ], 9 );
		remove_action( 'admin_enqueue_scripts', [ $notice, 'enqueue_script' ] );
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
