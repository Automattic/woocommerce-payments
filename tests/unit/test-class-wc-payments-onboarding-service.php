<?php
/**
 * Class WC_Payments_Onboarding_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\LinkDefinition;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;

/**
 * WC_Payments_Onboarding_Service unit tests.
 */
class WC_Payments_Onboarding_Service_Test extends WCPAY_UnitTestCase {
	/**
	 * An onboarding session state stored while onboarding is in progress.
	 */
	private const ONBOARDING_STATE = 'onboarding-state-123';

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Onboarding_Service
	 */
	private $onboarding_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock Database_Cache
	 *
	 * @var MockObject
	 */
	private $mock_database_cache;

	/**
	 * Mock WC_Payments_Session_Service
	 *
	 * @var WC_Payments_Session_Service&MockObject
	 */
	private $mock_session_service;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		$option_names = [
			WC_Payments_Onboarding_Service::TEST_MODE_OPTION,
			WC_Payments::get_gateway()->get_option_key(),
			Database_Cache::ONBOARDING_FIELDS_DATA_KEY,
			Database_Cache::BUSINESS_TYPES_KEY,
			Database_Cache::RECOMMENDED_PAYMENT_METHODS,
		];
		foreach ( [ Payment_Method::CARD, LinkDefinition::get_id(), ApplePayDefinition::get_id(), GooglePayDefinition::get_id() ] as $id ) {
			$gateway = WC_Payments::get_payment_gateway_by_id( $id );
			if ( $gateway ) {
				$option_names[] = $gateway->get_option_key();
			}
		}
		$this->capture_option_cache( ...array_unique( $option_names ) );
		parent::set_up();
		$this->preserve_gateway_settings( WC_Payments::get_gateway(), ...array_values( WC_Payments::get_payment_gateway_map() ) );

		$this->mock_api_client     = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_database_cache = $this->createMock( Database_Cache::class );
		/** @var WC_Payments_Session_Service&MockObject $session_service */
		$session_service            = $this->createMock( WC_Payments_Session_Service::class );
		$this->mock_session_service = $session_service;

