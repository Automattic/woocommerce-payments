<?php
/**
 * Class WC_Payments_Admin_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Database_Cache;
use Automattic\Jetpack\Constants;

/**
 * WC_Payments_Admin unit tests.
 */
class WC_Payments_Admin_Test extends WCPAY_UnitTestCase {

	private const ADMIN_GLOBALS = [
		'current_screen' => true,
		'menu'           => true,
		'submenu'        => true,
		'taxnow'         => true,
		'theorder'       => true,
		'typenow'        => true,
	];

	private const SCREEN_ID = 'woocommerce_page_wc-settings';

	/**
	 * A gateway ID WooPayments registers, so WooCommerce's exact lookup resolves it.
	 */
	const REGISTERED_GATEWAY_ID = 'woocommerce_payments';

	/**
	 * The Apple Pay express checkout payment method name, which no gateway is registered under.
	 */
	const APPLE_PAY_EXPRESS_CHECKOUT_GATEWAY_ID = 'woocommerce_payments_express_checkout_applePay';

	/**
	 * The Google Pay express checkout payment method name, which no gateway is registered under.
	 */
	const GOOGLE_PAY_EXPRESS_CHECKOUT_GATEWAY_ID = 'woocommerce_payments_express_checkout_googlePay';

	/**
	 * The HPOS order edit screen, where the order actions script is enqueued.
	 */
	const ORDER_EDIT_SCREEN_ID   = 'woocommerce_page_wc-orders';
	const SETTINGS_SCREEN_HANDLE = 'wcpay-settings-screen-test';
	const TEST_PUBLISHABLE_KEY   = 'pk_test_settings_screen';
	const TEST_STRIPE_ACCOUNT_ID = 'acct_test_settings_screen';

	/**
	 * An order paid in US dollars on an account that settles in Hong Kong dollars, which WooCommerce also shows as "$".
	 */
	const ORDER_CURRENCY      = 'USD';
	const SETTLEMENT_CURRENCY = 'HKD';
	const FEE                 = 167.73;

	const ZERO_DECIMAL_SETTLEMENT_CURRENCY = 'JPY';
	const ZERO_DECIMAL_FEE                 = 160;

	const CODE_AS_SYMBOL_CURRENCY = 'CHF';
	const MARKUP_CURRENCY         = '<a href="https://example.com">X</a>';

	/**
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_account;

	/**
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_gateway;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock Onboarding Service.
	 *
	 * @var WC_Payments_Onboarding_Service|MockObject;
	 */
	private $mock_onboarding_service;

	/**
	 * Mock Order Service.
	 *
	 * @var WC_Payments_Order_Service|MockObject;
	 */
	private $mock_order_service;

	/**
	 * Mock Fraud Service.
	 *
	 * @var WC_Payments_Fraud_Service|MockObject;
	 */
	private $mock_fraud_service;

	/**
	 * Mock PM Promotions Service.
	 *
	 * @var WC_Payments_PM_Promotions_Service|MockObject;
	 */
	private $mock_pm_promotions_service;

	/**
	 * Mock database cache.
	 *
	 * @var Database_Cache|MockObject;
	 */
	private $mock_database_cache;

	/**
	 * @var array
	 */
	private $previous_admin_globals;

	/**
	 * @var ReflectionProperty
	 */
	private $screen_registry;

	/**
	 * @var array
	 */
	private $previous_screen_entry;

	/**
	 * @var WC_Payments_Admin
	 */
	private $payments_admin;

