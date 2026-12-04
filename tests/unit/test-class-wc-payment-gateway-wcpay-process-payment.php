<?php
/**
 * Class WC_Payment_Gateway_WCPay_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Exceptions\API_Exception;
use WCPay\Exceptions\Connection_Exception;
use WCPay\Internal\Logger as InternalLogger;
use WCPay\Session_Rate_Limiter;
use WCPay\Constants\Payment_Method;
use WCPay\Duplicates_Detection_Service;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;

// Need to use WC_Mock_Data_Store.
require_once __DIR__ . '/helpers/class-wc-mock-wc-data-store.php';

/**
 * WC_Payment_Gateway_WCPay unit tests.
 */
class WC_Payment_Gateway_WCPay_Process_Payment_Test extends WCPAY_UnitTestCase {
	const CUSTOMER_ID = 'cus_mock';

	const RETURN_URL = 'https://example.com/order-received';

	const CHANGED_TOTAL = '1001.00';

	/**
	 * Original WCPay gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $wcpay_gateway;

	/**
	 * Original database cache.
	 *
	 * @var WCPay\Database_Cache
	 */
	private $database_cache;

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_wcpay_gateway;

	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock WC_Payments_Token_Service.
	 *
	 * @var WC_Payments_Token_Service|MockObject
	 */
	private $mock_token_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Action_Scheduler_Service.
	 *
	 * @var WC_Payments_Action_Scheduler_Service|MockObject
	 */
	private $mock_action_scheduler_service;

	/**
	 * Mock Session_Rate_Limiter.
	 *
	 * @var Session_Rate_Limiter|MockObject
	 */
	private $mock_rate_limiter;

	/**
	 * Mock WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service|MockObject
	 */
	private $mock_order_service;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * Mock Duplicate_Payment_Prevention_Service
	 *
	 * @var Duplicate_Payment_Prevention_Service|MockObject
	 */
	private $mock_dpps;

	/**
	 * Mocked value of return_url.
	 * The value is used in the set up and tests, so it's set as a private
	 * variable for easy reference.
	 *
	 * @var string
	 */
	private $return_url = 'test_url';

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();
		$this->database_cache = WC_Payments::get_database_cache();

		// Arrange: Mock WC_Payments_API_Client so we can configure the
		// return value of create_and_confirm_intention().
		// Note that we cannot use createStub here since it's not defined in PHPUnit 6.5.
		$this->mock_api_client = $this->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->setMethods( [ 'create_and_confirm_setup_intent', 'get_payment_method', 'is_server_connected', 'get_charge' ] )
			->getMock();

		// Arrange: Mock WC_Payments_Account instance to use later.
		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_account
			->method( 'get_account_default_currency' )
			->willReturn( Currency_Code::UNITED_STATES_DOLLAR );

		// Arrange: Mock WC_Payments_Customer_Service so its methods aren't called directly.
		$this->mock_customer_service = $this->getMockBuilder( 'WC_Payments_Customer_Service' )
			->disableOriginalConstructor()
			->getMock();

		// Arrange: Mock WC_Payments_Customer_Service so its methods aren't called directly.
		$this->mock_token_service = $this->getMockBuilder( 'WC_Payments_Token_Service' )
			->disableOriginalConstructor()
			->getMock();

		// Arrange: Mock WC_Payments_Action_Scheduler_Service so its methods aren't called directly.
		$this->mock_action_scheduler_service = $this->getMockBuilder( 'WC_Payments_Action_Scheduler_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_rate_limiter = $this->createMock( Session_Rate_Limiter::class );

		$this->mock_order_service = $this->createMock( WC_Payments_Order_Service::class );

		$this->mock_dpps          = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$this->mock_wcpay_gateway = $this->create_gateway( $this->mock_dpps );

		// Arrange: Set the return value of get_return_url() so it can be used in a test later.
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_return_url' )
			->will(
				$this->returnValue( $this->return_url )
			);

			$this->mock_wcpay_gateway
				->expects( $this->any() )
				->method( 'get_payment_method_ids_enabled_at_checkout' )
				->willReturn( [ Payment_Method::CARD ] );

		// Plenty of methods require metadata, but it will be tested elsewhere.
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_metadata_from_order' )
			->willReturn( [] );

		$this->wcpay_gateway = WC_Payments::get_gateway();
		WC_Payments::set_gateway( $this->mock_wcpay_gateway );

		// Arrange: Define a $_POST array which includes the payment method,
		// so that get_payment_method_from_request() does not throw error.
		$_POST = [
			'wcpay-payment-method' => 'pm_mock',
			'payment_method'       => WC_Payment_Gateway_WCPay::GATEWAY_ID,
		];
	}

	/**
	 * Cleanup after each test.
	 *
	 * @return void
	 */
	public function tear_down() {
		WC_Payments::set_gateway( $this->wcpay_gateway );
		WC()->session->set( 'wc_notices', [] );
		WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_KEY, null );
		WC()->session->set( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY, null );
		wcpay_get_test_container()->reset_all_replacements();
		WC_Payments::mode()->live();

		// Some tests stand in for a request WooPay signed.
		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
		WC_Payments::set_database_cache( $this->database_cache );