		$this->onboarding_service = new WC_Payments_Onboarding_Service( $this->mock_api_client, $this->mock_database_cache, $this->mock_session_service );
		$this->onboarding_service->init_hooks();
	}

	/**
	 * Swap in a mock account service that reports a connected account.
	 */
	private function mock_account_connected(): void {
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'is_stripe_connected' )->willReturn( true );
		WC_Payments::set_account_service( $mock_account );
	}

	/**
	 * Swap in a mock account service that reports whether an account exists.
	 *
	 * @param bool $has_account Whether the store has a WooPayments account.
	 *
	 * @return WC_Payments_Account&MockObject
	 */
	private function mock_account_status( bool $has_account ) {
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'try_is_stripe_connected' )->willReturn( $has_account );
		$mock_account->method( 'is_stripe_connected' )->willReturn( $has_account );
		WC_Payments::set_account_service( $mock_account );

		return $mock_account;
	}

	public function test_filters_registered_properly() {
		$this->assertNotFalse( has_filter( 'admin_body_class', [ $this->onboarding_service, 'add_admin_body_classes' ] ) );
		$this->assertNotFalse( has_filter( 'wc_payments_get_onboarding_data_args', [ $this->onboarding_service, 'add_woocommerce_store_id_to_request' ] ) );
	}

	public function test_plugin_update_clears_onboarding_fields_and_business_types() {
		$this->restore_captured_option_cache_on_tear_down();
		$cache = new Database_Cache();
		$cache->add( Database_Cache::ONBOARDING_FIELDS_DATA_KEY, [ 'required' => [ 'company' ] ] );
		$cache->add( Database_Cache::BUSINESS_TYPES_KEY, [ [ 'key' => Country_Code::UNITED_STATES ] ] );
		$cache->add( Database_Cache::RECOMMENDED_PAYMENT_METHODS, [ Payment_Method::CARD ] );

		// Isolate the service whose hooks we initialize from the bootstrap and setup services.
		remove_all_actions( 'woocommerce_woocommerce_payments_updated' );
		$onboarding_service = new WC_Payments_Onboarding_Service( $this->mock_api_client, $cache, $this->mock_session_service );
		$onboarding_service->init_hooks();

		// This action is fired when WooPayments runs its version upgrade tasks.
		do_action( 'woocommerce_woocommerce_payments_updated' );

		$this->assertNull( $cache->get( 'wcpay_onboarding_fields_data', true ) );
		$this->assertNull( $cache->get( 'wcpay_business_types_data', true ) );
		$this->assertFalse( get_option( 'wcpay_onboarding_fields_data' ) );
		$this->assertFalse( get_option( 'wcpay_business_types_data' ) );
		$this->assertSame( [ 'card' ], $cache->get( 'wcpay_recommended_payment_methods', true ) );
	}

	public function test_cleanup_on_account_reset_deletes_store_had_woopayments_options() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		update_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments', 'yes' );
		update_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments_version', 2 );

		WC_Payments_Onboarding_Service::set_test_mode( true );
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'test_mode', 'yes' );

		// Act.
		$this->onboarding_service->cleanup_on_account_reset();

		// Assert.
		$saved_onboarding_mode  = get_option( WC_Payments_Onboarding_Service::TEST_MODE_OPTION );
		$saved_gateway_settings = get_option( $gateway->get_option_key() );
		$this->assertSame( 'no', $saved_onboarding_mode );
		$this->assertSame( 'no', $saved_gateway_settings['test_mode'] ?? null );
		$this->assertFalse( get_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments' ) );
		$this->assertFalse( get_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments_version' ) );
	}

	public function test_reset_onboarding_without_account_clears_onboarding_state() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client->expects( $this->never() )->method( 'delete_account' );
		$this->mock_account_status( false );

		WC_Payments_Onboarding_Service::set_test_mode( true );
		update_option( '_wcpay_onboarding_stripe_connected', [ 'is_existing_stripe_account' => true ] );
		update_option( WC_Payments_Account::EMBEDDED_KYC_IN_PROGRESS_OPTION, 'yes' );
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, self::ONBOARDING_STATE, HOUR_IN_SECONDS );

		// Act.
		$result = $this->onboarding_service->reset_onboarding( [] );

		// Assert.
		$this->assertTrue( $result );
		$this->assertSame( 'no', get_option( 'wcpay_onboarding_test_mode' ) );
		$this->assertSame( [], get_option( '_wcpay_onboarding_stripe_connected' ) );
		$this->assertFalse( get_option( 'wcpay_onboarding_embedded_kyc_in_progress' ) );
		$this->assertFalse( get_transient( 'wcpay_stripe_onboarding_state' ) );
	}

	public function test_reset_onboarding_without_account_keeps_gateway_settings() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_account_status( false );
		$gateway = WC_Payments::get_gateway();
		$gateway->update_option( 'enabled', 'yes' );
		$gateway->update_option( 'test_mode', 'yes' );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::BANCONTACT ] );

		// Act.
		$this->onboarding_service->reset_onboarding( [] );

		// Assert.
		$saved_gateway_settings = get_option( $gateway->get_option_key() );
		$this->assertSame( 'yes', $saved_gateway_settings['enabled'] ?? null );
		$this->assertSame( 'yes', $saved_gateway_settings['test_mode'] ?? null );
		$this->assertSame( [ 'card', 'bancontact' ], $saved_gateway_settings['upe_enabled_payment_method_ids'] ?? null );
	}

	public function test_reset_onboarding_without_account_refuses_while_onboarding_init_is_in_progress() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client->expects( $this->never() )->method( 'delete_account' );
		$this->mock_account_status( false );
		$this->mock_database_cache->expects( $this->never() )->method( 'delete' );
		WC_Payments_Onboarding_Service::set_test_mode( true );
		set_transient( WC_Payments_Account::ONBOARDING_STATE_TRANSIENT, self::ONBOARDING_STATE, HOUR_IN_SECONDS );
		$this->onboarding_service->set_onboarding_init_in_progress();

		// Act.
		try {
			$this->onboarding_service->reset_onboarding( [] );
			$this->fail( 'Expected an API_Exception.' );
		} catch ( API_Exception $e ) {
			// Assert.
			$this->assertSame( 'wcpay_onboarding_reset_unavailable', $e->get_error_code() );
			$this->assertSame( 409, $e->get_http_code() );
		}
		$this->assertSame( 'yes', get_option( 'wcpay_onboarding_test_mode' ) );
		$this->assertSame( 'onboarding-state-123', get_transient( 'wcpay_stripe_onboarding_state' ) );
		$this->assertTrue( $this->onboarding_service->is_onboarding_init_in_progress() );
	}

	public function test_reset_onboarding_without_account_clears_cache_but_refreshes_account_entry() {
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$mock_account = $this->mock_account_status( false );
		$mock_account->expects( $this->once() )->method( 'refresh_account_data' );

		$deleted_keys = [];
		$this->mock_database_cache->expects( $this->never() )->method( 'delete_all' );
		$this->mock_database_cache
			->method( 'delete' )
			->willReturnCallback(
				function ( $key ) use ( &$deleted_keys ) {
					$deleted_keys[] = $key;
				}
			);

		// Act.
		$this->onboarding_service->reset_onboarding( [] );

		// Assert.
		$this->assertNotContains( 'wcpay_account_data', $deleted_keys );
		$this->assertContains( 'wcpay_onboarding_fields_data', $deleted_keys );
		$this->assertContains( 'wcpay_business_types_data', $deleted_keys );
		$this->assertContains( 'wcpay_recommended_payment_methods', $deleted_keys );
		$this->assertEqualsCanonicalizing( array_diff( Database_Cache::ALL_KEYS, [ Database_Cache::ACCOUNT_KEY ] ), $deleted_keys );
	}

	public function test_reset_onboarding_without_server_connection_succeeds() {
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( false );
		$this->mock_api_client->expects( $this->never() )->method( 'delete_account' );
		$this->mock_account_status( false );

		// Act.
		$result = $this->onboarding_service->reset_onboarding( [] );

		// Assert.
		$this->assertTrue( $result );
	}

	public function test_reset_onboarding_without_account_keeps_store_had_woopayments_options() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_account_status( false );
		update_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments', 'yes' );
		update_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments_version', 2 );

		// Act.
		$this->onboarding_service->reset_onboarding( [] );

		// Assert.
		$this->assertSame( 'yes', get_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments' ) );
		$this->assertSame( 2, get_option( 'woocommerce_admin_pes_incentive_woopayments_store_had_woopayments_version' ) );
	}

	public function test_reset_onboarding_throws_and_changes_nothing_when_account_status_is_unknown() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client->expects( $this->never() )->method( 'delete_account' );
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account->method( 'try_is_stripe_connected' )->willThrowException( new Exception( 'Failed to detect connection status' ) );
		$mock_account->method( 'is_stripe_connected' )->willReturn( false );
		WC_Payments::set_account_service( $mock_account );
		$this->mock_database_cache->expects( $this->never() )->method( 'delete' );
		$this->mock_database_cache->expects( $this->never() )->method( 'delete_all' );
		WC_Payments_Onboarding_Service::set_test_mode( true );

		// Act.
		try {
			$this->onboarding_service->reset_onboarding( [] );
			$this->fail( 'Expected an API_Exception.' );
		} catch ( API_Exception $e ) {
			// Assert.
			$this->assertSame( 'wcpay_onboarding_reset_unavailable', $e->get_error_code() );
			$this->assertSame( 503, $e->get_http_code() );
		}
		$this->assertSame( 'yes', get_option( 'wcpay_onboarding_test_mode' ) );
	}

	public function test_reset_onboarding_with_account_deletes_it_and_clears_all_cache() {
		$this->restore_captured_option_cache_on_tear_down();
		// Arrange.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'delete_account' )
			->willReturn( [ 'result' => 'success' ] );
		$mock_account = $this->mock_account_status( true );
		$mock_account->expects( $this->once() )->method( 'overwrite_cache_with_no_account' );
		$this->mock_database_cache->expects( $this->once() )->method( 'delete_all' );

		// Act.
		$result = $this->onboarding_service->reset_onboarding( [] );

		// Assert.
		$this->assertTrue( $result );
	}

	public function test_create_embedded_kyc_session() {
		// Arrange.
		$expected_account_session = $this->mock_embedded_kyc_session();

		delete_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT );

		// Act.
		$result = $this->onboarding_service->create_embedded_kyc_session( [] );

		// Assert.
		$this->assertEquals( $expected_account_session['client_secret'], $result['clientSecret'] );
		$this->assertEquals( $expected_account_session['expires_at'], $result['expiresAt'] );
		$this->assertEquals( $expected_account_session['account_id'], $result['accountId'] );
		$this->assertEquals( $expected_account_session['is_live'], $result['isLive'] );
		$this->assertEquals( $expected_account_session['account_created'], $result['accountCreated'] );
		$this->assertEquals( $expected_account_session['publishable_key'], $result['publishableKey'] );

		$this->assertTrue( $this->onboarding_service->is_embedded_kyc_in_progress() );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_create_embedded_kyc_session_drops_stale_woopay_default_when_platform_default_is_off() {
		// Arrange: a WooPay default left by an earlier session, then a session where the platform does not ask for it.
		$this->mock_embedded_kyc_session( false );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		// Act.
		$this->onboarding_service->create_embedded_kyc_session( [] );

		// Assert.
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_create_embedded_kyc_session_does_not_store_woopay_default_for_existing_account() {
		// Resuming onboarding for a connected store (e.g. the "Continue onboarding" fallback) sends no selection.
		$this->mock_embedded_kyc_session( true, false );
		delete_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT );

		$this->onboarding_service->create_embedded_kyc_session( [] );

		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_create_embedded_kyc_session_keeps_woopay_default_for_existing_account() {
		// A default stored when the account was created survives the session being recreated, e.g. on reload.
		$this->mock_embedded_kyc_session( false, false );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$this->onboarding_service->create_embedded_kyc_session( [] );

		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	/**
	 * @dataProvider provider_explicit_woopay_selection
	 */
	public function test_create_embedded_kyc_session_does_not_store_woopay_default_with_explicit_selection( bool $woopay_selected ) {
		// Arrange.
		$this->mock_embedded_kyc_session();
		// A stale flag from an earlier session must not survive an explicit selection either.
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );
		$capabilities = [
			'card'         => true,
			'apple_google' => true,
			'woopay'       => $woopay_selected,
		];

		// Act.
		$this->onboarding_service->create_embedded_kyc_session( [], $capabilities );

		// Assert.
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
		$this->assertSame( $woopay_selected, WC_Payments::get_gateway()->get_option( 'platform_checkout' ) === 'yes' );
	}

	public function test_create_embedded_kyc_session_drops_stale_woopay_default_when_session_request_fails() {
		// Arrange: a WooPay default left by an earlier session, then a session request that fails.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client
			->method( 'initialize_onboarding_embedded_kyc' )
			->willThrowException( new API_Exception( 'test exception', 'server_error', 500 ) );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		// Act.
		$result = $this->onboarding_service->create_embedded_kyc_session(
			[],
			[
				'card'   => true,
				'woopay' => false,
			]
		);

		// Assert.
		$this->assertSame( [], $result );
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_create_embedded_kyc_session_keeps_woopay_default_when_session_request_fails_without_selection() {
		// Arrange: a WooPay default from an earlier session, then the plugin's own wizard (no selection) hits a failure.
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client
			->method( 'initialize_onboarding_embedded_kyc' )
			->willThrowException( new API_Exception( 'test exception', 'server_error', 500 ) );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		// Act.
		$result = $this->onboarding_service->create_embedded_kyc_session( [] );

		// Assert: nothing decided WooPay, so the earlier default stays for the retry.
		$this->assertSame( [], $result );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function provider_explicit_woopay_selection(): array {
		return [
			'WooPay deselected' => [ false ],
			'WooPay selected'   => [ true ],
		];
	}

	/**
	 * Stubs a successful embedded KYC session.
	 *
	 * @param bool $woopay_enabled_by_default Whether the platform asks for WooPay to be enabled by default.
	 * @param bool $account_created           Whether the session created the account.
	 *
	 * @return array The account session the API client returns.
	 */
	private function mock_embedded_kyc_session( bool $woopay_enabled_by_default = true, bool $account_created = true ): array {
		$account_session = [
			'client_secret'             => 'secret',
			'expires_at'                => time() + 3600,
			'account_id'                => 'acc_123',
			'is_live'                   => true,
			'account_created'           => $account_created,
			'publishable_key'           => 'pk_test_123',
			'woopay_enabled_by_default' => $woopay_enabled_by_default,
		];

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );
		$this->mock_api_client
			->method( 'initialize_onboarding_embedded_kyc' )
			->willReturn( $account_session );

		$this->onboarding_service->clear_embedded_kyc_in_progress();

		return $account_session;
	}

	public function test_create_embedded_kyc_session_no_wpcom_connection() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( false );

		// Act.
		$result = $this->onboarding_service->create_embedded_kyc_session( [] );

		// Assert.
		$this->assertEmpty( $result );
	}

	public function test_finalize_embedded_kyc() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$expected_result = [
			'success'           => true,
			'account_id'        => 'acc_id',
			'details_submitted' => true,
			'mode'              => 'test',
			'promotion_id'      => 'promotion_id',
		];
		$this->mock_api_client
			->method( 'finalize_onboarding_embedded_kyc' )
			->willReturn( $expected_result );

		$this->onboarding_service->set_embedded_kyc_in_progress();

		// Act.
		$result = $this->onboarding_service->finalize_embedded_kyc( 'en_US', 'source', [] );

		// Assert.
		$this->assertEquals( $expected_result['success'], $result['success'] );
		$this->assertEquals( $expected_result['account_id'], $result['account_id'] );
		$this->assertEquals( $expected_result['details_submitted'], $result['details_submitted'] );
		$this->assertEquals( $expected_result['mode'], $result['mode'] );
		$this->assertEquals( $expected_result['promotion_id'], $result['promotion_id'] );

		$this->assertFalse( $this->onboarding_service->is_embedded_kyc_in_progress() );
	}

	public function test_finalize_embedded_kyc_no_wpcom_connection() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( false );

		// Act.
		$result = $this->onboarding_service->finalize_embedded_kyc( 'en_US', 'source', [] );

		// Assert.
		$this->assertEquals( [ 'success' => false ], $result );
	}

	public function test_finalize_embedded_kyc_no_success() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_api_client
			->method( 'finalize_onboarding_embedded_kyc' )
			->willReturn( [ 'success' => false ] );

		// Assert.
		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Failed to finalize onboarding session.' );

		// Act.
		$this->onboarding_service->finalize_embedded_kyc( 'en_US', 'source', [] );
	}

	public function test_get_cached_business_types_with_no_server_connection() {
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'is_server_connected' )
			->willReturn( false );

		$this->assertEquals( [], $this->onboarding_service->get_cached_business_types() );
	}

	public function test_get_cached_business_types_fetches_and_reuses_saved_types() {
		$this->restore_captured_option_cache_on_tear_down();
		$cache = new Database_Cache();
		$cache->delete( Database_Cache::BUSINESS_TYPES_KEY );
		$business_types = [
			[
				'key'   => Country_Code::UNITED_STATES,
				'name'  => 'United States (US)',
				'types' => [
					[
						'key'        => 'individual',
						'name'       => 'Individual',
						'structures' => [],
					],
					[
						'key'        => 'company',
						'name'       => 'Company',
						'structures' => [
							[
								'key'  => 'single_member_llc',
								'name' => 'Single member llc',
							],
						],
					],
					[
						'key'        => 'non_profit',
						'name'       => 'Non profit',
						'structures' => [
							[
								'key'  => 'incorporated_non_profit',
								'name' => 'Incorporated non profit',
							],
						],
					],
					[
						'key'        => 'government_entity',
						'name'       => 'Government entity',
						'structures' => [
							[
								'key'  => 'governmental_unit',
								'name' => 'Governmental unit',
							],
						],
					],
				],
			],
		];
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client->expects( $this->once() )->method( 'get_onboarding_business_types' )->willReturn( $business_types );

		$onboarding_service = new WC_Payments_Onboarding_Service( $this->mock_api_client, $cache, $this->mock_session_service );
		$fresh_service      = new WC_Payments_Onboarding_Service( $this->mock_api_client, new Database_Cache(), $this->mock_session_service );
		$fetched            = $onboarding_service->get_cached_business_types();
		$cached             = $fresh_service->get_cached_business_types();

		$this->assertSame( $business_types, $fetched );
		$this->assertSame( $business_types, $cached );
		$this->assertSame( $business_types, get_option( 'wcpay_business_types_data' )['data'] ?? null );
	}

	public function test_get_cached_business_types_returns_false_when_no_types_are_available() {
		$this->restore_captured_option_cache_on_tear_down();
		$cache = new Database_Cache();
		$cache->delete( Database_Cache::BUSINESS_TYPES_KEY );
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client->expects( $this->once() )->method( 'get_onboarding_business_types' )->willReturn( [] );

		$onboarding_service = new WC_Payments_Onboarding_Service( $this->mock_api_client, $cache, $this->mock_session_service );

		$this->assertFalse( $onboarding_service->get_cached_business_types() );
	}

	public function test_add_admin_body_classes_when_not_onboarding() {
		$this->assertEquals( '', $this->onboarding_service->add_admin_body_classes() );
	}

	public function test_add_admin_body_classes_when_onboarding() {
		$_GET['path'] = '/payments/onboarding';

		$this->assertEquals( ' woocommerce-admin-is-loading', $this->onboarding_service->add_admin_body_classes() );
	}

	public function test_set_test_mode() {
		$this->onboarding_service->set_test_mode( true );

		$this->assertEquals( 'yes', get_option( WC_Payments_Onboarding_Service::TEST_MODE_OPTION, 'no' ) );

		$this->onboarding_service->set_test_mode( false );

		$this->assertEquals( 'no', get_option( WC_Payments_Onboarding_Service::TEST_MODE_OPTION, 'no' ) );

		delete_option( WC_Payments_Onboarding_Service::TEST_MODE_OPTION );
	}

	public function test_mode_changes_preserve_retired_experiment_history() {
		update_option( 'wcpay_test_mode_enabled_date', 12345 );

		$this->onboarding_service->set_test_mode( true );
		$this->assertSame( 'yes', get_option( 'wcpay_onboarding_test_mode' ) );
		$this->onboarding_service->set_test_mode( false );
		$this->assertSame( 'no', get_option( 'wcpay_onboarding_test_mode' ) );
		$this->assertEquals( 12345, get_option( 'wcpay_test_mode_enabled_date' ) );
	}

	public function test_mode_changes_do_not_start_retired_notice_timer() {
		$this->setExpectedDeprecated( 'WC_Payments_Onboarding_Service::maybe_handle_gateway_test_mode_toggle' );
		delete_option( 'wcpay_test_mode_enabled_date' );

		$this->onboarding_service->set_test_mode( true );
		$this->onboarding_service->maybe_handle_gateway_test_mode_toggle( [ 'test_mode' => 'no' ], [ 'test_mode' => 'yes' ] );

		$this->assertFalse( get_option( 'wcpay_test_mode_enabled_date' ) );
	}

	public function test_is_embedded_kyc_in_progress() {
		$this->assertFalse( $this->onboarding_service->is_embedded_kyc_in_progress() );

		$this->onboarding_service->set_embedded_kyc_in_progress();

		$this->assertTrue( $this->onboarding_service->is_embedded_kyc_in_progress() );

		$this->onboarding_service->clear_embedded_kyc_in_progress();

		$this->assertFalse( $this->onboarding_service->is_embedded_kyc_in_progress() );
	}

	/**
	 * @dataProvider data_get_from
	 */
	public function test_get_from( $expected, $referer, $get_params ) {
		$this->assertEquals( $expected, WC_Payments_Onboarding_Service::get_from( $referer, $get_params ) );
	}

	/**
	 * Data provider for test_get_from.
	 *
	 * @return array[]
	 */
	public function data_get_from(): array {
		return [
			'Unknown from'                                 => [
				'',
				'',
				[],
			],
			'Non-empty from GET param trumps everything'   => [
				'WCADMIN_PAYMENT_INCENTIVE',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout',
				[
					'source'                             => 'wcpay-connect-page',
					'wcpay-connect'                      => 'WCADMIN_PAYMENT_TASK',
					'wcpay-disable-onboarding-test-mode' => 'true',
					'from'                               => 'WCADMIN_PAYMENT_INCENTIVE',
				],
			],
			'Empty from GET param is ignored'              => [
				'WCADMIN_PAYMENT_TASK',
				'',
				[
					'from'          => '',
					'wcpay-connect' => 'WCADMIN_PAYMENT_TASK',
				],
			],
			'Via test to live param'                       => [
				'WCPAY_TEST_TO_LIVE',
				'any',
				[
					'wcpay-connect'                      => '1',
					'wcpay-disable-onboarding-test-mode' => 'true',
				],
			],
			'test to live param takes precedence'          => [
				'WCPAY_TEST_TO_LIVE',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[
					'wcpay-connect'                      => 'WCADMIN_PAYMENT_TASK',
					'wcpay-disable-onboarding-test-mode' => 'true',
				],
			],
			'Via reset account param'                      => [
				'WCPAY_RESET_ACCOUNT',
				'any',
				[
					'wcpay-connect'       => '1',
					'wcpay-reset-account' => 'true',
				],
			],
			'reset account param takes precedence'         => [
				'WCPAY_RESET_ACCOUNT',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[
					'wcpay-connect'       => 'WCADMIN_PAYMENT_TASK',
					'wcpay-reset-account' => 'true',
				],
			],
			'Via the wcpay-connect value - takes precedence over referer' => [
				'WCADMIN_PAYMENT_TASK',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[ 'wcpay-connect' => 'WCADMIN_PAYMENT_TASK' ],
			],
			'Via the wcpay-connect value - Payments task'  => [
				'WCADMIN_PAYMENT_TASK',
				'any',
				[ 'wcpay-connect' => 'WCADMIN_PAYMENT_TASK' ],
			],
			'Via the wcpay-connect value - Payments Settings' => [
				'WCADMIN_PAYMENT_SETTINGS',
				'any',
				[ 'wcpay-connect' => 'WCADMIN_PAYMENT_SETTINGS' ],
			],
			'Via the wcpay-connect value - Incentive page' => [
				'WCADMIN_PAYMENT_INCENTIVE',
				'any',
				[ 'wcpay-connect' => 'WCADMIN_PAYMENT_INCENTIVE' ],
			],
			'Via the wcpay-connect value - Connect page'   => [
				'WCPAY_CONNECT',
				'any',
				[ 'wcpay-connect' => 'WCPAY_CONNECT' ],
			],
			'Via the wcpay-connect value - Onboarding wizard' => [
				'WCPAY_ONBOARDING_WIZARD',
				'any',
				[ 'wcpay-connect' => 'WCPAY_ONBOARDING_WIZARD' ],
			],
			'Via the wcpay-connect value - Test to live'   => [
				'WCPAY_TEST_TO_LIVE',
				'any',
				[ 'wcpay-connect' => 'WCPAY_TEST_TO_LIVE' ],
			],
			'Via the wcpay-connect value - Reset account'  => [
				'WCPAY_RESET_ACCOUNT',
				'any',
				[ 'wcpay-connect' => 'WCPAY_RESET_ACCOUNT' ],
			],
			'Via the wcpay-connect value - WPCOM'          => [
				'WPCOM',
				'any',
				[ 'wcpay-connect' => 'WPCOM' ],
			],
			'Via the wcpay-connect value - Stripe'         => [
				'STRIPE',
				'any',
				[ 'wcpay-connect' => 'STRIPE' ],
			],
			'Invalid wcpay-connect value is ignored'       => [
				'',
				'any',
				[ 'wcpay-connect' => 'something' ],
			],
			'Via the referer URL - payments task'          => [
				'WCADMIN_PAYMENT_TASK',
				'/wp-admin/admin.php?page=wc-admin&task=payments',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - settings page'          => [
				'WCADMIN_PAYMENT_SETTINGS',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - NOX in-context'         => [
				'WCADMIN_NOX_IN_CONTEXT',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout&path=/woopayments/onboarding',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - incentive page'         => [
				'WCADMIN_PAYMENT_INCENTIVE',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fwc-pay-welcome-page',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - Connect page'           => [
				'WCPAY_CONNECT',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - Onboarding wizard'      => [
				'WCPAY_ONBOARDING_WIZARD',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fonboarding',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - WPCOM'                  => [
				'WPCOM',
				'http://public-api.wordpress.com/something',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - Stripe'                 => [
				'STRIPE',
				'http://something.stripe.com/something',
				[ 'wcpay-connect' => '1' ],
			],
		];
	}

	/**
	 * @dataProvider data_get_source
	 */
	public function test_get_source( $expected, $referer, $get_params ) {
		$this->assertEquals( $expected, WC_Payments_Onboarding_Service::get_source( $referer, $get_params ) );
	}

	/**
	 * Data provider for test_get_source.
	 *
	 * @return array[]
	 */
	public function data_get_source(): array {
		return [
			'Array path in referer is ignored without a TypeError' => [
				'wcadmin-settings-page',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout&path[]=/woopayments/onboarding',
				[],
			],
			'Valid source GET param trumps everything'    => [
				'wcpay-connect-page',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout',
				[
					'source'                             => 'wcpay-connect-page',
					'wcpay-connect'                      => 'WCADMIN_PAYMENT_TASK',
					'wcpay-disable-onboarding-test-mode' => 'true',
					'from'                               => 'WCADMIN_PAYMENT_INCENTIVE',
				],
			],
			'Invalid source GET param is ignored'         => [
				'wcadmin-payment-task',
				'',
				[
					'source'        => 'bogus',
					'wcpay-connect' => 'WCADMIN_PAYMENT_TASK',
				],
			],
			'unknown source GET param is ignored'         => [
				'wcadmin-payment-task',
				'',
				[
					'source'        => 'unknown',
					'wcpay-connect' => 'WCADMIN_PAYMENT_TASK',
				],
			],
			'Unknown source'                              => [
				'unknown',
				'',
				[],
			],
			'Via the wcpay-connect value'                 => [
				'wcadmin-payment-task',
				'any',
				[ 'wcpay-connect' => 'WCADMIN_PAYMENT_TASK' ],
			],
			'Via the referer URL - with valid source in it' => [
				'wcpay-go-live-task',
				'/wp-admin/admin.php?page=wc-admin&task=payments&source=wcpay-go-live-task',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - with invalid source in it' => [
				'wcadmin-payment-task',
				'/wp-admin/admin.php?page=wc-admin&task=payments&source=bogus',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - payments task'         => [
				'wcadmin-payment-task',
				'/wp-admin/admin.php?page=wc-admin&task=payments',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - settings page'         => [
				'wcadmin-settings-page',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - incentive page'        => [
				'wcadmin-incentive-page',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fwc-pay-welcome-page',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - Connect page'          => [
				'wcpay-connect-page',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - Overview page'         => [
				'wcpay-overview-page',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Foverview',
				[ 'wcpay-connect' => '1' ],
			],
			'Via the referer URL - Deposits/Payouts page' => [
				'wcpay-payouts-page',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fdeposits',
				[ 'wcpay-connect' => '1' ],
			],
			'Via test to live param'                      => [
				'wcpay-setup-live-payments',
				'any',
				[
					'wcpay-connect'                      => '1',
					'wcpay-disable-onboarding-test-mode' => 'true',
				],
			],
			'test to live param takes precedence'         => [
				'wcpay-setup-live-payments',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[
					'wcpay-connect'                      => 'WCADMIN_PAYMENT_TASK',
					'wcpay-disable-onboarding-test-mode' => 'true',
					'from'                               => 'WCADMIN_PAYMENT_INCENTIVE',
				],
			],
			'Via reset account param'                     => [
				'wcpay-reset-account',
				'any',
				[
					'wcpay-connect'       => '1',
					'wcpay-reset-account' => 'true',
				],
			],
			'reset account param takes precedence'        => [
				'wcpay-reset-account',
				'/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fconnect',
				[
					'wcpay-connect'       => 'WCADMIN_PAYMENT_TASK',
					'wcpay-reset-account' => 'true',
					'from'                => 'WCADMIN_PAYMENT_INCENTIVE',
				],
			],
			'wcpay-connect value takes precedence over from and referer' => [
				'wcadmin-payment-task',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout',
				[
					'wcpay-connect' => 'WCADMIN_PAYMENT_TASK',
					'from'          => 'WCADMIN_PAYMENT_INCENTIVE',
				],
			],
			'from value takes precedence over referer'    => [
				'wcadmin-incentive-page',
				'/wp-admin/admin.php?page=wc-settings&tab=checkout',
				[
					'wcpay-connect' => 'bogus',
					'from'          => 'WCADMIN_PAYMENT_INCENTIVE',
				],
			],
		];
	}

	/**
	 * Test that explicit 'live' mode overrides environment-based auto-detection.
	 */
	public function test_create_embedded_kyc_session_explicit_live_mode_overrides_auto_detection() {
		// Arrange: Force test mode via the onboarding test mode option (simulates leftover from test drive).
		WC_Payments_Onboarding_Service::set_test_mode( true );

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'initialize_onboarding_embedded_kyc' )
			->with( true ) // First arg is $live_account = true.
			->willReturn(
				[
					'client_secret'             => 'secret',
					'expires_at'                => time() + 3600,
					'account_id'                => 'acc_123',
					'is_live'                   => true,
					'account_created'           => true,
					'publishable_key'           => 'pk_live_123',
					'woopay_enabled_by_default' => false,
				]
			);

		$this->onboarding_service->clear_embedded_kyc_in_progress();

		// Act: Pass explicit 'live' mode.
		$result = $this->onboarding_service->create_embedded_kyc_session( [], [], 'live' );

		// Assert: The session was created and the test mode flag was cleared.
		$this->assertNotEmpty( $result );
		$this->assertFalse( WC_Payments_Onboarding_Service::is_test_mode_enabled() );
	}

	/**
	 * Test that dev mode forces test even when explicit 'live' is passed.
	 */
	public function test_create_embedded_kyc_session_dev_mode_forces_test_despite_explicit_live() {
		// Arrange: Force dev mode.
		WC_Payments::mode()->dev();

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'initialize_onboarding_embedded_kyc' )
			->with( false ) // First arg is $live_account = false (forced by dev mode).
			->willReturn(
				[
					'client_secret'             => 'secret',
					'expires_at'                => time() + 3600,
					'account_id'                => 'acc_123',
					'is_live'                   => false,
					'account_created'           => true,
					'publishable_key'           => 'pk_test_123',
					'woopay_enabled_by_default' => false,
				]
			);

		$this->onboarding_service->clear_embedded_kyc_in_progress();

		// Act: Pass explicit 'live' mode, but dev mode should override.
		$result = $this->onboarding_service->create_embedded_kyc_session( [], [], 'live' );

		// Assert.
		$this->assertNotEmpty( $result );
		$this->assertTrue( WC_Payments_Onboarding_Service::is_test_mode_enabled() );

		// Clean up: Reset mode to avoid affecting other tests.
		WC_Payments::mode()->live();
	}

	/**
	 * A connected store keeps the mode it was onboarded in, ignoring both the requested mode and auto-detection.
	 *
	 * @dataProvider data_connected_account_keeps_mode
	 *
	 * @param bool        $stored_test_mode Whether the store was onboarded in test mode.
	 * @param string|null $requested_mode   The mode the request asks for.
	 * @param string|null $ambient_mode     Gateway mode to force ('live' or 'test'), or null to leave the default.
	 *                                      Forcing the opposite of the stored mode proves the connected-store
	 *                                      branch beats auto-detection when no mode is requested.
	 */
	public function test_create_embedded_kyc_session_connected_account_keeps_mode( bool $stored_test_mode, ?string $requested_mode, ?string $ambient_mode = null ) {
		// Arrange: a connected store already onboarded in the stored mode.
		WC_Payments_Onboarding_Service::set_test_mode( $stored_test_mode );
		$this->mock_account_connected();

		if ( 'test' === $ambient_mode ) {
			WC_Payments::mode()->test();
		} elseif ( 'live' === $ambient_mode ) {
			WC_Payments::mode()->live();
		}

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		// The embedded session must be requested for the STORED mode, never the requested one.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'initialize_onboarding_embedded_kyc' )
			->with( ! $stored_test_mode ) // First arg $live_account is true only when the stored mode is live.
			->willReturn(
				[
					'client_secret'             => 'secret',
					'expires_at'                => time() + 3600,
					'account_id'                => 'acc_123',
					'is_live'                   => ! $stored_test_mode,
					'account_created'           => false,
					'publishable_key'           => $stored_test_mode ? 'pk_test_123' : 'pk_live_123',
					'woopay_enabled_by_default' => false,
				]
			);

		$this->onboarding_service->clear_embedded_kyc_in_progress();

		// Act.
		$result = $this->onboarding_service->create_embedded_kyc_session( [], [], $requested_mode );

		// Assert: the stored mode is unchanged regardless of the requested mode or auto-detection.
		$this->assertNotEmpty( $result );
		$this->assertSame( $stored_test_mode, WC_Payments_Onboarding_Service::is_test_mode_enabled() );

		// Clean up: reset any forced mode so it does not leak into other tests.
		if ( null !== $ambient_mode ) {
			WC_Payments::mode()->live();
		}
	}

	/**
	 * Data provider for the connected-store keep-mode test.
	 *
	 * The requested-mode rows prove an explicit request is ignored. The no-requested-mode rows force the
	 * opposite gateway mode, so auto-detection alone would switch the store's mode; they prove the connected-store
	 * branch wins. The no-mode path is the one WC core uses (WooPaymentsService::get_onboarding_kyc_session()
	 * sends no mode).
	 *
	 * @return array[]
	 */
	public function data_connected_account_keeps_mode(): array {
		return [
			'stored live, requested test -> stays live' => [ false, 'test' ],
			'stored live, requested live -> stays live' => [ false, 'live' ],
			'stored test, requested live -> stays test' => [ true, 'live' ],
			'stored test, requested test -> stays test' => [ true, 'test' ],
			'stored live, no mode, gateway test -> stays live' => [ false, null, 'test' ],
			'stored test, no mode, gateway live -> stays test' => [ true, null, 'live' ],
		];
	}

	/**
	 * init_test_drive_account refuses to run when a Stripe account is already connected.
	 */
	public function test_init_test_drive_account_throws_when_account_connected() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );
		$this->mock_account_connected();

		// Assert.
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'An account is already set up. Please reset the onboarding first.' );

		// Act.
		$this->onboarding_service->init_test_drive_account( Country_Code::UNITED_STATES );
	}

	/**
	 * Test backwards compatibility: no explicit mode falls back to auto-detection.
	 */
	public function test_create_embedded_kyc_session_no_explicit_mode_uses_auto_detection() {
		// Arrange: Ensure live mode (no test mode flag, no dev mode).
		WC_Payments_Onboarding_Service::set_test_mode( false );
		WC_Payments::mode()->live();

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'initialize_onboarding_embedded_kyc' )
			->with( true ) // First arg is $live_account = true (auto-detected as live).
			->willReturn(
				[
					'client_secret'             => 'secret',
					'expires_at'                => time() + 3600,
					'account_id'                => 'acc_123',
					'is_live'                   => true,
					'account_created'           => true,
					'publishable_key'           => 'pk_live_123',
					'woopay_enabled_by_default' => false,
				]
			);

		$this->onboarding_service->clear_embedded_kyc_in_progress();

		// Act: No explicit mode (backwards compat).
		$result = $this->onboarding_service->create_embedded_kyc_session( [] );

		// Assert.
		$this->assertNotEmpty( $result );
	}

	public function test_init_test_drive_account_drops_stale_woopay_default_with_explicit_selection() {
		// Arrange: a WooPay default left by an earlier session.
		$this->mock_test_drive_account_created();
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		// Act.
		$this->onboarding_service->init_test_drive_account(
			'US',
			[
				'card'   => true,
				'woopay' => false,
			]
		);

		// Assert.
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_init_test_drive_account_stores_woopay_default_without_selection() {
		// Arrange.
		$this->mock_test_drive_account_created();

		// Act.
		$this->onboarding_service->init_test_drive_account( 'US', [] );

		// Assert.
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_init_test_drive_account_stores_woopay_default_when_selection_includes_woopay() {
		// Arrange.
		$this->mock_test_drive_account_created();

		// Act.
		$this->onboarding_service->init_test_drive_account(
			'US',
			[
				'card'   => true,
				'woopay' => true,
			]
		);

		// Assert.
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
		$this->assertSame( 'yes', WC_Payments::get_gateway()->get_option( 'platform_checkout' ) );
	}

	public function test_init_test_drive_account_decides_woopay_default_after_applying_selection() {
		// Arrange: WooPay is on and the selection picks both WooPay and Link. Link wins, so applying the
		// selection turns WooPay off, which clears the flag.
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );
		$this->mock_test_drive_account_created();

		// Act.
		$this->onboarding_service->init_test_drive_account(
			'US',
			[
				'card'   => true,
				'link'   => true,
				'woopay' => true,
			]
		);

		// Assert: the flag is decided after the selection, so turning WooPay off did not drop it.
		// The success page still keeps WooPay off while Link is enabled.
		$this->assertSame( 'no', WC_Payments::get_gateway()->get_option( 'platform_checkout' ) );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	/**
	 * Stubs a test-drive account that the platform creates right away, asking for WooPay to be enabled by default.
	 */
	private function mock_test_drive_account_created(): void {
		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client
			->method( 'get_onboarding_data' )
			->willReturn(
				[
					'url'                       => false,
					'woopay_enabled_by_default' => true,
				]
			);
	}

	public function test_init_test_drive_account_merges_additional_account_data() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$captured_account_data = null;
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_onboarding_data' )
			->willReturnCallback(
				function ( $collect_payout_requirements, $return_url, $site_data, $user_data, $account_data ) use ( &$captured_account_data ) {
					$captured_account_data = $account_data;
					return [
						'url' => false,
					];
				}
			);

		// Act.
		$this->onboarding_service->init_test_drive_account( 'US', [], [ 'extra_bootstrapping' => false ] );

		// Assert: The `extra_bootstrapping => false` key should survive into the API call.
		$this->assertArrayHasKey( 'extra_bootstrapping', $captured_account_data );
		$this->assertFalse( $captured_account_data['extra_bootstrapping'] );
	}

	public function test_init_test_drive_account_without_additional_data_leaves_account_data_unchanged() {
		// Arrange.
		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$captured_account_data = null;
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_onboarding_data' )
			->willReturnCallback(
				function ( $collect_payout_requirements, $return_url, $site_data, $user_data, $account_data ) use ( &$captured_account_data ) {
					$captured_account_data = $account_data;
					return [
						'url' => false,
					];
				}
			);

		// Act.
		$this->onboarding_service->init_test_drive_account( 'US', [] );

		// Assert: No extra_bootstrapping key should be present.
		$this->assertArrayNotHasKey( 'extra_bootstrapping', $captured_account_data );
		// The base account data should still contain the expected keys.
		$this->assertArrayHasKey( 'setup_mode', $captured_account_data );
		$this->assertSame( 'test_drive', $captured_account_data['setup_mode'] );
	}

	public function test_add_woocommerce_store_id_to_request_adds_store_id() {
		$store_id = 'test-store-uuid-1234';
		update_option( 'woocommerce_store_id', $store_id );

		$args   = [ 'existing_key' => 'value' ];
		$result = $this->onboarding_service->add_woocommerce_store_id_to_request( $args );

		$this->assertSame( $store_id, $result['woocommerce_store_id'] );
		$this->assertSame( 'value', $result['existing_key'] );
	}

	public function test_add_woocommerce_store_id_to_request_returns_empty_string_when_option_missing() {
		delete_option( 'woocommerce_store_id' );

		$result = $this->onboarding_service->add_woocommerce_store_id_to_request( [] );

		$this->assertSame( '', $result['woocommerce_store_id'] );
	}

	public function test_update_enabled_payment_methods_ids_keeps_woopay_off_when_link_explicitly_enabled() {
		$gateway = $this->set_initial_wallet_settings( [ Payment_Method::CARD, LinkDefinition::get_id() ], 'yes' );

		$this->onboarding_service->update_enabled_payment_methods_ids( $gateway, [ 'woopay' => true ] );

		$this->assert_wallet_settings( $gateway, [ 'card', 'link' ], 'no' );
	}

	public function test_update_enabled_payment_methods_ids_keeps_woopay_off_when_link_enabled_via_capabilities() {
		$gateway = $this->set_initial_wallet_settings( [ Payment_Method::CARD ], 'yes' );

		$capabilities = [
			'woopay'                 => true,
			LinkDefinition::get_id() => true,
		];

		$this->onboarding_service->update_enabled_payment_methods_ids( $gateway, $capabilities );

		$this->assert_wallet_settings( $gateway, [ 'card', 'link' ], 'no' );
	}

	public function test_update_enabled_payment_methods_ids_enables_woopay_when_link_not_enabled() {
		$gateway = $this->set_initial_wallet_settings( [ Payment_Method::CARD ], 'no' );

		$this->onboarding_service->update_enabled_payment_methods_ids( $gateway, [ 'woopay' => true ] );

		$this->assert_wallet_settings( $gateway, [ 'card' ], 'yes' );
	}

	public function test_update_enabled_payment_methods_ids_disables_woopay_when_capability_absent() {
		$gateway = $this->set_initial_wallet_settings( [ Payment_Method::CARD ], 'yes' );

		$this->onboarding_service->update_enabled_payment_methods_ids( $gateway, [] );

		$this->assert_wallet_settings( $gateway, [ 'card' ], 'no' );
	}

	/**
	 * Creates the initial wallet choices on the real gateways captured in setup.
	 *
	 * @param array  $payment_methods Enabled payment method IDs.
	 * @param string $woopay          Saved WooPay setting.
	 */
	private function set_initial_wallet_settings( array $payment_methods, string $woopay ): WC_Payment_Gateway_WCPay {
		$this->restore_captured_option_cache_on_tear_down();
		$gateway      = WC_Payments::get_gateway();
		$link_gateway = WC_Payments::get_payment_gateway_map()[ LinkDefinition::get_id() ];
		$gateway->update_option( 'upe_enabled_payment_method_ids', $payment_methods );
		$gateway->update_option( 'platform_checkout', $woopay );
		$link_gateway->update_option( 'enabled', in_array( LinkDefinition::get_id(), $payment_methods, true ) ? 'yes' : 'no' );

		return $gateway;
	}

	/**
	 * Checks the saved wallet choice and the state the live gateways expose.
	 *
	 * @param WC_Payment_Gateway_WCPay $gateway         The card gateway.
	 * @param array                    $payment_methods Expected enabled payment method IDs.
	 * @param string                   $woopay          Expected WooPay setting.
	 */
	private function assert_wallet_settings( WC_Payment_Gateway_WCPay $gateway, array $payment_methods, string $woopay ): void {
		$stored_settings = get_option( $gateway->get_option_key() );
		$this->assertSame( $payment_methods, $stored_settings['upe_enabled_payment_method_ids'] ?? null );
		$this->assertSame( $woopay, $stored_settings['platform_checkout'] ?? null );
		$this->assertSame( $payment_methods, $gateway->get_upe_enabled_payment_method_ids() );
		$this->assertSame( $woopay, $gateway->get_option( 'platform_checkout' ) );

		$link_gateway    = WC_Payments::get_payment_gateway_map()[ LinkDefinition::get_id() ];
		$link_is_enabled = in_array( 'link', $payment_methods, true );
		$link_settings   = get_option( $link_gateway->get_option_key() );
		$this->assertSame( $link_is_enabled ? 'yes' : 'no', $link_settings['enabled'] ?? null );
		$this->assertSame( $link_is_enabled, $link_gateway->is_enabled() );
	}

	public function test_maybe_add_test_drive_settings_adds_capabilities_and_keeps_transient() {
		set_transient(
			WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT,
			[
				'capabilities'            => [ 'link_payments' => [ 'requested' => 'true' ] ],
				'enabled_payment_methods' => [ 'card', 'link' ],
			],
			HOUR_IN_SECONDS
		);

		$args = $this->onboarding_service->maybe_add_test_drive_settings_to_new_account_request( [ 'account_data' => [] ] );

		$this->assertSame( [ 'link_payments' => [ 'requested' => 'true' ] ], $args['account_data']['capabilities'] );
		$this->assertNotFalse( get_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT ) );

		delete_transient( WC_Payments_Account::ONBOARDING_TEST_DRIVE_SETTINGS_FOR_LIVE_ACCOUNT );
	}
}
