<?php
/**
 * Class WC_Payments_Customer_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Order_Status;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;

/**
 * WC_Payments_Customer_Service unit tests.
 */
class WC_Payments_Customer_Service_Test extends WCPAY_UnitTestCase {

	const CUSTOMER_LIVE_META_KEY = '_wcpay_customer_id_live';
	const CUSTOMER_TEST_META_KEY = '_wcpay_customer_id_test';

	private const ORDER_BILLING_EMAIL  = 'guest-778@example.com';
	private const CUSTOMER_EMAIL       = 'customer-778@example.com';
	private const INSIDE_GRACE_PERIOD  = MINUTE_IN_SECONDS;
	private const OUTSIDE_GRACE_PERIOD = 15 * MINUTE_IN_SECONDS;

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Customer_Service
	 */
	private $customer_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_account;

	/**
	 * Mock WC_Payments_Session_Service.
	 *
	 * @var WC_Payments_Session_Service|MockObject
	 */
	private $mock_session_service;

	/**
	 * Snapshotted in set_up: these globals are process-shared, so an order-pay test would
	 * otherwise leak its query vars into later tests.
	 *
	 * @var array
	 */
	private $original_wp_query_vars = [];

	/**
	 * @var array
	 */
	private $original_wp_query_query_vars = [];

	/**
	 * Mock WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service|MockObject
	 */
	private $mock_order_service;

	private const ORDER_PAY_GET_FIELDS  = [
		'pay_for_order' => true,
		'key'           => true,
	];
	private const ORDER_PAY_POST_FIELDS = [
		'check_submission' => true,
		'email'            => true,
	];

	/**
	 * Order-pay request fields present before the fixture runs.
	 *
	 * @var array
	 */
	private $original_get = [];

	/**
	 * Email verification fields present before the fixture runs.
	 *
	 * @var array
	 */
	private $original_post = [];

	/**
	 * Session entries before this fixture.
	 *
	 * @var array
	 */
	private $original_session_entries = [];

	/**
	 * Pre-test setup.
	 */
	public function set_up() {
		parent::set_up();

		$this->original_get  = array_intersect_key( $_GET, self::ORDER_PAY_GET_FIELDS );
		$this->original_post = array_intersect_key( $_POST, self::ORDER_PAY_POST_FIELDS );

		global $wp, $wp_query;
		$this->original_wp_query_vars       = $wp->query_vars ?? [];
		$this->original_wp_query_query_vars = $wp_query->query_vars ?? [];

		$this->mock_api_client      = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_account         = $this->createMock( WC_Payments_Account::class );
		$this->mock_session_service = $this->createMock( WC_Payments_Session_Service::class );

		$this->customer_service = new WC_Payments_Customer_Service( $this->mock_api_client, $this->mock_account, $this->mock_session_service, WC_Payments::get_order_service() );

		$session = WC()->session;
		foreach ( [ WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY, WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_OWNER_KEY ] as $key ) {
			$this->original_session_entries[ $key ] = $session->get( $key );
			$session->set( $key, null );
		}
	}

	/**
	 * Post-test teardown
	 */
	public function tear_down() {
		$_GET  = array_replace( array_diff_key( $_GET, self::ORDER_PAY_GET_FIELDS ), $this->original_get );
		$_POST = array_replace( array_diff_key( $_POST, self::ORDER_PAY_POST_FIELDS ), $this->original_post );

		global $wp, $wp_query;
		$wp->query_vars       = $this->original_wp_query_vars;
		$wp_query->query_vars = $this->original_wp_query_query_vars;

		delete_user_option( 1, self::CUSTOMER_LIVE_META_KEY );
		delete_user_option( 1, self::CUSTOMER_TEST_META_KEY );
		delete_user_option( 1, '_wcpay_customer_id' );
		WC_Payments::mode()->live();
		foreach ( $this->original_session_entries as $key => $value ) {
			WC()->session->set( $key, $value );
		}
		WC_Subscriptions::set_wcs_is_checkout_blocks_api_request( null );
		parent::tear_down();
	}

	/**
	 * Test get customer ID by user ID for live mode.
	 */
	public function test_get_customer_id_by_user_id() {
		update_user_option( 1, self::CUSTOMER_LIVE_META_KEY, 'cus_test12345' );

		$customer_id = $this->customer_service->get_customer_id_by_user_id( 1 );

		$this->assertEquals( 'cus_test12345', $customer_id );
	}

	/**
	 * Test get customer ID by user ID for test mode.
	 */
	public function test_get_customer_id_by_user_id_test_mode() {
		WC_Payments::mode()->test();
		update_user_option( 1, self::CUSTOMER_TEST_META_KEY, 'cus_test12345' );

		$customer_id = $this->customer_service->get_customer_id_by_user_id( 1 );

		$this->assertEquals( 'cus_test12345', $customer_id );
	}

	public function test_get_customer_id_by_user_id_migrates_deprecated_meta_to_live_key_for_live_accounts() {
		// We're using test mode here to assert the account is migrated to the live key regardless of it.
		WC_Payments::mode()->test();
		update_user_option( 1, '_wcpay_customer_id', 'cus_12345' );
		$this->mock_account->method( 'get_is_live' )->willReturn( true );

		$customer_id = $this->customer_service->get_customer_id_by_user_id( 1 );

		$this->assertNull( $customer_id );
		$this->assertEquals( 'cus_12345', get_user_option( self::CUSTOMER_LIVE_META_KEY, 1 ) );
		$this->assertFalse( get_user_option( self::CUSTOMER_TEST_META_KEY, 1 ) );
		$this->assertFalse( get_user_option( '_wcpay_customer_id', 1 ) );
	}