	public function set_up() {
		$this->previous_admin_globals = array_intersect_key( $GLOBALS, self::ADMIN_GLOBALS );
		parent::set_up();

		if ( ! class_exists( WP_Screen::class ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		}

		$this->screen_registry = new ReflectionProperty( WP_Screen::class, '_registry' );
		$this->screen_registry->setAccessible( true );
		$registry                    = $this->screen_registry->getValue();
		$this->previous_screen_entry = array_intersect_key( $registry, [ self::SCREEN_ID => true ] );
		// WP_Screen::get() can reinitialize an inactive screen with matching ID.
		unset( $registry[ self::SCREEN_ID ] );
		$this->screen_registry->setValue( null, $registry );

		$screen = WP_Screen::get( self::SCREEN_ID );

		unset( $GLOBALS['theorder'] );
		$GLOBALS['menu']           = null;
		$GLOBALS['submenu']        = null;
		$GLOBALS['current_screen'] = $screen;
		$GLOBALS['typenow']        = $screen->post_type;
		$GLOBALS['taxnow']         = $screen->taxonomy;

		if ( ! did_action( 'current_screen' ) ) {
			do_action( 'current_screen', $GLOBALS['current_screen'] );
		}

		$this->mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_account = $this->getMockBuilder( WC_Payments_Account::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_onboarding_service = $this->getMockBuilder( WC_Payments_Onboarding_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_fraud_service = $this->getMockBuilder( WC_Payments_Fraud_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_pm_promotions_service = $this->getMockBuilder( WC_Payments_PM_Promotions_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_database_cache = $this->getMockBuilder( Database_Cache::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_account->method( 'get_capital' )->willReturn(
			[
				'loans'              => [],
				'has_active_loan'    => false,
				'has_previous_loans' => false,
			]
		);

		$this->payments_admin = new WC_Payments_Admin(
			$this->mock_api_client,
			$this->mock_gateway,
			$this->mock_account,
			$this->mock_onboarding_service,
			$this->mock_order_service,
			$this->mock_pm_promotions_service,
			$this->mock_fraud_service,
			$this->mock_database_cache
		);
	}

	public function tear_down() {
		try {
			parent::tear_down();
		} finally {
			if ( $this->screen_registry ) {
				$registry = $this->screen_registry->getValue();
				unset( $registry[ self::SCREEN_ID ] );
				$this->screen_registry->setValue( null, $registry + $this->previous_screen_entry );
			}

			foreach ( self::ADMIN_GLOBALS as $name => $unused ) {
				if ( array_key_exists( $name, $this->previous_admin_globals ) ) {
					$GLOBALS[ $name ] = $this->previous_admin_globals[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
		}
	}

	public function test_it_does_not_render_settings_badge(): void {
		global $submenu;

		$this->mock_current_user_is_admin();

		// Make sure we render the menu with submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $submenu['wc-admin&path=/payments/overview'], 0, 2 );
		$settings_item_name = $item_names_by_urls[ WC_Payments_Admin_Settings::get_settings_url() ];

		$this->assertEquals( 'Settings', $settings_item_name );
	}

	public function test_it_does_not_render_payments_badge_if_stripe_is_connected() {
		global $menu;
		$this->mock_current_user_is_admin();

		// Make sure we render the menu with submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $menu, 0, 2 );
		$this->assertEquals( 'Payments', $item_names_by_urls['wc-admin&path=/payments/overview'] );
		$this->assertArrayNotHasKey( 'wc-admin&path=/payments/connect', $item_names_by_urls );
	}

	public function test_it_renders_payments_badge_if_activation_date_is_older_than_3_days_and_stripe_is_not_connected() {
		global $menu;
		$this->mock_current_user_is_admin();

		// Make sure we render the menu without submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( false );
		update_option( 'wcpay_activation_timestamp', time() - ( 3 * DAY_IN_SECONDS ) );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $menu, 0, 2 );
		$this->assertEquals( 'Payments' . WC_Payments_Admin::MENU_NOTIFICATION_BADGE, $item_names_by_urls['wc-admin&path=/payments/connect'] );
		$this->assertArrayNotHasKey( 'wc-admin&path=/payments/overview', $item_names_by_urls );
	}

	public function test_it_does_not_render_payments_badge_if_activation_date_is_less_than_3_days() {
		global $menu;
		$this->mock_current_user_is_admin();

		// Make sure we render the menu without submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( false );
		update_option( 'wcpay_menu_badge_hidden', 'no' );
		update_option( 'wcpay_activation_timestamp', time() - ( DAY_IN_SECONDS * 2 ) );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $menu, 0, 2 );
		$this->assertEquals( 'Payments', $item_names_by_urls['wc-admin&path=/payments/connect'] );
		$this->assertArrayNotHasKey( 'wc-admin&path=/payments/overview', $item_names_by_urls );
	}

	/**
	 * @dataProvider data_rejected_or_under_review_menu
	 */
	public function test_rejected_or_under_review_account_registers_limited_menu( bool $is_rejected, bool $is_under_review ) {
		global $submenu;

		add_filter(
			'pre_option_' . WC_Payments_Features::REPORTS_AREA_FLAG_NAME,
			function () {
				return '1';
			}
		);

		$this->mock_current_user_is_admin();

		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->mock_account->method( 'is_account_rejected' )->willReturn( $is_rejected );
		$this->mock_account->method( 'is_account_under_review' )->willReturn( $is_under_review );

		try {
			$this->payments_admin->add_payments_menu();

			$item_names_by_urls = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );

			// These pages should be registered for rejected/under-review accounts.
			$this->assertArrayHasKey( 'wc-admin&path=/payments/overview', $item_names_by_urls );
			$this->assertArrayHasKey( 'wc-admin&path=/payments/transactions', $item_names_by_urls );
			$this->assertArrayHasKey( 'wc-admin&path=/payments/disputes', $item_names_by_urls );

			// These pages should NOT be registered.
			$this->assertArrayNotHasKey( 'wc-admin&path=/payments/deposits', $item_names_by_urls );
			$this->assertArrayNotHasKey( 'wc-admin&path=/payments/reports', $item_names_by_urls );
			$this->assertArrayNotHasKey( 'wc-admin&path=/payments/settings/regular', $item_names_by_urls );
			$this->assertArrayNotHasKey( 'wc-admin&path=/payments/documents', $item_names_by_urls );
		} finally {
			remove_all_filters( 'pre_option_' . WC_Payments_Features::REPORTS_AREA_FLAG_NAME );
		}
	}

	public function data_rejected_or_under_review_menu(): array {
		return [
			'rejected account'     => [ true, false ],
			'under review account' => [ false, true ],
		];
	}

	public function test_reports_menu_item_is_hidden_when_feature_flag_is_disabled() {
		global $submenu;

		$this->mock_current_user_is_admin();

		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );

		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );

		$this->assertArrayNotHasKey( 'wc-admin&path=/payments/reports', $item_names_by_urls );
	}

	public function test_reports_route_redirects_when_feature_flag_is_enabled_but_account_is_invalid() {
		$flag_hook      = 'pre_option_' . WC_Payments_Features::REPORTS_AREA_FLAG_NAME;
		$enable_reports = static function () {
			return '1';
		};

		$this->mock_current_user_is_admin();

		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( false );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );

		add_filter( $flag_hook, $enable_reports );
		try {
			$this->payments_admin->add_payments_menu();

			$this->mock_account
				->expects( $this->once() )
				->method( 'redirect_to_onboarding_welcome_page' );

			$redirected = $this->run_child_page_redirect(
				[
					'page' => 'wc-admin',
					'path' => '/payments/reports',
				]
			);
			$this->assertTrue( $redirected );
		} finally {
			remove_filter( $flag_hook, $enable_reports );
		}
	}

	public function test_reports_menu_item_is_visible_when_feature_flag_is_enabled() {
		global $submenu;

		$flag_hook      = 'pre_option_' . WC_Payments_Features::REPORTS_AREA_FLAG_NAME;
		$enable_reports = static function () {
			return '1';
		};

		$this->mock_current_user_is_admin();

		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );

		add_filter( $flag_hook, $enable_reports );
		try {
			$this->payments_admin->add_payments_menu();

			$item_names_by_urls = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );

			$this->assertArrayHasKey( 'wc-admin&path=/payments/reports', $item_names_by_urls );
		} finally {
			remove_filter( $flag_hook, $enable_reports );
		}
	}

	private function mock_current_user_is_admin() {
		$admin_user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_user );
	}