		parent::tear_down();
	}

	/**
	 * Mocks WC_Payment_Gateway_WCPay so that some of its methods can be mocked, and their return values can be
	 * used for testing.
	 *
	 * @param Duplicate_Payment_Prevention_Service $dpps The duplicate payment prevention service to use.
	 *
	 * @return WC_Payment_Gateway_WCPay|MockObject
	 */
	private function create_gateway( Duplicate_Payment_Prevention_Service $dpps ) {
		$mock_payment_method = $this->createMock( UPE_Payment_Method::class );

		return $this->getMockBuilder( 'WC_Payment_Gateway_WCPay' )
			->setConstructorArgs(
				[
					$this->mock_api_client,
					$this->mock_wcpay_account,
					$this->mock_customer_service,
					$this->mock_token_service,
					$this->mock_action_scheduler_service,
					$mock_payment_method,
					[ 'card' => $mock_payment_method ],
					$this->mock_order_service,
					$dpps,
					$this->createMock( WC_Payments_Localization_Service::class ),
					$this->createMock( WC_Payments_Fraud_Service::class ),
					$this->createMock( Duplicates_Detection_Service::class ),
					$this->mock_rate_limiter,
				]
			)
			->setMethods(
				[
					'get_return_url',
					'mark_payment_complete_for_order',
					'get_level3_data_from_order', // To avoid needing to mock the order items.
					'should_use_stripe_platform_on_checkout_page',
					'get_payment_method_ids_enabled_at_checkout',
					'get_metadata_from_order',
				]
			)
			->getMock();
	}

	/**
	 * A gateway whose duplicate payment prevention service finds the order claimed by another request, which
	 * runs `$other_request` and releases the order while this one waits.
	 *
	 * @param int      $order_id      The order.
	 * @param callable $other_request Stands in for what the other request saves on the order.
	 *
	 * @return WC_Payment_Gateway_WCPay|MockObject
	 */
	private function create_gateway_waiting_for( int $order_id, callable $other_request ) {
		global $wpdb;

		$wpdb->insert(
			"{$wpdb->prefix}wc_rate_limits",
			[
				'rate_limit_key'       => 'wcpay_payment_claim_' . $order_id,
				'rate_limit_expiry'    => time() + 300,
				'rate_limit_remaining' => 0,
			]
		);
		$dpps    = new class( $order_id, $other_request ) extends Duplicate_Payment_Prevention_Service {
			/**
			 * @var int
			 */
			private $order_id;

			/**
			 * @var callable
			 */
			private $other_request;

			/**
			 * @param int      $order_id      The order the other request holds.
			 * @param callable $other_request What the other request saves.
			 */
			public function __construct( int $order_id, callable $other_request ) {
				$this->order_id      = $order_id;
				$this->other_request = $other_request;
			}

			/**
			 * Stands in for the other request: it saves the order and releases it.
			 */
			protected function wait_before_claiming_again(): void {
				global $wpdb;

				( $this->other_request )();
				$wpdb->delete( "{$wpdb->prefix}wc_rate_limits", [ 'rate_limit_key' => 'wcpay_payment_claim_' . $this->order_id ] );
			}
		};
		$gateway = $this->create_gateway( $dpps );
		$gateway->method( 'get_return_url' )->willReturn( self::RETURN_URL );
		$gateway->method( 'get_metadata_from_order' )->willReturn( [] );
		$gateway->method( 'get_payment_method_ids_enabled_at_checkout' )->willReturn( [ Payment_Method::CARD ] );
		$dpps->init( $gateway, $this->mock_order_service );

		return $gateway;
	}

	/**
	 * Expects the gateway to release its claim on the order once.
	 *
	 * @param int $order_id The order.
	 */
	private function expect_claim_released( int $order_id ): void {
		$this->mock_dpps->expects( $this->once() )
			->method( 'release_order_payment_claim' )
			->with(
				$this->callback(
					function ( $order ) use ( $order_id ) {
						return $order->get_id() === $order_id;
					}
				)
			);
	}

	/**
	 * Stands in for a request WooPay signed, on a store the platform keeps on the signed path.
	 */
	private function simulate_request_signed_by_woopay(): void {
		$cache = $this->createMock( WCPay\Database_Cache::class );
		$cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => true ] );

		WC_Payments::set_database_cache( $cache );
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
	}

	/**
	 * Test processing payment with the status 'succeeded'.
	 */
	public function test_intent_status_success() {
		// Arrange: Reusable data.
		$customer_id = 'cus_mock';
		$order_id    = 123;
		$total       = 12.23;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for the order's data store.
		$mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for customer ID.
		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( $customer_id );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a successful response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Assert: Order has correct charge id meta data.
		// Assert: Order has correct intention status meta data.
		// Assert: Order has correct intent ID.
		// This test is a little brittle because we don't really care about the order
		// in which the different calls are made, but it's not possible to write it
		// otherwise for now.
		// There's an issue open for that here:
		// https://github.com/sebastianbergmann/phpunit/issues/4026.
		$mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_wcpay_mode', WC_Payments::mode()->is_test() ? 'test' : 'prod' ],
				[ '_wcpay_multi_currency_stripe_exchange_rate', 0.86 ]
			);

		// Assert: The Order_Service is called correctly.

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_customer_id_for_order' )
			->with( $mock_order, $customer_id );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_payment_method_id_for_order' )
			->with( $mock_order, 'pm_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'attach_intent_info_to_order' )
			->with( $mock_order, $intent );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'update_order_status_from_intent' )
			->with( $mock_order, $intent );

		// Assert: empty_cart() was called.
		$mock_cart
			->expects( $this->once() )
			->method( 'empty_cart' );
		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Act: process a successful payment.
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result              = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( $this->return_url, $result['redirect'] );

		// Assert: The paid intent id is remembered in the session for the order confirmation page.
		$this->assertSame( 'pi_mock', WC()->session->get( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_KEY ) );
		$this->assertSame( WC()->session->get_customer_id(), WC()->session->get( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY ) );
	}

	/**
	 * The branded payment method title must be set BEFORE update_order_status_from_intent(), because that
	 * call transitions the order status, which synchronously fires the customer/renewal email. The email
	 * renders get_payment_method_title(), so if the title is set afterwards the email shows a generic "Card".
	 * Regression guard for WOOPMNT-2882 (card brand missing from order/renewal emails on the sync path).
	 */
	public function test_process_payment_for_order_sets_title_before_status_transition() {
		$order_id = 124;

		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order->method( 'get_data_store' )->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order->method( 'get_id' )->willReturn( $order_id );
		$mock_order->method( 'get_total' )->willReturn( 12.23 );
		$mock_order->method( 'get_user' )->willReturn( wp_get_current_user() );

		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( 'cus_mock' );

		$mock_cart = $this->createMock( 'WC_Cart' );

		$intent  = WC_Helper_Intention::create_intention();
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )->method( 'format_response' )->willReturn( $intent );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->method( 'format_response' )->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Record the relative order of the title write (on the order) vs the status transition.
		$calls = [];
		$mock_order->method( 'set_payment_method_title' )->willReturnCallback(
			function () use ( &$calls ) {
				$calls[] = 'title';
			}
		);
		$this->mock_order_service->method( 'update_order_status_from_intent' )->willReturnCallback(
			function () use ( &$calls ) {
				$calls[] = 'status';
			}
		);

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		$title_pos  = array_search( 'title', $calls, true );
		$status_pos = array_search( 'status', $calls, true );
		$this->assertNotFalse( $title_pos, 'set_payment_method_title should be called' );
		$this->assertNotFalse( $status_pos, 'update_order_status_from_intent should be called' );
		$this->assertLessThan( $status_pos, $title_pos, 'Payment method title must be set before the status transition that fires the email.' );
	}

	/**
	 * Test processing payment with the status 'succeeded'.
	 */
	public function test_intent_status_success_logged_out_user() {
		// Arrange: Reusable data.
		$order_id = 123;
		$total    = 12.23;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for the order's data store.
		$mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );

		// Arrange: Set false as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( false );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a successful response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Assert: customer_service should still be called with a WP_User object (representing a logged-out user).
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'create_customer_for_user' )
			->with( $this->isInstanceOf( WP_User::class ) );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Act: process a successful payment.
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result              = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( $this->return_url, $result['redirect'] );
	}

	/**
	 * Test processing payment with the status "requires_capture".
	 */
	public function test_intent_status_requires_capture() {
		// Arrange: Reusable data.
		$customer_id = 'cus_mock';
		$status      = Intent_Status::REQUIRES_CAPTURE;
		$order_id    = 123;
		$total       = 12.23;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for customer ID.
		$this->mock_customer_service->expects( $this->once() )
			->method( 'create_customer_for_user' )
			->willReturn( $customer_id );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a 'requires_capture' response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention( [ 'status' => $status ] );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Assert: Order has correct charge id meta data.
		// Assert: Order has correct intention status meta data.
		// Assert: Order has correct intent ID.
		// This test is a little brittle because we don't really care about the order
		// in which the different calls are made, but it's not possible to write it
		// otherwise for now.
		// There's an issue open for that here:
		// https://github.com/sebastianbergmann/phpunit/issues/4026.
		$mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_wcpay_mode', WC_Payments::mode()->is_test() ? 'test' : 'prod' ],
				[ '_wcpay_multi_currency_stripe_exchange_rate', 0.86 ]
			);

		// Assert: The Order_Service is called correctly.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_customer_id_for_order' )
			->with( $mock_order, $customer_id );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_payment_method_id_for_order' )
			->with( $mock_order, 'pm_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'attach_intent_info_to_order' )
			->with( $mock_order, $intent );

		// Assert: The Order_Service is called correctly.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'update_order_status_from_intent' )
			->with( $mock_order, $intent );

		// Assert: empty_cart() was called.
		$mock_cart
			->expects( $this->once() )
			->method( 'empty_cart' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Act: process payment.
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, WCPay\Constants\Payment_Type::SINGLE(), WCPay\Constants\Payment_Initiated_By::CUSTOMER(), WCPay\Constants\Payment_Capture_Type::MANUAL(), 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result              = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( $this->return_url, $result['redirect'] );
	}

	public function test_error_notice_added_on_failure() {
		// Arrange: Reusable data.
		$error_message = 'Error: No such payment_method: pm_123.';

		// Arrange: Create an order to test with.
		$order = WC_Helper_Order::create_order();
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );
		WCPay\Payment_Information::from_payment_request( $_POST, $order, WCPay\Constants\Payment_Type::SINGLE(), WCPay\Constants\Payment_Initiated_By::CUSTOMER(), WCPay\Constants\Payment_Capture_Type::AUTOMATIC(), 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Arrange: Throw an exception in create_and_confirm_intention.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->will(
				$this->throwException(
					new API_Exception(
						$error_message,
						'resource_missing',
						400
					)
				)
			);

		// Act: process payment.
		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id(), false );

		$this->assertEquals( 'fail', $result['result'] );
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $error_message, $error_notices['error'][0]['notice'] );

		$result_order = wc_get_order( $order->get_id() );

		// Assert: Order status was updated.
		$this->assertEquals( Order_Status::FAILED, $result_order->get_status() );

		// Assert: Order transaction ID was not set.
		$this->assertEquals( '', $result_order->get_transaction_id() );

		// Assert: Order meta was not updated with charge ID, intention status, or intent ID.
		$this->assertEquals( '', $result_order->get_meta( '_intent_id' ) );
		$this->assertEquals( '', $result_order->get_meta( '_charge_id' ) );
		$this->assertEquals( '', $result_order->get_meta( '_intention_status' ) );

		// Assert: No order note was added, besides the status change and failed transaction details.
		$notes = wc_get_order_notes( [ 'order_id' => $result_order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertEquals( 'Order status changed from Pending payment to Failed.', $notes[1]->content );
		$this->assertStringContainsString( 'A payment of &#36;50.00 failed to complete with the following message: Error: No such payment_method: pm_123.', strip_tags( $notes[0]->content, '' ) );
	}

	public function test_intent_id_saved_on_failed_payment() {
		// Arrange: Create an order to test with.
		$order = WC_Helper_Order::create_order();
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		// Arrange: Throw a card-decline exception that carries the failed intent ID,
		// mirroring how the API client surfaces the intent embedded in the error response.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->will(
				$this->throwException(
					new API_Exception(
						'Error: Your card was declined.',
						'card_declined',
						402,
						'card_error',
						'expired_card',
						0,
						null,
						null,
						'pi_mock_failed_123'
					)
				)
			);

		// Assert: The failed intent ID is persisted on the order.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_intent_id_for_order' )
			->with( $this->anything(), 'pi_mock_failed_123' );

		// Act: process payment.
		$result       = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$result_order = wc_get_order( $order->get_id() );

		// Assert: Order failed.
		$this->assertEquals( 'fail', $result['result'] );
		$this->assertEquals( 'failed', $result_order->get_status() );
	}

	public function test_failure_result_returned_if_phone_number_is_invalid() {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_phone( '+1123456789123456789123' );
		$order->save();
		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$this->assertEquals( 'fail', $result['result'] );
	}

	public function test_connection_exception_thrown() {
		// Arrange: Reusable data.
		$error_message = 'Test error.';
		$error_notice  = 'There was an error while processing this request. If you continue to see this notice, please contact the admin.';

		// Arrange: Create an order to test with.
		$order = WC_Helper_Order::create_order();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		// Arrange: Throw an exception in create_and_confirm_intention.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will(
				$this->throwException(
					new Connection_Exception(
						$error_message,
						'wcpay_http_request_failed',
						400
					)
				)
			);

		// Act: process payment.
		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id(), false );

		$this->assertEquals( 'fail', $result['result'] );
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $error_notice, $error_notices['error'][0]['notice'] );

		$result_order = wc_get_order( $order->get_id() );

		// Assert: Order status was updated.
		$this->assertEquals( Order_Status::FAILED, $result_order->get_status() );

		// Assert: No order note was added, besides the status change and failed transaction details.
		$notes = wc_get_order_notes( [ 'order_id' => $result_order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertEquals( 'Order status changed from Pending payment to Failed.', $notes[1]->content );
		$this->assertStringContainsString( 'A payment of &#36;50.00 failed to complete with the following message: Test error.', strip_tags( $notes[0]->content, '' ) );
	}

	/**
	 * Tests that the rawte limiter is bumped for certain error codes
	 *
	 * @dataProvider rate_limiter_error_code_provider
	 */
	public function test_failed_transaction_rate_limiter_bumped( $expected_notice, $error_code, $raw_message ) {
		$order = WC_Helper_Order::create_order();

		// The decline keeps the reserved attempt, so bump() must run before the attempt is released.
		$calls = [];
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'bump' )
			->with( $this->callback( $this->is_order( $order->get_id() ) ) )
			->willReturnCallback(
				function () use ( &$calls ) {
					$calls[] = 'bump';
				}
			);
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'release' )
			->willReturnCallback(
				function () use ( &$calls ) {
					$calls[] = 'release';
				}
			);

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		// Arrange: Throw an exception in create_and_confirm_intention.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will(
				$this->throwException(
					new API_Exception(
						$raw_message,
						$error_code,
						400,
						'card_error'
					)
				)
			);

		// Act: process payment.
		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $expected_notice, $error_notices['error'][0]['notice'] );
		$this->assertSame( [ 'bump', 'release' ], $calls );
	}

	public function rate_limiter_error_code_provider() {
		return [
			'Card declined'    => [ 'Error: Your card was declined.', 'card_declined', 'Your card was declined.' ],
			'Incorrect number' => [ 'Error: Your card number is incorrect.', 'incorrect_number', 'Your card number is incorrect.' ],
			'Incorrect CVC'    => [ "Error: Your card's security code is incorrect.", 'incorrect_cvc', 'Your card security code is incorrect.' ],
		];
	}

	/**
	 * @dataProvider setup_future_usage_mismatch_error_code_provider
	 */
	public function test_logs_the_express_checkout_filter_hint_only_for_a_setup_future_usage_mismatch( $error_code, $expect_hint ) {
		$order  = WC_Helper_Order::create_order();
		$logged = $this->capture_wcpay_logs();

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'Error: payment rejected.', $error_code, 400 ) ) );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$hints = array_values(
			array_filter(
				$logged->getArrayCopy(),
				function ( $entry ) {
					return false !== strpos( $entry['message'], 'wcpay_express_checkout_setup_future_usage' );
				}
			)
		);

		if ( ! $expect_hint ) {
			$this->assertSame( [], $hints );
			return;
		}

		$this->assertCount( 1, $hints );
		$this->assertSame( 'error', $hints[0]['level'] );
		$this->assertStringContainsString(
			'Order ' . $order->get_id() . ': the express checkout token and the payment disagree about saving the card.',
			$hints[0]['message']
		);
	}

	public function setup_future_usage_mismatch_error_code_provider() {
		return [
			'Mismatch code'  => [ 'confirmation_token_setup_future_usage_mismatch', true ],
			'Unrelated code' => [ 'card_declined', false ],
		];
	}

	public function test_failed_transaction_rate_limiter_is_limited() {
		// Arrange: Create an order to test with.
		$order = WC_Helper_Order::create_order();

		// Arrange: Rate limiter is limited.
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->with( $this->callback( $this->is_order( $order->get_id() ) ) )
			->willReturn( true );

		// Act: process payment.
		$this->mock_wcpay_gateway->process_payment( $order->get_id(), false );
		$result_order = wc_get_order( $order->get_id() );

		// Assert: Order status was updated.
		$this->assertEquals( Order_Status::FAILED, $result_order->get_status() );

		// Assert: No order note was added, besides the status change and failed transaction details.
		$notes = wc_get_order_notes( [ 'order_id' => $result_order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertEquals( 'Order status changed from Pending payment to Failed.', $notes[1]->content );
		$this->assertStringContainsString( 'A payment of &#36;50.00 failed to complete because of too many failed transactions. A rate limiter was enabled for the user to prevent more attempts temporarily.', strip_tags( $notes[0]->content, '' ) );
	}

	/**
	 * Tests that a draft order is updated to "pending" when the $_POST 'is-woopay-preflight-check' is present.
	 */
	public function test_draft_order_is_set_to_pending_for_woopay_preflight_check_request() {
		$this->simulate_request_signed_by_woopay();
		$_POST['is-woopay-preflight-check'] = true;

		// Arrange: Create an order to test with.
		$order_data = [
			'status' => 'draft',
			'total'  => '100',
		];

		$order = wc_create_order( $order_data );

		// Act: process payment.
		$this->mock_wcpay_gateway->process_payment( $order->get_id(), false );

		// Assert: Order status was updated.
		$this->assertEquals( 'pending', $order->get_status() );
	}

	/**
	 * Tests that woocommerce_order_status_pending action is not called when the $_POST 'is-woopay-preflight-check' is present.
	 */
	public function test_woopay_preflight_request_does_not_call_woocommerce_order_status_pending() {
		// Arrange: Add woocommerce_order_status_pending action to check if it's called.
		$results = [
			'has_called_woocommerce_order_status_pending' => false,
		];
		add_action(
			'woocommerce_order_status_pending',
			function () use ( &$results ) {
				$results['has_called_woocommerce_order_status_pending'] = true;
			}
		);

		// Arrange: Add filter to change default order status to 'wc-checkout-draft'.
		// Needed to avoid a default order status of 'pending'.
		add_filter(
			'woocommerce_default_order_status',
			function () {
				return 'wc-checkout-draft';
			}
		);

		// Arrange: Create a request to simulate a woopay preflight request.
		$this->simulate_request_signed_by_woopay();
		$_POST['is-woopay-preflight-check'] = true;
		$request                            = new WP_REST_Request( 'POST', '' );
		$request->set_body_params(
			[
				'payment_data' => [
					[
						'key'   => 'is-woopay-preflight-check',
						'value' => true,
					],
				],
			]
		);
		apply_filters( 'rest_request_before_callbacks', [], [], $request ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		// Arrange: Create an order to test with.
		$order_data = [
			'status' => 'wc-checkout-draft',
			'total'  => '100',
		];
		$order      = wc_create_order( $order_data );

		// Act: process payment.
		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		// Assert: woocommerce_order_status_pending was not called.
		$this->assertFalse( $results['has_called_woocommerce_order_status_pending'] );

		remove_all_actions( 'woocommerce_order_status_pending' );
		remove_all_filters( 'woocommerce_default_order_status' );
		remove_filter( 'woocommerce_coupon_hold_minutes', '__return_zero', PHP_INT_MAX );
	}

	/**
	 * An unverified preflight must not remove checkout listeners or coupon holds.
	 */
	public function test_preflight_flag_is_rejected_when_the_request_is_not_proven_to_be_from_woopay() {
		// Arrange: Listeners the preflight check would remove.
		$hooks = [
			'woocommerce_store_api_checkout_update_order_meta',
			'woocommerce_store_api_checkout_order_processed',
			'woocommerce_order_status_pending',
			'woocommerce_checkout_registration_required',
		];
		foreach ( $hooks as $hook ) {
			add_filter( $hook, '__return_true' );
		}

		// Arrange: A request that looks like WooPay's but carries no vouch or signature.
		$_SERVER['HTTP_USER_AGENT'] = 'WooPay';
		$_SERVER['HTTP_CART_TOKEN'] = 'the.cart.token';
		$request                    = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_body_params(
			[
				'payment_data' => [
					[
						'key'   => 'is-woopay-preflight-check',
						'value' => true,
					],
				],
			]
		);

		try {
			$response = $this->mock_wcpay_gateway->remove_all_actions_on_preflight_check( null, [], $request );

			$this->assertWPError( $response );
			$this->assertSame( 'wcpay_invalid_woopay_preflight', $response->get_error_code() );
			$this->assertSame( 403, $response->get_error_data()['status'] );

			// Assert: The listeners and the coupon holds are left alone.
			foreach ( $hooks as $hook ) {
				$this->assertNotFalse( has_filter( $hook, '__return_true' ), $hook );
			}
			$this->assertFalse( has_filter( 'woocommerce_coupon_hold_minutes', '__return_zero' ) );
		} finally {
			unset( $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_CART_TOKEN'] );
			foreach ( $hooks as $hook ) {
				remove_filter( $hook, '__return_true' );
			}
		}
	}

	/**
	 * Tests that a success response and no redirect is returned when the $_POST 'is-woopay-preflight-check' is present.
	 */
	public function test_successful_result_no_redirect_for_woopay_preflight_check_request() {
		$this->simulate_request_signed_by_woopay();
		$_POST['is-woopay-preflight-check'] = true;

		// Arrange: Create an order to test with.
		$order_data = [
			'status' => 'draft',
			'total'  => '100',
		];

		$order = wc_create_order( $order_data );

		// Act: process payment.
		$response = $this->mock_wcpay_gateway->process_payment( $order->get_id(), false );

		// Assert: No payment was processed.
		$this->assertEquals( $response['result'], 'success' );
		$this->assertEmpty( $response['redirect'] );
	}

	public function test_checkout_draft_order_is_pending_before_its_intent_is_created() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'checkout-draft' );
		$order->save();
		$status_when_intent_created = null;
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturnCallback(
				function () use ( $order, &$status_when_intent_created ) {
					$status_when_intent_created = wc_get_order( $order->get_id() )->get_status();
					return WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_ACTION ] );
				}
			);

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'pending', $status_when_intent_created );
	}

	public function test_bad_request_exception_thrown() {
		$error_message = 'Test error.';
		$error_notice  = 'We\'re not able to process this request. Please refresh the page and try again.';

		$order = WC_Helper_Order::create_order();
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will(
				$this->throwException(
					new API_Exception(
						$error_message,
						'wcpay_bad_request',
						400
					)
				)
			);

		// Act: process payment.
		$this->mock_wcpay_gateway->process_payment( $order->get_id(), false );
		$result_order = wc_get_order( $order->get_id() );

		// Assert: Order status was updated.
		$this->assertEquals( Order_Status::FAILED, $result_order->get_status() );

		// Assert: No order note was added, besides the status change and failed transaction details.
		$notes = wc_get_order_notes( [ 'order_id' => $result_order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertEquals( 'Order status changed from Pending payment to Failed.', $notes[1]->content );
		$this->assertStringContainsString( "A payment of &#36;50.00 failed to complete with the following message: $error_message", strip_tags( $notes[0]->content, '' ) );

		// Assert: A WooCommerce notice was added.
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $error_notice, $error_notices['error'][0]['notice'] );
	}

	public function test_incorrect_zip_exception_thrown() {
		$error_message = 'Test error.';
		$error_note    = 'We couldn’t verify the postal code in the billing address. If the issue persists, suggest the customer to reach out to the card issuing bank.';

		$order = WC_Helper_Order::create_order();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will(
				$this->throwException(
					new API_Exception(
						$error_message,
						'incorrect_zip',
						400,
						'card_error'
					)
				)
			);

		// Act: process payment.
		$this->mock_wcpay_gateway->process_payment( $order->get_id(), false );
		$result_order = wc_get_order( $order->get_id() );

		// Assert: No order note was added, besides the status change and failed transaction details.
		$notes = wc_get_order_notes( [ 'order_id' => $result_order->get_id() ] );

		// Assert: Correct order notes are added.
		$this->assertCount( 2, $notes );
		$this->assertEquals( 'Order status changed from Pending payment to Failed.', $notes[1]->content );
		$this->assertStringContainsString( "A payment of &#36;50.00 failed. $error_note", strip_tags( $notes[0]->content, '' ) );
	}

	/**
	 * Test processing payment with the status "requires_action".
	 * This is the status returned when the payment requires
	 * further authentication with 3DS.
	 */
	public function test_intent_status_requires_action() {
		// Arrange: Reusable data.
		$customer_id = 'cus_mock';
		$status      = Intent_Status::REQUIRES_ACTION;
		$secret      = 'cs_mock';
		$order_id    = 123;
		$total       = 12.23;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for customer ID.
		$this->mock_customer_service->expects( $this->once() )
			->method( 'create_customer_for_user' )
			->willReturn( $customer_id );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a 'requires_action' response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention( [ 'status' => $status ] );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Assert: Order has correct charge id meta data.
		// Assert: Order has correct intention status meta data.
		// Assert: Order has correct intent ID.
		// This test is a little brittle because we don't really care about the order
		// in which the different calls are made, but it's not possible to write it
		// otherwise for now.
		// There's an issue open for that here:
		// https://github.com/sebastianbergmann/phpunit/issues/4026.
		$mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_wcpay_mode', WC_Payments::mode()->is_test() ? 'test' : 'prod' ],
				[ '_wcpay_multi_currency_stripe_exchange_rate', 0.86 ]
			);

		// Assert: The Order_Service is called correctly.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_customer_id_for_order' )
			->with( $mock_order, $customer_id );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_payment_method_id_for_order' )
			->with( $mock_order, 'pm_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'attach_intent_info_to_order' )
			->with( $mock_order, $intent );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'update_order_status_from_intent' )
			->with( $mock_order, $intent );

		// Assert: empty_cart() was not called.
		$mock_cart
			->expects( $this->never() )
			->method( 'empty_cart' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Act: process payment.
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result              = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals(
			'#wcpay-confirm-pi:' . $order_id . ':' . $secret . ':' . wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order_id ),
			$result['redirect']
		);
	}

	/**
	 * Test processing offline payment with the status "requires_action".
	 * This is the status returned when the shopper needs to complete
	 * the payment offsite.
	 */
	public function test_intent_status_requires_action_offine_payment() {
		// Arrange: Reusable data.
		$customer_id = 'cus_mock';
		$status      = Intent_Status::REQUIRES_ACTION;
		$order_id    = 123;
		$total       = 12.23;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for customer ID.
		$this->mock_customer_service->expects( $this->once() )
			->method( 'create_customer_for_user' )
			->willReturn( $customer_id );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a 'requires_action' response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention( [ 'status' => $status ] );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Assert: Order has correct charge id meta data.
		// Assert: Order has correct intention status meta data.
		// Assert: Order has correct intent ID.
		// This test is a little brittle because we don't really care about the order
		// in which the different calls are made, but it's not possible to write it
		// otherwise for now.
		// There's an issue open for that here:
		// https://github.com/sebastianbergmann/phpunit/issues/4026.
		$mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_wcpay_mode', WC_Payments::mode()->is_test() ? 'test' : 'prod' ],
				[ '_wcpay_multi_currency_stripe_exchange_rate', 0.86 ]
			);

		// Assert: The Order_Service is called correctly.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_customer_id_for_order' )
			->with( $mock_order, $customer_id );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_payment_method_id_for_order' )
			->with( $mock_order, 'pm_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'attach_intent_info_to_order' )
			->with( $mock_order, $intent );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'update_order_status_from_intent' )
			->with( $mock_order, $intent );

		// Assert: empty_cart() was called (just like status success).
		$mock_cart
			->expects( $this->once() )
			->method( 'empty_cart' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Act: process payment.
		$payment_information_mock = $this->getMockBuilder( 'WCPay\Payment_Information' )
			->setConstructorArgs( [ 'pm_mock', $mock_order, null, null, null, null, null, '', 'card' ] )
			->setMethods( [ 'is_offline_payment_method' ] )
			->getMock();
		$payment_information_mock->method( 'is_offline_payment_method' )
			->willReturn( true );

		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information_mock );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( $this->return_url, $result['redirect'] );
	}

	/**
	 * Test processing free order with the status "requires_action".
	 * This is the status returned when the saved card setup requires
	 * further authentication with 3DS.
	 */
	public function test_setup_intent_status_requires_action() {
		// Arrange: Reusable data.
		$intent_id   = 'pi_mock';
		$customer_id = 'cus_mock';
		$status      = Intent_Status::REQUIRES_ACTION;
		$secret      = 'cs_mock';
		$order_id    = 123;
		$total       = 0;
		$currency    = Currency_Code::UNITED_STATES_DOLLAR;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );

		// Arrange: Set currency for order total.
		$mock_order
			->method( 'get_currency' )
			->willReturn( $currency );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for customer ID.
		$this->mock_customer_service->expects( $this->once() )
			->method( 'create_customer_for_user' )
			->willReturn( $customer_id );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a 'requires_action' response from create_and_confirm_setup_intent().
		$intent  = WC_Helper_Intention::create_setup_intention(
			[
				'id'            => $intent_id,
				'status'        => $status,
				'client_secret' => $secret,
				'next_action'   => [],
			]
		);
		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$request->expects( $this->once() )
			->method( 'set_fingerprint' );

				// Assert: Order has correct charge id meta data.
		// Assert: Order has correct intention status meta data.
		// Assert: Order has correct intent ID.
		$mock_order
			->expects( $this->once() )
			->method( 'update_meta_data' )
			->with(
				'_wcpay_mode',
				WC_Payments::mode()->is_test() ? 'test' : 'prod'
			);

		// Assert: The Order_Service is called correctly.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_customer_id_for_order' )
			->with( $mock_order, $customer_id );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_payment_method_id_for_order' )
			->with( $mock_order, 'pm_mock' );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'attach_intent_info_to_order' )
			->with( $mock_order, $intent );

		// Assert: Order status was not updated.
		$mock_order
			->expects( $this->never() )
			->method( 'set_status' );

		// Assert: No order note added because payment not needed.
		$mock_order
			->expects( $this->never() )
			->method( 'add_order_note' );

		// Assert: empty_cart() was not called.
		$mock_cart
			->expects( $this->never() )
			->method( 'empty_cart' );

		// Act: prepare payment information.
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();

		// Act: process payment.
		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals(
			'#wcpay-confirm-si:' . $order_id . ':' . $secret . ':' . wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order_id ),
			$result['redirect']
		);
	}

	public function test_process_payment_for_order_brands_zero_amount_setup_intent_from_payment_method() {
		// $0 free-trial confirmation (new card): the SetupIntent has no charge, so the card brand/last4
		// must be sourced from the confirmed payment method and written to the order. WOOPMNT-2882.
		$order_id = 125;

		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order->method( 'get_data_store' )->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order->method( 'get_id' )->willReturn( $order_id );
		$mock_order->method( 'get_total' )->willReturn( 0 );
		$mock_order->method( 'get_currency' )->willReturn( 'USD' );
		$mock_order->method( 'get_user' )->willReturn( wp_get_current_user() );
		$mock_order->method( 'get_payment_tokens' )->willReturn( [] );
		$mock_order->method( 'get_meta' )->willReturn( '' );

		$this->mock_customer_service->method( 'create_customer_for_user' )->willReturn( 'cus_mock' );
		$this->mock_token_service->method( 'add_payment_method_to_user' )->willReturn( WC_Helper_Token::create_token( 'pm_mock' ) );

		$mock_cart = $this->createMock( 'WC_Cart' );

		$intent  = WC_Helper_Intention::create_setup_intention(
			[
				'id'             => 'seti_mock',
				'status'         => Intent_Status::SUCCEEDED,
				'client_secret'  => 'cs_mock',
				'payment_method' => 'pm_mock',
			]
		);
		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )->method( 'format_response' )->willReturn( $intent );

		// The payment-method lookup that supplies brand/last4 for the no-charge ($0) case.
		$this->mock_api_client->method( 'get_payment_method' )->with( 'pm_mock' )->willReturn(
			[
				'type' => 'card',
				'card' => [
					'network' => 'visa',
					'funding' => 'credit',
					'brand'   => 'visa',
					'last4'   => '4242',
				],
			]
		);

		// Capture the card meta written to the order.
		$meta = [];
		$mock_order->method( 'add_meta_data' )->willReturnCallback(
			function ( $key, $value ) use ( &$meta ) {
				$meta[ $key ] = $value;
			}
		);

		// Capture the title set on the order. Asserting it alongside the meta guards against a regression
		// that breaks title branding while leaving the card meta intact (the two are set independently).
		$title = null;
		$mock_order->method( 'set_payment_method_title' )->willReturnCallback(
			function ( $value ) use ( &$title ) {
				$title = $value;
			}
		);

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();

		$this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		$this->assertSame( 'Visa credit card', $title, 'The order title must be branded from the payment method for a $0 setup intent.' );
		$this->assertSame( '4242', $meta['last4'] ?? null, 'last4 must be sourced from the payment method for a $0 setup intent.' );
		$this->assertSame( 'visa', $meta['_card_brand'] ?? null );
	}

	public function test_process_payment_for_order_completes_zero_amount_setup_intent_when_payment_method_lookup_fails() {
		// Branding the $0 title is a display enhancement and runs BEFORE payment_complete(). A lookup failure
		// of any kind must degrade to the generic title rather than break the free-trial checkout. Regression
		// guard: get_payment_method() throwing must not bubble up; the order still completes with no card meta
		// and the generic (unbranded) title. WOOPMNT-2882.
		$order_id = 126;

		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order->method( 'get_data_store' )->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order->method( 'get_id' )->willReturn( $order_id );
		$mock_order->method( 'get_total' )->willReturn( 0 );
		$mock_order->method( 'get_currency' )->willReturn( 'USD' );
		$mock_order->method( 'get_user' )->willReturn( wp_get_current_user() );
		$mock_order->method( 'get_payment_tokens' )->willReturn( [] );
		$mock_order->method( 'get_meta' )->willReturn( '' );

		$this->mock_customer_service->method( 'create_customer_for_user' )->willReturn( 'cus_mock' );
		$this->mock_token_service->method( 'add_payment_method_to_user' )->willReturn( WC_Helper_Token::create_token( 'pm_mock' ) );

		$mock_cart = $this->createMock( 'WC_Cart' );

		$intent  = WC_Helper_Intention::create_setup_intention(
			[
				'id'             => 'seti_mock',
				'status'         => Intent_Status::SUCCEEDED,
				'client_secret'  => 'cs_mock',
				'payment_method' => 'pm_mock',
			]
		);
		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )->method( 'format_response' )->willReturn( $intent );

		// The branding lookup fails — a generic exception (not just API_Exception) must be swallowed.
		$this->mock_api_client->method( 'get_payment_method' )->with( 'pm_mock' )->willThrowException( new \Exception( 'lookup boom' ) );

		// Capture any card meta / title that would be written — neither should be on the failure path.
		$meta = [];
		$mock_order->method( 'add_meta_data' )->willReturnCallback(
			function ( $key, $value ) use ( &$meta ) {
				$meta[ $key ] = $value;
			}
		);
		$title = null;
		$mock_order->method( 'set_payment_method_title' )->willReturnCallback(
			function ( $value ) use ( &$title ) {
				$title = $value;
			}
		);

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();

		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		$this->assertSame( 'success', $result['result'], 'The $0 checkout must complete even when the branding lookup fails.' );
		$this->assertArrayNotHasKey( 'last4', $meta, 'No card meta must be stored when the branding lookup fails.' );
		$this->assertArrayNotHasKey( '_card_brand', $meta );
		$this->assertNotSame( 'Visa credit card', $title, 'The title must degrade to the generic title, not the branded card, when the lookup fails.' );
	}

	public function test_process_payment_for_order_brands_zero_amount_saved_card_on_no_intent_path() {
		// $0 free-trial paid with an already-saved card: no charge and no SetupIntent are created (the
		// wcpay_confirm_without_payment_intent branch), so the card brand/last4 and the title must be sourced
		// from the saved payment method instead of falling back to "Credit / Debit Cards". WOOPMNT-2882.
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );

		// A saved (non-Link) card token selected at checkout drives the no-intent path.
		$token = WC_Helper_Token::create_token( 'pm_mock', $user_id );

		$_POST['payment_method'] = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ 'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token' ] = (string) $token->get_id();

		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order->method( 'get_data_store' )->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order->method( 'get_id' )->willReturn( 127 );
		$mock_order->method( 'get_total' )->willReturn( 0 );
		$mock_order->method( 'get_currency' )->willReturn( 'USD' );
		$mock_order->method( 'get_user' )->willReturn( wp_get_current_user() );
		$mock_order->method( 'get_user_id' )->willReturn( $user_id );
		$mock_order->method( 'get_payment_tokens' )->willReturn( [] );
		$mock_order->method( 'get_meta' )->willReturn( '' );

		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( 'cus_mock' );
		$this->mock_customer_service->method( 'create_customer_for_user' )->willReturn( 'cus_mock' );

		$mock_cart = $this->createMock( 'WC_Cart' );

		// No charge and no SetupIntent on this path — the card is read from the saved payment method.
		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );
		$this->mock_api_client->method( 'get_payment_method' )->with( 'pm_mock' )->willReturn(
			[
				'type' => 'card',
				'card' => [
					'network' => 'visa',
					'funding' => 'credit',
					'brand'   => 'visa',
					'last4'   => '4242',
				],
			]
		);

		$meta = [];
		$mock_order->method( 'add_meta_data' )->willReturnCallback(
			function ( $key, $value ) use ( &$meta ) {
				$meta[ $key ] = $value;
			}
		);
		$title = null;
		$mock_order->method( 'set_payment_method_title' )->willReturnCallback(
			function ( $value ) use ( &$title ) {
				$title = $value;
			}
		);

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->assertTrue( $payment_information->is_using_saved_payment_method(), 'Test setup: the payment must use the saved token to exercise the no-intent path.' );

		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'Visa credit card', $title, 'The saved-card no-intent path must brand the title from the payment method.' );
		$this->assertSame( '4242', $meta['last4'] ?? null );
		$this->assertSame( 'visa', $meta['_card_brand'] ?? null );
	}

	/**
	 * @dataProvider zero_amount_saved_link_title_provider
	 */
	public function test_process_payment_for_order_titles_zero_amount_saved_link_by_account_country( $account_country, $expected_title ) {
		// $0 order (e.g. a free trial) paid with a saved Link token takes the no-intent path, which titles
		// the order itself instead of going through set_payment_method_title_for_order(). WOOPMNT-6538.
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( $account_country );

		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$token = WC_Helper_Token::create_link_token( 'pm_mock', $user_id );

		$_POST['payment_method'] = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST[ 'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token' ] = (string) $token->get_id();

		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order->method( 'get_data_store' )->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order->method( 'get_id' )->willReturn( 128 );
		$mock_order->method( 'get_total' )->willReturn( 0 );
		$mock_order->method( 'get_currency' )->willReturn( 'USD' );
		$mock_order->method( 'get_user' )->willReturn( wp_get_current_user() );
		$mock_order->method( 'get_user_id' )->willReturn( $user_id );
		$mock_order->method( 'get_payment_tokens' )->willReturn( [] );
		$mock_order->method( 'get_meta' )->willReturn( '' );

		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( 'cus_mock' );
		$this->mock_customer_service->method( 'create_customer_for_user' )->willReturn( 'cus_mock' );

		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$title = null;
		$mock_order->method( 'set_payment_method_title' )->willReturnCallback(
			function ( $value ) use ( &$title ) {
				$title = $value;
			}
		);

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->assertInstanceOf( \WC_Payment_Token_WCPay_Link::class, $payment_information->get_payment_token(), 'Test setup: the payment must use the saved Link token.' );

		$result = $this->mock_wcpay_gateway->process_payment_for_order( $this->createMock( 'WC_Cart' ), $payment_information );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $expected_title, $title );
	}

	public function zero_amount_saved_link_title_provider() {
		return [
			'GB account' => [ 'GB', 'Onelink' ],
			'US account' => [ 'US', 'Link' ],
		];
	}

	public function test_saved_card_at_checkout() {
		$order = WC_Helper_Order::create_order();

		$intent = WC_Helper_Intention::create_intention();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( $intent->get_payment_method_id(), $order->get_user() )
			->will( $this->returnValue( new WC_Payment_Token_CC() ) );

		$_POST['wc-woocommerce_payments-new-payment-method'] = 'true';

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_not_saved_card_at_checkout() {
		$order = WC_Helper_Order::create_order();

		$intent = WC_Helper_Intention::create_intention();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_does_not_update_new_payment_method() {
		$order = WC_Helper_Order::create_order();

		$intent = WC_Helper_Intention::create_intention();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'update_payment_method_with_billing_details_from_order' );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_updates_payment_method_billing_details() {
		$_POST = $this->setup_saved_payment_method();

		$order = WC_Helper_Order::create_order();

		$order_id = $order->get_id();

		$intent = WC_Helper_Intention::create_intention();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->mock_wcpay_gateway->process_payment( $order_id );
	}

	public function test_updates_customer_with_order_data() {
		$customer_id = 'cus_mock';

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( 123 );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( 0 );

		// Arrange: WC_Payments_Customer_Service returns a valid customer ID.
		$this->mock_customer_service
			->expects( $this->exactly( 2 ) )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( $customer_id );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'update_customer_for_user' )
			->with( 'cus_mock', wp_get_current_user(), $this->isType( 'array' ) )
			->willReturn( self::CUSTOMER_ID );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// The customer update is deferred to shutdown; isolate it so do_action() only fires that callback.
		remove_all_actions( 'shutdown' );

		// Act: process a successful payment.
		$this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		do_action( 'shutdown' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
	}

	public function test_process_payment_check_session_order_redirect_to_previous_order() {
		// Mock response from the session order check.
		$response = [
			'mock_param' => 1,
		];

		// Arrange the order is being processed.
		$current_order    = WC_Helper_Order::create_order();
		$current_order_id = $current_order->get_id();

		// Arrange the DPPS to return the response.
		$this->mock_dpps->expects( $this->once() )
			->method( 'check_against_session_processing_order' )
			->with( wc_get_order( $current_order_id ) )
			->willReturn( $response );

		// Assert: no call to the server to confirm the payment.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		// Act: process the order but redirect to the previous/session paid order.
		$result = $this->mock_wcpay_gateway->process_payment( $current_order_id );

		// Assert: the result of check_against_session_processing_order.
		$this->assertSame( $response, $result );
	}

	public function test_process_payment_check_session_with_failed_intent_then_order_id_saved_to_session() {
		// Arrange the order is being processed.
		$current_order    = WC_Helper_Order::create_order();
		$current_order_id = $current_order->get_id();

		// Arrange a failed intention.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => 'failed' ] );

		// Assert.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_dpps->expects( $this->once() )
			->method( 'check_against_session_processing_order' )
			->with( wc_get_order( $current_order_id ) )
			->willReturn( null );

		$this->mock_dpps->expects( $this->once() )
			->method( 'maybe_update_session_processing_order' )
			->with( $current_order_id );

		// Act: process the order but redirect to the previous/session paid order.
		$this->mock_wcpay_gateway->process_payment( $current_order_id );
	}

	public function test_process_payment_check_session_and_continue_processing() {
		// Arrange the order is being processed.
		$current_order    = WC_Helper_Order::create_order();
		$current_order_id = $current_order->get_id();

		// Arrange a successful intention.
		$intent = WC_Helper_Intention::create_intention();

		// Arrange null returns from the DPPS.
		$this->mock_dpps->expects( $this->once() )
			->method( 'check_against_session_processing_order' )
			->with( wc_get_order( $current_order_id ) )
			->willReturn( null );

		$this->mock_dpps->expects( $this->once() )
			->method( 'remove_session_processing_order' )
			->with( $current_order_id );

		// Assert: the payment process continues.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Act.
		$this->mock_wcpay_gateway->process_payment( $current_order_id );
	}

	public function test_process_payment_with_a_billing_phone_over_20_characters_creates_the_payment() {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_phone( '555-555-5555 or 555-555-5566' );
		$order->save();

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	/**
	 * The attached PaymentIntent has invalid info (status or order_id) with the order, so payment_process continues.
	 */
	public function test_check_payment_intent_attached_to_order_succeeded_with_invalid_data_continue_process_payment() {
		// Arrange order.
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$this->mock_dpps->expects( $this->once() )
			->method( 'check_payment_intent_attached_to_order_succeeded' )
			->with( wc_get_order( $order_id ) )
			->willReturn( null );

		// Assert: the payment process continues.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		// Act: process the order.
		$this->mock_wcpay_gateway->process_payment( $order_id );
	}

	public function test_check_payment_intent_attached_to_order_succeeded_return_redirection() {
		$response = [ 'dummy_redirect' => 1 ];

		// Arrange order.
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		// Arrange: The service will return a response.
		$this->mock_dpps->expects( $this->once() )
			->method( 'check_payment_intent_attached_to_order_succeeded' )
			->with( wc_get_order( $order_id ) )
			->willReturn( $response );

		// Assert: no more call to the server to create and confirm a new intention.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		// Act: process the order but redirect to the order.
		$result = $this->mock_wcpay_gateway->process_payment( $order_id );

		// Assert: the result of check_intent_attached_to_order_succeeded.
		$this->assertSame( $response, $result );
	}

	/**
	 * The order is not already paid, so payment processing continues.
	 */
	public function test_check_order_already_paid_returning_null_continues_process_payment() {
		// Arrange order.
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$this->mock_dpps->expects( $this->once() )
			->method( 'check_order_already_paid' )
			->with( wc_get_order( $order_id ) )
			->willReturn( null );

		// Assert: the payment process continues.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		// Act: process the order.
		$this->mock_wcpay_gateway->process_payment( $order_id );
	}

	public function test_check_order_already_paid_return_redirection() {
		$response = [ 'dummy_redirect' => 1 ];

		// Arrange order.
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		// Arrange: The service will return a response.
		$this->mock_dpps->expects( $this->once() )
			->method( 'check_order_already_paid' )
			->with( wc_get_order( $order_id ) )
			->willReturn( $response );

		// Assert: no call to the server to create and confirm a new intention.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		// Act: process the order but redirect instead of charging again.
		$result = $this->mock_wcpay_gateway->process_payment( $order_id );

		// Assert: the result of check_order_already_paid.
		$this->assertSame( $response, $result );
	}

	public function test_process_payment_changes_nothing_while_another_request_pays_the_order() {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$order->set_status( 'checkout-draft' );
		$order->save();
		$wpdb->insert(
			"{$wpdb->prefix}wc_rate_limits",
			[
				'rate_limit_key'       => 'wcpay_payment_claim_' . $order->get_id(),
				'rate_limit_expiry'    => time() + 300,
				'rate_limit_remaining' => 0,
			]
		);
		$dpps    = new class() extends Duplicate_Payment_Prevention_Service {
			/**
			 * Takes no time.
			 */
			protected function wait_before_claiming_again(): void {
			}
		};
		$gateway = $this->create_gateway( $dpps );
		$gateway->method( 'get_metadata_from_order' )->willReturn( [] );
		$gateway->method( 'get_payment_method_ids_enabled_at_checkout' )->willReturn( [ Payment_Method::CARD ] );
		$dpps->init( $gateway, $this->mock_order_service );
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );
		$notes_before = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );

		$result = $gateway->process_payment( $order->get_id() );

		$this->assertSame(
			[
				'result'   => 'fail',
				'redirect' => '',
			],
			$result
		);
		$stored_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'checkout-draft', $stored_order->get_status() );
		$this->assertSame( '', $stored_order->get_meta( '_intent_id' ) );
		$this->assertEquals( $notes_before, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	public function test_process_payment_shows_the_payment_made_by_the_request_it_waited_for() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'checkout-draft' );
		$order->save();
		$order_id = $order->get_id();
		$gateway  = $this->create_gateway_waiting_for(
			$order_id,
			function () use ( $order_id ) {
				$paid = new WC_Order( $order_id );
				$paid->set_status( Order_Status::PROCESSING );
				$paid->save();
			}
		);
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $gateway->process_payment( $order_id );

		$this->assertSame(
			[
				'result'   => 'success',
				'redirect' => 'https://example.com/order-received?wcpay_previous_successful_intent=yes',
			],
			$result
		);
		$this->assertSame( 'processing', wc_get_order( $order_id )->get_status() );
		$this->assertNull( WC()->session->get( Duplicate_Payment_Prevention_Service::SESSION_KEY_PROCESSING_ORDER ) );
	}

	public function test_process_payment_leaves_an_order_paid_while_a_woopay_preflight_waited() {
		$this->simulate_request_signed_by_woopay();
		$_POST['is-woopay-preflight-check'] = true;
		$order                              = WC_Helper_Order::create_order();
		$order_id                           = $order->get_id();
		$gateway                            = $this->create_gateway_waiting_for(
			$order_id,
			function () use ( $order_id ) {
				$paid = new WC_Order( $order_id );
				$paid->set_status( Order_Status::PROCESSING );
				$paid->save();
			}
		);

		$result = $gateway->process_payment( $order_id );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'processing', wc_get_order( $order_id )->get_status() );
	}

	public function test_process_payment_leaves_an_order_authorized_while_a_refused_request_waited() {
		$_POST['is-woopay-preflight-check'] = true;
		$order                              = WC_Helper_Order::create_order();
		$order_id                           = $order->get_id();
		$gateway                            = $this->create_gateway_waiting_for(
			$order_id,
			function () use ( $order_id ) {
				$authorized = new WC_Order( $order_id );
				$authorized->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
				$authorized->set_status( Order_Status::ON_HOLD );
				$authorized->save();
			}
		);

		$result = $gateway->process_payment( $order_id );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'on-hold', wc_get_order( $order_id )->get_status() );
	}

	public function test_process_payment_charges_the_total_saved_by_the_request_it_waited_for() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();
		$gateway  = $this->create_gateway_waiting_for(
			$order_id,
			function () use ( $order_id ) {
				$declined = new WC_Order( $order_id );
				$declined->set_total( self::CHANGED_TOTAL );
				$declined->set_status( Order_Status::FAILED );
				$declined->save();
			}
		);
		$request  = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->method( 'format_response' )->willReturn( WC_Helper_Intention::create_intention() );
		$amounts = [];
		$request->method( 'set_amount' )->willReturnCallback(
			function ( $amount ) use ( &$amounts, $request ) {
				$amounts[] = $amount;
				return $request;
			}
		);

		$gateway->process_payment( $order_id );

		$this->assertSame( [ 100100 ], $amounts );
	}

	public function test_process_payment_returns_the_claim_response_before_any_check() {
		$response = [
			'result'   => 'fail',
			'redirect' => '',
		];
		$order    = WC_Helper_Order::create_order();
		$this->mock_dpps->expects( $this->once() )
			->method( 'claim_order_payment' )
			->willReturn( $response );
		$this->mock_dpps->expects( $this->never() )->method( 'check_against_session_processing_order' );
		$this->mock_dpps->expects( $this->never() )->method( 'check_payment_intent_attached_to_order_succeeded' );
		$this->mock_dpps->expects( $this->never() )->method( 'check_order_already_paid' );
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( $response, $result );
	}

	public function test_process_payment_releases_the_order_after_paying() {
		$order = WC_Helper_Order::create_order();
		$this->expect_claim_released( $order->get_id() );
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_process_payment_releases_the_order_after_a_decline() {
		$order = WC_Helper_Order::create_order();
		$this->expect_claim_released( $order->get_id() );
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Your card was declined.', 'card_declined', 402 ) );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'fail', $result['result'] );
	}

	public function test_process_payment_releases_the_order_when_a_duplicate_check_returns_early() {
		$order = WC_Helper_Order::create_order();
		$this->expect_claim_released( $order->get_id() );
		$this->mock_dpps->method( 'check_order_already_paid' )->willReturn( [ 'dummy_redirect' => 1 ] );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_save_payment_method_to_platform_for_classic_checkout() {
		$order = WC_Helper_Order::create_order();

		$intent = WC_Helper_Intention::create_intention();

		$_POST['save_user_in_woopay'] = 'true';

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$saves_before = did_action( 'woocommerce_payments_save_user_in_woopay' );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 1, did_action( 'woocommerce_payments_save_user_in_woopay' ) - $saves_before );
	}

	public function test_process_payment_using_platform_payment_method_adds_platform_payment_method_flag_to_request() {
		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		// Arrange: Set a good return value for the order's data store.
		$mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		// Arrange: Set a good return value for order ID.
		$mock_order
			->method( 'get_id' )
			->willReturn( 123 );

		// Arrange: Set a good return value for order total.
		$mock_order
			->method( 'get_total' )
			->willReturn( 100 );

		$mock_order
			->method( 'get_order_number' )
			->willReturn( 'order_number' );

		// Arrange: Set a WP_User object as a return value of order's get_user.
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Payment method was created with platform.
		$this->mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'should_use_stripe_platform_on_checkout_page' )
			->willReturn( true );

		$_POST['wcpay-is-platform-payment-method'] = 1;

		// Arrange: Return a successful response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'id' => 'ch_mock' ] );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Act: process a successful payment.
		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
	}

	public function test_process_payment_for_subscription_in_woopay_adds_subscription_flag_to_request() {

		$customer = 'cus_12345';

		// Arrange: Create an order to test with.
		$order = WC_Helper_Order::create_order();

		// This meta is added to the order by WooPay.
		$order->add_meta_data( '_woopay_has_subscription', '1' );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a successful response from create_and_confirm_intention().
		$intent = WC_Helper_Intention::create_intention();
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( $customer ) );
		// Assert: API is called with additional flag.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( 5000 )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( 'pm_mock' )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( $customer )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_metadata' )
			->with( [] )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Act: process a successful payment.
		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
	}

	/**
	 * Arranges the next payment attempt to return a successful intent.
	 */
	private function mock_successful_card_payment(): void {
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );
	}

	public function test_process_payment_marks_order_as_woopay_when_woopay_signed_the_request() {
		// Arrange: WooPay signed the request and flagged it as its own.
		$this->simulate_request_signed_by_woopay();
		$_POST['is_woopay'] = '1';
		$order              = WC_Helper_Order::create_order();
		$this->mock_successful_card_payment();

		// Act.
		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		// Assert.
		$this->assertSame( '1', wc_get_order( $order->get_id() )->get_meta( 'is_woopay' ) );
	}

	public function test_process_payment_ignores_is_woopay_without_proof_from_woopay() {
		// Arrange: the field is present but the request carries no WooPay proof.
		$_POST['is_woopay'] = '1';
		$order              = WC_Helper_Order::create_order();
		$this->mock_successful_card_payment();

		// Act.
		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		// Assert.
		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( 'is_woopay' ) );
	}

	public function test_process_payment_clears_is_woopay_on_an_attempt_not_made_through_woopay() {
		// Arrange: An earlier attempt left the flag on an order that is still unpaid.
		$order = WC_Helper_Order::create_order();
		$order->add_meta_data( 'is_woopay', '1', true );
		$order->save();
		$this->mock_successful_card_payment();

		// Act: Pay it by card.
		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		// Assert.
		$this->assertFalse( wc_get_order( $order->get_id() )->meta_exists( 'is_woopay' ) );
	}

	public function test_process_payment_for_subscription_from_woopay_does_not_save_token_if_exists() {
		$subscription_payment_method_id = 'pm_subscription_mock';

		// Arrange: these call process_payment_for_order() directly, so set the WooPay flag the gateway would have set.
		$order = WC_Helper_Order::create_order();
		$order->add_meta_data( 'is_woopay', '1', true );
		$order->save();

		// Arrange: Make the order contain a subscription.
		$this->mock_wcs_order_contains_subscription( true );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Add a payment method to the user.
		WC_Helper_Token::create_token( $subscription_payment_method_id, $order->get_user_id() );

		// Arrange: Make the payment method selected in WooPay to be the same one the user has stored.
		$intent = WC_Helper_Intention::create_intention( [ 'payment_method_id' => $subscription_payment_method_id ] );

		// Arrange: Return a successful response from create_and_confirm_intention().
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		// Arrange: Throw an exception in create_and_confirm_intention.
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();

		// Assert: The payment method is not added to the user.
		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		// Act: process a successful payment.
		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
	}

	public function test_process_payment_for_subscription_from_woopay_save_token_if_does_not_exist() {
		// Arrange: these call process_payment_for_order() directly, so set the WooPay flag the gateway would have set.
		$order = WC_Helper_Order::create_order();
		$order->add_meta_data( 'is_woopay', '1', true );
		$order->save();

		// Arrange: Make the order contain a subscription.
		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Add a payment method to the user.
		WC_Helper_Token::create_token( 'pm_existing_mock', $order->get_user_id() );

		// Arrange: Make the payment method selected in WooPay to be different from the onethe user has stored.
		$intent = WC_Helper_Intention::create_intention( [ 'payment_method_id' => 'pm_new_mock' ] );

		// Arrange: Return a successful response from create_and_confirm_intention().
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();

		// Assert: The payment method is added to the user.
		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( $intent->get_payment_method_id(), $order->get_user() )
			->will( $this->returnValue( new WC_Payment_Token_CC() ) );

		// Act: process a successful payment.
		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning correct array.
		$this->assertEquals( 'success', $result['result'] );
	}

	/**
	 * Test that when using a confirmation token (ctoken_*), the payment method ID
	 * stored is the real pm_* ID from the intent, not the confirmation token.
	 */
	public function test_confirmation_token_payment_stores_real_pm_id_from_intent() {
		$confirmation_token  = 'ctoken_mock123';
		$real_payment_method = 'pm_real_from_intent';
		$customer_id         = 'cus_mock';
		$order_id            = 123;
		$total               = 12.23;

		// Arrange: Create an order to test with.
		$mock_order = $this->createMock( 'WC_Order' );

		$mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order
			->method( 'get_id' )
			->willReturn( $order_id );
		$mock_order
			->method( 'get_total' )
			->willReturn( $total );
		$mock_order
			->method( 'get_user' )
			->willReturn( wp_get_current_user() );

		// Arrange: Set a good return value for customer ID.
		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( $customer_id );

		// Arrange: Create a mock cart.
		$mock_cart = $this->createMock( 'WC_Cart' );

		// Arrange: Return a successful response with the real payment method ID.
		$intent = WC_Helper_Intention::create_intention(
			[
				'payment_method_id' => $real_payment_method,
			]
		);

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_wcpay_mode', WC_Payments::mode()->is_test() ? 'test' : 'prod' ],
				[ '_wcpay_multi_currency_stripe_exchange_rate', 0.86 ]
			);

		// Assert: Customer ID is always stored.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_customer_id_for_order' )
			->with( $mock_order, $customer_id );

		// Assert: set_payment_method_id_for_order is called exactly once with the
		// REAL payment method ID from the intent (not the confirmation token).
		// This verifies both behaviors:
		// 1. The confirmation token is NOT stored initially.
		// 2. The real pm_* ID IS stored after intent creation.
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'set_payment_method_id_for_order' )
			->with( $mock_order, $real_payment_method );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'attach_intent_info_to_order' )
			->with( $mock_order, $intent );

		$this->mock_order_service
			->expects( $this->once() )
			->method( 'update_order_status_from_intent' )
			->with( $mock_order, $intent );

		$mock_cart
			->expects( $this->once() )
			->method( 'empty_cart' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		// Act: Use a confirmation token in the POST data.
		$_POST['wcpay-payment-method'] = $confirmation_token;

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $mock_order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		// Verify that this is indeed using a confirmation token.
		$this->assertTrue( $payment_information->is_using_confirmation_token() );

		$result = $this->mock_wcpay_gateway->process_payment_for_order( $mock_cart, $payment_information );

		// Assert: Returning the correct array.
		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( $this->return_url, $result['redirect'] );
	}

	private function mock_wcs_order_contains_subscription( $value ) {
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function ( $_unused_order ) use ( $value ) {
				return $value;
			}
		);
	}

	private function setup_saved_payment_method() {
		// Saved tokens are only usable by their logged-in owner.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$token = WC_Helper_Token::create_token( 'pm_mock' );

		return [
			'payment_method' => WC_Payment_Gateway_WCPay::GATEWAY_ID,
			'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token' => (string) $token->get_id(),
		];
	}

	private function create_mock_order( $total = 50 ) {
		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order->method( 'get_data_store' )->willReturn( new \WC_Mock_WC_Data_Store() );
		$mock_order->method( 'get_id' )->willReturn( 123 );
		$mock_order->method( 'get_total' )->willReturn( $total );
		$mock_order->method( 'get_user' )->willReturn( wp_get_current_user() );
		return $mock_order;
	}

	/**
	 * Test that the customer update is deferred to the shutdown hook
	 * when a customer already exists.
	 */
	public function test_customer_update_deferred_to_shutdown_hook() {
		$order = $this->create_mock_order();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'update_customer_for_user' );

		$intent  = WC_Helper_Intention::create_intention();
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		$this->mock_order_service->expects( $this->once() )->method( 'set_customer_id_for_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'set_payment_method_id_for_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'attach_intent_info_to_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'update_order_status_from_intent' );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

		$this->assertNotFalse( has_action( 'shutdown' ) );
	}

	/**
	 * Test that a missing customer error triggers recovery: recreate customer and retry.
	 */
	public function test_missing_customer_recovery_recreates_and_retries() {
		$order = $this->create_mock_order();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'recreate_customer_for_user' )
			->willReturn( 'cus_new' );

		$intent  = WC_Helper_Intention::create_intention();
		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class, 2 );
		$request->expects( $this->exactly( 2 ) )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls(
				$this->throwException(
					new API_Exception(
						"Error: No such customer: 'cus_mock'",
						'resource_missing',
						400
					)
				),
				$intent
			);

		$this->mock_order_service
			->expects( $this->exactly( 2 ) )
			->method( 'set_customer_id_for_order' )
			->withConsecutive(
				[ $this->isInstanceOf( WC_Order::class ), 'cus_mock' ],
				[ $this->isInstanceOf( WC_Order::class ), 'cus_new' ]
			);
		$this->mock_order_service->expects( $this->once() )->method( 'set_payment_method_id_for_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'attach_intent_info_to_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'update_order_status_from_intent' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.86 ] ] );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result              = $this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

		$this->assertEquals( 'success', $result['result'] );
	}

	/**
	 * Test that non-customer resource_missing errors are re-thrown.
	 *
	 * @dataProvider provider_non_customer_resource_missing_errors
	 */
	public function test_non_customer_resource_missing_rethrown( $error_message ) {
		$order = WC_Helper_Order::create_order();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		// Should NOT attempt to recreate the customer.
		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'recreate_customer_for_user' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception(
					$error_message,
					'resource_missing',
					400
				)
			);

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id(), false );

		$this->assertEquals( 'fail', $result['result'] );
	}

	/**
	 * Test that a missing customer error triggers recovery for setup intents ($0 orders).
	 */
	public function test_missing_customer_recovery_for_setup_intent() {
		$order = $this->create_mock_order( 0 );
		$order->method( 'get_currency' )->willReturn( Currency_Code::UNITED_STATES_DOLLAR );
		$order->method( 'get_payment_tokens' )->willReturn( [] );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'recreate_customer_for_user' )
			->willReturn( 'cus_new' );

		$intent  = WC_Helper_Intention::create_setup_intention();
		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 2 );
		$request->expects( $this->exactly( 2 ) )
			->method( 'format_response' )
			->willReturnOnConsecutiveCalls(
				$this->throwException(
					new API_Exception(
						"Error: No such customer: 'cus_mock'",
						'resource_missing',
						400
					)
				),
				$intent
			);

		$this->mock_order_service
			->expects( $this->exactly( 2 ) )
			->method( 'set_customer_id_for_order' )
			->withConsecutive(
				[ $this->isInstanceOf( WC_Order::class ), 'cus_mock' ],
				[ $this->isInstanceOf( WC_Order::class ), 'cus_new' ]
			);
		$this->mock_order_service->expects( $this->once() )->method( 'set_payment_method_id_for_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'attach_intent_info_to_order' );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( WC_Helper_Token::create_token( 'pm_mock' ) );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();
		$result = $this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

		$this->assertEquals( 'success', $result['result'] );
	}

	/**
	 * Data provider for non-customer resource_missing errors that should be re-thrown.
	 */
	public function provider_non_customer_resource_missing_errors() {
		return [
			'missing payment method'          => [ 'No such payment_method: pm_123' ],
			'missing price'                   => [ 'No such price: price_123' ],
			'ID containing the word customer' => [ "Error: No such PaymentMethod: 'pm_customer'" ],
			'missing token'                   => [ "Error: No such token: 'No such customer: cus_mock'" ],
			'customer mentioned elsewhere'    => [ 'Error: The customer has no such source.' ],
		];
	}

	/**
	 * Replaces the internal logger with one that records every call.
	 *
	 * @return ArrayObject Collected [ level, message ] pairs, filled as the test runs.
	 */
	private function capture_wcpay_logs(): ArrayObject {
		$logged = new ArrayObject();

		$mock_logger = $this->getMockBuilder( 'WC_Logger' )
			->setMethods( [ 'log' ] )
			->getMock();

		$mock_logger
			->method( 'log' )
			->willReturnCallback(
				function ( $level, $message ) use ( $logged ) {
					$logged[] = [
						'level'   => $level,
						'message' => $message,
					];
				}
			);

		wcpay_get_test_container()->replace(
			InternalLogger::class,
			new InternalLogger( $mock_logger, WC_Payments::mode() )
		);
		// The logger only writes in dev mode or with logging enabled.
		WC_Payments::mode()->dev();

		return $logged;
	}

	/**
	 * Matches the order by ID, since process_payment() loads its own instance.
	 *
	 * @param int $order_id The expected order ID.
	 *
	 * @return callable
	 */
	private function is_order( int $order_id ): callable {
		return function ( $order ) use ( $order_id ) {
			return $order instanceof WC_Order && $order_id === $order->get_id();
		};
	}
}