	public function test_get_customer_id_by_user_id_migrates_deprecated_meta_to_live_key_for_undefined_accounts() {
		update_user_option( 1, '_wcpay_customer_id', 'cus_12345' );
		$this->mock_account->method( 'get_is_live' )->willReturn( null );

		$customer_id = $this->customer_service->get_customer_id_by_user_id( 1 );

		$this->assertEquals( 'cus_12345', $customer_id );
		$this->assertEquals( 'cus_12345', get_user_option( self::CUSTOMER_LIVE_META_KEY, 1 ) );
		$this->assertFalse( get_user_option( self::CUSTOMER_TEST_META_KEY, 1 ) );
		$this->assertFalse( get_user_option( '_wcpay_customer_id', 1 ) );
	}

	public function test_get_customer_id_by_user_id_migrates_deprecated_meta_to_test_key_for_test_accounts() {
		// We're using live mode here to assert the account is migrated to the test key regardless of it.
		update_user_option( 1, '_wcpay_customer_id', 'cus_12345' );
		$this->mock_account->method( 'get_is_live' )->willReturn( false );

		$customer_id = $this->customer_service->get_customer_id_by_user_id( 1 );

		$this->assertNull( $customer_id );
		$this->assertEquals( 'cus_12345', get_user_option( self::CUSTOMER_TEST_META_KEY, 1 ) );
		$this->assertFalse( get_user_option( self::CUSTOMER_LIVE_META_KEY, 1 ) );
		$this->assertFalse( get_user_option( '_wcpay_customer_id', 1 ) );
	}

	/**
	 * Test get customer ID by user ID when no stored customer ID.
	 */
	public function test_get_customer_id_by_user_id_when_no_stored_customer_id() {
		$customer_id = $this->customer_service->get_customer_id_by_user_id( 1 );

		$this->assertEquals( null, $customer_id );
	}

	/**
	 * Test get customer ID by user ID with null user ID.
	 */
	public function test_get_customer_id_by_user_id_with_null_user_id() {
		$customer_id = $this->customer_service->get_customer_id_by_user_id( null );

		$this->assertEquals( null, $customer_id );
	}

	/**
	 * Test get customer ID by user ID with user ID of 0.
	 */
	public function test_get_customer_id_by_user_id_with_user_id_of_zero() {
		$customer_id = $this->customer_service->get_customer_id_by_user_id( 0 );

		$this->assertEquals( null, $customer_id );
	}