	/**
	 * @dataProvider data_maybe_redirect_from_payments_admin_child_pages
	 */
	public function test_maybe_redirect_from_payments_admin_child_pages( $expected_times_redirect_called, $has_working_jetpack_connection, $is_stripe_account_valid, $get_params ) {
		$this->mock_current_user_is_admin();
		$this->payments_admin->add_payments_menu();

		$this->mock_account
			->method( 'has_working_jetpack_connection' )
			->willReturn( $has_working_jetpack_connection );

		$this->mock_account
			->method( 'is_stripe_account_valid' )
			->willReturn( $is_stripe_account_valid );

		$this->mock_account
			->expects( $this->exactly( $expected_times_redirect_called ) )
			->method( 'redirect_to_onboarding_welcome_page' );

		$this->run_child_page_redirect( $get_params );
	}

	/**
	 * Runs the merchant child-page redirect with the case query.
	 *
	 * @param array $query Merchant admin request query.
	 * @return bool Whether the request redirected.
	 */
	private function run_child_page_redirect( array $query ): bool {
		$previous_get = array_intersect_key( $GLOBALS, [ '_GET' => true ] );
		$_GET         = $query;

		try {
			return $this->payments_admin->maybe_redirect_from_payments_admin_child_pages();
		} finally {
			if ( array_key_exists( '_GET', $previous_get ) ) {
				$_GET = $previous_get['_GET'];
			} else {
				unset( $_GET );
			}
		}
	}

