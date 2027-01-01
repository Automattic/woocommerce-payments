<?php
/**
 * Class WC_Payments_Account_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Admin\Notes\Notes;
use WCPay\Core\Server\Request\Get_Account;
use WCPay\Core\Server\Request\Get_Account_Login_Data;
use WCPay\Core\Server\Request\Get_Request;
use WCPay\Core\Server\Request\Update_Account;
use WCPay\Core\Server\Response;
use WCPay\Exceptions\API_Exception;
use WCPay\Constants\Currency_Code;
use WCPay\Database_Cache;
use WCPay\Onboarding_Experiment;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * WC_Payments_Account unit tests.
 */
class WC_Payments_Account_Test extends WCPAY_UnitTestCase {

	const NO_REQUIREMENTS      = false;
	const PENDING_REQUIREMENTS = true;

	private const LOAN_ADVANCE_AMOUNT      = 1234567;
	private const LOAN_ADVANCE_PAID_OUT_AT = 1700000000;

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Account
	 */
	private $wcpay_account;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock Database_Cache
	 *
	 * @var Database_Cache|MockObject
	 */
	private $mock_database_cache;

	/**
	 * Mock WC_Payments_Action_Scheduler_Service
	 *
	 * @var WC_Payments_Action_Scheduler_Service|MockObject
	 */
	private $mock_action_scheduler_service;

	/**
	 * Mock WC_Payments_Onboarding_Service.
	 *
	 * @var WC_Payments_Onboarding_Service|MockObject
	 */
	private $mock_onboarding_service;

	/**
	 * Mock WC_Payments_Redirect_Service.
	 *
	 * @var WC_Payments_Redirect_Service|MockObject
	 */
	private $mock_redirect_service;

	/**
	 * Backup of the original card gateway instance.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $card_gateway_backup;

	/**
	 * Backup of the original onboarding experiment instance.
	 *
	 * @var Onboarding_Experiment
	 */
	private $onboarding_experiment_backup;

	/**
	 * ID of a second admin created by a test, so its token transient can be cleaned up.
	 *
	 * @var int
	 */
	private $other_admin_id = 0;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		$this->capture_option_cache( Database_Cache::ACCOUNT_KEY, WC_Payments_Onboarding_Service::TEST_MODE_OPTION );
		parent::set_up();
		$this->preserve_gateway_settings( WC_Payments::get_gateway(), ...array_values( WC_Payments::get_payment_gateway_map() ) );