	/**
	 * Test create customer for user for live mode.
	 *
	 * @throws API_Exception
	 */
	public function test_create_customer_for_user() {
		$user             = new WP_User( 1 );
		$user->user_login = 'testUser';

		$mock_customer_data = $this->get_mock_customer_data();

		$this->mock_session_service
			->method( 'get_sift_session_id' )
			->willReturn( 'sift_session_id' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->with(
				array_merge(
					$mock_customer_data,
					[ 'session_id' => 'sift_session_id' ]
				)
			)
			->willReturn( 'cus_test12345' );

		$customer_id = $this->customer_service->create_customer_for_user( $user, $mock_customer_data );

		$this->assertEquals( 'cus_test12345', $customer_id );
		$this->assertEquals( 'cus_test12345', get_user_option( self::CUSTOMER_LIVE_META_KEY, $user->ID ) );
		$this->assertEquals( false, get_user_option( self::CUSTOMER_TEST_META_KEY, $user->ID ) );
	}

	/**
	 * Test create customer for user for test mode.
	 */
	public function test_create_customer_for_user_test_mode() {
		WC_Payments::mode()->test();
		$user             = new WP_User( 1 );
		$user->user_login = 'testUser';

		$mock_customer_data = $this->get_mock_customer_data();

		$this->mock_session_service
			->method( 'get_sift_session_id' )
			->willReturn( 'sift_session_id' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->with(
				array_merge(
					$mock_customer_data,
					[ 'session_id' => 'sift_session_id' ]
				)
			)
			->willReturn( 'cus_test12345' );

		$customer_id = $this->customer_service->create_customer_for_user( $user, $mock_customer_data );

		$this->assertEquals( 'cus_test12345', $customer_id );
		$this->assertEquals( 'cus_test12345', get_user_option( self::CUSTOMER_TEST_META_KEY, $user->ID ) );
		$this->assertEquals( false, get_user_option( self::CUSTOMER_LIVE_META_KEY, $user->ID ) );
	}

	/**
	 * Test update customer for user.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_for_user() {
		$user = new WP_User( 0 );

		$mock_customer_data = $this->get_mock_customer_data();

		$this->mock_api_client->expects( $this->once() )
			->method( 'update_customer' )
			->with(
				'cus_test12345',
				$mock_customer_data
			);

		$customer_id = $this->customer_service->update_customer_for_user(
			'cus_test12345',
			$user,
			$mock_customer_data
		);

		$this->assertEquals( 'cus_test12345', $customer_id );
	}

	/**
	 * Test non logged in user keeps its customer id saved in the Session.
	 */
	public function test_non_logged_in_user_saves_customer_id_in_session() {
		$user               = new WP_User( 0 );
		$mock_customer_data = $this->get_mock_customer_data();
		$customer_id        = 'cus_test12345';

		$this->mock_session_service
			->method( 'get_sift_session_id' )
			->willReturn( 'sift_session_id' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->with(
				array_merge(
					$mock_customer_data,
					[ 'session_id' => 'sift_session_id' ]
				)
			)
			->willReturn( $customer_id );

		$this->customer_service->create_customer_for_user( $user, $mock_customer_data );
		$this->assertEquals(
			WC()->session->get( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY ),
			$this->customer_service->get_customer_id_by_user_id( 0 )
		);

		$this->assertEquals(
			WC()->session->get( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY ),
			$customer_id
		);
	}

	/**
	 * Test a customer id stored in another session is not reused.
	 */
	public function test_non_logged_in_user_does_not_get_customer_id_stored_in_another_session() {
		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_test12345' );

		$this->customer_service->create_customer_for_user( new WP_User( 0 ), $this->get_mock_customer_data() );
		$session_owner = WC()->session->get( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_OWNER_KEY );
		$this->assertSame( WC()->session->get_customer_id(), $session_owner );

		WC()->session->set( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_OWNER_KEY, 't_another_session' );

		$this->assertNull( $this->customer_service->get_customer_id_by_user_id( 0 ) );
	}

	/**
	 * Test a customer id without the session it was stored in is not reused.
	 */
	public function test_non_logged_in_user_does_not_get_customer_id_stored_in_unknown_session() {
		WC()->session->set( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY, 'cus_test12345' );

		$this->assertNull( $this->customer_service->get_customer_id_by_user_id( 0 ) );
	}

	/**
	 * Test the customer id in the session is added to the account created during checkout.
	 */
	public function test_add_customer_id_to_user() {
		WC_Subscriptions::set_wcs_is_checkout_blocks_api_request( '__return_true' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_test12345' );

		$this->customer_service->create_customer_for_user( new WP_User( 0 ), $this->get_mock_customer_data() );
		$this->customer_service->add_customer_id_to_user( 1 );

		$this->assertSame( 'cus_test12345', $this->customer_service->get_customer_id_by_user_id( 1 ) );
	}

	/**
	 * Test a customer id stored in another session is not added to the account created during checkout.
	 */
	public function test_add_customer_id_to_user_ignores_customer_id_stored_in_another_session() {
		WC_Subscriptions::set_wcs_is_checkout_blocks_api_request( '__return_true' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_test12345' );

		$this->customer_service->create_customer_for_user( new WP_User( 0 ), $this->get_mock_customer_data() );
		WC()->session->set( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_OWNER_KEY, 't_another_session' );
		$this->customer_service->add_customer_id_to_user( 1 );

		$this->assertNull( $this->customer_service->get_customer_id_by_user_id( 1 ) );
	}

	/**
	 * Test a customer id that already belongs to another user is not added to the account created during checkout.
	 */
	public function test_add_customer_id_to_user_ignores_customer_id_bound_to_another_user() {
		WC_Subscriptions::set_wcs_is_checkout_blocks_api_request( '__return_true' );
		$other_user_id = self::factory()->user->create();
		update_user_option( $other_user_id, self::CUSTOMER_LIVE_META_KEY, 'cus_test12345' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_test12345' );

		$this->customer_service->create_customer_for_user( new WP_User( 0 ), $this->get_mock_customer_data() );
		$this->customer_service->add_customer_id_to_user( 1 );

		$this->assertNull( $this->customer_service->get_customer_id_by_user_id( 1 ) );
	}

	/**
	 * Test a customer id that belongs to another user under the deprecated key is not added to the account created during checkout.
	 */
	public function test_add_customer_id_to_user_ignores_customer_id_bound_to_another_user_under_deprecated_key() {
		WC_Subscriptions::set_wcs_is_checkout_blocks_api_request( '__return_true' );
		$other_user_id = self::factory()->user->create();
		update_user_option( $other_user_id, '_wcpay_customer_id', 'cus_test12345' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_test12345' );

		$this->customer_service->create_customer_for_user( new WP_User( 0 ), $this->get_mock_customer_data() );
		$this->customer_service->add_customer_id_to_user( 1 );

		$this->assertNull( $this->customer_service->get_customer_id_by_user_id( 1 ) );
	}

	/**
	 * Test a registered user's customer id is not stored in the session.
	 */
	public function test_create_customer_for_registered_user_does_not_save_customer_id_in_session() {
		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_test12345' );

		$this->customer_service->create_customer_for_user( new WP_User( 1 ), $this->get_mock_customer_data() );

		$this->assertNull( WC()->session->get( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY ) );
		$this->assertNull( WC()->session->get( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_OWNER_KEY ) );
	}

	/**
	 * Test update customer for user when user not found for live mode.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_for_user_when_user_not_found() {
		$user             = new WP_User( 1 );
		$user->user_login = 'testUser';

		$mock_customer_data = $this->get_mock_customer_data();

		// Wire the mock to throw a resource not found exception.
		$this->mock_api_client->expects( $this->once() )
			->method( 'update_customer' )
			->with(
				'cus_test12345',
				$mock_customer_data
			)
			->willThrowException( new API_Exception( 'Error Message', 'resource_missing', 400 ) );

		// Check that the API call to create customer happens.
		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->with(
				array_merge(
					$mock_customer_data,
					[ 'session_id' => null ]
				)
			)
			->willReturn( 'cus_test67890' );

		$customer_id = $this->customer_service->update_customer_for_user(
			'cus_test12345',
			$user,
			$mock_customer_data
		);

		$this->assertEquals( 'cus_test67890', $customer_id );
		$this->assertEquals( 'cus_test67890', get_user_option( self::CUSTOMER_LIVE_META_KEY, $user->ID ) );
	}

	/**
	 * Test update customer for user when user not found for test mode.
	 */
	public function test_update_customer_for_user_when_user_not_found_test_mode() {
		WC_Payments::mode()->test();
		$user             = new WP_User( 1 );
		$user->user_login = 'testUser';

		$mock_customer_data = $this->get_mock_customer_data();

		// Wire the mock to throw a resource not found exception.
		$this->mock_api_client->expects( $this->once() )
			->method( 'update_customer' )
			->with(
				'cus_test12345',
				$mock_customer_data
			)
			->willThrowException( new API_Exception( 'Error Message', 'resource_missing', 400 ) );

		// Check that the API call to create customer happens.
		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->with(
				array_merge(
					$mock_customer_data,
					[ 'session_id' => null ]
				)
			)
			->willReturn( 'cus_test67890' );

		$customer_id = $this->customer_service->update_customer_for_user(
			'cus_test12345',
			$user,
			$mock_customer_data
		);

		$this->assertEquals( 'cus_test67890', $customer_id );
		$this->assertEquals( 'cus_test67890', get_user_option( self::CUSTOMER_TEST_META_KEY, $user->ID ) );
	}

	/**
	 * Test update customer for user when a general exception is thrown.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_for_user_when_general_exception_is_thrown() {
		$user             = new WP_User( 1 );
		$user->user_login = 'testUser';

		$mock_customer_data = $this->get_mock_customer_data();

		// Wire the mock to throw a resource not found exception.
		$this->mock_api_client->expects( $this->once() )
			->method( 'update_customer' )
			->with(
				'cus_test12345',
				$mock_customer_data
			)
			->willThrowException( new API_Exception( 'Generic Error Message', 'generic_error', 500 ) );

		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Generic Error Message' );

		$this->customer_service->update_customer_for_user(
			'cus_test12345',
			$user,
			$mock_customer_data
		);
	}

	public function test_set_default_payment_method_for_customer() {
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'update_customer' )
			->with(
				'cus_12345',
				[
					'invoice_settings' => [ 'default_payment_method' => 'pm_mock' ],
				]
			);

			$this->customer_service->set_default_payment_method_for_customer( 'cus_12345', 'pm_mock' );
	}

	public function test_get_payment_methods_for_customer_fetches_from_api() {
		$mock_payment_methods = [
			[ 'id' => 'pm_mock1' ],
			[ 'id' => 'pm_mock2' ],
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_methods' )
			->with( 'cus_12345', 'card' )
			->willReturn( [ 'data' => $mock_payment_methods ] );

		$response = $this->customer_service->get_payment_methods_for_customer( 'cus_12345' );

		$this->assertEquals( $mock_payment_methods, $response );
	}

	public function test_get_payment_methods_for_customer_no_customer() {
		$this->mock_api_client
			->expects( $this->never() )
			->method( 'get_payment_methods' );

		$response = $this->customer_service->get_payment_methods_for_customer( '' );
		$this->assertEquals( [], $response );
	}

	public function test_update_payment_method_with_billing_details_from_order() {
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'update_payment_method' )
			->with(
				'pm_mock',
				[
					'billing_details' => [
						'address' => [
							'city'        => 'WooCity',
							'country'     => Country_Code::UNITED_STATES,
							'line1'       => 'WooAddress',
							'line2'       => '',
							'postal_code' => '12345',
							'state'       => 'NY',
						],
						'email'   => 'admin@example.org',
						'name'    => 'Jeroen Sormani',
						'phone'   => '555-32123',
					],
				]
			);

		$order = WC_Helper_Order::create_order();

		$this->customer_service->update_payment_method_with_billing_details_from_order( 'pm_mock', $order );
	}

	public function test_update_payment_method_with_billing_details_from_checkout_fields() {
		add_filter(
			'woocommerce_billing_fields',
			function ( $fields ) {
				unset( $fields['billing_company'] );
				unset( $fields['billing_country'] );
				unset( $fields['billing_address_1'] );
				unset( $fields['billing_address_2'] );
				unset( $fields['billing_city'] );
				unset( $fields['billing_state'] );
				unset( $fields['billing_phone'] );
				return $fields;
			}
		);
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'update_payment_method' )
			->with(
				'pm_mock',
				[
					'billing_details' => [
						'address' => [
							'postal_code' => '12345',
						],
						'email'   => 'admin@example.org',
						'name'    => 'Jeroen Sormani',
					],
				]
			);

		$order = WC_Helper_Order::create_order();

		$this->customer_service->update_payment_method_with_billing_details_from_order( 'pm_mock', $order );

		remove_all_filters( 'woocommerce_billing_fields' );
	}

	public function test_get_payment_methods_for_customer_not_throw_resource_missing_code_exception() {
		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_methods' )
			->with( 'cus_test12345' )
			->willThrowException( new API_Exception( 'Error Message', 'resource_missing', 400 ) );

		try {
			$methods = $this->customer_service->get_payment_methods_for_customer( 'cus_test12345' );
			// We return an empty array as the exception was handled in the function and not bubbled up.
			$this->assertEquals( $methods, [] );
		} catch ( API_Exception $e ) {
			$this->fail( 'customer_service->get_payment_methods_for_customer not handling the resource_missing code of API_Exception.' );
		}
	}

	public function test_map_customer_data_from_order() {
		$mock_order    = $this->get_mock_wc_object_for_customer_data( WC_Order::class );
		$expected_data = $this->get_mock_customer_data();

		$customer_data = WC_Payments_Customer_Service::map_customer_data( $mock_order );

		$this->assertEquals( $expected_data, $customer_data );
	}

	public function test_map_customer_data_from_customer() {
		$mock_customer = $this->get_mock_wc_object_for_customer_data( WC_Customer::class );
		$expected_data = $this->get_mock_customer_data();

		$customer_data = WC_Payments_Customer_Service::map_customer_data( null, $mock_customer );

		$this->assertEquals( $expected_data, $customer_data );
	}

	public function test_map_customer_data_from_logged_in_customer() {
		$mock_customer = $this->get_mock_wc_object_for_customer_data( WC_Customer::class );
		$mock_customer->method( 'get_username' )->willReturn( 'testUser' );

		// Logged-in user should have a description.
		$expected_data = $this->get_mock_customer_data( [ 'description' => 'Name: Test Name, Username: testUser' ] );

		$customer_data = WC_Payments_Customer_Service::map_customer_data( null, $mock_customer );

		$this->assertEquals( $expected_data, $customer_data );
	}

	public function test_map_customer_data_from_order_and_customer() {
		$order_email = 'mock@order.email';

		$mock_order    = $this->get_mock_wc_object_for_customer_data( WC_Order::class, [ 'get_billing_email' => $order_email ] );
		$mock_customer = $this->get_mock_wc_object_for_customer_data( WC_Customer::class );
		$mock_customer->method( 'get_username' )->willReturn( 'testUser' );

		$expected_data = $this->get_mock_customer_data(
			[
				// The email on order should override the customer email.
				'email'       => 'mock@order.email',
				// Logged-in user should have a description.
				'description' => 'Name: Test Name, Username: testUser',
			]
		);

		$customer_data = WC_Payments_Customer_Service::map_customer_data( $mock_order, $mock_customer );

		$this->assertEquals( $expected_data, $customer_data );
	}

	public function test_map_customer_data_from_nulls() {
		$customer_data = WC_Payments_Customer_Service::map_customer_data();
		$this->assertEmpty( $customer_data );
	}

	private function get_mock_wc_object_for_customer_data( $object_class, $mock_return_overrides = [] ) {
		$mock_object = $this->getMockBuilder( $object_class )
			->disableOriginalConstructor()
			->getMock();

		$mock_return_values = array_merge(
			[
				'get_billing_first_name'  => 'Test',
				'get_billing_last_name'   => 'Name',
				'get_billing_email'       => 'test@customer.email',
				'get_billing_phone'       => '123456',
				'get_billing_address_1'   => '1 Street St',
				'get_billing_address_2'   => '',
				'get_billing_postcode'    => '09876',
				'get_billing_city'        => 'City',
				'get_billing_state'       => 'State',
				'get_billing_country'     => Country_Code::UNITED_STATES,
				'get_shipping_first_name' => 'Shipping',
				'get_shipping_last_name'  => 'Ship',
				'get_shipping_address_1'  => '2 Street St',
				'get_shipping_address_2'  => '',
				'get_shipping_postcode'   => '76543',
				'get_shipping_city'       => 'City2',
				'get_shipping_state'      => 'State2',
				'get_shipping_country'    => Country_Code::UNITED_STATES,
			],
			$mock_return_overrides
		);

		foreach ( $mock_return_values as $method => $value ) {
			$mock_object->method( $method )->willReturn( $value );
		}

		return $mock_object;
	}

	private function get_mock_customer_data( $overrides = [] ) {
		return array_merge(
			[
				'name'        => 'Test Name',
				'description' => 'Name: Test Name, Guest',
				'email'       => 'test@customer.email',
				'phone'       => '123456',
				'address'     => [
					'line1'       => '1 Street St',
					'line2'       => '',
					'postal_code' => '09876',
					'city'        => 'City',
					'state'       => 'State',
					'country'     => Country_Code::UNITED_STATES,
				],
				'shipping'    => [
					'name'    => 'Shipping Ship',
					'address' => [
						'line1'       => '2 Street St',
						'line2'       => '',
						'postal_code' => '76543',
						'city'        => 'City2',
						'state'       => 'State2',
						'country'     => Country_Code::UNITED_STATES,
					],
				],
			],
			$overrides
		);
	}

	/**
	 * Points the current request at the order-pay endpoint for the given order.
	 *
	 * @param \WC_Order $order The order being paid.
	 */
	private function setup_pay_for_order_request( \WC_Order $order ) {
		global $wp, $wp_query;
		$wp->query_vars       = array_merge( (array) ( $wp->query_vars ?? [] ), [ 'order-pay' => strval( $order->get_id() ) ] );
		$wp_query->query_vars = array_merge( (array) ( $wp_query->query_vars ?? [] ), [ 'order-pay' => strval( $order->get_id() ) ] );
		set_query_var( 'order-pay', $order->get_id() );

		$_GET['pay_for_order'] = 'true';
		$_GET['key']           = $order->get_order_key();
	}

	/**
	 * Asserts the order's billing details did not reach the customer data.
	 *
	 * @param array|null $result The return value under test.
	 */
	private function assert_order_data_withheld( $result ) {
		$this->assertIsArray( $result );

		$this->assertSame( ' ', $result['name'] );
		$this->assertEmpty( $result['email'] );
		$this->assertEmpty( $result['billing_country'] );
		$this->assertNull( $result['address'] );
	}

	/**
	 * Test get_prepared_customer_data returns null when not on a relevant page.
	 */
	public function test_get_prepared_customer_data_returns_null_when_not_on_relevant_page() {
		unset( $_GET['pay_for_order'] );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assertNull( $result );
	}

	/**
	 * Test get_prepared_customer_data returns order data when the user can pay for the order.
	 */
	public function test_get_prepared_customer_data_returns_order_data_when_user_can_pay() {
		$customer_id = $this->factory->user->create(
			[
				'role'       => 'customer',
				'first_name' => 'Profile',
				'last_name'  => 'Name',
				'user_email' => self::CUSTOMER_EMAIL,
				'meta_input' => [
					'billing_email'     => 'profile-billing@example.com',
					'billing_address_1' => '12 Profile Road',
					'billing_country'   => Country_Code::UNITED_STATES,
				],
			]
		);
		$order       = new WC_Order();
		$order->set_customer_id( $customer_id );
		$order->set_status( Order_Status::PENDING );
		$order->set_total( '18.40' );
		$order->set_address(
			[
				'first_name' => 'Rowan',
				'last_name'  => 'Price',
				'email'      => 'rowan.order@example.com',
				'address_1'  => '48 Order Lane',
				'address_2'  => 'Unit 7',
				'city'       => 'Toronto',
				'state'      => 'ON',
				'postcode'   => 'M5V 1A1',
				'country'    => Country_Code::CANADA,
			]
		);
		$order->save();

		wp_set_current_user( $customer_id );
		$this->setup_pay_for_order_request( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assertIsArray( $result );
		$this->assertSame( 'Rowan Price', $result['name'] );
		$this->assertSame( 'rowan.order@example.com', $result['email'] );
		$this->assertSame( 'CA', $result['billing_country'] );
		$address = $result['address'];
		ksort( $address );
		$this->assertSame(
			[
				'city'        => 'Toronto',
				'country'     => 'CA',
				'line1'       => '48 Order Lane',
				'line2'       => 'Unit 7',
				'postal_code' => 'M5V 1A1',
				'state'       => 'ON',
			],
			$address
		);
	}

	/**
	 * Test get_prepared_customer_data does not return order data when the user cannot pay for the order.
	 */
	public function test_get_prepared_customer_data_omits_order_data_when_user_cannot_pay() {
		$order = WC_Helper_Order::create_order();
		$order->save();

		// Set a different user who is not the order owner.
		$other_user_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $other_user_id );
		$this->setup_pay_for_order_request( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	/**
	 * Test get_prepared_customer_data returns order data for a guest order (no user assigned).
	 */
	public function test_get_prepared_customer_data_returns_order_data_for_guest_order() {
		$order = new WC_Order();
		$order->set_status( Order_Status::PENDING );
		$order->set_total( '50.00' );
		$order->set_address(
			[
				'first_name' => 'Mina',
				'last_name'  => 'Lee',
				'email'      => self::ORDER_BILLING_EMAIL,
				'country'    => Country_Code::UNITED_STATES,
				'address_1'  => '25 Market Street',
				'address_2'  => 'Unit 3',
				'city'       => 'Portland',
				'state'      => 'OR',
				'postcode'   => '97201',
			]
		);
		$order->save();

		$this->log_in_another_customer();
		$this->setup_pay_for_order_request( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assertIsArray( $result );
		$this->assertSame( 'Mina Lee', $result['name'] );
		$this->assertSame( 'guest-778@example.com', $result['email'] );
		$this->assertSame( 'US', $result['billing_country'] );
		$address = $result['address'];
		ksort( $address );
		$this->assertSame(
			[
				'city'        => 'Portland',
				'country'     => 'US',
				'line1'       => '25 Market Street',
				'line2'       => 'Unit 3',
				'postal_code' => '97201',
				'state'       => 'OR',
			],
			$address
		);
	}

	/**
	 * Everyone holds pay_for_order on a guest order, so the key is the only thing standing
	 * between an enumerated order ID and its billing details.
	 *
	 * @dataProvider provider_unauthorized_pay_for_order_requests
	 *
	 * @param callable $arrange Receives the order and sets up the unauthorized request.
	 */
	public function test_get_prepared_customer_data_withholds_guest_order_data_for_unauthorized_request( callable $arrange ) {
		$order = WC_Helper_Order::create_order();
		$order->set_customer_id( 0 );
		$order->save();

		wp_set_current_user( 0 );
		$this->setup_pay_for_order_request( $order );
		$arrange( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	/**
	 * @return array<string, array{callable}>
	 */
	public function provider_unauthorized_pay_for_order_requests(): array {
		return [
			'no key'    => [
				function () {
					unset( $_GET['key'] );
				},
			],
			'wrong key' => [
				function () {
					$_GET['key'] = 'wc_order_wrongkey';
				},
			],
			'array key' => [
				function () {
					$_GET['key'] = [ 'x' ];
				},
			],
		];
	}

	/**
	 * The ID comes from the URL, so it can resolve to a refund, which has no order key.
	 */
	public function test_get_prepared_customer_data_withholds_order_data_for_refund_id() {
		$order = WC_Helper_Order::create_order();
		$order->set_customer_id( 0 );
		$order->save();

		$refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 1,
			]
		);

		wp_set_current_user( 0 );
		$this->setup_pay_for_order_request( $order );

		global $wp, $wp_query;
		$wp->query_vars['order-pay']       = strval( $refund->get_id() );
		$wp_query->query_vars['order-pay'] = strval( $refund->get_id() );
		set_query_var( 'order-pay', $refund->get_id() );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	public function test_get_prepared_customer_data_withholds_the_order_address_on_the_add_payment_method_page() {
		// Inside the grace period, so the pay page itself would show the address.
		$order = $this->create_guest_order( self::INSIDE_GRACE_PERIOD );
		$this->log_in_another_customer();
		$this->open_payment_link_on_add_payment_method_page( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assertSame( 'customer-778@example.com', $result['email'] );
		$this->assertNull( $result['address'] );
	}

	public function test_get_prepared_customer_data_withholds_order_data_on_another_page_with_the_my_account_shortcode() {
		$order = $this->create_guest_order( self::INSIDE_GRACE_PERIOD );
		$this->log_in_another_customer();
		$this->open_payment_link_on_add_payment_method_page( $order, false );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	/**
	 * A checkout submission can give the add-payment-method page checkout context.
	 */
	public function test_get_prepared_customer_data_withholds_the_order_address_on_the_add_payment_method_page_posted_as_a_checkout() {
		$result = $this->with_checkout_request_context(
			function () {
				$order = $this->create_guest_order( self::INSIDE_GRACE_PERIOD );
				$this->log_in_another_customer();
				$this->open_payment_link_on_add_payment_method_page( $order );

				$this->assertTrue( is_checkout() );
				$this->assertTrue( is_add_payment_method_page() );
				return $this->customer_service->get_prepared_customer_data();
			}
		);

		$this->assertSame( 'customer-778@example.com', $result['email'] );
		$this->assertNull( $result['address'] );
	}

	public function test_get_prepared_customer_data_withholds_guest_order_data_while_woocommerce_asks_for_the_email() {
		$this->skip_without_woocommerce_email_verification();

		$order = $this->create_guest_order( self::OUTSIDE_GRACE_PERIOD );
		wp_set_current_user( 0 );
		$this->setup_pay_for_order_request( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	public function test_get_prepared_customer_data_returns_guest_order_data_once_the_visitor_verifies_the_email() {
		$this->skip_without_woocommerce_email_verification();

		$order = $this->create_guest_order( self::OUTSIDE_GRACE_PERIOD );
		wp_set_current_user( 0 );
		$this->setup_pay_for_order_request( $order );
		$_POST['check_submission'] = wp_create_nonce( 'wc_verify_email' );
		$_POST['email']            = self::ORDER_BILLING_EMAIL;

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assertSame( 'guest-778@example.com', $result['email'] );
		$this->assertSame( 'US', $result['address']['country'] );
	}

	/**
	 * Before WooCommerce 8.6 there is no check to call, so the filter never runs and this covers that fallback too.
	 */
	public function test_get_prepared_customer_data_returns_guest_order_data_when_the_woocommerce_check_fails() {
		$order = $this->create_guest_order( self::OUTSIDE_GRACE_PERIOD );
		wp_set_current_user( 0 );
		$this->setup_pay_for_order_request( $order );
		$throw = function () {
			throw new Exception( 'A third-party callback failed.' );
		};
		add_filter( 'woocommerce_order_email_verification_required', $throw );

		try {
			$result = $this->customer_service->get_prepared_customer_data();
		} finally {
			remove_filter( 'woocommerce_order_email_verification_required', $throw );
		}

		$this->assertSame( 'guest-778@example.com', $result['email'] );
		$this->assertSame( 'US', $result['address']['country'] );
	}

	/**
	 * @dataProvider provider_failed_email_verifications
	 *
	 * @param callable $post_verification Fills $_POST as the verify form would.
	 */
	public function test_get_prepared_customer_data_withholds_guest_order_data_when_the_email_verification_fails( callable $post_verification ) {
		$this->skip_without_woocommerce_email_verification();

		$order = $this->create_guest_order( self::OUTSIDE_GRACE_PERIOD );
		wp_set_current_user( 0 );
		$this->setup_pay_for_order_request( $order );
		$post_verification();

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	/**
	 * @return array<string, array{callable}>
	 */
	public function provider_failed_email_verifications(): array {
		return [
			'wrong email'   => [
				function () {
					$_POST['check_submission'] = wp_create_nonce( 'wc_verify_email' );
					$_POST['email']            = self::CUSTOMER_EMAIL;
				},
			],
			'no nonce'      => [
				function () {
					$_POST['email'] = self::ORDER_BILLING_EMAIL;
				},
			],
			'invalid nonce' => [
				function () {
					$_POST['check_submission'] = 'not-a-nonce';
					$_POST['email']            = self::ORDER_BILLING_EMAIL;
				},
			],
			'array email'   => [
				function () {
					$_POST['check_submission'] = wp_create_nonce( 'wc_verify_email' );
					$_POST['email']            = [ self::ORDER_BILLING_EMAIL ];
				},
			],
		];
	}

	/**
	 * @dataProvider provider_visitors_who_may_see_the_order
	 *
	 * @param callable $log_in Receives the order and logs the visitor in.
	 */
	public function test_get_prepared_customer_data_returns_order_data_to_its_owner_and_store_managers( callable $log_in ) {
		$order = $this->create_guest_order( self::OUTSIDE_GRACE_PERIOD );
		$log_in( $order );
		$this->setup_pay_for_order_request( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assertSame( 'guest-778@example.com', $result['email'] );
		$this->assertSame( 'US', $result['address']['country'] );
	}

	/**
	 * @return array<string, array{callable}>
	 */
	public function provider_visitors_who_may_see_the_order(): array {
		return [
			'owner'         => [
				function ( WC_Order $order ) {
					$owner_id = self::factory()->user->create( [ 'role' => 'customer' ] );
					$order->set_customer_id( $owner_id );
					$order->save();
					wp_set_current_user( $owner_id );
				},
			],
			'store manager' => [
				function () {
					wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
				},
			],
			'administrator' => [
				function () {
					wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
				},
			],
		];
	}

	public function test_get_prepared_customer_data_withholds_order_data_for_an_order_that_needs_no_payment() {
		$order = $this->create_guest_order( self::INSIDE_GRACE_PERIOD );
		$order->set_status( 'completed' );
		$order->save();
		$this->log_in_another_customer();
		$this->setup_pay_for_order_request( $order );

		$result = $this->customer_service->get_prepared_customer_data();

		$this->assert_order_data_withheld( $result );
	}

	/**
	 * Creates a pending guest order with a billing email.
	 *
	 * @param int $age_in_seconds How long ago the order was created.
	 *
	 * @return WC_Order
	 */
	private function create_guest_order( int $age_in_seconds ): WC_Order {
		$order = wc_create_order();
		$order->set_total( '50.00' );
		$order->set_billing_email( self::ORDER_BILLING_EMAIL );
		$order->set_billing_country( Country_Code::UNITED_STATES );
		$order->set_status( 'pending' );
		$order->set_date_created( time() - $age_in_seconds );
		$order->save();

		return $order;
	}

	/**
	 * Logs in a customer who does not own the orders under test.
	 */
	private function log_in_another_customer(): void {
		wp_set_current_user(
			self::factory()->user->create(
				[
					'role'       => 'customer',
					'user_email' => self::CUSTOMER_EMAIL,
				]
			)
		);
	}

	/**
	 * Test $customer_service->get_customer_id_for_order( $order ).
	 */
	public function test_get_customer_id_for_order() {
		// order with no customer.
		$order = WC_Helper_Order::create_order();
		$order->set_customer_id( 0 );

		$this->assertEquals( $this->customer_service->get_customer_id_for_order( $order ), null );

		// reset order to belong to customer 1.
		$order->set_customer_id( 1 );

		// test fetching and existing WCPay customer ID from and order.
		update_user_option( 1, self::CUSTOMER_LIVE_META_KEY, 'wcpay_cus_12345' ); // gitleaks:allow.
		$this->assertEquals( $this->customer_service->get_customer_id_for_order( $order ), 'wcpay_cus_12345' );

		// test creating a new WCPay customer ID if the order customer doesn't have one.
		delete_user_option( 1, self::CUSTOMER_LIVE_META_KEY );
		$mock_customer_data = [
			'name'        => 'Jeroen Sormani',
			'description' => 'Name: Jeroen Sormani, Username: admin',
			'email'       => 'admin@example.org',
			'phone'       => '555-32123',
			'address'     => [
				'line1'       => 'WooAddress',
				'line2'       => '',
				'postal_code' => '12345',
				'city'        => 'WooCity',
				'state'       => 'NY',
				'country'     => Country_Code::UNITED_STATES,
			],
		];

		$this->mock_session_service
			->method( 'get_sift_session_id' )
			->willReturn( 'sift_session_id' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'create_customer' )
			->with(
				array_merge(
					$mock_customer_data,
					[ 'session_id' => 'sift_session_id' ]
				)
			)
			->willReturn( 'wcpay_cus_test12345' );

		$this->assertEquals( $this->customer_service->get_customer_id_for_order( $order ), 'wcpay_cus_test12345' );
	}

	/**
	 * Test that recreate_customer_for_user deletes the old ID and creates a new customer.
	 */
	public function test_recreate_customer_for_user_creates_new_customer() {
		$user = wp_get_current_user();

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'create_customer' )
			->willReturn( 'cus_new' );

		$result = $this->customer_service->recreate_customer_for_user( $user, [ 'name' => 'Test User' ] );

		$this->assertEquals( 'cus_new', $result );
		$this->assertEquals( 'cus_new', $this->customer_service->get_customer_id_by_user_id( $user->ID ) );
	}
}