	/**
	 * Data provider for test_maybe_redirect_from_payments_admin_child_pages
	 */
	public function data_maybe_redirect_from_payments_admin_child_pages() {
		return [
			'no_get_params'        => [
				0,
				false,
				false,
				[],
			],
			'empty_page_param'     => [
				0,
				false,
				false,
				[
					'path' => '/payments/overview',
				],
			],
			'incorrect_page_param' => [
				0,
				false,
				false,
				[
					'page' => 'wc-settings',
					'path' => '/payments/overview',
				],
			],
			'empty_path_param'     => [
				0,
				false,
				false,
				[
					'page' => 'wc-admin',
				],
			],
			'incorrect_path_param' => [
				0,
				false,
				false,
				[
					'page' => 'wc-admin',
					'path' => '/payments/does-not-exist',
				],
			],
			'working Jetpack connection - invalid Stripe account' => [
				1,
				true,
				false,
				[
					'page' => 'wc-admin',
					'path' => '/payments/payouts',
				],
			],
			'not working Jetpack connection - valid Stripe account' => [
				1,
				false,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/payouts',
				],
			],
			'working Jetpack connection - valid Stripe account' => [
				0,
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/transactions',
				],
			],
		];
	}

	/**
	 * Tests WC_Payments_Admin::add_disputes_notification_badge()
	 */
	public function test_disputes_notification_badge_display() {
		global $submenu;

		// Mock the database cache returning a set of disputes.
		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'needs_response'         => 1,
					'warning_needs_response' => 3,
					'won'                    => 2,
					'lost'                   => 10,
				]
			);

		$this->mock_current_user_is_admin();

		// Make sure we render the menu with submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );
		$dispute_query_args = [
			'page'   => 'wc-admin',
			'path'   => '%2Fpayments%2Fdisputes',
			'filter' => 'awaiting_response',
		];

		$dispute_url = admin_url( add_query_arg( $dispute_query_args, 'admin.php' ) );

		// Assert the submenu includes a disputes item that links directly to the disputes screen with the awaiting_response filter.
		$this->assertArrayHasKey( $dispute_url, $item_names_by_urls );

		// The expected badge content should include 4 disputes needing a response.
		$expected_badge = sprintf( WC_Payments_Admin::UNRESOLVED_NOTIFICATION_BADGE_FORMAT, 4 );

		$this->assertSame( 'Disputes' . $expected_badge, $item_names_by_urls[ $dispute_url ] );
	}

	/**
	 * Tests WC_Payments_Admin::add_disputes_notification_badge()
	 */
	public function test_disputes_notification_badge_no_display() {
		global $submenu;

		// Mock the database cache returning a set of disputes.
		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'won'  => 1,
					'lost' => 3,
				]
			);

		$this->mock_current_user_is_admin();

		// Make sure we render the menu with submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );
		$dispute_menu_item  = $item_names_by_urls['wc-admin&path=/payments/disputes'];

		$this->assertEquals( 'Disputes', $dispute_menu_item );
	}

	/**
	 * Tests WC_Payments_Admin::add_transactions_notification_badge()
	 */
	public function test_transactions_notification_badge_display() {
		global $submenu;

		// Mock the manual capture setting as being enabled.
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_option' )
			->with( 'manual_capture' )
			->willReturn( 'yes' );

		// Mock the database cache returning authorizations summary.
		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'count'          => 3,
					'currency'       => 'usd',
					'total'          => 5400,
					'all_currencies' => [
						'eur',
						'usd',
					],
				]
			);

		$this->mock_current_user_is_admin();

		// Make sure we render the menu with submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );

		$transactions_url = 'wc-admin&path=/payments/transactions';

		// Assert the submenu includes a transactions item that links directly to the Transactions screen.
		$this->assertArrayHasKey( $transactions_url, $item_names_by_urls );

		// The expected badge content should include 3 uncaptured transactions.
		$expected_badge = sprintf( WC_Payments_Admin::UNRESOLVED_NOTIFICATION_BADGE_FORMAT, 3 );

		$this->assertSame( 'Transactions' . $expected_badge, $item_names_by_urls[ $transactions_url ] );
	}

	/**
	 * Tests WC_Payments_Admin::add_transactions_notification_badge()
	 */
	public function test_transactions_notification_badge_no_display() {
		global $submenu;

		// Mock the manual capture setting as being enabled.
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_option' )
			->with( 'manual_capture' )
			->willReturn( 'yes' );

		// Mock the database cache returning authorizations summary.
		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'count' => 0,
					'total' => 0,
				]
			);

		$this->mock_current_user_is_admin();

		// Make sure we render the menu with submenu items.
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'has_working_jetpack_connection' )->willReturn( true );
		$this->payments_admin->add_payments_menu();

		$item_names_by_urls     = wp_list_pluck( $submenu[ WC_Payments_Admin::PAYMENTS_SUBMENU_SLUG ], 0, 2 );
		$transactions_menu_item = $item_names_by_urls['wc-admin&path=/payments/transactions'];

		$this->assertSame( 'Transactions', $transactions_menu_item );
	}

	/**
	 * Data provider for test_enqueue_wc_payment_settings_spotlight.
	 *
	 * @return array
	 */
	public function provider_enqueue_wc_payment_settings_spotlight(): array {
		return [
			'wrong settings tab'              => [
				'page=wc-settings&tab=products',
				'9.9.2',
				false,
			],
			'payment method section'          => [
				'page=wc-settings&tab=checkout&section=woocommerce_payments',
				'9.9.2',
				false,
			],
			'top-level page with a spotlight' => [
				'page=wc-settings&tab=checkout',
				'9.9.2',
				true,
			],
			'unsupported WooCommerce version' => [
				'page=wc-settings&tab=checkout',
				'9.9.1',
				false,
			],
		];
	}

	/**
	 * @testdox The settings spotlight is enqueued only on the supported top-level Payments page.
	 * @dataProvider provider_enqueue_wc_payment_settings_spotlight
	 *
	 * @param string $request_query  Request parameters as a query string.
	 * @param string $wc_version    WooCommerce version.
	 * @param bool   $should_enqueue Whether the spotlight assets should be enqueued.
	 */
	public function test_enqueue_wc_payment_settings_spotlight( string $request_query, string $wc_version, bool $should_enqueue ) {
		$registry_names      = [
			'wp_scripts',
			'wp_styles',
			'wp_script_modules',
			'wp_interactivity',
		];
		$previous_registries = array_intersect_key( $GLOBALS, array_flip( $registry_names ) );
		$previous_request    = array_intersect_key( $GLOBALS, [ '_REQUEST' => true ] );
		$previous_version    = array_intersect_key( Constants::$set_constants, [ 'WC_VERSION' => true ] );
		$scripts             = null;

		try {
			foreach ( $registry_names as $name ) {
				unset( $GLOBALS[ $name ] );
			}
			parse_str( $request_query, $_REQUEST );
			Constants::set_constant( 'WC_VERSION', $wc_version );
			$this->mock_pm_promotions_service->method( 'get_visible_promotions' )->willReturn( [ [ 'type' => 'spotlight' ] ] );

			$scripts = wp_scripts();
			wp_register_script( 'WCPAY_WC_PAYMENTS_SETTINGS_SPOTLIGHT', false, [], '1.0', true );
			wp_register_style( 'WCPAY_WC_PAYMENTS_SETTINGS_SPOTLIGHT', false, [], '1.0' );

			$this->payments_admin->enqueue_wc_payment_settings_spotlight();

			$this->assertSame( $should_enqueue, wp_script_is( 'WCPAY_WC_PAYMENTS_SETTINGS_SPOTLIGHT', 'enqueued' ) );
			$this->assertSame( $should_enqueue, wp_style_is( 'WCPAY_WC_PAYMENTS_SETTINGS_SPOTLIGHT', 'enqueued' ) );
		} finally {
			if ( $scripts ) {
				remove_action( 'init', [ $scripts, 'init' ], 0 );
			}

			foreach ( $registry_names as $name ) {
				if ( array_key_exists( $name, $previous_registries ) ) {
					$GLOBALS[ $name ] = $previous_registries[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}

			if ( array_key_exists( '_REQUEST', $previous_request ) ) {
				$_REQUEST = $previous_request['_REQUEST'];
			} else {
				unset( $_REQUEST );
			}

			if ( array_key_exists( 'WC_VERSION', $previous_version ) ) {
				Constants::set_constant( 'WC_VERSION', $previous_version['WC_VERSION'] );
			} else {
				Constants::clear_single_constant( 'WC_VERSION' );
			}
		}
	}

	public function test_settings_page_passes_klarna_auto_enablement_notice_to_the_client() {
		$gateway          = WC_Payments::get_gateway();
		$enabled_ids      = $gateway->get_option( 'upe_enabled_payment_method_ids' );
		$previous_globals = array_intersect_key(
			$GLOBALS,
			[
				'current_tab'     => true,
				'current_section' => true,
			]
		);
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card', 'klarna' ] );
		update_option(
			'wcpay_klarna_auto_enablement_promo',
			[
				'status'         => 'activated',
				'plugin_version' => '11.4.0',
			]
		);
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['current_tab']     = 'checkout';
		$GLOBALS['current_section'] = 'woocommerce_payments';
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		wp_register_script( 'WCPAY_ADMIN_SETTINGS', false, [], '1.0', true );
		wp_register_style( 'WCPAY_ADMIN_SETTINGS', false, [], '1.0' );

		try {
			$this->payments_admin->enqueue_payments_scripts();

			$settings = $this->get_localized_object( 'WCPAY_ADMIN_SETTINGS', 'wcpaySettings' );
			$this->assertNotNull( $settings, 'The settings script should have been localized.' );
			$this->assertSame( [ 'pluginVersion' => '11.4.0' ], $settings['klarnaAutoEnablementNotice'] ?? null );
		} finally {
			$gateway->update_option( 'upe_enabled_payment_method_ids', $enabled_ids );
			delete_option( 'wcpay_klarna_auto_enablement_promo' );
			foreach ( [ 'current_tab', 'current_section' ] as $name ) {
				if ( array_key_exists( $name, $previous_globals ) ) {
					$GLOBALS[ $name ] = $previous_globals[ $name ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			wp_dequeue_script( 'WCPAY_ADMIN_SETTINGS' );
			wp_dequeue_style( 'WCPAY_ADMIN_SETTINGS' );
			wp_deregister_script( 'WCPAY_ADMIN_SETTINGS' );
			wp_deregister_style( 'WCPAY_ADMIN_SETTINGS' );
		}
	}

	public function test_transaction_fee_shows_its_currency_code_when_it_differs_from_the_order_currency() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, self::SETTLEMENT_CURRENCY );

		$this->assertSame( '-$167.73 HKD', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_in_another_currency_follows_the_store_number_format() {
		update_option( 'woocommerce_currency_pos', 'right_space' );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, 1167.73, self::SETTLEMENT_CURRENCY );

		$this->assertSame( "-1.167,73\u{a0}$ HKD", $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_in_another_currency_keeps_its_own_decimals() {
		update_option( 'woocommerce_price_num_decimals', 0 );
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, self::SETTLEMENT_CURRENCY );

		$this->assertSame( '-$167.73 HKD', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_in_a_zero_decimal_currency_shows_no_decimals() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::ZERO_DECIMAL_FEE, self::ZERO_DECIMAL_SETTLEMENT_CURRENCY );

		$this->assertSame( '-¥160 JPY', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_whose_symbol_is_its_code_shows_the_code_once() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, self::CODE_AS_SYMBOL_CURRENCY );

		$this->assertSame( '-CHF167.73', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_with_a_lowercase_saved_currency_shows_it_uppercase() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, strtolower( self::SETTLEMENT_CURRENCY ) );

		$this->assertSame( '-$167.73 HKD', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_with_a_lowercase_saved_order_currency_shows_as_before() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, strtolower( self::ORDER_CURRENCY ) );

		$this->assertSame( '-$167.73', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_with_a_non_string_saved_currency_shows_in_the_order_currency() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, null );
		$order->update_meta_data( '_wcpay_transaction_fee_currency', [ self::SETTLEMENT_CURRENCY ] );
		$order->save();

		$this->assertSame( '-$167.73', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_escapes_markup_in_the_saved_currency() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, self::MARKUP_CURRENCY );

		ob_start();
		$this->payments_admin->display_wcpay_transaction_fee( $order->get_id() );
		$html = ob_get_clean();

		$this->assertStringNotContainsStringIgnoringCase( '<a ', $html );
		$this->assertStringContainsString( '&lt;A HREF=', $html );
	}

	public function test_transaction_fee_in_the_order_currency_shows_as_before() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, self::ORDER_CURRENCY );

		$this->assertSame( '-$167.73', $this->render_transaction_fee( $order ) );
	}

	public function test_transaction_fee_without_a_saved_currency_shows_in_the_order_currency() {
		$order = $this->create_order_with_transaction_fee( self::ORDER_CURRENCY, self::FEE, null );

		$this->assertSame( '-$167.73', $this->render_transaction_fee( $order ) );
	}

	/**
	 * Creates an order holding a WooPayments transaction fee.
	 *
	 * @param string      $order_currency The order's currency.
	 * @param float       $fee            The fee.
	 * @param string|null $fee_currency   The fee's saved currency, or null when none was saved.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_transaction_fee( string $order_currency, float $fee, ?string $fee_currency ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );
		$order->update_meta_data( '_wcpay_transaction_fee', $fee );
		if ( null !== $fee_currency ) {
			$order->update_meta_data( '_wcpay_transaction_fee_currency', $fee_currency );
		}
		$order->save();

		return $order;
	}

	/**
	 * Renders the order screen's transaction fee row and returns its amount as text.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return string
	 */
	private function render_transaction_fee( WC_Order $order ): string {
		ob_start();
		$this->payments_admin->display_wcpay_transaction_fee( $order->get_id() );
		$html = ob_get_clean();

		$this->assertSame( 1, preg_match( '#<td class="total">(.*?)</td>#s', $html, $matches ) );

		return trim( html_entity_decode( wp_strip_all_tags( $matches[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * @dataProvider provider_link_payment_method_details
	 */
	public function test_order_edit_payment_via_shows_link_for_link_orders( array $payment_method_details, string $account_country, string $expected_title ): void {
		$this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, $payment_method_details );
		$this->mock_gateway->method( 'get_account_country' )->willReturn( $account_country );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( $expected_title, $title );
	}

	public function provider_link_payment_method_details(): array {
		return [
			'Link payment method'   => [ [ 'type' => 'link' ], 'US', 'Link' ],
			'bank-funded Link'      => [
				[
					'type' => 'link',
					'link' => [ 'funding_source_group' => 'lfsg_003' ],
				],
				'US',
				'Link (bank)',
			],
			'card-funded Link'      => [
				[
					'type' => 'link',
					'link' => [ 'funding_source_group' => 'lfsg_000' ],
				],
				'GB',
				'Onelink (card)',
			],
			'card with Link wallet' => [
				[
					'type' => 'card',
					'card' => [ 'wallet' => [ 'type' => 'link' ] ],
				],
				'GB',
				'Onelink',
			],
		];
	}

	public function test_order_edit_payment_via_keeps_card_title_for_card_orders(): void {
		$this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, [ 'type' => 'card' ] );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Card', $title );
	}

	public function test_order_edit_payment_via_keeps_card_title_in_payment_method_dropdown(): void {
		$order = $this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, [ 'type' => 'link' ] );
		do_action( 'woocommerce_admin_order_data_after_order_details', $order );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Card', $title );
	}

	public function test_order_edit_payment_via_ignores_other_gateways(): void {
		$this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, [ 'type' => 'link' ] );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Klarna', 'woocommerce_payments_klarna' );

		$this->assertSame( 'Klarna', $title );
	}

	public function test_order_edit_payment_via_keeps_card_title_without_an_order(): void {
		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Card', $title );
	}

	public function test_order_edit_payment_via_shows_link_for_orders_paid_with_a_saved_link_token(): void {
		$order = $this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, null );
		$order->add_payment_token( WC_Helper_Token::create_link_token( 'pm_link' ) );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Link', $title );
	}

	public function test_order_edit_payment_via_keeps_card_title_without_details_or_link_token(): void {
		$order = $this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, null );
		$order->add_payment_token( WC_Helper_Token::create_token( 'pm_card' ) );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Card', $title );
	}

	public function test_order_edit_payment_via_keeps_card_title_for_subscriptions(): void {
		$subscription = $this->createPartialMock( WC_Order::class, [ 'get_type', 'get_payment_method' ] );
		$subscription->method( 'get_type' )->willReturn( 'shop_subscription' );
		$subscription->method( 'get_payment_method' )->willReturn( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$GLOBALS['theorder'] = $subscription;
		$this->mock_order_service->method( 'get_payment_method_details' )->willReturn( [ 'type' => 'link' ] );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Card', $title );
	}

	public function test_order_edit_payment_via_keeps_card_title_while_saving_the_order(): void {
		$order = $this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, [ 'type' => 'link' ] );
		remove_all_actions( 'woocommerce_process_shop_order_meta' );
		do_action( 'woocommerce_process_shop_order_meta', $order->get_id(), $order );

		$title = $this->payments_admin->show_link_in_order_edit_payment_via( 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Card', $title );
	}

	public function test_init_hooks_shows_link_in_order_edit_payment_via(): void {
		$this->set_up_order_being_edited( WC_Payment_Gateway_WCPay::GATEWAY_ID, [ 'type' => 'link' ] );
		$this->payments_admin->init_hooks();

		$title = apply_filters( 'woocommerce_gateway_title', 'Card', WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 'Link', $title );
	}

	/**
	 * Sets the order shown on the order edit screen, with the given stored payment method details.
	 *
	 * @param string     $payment_method         The order's gateway ID.
	 * @param array|null $payment_method_details The charge's payment method details, or null when there is no charge.
	 *
	 * @return WC_Order
	 */
	private function set_up_order_being_edited( string $payment_method, ?array $payment_method_details ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $payment_method );
		$order->save();
		$GLOBALS['theorder'] = $order;

		$this->mock_order_service->method( 'get_payment_method_details' )->with( $order )->willReturn( $payment_method_details );

		return $order;
	}

	/**
	 * Data provider for test_manual_refund_gate_follows_woocommerce_gateway_resolution.
	 *
	 * @return array
	 */
	public function provider_manual_refund_gate(): array {
		return [
			'automatic refund on offer'              => [ self::REGISTERED_GATEWAY_ID, true, false, true, true ],
			'automatic refund failed before'         => [ self::REGISTERED_GATEWAY_ID, true, true, false, true ],
			'registered gateway cannot refund'       => [ self::REGISTERED_GATEWAY_ID, false, false, false, false ],
			'Apple Pay express checkout gateway id'  => [ self::APPLE_PAY_EXPRESS_CHECKOUT_GATEWAY_ID, true, false, false, false ],
			'Google Pay express checkout gateway id' => [ self::GOOGLE_PAY_EXPRESS_CHECKOUT_GATEWAY_ID, true, false, false, false ],
		];
	}

	/**
	 * @testdox The refund controls follow WooCommerce's automatic refund: offered only when it is, manual hidden unless a refund failed.
	 * @dataProvider provider_manual_refund_gate
	 *
	 * @param string $stored_payment_method    The order's stored payment method.
	 * @param bool   $gateway_can_refund       Whether the registered WooPayments gateway can refund the order.
	 * @param bool   $refund_failed            Whether an earlier refund attempt on the order failed.
	 * @param bool   $expected_manual_disabled Whether the manual refund button should be hidden.
	 * @param bool   $expected_can_refund      Whether status changes should offer the automatic refund.
	 */
	public function test_manual_refund_gate_follows_woocommerce_gateway_resolution( string $stored_payment_method, bool $gateway_can_refund, bool $refund_failed, bool $expected_manual_disabled, bool $expected_can_refund ) {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $stored_payment_method );
		$order->save();

		$this->mock_gateway->method( 'has_refund_failed' )->willReturn( $refund_failed );
		// The main gateway sees the charge on every order, as in production, so the express checkout rows
		// only pass when the gate asks WooCommerce to resolve the order's gateway instead of trusting it.
		$this->mock_gateway->method( 'can_refund_order' )->willReturn( true );

		$registered_gateway     = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();
		$registered_gateway->id = self::REGISTERED_GATEWAY_ID;
		$registered_gateway->method( 'can_refund_order' )->willReturn( $gateway_can_refund );

		$gateways_controller                     = WC()->payment_gateways();
		$registered_gateways_backup              = $gateways_controller->payment_gateways;
		$gateways_controller->payment_gateways[] = $registered_gateway;

		$theorder_backup     = $GLOBALS['theorder'] ?? null;
		$GLOBALS['theorder'] = $order;
		// The screen mock from set_up() can't stand in: since WordPress 7.0 get_current_screen() returns null for
		// anything that isn't a WP_Screen, and a real one keeps the test valid on every supported version.
		// Swapping the global directly (unlike set_current_screen()) leaves $taxnow and $typenow alone.
		$current_screen_backup     = $GLOBALS['current_screen'] ?? null;
		$GLOBALS['current_screen'] = WP_Screen::get( self::ORDER_EDIT_SCREEN_ID );

		wp_register_script( 'WCPAY_ADMIN_ORDER_ACTIONS', false, [], '1.0', true );
		wp_register_style( 'WCPAY_ADMIN_ORDER_ACTIONS', false, [], '1.0' );

		try {
			$this->payments_admin->enqueue_payments_scripts();

			$order_config = $this->get_localized_object( 'WCPAY_ADMIN_ORDER_ACTIONS', 'wcpay_order_config' );
			$this->assertNotNull( $order_config, 'The order actions script should have been localized.' );
			// wp_localize_script() casts scalars to strings, so false arrives as an empty string.
			$this->assertSame(
				$expected_manual_disabled ? '1' : '',
				$order_config['disableManualRefunds'],
				'The manual refund button should be hidden only when the automatic refund is on offer.'
			);
			$this->assertSame(
				$expected_can_refund ? '1' : '',
				$order_config['canRefund'],
				'Status changes should offer the automatic refund only when WooCommerce resolves a gateway that can refund.'
			);
		} finally {
			$gateways_controller->payment_gateways = $registered_gateways_backup;
			$GLOBALS['theorder']                   = $theorder_backup;
			$GLOBALS['current_screen']             = $current_screen_backup;
			wp_dequeue_script( 'WCPAY_ADMIN_ORDER_ACTIONS' );
			wp_dequeue_style( 'WCPAY_ADMIN_ORDER_ACTIONS' );
			wp_deregister_script( 'WCPAY_ADMIN_ORDER_ACTIONS' );
			wp_deregister_style( 'WCPAY_ADMIN_ORDER_ACTIONS' );
		}
	}

	public function test_settings_screen_register_scripts_attaches_definitions_and_globals_without_classic_styles(): void {
		$this->mock_account->method( 'get_publishable_key' )->willReturn( self::TEST_PUBLISHABLE_KEY );
		$this->mock_account->method( 'get_stripe_account_id' )->willReturn( self::TEST_STRIPE_ACCOUNT_ID );

		remove_all_actions( 'wcpay_settings_screen_register_scripts' );
		$this->payments_admin->init_hooks();

		wp_register_script( self::SETTINGS_SCREEN_HANDLE, 'https://example.com/settings-screen.js', [], '1.0', true );
		wp_register_style( 'WCPAY_ADMIN_SETTINGS', 'https://example.com/settings.css', [], '1.0' );

		try {
			do_action( 'wcpay_settings_screen_register_scripts', self::SETTINGS_SCREEN_HANDLE );

			$before = wp_scripts()->get_data( self::SETTINGS_SCREEN_HANDLE, 'before' );
			$this->assertIsArray( $before );
			$this->assertStringContainsString( 'window.wooPaymentsPaymentMethodDefinitions', implode( "\n", $before ) );

			$settings = $this->get_localized_object( self::SETTINGS_SCREEN_HANDLE, 'wcpaySettings' );
			$this->assertIsArray( $settings );

			$express_params = $this->get_localized_object( self::SETTINGS_SCREEN_HANDLE, 'wcpayExpressCheckoutParams' );
			$this->assertIsArray( $express_params );
			$this->assertSame( 'pk_test_settings_screen', $express_params['stripe']['publishableKey'] );
			$this->assertSame( 'acct_test_settings_screen', $express_params['stripe']['accountId'] );

			$this->assertFalse( wp_style_is( 'WCPAY_ADMIN_SETTINGS', 'enqueued' ) );
		} finally {
			remove_all_actions( 'wcpay_settings_screen_register_scripts' );
			wp_dequeue_script( self::SETTINGS_SCREEN_HANDLE );
			wp_deregister_script( self::SETTINGS_SCREEN_HANDLE );
			wp_dequeue_style( 'WCPAY_ADMIN_SETTINGS' );
			wp_deregister_style( 'WCPAY_ADMIN_SETTINGS' );
		}
	}

	public function test_settings_screen_register_scripts_ignores_unregistered_handle(): void {
		$this->mock_account->expects( $this->never() )->method( 'get_publishable_key' );
		wp_register_style( 'WCPAY_ADMIN_SETTINGS', 'https://example.com/settings.css', [], '1.0' );

		try {
			$this->payments_admin->add_settings_screen_data( 'unregistered-handle' );
			$this->assertFalse( wp_style_is( 'WCPAY_ADMIN_SETTINGS', 'enqueued' ) );
		} finally {
			wp_dequeue_style( 'WCPAY_ADMIN_SETTINGS' );
			wp_deregister_style( 'WCPAY_ADMIN_SETTINGS' );
		}
	}

	/**
	 * Reads back an object localized onto a script handle.
	 *
	 * wp_localize_script() stores `var <name> = {...};`, so the object is parsed out of that statement.
	 *
	 * @param string $handle      The script handle.
	 * @param string $object_name The localized object name.
	 *
	 * @return array|null The localized object, or null when the handle carries no such object.
	 */
	private function get_localized_object( string $handle, string $object_name ): ?array {
		$data = wp_scripts()->get_data( $handle, 'data' );
		if ( ! is_string( $data ) ) {
			return null;
		}

		foreach ( explode( "\n", $data ) as $statement ) {
			if ( 0 !== strpos( $statement, 'var ' . $object_name . ' = ' ) ) {
				continue;
			}

			$start = strpos( $statement, '{' );
			$end   = strrpos( $statement, '}' );
			if ( false === $start || false === $end ) {
				return null;
			}

			return json_decode( substr( $statement, $start, ( $end - $start ) + 1 ), true );
		}

		return null;
	}
}