		// Set the request as if the user was in the Payments onboarding page so the "wp_redirect(); exit();" code doesn't run.
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/connect',
		];

		$this->card_gateway_backup          = WC_Payments::get_gateway();
		$this->onboarding_experiment_backup = WC_Payments::get_onboarding_experiment();

		// Always start off with live mode. If you want another mode, you should set it in the test.
		WC_Payments::mode()->live();

		$this->mock_api_client               = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_database_cache           = $this->createMock( Database_Cache::class );
		$this->mock_action_scheduler_service = $this->createMock( WC_Payments_Action_Scheduler_Service::class );
		$this->mock_onboarding_service       = $this->createMock( WC_Payments_Onboarding_Service::class );
		$this->mock_redirect_service         = $this->createMock( WC_Payments_Redirect_Service::class );

		$this->wcpay_account = new WC_Payments_Account( $this->mock_api_client, $this->mock_database_cache, $this->mock_action_scheduler_service, $this->mock_onboarding_service, $this->mock_redirect_service );
		$this->wcpay_account->init_hooks();
	}

	public function tear_down() {
		delete_transient( WC_Payments_Account::ONBOARDING_DISABLED_TRANSIENT );
		delete_transient( WC_Payments_Account::LOST_TEST_ACCOUNT_LOOKUP_TRANSIENT );
		delete_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_AUTO_START_TOKEN_TRANSIENT . '_1' );
		delete_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_AUTO_START_TOKEN_TRANSIENT . '_' . $this->other_admin_id );
		delete_option( WC_Payments_Onboarding_Service::TEST_MODE_OPTION );
		unset( $_GET );
		unset( $_REQUEST );

		// Restore the card gateway instance.
		WC_Payments::set_gateway( $this->card_gateway_backup );

		// Restore the onboarding experiment so a mock set by a test does not leak into the next one.
		WC_Payments::set_onboarding_experiment( $this->onboarding_experiment_backup );

		parent::tear_down();
	}

	public function test_consume_test_drive_auto_start_token_requires_valid_one_time_token() {
		wp_set_current_user( 1 );

		// No flag at all: never auto-starts.
		$this->assertFalse( $this->wcpay_account->consume_test_drive_auto_start_token() );

		// The flag alone, without a server-issued token, does not auto-start.
		$_GET['auto_start_test_drive_onboarding'] = 'true';
		$this->assertFalse( $this->wcpay_account->consume_test_drive_auto_start_token() );

		// A token that does not match the stored one does not auto-start.
		$server_token = 'server-token';
		set_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_AUTO_START_TOKEN_TRANSIENT . '_1', $server_token, 100 );
		$_GET['test_drive_token'] = 'other-token';
		$this->assertFalse( $this->wcpay_account->consume_test_drive_auto_start_token() );

		// The matching token allows the auto-start, and is consumed so it only works once.
		$_GET['test_drive_token'] = $server_token;
		$this->assertTrue( $this->wcpay_account->consume_test_drive_auto_start_token() );
		$this->assertFalse( $this->wcpay_account->consume_test_drive_auto_start_token() );
	}

	public function test_consume_test_drive_auto_start_token_is_per_user() {
		$first_admin_token    = 'first-admin-token';
		$other_admin_token    = 'other-admin-token';
		$this->other_admin_id = self::factory()->user->create( [ 'role' => 'administrator' ] );
		set_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_AUTO_START_TOKEN_TRANSIENT . '_1', $first_admin_token, 100 );
		set_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_AUTO_START_TOKEN_TRANSIENT . '_' . $this->other_admin_id, $other_admin_token, 100 );
		$_GET['auto_start_test_drive_onboarding'] = 'true';

		// Another admin can't use the first admin's token.
		wp_set_current_user( $this->other_admin_id );
		$_GET['test_drive_token'] = $first_admin_token;
		$this->assertFalse( $this->wcpay_account->consume_test_drive_auto_start_token() );

		// Each admin's own token still works, so a later setup does not replace an earlier one.
		wp_set_current_user( 1 );
		$this->assertTrue( $this->wcpay_account->consume_test_drive_auto_start_token() );

		wp_set_current_user( $this->other_admin_id );
		$_GET['test_drive_token'] = $other_admin_token;
		$this->assertTrue( $this->wcpay_account->consume_test_drive_auto_start_token() );
	}

	public function test_maybe_handle_onboarding_test_drive_auto_start_redirect_carries_matching_token() {
		$this->set_is_admin( true );
		wp_set_current_user( 1 );

		$mock_redirect_service = $this->getMockBuilder( WC_Payments_Redirect_Service::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'redirect_to' ] )
			->getMock();
		$wcpay_account         = new WC_Payments_Account( $this->mock_api_client, $this->mock_database_cache, $this->mock_action_scheduler_service, $this->mock_onboarding_service, $mock_redirect_service );

		$_GET['wcpay-connect']                    = 'connect-from';
		$_REQUEST['_wpnonce']                     = wp_create_nonce( 'wcpay-connect' );
		$_GET['page']                             = 'wc-admin';
		$_GET['path']                             = '/payments/some-bogus-page';
		$_GET['test_drive']                       = 'true';
		$_GET['auto_start_test_drive_onboarding'] = 'true';

		// Working Jetpack connection, no Stripe account: reaches the auto-start redirect back to the Connect page.
		$this->mock_jetpack_connection( true );

		$captured_url = null;
		$mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to' )
			->with(
				$this->callback(
					function ( $url ) use ( &$captured_url ) {
						$captured_url = $url;
						return true;
					}
				)
			);

		$wcpay_account->maybe_handle_onboarding();

		parse_str( (string) wp_parse_url( (string) $captured_url, PHP_URL_QUERY ), $query );
		$this->assertSame( 'true', $query['auto_start_test_drive_onboarding'] ?? null );
		$this->assertNotEmpty( $query['test_drive_token'] ?? '' );
		// The redirect must carry the exact token the server stored, so the Connect page can validate it.
		$this->assertSame(
			$query['test_drive_token'],
			get_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_AUTO_START_TOKEN_TRANSIENT . '_1' )
		);
	}

	public function test_filters_registered_properly() {
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_handle_onboarding' ] ), 'maybe_handle_onboarding action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_after_plugin_activation' ] ), 'maybe_redirect_after_plugin_activation action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_by_get_param' ] ), 'maybe_redirect_by_get_param action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_from_settings_page' ] ), 'maybe_redirect_from_settings_page action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_from_onboarding_wizard_page' ] ), 'maybe_redirect_from_onboarding_page action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_from_connect_page' ] ), 'maybe_redirect_from_connect_page action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_from_overview_page' ] ), 'maybe_redirect_from_overview_page action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_redirect_from_payments_settings_to_onboarding' ] ), 'maybe_redirect_from_payments_settings_to_onboarding action does not exist.' );
		$this->assertNotFalse( has_action( 'admin_init', [ $this->wcpay_account, 'maybe_activate_woopay' ] ), 'maybe_activate_woopay action does not exist.' );
		$this->assertNotFalse( has_action( 'woocommerce_payments_account_refreshed', [ $this->wcpay_account, 'handle_instant_deposits_inbox_note' ] ), 'handle_instant_deposits_inbox_note action does not exist.' );
		$this->assertNotFalse( has_action( 'woocommerce_payments_account_refreshed', [ $this->wcpay_account, 'handle_loan_approved_inbox_note' ] ), 'handle_loan_approved_inbox_note action does not exist.' );
		$this->assertNotFalse( has_action( 'wcpay_instant_deposit_reminder', [ $this->wcpay_account, 'handle_instant_deposits_inbox_reminder' ] ), 'handle_instant_deposits_inbox_reminder action does not exist.' );
		$this->assertNotFalse( has_filter( 'allowed_redirect_hosts', [ $this->wcpay_account, 'allowed_redirect_hosts' ] ), 'allowed_redirect_hooks filter does not exist.' );
		$this->assertNotFalse( has_action( 'jetpack_site_registered', [ $this->wcpay_account, 'clear_cache' ] ), 'jetpack_site_registered action does not exist.' );
		$this->assertNotFalse( has_action( 'jetpack_site_disconnected', [ $this->wcpay_account, 'clear_cache' ] ), 'jetpack_site_disconnected action does not exist.' );
		$this->assertNotFalse( has_action( 'updated_option', [ $this->wcpay_account, 'possibly_update_wcpay_account_locale' ] ), 'updated_option action does not exist.' );
		$this->assertNotFalse( has_action( 'woocommerce_woocommerce_payments_updated', [ $this->wcpay_account, 'refresh_cache' ] ), 'woocommerce_woocommerce_payments_updated action does not exist.' );
		$this->assertSame( 11, has_action( 'init', [ $this->wcpay_account, 'maybe_refresh_cache_after_version_change' ] ), 'The version check must run after the update routine.' );
		$this->assertFalse( has_action( 'woocommerce_woocommerce_payments_updated', [ $this->wcpay_account, 'clear_cache' ] ), 'A plugin update must not delete the saved account data.' );
		$this->assertNotFalse( has_action( WC_Payments_Account::STORE_SETUP_SYNC_ACTION, [ $this->wcpay_account, 'store_setup_sync' ] ), 'store_setup_sync action does not exist.' );
	}

	public function test_plugin_update_keeps_the_saved_account_data_when_the_refresh_fails() {
		$this->mock_jetpack_connection();
		$database_cache = new Database_Cache();
		$account        = new WC_Payments_Account( $this->mock_api_client, $database_cache, $this->mock_action_scheduler_service, $this->mock_onboarding_service, $this->mock_redirect_service );
		$database_cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id' => 'acc_test',
				'is_live'    => true,
			]
		);

		// Only this account's handlers run, so the global account instance can't write the same option.
		remove_all_actions( 'woocommerce_woocommerce_payments_updated' );
		$account->init_hooks();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Too many requests', 'wcpay_too_many_requests', 429 ) );

		do_action( 'woocommerce_woocommerce_payments_updated' );

		$this->assertSame(
			[
				'account_id' => 'acc_test',
				'is_live'    => true,
			],
			( new Database_Cache() )->get( Database_Cache::ACCOUNT_KEY, true )
		);
		$this->assertTrue( $account->is_stripe_connected() );
	}

	public function test_maybe_handle_onboarding_unauthorized_user() {
		$editor_user = $this->factory()->user->create( [ 'role' => 'editor' ] );
		$this->mock_wcpay_request( Get_Account_Login_Data::class, 0 );

		$this->assertSame( [], $this->run_dashboard_login( $editor_user ) );
	}

	public function test_maybe_handle_onboarding_stripe_login_links_partially_onboarded_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-login']  = '1';
		$_REQUEST['_wpnonce'] = wp_create_nonce( 'wcpay-login' );

		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => false, // Hasn't finished initial KYC.
			]
		);

		// Assert.
		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_account_link' );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_stripe_login_links() {
		$this->mock_wcpay_request( Get_Account_Login_Data::class, 1, null, [ 'url' => 'https://connect.stripe.com/synthetic-dashboard' ] );

		$this->assertSame( [ 'https://connect.stripe.com/synthetic-dashboard' ], $this->run_dashboard_login( 1 ) );
	}

	/**
	 * Invoke the dashboard link with the normal request data and the given user.
	 *
	 * @param int $user_id The requesting user's ID.
	 * @return string[] Requested destinations.
	 */
	private function run_dashboard_login( int $user_id ): array {
		$request_keys     = [ 'current_screen', '_GET', '_REQUEST' ];
		$previous_request = array_intersect_key( $GLOBALS, array_fill_keys( $request_keys, true ) );
		$previous_user_id = get_current_user_id();

		$this->mock_jetpack_connection();
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => true,
			]
		);
		try {
			$this->set_is_admin( true );
			wp_set_current_user( $user_id );
			$_GET     = [
				'wcpay-login' => '1',
				'_wpnonce'    => wp_create_nonce( 'wcpay-login' ),
			];
			$_REQUEST = $_GET;

			return $this->capture_redirect_requests( static fn ( $account ) => $account->maybe_handle_onboarding() );
		} finally {
			$this->restore_request_globals( $previous_request, ...$request_keys );
			wp_set_current_user( $previous_user_id );
		}
	}

	public function test_maybe_handle_onboarding_wpcom_reconnection() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-reconnect-wpcom'] = '1';
		$_REQUEST['_wpnonce']          = wp_create_nonce( 'wcpay-reconnect-wpcom' );

		// Assert.
		$this->mock_api_client->expects( $this->once() )->method( 'start_server_connection' );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_return_from_jetpack_connection_without_working_connection() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// This is the flag indicating the return URL of the Jetpack connection flow.
		$_GET['wcpay-connect-jetpack-success'] = '1';
		// Jetpack will return to the Connect page.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/connect';
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.

		// It should not matter since the Jetpack connection takes precedence.
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => true, // Has finished initial KYC.
			]
		);

		$this->mock_jetpack_connection( false );

		// Assert.
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_connect_page' )
			->with(
				'Connection to WordPress.com failed. Please connect to WordPress.com to start using WooPayments.',
				WC_Payments_Onboarding_Service::FROM_WPCOM_CONNECTION,
				[
					'source' => WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				]
			);

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	/**
	 * @dataProvider provider_onboarding_known_froms
	 */
	public function test_maybe_handle_onboarding_connect_from_known_from(
		$onboarding_from,
		$onboarding_source,
		$has_working_jetpack_connection,
		$is_stripe_connected,
		$create_test_drive_account,
		$redirect_to_settings_page,
		$expected_next_step
	) {

		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$mock_redirect_service = $this->getMockBuilder( WC_Payments_Redirect_Service::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'redirect_to' ] )
			->getMock();
		$wcpay_account         = new WC_Payments_Account( $this->mock_api_client, $this->mock_database_cache, $this->mock_action_scheduler_service, $this->mock_onboarding_service, $mock_redirect_service );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';

		$_GET['from']                      = $onboarding_from;
		$_GET['source']                    = $onboarding_source;
		$_GET['test_drive']                = $create_test_drive_account ? 'true' : null;
		$_GET['redirect_to_settings_page'] = $redirect_to_settings_page ? 'true' : null;

		$this->mock_jetpack_connection( $has_working_jetpack_connection );

		if ( $is_stripe_connected ) {
			$this->cache_account_details(
				[
					'account_id'        => 'acc_test',
					'is_live'           => true,
					'details_submitted' => true, // Has finished initial KYC.
					'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
				]
			);
			// This should be in sync with the current account mode.
			WC_Payments_Onboarding_Service::set_test_mode( false );

			$this->mock_api_client
				->expects( $this->any() )
				->method( 'get_onboarding_data' )
				->willReturn( [ 'url' => false ] ); // This means that an account already exists in our platform.
		} elseif ( 'init_stripe_onboarding' !== $expected_next_step ) {
			$this->mock_api_client
				->expects( $this->any() )
				->method( 'get_onboarding_data' )
				->willReturn( [ 'url' => 'https://connect.stripe.com/something' ] );
		}

		// Assert.
		switch ( $expected_next_step ) {
			case 'start_jetpack_connection':
				$this->mock_api_client
					->expects( $this->once() )
					->method( 'start_server_connection' )
					->with(
						// The return URL should be a connect URL.
						$this->logicalAnd(
							$this->stringContains( 'wcpay-connect=connect-from' ),
							$this->stringContains( 'source=' . $onboarding_source ),
							$this->stringContains( 'wcpay-connect-jetpack-success=1' )
						)
					);
				break;
			case 'init_stripe_onboarding':
				$this->mock_api_client
					->expects( $this->never() )
					->method( 'start_server_connection' );
				if ( ! $create_test_drive_account ) {
					$this->mock_api_client
						->expects( $this->once() )
						->method( 'get_onboarding_data' )
						->willReturn( [ 'url' => 'https://connect.stripe.com/something' ] );
					$mock_redirect_service
						->expects( $this->once() )
						->method( 'redirect_to' )
						->with( 'https://connect.stripe.com/something' );
				} else {
					// For test-drive accounts, we expect the server to finish everything and get back no Stripe URL.
					// We expect no redirect since we will reply with a JSON.
					$this->mock_api_client
						->expects( $this->once() )
						->method( 'get_onboarding_data' )
						->willReturn( [ 'url' => false ] );

					$mock_redirect_service
						->expects( $this->never() )
						->method( 'redirect_to' );
				}
				break;
			case 'connect_page':
				$this->mock_api_client
					->expects( $this->never() )
					->method( 'start_server_connection' );
				$mock_redirect_service
					->expects( $this->once() )
					->method( 'redirect_to' )
					->with(
						$this->logicalAnd(
							$this->logicalOr(
								$this->stringContains( 'page=wc-admin&path=/payments/connect' ),
								$this->stringContains( 'page=wc-admin&path=%2Fpayments%2Fconnect' )
							),
							$this->stringContains( 'source=' . $onboarding_source ),
							$this->logicalNot( $this->stringContains( 'from=' . $onboarding_from ) )
						)
					);
				break;
			case 'onboarding_wizard':
				$this->mock_api_client
					->expects( $this->never() )
					->method( 'start_server_connection' );
				$mock_redirect_service
					->expects( $this->once() )
					->method( 'redirect_to' )
					->with(
						$this->logicalAnd(
							$this->logicalOr(
								$this->stringContains( 'page=wc-admin&path=/payments/onboarding' ),
								$this->stringContains( 'page=wc-admin&path=%2Fpayments%2Fonboarding' )
							),
							$this->stringContains( 'source=' . $onboarding_source )
						)
					);
				break;
			case 'overview_page':
				$this->mock_api_client
					->expects( $this->never() )
					->method( 'start_server_connection' );
				$mock_redirect_service
					->expects( $this->once() )
					->method( 'redirect_to' )
					->with(
						// It should redirect to an Overview page URL.
						$this->logicalOr(
							$this->stringContains( 'page=wc-admin&path=/payments/overview' ),
							$this->stringContains( 'page=wc-admin&path=%2Fpayments%2Foverview' )
						)
					);
				break;
			case 'settings_page':
				$this->mock_api_client
					->expects( $this->never() )
					->method( 'start_server_connection' );
				$mock_redirect_service
					->expects( $this->once() )
					->method( 'redirect_to' )
					->with(
						// It should redirect to settings page URL.
						$this->stringContains( 'page=wc-settings&tab=checkout' ),
					);
				break;
			default:
				$this->fail( 'Unexpected redirect type: ' . $expected_next_step );
				break;
		}

		// Use this hack to be able to force WP to use wp_die instead of die, and intercept the wp_die() call.
		add_filter( 'wp_doing_ajax', '__return_true', 999 );
		add_filter(
			'wp_die_ajax_handler',
			function () {
				return '__return_null';
			},
			999
		);

		// Act.
		// Some code paths in the onboarding output JSON, so we use output buffering to suppress it while testing.
		ob_start();
		$wcpay_account->maybe_handle_onboarding();
		ob_end_clean();

		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_die_ajax_handler' );
	}

	/**
	 * Data provider for test_maybe_handle_onboarding_connect_from_known_from.
	 */
	public function provider_onboarding_known_froms() {
		return [
			'From Woo Payments task - no Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_PAYMENT_TASK,
				false,
				true,
				false,
				false,
				'start_jetpack_connection',
			],
			'From Woo Payments task - Jetpack connection, Stripe not connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_PAYMENT_TASK,
				true,
				false,
				false,
				false,
				'onboarding_wizard',
			],
			'From Woo Payments task - Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_PAYMENT_TASK,
				true,
				true,
				false,
				false,
				'overview_page',
			],
			'From Connect page - no Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCPAY_CONNECT_PAGE,
				false,
				true,
				false,
				false,
				'start_jetpack_connection',
			],
			'From Connect page - Jetpack connection, Stripe not connected' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_SETTINGS_PAGE, // Some other original source.
				true,
				false,
				false,
				false,
				'onboarding_wizard',
			],
			'From Connect page - Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE, // Some other original source.
				true,
				true,
				false,
				false,
				'overview_page',
			],
			'From Connect page - no Jetpack connection, Stripe connected - test-drive' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCPAY_CONNECT_PAGE,
				false,
				true,
				true,
				false,
				'start_jetpack_connection',
			],
			'From Connect page - Jetpack connection, Stripe not connected - test-drive' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_SETTINGS_PAGE, // Some other original source.
				true,
				false,
				true,
				false,
				'init_stripe_onboarding',
			],
			'From Connect page - Jetpack connection, Stripe connected - test-drive' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE, // Some other original source.
				true,
				true,
				true,
				false,
				'overview_page',
			],
			'From Connect page - Jetpack connection, Stripe connected - test-drive, redirect to settings' => [
				WC_Payments_Onboarding_Service::FROM_CONNECT_PAGE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_SETTINGS_PAGE, // Some other original source.
				true,
				true,
				true,
				true,
				'settings_page',
			],
			'From Woo Payments Settings - no Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_SETTINGS,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_SETTINGS_PAGE,
				false,
				true,
				false,
				false,
				'connect_page',
			],
			'From Woo Payments Settings - Jetpack connection, Stripe not connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_SETTINGS,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_SETTINGS_PAGE,
				true,
				false,
				false,
				false,
				'connect_page',
			],
			'From Woo Payments Settings - Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_SETTINGS,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_SETTINGS_PAGE,
				true,
				true,
				false,
				false,
				'overview_page',
			],
			'From Incentive page - no Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_INCENTIVE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				false,
				true,
				false,
				false,
				'start_jetpack_connection',
			],
			'From Incentive page - Jetpack connection, Stripe not connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_INCENTIVE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				true,
				false,
				false,
				false,
				'onboarding_wizard',
			],
			'From Incentive page - Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_WCADMIN_INCENTIVE,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				true,
				true,
				false,
				false,
				'overview_page',
			],
			// This is a weird scenario that should not happen under normal circumstances.
			'From Onboarding wizard - no Jetpack connection, Stripe not connected' => [
				WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				false,
				false,
				false,
				false,
				'connect_page',
			],
			'From Onboarding wizard - Jetpack connection, Stripe not connected' => [
				WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				true,
				false,
				false,
				false,
				'init_stripe_onboarding',
			],
			'From Onboarding wizard - Jetpack connection, Stripe connected' => [
				WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD,
				WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE,
				true,
				true,
				false,
				false,
				'overview_page',
			],
		];
	}

	public function test_maybe_handle_onboarding_test_mode_to_live() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';
		// This should be ignored since we are moving from test to live.
		$_GET['test_mode'] = 'true';

		// This is the flag indicating the account should be switched from test to live mode.
		$_GET['wcpay-disable-onboarding-test-mode'] = 'true';

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// We have a test account.
		$account = [
			'account_id'        => 'acc_test',
			'is_live'           => false,
			'details_submitted' => true, // Has finished initial KYC.
			'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
		];
		$this->mock_database_cache
			->method( 'get_or_add' )
			->willReturnCallback(
				// Use a reference so we can empty the account array once delete_account is called.
				function ( $key, $generator, $validator ) use ( &$account ) {
					return $validator( $account ) ? $account : $generator();
				}
			);

		// This should be in sync with the current account mode.
		WC_Payments_Onboarding_Service::set_test_mode( true );

		// Assert.
		// Test mode accounts get deleted.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'delete_account' )
			->with( true )
			->willReturnCallback(
				function () use ( &$account ) {
					$account = [];
					return [ 'result' => 'success' ];
				}
			);
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'cleanup_on_account_reset' );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_onboarding_wizard' )
			->with(
				WC_Payments_Onboarding_Service::FROM_TEST_TO_LIVE,
				[
					'source' => WC_Payments_Onboarding_Service::SOURCE_WCPAY_SETUP_LIVE_PAYMENTS,
				]
			);

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_test_mode_to_live_stops_when_the_test_account_cannot_be_deleted() {
		$this->set_is_admin( true );
		wp_set_current_user( 1 );
		$_GET['wcpay-connect']                      = 'connect-from';
		$_GET['wcpay-disable-onboarding-test-mode'] = 'true';
		$_REQUEST['_wpnonce']                       = wp_create_nonce( 'wcpay-connect' );
		$this->mock_jetpack_connection();
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => false,
				'details_submitted' => true,
				'capabilities'      => [ 'card_payments' => 'requested' ],
			]
		);
		WC_Payments_Onboarding_Service::set_test_mode( true );
		$this->mock_api_client
			->method( 'delete_account' )
			->willThrowException( new API_Exception( 'Timed out', 'wcpay_http_request_failed', 0 ) );

		$this->mock_onboarding_service
			->expects( $this->never() )
			->method( 'cleanup_on_account_reset' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_onboarding_wizard' );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_overview_page_with_error' )
			->with( [ 'wcpay-reset-account-error' => '1' ] );

		$this->wcpay_account->maybe_handle_onboarding();

		$this->assertTrue( WC_Payments_Onboarding_Service::is_test_mode_enabled() );
	}

	public function test_lost_test_account_lookup_runs_before_the_onboarding_logic() {
		$lookup_priority     = has_action( 'admin_init', [ $this->wcpay_account, 'maybe_find_lost_test_account' ] );
		$onboarding_priority = has_action( 'admin_init', [ $this->wcpay_account, 'maybe_handle_onboarding' ] );

		$this->assertIsInt( $lookup_priority );
		$this->assertLessThan( $onboarding_priority, $lookup_priority );
	}

	/**
	 * @dataProvider data_lost_test_account
	 *
	 * @param array $screen            The query parameters of the admin page.
	 * @param bool  $has_test_account  Whether the server has a test account for the store.
	 * @param int   $expected_requests How often the server is asked for a test account over two page loads.
	 * @param bool  $is_found          Whether the store has the account afterwards.
	 */
	public function test_onboarding_screens_find_a_lost_test_account( array $screen, bool $has_test_account, int $expected_requests, bool $is_found ) {
		$this->restore_captured_option_cache_on_tear_down();
		wp_set_current_user( 1 );
		$this->set_is_admin( true );
		$_GET = $screen;
		$this->mock_jetpack_connection();
		WC_Payments_Onboarding_Service::set_test_mode( false );
		$cache = new Database_Cache();
		$cache->add( Database_Cache::ACCOUNT_KEY, [] );
		$account = $this->create_account_with_cache( $cache );
		$this->mock_server_with_test_account( $has_test_account, $expected_requests );

		$refreshes = did_action( 'woocommerce_payments_account_refreshed' );

		$account->maybe_find_lost_test_account();
		$account->maybe_find_lost_test_account();

		$this->assertSame( $is_found, $account->is_stripe_connected() );
		$this->assertSame( $is_found, WC_Payments_Onboarding_Service::is_test_mode_enabled() );
		$this->assertSame( $is_found, WC_Payments::mode()->is_test_mode_onboarding() );
		$this->assertSame( $is_found ? 1 : 0, did_action( 'woocommerce_payments_account_refreshed' ) - $refreshes );
	}

	public function data_lost_test_account(): array {
		$settings = [
			'page' => 'wc-settings',
			'tab'  => 'checkout',
		];
		$admin    = [ 'page' => 'wc-admin' ];
		return [
			'WooCommerce payments settings'  => [ $settings, true, 1, true ],
			'onboarding in the settings'     => [ $settings + [ 'path' => '/woopayments/onboarding' ], true, 1, true ],
			'onboarding in the store launch' => [ $admin + [ 'path' => '/launch-your-store/woopayments/onboarding' ], true, 1, true ],
			'WooPayments connect page'       => [ $admin + [ 'path' => '/payments/connect' ], true, 1, true ],
			'WooPayments verification page'  => [ $admin + [ 'path' => '/payments/onboarding/kyc' ], true, 1, true ],
			'there is no test account'       => [ $settings, false, 1, false ],
			"another gateway's settings"     => [ $settings + [ 'section' => 'bacs' ], true, 0, false ],
			'settings of an offline gateway' => [ $settings + [ 'path' => '/offline/cod' ], true, 0, false ],
			'another admin page'             => [ [ 'page' => 'wc-orders' ], true, 0, false ],
		];
	}

	public function test_lost_test_account_lookup_waits_while_an_account_is_being_created() {
		$this->mock_onboarding_service->method( 'is_onboarding_init_in_progress' )->willReturn( true );

		$this->assert_no_lookup();
	}

	public function test_lost_test_account_lookup_respects_forced_live_onboarding() {
		add_filter( 'wcpay_test_mode_onboarding', '__return_false' );

		$this->assert_no_lookup();
	}

	/**
	 * Open the payments settings of a store that lost its test account, and assert that nothing happens.
	 */
	private function assert_no_lookup(): void {
		$this->restore_captured_option_cache_on_tear_down();
		wp_set_current_user( 1 );
		$this->mock_jetpack_connection();
		WC_Payments_Onboarding_Service::set_test_mode( false );
		$cache = new Database_Cache();
		$cache->add( Database_Cache::ACCOUNT_KEY, [] );
		$this->mock_server_with_test_account( true, 0 );

		$this->create_account_with_cache( $cache )->maybe_find_lost_test_account();

		$this->assertFalse( WC_Payments_Onboarding_Service::is_test_mode_enabled() );
	}

	public function test_lost_test_account_lookup_ignores_a_live_account() {
		$this->restore_captured_option_cache_on_tear_down();
		wp_set_current_user( 1 );
		$this->mock_jetpack_connection();
		WC_Payments_Onboarding_Service::set_test_mode( false );
		$cache = new Database_Cache();
		$cache->add( Database_Cache::ACCOUNT_KEY, [] );
		// The server can answer a test mode request with a live account.
		$this->mock_wcpay_request( Get_Account::class )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id' => 'acc_live',
						'is_live'    => true,
					]
				)
			);

		$this->create_account_with_cache( $cache )->maybe_find_lost_test_account();

		$this->assertFalse( WC_Payments_Onboarding_Service::is_test_mode_enabled() );
	}

	public function test_onboarding_screens_keep_a_live_account() {
		$this->restore_captured_option_cache_on_tear_down();
		wp_set_current_user( 1 );
		$this->set_is_admin( true );
		$this->mock_jetpack_connection();
		WC_Payments_Onboarding_Service::set_test_mode( false );
		WC_Payments::mode()->test();
		$cache = new Database_Cache();
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id' => 'acc_live',
				'is_live'    => true,
			]
		);
		$account = $this->create_account_with_cache( $cache );
		$this->mock_wcpay_request( Get_Account::class, 0 );

		$account->maybe_find_lost_test_account();

		$this->assertSame( 'acc_live', $account->get_stripe_account_id() );
		$this->assertFalse( WC_Payments_Onboarding_Service::is_test_mode_enabled() );
	}

	/**
	 * @dataProvider data_failed_account_deletion
	 *
	 * @param array|null $result The server's answer, or null when the request fails.
	 */
	public function test_delete_account_keeps_the_account_when_it_fails( ?array $result ) {
		$this->restore_captured_option_cache_on_tear_down();
		$this->mock_jetpack_connection();
		WC_Payments_Onboarding_Service::set_test_mode( true );
		$cache = new Database_Cache();
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id' => 'acc_test',
				'is_live'    => false,
			]
		);
		$account  = $this->create_account_with_cache( $cache );
		$deletion = $this->mock_api_client->method( 'delete_account' );
		if ( null === $result ) {
			$deletion->willThrowException( new API_Exception( 'Timed out', 'wcpay_http_request_failed', 0 ) );
		} else {
			$deletion->willReturn( $result );
		}
		// The server doesn't answer the refresh either.
		$this->mock_wcpay_request( Get_Account::class )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Timed out', 'wcpay_http_request_failed', 0 ) );

		try {
			$account->delete_account( true );
			$this->fail( 'Deleting the account should fail.' );
		} catch ( API_Exception $e ) {
			$this->assertSame( 'acc_test', $account->get_stripe_account_id() );
		}
	}

	/**
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $is_checked_in_same_mode Whether the store looks for the account in the mode it was deleted in.
	 */
	public function test_delete_account_succeeds_only_when_the_account_is_gone( bool $is_checked_in_same_mode ) {
		$this->restore_captured_option_cache_on_tear_down();
		$this->mock_jetpack_connection();
		WC_Payments_Onboarding_Service::set_test_mode( true );
		$cache = new Database_Cache();
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id' => 'acc_test',
				'is_live'    => false,
			]
		);
		$account = $this->create_account_with_cache( $cache );
		$this->mock_api_client
			->method( 'delete_account' )
			->willThrowException( new API_Exception( 'Timed out', 'wcpay_http_request_failed', 0 ) );
		if ( ! $is_checked_in_same_mode ) {
			// As when a site forces live onboarding.
			WC_Payments::mode()->live_mode_onboarding();
			$this->expectException( API_Exception::class );
		}
		$this->mock_server_with_test_account( ! $is_checked_in_same_mode, 1 );

		$account->delete_account( true );

		$this->assertFalse( $account->is_stripe_connected() );
	}

	public function data_failed_account_deletion(): array {
		return [
			'the request fails'  => [ null ],
			'the server refuses' => [ [ 'result' => 'error' ] ],
		];
	}

	/**
	 * Answer account requests like the server does: a test account is only returned when asked for in test mode.
	 *
	 * @param bool $has_test_account  Whether the store has a test account.
	 * @param int  $expected_requests How many requests to expect.
	 */
	private function mock_server_with_test_account( bool $has_test_account, int $expected_requests ): void {
		$api_client = $this->createMock( WC_Payments_API_Client::class );
		$api_client
			->expects( $this->exactly( $expected_requests ) )
			->method( 'send_request' )
			->willReturnCallback(
				fn( $request ) => $has_test_account && $request->get_params()['test_mode']
					? [
						'account_id' => 'acc_test',
						'is_live'    => false,
					]
					: []
			);
		add_filter(
			'wcpay_create_request',
			fn( $request, $class_name ) => Get_Account::class === $class_name ? new Get_Account( $api_client, $this->createMock( WC_Payments_Http::class ) ) : $request,
			10,
			2
		);
	}

	public function test_maybe_handle_onboarding_reset_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';

		// This is the flag indicating the account should be reset.
		$_GET['wcpay-reset-account'] = 'true';

		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => true, // Has finished initial KYC.
				'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
			]
		);
		// This should be in sync with the current account mode.
		WC_Payments_Onboarding_Service::set_test_mode( false );

		// The server needs to be connected.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		// Assert.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'delete_account' )
			->with( false )
			->willReturn( [ 'result' => 'success' ] );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_nox_flow' )
			->with(
				WC_Payments_Onboarding_Service::FROM_RESET_ACCOUNT,
				WC_Payments_Onboarding_Service::SOURCE_WCPAY_RESET_ACCOUNT,
			);
		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_reset_account_with_no_cache_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';

		// This is the flag indicating the account should be reset.
		$_GET['wcpay-reset-account'] = 'true';

		$this->cache_account_details( [] );
		// This should be in sync with the current account mode.
		WC_Payments_Onboarding_Service::set_test_mode( false );

		// The server needs to be connected.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		// Assert.
		$this->mock_api_client
			->expects( $this->never() )
			->method( 'delete_account' );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_nox_flow' )
			->with(
				WC_Payments_Onboarding_Service::FROM_RESET_ACCOUNT,
				WC_Payments_Onboarding_Service::SOURCE_WCPAY_RESET_ACCOUNT
			);
		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_set_up_jetpack_connection() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/some-bogus-page';
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter but be carried over.
		// Make sure important flags are carried over.
		$_GET['promo']      = 'incentive_id';
		$_GET['test_drive'] = 'true';
		$_GET['test_mode']  = '1'; // Some truthy value that will be carried over as `true`.

		// Even if we have connected account data, the Jetpack connection takes precedence.
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => true, // Has finished initial KYC.
				'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
			]
		);

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( false );

		// Assert.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'start_server_connection' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'wcpay-connect=connect-from' ),
					$this->stringContains( 'wcpay-connect-jetpack-success=1' ),
					$this->stringContains( 'promo=incentive_id' ),
					$this->stringContains( 'test_drive=true' ),
					$this->stringContains( 'test_mode=true' ),
					$this->stringContains( 'from=' . WC_Payments_Onboarding_Service::FROM_WPCOM_CONNECTION ),
					$this->stringContains( 'source=' . WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE )
				)
			);

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_init_stripe_onboarding() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';
		// We need to come from the onboarding wizard to initialize an account!
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE;
		// Make sure important flags are carried over.
		$_GET['promo'] = 'incentive_id';
		// There is no `test_mode` param and no test mode is set. It should end up as a live mode onboarding.

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn( [] ); // Empty array means no Stripe account connected.

		// Assert.
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_overview_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_connect_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_onboarding_wizard' );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_onboarding_data' )
			->with(
				true, // Whether to onboard in live mode or not.
				$this->logicalAnd(
					// It should be a connect link.
					$this->stringContains( 'wcpay-connect=' ),
					// It should have the correct from.
					$this->stringContains( 'from=' . WC_Payments_Onboarding_Service::FROM_STRIPE ),
					// It should carry over contextual params.
					$this->stringContains( 'promo=incentive_id' ),
				),
				$this->isType( 'array' ), // Site data.
				$this->isType( 'array' ), // User data.
				$this->isType( 'array' ), // Account data.
				$this->isType( 'array' ), // Actioned notes.
				false // Collect payout requirements.
			)
			->willReturn( [ 'url' => 'https://connect.stripe.com/something' ] );

		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to' )
			->with( 'https://connect.stripe.com/something' );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_init_embedded_kyc() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';
		// We need to come from the onboarding wizard to initialize an account!
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE;
		// Make sure important flags are carried over.
		$_GET['promo'] = 'incentive_id';
		// There is no `test_mode` param and no test mode is set. It should end up as a live mode onboarding.

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn( [] ); // Empty array means no Stripe account connected.

		// Assert.
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_overview_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_connect_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_onboarding_wizard' );

		// If embedded KYC is in progress, we expect different URL.
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'is_embedded_kyc_in_progress' )
			->willReturn( true );

		$this->mock_api_client
			->expects( $this->never() )
			->method( 'get_onboarding_data' );

		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to' )
			->with(
				$this->logicalOr(
					$this->stringContains( 'page=wc-admin&path=/payments/onboarding/kyc' ),
					$this->stringContains( 'page=wc-admin&path=%2Fpayments%2Fonboarding%2Fkyc' )
				)
			);

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_ensure_woopay_enabled_by_default_value_set_in_sandbox_mode_kyc() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// Configure the request to be in sandbox mode.
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		$_GET['test_mode']     = 'true';
		$_GET['from']          = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_onboarding_data' )
			->willReturn(
				[
					'url'                       => false,
					'woopay_enabled_by_default' => true,
				]
			);

		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'should_enable_woopay' )
			->willReturn( true );

		$original_value = get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		$this->assertFalse( $original_value );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_ensure_woopay_not_enabled_by_default_for_existing_live_accounts() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// Configure the request to be in sandbox mode.
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		$_GET['from']          = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_onboarding_data' )
			->willReturn(
				[
					'url'                       => false,
					'woopay_enabled_by_default' => true,
				]
			);

		$this->mock_onboarding_service
			->method( 'should_enable_woopay' )
			->willReturn( true );

		// A flag left by an earlier onboarding session must not survive either.
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_ensure_stale_woopay_default_dropped_when_new_account_onboarding_starts() {
		// Arrange: a WooPay default left by an earlier session, then a live onboarding for a new account
		// where the default does not apply.
		$this->set_is_admin( true );
		wp_set_current_user( 1 );
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		$_GET['from']          = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;
		$this->mock_jetpack_connection();
		$this->mock_api_client
			->method( 'get_onboarding_data' )
			->willReturn(
				[
					'url'                       => 'https://connect.stripe.com/something',
					'woopay_enabled_by_default' => false,
				]
			);
		$this->mock_onboarding_service->method( 'should_enable_woopay' )->willReturn( false );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_ensure_woopay_enabled_by_default_kept_after_payment_methods_selection_in_sandbox_mode() {
		// Arrange.
		$this->set_is_admin( true );
		wp_set_current_user( 1 );
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		$_GET['test_mode']     = 'true';
		$_GET['from']          = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;
		$this->mock_jetpack_connection();
		$this->mock_api_client
			->method( 'get_onboarding_data' )
			->willReturn(
				[
					'url'                       => false,
					'woopay_enabled_by_default' => true,
				]
			);
		$this->mock_onboarding_service->method( 'should_enable_woopay' )->willReturn( true );
		$this->mock_onboarding_service->method( 'get_capabilities_from_request' )->willReturn( [ 'card' => true ] );
		// Applying the selection turns WooPay off, which clears the flag.
		$this->mock_onboarding_service
			->method( 'update_enabled_payment_methods_ids' )
			->willReturnCallback(
				function () {
					delete_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT );
				}
			);

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert: the flag is decided after the selection, so it survives.
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_maybe_activate_woopay_does_not_enable_when_link_is_enabled() {
		wp_set_current_user( 1 );
		$_GET['wcpay-connection-success'] = '1';
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'platform_checkout', 'no' );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card', 'link' ] );

		$this->wcpay_account->maybe_activate_woopay();

		$this->assertSame( 'no', $gateway->get_option( 'platform_checkout' ) );
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_maybe_activate_woopay_enables_when_link_not_enabled() {
		wp_set_current_user( 1 );
		$_GET['wcpay-connection-success'] = '1';
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'platform_checkout', 'no' );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card' ] );

		$this->wcpay_account->maybe_activate_woopay();

		$this->assertSame( 'yes', $gateway->get_option( 'platform_checkout' ) );
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_maybe_activate_woopay_does_not_enable_for_logged_out_request() {
		wp_set_current_user( 0 );

		$this->assert_maybe_activate_woopay_leaves_woopay_off();
	}

	public function test_maybe_activate_woopay_does_not_enable_for_user_without_manage_woocommerce() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'subscriber' ] ) );

		$this->assert_maybe_activate_woopay_leaves_woopay_off();
	}

	public function test_maybe_activate_woopay_does_not_enable_during_ajax_request() {
		wp_set_current_user( 1 );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$this->assert_maybe_activate_woopay_leaves_woopay_off();
	}

	/**
	 * Runs maybe_activate_woopay() with the success param and transient set, and asserts it changed nothing.
	 */
	private function assert_maybe_activate_woopay_leaves_woopay_off(): void {
		$_GET['wcpay-connection-success'] = '1';
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'platform_checkout', 'no' );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card' ] );

		$this->wcpay_account->maybe_activate_woopay();

		$this->assertSame( 'no', $gateway->get_option( 'platform_checkout' ) );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_restore_test_drive_enabled_payment_methods_restores_link_and_forces_woopay_off() {
		set_transient(
			WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT,
			[ 'enabled_payment_methods' => [ 'card', 'link' ] ],
			HOUR_IN_SECONDS
		);

		$gateway = WC_Payments::get_gateway();
		// WooPay starting on simulates a live default; Link wins, so it must end off.
		$gateway->update_option( 'platform_checkout', 'yes' );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card' ] );

		$this->wcpay_account->restore_test_drive_enabled_payment_methods();

		$this->assertContains( 'link', $gateway->get_upe_enabled_payment_method_ids() );
		$this->assertSame( 'no', $gateway->get_option( 'platform_checkout' ) );
		$this->assertFalse( get_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT ) );
	}

	public function test_restore_test_drive_enabled_payment_methods_noop_when_transient_has_no_methods() {
		set_transient(
			WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT,
			[ 'capabilities' => [ 'woopay_payments' => [ 'requested' => 'true' ] ] ],
			HOUR_IN_SECONDS
		);

		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card' ] );

		$this->wcpay_account->restore_test_drive_enabled_payment_methods();

		$this->assertSame( [ 'card' ], $gateway->get_upe_enabled_payment_method_ids() );
	}

	public function test_restore_test_drive_enabled_payment_methods_noop_when_no_transient() {
		delete_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT );

		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'platform_checkout', 'yes' );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ 'card' ] );

		$this->wcpay_account->restore_test_drive_enabled_payment_methods();

		$this->assertSame( [ 'card' ], $gateway->get_upe_enabled_payment_method_ids() );
		$this->assertSame( 'yes', $gateway->get_option( 'platform_checkout' ) );
	}

	public function test_maybe_handle_onboarding_init_stripe_onboarding_existing_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';
		// We need to come from the onboarding wizard to initialize an account!
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.
		// Make sure important flags are carried over.
		$_GET['promo'] = 'incentive_id';
		// There is no `test_mode` param and no test mode is set.
		// It should end up as a live mode onboarding.

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn( [] ); // Empty array means no Stripe account connected.

		// Assert.
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_overview_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_connect_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_onboarding_wizard' );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_onboarding_data' )
			->with(
				true, // Whether to onboard in live mode or not.
				$this->logicalAnd(
				// It should be a connect link.
					$this->stringContains( 'wcpay-connect=' ),
					// It should have the correct from.
					$this->stringContains( 'from=' . WC_Payments_Onboarding_Service::FROM_STRIPE ),
					// It should carry over contextual params.
					$this->stringContains( 'promo=incentive_id' ),
				),
				$this->isType( 'array' ), // Site data.
				$this->isType( 'array' ), // User data.
				$this->isType( 'array' ), // Account data.
				$this->isType( 'array' ), // Actioned notes.
				false // Collect payout requirements.
			)
			->willReturn( [ 'url' => false ] ); // This means that an account already exits on the platform.

		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to' )
			->with(
				$this->logicalAnd(
				// It should be a connect link.
					$this->stringContains( 'wcpay-connect=' ),
					// It should have the correct from.
					$this->stringContains( 'from=' . WC_Payments_Onboarding_Service::FROM_STRIPE ),
					// It should carry over contextual params.
					$this->stringContains( 'promo=incentive_id' ),
					// It should have the connection success flag.
					$this->stringContains( 'wcpay-connection-success=1' )
				)
			);

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_init_stripe_onboarding_another_onboarding_started() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page'] = 'wc-admin';
		$_GET['path'] = '/payments/some-bogus-page';
		// We need to come from the onboarding wizard to initialize an account!
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_ONBOARDING_WIZARD;
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.
		// Make sure important flags are carried over.
		$_GET['promo'] = 'incentive_id';

		// There is another onboarding started.
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'is_onboarding_init_in_progress' )
			->willReturn( true );

		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Assert.
		$this->mock_redirect_service
			->expects( $this->atLeastOnce() )
			->method( 'redirect_to_connect_page' );

		$this->mock_api_client
			->expects( $this->never() )
			->method( 'get_onboarding_data' );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();
	}

	public function test_maybe_handle_onboarding_finalize_connection_via_connect_link_success_live_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// Make it a connect request.
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Make it a return from the Stripe KYC flow.
		$_GET['wcpay-state'] = 'bogus_state';
		$_GET['wcpay-mode']  = 'live';

		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/some-bogus-page';
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_STRIPE; // This should not matter.
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.

		// The state of Jetpack connection should not matter.
		$this->mock_jetpack_connection( false );

		// The onboarding state should match.
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, 'bogus_state', 100 );

		// The gateway starts off with no enabled or test mode value.
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'enabled', '' );
		$gateway->update_option( 'test_mode', '' );

		// No retired reminder clock has started.
		delete_option( 'wcpay_kyc_submitted_date' );

		// Assert.
		// We should redirect to the Overview page, not the Connect page.
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_connect_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_overview_page' )
			->with( WC_Payments_Onboarding_Service::FROM_STRIPE, $this->arrayHasKey( 'wcpay-connection-success' ) );

		// The account cache should be cleared.
		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'delete' )
			->with( Database_Cache::ACCOUNT_KEY );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		// The gateway is enabled and in the proper mode.
		$gateway = WC_Payments::get_gateway();
		$this->assertEquals( 'yes', $gateway->get_option( 'enabled' ) );
		$this->assertEquals( 'no', $gateway->get_option( 'test_mode' ) );

		// The state transient is deleted.
		$this->assertFalse( get_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT ) );

		// The retired reminder clock is not started.
		$this->assertFalse( get_option( 'wcpay_kyc_submitted_date' ) );
	}

	public function test_maybe_handle_onboarding_finalize_connection_via_non_connect_link_success_live_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// This is a non-connect request (i.e. don't set `wcpay-connect`).
		// Make it a return from the Stripe KYC flow.
		$_GET['wcpay-state'] = 'bogus_state';
		$_GET['wcpay-mode']  = 'live';

		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/some-bogus-page';
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_STRIPE; // This should not matter.
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.

		// The state of Jetpack connection should not matter.
		$this->mock_jetpack_connection( false );

		// The onboarding state should match.
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, 'bogus_state', 100 );

		// The gateway starts off with no enabled or test mode value.
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'enabled', '' );
		$gateway->update_option( 'test_mode', '' );

		// Assert.
		// We should redirect to the Overview page, not the Connect page.
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_connect_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_overview_page' )
			->with( WC_Payments_Onboarding_Service::FROM_STRIPE, $this->arrayHasKey( 'wcpay-connection-success' ) );

		// The account cache should be cleared.
		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'delete' )
			->with( Database_Cache::ACCOUNT_KEY );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		// The gateway is enabled and in the proper mode.
		$gateway = WC_Payments::get_gateway();
		$this->assertEquals( 'yes', $gateway->get_option( 'enabled' ) );
		$this->assertEquals( 'no', $gateway->get_option( 'test_mode' ) );

		// The state transient is deleted.
		$this->assertFalse( get_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT ) );
	}

	public function test_maybe_handle_onboarding_finalize_connection_via_connect_link_success_test_account() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// Make it a connect request.
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Make it a return from the Stripe KYC flow.
		$_GET['wcpay-state'] = 'bogus_state';
		$_GET['wcpay-mode']  = 'test';

		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/some-bogus-page';
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_STRIPE; // This should not matter.
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.

		// The state of Jetpack connection should not matter.
		$this->mock_jetpack_connection( false );

		// The onboarding state should match.
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, 'bogus_state', 100 );

		// The gateway starts off with no enabled or test mode value.
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'enabled', '' );
		$gateway->update_option( 'test_mode', '' );

		// Assert.
		// We should redirect to the Overview page, not the Connect page.
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_connect_page' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_overview_page' )
			->with( WC_Payments_Onboarding_Service::FROM_STRIPE, $this->arrayHasKey( 'wcpay-connection-success' ) );

		// The account cache should be cleared.
		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'delete' )
			->with( Database_Cache::ACCOUNT_KEY );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		// The gateway is enabled and in the proper mode.
		$gateway = WC_Payments::get_gateway();
		$this->assertEquals( 'yes', $gateway->get_option( 'enabled' ) );
		$this->assertEquals( 'yes', $gateway->get_option( 'test_mode' ) );

		// The state transient is deleted.
		$this->assertFalse( get_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT ) );
	}

	public function test_maybe_handle_onboarding_finalize_connection_via_connect_link_error_state_mismatch() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// Make it a connect request.
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Make it a return from the Stripe KYC flow.
		$_GET['wcpay-state'] = 'bogus_state';
		$_GET['wcpay-mode']  = 'live';

		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/some-bogus-page';
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_STRIPE; // This should not matter.
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.

		// The state of Jetpack connection should not matter.
		$this->mock_jetpack_connection( false );

		// The onboarding state should NOT match.
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, 'bogus_state_mismatch', 100 );

		// The gateway starts off with no enabled or test mode value.
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'enabled', '' );
		$gateway->update_option( 'test_mode', '' );

		// Assert.
		// We should redirect to the Connect page with an error, not the Overview page.
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_connect_page' )
			->with( 'There was a problem processing your account data. Please try again.' );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_overview_page' );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		// The gateway is NOT enabled.
		$this->assertEquals( '', $gateway->get_option( 'enabled' ) );
		$this->assertEquals( '', $gateway->get_option( 'test_mode' ) );
	}

	public function test_maybe_handle_onboarding_finalize_connection_via_connect_link_connection_error() {
		// Arrange.
		// We need to be in the WP admin dashboard.
		$this->set_is_admin( true );
		// Test as an admin user.
		wp_set_current_user( 1 );

		// Make it a connect request.
		$_GET['wcpay-connect'] = 'connect-from';
		$_REQUEST['_wpnonce']  = wp_create_nonce( 'wcpay-connect' );
		// Make it a return from the Stripe KYC flow.
		$_GET['wcpay-state'] = 'bogus_state';
		$_GET['wcpay-mode']  = 'live';
		// Put in the connection error param.
		$_GET['wcpay-connection-error'] = '1';

		// Set the request as if the user is on some bogus page. It doesn't matter.
		$_GET['page']   = 'wc-admin';
		$_GET['path']   = '/payments/some-bogus-page';
		$_GET['from']   = WC_Payments_Onboarding_Service::FROM_STRIPE; // This should not matter.
		$_GET['source'] = WC_Payments_Onboarding_Service::SOURCE_WCADMIN_INCENTIVE_PAGE; // This should not matter.

		// The state of Jetpack connection should not matter.
		$this->mock_jetpack_connection( false );

		// The onboarding state should match.
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, 'bogus_state', 100 );

		// The gateway starts off with no enabled or test mode value.
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'enabled', '' );
		$gateway->update_option( 'test_mode', '' );

		// Assert.
		// We should redirect to the Connect page with an error parameter, not the Overview page.
		$this->mock_redirect_service
			->expects( $this->once() )
			->method( 'redirect_to_connect_page' )
			->with( '', WC_Payments_Onboarding_Service::FROM_STRIPE, $this->arrayHasKey( 'wcpay-connection-error' ) );
		$this->mock_redirect_service
			->expects( $this->never() )
			->method( 'redirect_to_overview_page' );

		// Act.
		$this->wcpay_account->maybe_handle_onboarding();

		// Assert.
		// The gateway is enabled in the proper mode.
		$this->assertEquals( 'yes', $gateway->get_option( 'enabled' ) );
		$this->assertEquals( 'no', $gateway->get_option( 'test_mode' ) );
	}

	public function test_maybe_redirect_after_plugin_activation_stripe_disconnected_redirects() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'wcpay_account_not_found', 401 )
			);

		$this->assertTrue( $this->wcpay_account->maybe_redirect_after_plugin_activation() );
		$this->assertFalse( WC_Payments_Account::is_on_boarding_disabled() );
		// The option should be updated.
		$this->assertFalse( (bool) get_option( 'wcpay_should_redirect_to_onboarding', false ) );

		remove_filter( 'user_has_cap', $cb );
	}

	public function test_maybe_redirect_after_plugin_activation_stripe_disconnected_and_onboarding_disabled_redirects() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception(
					'test',
					'wcpay_on_boarding_disabled',
					401
				)
			);

		$this->assertTrue( $this->wcpay_account->maybe_redirect_after_plugin_activation() );
		$this->assertTrue( WC_Payments_Account::is_on_boarding_disabled() );
		// The option should be updated.
		$this->assertFalse( (bool) get_option( 'wcpay_should_redirect_to_onboarding', false ) );

		remove_filter( 'user_has_cap', $cb );
	}

	public function test_maybe_redirect_after_plugin_activation_account_error() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new Exception()
			);

		try {
			$this->wcpay_account->maybe_redirect_after_plugin_activation();
		} catch ( Exception $e ) {
			remove_filter( 'user_has_cap', $cb );
			// The option should be updated even though the account check failed.
			$this->assertFalse( (bool) get_option( 'wcpay_should_redirect_to_onboarding', false ) );
			return;
		}

		$this->fail( 'The account error should be rethrown.' );
	}

	public function test_maybe_redirect_after_plugin_activation_account_valid() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
						'details_submitted'        => true, // Has finished initial KYC.
						'capabilities'             => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
					]
				)
			);

		$this->assertFalse( $this->wcpay_account->maybe_redirect_after_plugin_activation() );
		// The option should be updated.
		$this->assertFalse( (bool) get_option( 'wcpay_should_redirect_to_onboarding', false ) );

		remove_filter( 'user_has_cap', $cb );
	}

	public function test_maybe_redirect_after_plugin_activation_with_non_admin_user() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( false );
		add_filter( 'user_has_cap', $cb );

		$this->mock_wcpay_request( Get_Account::class, 0 );

		$this->assertFalse( $this->wcpay_account->maybe_redirect_after_plugin_activation() );
		// The option should NOT be updated.
		$this->assertTrue( (bool) get_option( 'wcpay_should_redirect_to_onboarding', false ) );

		remove_filter( 'user_has_cap', $cb );
	}

	public function test_maybe_redirect_after_plugin_activation_checks_the_account_once() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
						'details_submitted'        => true, // Has finished initial KYC.
						'capabilities'             => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
					]
				)
			);

		$this->assertFalse( $this->wcpay_account->maybe_redirect_after_plugin_activation() );
		// call the method twice but use the mock_wcpay_request to make sure the account has been retrieved only once.
		$this->assertFalse( $this->wcpay_account->maybe_redirect_after_plugin_activation() );
		// The option should be updated.
		$this->assertFalse( (bool) get_option( 'wcpay_should_redirect_to_onboarding', false ) );

		remove_filter( 'user_has_cap', $cb );
	}

	public function test_maybe_redirect_after_plugin_activation_returns_true_and_onboarding_re_enabled() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// We will call get_account_data twice. The first call will tell us no account is connected and that on-boarding
		// is disabled. The second call will just tell us that no account is connected (i.e. on-boarding was
		// re-enabled).
		$request1 = $this->mock_wcpay_request( Get_Account::class );
		$request1
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception(
					'test',
					'wcpay_on_boarding_disabled',
					401
				)
			);

		$request2 = $this->mock_wcpay_request( Get_Account::class );
		$request2->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
					]
				)
			);

		// Simulate the account details cache not being there and then timing out.
		$this->mock_empty_cache();

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		// First call, on-boarding is disabled.
		$this->wcpay_account->maybe_redirect_after_plugin_activation();
		$this->assertTrue( WC_Payments_Account::is_on_boarding_disabled() );

		// Simulate the situation where the redirect has not happened yet.
		update_option( 'wcpay_should_redirect_to_onboarding', true );

		// Second call, on-boarding re-enabled.
		$this->wcpay_account->maybe_redirect_after_plugin_activation();
		$this->assertFalse( WC_Payments_Account::is_on_boarding_disabled() );

		remove_filter( 'user_has_cap', $cb );
	}

	public function test_maybe_redirect_to_wcpay_connect_do_redirect() {
		$locations = $this->run_connect_reminder( 1, '/payments/connect', false );

		$this->assertCount( 1, $locations );
		[ $destination, $arguments ] = array_pad( explode( '?', $locations[0], 2 ), 2, '' );
		$this->assertSame( admin_url( 'admin.php' ), $destination );
		parse_str( $arguments, $query );
		$this->assertSame( '1', $query['wcpay-connect'] ?? null );
		$this->assertSame( 'WCPAY_KYC_REMINDER', $query['from'] ?? null );

		$previous_user_id = get_current_user_id();
		wp_set_current_user( 1 );
		try {
			$this->assertNotFalse( wp_verify_nonce( $query['_wpnonce'] ?? '', 'wcpay-connect' ) );
		} finally {
			wp_set_current_user( $previous_user_id );
		}
	}

	public function test_maybe_redirect_to_wcpay_connect_unauthorized_user() {
		$editor_user = $this->factory()->user->create( [ 'role' => 'editor' ] );

		$this->assertSame( [], $this->run_connect_reminder( $editor_user, '/payments/connect', false ) );
	}

	public function test_maybe_redirect_to_wcpay_connect_doing_ajax() {
		$this->assertSame( [], $this->run_connect_reminder( 1, '/payments/connect', true ) );
	}

	public function test_maybe_redirect_to_wcpay_connect_wrong_page() {
		$this->assertSame( [], $this->run_connect_reminder( 1, '/payments/overview', false ) );
	}

	/**
	 * Invoke the automatic Connect reminder for the given page and user.
	 *
	 * @param int    $user_id The requesting user's ID.
	 * @param string $path The WooCommerce Admin page path.
	 * @param bool   $is_ajax Whether the request is AJAX.
	 * @return string[] Requested destinations.
	 */
	private function run_connect_reminder( int $user_id, string $path, bool $is_ajax ): array {
		$previous_request = array_intersect_key( $GLOBALS, [ '_GET' => true ] );
		$previous_user_id = get_current_user_id();
		$ajax             = static fn () => $is_ajax;
		add_filter( 'wp_doing_ajax', $ajax, PHP_INT_MAX );

		try {
			wp_set_current_user( $user_id );
			$_GET = [
				'page'                   => 'wc-admin',
				'path'                   => $path,
				'wcpay-connect-redirect' => '1',
			];

			return $this->capture_redirect_requests( static fn ( $account ) => $account->maybe_redirect_by_get_param() );
		} finally {
			remove_filter( 'wp_doing_ajax', $ajax, PHP_INT_MAX );
			$this->restore_request_globals( $previous_request, '_GET' );
			wp_set_current_user( $previous_user_id );
		}
	}

	/**
	 * Restore the request slots, including ones that were absent or present with null.
	 *
	 * @param array  $previous Captured request globals.
	 * @param string ...$keys Names of the globals this fixture owns.
	 */
	private function restore_request_globals( array $previous, string ...$keys ): void {
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $previous ) ) {
				$GLOBALS[ $key ] = $previous[ $key ];
			} else {
				unset( $GLOBALS[ $key ] );
			}
		}
	}

	/**
	 * Capture the destination requested from the redirect service before the terminal redirect.
	 *
	 * @param callable $act Account action under test.
	 * @return string[] Requested destinations.
	 */
	private function capture_redirect_requests( callable $act ): array {
		$locations        = [];
		$redirect_service = $this->getMockBuilder( WC_Payments_Redirect_Service::class )
			->onlyMethods( [ 'redirect_to' ] )
			->setConstructorArgs( [ $this->mock_api_client ] )
			->getMock();
		$redirect_service->method( 'redirect_to' )->willReturnCallback(
			static function ( string $location ) use ( &$locations ): void {
				$locations[] = $location;
			}
		);

		$act( new WC_Payments_Account( $this->mock_api_client, $this->mock_database_cache, $this->mock_action_scheduler_service, $this->mock_onboarding_service, $redirect_service ) );

		return $locations;
	}

	/**
	 * @dataProvider data_maybe_redirect_from_onboarding_page
	 */
	public function test_maybe_redirect_from_onboarding_page( $expected_redirect_to_count, $expected_method, $stripe_account_connected, $has_working_jetpack_connection, $get_params, $details_submitted = true ) {
		// Arrange.
		wp_set_current_user( 1 );
		$_GET = $get_params;

		if ( $stripe_account_connected ) {
			$this->cache_account_details(
				[
					'account_id'        => 'acc_test',
					'is_live'           => true,
					'details_submitted' => $details_submitted, // Whether it has finished initial KYC or not.
					'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.

				]
			);
		}

		$this->mock_jetpack_connection( $has_working_jetpack_connection );

		// Assert.
		$this->mock_redirect_service->expects( $this->exactly( $expected_redirect_to_count ) )->method( $expected_method );

		// Act.
		$this->wcpay_account->maybe_redirect_from_onboarding_wizard_page();
	}

	/**
	 * Data provider for test_maybe_redirect_from_onboarding_page
	 */
	public function data_maybe_redirect_from_onboarding_page() {
		return [
			'no_get_params'                             => [
				0,
				'redirect_to_nox_flow',
				false,
				true,
				[],
			],
			'missing_param'                             => [
				0,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-admin',
				],
			],
			'incorrect_param'                           => [
				0,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-settings',
					'path' => '/payments/onboarding',
				],
			],
			'empty_path_param'                          => [
				0,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-admin',
					'path' => '',
				],
			],
			'incorrect_path_param'                      => [
				0,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/does-not-exist',
				],
			],
			'server_not_connected'                      => [
				1,
				'redirect_to_nox_flow',
				false,
				false,
				[
					'page' => 'wc-admin',
					'path' => '/payments/onboarding',
				],
			],
			'stripe not connected'                      => [
				0,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/onboarding',
				],
			],
			'stripe connected, but partially onboarded' => [
				1,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/onboarding',
				],
				false,
			],
			'happy_path'                                => [
				1,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/onboarding',
				],
			],
		];
	}

	/**
	 * @dataProvider data_maybe_redirect_from_settings_page
	 */
	public function test_maybe_redirect_from_settings_page( $expected_redirect_to_count, $expected_method, $stripe_account_connected, $has_working_jetpack_connection, $get_params, $details_submitted = true ) {
		// Arrange.
		wp_set_current_user( 1 );
		$_GET = $get_params;

		if ( $stripe_account_connected ) {
			$this->cache_account_details(
				[
					'account_id'        => 'acc_test',
					'is_live'           => true,
					'details_submitted' => $details_submitted, // Whether it finished the initial KYC or not.
					'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
				]
			);
		}

		$this->mock_jetpack_connection( $has_working_jetpack_connection );

		// Assert.
		$this->mock_redirect_service->expects( $this->exactly( $expected_redirect_to_count ) )->method( $expected_method );

		// Act.
		$this->wcpay_account->maybe_redirect_from_settings_page();
	}

	/**
	 * Data provider for test_maybe_redirect_from_settings_page
	 */
	public function data_maybe_redirect_from_settings_page() {
		return [
			'no_get_params'                            => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[],
			],
			'missing_param'                            => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-settings',
					'tab'  => 'checkout',
				],
			],
			'incorrect_param'                          => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'wrong_section',
				],
			],
			'server_not_connected'                     => [
				1,
				'redirect_to_nox_flow',
				true,
				false,
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
				],
			],
			'stripe_not_connected'                     => [
				1,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
				],
			],
			'stripe_connected_but_partially_onboarded' => [
				1,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
				],
				false,
			],
			'happy_path'                               => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page'    => 'wc-settings',
					'tab'     => 'checkout',
					'section' => 'woocommerce_payments',
				],
			],
			'new_settings_screen_server_not_connected' => [
				1,
				'redirect_to_nox_flow',
				true,
				false,
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments',
				],
			],
			'new_settings_screen_stripe_not_connected' => [
				1,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments',
				],
			],
			'new_settings_screen_subpage_stripe_not_connected' => [
				1,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments/woopay',
				],
			],
			'new_settings_screen_other_gateway'        => [
				0,
				'redirect_to_nox_flow',
				false,
				false,
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/cheque',
				],
			],
			'new_settings_screen_happy_path'           => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-settings-screen-wp-admin',
					'p'    => '/settings/payments/woopayments',
				],
			],
		];
	}

	/**
	 * @dataProvider data_maybe_redirect_from_connect_page
	 */
	public function test_maybe_redirect_from_connect_page( $expected_redirect_to_count, $expected_method, $stripe_account_connected, $has_working_jetpack_connection, $get_params, $details_submitted = true ) {
		// Arrange.
		wp_set_current_user( 1 );
		$_GET = $get_params;

		if ( $stripe_account_connected ) {
			$this->cache_account_details(
				[
					'account_id'        => 'acc_test',
					'is_live'           => true,
					'details_submitted' => $details_submitted, // Whether it finished the initial KYC or not.
					'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
				]
			);
		}

		$this->mock_jetpack_connection( $has_working_jetpack_connection );

		// Assert.
		$this->mock_redirect_service->expects( $this->exactly( $expected_redirect_to_count ) )->method( $expected_method );

		// Act.
		$this->wcpay_account->maybe_redirect_from_connect_page();
	}

	/**
	 * Data provider for test_maybe_redirect_from_connect_page
	 */
	public function data_maybe_redirect_from_connect_page() {
		return [
			'no_get_params'                            => [
				0,
				'redirect_to_overview_page',
				true,
				true,
				[],
			],
			'missing_param'                            => [
				0,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-admin',
				],
			],
			'incorrect_param'                          => [
				0,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-settings',
					'path' => '/payments/connect',
				],
			],
			'empty_path_param'                         => [
				0,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '',
				],
			],
			'incorrect_path_param'                     => [
				0,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/does-not-exist',
				],
			],
			'server_not_connected'                     => [
				0,
				'redirect_to_overview_page',
				true,
				false,
				[
					'page' => 'wc-admin',
					'path' => '/payments/connect',
				],
			],
			'stripe_not_connected'                     => [
				0,
				'redirect_to_overview_page',
				false,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/connect',
				],
			],
			'stripe_connected_but_partially_onboarded' => [
				0,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/connect',
				],
				false,
			],
			'happy_path'                               => [
				1,
				'redirect_to_overview_page',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/connect',
				],
			],
		];
	}

	public function test_accelerated_onboarding_treatment_redirects_to_nox_flow() {
		$this->arrange_task_list_origin_with_partial_kyc();

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->method( 'get_variation' )->willReturn( Onboarding_Experiment::VARIATION_TREATMENT );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_wcpay_connect' );

		$this->assertTrue( $this->wcpay_account->maybe_redirect_from_connect_page() );
	}

	public function test_accelerated_onboarding_control_falls_through_to_existing_connect_redirect() {
		$this->arrange_task_list_origin_with_partial_kyc();

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->method( 'get_variation' )->willReturn( Onboarding_Experiment::VARIATION_CONTROL );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_wcpay_connect' );

		$this->assertTrue( $this->wcpay_account->maybe_redirect_from_connect_page() );
	}

	public function test_accelerated_onboarding_skipped_when_details_submitted() {
		wp_set_current_user( 1 );
		$_GET = [
			'page' => 'wc-settings',
			'tab'  => 'checkout',
			'from' => WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
		];
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => true,
				'capabilities'      => [ 'card_payments' => 'active' ],
			]
		);
		$this->mock_jetpack_connection( true );

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->expects( $this->never() )->method( 'get_variation' );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );

		$this->assertFalse( $this->wcpay_account->maybe_redirect_from_payments_settings_to_onboarding() );
	}

	public function test_accelerated_onboarding_does_not_fire_for_nox_in_context_origin() {
		wp_set_current_user( 1 );
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/connect',
			'from' => WC_Payments_Onboarding_Service::FROM_WCADMIN_NOX_IN_CONTEXT,
		];
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => false,
				'capabilities'      => [ 'card_payments' => 'requested' ],
			]
		);
		$this->mock_jetpack_connection( false );

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->expects( $this->never() )->method( 'get_variation' );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_wcpay_connect' );

		$this->wcpay_account->maybe_redirect_from_connect_page();
	}

	private function arrange_task_list_origin_with_partial_kyc() {
		wp_set_current_user( 1 );
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/connect',
			'from' => WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
		];
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => false,
				'capabilities'      => [ 'card_payments' => 'requested' ],
			]
		);
		$this->mock_jetpack_connection( false );
	}

	public function test_redirect_from_payments_settings_treatment_redirects_to_nox_flow() {
		$this->arrange_settings_url_task_list_origin_with_partial_kyc();

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->method( 'get_variation' )->willReturn( Onboarding_Experiment::VARIATION_TREATMENT );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_nox_flow' );

		$this->assertTrue( $this->wcpay_account->maybe_redirect_from_payments_settings_to_onboarding() );
	}

	public function test_redirect_from_payments_settings_control_falls_through() {
		$this->arrange_settings_url_task_list_origin_with_partial_kyc();

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->method( 'get_variation' )->willReturn( Onboarding_Experiment::VARIATION_CONTROL );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );

		$this->assertFalse( $this->wcpay_account->maybe_redirect_from_payments_settings_to_onboarding() );
	}

	public function test_redirect_from_payments_settings_skips_when_section_param_present() {
		wp_set_current_user( 1 );
		$_GET = [
			'page'    => 'wc-settings',
			'tab'     => 'checkout',
			'section' => 'woocommerce_payments',
			'from'    => WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
		];

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->expects( $this->never() )->method( 'get_variation' );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );

		$this->assertFalse( $this->wcpay_account->maybe_redirect_from_payments_settings_to_onboarding() );
	}

	public function test_redirect_from_payments_settings_skips_when_path_param_present() {
		wp_set_current_user( 1 );
		$_GET = [
			'page' => 'wc-settings',
			'tab'  => 'checkout',
			'path' => '/woopayments/onboarding',
			'from' => WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
		];

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->expects( $this->never() )->method( 'get_variation' );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );

		$this->assertFalse( $this->wcpay_account->maybe_redirect_from_payments_settings_to_onboarding() );
	}

	public function test_redirect_from_payments_settings_skips_without_task_list_origin() {
		wp_set_current_user( 1 );
		$_GET = [
			'page' => 'wc-settings',
			'tab'  => 'checkout',
		];

		$experiment = $this->createMock( Onboarding_Experiment::class );
		$experiment->expects( $this->never() )->method( 'get_variation' );
		WC_Payments::set_onboarding_experiment( $experiment );

		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );

		$this->assertFalse( $this->wcpay_account->maybe_redirect_from_payments_settings_to_onboarding() );
	}

	private function arrange_settings_url_task_list_origin_with_partial_kyc() {
		wp_set_current_user( 1 );
		$_GET = [
			'page' => 'wc-settings',
			'tab'  => 'checkout',
			'from' => WC_Payments_Onboarding_Service::FROM_WCADMIN_PAYMENTS_TASK,
		];
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => false,
				'capabilities'      => [ 'card_payments' => 'requested' ],
			]
		);
	}

	/**
	 * @dataProvider data_maybe_redirect_from_overview_page
	 */
	public function test_maybe_redirect_from_overview_page( $expected_redirect_to_count, $expected_method, $stripe_account_connected, $has_working_jetpack_connection, $get_params, $details_submitted = true ) {
		// Arrange.
		wp_set_current_user( 1 );
		$_GET = $get_params;

		if ( $stripe_account_connected ) {
			$this->cache_account_details(
				[
					'account_id'        => 'acc_test',
					'is_live'           => true,
					'details_submitted' => $details_submitted, // Whether it finished the initial KYC or not.
					'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
				]
			);
		}

		$this->mock_jetpack_connection( $has_working_jetpack_connection );

		// Assert.
		$this->mock_redirect_service->expects( $this->exactly( $expected_redirect_to_count ) )->method( $expected_method );

		// Act.
		$this->wcpay_account->maybe_redirect_from_overview_page();
	}

	/**
	 * Data provider for test_maybe_redirect_from_overview_page
	 */
	public function data_maybe_redirect_from_overview_page() {
		return [
			'no_get_params'                            => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[],
			],
			'missing_param'                            => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-admin',
				],
			],
			'incorrect_param'                          => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-settings',
					'path' => '/payments/connect',
				],
			],
			'empty_path_param'                         => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '',
				],
			],
			'incorrect_path_param'                     => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/does-not-exist',
				],
			],
			'server_not_connected'                     => [
				1,
				'redirect_to_nox_flow',
				true,
				false,
				[
					'page' => 'wc-admin',
					'path' => '/payments/overview',
				],
			],
			'stripe_not_connected'                     => [
				1,
				'redirect_to_nox_flow',
				false,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/overview',
				],
			],
			'stripe_connected_but_partially_onboarded' => [
				1,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/overview',
				],
				false,
			],
			'happy_path'                               => [
				0,
				'redirect_to_nox_flow',
				true,
				true,
				[
					'page' => 'wc-admin',
					'path' => '/payments/overview',
				],
			],
		];
	}

	public function test_maybe_redirect_from_connect_page_redirects_and_maybe_redirect_from_overview_page_doesnt() {
		// Arrange.
		wp_set_current_user( 1 );

		// The account is valid.
		$this->cache_account_details(
			[
				'account_id'        => 'acc_test',
				'is_live'           => true,
				'details_submitted' => true, // Whether it finished the initial KYC or not.
				'capabilities'      => [ 'card_payments' => 'requested' ], // Has the minimum capabilities to be considered valid.
			]
		);

		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// Assert.
		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_overview_page' );
		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_nox_flow' );

		// Act.
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/connect',
		];
		$this->wcpay_account->maybe_redirect_from_connect_page();
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/overview',
		];
		$this->wcpay_account->maybe_redirect_from_overview_page();
	}

	/**
	 * Test that maybe_redirect_from_connect_page redirects and maybe_redirect_from_overview_page doesn't when
	 * either the WPCOM/Jetpack connection is not working or the account is not valid.
	 *
	 * @dataProvider data_test_maybe_redirect_from_overview_page_redirects_and_maybe_redirect_from_connect_page_doesnt
	 */
	public function test_maybe_redirect_from_overview_page_redirects_and_maybe_redirect_from_connect_page_doesnt( $has_working_jetpack_connection, $is_stripe_connected, $details_submitted, $required_capabilities ) {
		// Arrange.
		wp_set_current_user( 1 );

		if ( $is_stripe_connected ) {
			$this->cache_account_details(
				[
					'account_id'        => 'acc_test',
					'is_live'           => true,
					'details_submitted' => $details_submitted, // Whether it finished the initial KYC or not.
					'capabilities'      => $required_capabilities ? [ 'card_payments' => 'requested' ] : [],
				]
			);
		} else {
			$this->cache_account_details( [] );
		}

		$this->mock_jetpack_connection( $has_working_jetpack_connection );

		// Assert.
		$this->mock_redirect_service->expects( $this->once() )->method( 'redirect_to_nox_flow' );
		$this->mock_redirect_service->expects( $this->never() )->method( 'redirect_to_overview_page' );

		// Act.
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/overview',
		];
		$this->wcpay_account->maybe_redirect_from_overview_page();
		$_GET = [
			'page' => 'wc-admin',
			'path' => '/payments/connect',
		];
		$this->wcpay_account->maybe_redirect_from_connect_page();
	}

	/**
	 * Data provider for data_test_maybe_redirect_from_overview_page_redirects_and_maybe_redirect_from_connect_page_doesnt.
	 *
	 * @return array[]
	 */
	public function data_test_maybe_redirect_from_overview_page_redirects_and_maybe_redirect_from_connect_page_doesnt() {
		return [
			'no_jetpack_connection'                      => [
				false,
				true,
				true,
				true,
			],
			'no_stripe_account'                          => [
				true,
				false,
				true,
				true,
			],
			'partially_onboarded_account'                => [
				true,
				true,
				false,
				true,
			],
			'account_with_missing_required_capabilities' => [
				true,
				true,
				true,
				false,
			],
		];
	}

	public function test_try_is_stripe_connected_returns_true_when_connected() {
		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
					]
				)
			);

		$this->assertTrue( $this->wcpay_account->try_is_stripe_connected() );
	}

	/**
	 * @dataProvider data_has_working_jetpack_connection

	 */
	public function test_has_working_jetpack_connection( $server_connected, $has_owner, $expected ) {
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( $server_connected );

		$this->mock_api_client
			->method( 'has_server_connection_owner' )
			->willReturn( $has_owner );

		$this->assertEquals( $expected, $this->wcpay_account->has_working_jetpack_connection() );
	}

	/**
	 * Data provider for test_has_working_jetpack_connection.
	 *
	 * @return array
	 */
	public function data_has_working_jetpack_connection(): array {
		return [
			'Not connected'                     => [
				false,
				true,
				false,
			],
			'Connected but no connection owner' => [
				true,
				false,
				false,
			],
			'Working connection'                => [
				true,
				true,
				true,
			],
		];
	}

	public function test_try_is_stripe_connected_throws() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'server_error', 500 )
			);

		// Server exception is masked by generic exception.
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Failed to detect connection status' );

		$this->wcpay_account->try_is_stripe_connected();
	}

	public function test_try_is_stripe_connected_returns_false() {
		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'wcpay_account_not_found', 401 )
			);

		$this->assertFalse( $this->wcpay_account->try_is_stripe_connected() );
	}

	public function test_is_stripe_connected_returns_true_when_connected() {
		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
					]
				)
			);

		$this->assertTrue( $this->wcpay_account->is_stripe_connected( false ) );
	}

	/**
	 * @dataProvider provider_is_stripe_connected_on_error
	 */
	public function test_is_stripe_connected_returns_on_error_value_on_error( bool $on_error, bool $expected ) {
		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'server_error', 500 )
			);

		$this->assertSame( $expected, $this->wcpay_account->is_stripe_connected( $on_error ) );
	}

	public function provider_is_stripe_connected_on_error(): array {
		return [
			'on_error false' => [ false, false ],
			'on_error true'  => [ true, true ],
		];
	}

	public function test_is_stripe_connected_returns_false_when_not_connected() {
		// The WPCOM/Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'wcpay_account_not_found', 401 )
			);

		$this->assertFalse( $this->wcpay_account->is_stripe_connected( false ) );
	}

	public function test_is_stripe_account_valid_when_not_connected() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'test', 'wcpay_mock', 500 ) );

		$this->assertFalse( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_is_stripe_account_valid_when_empty_account_data() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response( [] )
			);

		$this->assertFalse( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_is_stripe_account_valid_when_details_not_submitted() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_live_',
					'test_publishable_key'     => 'pk_test_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'details_submitted'        => false, // Has NOT finished initial KYC.
					'capabilities'             => [ 'card_payments' => 'requested' ],
				]
			);

		$this->assertFalse( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_is_stripe_account_valid_when_capability_unrequested() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_live_',
					'test_publishable_key'     => 'pk_test_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'details_submitted'        => true, // Has finished initial KYC.
					'capabilities'             => [
						'card_payments' => 'unrequested',
					],
				]
			);

		$this->assertFalse( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_is_stripe_account_valid_when_capability_requested() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_live_',
					'test_publishable_key'     => 'pk_test_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'details_submitted'        => true, // Has finished initial KYC.
					'capabilities'             => [
						'card_payments' => 'requested',
					],
				]
			);

		$this->assertTrue( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_is_stripe_account_valid_when_capability_active() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_live_',
					'test_publishable_key'     => 'pk_test_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'details_submitted'        => true, // Has finished initial KYC.
					'capabilities'             => [
						'card_payments' => 'active',
					],
				]
			);

		$this->assertTrue( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_is_stripe_account_valid_when_capability_pending_verification() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_live_',
					'test_publishable_key'     => 'pk_test_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'details_submitted'        => true, // Has finished initial KYC.
					'capabilities'             => [
						'card_payments' => 'pending_verification',
					],
				]
			);

		$this->assertTrue( $this->wcpay_account->is_stripe_account_valid() );
	}

	public function test_get_publishable_key_returns_for_live() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_live_',
						'test_publishable_key'     => 'pk_test_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
					]
				)
			);

		$this->assertEquals( 'pk_live_', $this->wcpay_account->get_publishable_key( false ) );
	}

	public function test_get_publishable_key_returns_for_test() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_live_',
						'test_publishable_key'     => 'pk_test_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
					]
				)
			);

		$this->assertEquals( 'pk_test_', $this->wcpay_account->get_publishable_key( true ) );
	}

	public function test_get_publishable_key_throws() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'test', 123 )
			);

		$this->assertNull( $this->wcpay_account->get_publishable_key( true ) );
	}

	public function test_get_stripe_account_id() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_live_',
						'test_publishable_key'     => 'pk_test_',
						'has_pending_requirements' => true,
						'current_deadline'         => 12345,
						'is_live'                  => true,
					]
				)
			);

		$this->assertEquals( 'acc_test', $this->wcpay_account->get_stripe_account_id() );
	}

	public function test_get_stripe_account_id_throws() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'test', 123 )
			);

		$this->assertNull( $this->wcpay_account->get_stripe_account_id() );
	}

	public function test_get_account_status_data_includes_business_name_and_account_id() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->cache_account_details(
			[
				'account_id'       => 'acct_wcpay_123',
				'is_live'          => true,
				'status'           => 'complete',
				'payments_enabled' => true,
				'business_profile' => [
					'name' => 'Aperture Science LLC',
				],
			]
		);

		$account_status_data = $this->wcpay_account->get_account_status_data();

		$this->assertSame( 'Aperture Science LLC', $account_status_data['businessName'] );
		$this->assertSame( 'acct_wcpay_123', $account_status_data['accountId'] );
	}

	public function test_get_account_status_data_returns_only_error_for_missing_account() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->cache_account_details( [] );

		$this->assertSame( [ 'error' => true ], $this->wcpay_account->get_account_status_data() );
	}

	public function test_try_is_stripe_connected_returns_true_when_connected_with_test_account_in_dev_mode() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// enable dev mode.
		WC_Payments::mode()->dev();

		// cache a dev account.
		$this->cache_account_details(
			[
				'account_id'               => 'acc_test',
				'live_publishable_key'     => 'pk_test_',
				'test_publishable_key'     => 'pk_live_',
				'has_pending_requirements' => true,
				'current_deadline'         => 12345,
				'is_live'                  => false,
			]
		);

		// cached value should be used and the api should never be called.
		$this->mock_wcpay_request( Get_Account::class, 0 );

		$this->assertTrue( $this->wcpay_account->try_is_stripe_connected() );
	}

	public function test_try_is_stripe_connected_returns_false_when_connected_with_dev_account_in_live_mode() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// disable dev mode.
		WC_Payments::mode()->live();

		// cache a dev account.
		$this->cache_account_details(
			[
				'account_id'               => 'acc_test',
				'live_publishable_key'     => 'pk_test_',
				'test_publishable_key'     => 'pk_live_',
				'has_pending_requirements' => true,
				'current_deadline'         => 12345,
				'is_live'                  => false,
			]
		);

		// cached value should be ignored and the api should return not-connected.
		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'test', 'wcpay_account_not_found', 401 )
			);

		$this->assertFalse( $this->wcpay_account->try_is_stripe_connected() );
	}

	public function test_try_is_stripe_connected_returns_true_when_connected_with_live_account_in_dev_mode() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		// enable dev mode.
		WC_Payments::mode()->dev();

		// cache a live account.
		$this->cache_account_details(
			[
				'account_id'               => 'acc_test',
				'live_publishable_key'     => 'pk_test_',
				'test_publishable_key'     => 'pk_live_',
				'has_pending_requirements' => true,
				'current_deadline'         => 12345,
				'is_live'                  => true,
			]
		);

		// cached live account should be used and the api shouldn't be called.
		$this->mock_wcpay_request( Get_Account::class, 0 );

		$this->assertTrue( $this->wcpay_account->try_is_stripe_connected() );
	}

	public function test_is_account_rejected_returns_true() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_test_',
					'test_publishable_key'     => 'pk_live_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'status'                   => 'rejected.tos',
				]
			);

		$this->assertTrue( $this->wcpay_account->is_account_rejected() );
	}

	public function test_is_account_rejected_returns_false_when_not_rejected() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->any() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_test_',
					'test_publishable_key'     => 'pk_live_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'status'                   => 'complete',
				]
			);

		$this->assertFalse( $this->wcpay_account->is_account_rejected() );
	}

	public function test_is_account_rejected_returns_false_on_error() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_empty_cache();

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'test', 'wcpay_mock', 500 ) );

		$this->assertFalse( $this->wcpay_account->is_account_rejected() );
	}

	/**
	 * Test the is_details_submitted method.
	 *
	 * @param bool $details_submitted Whether details_submitted is true for the account.
	 *
	 * @return void
	 *
	 * @dataProvider is_details_submitted_provider
	 */
	public function test_is_details_submitted( bool $details_submitted ): void {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->willReturn(
				[
					'account_id'               => 'acc_test',
					'live_publishable_key'     => 'pk_test_',
					'test_publishable_key'     => 'pk_live_',
					'has_pending_requirements' => true,
					'current_deadline'         => 12345,
					'is_live'                  => true,
					'status'                   => 'restricted',
					'details_submitted'        => $details_submitted,
				]
			);

		$this->assertEquals( $details_submitted, $this->wcpay_account->is_details_submitted() );
	}

	public function is_details_submitted_provider(): array {
		return [
			[ true ],
			[ false ],
		];
	}

	/**
	 * Creates an account using a real cache and the existing outbound test fixtures.
	 *
	 * @param Database_Cache $cache Cache used by the account.
	 */
	private function create_account_with_cache( Database_Cache $cache ): WC_Payments_Account {
		return new WC_Payments_Account( $this->mock_api_client, $cache, $this->mock_action_scheduler_service, $this->mock_onboarding_service, $this->mock_redirect_service );
	}

	public function test_refresh_account_data_replaces_cached_account_data() {
		$this->restore_captured_option_cache_on_tear_down();
		$this->mock_jetpack_connection();
		$cache   = new Database_Cache();
		$account = $this->create_account_with_cache( $cache );
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id'           => 'acct_test_refresh',
				'is_live'              => true,
				'statement_descriptor' => 'PREVIOUS BUSINESS',
			]
		);
		$this->assertSame( 'PREVIOUS BUSINESS', $account->get_statement_descriptor() );

		$this->mock_wcpay_request(
			Get_Account::class,
			1,
			null,
			[
				'account_id'           => 'acct_test_refresh',
				'is_live'              => true,
				'statement_descriptor' => 'CURRENT BUSINESS',
			]
		);

		$refreshed = $account->refresh_account_data();
		$this->assertSame( 'CURRENT BUSINESS', $refreshed['statement_descriptor'] ?? null );

		$persisted = ( new Database_Cache() )->get( Database_Cache::ACCOUNT_KEY );
		$this->assertSame( 'CURRENT BUSINESS', $persisted['statement_descriptor'] ?? null );
	}

	public function test_account_data_saved_by_another_plugin_version_is_refreshed_once() {
		$this->restore_captured_option_cache_on_tear_down();
		$this->mock_jetpack_connection();
		$account_data = [
			'account_id' => 'acct_test',
			'is_live'    => true,
		];
		update_option(
			Database_Cache::ACCOUNT_KEY,
			[
				'data'    => $account_data,
				'fetched' => time(),
				'errored' => false,
				'version' => '99.0.0',
			]
		);
		$account = $this->create_account_with_cache( new Database_Cache() );

		$this->mock_wcpay_request( Get_Account::class, 1, null, $account_data );
		$account->maybe_refresh_cache_after_version_change();

		$this->mock_wcpay_request( Get_Account::class, 0 );
		$account->maybe_refresh_cache_after_version_change();
	}

	public function test_account_data_is_not_refreshed_when_the_new_version_cannot_be_saved() {
		global $wpdb;
		$this->restore_captured_option_cache_on_tear_down();
		$this->mock_jetpack_connection();
		update_option(
			Database_Cache::ACCOUNT_KEY,
			[
				'data'    => [
					'account_id' => 'acct_test',
					'is_live'    => true,
				],
				'fetched' => time(),
				'errored' => false,
				'version' => '99.0.0',
			]
		);
		// The row is gone, but the object cache still serves it, so no update can replace it.
		$wpdb->delete( $wpdb->options, [ 'option_name' => Database_Cache::ACCOUNT_KEY ] );

		$this->mock_wcpay_request( Get_Account::class, 0 );
		$this->create_account_with_cache( new Database_Cache() )->maybe_refresh_cache_after_version_change();
	}

	public function test_update_stripe_account() {
		$this->restore_captured_option_cache_on_tear_down();
		$cache   = new Database_Cache();
		$account = $this->create_account_with_cache( $cache );
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id'           => 'acct_test_update',
				'is_live'              => true,
				'statement_descriptor' => 'WCPAY',
			]
		);

		$request = $this->mock_wcpay_request(
			Update_Account::class,
			1,
			null,
			[
				'account_id'               => 'acct_test_update',
				'live_publishable_key'     => 'pk_test_',
				'test_publishable_key'     => 'pk_live_',
				'has_pending_requirements' => true,
				'current_deadline'         => 12345,
				'is_live'                  => true,
				'statement_descriptor'     => 'WCPAY_DEV',
			]
		);
		$request->expects( $this->once() )
			->method( 'set_statement_descriptor' )
			->with( 'WCPAY_DEV' );

		$result = $account->update_stripe_account( [ 'statement_descriptor' => 'WCPAY_DEV' ] );

		$this->assertNull( $result );
		$persisted = ( new Database_Cache() )->get( Database_Cache::ACCOUNT_KEY );
		$this->assertSame(
			[
				'account_id'               => 'acct_test_update',
				'live_publishable_key'     => 'pk_test_',
				'test_publishable_key'     => 'pk_live_',
				'has_pending_requirements' => true,
				'current_deadline'         => 12345,
				'is_live'                  => true,
				'statement_descriptor'     => 'WCPAY_DEV',
			],
			$persisted
		);
	}

	public function test_update_stripe_account_skipped() {
		$account = [
			'account_id'               => 'acc_test',
			'live_publishable_key'     => 'pk_test_',
			'test_publishable_key'     => 'pk_live_',
			'has_pending_requirements' => true,
			'current_deadline'         => 12345,
			'is_live'                  => true,
			'statement_descriptor'     => 'WCPAY',
		];

		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get' )
			->with( Database_Cache::ACCOUNT_KEY )
			->willReturn( $account );

		$this->mock_wcpay_request( Update_Account::class, 0 );
		$this->wcpay_account->update_stripe_account( [ 'statement_descriptor' => 'WCPAY' ] );
	}

	public function test_update_stripe_account_failed() {
		$account = [
			'account_id'               => 'acc_test',
			'live_publishable_key'     => 'pk_test_',
			'test_publishable_key'     => 'pk_live_',
			'has_pending_requirements' => true,
			'current_deadline'         => 12345,
			'is_live'                  => true,
			'statement_descriptor'     => 'WCPAY',
		];

		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get' )
			->with( Database_Cache::ACCOUNT_KEY )
			->willReturn( $account );

		$request = $this->mock_wcpay_request( Update_Account::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'Invalid statement descriptor.', 'bad_request', 400, null, null, 0, null, 'statement_descriptor' )
			);

		$result = $this->wcpay_account->update_stripe_account( [ 'statement_descriptor' => 'WCPAY_DEV' ] );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_failed_to_update_stripe_account', $result->get_error_code() );
		$this->assertSame( 'Invalid statement descriptor.', $result->get_error_message() );
		$this->assertSame( [ 'param' => 'statement_descriptor' ], $result->get_error_data() );
	}

	/**
	 * Test get_cached_account_data when we have already cached the "no account connected" response.
	 */
	public function test_get_cached_account_data_when_no_account_connected_and_result_cached() {
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		// Setup the cache with expired account information.
		$this->cache_account_details( [] );

		// Wire up the API client mock to return updated account data.
		$this->mock_wcpay_request( Get_Account::class, 0 );

		// Fetch the account.
		$account = $this->wcpay_account->get_cached_account_data();

		// Assert that the "no account connected" special case is returned as expected.
		$this->assertSame( [], $account );
	}

	public function test_handle_instant_deposits_inbox_note() {
		$action_hook = 'wcpay_instant_deposit_reminder';
		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'pending_action_exists' )
			->with( $action_hook )
			->willReturn( false );

		$scheduled_at = null;
		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'schedule_job' )
			->with( $this->anything(), 'wcpay_instant_deposit_reminder' )
			->willReturnCallback(
				static function ( int $timestamp ) use ( &$scheduled_at ) {
					$scheduled_at = $timestamp;
				}
			);

		$account = [
			'is_live'                   => true,
			'instant_deposits_eligible' => true,
		];

		// Ensure option is not set before.
		delete_option( 'wcpay_instant_deposits_previously_eligible' );

		$before = time();
		$this->wcpay_account->handle_instant_deposits_inbox_note( $account );
		$after = time();

		$this->assertGreaterThanOrEqual( $before + 90 * DAY_IN_SECONDS, $scheduled_at );
		$this->assertLessThanOrEqual( $after + 90 * DAY_IN_SECONDS, $scheduled_at );

		$note_id = WC_Payments_Notes_Instant_Deposits_Eligible::NOTE_NAME;
		$this->assertNotSame( [], ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( $note_id ) );

		// Test that the previously eligible option is set.
		$this->assertTrue( get_option( 'wcpay_instant_deposits_previously_eligible', false ) );
	}

	public function test_handle_instant_deposits_inbox_note_not_eligible() {
		$account = [
			'is_live'                   => true,
			'instant_deposits_eligible' => false,
		];

		// Ensure option is not set before.
		delete_option( 'wcpay_instant_deposits_previously_eligible' );

		$this->wcpay_account->handle_instant_deposits_inbox_note( $account );

		$note_store = WC_Data_Store::load( 'admin-note' );
		$this->assertSame( [], $note_store->get_notes_with_name( 'wc-payments-notes-instant-deposits-eligible' ) );

		// Test that the previously eligible option is NOT set when ineligible.
		$this->assertFalse( get_option( 'wcpay_instant_deposits_previously_eligible', false ) );
	}

	public function test_handle_instant_deposits_inbox_reminder_will_not_schedule_job_if_pending_action_exist() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$account = [
			'is_live'                   => true,
			'instant_deposits_eligible' => true,
		];

		$this->cache_account_details( $account );
		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'pending_action_exists' )
			->with( WC_Payments_Account::INSTANT_DEPOSITS_REMINDER_ACTION )
			->willReturn( true );

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->wcpay_account->handle_instant_deposits_inbox_reminder();
	}

	public function test_handle_instant_deposits_inbox_reminder() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$account = [
			'is_live'                   => true,
			'instant_deposits_eligible' => true,
		];

		$this->cache_account_details( $account );
		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'pending_action_exists' )
			->with( WC_Payments_Account::INSTANT_DEPOSITS_REMINDER_ACTION )
			->willReturn( false );

		$scheduled_at = null;
		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'schedule_job' )
			->with( $this->anything(), 'wcpay_instant_deposit_reminder' )
			->willReturnCallback(
				static function ( int $timestamp ) use ( &$scheduled_at ) {
					$scheduled_at = $timestamp;
				}
			);

		$before = time();
		$this->wcpay_account->handle_instant_deposits_inbox_reminder();
		$after = time();

		$this->assertGreaterThanOrEqual( $before + 90 * DAY_IN_SECONDS, $scheduled_at );
		$this->assertLessThanOrEqual( $after + 90 * DAY_IN_SECONDS, $scheduled_at );
	}

	public function loan_approved_no_action_account_states() {
		return [
			[ [] ],
			[ [ 'capital' => [] ] ],
			[ [ 'capital' => [ 'has_active_loan' => false ] ] ],
		];
	}

	/**
	 * @dataProvider loan_approved_no_action_account_states
	 */
	public function test_handle_loan_approved_inbox_note_not_created( $account ) {

		$this->wcpay_account->handle_loan_approved_inbox_note( $account );
		$note_id = WC_Payments_Notes_Loan_Approved::NOTE_NAME;
		$this->assertSame( [], ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( $note_id ) );
	}

	public function get_cached_account_loan_data() {
		return [
			'capital' => [ 'has_active_loan' => true ],
		];
	}

	/**
	 * Run the handler and restore the loan details even if note creation fails.
	 */
	private function handle_loan_approved_inbox_note_preserving_loan_info(): void {
		require_once WCPAY_ABSPATH . 'includes/notes/class-wc-payments-notes-loan-approved.php';

		// The public setter only accepts arrays. The previous value can also be null.
		$loan_info = new ReflectionProperty( WC_Payments_Notes_Loan_Approved::class, 'loan_info' );
		$loan_info->setAccessible( true );
		$previous_loan_info = $loan_info->getValue();

		try {
			$this->wcpay_account->handle_loan_approved_inbox_note( $this->get_cached_account_loan_data() );
		} finally {
			$loan_info->setValue( null, $previous_loan_info );
		}
	}

	public function test_handle_loan_approved_inbox_note_not_created_when_loan_summary_throws_exception() {
		$request = $this->mock_wcpay_request( Get_Request::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'test_exception', 0, 400 ) );

		$this->wcpay_account->handle_loan_approved_inbox_note( $this->get_cached_account_loan_data() );
		$note_id = WC_Payments_Notes_Loan_Approved::NOTE_NAME;
		$this->assertSame( [], ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( $note_id ) );
	}

	public function test_handle_loan_approved_inbox_note_not_created_when_loan_summary_returns_invalid_data() {
		$request = $this->mock_wcpay_request( Get_Request::class );
		$request->expects( $this->once() )
			->method( 'set_api' )
			->with( WC_Payments_API_Client::CAPITAL_API . '/active_loan_summary' );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'test' ] );

		$this->handle_loan_approved_inbox_note_preserving_loan_info();
		$note_id = WC_Payments_Notes_Loan_Approved::NOTE_NAME;
		$this->assertSame( [], ( WC_Data_Store::load( 'admin-note' ) )->get_notes_with_name( $note_id ) );
	}

	public function test_handle_loan_approved_inbox_note_created_when_loan_summary_returns_valid_data() {
		$request = $this->mock_wcpay_request( Get_Request::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'details' => [
						'advance_amount'      => self::LOAN_ADVANCE_AMOUNT,
						'advance_paid_out_at' => self::LOAN_ADVANCE_PAID_OUT_AT,
						'currency'            => Currency_Code::UNITED_STATES_DOLLAR,
					],
				]
			);

		$this->handle_loan_approved_inbox_note_preserving_loan_info();
		$note_id    = WC_Payments_Notes_Loan_Approved::NOTE_NAME;
		$data_store = WC_Data_Store::load( 'admin-note' );
		$notes      = $data_store->get_notes_with_name( $note_id );
		$this->assertCount( 1, $notes );
		$note      = Notes::get_note( $notes[0] );
		$note_data = (array) $note->get_content_data();
		$this->assertSame( 'Your capital loan has been approved!', $note->get_title() );
		$this->assertSame( 1234567, $note_data['advance_amount'] );
		$this->assertSame( 1700000000, $note_data['advance_paid_out_at'] );
		$this->assertStringContainsString( '$12,345.67', html_entity_decode( $note->get_content() ) );
	}

	public function test_handle_loan_approved_inbox_note_created_when_loan_summary_returns_valid_data_with_different_currency() {
		$request = $this->mock_wcpay_request( Get_Request::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'details' => [
						'advance_amount'      => self::LOAN_ADVANCE_AMOUNT,
						'advance_paid_out_at' => self::LOAN_ADVANCE_PAID_OUT_AT,
						'currency'            => Currency_Code::SWISS_FRANC,
					],
				]
			);

		$this->handle_loan_approved_inbox_note_preserving_loan_info();
		$note_id    = WC_Payments_Notes_Loan_Approved::NOTE_NAME;
		$data_store = WC_Data_Store::load( 'admin-note' );
		$notes      = $data_store->get_notes_with_name( $note_id );
		$this->assertCount( 1, $notes );
		$note      = Notes::get_note( $notes[0] );
		$note_data = (array) $note->get_content_data();
		$this->assertSame( 'Your capital loan has been approved!', $note->get_title() );
		$this->assertSame( 1234567, $note_data['advance_amount'] );
		$this->assertSame( 1700000000, $note_data['advance_paid_out_at'] );
		$this->assertStringContainsString( 'CHF12,345.67', html_entity_decode( $note->get_content() ) );
	}

	public function test_get_tracking_info() {
		// The Jetpack connection is in working order.
		$this->mock_jetpack_connection();

		$expected = [
			'hosting-provider' => 'test',
		];

		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->willReturn( $expected );

		$this->assertSame( $expected, $this->wcpay_account->get_tracking_info() );
	}

	public function test_get_recommended_payment_methods_unsupported_country() {
		$this->assertSame( [], $this->wcpay_account->get_recommended_payment_methods( 'XZ' ) );
	}

	public function get_recommended_payment_methods_provider() {
		return [
			'No PMs suggested'                  => [ 'US', [], [] ],
			'Invalid PMs array'                 => [
				'US',
				[
					'type'    => 'available',
					'enabled' => false,
				],
				[],
			],
			'Enabled flag and priority not set' => [
				'US',
				[
					[
						'id'    => 1,
						'title' => 'test PM',
						'type'  => 'available',
					],
					[
						'id'    => 2,
						'title' => 'test PM 2',
						'type'  => 'available',
					],
				],
				[
					[
						'id'       => 1,
						'title'    => 'test PM',
						'type'     => 'available',
						'enabled'  => false,
						'priority' => 0,
					],
					[
						'id'       => 2,
						'title'    => 'test PM 2',
						'type'     => 'available',
						'enabled'  => false,
						'priority' => 1,
					],
				],
			],
			'Enabled flag and priority set'     => [
				'US',
				[
					[
						'id'       => 1,
						'title'    => 'test PM',
						'type'     => 'available',
						'enabled'  => true,
						'priority' => 1,
					],
				],
				[
					[
						'id'       => 1,
						'title'    => 'test PM',
						'type'     => 'available',
						'enabled'  => true,
						'priority' => 1,
					],
				],
			],
		];
	}

	/**
	 * @dataProvider get_recommended_payment_methods_provider
	 */
	public function test_get_recommended_payment_methods( $country_code, $recommended_pms, $expected ) {

		$this->mock_empty_cache();
		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'get_recommended_payment_methods' )
			->with( $country_code )
			->willReturn( $recommended_pms );

		$this->assertSame( $expected, $this->wcpay_account->get_recommended_payment_methods( $country_code ) );
	}

	/**
	 * Sets up the mocked cache to simulate that its empty and call the generator.
	 */
	private function mock_empty_cache() {
		$this->mock_database_cache
			->method( 'get_or_add' )
			->willReturnCallback(
				function ( $key, $generator, $validator ) {
					$res = $generator();
					return $validator( $res ) ? $res : null;
				}
			);
	}

	/**
	 * Sets up the mocked WPCOM/Jetpack connection.
	 *
	 * @param bool $working_connection Whether the connection should be mocked as working or not.
	 */
	private function mock_jetpack_connection( bool $working_connection = true ) {
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( $working_connection );
		$this->mock_api_client
			->method( 'has_server_connection_owner' )
			->willReturn( $working_connection );
	}

	/**
	 * @param bool $can_manage_woocommerce
	 *
	 * @return Closure
	 */
	private function create_can_manage_woocommerce_cap_override( bool $can_manage_woocommerce ) {
		return function ( $allcaps ) use ( $can_manage_woocommerce ) {
			$allcaps['manage_woocommerce'] = $can_manage_woocommerce;

			return $allcaps;
		};
	}

	/**
	 * Cache account details.
	 *
	 * @param $account
	 */
	private function cache_account_details( $account ) {
		$this->mock_database_cache
			->method( 'get_or_add' )
			->willReturnCallback(
				function ( $key, $generator, $validator ) use ( $account ) {
					return $validator( $account ) ? $account : $generator();
				}
			);
	}

	/**
	 * @param bool $is_admin
	 */
	private function set_is_admin( bool $is_admin ) {
		global $current_screen;

		if ( ! $is_admin ) {
			$current_screen = null;

			return;
		}

		$current_screen = $this->getMockBuilder( \stdClass::class )
			->setMethods( [ 'in_admin' ] )
			->getMock();

		$current_screen->method( 'in_admin' )->willReturn( $is_admin );
	}

	public function test_get_account_details_returns_null_when_empty() {
		$this->cache_account_details( [] );

		$result = $this->wcpay_account->get_account_details();

		$this->assertNull( $result );
	}

	public function test_get_account_details_returns_null_when_missing_key() {
		$this->mock_jetpack_connection();
		$cache   = new Database_Cache();
		$account = $this->create_account_with_cache( $cache );
		$cache->add(
			Database_Cache::ACCOUNT_KEY,
			[
				'account_id' => 'acct_test_missing_details',
				'is_live'    => true,
			]
		);
		$this->mock_wcpay_request( Get_Account::class, 0 );

		$this->assertSame( 'acct_test_missing_details', $account->get_cached_account_data()['account_id'] ?? null );
		$this->assertNull( $account->get_account_details() );
	}

	public function test_get_account_details_returns_null_when_invalid_structure() {
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$cached_account_data = [
			'is_live'         => true,
			'account_details' => [
				'account_status' => [
					'text'             => 'Active',
					'background_color' => 'green',
				],
				// Missing payout_status - invalid structure.
			],
		];

		$this->cache_account_details( $cached_account_data );

		$result = $this->wcpay_account->get_account_details();

		$this->assertNull( $result );
	}

	public function test_get_account_details_returns_valid_data_minimal() {
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$account_details = [
			'account_status' => [
				'text'             => 'Active',
				'background_color' => 'green',
			],
			'payout_status'  => [
				'text'             => 'Available',
				'background_color' => 'green',
				'icon'             => 'published',
			],
			'banner'         => null,
		];

		$cached_account_data = [
			'is_live'         => true,
			'account_details' => $account_details,
		];

		$this->cache_account_details( $cached_account_data );

		$result = $this->wcpay_account->get_account_details();

		$this->assertEquals( $account_details, $result );
	}

	public function test_get_account_details_returns_valid_data_with_banner() {
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$account_details = [
			'account_status' => [
				'text'             => 'Restricted',
				'background_color' => 'red',
			],
			'payout_status'  => [
				'text'             => 'Suspended',
				'background_color' => 'red',
				'icon'             => 'error',
				'popover'          => [
					'text'     => 'Account suspended',
					'cta_text' => 'Learn more',
					'cta_link' => 'https://example.com',
				],
			],
			'banner'         => [
				'text'             => 'Account needs attention',
				'background_color' => 'yellow',
				'cta_text'         => 'Fix now',
				'cta_link'         => 'https://example.com/fix',
				'icon'             => 'caution',
			],
		];

		$cached_account_data = [
			'is_live'         => true,
			'account_details' => $account_details,
		];

		$this->cache_account_details( $cached_account_data );

		$result = $this->wcpay_account->get_account_details();

		$this->assertEquals( $account_details, $result );
	}

	public function test_store_setup_sync_returns_early_when_server_not_connected() {
		// Arrange: Server is not connected.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( false );

		// Assert: send_store_setup should not be called.
		$this->mock_api_client->expects( $this->never() )
			->method( 'send_store_setup' );

		// Act: Call store_setup_sync.
		$this->wcpay_account->store_setup_sync();
	}

	public function test_store_setup_sync_sends_store_setup_when_server_connected() {
		// Arrange: Server is connected and gateway is available.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );

		// Mock the gateway and its methods.
		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_gateway->method( 'get_form_fields' )->willReturn(
			[
				'payment_request_button_locations' => [
					'options' => [
						'product' => 'Product page',
						'cart'    => 'Cart page',
					],
				],
			]
		);
		$mock_gateway->method( 'get_upe_available_payment_methods' )->willReturn( [ 'card', 'bancontact', 'eps', 'ideal', 'p24', 'klarna', 'multibanco', 'alipay', 'wechat_pay' ] );
		$mock_gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn( [ 'card', 'klarna' ] );

		$payment_method_capability_map = [
			'card'       => 'card_payments',
			'bancontact' => 'bancontact_payments',
			'eps'        => 'eps_payments',
			'ideal'      => 'ideal_payments',
			'p24'        => 'p24_payments',
			'klarna'     => 'klarna_payments',
			'multibanco' => 'multibanco_payments',
			'alipay'     => 'alipay_payments',
			'wechat_pay' => 'wechat_payments',
		];
		$mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn( $payment_method_capability_map );
		$mock_gateway->method( 'find_duplicates' )->willReturn( [ 'card' => [ 'woocommerce_payments', 'some_other_gateway' ] ] );
		$mock_gateway->method( 'get_option' )->willReturnCallback(
			function ( $key, $default_value = null ) {
				$options = [
					'express_checkout_in_payment_methods'  => 'yes',
					'manual_capture'                       => 'no',
					'enable_logging'                       => 'no',
					'payment_request_button_type'          => 'default',
					'payment_request_button_size'          => 'default',
					'payment_request_button_theme'         => 'dark',
					'payment_request_button_border_radius' => '4',
					'platform_checkout_store_logo'         => '',
					'platform_checkout_custom_message'     => '',
					'express_checkout_product_methods'     => [ 'payment_request', 'woopay' ],
					'express_checkout_cart_methods'        => [ 'payment_request', 'woopay' ],
					'express_checkout_checkout_methods'    => [],
				];
				return $options[ $key ] ?? $default_value;
			}
		);
		$mock_gateway->method( 'is_saved_cards_enabled' )->willReturn( true );
		$mock_gateway->method( 'is_payment_request_enabled' )->willReturn( true );

		// Replace the real gateway with the mock.
		WC_Payments::set_gateway( $mock_gateway );

		// Set the account mode to test mode.
		WC_Payments::mode()->test();
		// Set the onboarding to test mode.
		WC_Payments::mode()->test_mode_onboarding();

		// Capture the argument passed to send_store_setup.
		$captured_data = null;
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'send_store_setup' )
			->with(
				$this->callback(
					function ( $data ) use ( &$captured_data ) {
						$captured_data = $data;

						return is_array( $data );
					}
				)
			);

		// Act: Call store_setup_sync.
		$this->wcpay_account->store_setup_sync();

		$this->assertIsArray( $captured_data, 'Expected send_store_setup to be called with an array argument.' );
		// Assert: Verify that the data structure contains expected top-level keys.
		$this->assertArrayHasKey( 'gateway', $captured_data );
		$this->assertArrayHasKey( 'payment_methods', $captured_data );
		$this->assertArrayHasKey( 'provider_capabilities', $captured_data );
		$this->assertArrayHasKey( 'express_checkout_in_payment_methods_enabled', $captured_data );
		$this->assertArrayHasKey( 'saved_cards_enabled', $captured_data );
		$this->assertArrayHasKey( 'manual_capture_enabled', $captured_data );
		$this->assertArrayHasKey( 'debug_log_enabled', $captured_data );
		$this->assertArrayHasKey( 'woopay', $captured_data );
		$this->assertArrayHasKey( 'multi_currency_enabled', $captured_data );
		$this->assertArrayHasKey( 'stripe_billing_enabled', $captured_data );
		$this->assertArrayHasKey( 'plugin', $captured_data );
		$this->assertArrayHasKey( 'wp_setup', $captured_data );
		$this->assertArrayHasKey( 'wc_setup', $captured_data );

		// Assert: Verify gateway sub-entries and values.
		$this->assertArrayHasKey( 'enabled', $captured_data['gateway'] );
		$this->assertArrayHasKey( 'test_mode', $captured_data['gateway'] );
		$this->assertArrayHasKey( 'test_mode_onboarding', $captured_data['gateway'] );
		$this->assertTrue( $captured_data['gateway']['enabled'] );
		$this->assertTrue( $captured_data['gateway']['test_mode'] );
		$this->assertTrue( $captured_data['gateway']['test_mode_onboarding'] );

		// Assert: Verify payment_methods sub-entries and values.
		$this->assertArrayHasKey( 'available', $captured_data['payment_methods'] );
		$this->assertArrayHasKey( 'enabled', $captured_data['payment_methods'] );
		$this->assertArrayHasKey( 'disabled', $captured_data['payment_methods'] );
		$this->assertArrayHasKey( 'duplicates', $captured_data['payment_methods'] );
		$this->assertEquals( [ 'card', 'bancontact', 'eps', 'ideal', 'p24', 'klarna', 'multibanco', 'alipay', 'wechat_pay' ], $captured_data['payment_methods']['available'] );
		$this->assertEquals( [ 'card', 'klarna' ], $captured_data['payment_methods']['enabled'] );
		$this->assertEquals( [ 'bancontact', 'eps', 'ideal', 'p24', 'multibanco', 'alipay', 'wechat_pay' ], $captured_data['payment_methods']['disabled'] );
		$this->assertEquals( [ 'card' => [ 'woocommerce_payments', 'some_other_gateway' ] ], $captured_data['payment_methods']['duplicates'] );

		// Assert: Verify provider_capabilities sub-entries and values.
		$this->assertArrayHasKey( 'available', $captured_data['provider_capabilities'] );
		$this->assertArrayHasKey( 'enabled', $captured_data['provider_capabilities'] );
		$this->assertArrayHasKey( 'disabled', $captured_data['provider_capabilities'] );
		$this->assertContains( $payment_method_capability_map['card'], $captured_data['provider_capabilities']['available'] );
		$this->assertContains( $payment_method_capability_map['klarna'], $captured_data['provider_capabilities']['available'] );
		$this->assertEquals( [ $payment_method_capability_map['card'], $payment_method_capability_map['klarna'] ], $captured_data['provider_capabilities']['enabled'] );
		$this->assertEquals(
			array_values(
				array_diff(
					$payment_method_capability_map,
					[ $payment_method_capability_map['card'], $payment_method_capability_map['klarna'] ]
				)
			),
			$captured_data['provider_capabilities']['disabled']
		);

		// Assert: Verify simple boolean/string values match mocked data.
		$this->assertEquals( 'yes', $captured_data['express_checkout_in_payment_methods_enabled'] );
		$this->assertTrue( $captured_data['saved_cards_enabled'] );
		$this->assertFalse( $captured_data['manual_capture_enabled'] );
		$this->assertFalse( $captured_data['debug_log_enabled'] );

		// Assert: Verify payment_request sub-entries and values.
		$this->assertArrayHasKey( 'enabled', $captured_data['payment_request'] );
		$this->assertArrayHasKey( 'enabled_locations', $captured_data['payment_request'] );
		$this->assertArrayHasKey( 'button_type', $captured_data['payment_request'] );
		$this->assertArrayHasKey( 'button_size', $captured_data['payment_request'] );
		$this->assertArrayHasKey( 'button_theme', $captured_data['payment_request'] );
		$this->assertArrayHasKey( 'button_border_radius', $captured_data['payment_request'] );
		$this->assertTrue( $captured_data['payment_request']['enabled'] );
		$this->assertEquals( [ 'product', 'cart' ], $captured_data['payment_request']['enabled_locations'] ); // payment_request is in product and cart, not checkout.
		$this->assertEquals( 'default', $captured_data['payment_request']['button_type'] );
		$this->assertEquals( 'default', $captured_data['payment_request']['button_size'] );
		$this->assertEquals( 'dark', $captured_data['payment_request']['button_theme'] );
		$this->assertEquals( '4', $captured_data['payment_request']['button_border_radius'] );

		// Assert: Verify woopay sub-entries and values.
		$this->assertArrayHasKey( 'enabled', $captured_data['woopay'] );
		$this->assertArrayHasKey( 'enabled_locations', $captured_data['woopay'] );
		$this->assertArrayHasKey( 'store_logo', $captured_data['woopay'] );
		$this->assertArrayHasKey( 'custom_message', $captured_data['woopay'] );
		$this->assertArrayHasKey( 'invalid_extension_found', $captured_data['woopay'] );
		$this->assertEquals( [ 'product', 'cart' ], $captured_data['woopay']['enabled_locations'] );
		$this->assertEquals( '', $captured_data['woopay']['store_logo'] );
		$this->assertEquals( '', $captured_data['woopay']['custom_message'] );

		// Assert: Verify plugin sub-entries.
		$this->assertArrayHasKey( 'version', $captured_data['plugin'] );
		$this->assertArrayHasKey( 'activation_timestamp', $captured_data['plugin'] );

		// Assert: Verify wp_setup sub-entries.
		$this->assertArrayHasKey( 'name', $captured_data['wp_setup'] );
		$this->assertArrayHasKey( 'url', $captured_data['wp_setup'] );
		$this->assertArrayHasKey( 'active_theme', $captured_data['wp_setup'] );
		$this->assertArrayHasKey( 'active_plugins', $captured_data['wp_setup'] );
		$this->assertArrayHasKey( 'version', $captured_data['wp_setup'] );
		$this->assertArrayHasKey( 'locale', $captured_data['wp_setup'] );
		$this->assertSame( get_bloginfo( 'name' ), $captured_data['wp_setup']['name'] );
		$this->assertSame( get_bloginfo( 'url' ), $captured_data['wp_setup']['url'] );
		$this->assertSame( get_bloginfo( 'version' ), $captured_data['wp_setup']['version'] );
		$this->assertSame( get_locale(), $captured_data['wp_setup']['locale'] );

		// Assert: Verify wc_setup sub-entries.
		$this->assertArrayHasKey( 'version', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'store_id', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'currency', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'tracking_enabled', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'registered_payment_gateways', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'enabled_payment_gateways', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'wc_subscriptions_active', $captured_data['wc_setup'] );
		$this->assertArrayHasKey( 'wc_subscriptions_version', $captured_data['wc_setup'] );
	}

	public function test_store_setup_sync_handles_exception_gracefully() {
		// Arrange: Server is connected but send_store_setup throws an exception.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );

		// Mock the gateway.
		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_gateway->method( 'get_form_fields' )->willReturn(
			[
				'payment_request_button_locations' => [
					'options' => [
						'product' => 'Product page',
					],
				],
			]
		);
		$mock_gateway->method( 'get_upe_available_payment_methods' )->willReturn( [ 'card' ] );
		$mock_gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn( [ 'card' ] );
		$mock_gateway->method( 'get_payment_method_capability_key_map' )->willReturn( [ 'card' => 'card_payments' ] );
		$mock_gateway->method( 'find_duplicates' )->willReturn( [] );
		$mock_gateway->method( 'get_option' )->willReturn( 'yes' );
		$mock_gateway->method( 'is_saved_cards_enabled' )->willReturn( true );

		// Replace the real gateway with the mock.
		WC_Payments::set_gateway( $mock_gateway );

		// Mock send_store_setup to throw an exception.
		$exception = new Exception( 'API Error' );
		$this->mock_api_client->expects( $this->once() )->method( 'send_store_setup' )
			->willThrowException( $exception );

		// Act: Call store_setup_sync - it should not throw the exception.
		// The exception should be caught and logged internally.
		$this->wcpay_account->store_setup_sync();
	}

	public function test_store_setup_sync_handles_gateway_not_available() {
		// Arrange: Server is connected but gateway is not available.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );

		// Mock WC_Payments to return null gateway.
		WC_Payments::set_gateway( null );

		// Assert: send_store_setup should be called with empty array when gateway is not available.
		$this->mock_api_client->expects( $this->once() )
			->method( 'send_store_setup' )
			->with( [] );

		// Act: Call store_setup_sync.
		$this->wcpay_account->store_setup_sync();
	}

	/**
	 * Data provider for test_is_review_prompt_eligible.
	 *
	 * @return array
	 */
	public function provider_is_review_prompt_eligible() {
		return [
			'eligible when flag is true'        => [
				[
					'account_id'                => 'acc_test',
					'is_live'                   => true,
					'eligibility_review_prompt' => true,
				],
				true,
			],
			'not eligible when flag is false'   => [
				[
					'account_id'                => 'acc_test',
					'is_live'                   => true,
					'eligibility_review_prompt' => false,
				],
				false,
			],
			'not eligible when flag not set'    => [
				[
					'account_id' => 'acc_test',
					'is_live'    => true,
				],
				false,
			],
			'old phase_0 field is ignored'      => [
				[
					'account_id'                        => 'acc_test',
					'is_live'                           => true,
					'eligibility_review_prompt_phase_0' => true,
				],
				false,
			],
			'not eligible when no account data' => [
				[],
				false,
			],
		];
	}

	/**
	 * Test is_review_prompt_eligible method with various account data scenarios.
	 *
	 * @testdox The deprecated method still reports review prompt eligibility.
	 * @dataProvider provider_is_review_prompt_eligible
	 *
	 * @param array $account_data The account data to cache.
	 * @param bool  $expected     The expected eligibility result.
	 */
	public function test_is_review_prompt_eligible( $account_data, $expected ) {
		// Arrange: Mock server connection and cache account data.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->cache_account_details( $account_data );

		// Act.
		$result = $this->wcpay_account->is_review_prompt_eligible();

		// Assert.
		$this->assertSame( $expected, $result );
	}

	public function test_get_cached_account_data_sends_woocommerce_store_id() {
		$store_id = 'test-store-uuid-5678';
		update_option( 'woocommerce_store_id', $store_id );

		$this->mock_jetpack_connection();
		$this->mock_empty_cache();

		$request_mock = $this->mock_wcpay_request( Get_Account::class );
		$request_mock
			->expects( $this->once() )
			->method( 'set_woocommerce_store_id' )
			->with( $store_id );
		$request_mock
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => false,
						'current_deadline'         => 0,
						'is_live'                  => true,
					]
				)
			);

		$this->wcpay_account->get_cached_account_data();
	}

	public function test_get_cached_account_data_sends_empty_store_id_when_option_missing() {
		delete_option( 'woocommerce_store_id' );

		$this->mock_jetpack_connection();
		$this->mock_empty_cache();

		$request_mock = $this->mock_wcpay_request( Get_Account::class );
		$request_mock
			->expects( $this->once() )
			->method( 'set_woocommerce_store_id' )
			->with( '' );
		$request_mock
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'account_id'               => 'acc_test',
						'live_publishable_key'     => 'pk_test_',
						'test_publishable_key'     => 'pk_live_',
						'has_pending_requirements' => false,
						'current_deadline'         => 0,
						'is_live'                  => true,
					]
				)
			);

		$this->wcpay_account->get_cached_account_data();
	}

	public function test_get_cached_account_data_does_not_force_refresh_by_default() {
		$this->mock_jetpack_connection();
		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->with(
				Database_Cache::ACCOUNT_KEY,
				$this->isType( 'callable' ),
				$this->isType( 'callable' ),
				false
			);

		$this->wcpay_account->get_cached_account_data();
	}

	public function test_retired_kyc_recorder_does_not_start_a_new_timer(): void {
		$this->setExpectedDeprecated( 'WC_Payments_Account::maybe_record_kyc_completion_date' );
		delete_option( 'wcpay_kyc_completion_date' );
		update_option( 'wcpay_kyc_submitted_date', time() );

		$this->wcpay_account->maybe_record_kyc_completion_date(
			[
				'payments_enabled' => true,
				'is_live'          => true,
				'is_test_drive'    => false,
				'created'          => time() - 90 * DAY_IN_SECONDS,
			]
		);

		$this->assertFalse( get_option( 'wcpay_kyc_completion_date' ) );
	}

	public function test_retired_kyc_recorder_preserves_history(): void {
		$this->setExpectedDeprecated( 'WC_Payments_Account::maybe_record_kyc_completion_date' );
		update_option( 'wcpay_kyc_completion_date', 12345 );
		update_option( 'wcpay_kyc_submitted_date', 12300 );

		$this->wcpay_account->maybe_record_kyc_completion_date(
			[
				'payments_enabled' => true,
				'is_live'          => true,
			]
		);

		$this->assertEquals( 12345, get_option( 'wcpay_kyc_completion_date' ) );
		$this->assertEquals( 12300, get_option( 'wcpay_kyc_submitted_date' ) );
	}
}
