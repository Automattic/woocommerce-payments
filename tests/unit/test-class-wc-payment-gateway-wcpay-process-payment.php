<?php
/**
 * Class WC_Payment_Gateway_WCPay_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Exceptions\API_Exception;
use WCPay\Exceptions\Connection_Exception;
use WCPay\Exceptions\Process_Payment_Exception;
use WCPay\Internal\Logger as InternalLogger;
use WCPay\Session_Rate_Limiter;
use WCPay\Constants\Payment_Method;
use WCPay\Duplicates_Detection_Service;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\MultiCurrency\Currency;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition;
use WCPay\WooPay\WooPay_Session;

// Need to use WC_Mock_Data_Store.
require_once __DIR__ . '/helpers/class-wc-mock-wc-data-store.php';

/**
 * WC_Payment_Gateway_WCPay unit tests.
 */
class WC_Payment_Gateway_WCPay_Process_Payment_Test extends WCPAY_UnitTestCase {
	const CUSTOMER_ID             = 'cus_mock';
	const RETRY_CART_HASH         = 'checkout-retry-cart';
	const RETRY_ORDER_TOTAL       = '50.00';
	const OPT_OUT_SHOPPER_ID      = 1;
	const FOREIGN_CURRENCY        = Currency_Code::BURUNDIAN_FRANC;
	const FOREIGN_RATE            = 1974.0;
	const FOREIGN_TOTAL           = 19740;
	const REPLACEMENT_CUSTOMER_ID = 'cus_new';
	const BILLING_STREET          = '10 Test Street';
	const BILLING_CITY            = 'Albany';
	const BILLING_POSTCODE        = '12207';
	const BILLING_STATE           = 'NY';
	const BILLING_ORDER_TOTAL     = '50.00';
	const CHECKOUT_EMAIL          = 'checkout@example.org';
	const WOOPAY_PHONE            = '+12025550129';
	const WOOPAY_SOURCE_URL       = 'https://store.example.org/checkout/';
	const WOOPAY_VIEWPORT         = '1365x768';
	const WOOPAY_SHOPPER_EMAIL    = 'woopay-shopper@example.org';
	const REDIRECT_INTENT_ID      = 'pi_redirect';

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
	 * @var WC_Payments_Order_Service&MockObject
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
	 * Fraud service used by the checkout gateway fixtures.
	 *
	 * @var WC_Payments_Fraud_Service&MockObject
	 */
	private $mock_fraud_service;

	/**
	 * Duplicate card detection service used by the checkout gateway fixtures.
	 *
	 * @var Duplicates_Detection_Service&MockObject
	 */
	private $mock_duplicates_detection_service;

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

		/** @var WC_Payments_Order_Service&MockObject $mock_order_service */
		$mock_order_service       = $this->createMock( WC_Payments_Order_Service::class );
		$this->mock_order_service = $mock_order_service;

		$this->mock_dpps     = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$mock_payment_method = $this->createMock( UPE_Payment_Method::class );
		// The gateway derives its ID from the payment method, so the card gateway needs a card one.
		$mock_payment_method->method( 'get_id' )->willReturn( Payment_Method::CARD );
		/** @var WC_Payments_Fraud_Service&MockObject $fraud_service */
		$fraud_service = $this->createMock( WC_Payments_Fraud_Service::class );
		/** @var Duplicates_Detection_Service&MockObject $duplicates_detection_service */
		$duplicates_detection_service            = $this->createMock( Duplicates_Detection_Service::class );
		$this->mock_fraud_service                = $fraud_service;
		$this->mock_duplicates_detection_service = $duplicates_detection_service;

		// Arrange: Mock WC_Payment_Gateway_WCPay so that some of its methods can be
		// mocked, and their return values can be used for testing.
		$this->mock_wcpay_gateway = $this->getMockBuilder( 'WC_Payment_Gateway_WCPay' )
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
					$this->mock_dpps,
					$this->createMock( WC_Payments_Localization_Service::class ),
					$this->mock_fraud_service,
					$this->mock_duplicates_detection_service,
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
	 *
	 * @dataProvider provider_intent_charge_balance_transaction
	 *
	 * @param array|string $balance_transaction The balance transaction the intent response carries on its charge.
	 * @param int          $charge_fetches      How many times the charge is fetched for its exchange rate.
	 */
	public function test_intent_status_success( $balance_transaction, int $charge_fetches ) {
		WC_Payments::mode()->live();
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
		$localization   = WC_Payments::get_localization_service();
		$currency       = new Currency( $localization, self::FOREIGN_CURRENCY, self::FOREIGN_RATE );
		$multi_currency = MultiCurrency::instance();
		$this->assertInstanceOf( MultiCurrency::class, $multi_currency );

		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_status( 'publish' );
		$product->set_virtual( true );
		$product->set_tax_status( 'none' );
		$product->save();
		$this->assertTrue( $product->is_purchasable() );

		$price_filter    = static function ( $price, WC_Product $priced_product ) use ( $currency, $multi_currency, $product ) {
			return $priced_product->get_id() === $product->get_id() ? $multi_currency->get_price( $price, 'product', $currency ) : $price;
		};
		$currency_filter = static function () {
			return self::FOREIGN_CURRENCY;
		};
		$order_service   = WC_Payments::get_order_service();
		$gateway         = $this->checkout_gateway( $order_service );
		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );
		$sent            = [];
		$intent_response = WC_Helper_Intention::payment_intent_response(
			[
				'amount'   => self::FOREIGN_TOTAL,
				'currency' => strtolower( self::FOREIGN_CURRENCY ),
			]
		);
		$intent_response['charges']['data'][0]['balance_transaction'] = $balance_transaction;
		$this->intercept_intent_response( Create_And_Confirm_Intention::class, $sent, $intent_response );
		$charge_request = $this->mock_wcpay_request( Get_Charge::class, $charge_fetches, 'ch_mock' );
		if ( null !== $charge_request ) {
			$charge_request->expects( $this->once() )
				->method( 'format_response' )
				->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.05 ] ] );
		}

		$original_cart    = WC()->cart;
		$original_session = WC()->session;
		$shipping         = WC()->shipping();
		$packages         = $shipping->get_packages();
		$package_state    = new ReflectionProperty( WC_Shipping::class, 'packages' );
		if ( PHP_VERSION_ID < 80100 ) {
			$package_state->setAccessible( true );
		}
		add_filter( 'woocommerce_product_get_price', $price_filter, 10, 2 );
		add_filter( 'woocommerce_currency', $currency_filter, PHP_INT_MAX );
		try {
			WC()->session = clone $original_session;
			WC()->cart    = new WC_Cart();
			WC()->session->set( 'order_awaiting_payment', null );
			$cart_key = WC()->cart->generate_cart_id( $product->get_id() );
			WC()->cart->set_cart_contents(
				[
					$cart_key => [
						'key'          => $cart_key,
						'data'         => $product,
						'product_id'   => $product->get_id(),
						'variation_id' => 0,
						'variation'    => [],
						'quantity'     => 1,
					],
				]
			);
			WC()->cart->calculate_totals();
			$this->assertSame( 19740.0, (float) WC()->cart->get_total( 'edit' ) );
			$order_id = WC()->checkout()->create_order(
				[
					'billing_email'  => self::CHECKOUT_EMAIL,
					'payment_method' => WC_Payment_Gateway_WCPay::GATEWAY_ID,
				]
			);
			$this->assertIsInt( $order_id );
			$order = wc_get_order( $order_id );
			$this->assertSame( 'BIF', $order->get_currency() );
			$this->assertSame( 19740.0, (float) $order->get_total() );

			$result = $gateway->process_payment( $order_id );

			$this->assertTrue( WC()->cart->is_empty() );
			$this->assertSame( 'pi_mock', WC()->session->get( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_KEY ) );
			$this->assertSame( (string) WC()->session->get_customer_id(), WC()->session->get( WC_Payments_Order_Service::PAID_INTENT_ID_SESSION_OWNER_KEY ) );
		} finally {
			remove_filter( 'woocommerce_product_get_price', $price_filter, 10 );
			remove_filter( 'woocommerce_currency', $currency_filter, PHP_INT_MAX );
			WC()->cart    = $original_cart;
			WC()->session = $original_session;
			$package_state->setValue( $shipping, $packages );
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $order->get_checkout_order_received_url(), $result['redirect'] );
		$this->assertSame( 19740, $sent[0]['amount'] );
		$this->assertSame( 'bif', $sent[0]['currency'] );
		$this->assertSame( $order_id, $sent[0]['metadata']['order_id'] );
		$saved_order = wc_get_order( $order_id );
		$this->assertSame( 'BIF', $saved_order->get_currency() );
		$this->assertSame( 19740.0, (float) $saved_order->get_total() );
		$this->assertSame( 'processing', $saved_order->get_status() );
		$this->assertSame( 'prod', $saved_order->get_meta( WC_Payments_Order_Service::WCPAY_MODE_META_KEY ) );
		$this->assertSame( 0.0005, (float) $saved_order->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
		$this->assertSame( 'cus_mock', $order_service->get_customer_id_for_order( $saved_order ) );
		$this->assertSame( 'pm_mock', $order_service->get_payment_method_id_for_order( $saved_order ) );
		$this->assertSame( 'pi_mock', $order_service->get_intent_id_for_order( $saved_order ) );
		$this->assertSame( 'pi_mock', $saved_order->get_transaction_id() );
		$this->assertSame( 'ch_mock', $order_service->get_charge_id_for_order( $saved_order ) );
	}

	/**
	 * Balance transactions an intent response can carry on its charge.
	 *
	 * @return array
	 */
	public function provider_intent_charge_balance_transaction(): array {
		return [
			'balance transaction ID only'             => [ 'txn_mock', 1 ],
			'expanded, no exchange rate'              => [
				[
					'id'            => 'txn_mock',
					'exchange_rate' => null,
				],
				1,
			],
			'expanded, zero exchange rate'            => [
				[
					'id'            => 'txn_mock',
					'exchange_rate' => 0,
				],
				1,
			],
			'expanded with the rate, no charge fetch' => [
				[
					'id'            => 'txn_mock',
					'exchange_rate' => 0.05,
				],
				0,
			],
		];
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

	public function test_woopay_preflight_persists_pending_without_charging_or_running_pending_callbacks() {
		global $wp_filter;

		$order = new WC_Order();
		$order->set_status( 'checkout-draft' );
		$order->set_total( '100.00' );
		$order_id = $order->save();

		$draft = new WC_Order( $order_id );
		$this->assertSame( 'checkout-draft', $draft->get_status() );
		$this->assertSame( 100.0, (float) $draft->get_total() );

		// WooPay disables checkout side effects for the duration of its REST request.
		$checkout_hooks = [
			'woocommerce_store_api_checkout_update_order_meta',
			'woocommerce_store_api_checkout_order_processed',
			'woocommerce_order_status_pending',
			'woocommerce_checkout_registration_required',
			'woocommerce_coupon_hold_minutes',
			'wcpay_woopay_is_signed_with_blog_token',
			'wcpay_create_request',
			'wcpay_create_and_confirm_intent_request',
		];

		$incoming_post  = $_POST;
		$incoming_cache = WC_Payments::get_database_cache();
		$incoming_hooks = [];
		$pending_called = false;
		$sent_intents   = 0;
		try {
			foreach ( $checkout_hooks as $hook ) {
				$incoming_hooks[ $hook ] = $wp_filter[ $hook ]->callbacks ?? [];
			}
			add_action(
				'woocommerce_order_status_pending',
				static function () use ( &$pending_called ) {
					$pending_called = true;
				}
			);
			$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );
			add_filter(
				'wcpay_create_and_confirm_intent_request',
				static function ( $request ) use ( &$sent_intents ) {
					++$sent_intents;
					return $request;
				}
			);
			$this->simulate_request_signed_by_woopay();
			$_POST['is-woopay-preflight-check'] = true;

			$request = new WP_REST_Request( 'POST', '' );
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
			$response = $this->mock_wcpay_gateway->process_payment( $order_id );
		} finally {
			foreach ( $incoming_hooks as $hook => $priorities ) {
				remove_all_filters( $hook );
				foreach ( $priorities as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						add_filter( $hook, $callback['function'], $priority, $callback['accepted_args'] );
					}
				}
			}
			WC_Payments::set_database_cache( $incoming_cache );
			$_POST = $incoming_post;
		}

		$this->assertSame( 0, $sent_intents );
		$this->assertCount( 2, $response );
		$this->assertSame( 'success', $response['result'] ?? null );
		$this->assertSame( '', $response['redirect'] ?? null );
		$saved_order = new WC_Order( $order_id );
		$this->assertSame( 'pending', $saved_order->get_status() );
		$this->assertSame( '', WC_Payments::get_order_service()->get_intent_id_for_order( $saved_order ) );
		$this->assertFalse( $pending_called );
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
	 * While 3DS is pending there is no charge, and the intent's type is only the first option Stripe lists,
	 * alphabetically. A wallet order must already carry the title it ends with, so a failed or
	 * webhook-completed order shows the wallet the shopper paid with. A wallet reaches the gateway either
	 * from an express button, which posts its type, or from the checkout's payment method list, where its
	 * own gateway processes it. The card form, and Amazon Pay's own gateway, need no Stripe call. Until a
	 * charge confirms the wallet, no wallet or card meta is stored: the stored wallet outranks the wallet of
	 * every later payment of the order, so a failed attempt would label a retry by card. An authorized
	 * intent has paid, so its wallet and card are stored even when the response carries no charge.
	 * WOOPMNT-6783.
	 *
	 * @dataProvider pending_payment_title_provider
	 */
	public function test_wallet_order_title_and_meta_without_a_charge( $express_payment_type, $allowed_types, $confirmed_payment_method, $expected_lookups, $expected_gateway, $expected_title, $gateway_payment_method_definition = null, $intent_status = Intent_Status::REQUIRES_ACTION, $expected_wallet_meta = '', $expected_card_brand = '' ) {
		$order = WC_Helper_Order::create_order();

		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( self::CUSTOMER_ID );

		$option_keys = $allowed_types;
		sort( $option_keys );
		$intent = WC_Helper_Intention::create_intention(
			[
				'status'                 => $intent_status,
				'payment_method_types'   => $allowed_types,
				'payment_method_options' => array_fill_keys( $option_keys, [] ),
			],
			false
		);
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class )
			->method( 'format_response' )
			->willReturn( $intent );

		$lookup = $this->mock_api_client->expects( $this->exactly( $expected_lookups ) )->method( 'get_payment_method' );
		if ( $confirmed_payment_method instanceof \Exception ) {
			$lookup->willThrowException( $confirmed_payment_method );
		} else {
			$lookup->willReturn( $confirmed_payment_method );
		}

		// The order title comes from the real payment methods, as on a store with the express methods enabled.
		$original_map = $this->get_payment_method_map();
		$this->set_payment_method_map(
			array_merge(
				$original_map,
				[
					Payment_Method::CARD       => new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class ),
					Payment_Method::AMAZON_PAY => new UPE_Payment_Method( $this->mock_token_service, AmazonPayDefinition::class ),
					Payment_Method::APPLE_PAY  => new UPE_Payment_Method( $this->mock_token_service, ApplePayDefinition::class ),
					Payment_Method::GOOGLE_PAY => new UPE_Payment_Method( $this->mock_token_service, GooglePayDefinition::class ),
				]
			)
		);
		if ( null !== $express_payment_type ) {
			$_POST['express_payment_type'] = $express_payment_type;
		}

		// A wallet picked from the payment method list is processed by its own gateway, built like the card one.
		$gateway = $this->mock_wcpay_gateway;
		if ( null !== $gateway_payment_method_definition ) {
			$gateway_payment_method = new UPE_Payment_Method( $this->mock_token_service, $gateway_payment_method_definition );
			$gateway                = $this->getMockBuilder( 'WC_Payment_Gateway_WCPay' )
				->setConstructorArgs(
					[
						$this->mock_api_client,
						$this->mock_wcpay_account,
						$this->mock_customer_service,
						$this->mock_token_service,
						$this->mock_action_scheduler_service,
						$gateway_payment_method,
						[ $gateway_payment_method->get_id() => $gateway_payment_method ],
						$this->mock_order_service,
						$this->mock_dpps,
						$this->createMock( WC_Payments_Localization_Service::class ),
						$this->mock_fraud_service,
						$this->mock_duplicates_detection_service,
						$this->mock_rate_limiter,
					]
				)
				->setMethods( [ 'get_return_url', 'get_level3_data_from_order', 'get_metadata_from_order' ] )
				->getMock();
			$gateway->method( 'get_return_url' )->willReturn( $this->return_url );
			$gateway->method( 'get_metadata_from_order' )->willReturn( [] );
		}

		try {
			$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, 'card' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$gateway->process_payment_for_order( $this->createMock( 'WC_Cart' ), $payment_information );
		} finally {
			unset( $_POST['express_payment_type'] );
			$this->set_payment_method_map( $original_map );
		}

		$saved_order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_gateway, $saved_order->get_payment_method() );
		$this->assertSame( $expected_title, $saved_order->get_payment_method_title() );
		$this->assertSame( $expected_wallet_meta, $saved_order->get_meta( '_wcpay_express_checkout_payment_method' ) );
		$this->assertSame( $expected_card_brand, $saved_order->get_meta( '_card_brand' ) );
	}

	public function pending_payment_title_provider() {
		$wallet_card = static function ( $wallet_type ) {
			return [
				'id'   => 'pm_mock',
				'type' => Payment_Method::CARD,
				'card' => [
					'brand'  => 'visa',
					'last4'  => '4242',
					'wallet' => [ 'type' => $wallet_type ],
				],
			];
		};

		return [
			'Google Pay, Amazon Pay also allowed'        => [
				Payment_Method::GOOGLE_PAY,
				[ Payment_Method::CARD, Payment_Method::AMAZON_PAY ],
				$wallet_card( Payment_Method::GOOGLE_PAY ),
				1,
				'woocommerce_payments',
				'Google Pay (WooPayments)',
			],
			'Apple Pay, only card allowed'               => [
				Payment_Method::APPLE_PAY,
				[ Payment_Method::CARD ],
				$wallet_card( Payment_Method::APPLE_PAY ),
				1,
				'woocommerce_payments',
				'Apple Pay (WooPayments)',
			],
			'Amazon Pay express button'                  => [
				Payment_Method::AMAZON_PAY,
				[ Payment_Method::CARD, Payment_Method::AMAZON_PAY ],
				[
					'id'         => 'pm_mock',
					'type'       => Payment_Method::AMAZON_PAY,
					'amazon_pay' => [],
				],
				1,
				'woocommerce_payments_amazon_pay',
				'Amazon Pay (WooPayments)',
			],
			'Google Pay from the payment method list'    => [
				null,
				[ Payment_Method::CARD ],
				$wallet_card( Payment_Method::GOOGLE_PAY ),
				1,
				'woocommerce_payments',
				'Google Pay (WooPayments)',
				GooglePayDefinition::class,
			],
			'Amazon Pay from the payment method list'    => [
				null,
				[ Payment_Method::AMAZON_PAY ],
				null,
				0,
				'woocommerce_payments_amazon_pay',
				'Amazon Pay (WooPayments)',
				AmazonPayDefinition::class,
			],
			'Lookup fails, generic title kept'           => [
				Payment_Method::GOOGLE_PAY,
				[ Payment_Method::CARD ],
				new API_Exception( 'Stripe is unreachable.', 'api_connection_error', 500 ),
				1,
				'woocommerce_payments',
				'Card',
			],
			'Lookup fails, Amazon Pay also allowed'      => [
				Payment_Method::GOOGLE_PAY,
				[ Payment_Method::CARD, Payment_Method::AMAZON_PAY ],
				new API_Exception( 'Stripe is unreachable.', 'api_connection_error', 500 ),
				1,
				'woocommerce_payments',
				'Card',
			],
			'Authorized without a charge, wallet stored' => [
				Payment_Method::GOOGLE_PAY,
				[ Payment_Method::CARD, Payment_Method::AMAZON_PAY ],
				$wallet_card( Payment_Method::GOOGLE_PAY ),
				1,
				'woocommerce_payments',
				'Google Pay (WooPayments)',
				null,
				Intent_Status::SUCCEEDED,
				'google_pay',
				'visa',
			],
			'Amazon Pay gateway, authorized, stored'     => [
				null,
				[ Payment_Method::AMAZON_PAY ],
				[
					'id'         => 'pm_mock',
					'type'       => Payment_Method::AMAZON_PAY,
					'amazon_pay' => [],
				],
				1,
				'woocommerce_payments_amazon_pay',
				'Amazon Pay (WooPayments)',
				AmazonPayDefinition::class,
				Intent_Status::SUCCEEDED,
				'amazon_pay',
			],
			'Card form, no lookup'                       => [
				null,
				[ Payment_Method::CARD, Payment_Method::LINK ],
				$wallet_card( Payment_Method::GOOGLE_PAY ),
				0,
				'woocommerce_payments',
				'Card',
			],
		];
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
		$shopper = wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$order   = $this->create_billing_order( $shopper->ID );
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( $shopper->ID )
			->willReturn( self::CUSTOMER_ID );

		$sent = [];
		$this->intercept_intent_response( Create_And_Confirm_Intention::class, $sent, WC_Helper_Intention::payment_intent_response() );
		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( 'pm_mock', $shopper )
			->willReturn( new WC_Payment_Token_CC() );

		$_POST['wc-woocommerce_payments-new-payment-method'] = 'true';

		$result = $this->checkout_gateway( $this->mock_order_service )->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'off_session', $sent[0]['setup_future_usage'] ?? null );
	}

	public function test_not_saved_card_at_checkout() {
		$shopper = wp_set_current_user( self::OPT_OUT_SHOPPER_ID );
		$order   = $this->create_billing_order( $shopper->ID );

		$intent = WC_Helper_Intention::create_intention();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( $shopper->ID )
			->willReturn( self::CUSTOMER_ID );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result = $this->checkout_gateway( $this->mock_order_service )->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_does_not_update_new_payment_method() {
		$order = $this->create_billing_order( get_current_user_id() );
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );
		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'update_payment_method_with_billing_details_from_order' );
		$this->mock_order_service
			->method( 'get_billing_data_from_order' )
			->willReturnCallback( [ WC_Payments::get_order_service(), 'get_billing_data_from_order' ] );

		$sent = [];
		$this->intercept_intent_response( Create_And_Confirm_Intention::class, $sent, WC_Helper_Intention::payment_intent_response() );
		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertArrayNotHasKey( 'payment_method_update_data', $sent[0] );
	}

	public function test_updates_payment_method_billing_details() {
		$_POST = $this->setup_saved_payment_method();
		$order = $this->create_billing_order( get_current_user_id() );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );
		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );
		$this->mock_order_service
			->method( 'get_billing_data_from_order' )
			->willReturnCallback( [ WC_Payments::get_order_service(), 'get_billing_data_from_order' ] );

		$sent = [];
		$this->intercept_intent_response( Create_And_Confirm_Intention::class, $sent, WC_Helper_Intention::payment_intent_response() );
		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$address = $sent[0]['payment_method_update_data']['billing_details']['address'] ?? [];
		$this->assertSame( '10 Test Street', $address['line1'] ?? null );
		$this->assertSame( 'Albany', $address['city'] ?? null );
		$this->assertSame( '12207', $address['postal_code'] ?? null );
		$this->assertSame( 'NY', $address['state'] ?? null );
		$this->assertSame( 'US', $address['country'] ?? null );
	}

	public function test_updates_customer_with_order_data() {
		$shopper = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$order   = $this->create_billing_order( $shopper->ID, '0' );

		$customer_updated = false;
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->with( $shopper->ID )
			->willReturn( self::CUSTOMER_ID );
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'update_customer_for_user' )
			->with(
				'cus_mock',
				$this->anything(),
				$this->callback(
					static function ( array $billing ) use ( $shopper ) {
						return 'checkout@example.org' === $billing['email']
							&& 'Name:  , Username: ' . $shopper->user_login === $billing['description'];
					}
				)
			)
			->willReturnCallback(
				static function () use ( &$customer_updated ) {
					$customer_updated = true;
					return self::CUSTOMER_ID;
				}
			);
		$job = $this->capture_customer_update_job();
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );
		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, Payment_Method::CARD ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$this->exercise_with_isolated_shutdown(
			function () use ( $payment_information, $order ) {
				$result = $this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

				$this->assertSame( 'success', $result['result'] );
				$saved_order = wc_get_order( $order->get_id() );
				$this->assertInstanceOf( WC_Order::class, $saved_order );
				$this->assertSame( 'Credit / Debit Cards', $saved_order->get_payment_method_title() );
			}
		);
		$this->assertFalse( $customer_updated, 'The customer update ran inside the checkout request.' );

		$this->run_customer_update_job( $job );

		$this->assertTrue( $customer_updated );
	}

	public function test_process_payment_check_session_order_redirect_to_previous_order() {
		wp_set_current_user( 0 );

		$paid_order = new WC_Order();
		$paid_order->set_billing_email( self::CHECKOUT_EMAIL );
		$paid_order->set_cart_hash( self::RETRY_CART_HASH );
		$paid_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$paid_order->set_total( self::RETRY_ORDER_TOTAL );
		$paid_order->set_status( Order_Status::PROCESSING );
		$paid_order->save();

		$retry_order = new WC_Order();
		$retry_order->set_billing_email( self::CHECKOUT_EMAIL );
		$retry_order->set_cart_hash( self::RETRY_CART_HASH );
		$retry_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$retry_order->set_total( self::RETRY_ORDER_TOTAL );
		$retry_order->save();

		$duplicate_prevention = new Duplicate_Payment_Prevention_Service();
		$duplicate_prevention->init( $this->wcpay_gateway, WC_Payments::get_order_service() );
		$this->mock_dpps
			->method( 'check_against_session_processing_order' )
			->willReturnCallback( [ $duplicate_prevention, 'check_against_session_processing_order' ] );

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );
		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$session        = WC()->session;
		$previous_order = $session->get( Duplicate_Payment_Prevention_Service::SESSION_KEY_PROCESSING_ORDER );
		$previous_owner = $session->get( Duplicate_Payment_Prevention_Service::SESSION_KEY_PROCESSING_ORDER_OWNER );
		try {
			$duplicate_prevention->maybe_update_session_processing_order( $paid_order->get_id() );
			$result = $this->mock_wcpay_gateway->process_payment( $retry_order->get_id() );
		} finally {
			$session->set( Duplicate_Payment_Prevention_Service::SESSION_KEY_PROCESSING_ORDER, $previous_order );
			$session->set( Duplicate_Payment_Prevention_Service::SESSION_KEY_PROCESSING_ORDER_OWNER, $previous_owner );
		}

		$this->assertSame(
			[
				'result'   => 'success',
				'redirect' => add_query_arg( 'wcpay_paid_for_previous_order', 'yes', $paid_order->get_checkout_order_received_url() ),
			],
			$result
		);
	}

	/**
	 * The Store API checks only the top-level gateway and then fills $_POST from the shopper's payment_data,
	 * so the payment method posted there can name another gateway, even a disabled one. Express checkout posts
	 * the card type itself, and the wallet gateways map to card. Whatever is posted, the card gateway pays by card.
	 *
	 * @dataProvider provider_posted_payment_method
	 *
	 * @param string $posted_payment_method The payment_method value the client posted.
	 */
	public function test_process_payment_creates_a_card_intent_whatever_payment_method_is_posted( string $posted_payment_method ) {
		$order                   = WC_Helper_Order::create_order();
		$_POST['payment_method'] = $posted_payment_method;

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_payment_methods' )
			->with( [ 'card' ] );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	/**
	 * The payment method type also decides the offline payment handling, so it must follow the gateway too.
	 *
	 * @dataProvider provider_posted_payment_method
	 *
	 * @param string $posted_payment_method The payment_method value the client posted.
	 */
	public function test_prepare_payment_information_uses_the_gateway_payment_method( string $posted_payment_method ) {
		$_POST['payment_method'] = $posted_payment_method;

		$payment_information = $this->prepare_payment_information( WC_Helper_Order::create_order() );

		$this->assertSame( 'card', $payment_information->get_payment_method_stripe_id() );
	}

	/**
	 * A payment method posted for another gateway is logged once per request, while express checkout's `card` is not.
	 *
	 * @dataProvider provider_payment_method_mismatch_logging
	 *
	 * @param string $posted_payment_method The payment_method value the client posted.
	 * @param int    $expected_warnings     How many warnings naming the posted value the request logs.
	 */
	public function test_process_payment_logs_a_posted_payment_method_of_another_gateway( string $posted_payment_method, int $expected_warnings ) {
		$order                   = WC_Helper_Order::create_order();
		$_POST['payment_method'] = $posted_payment_method;
		$logged                  = $this->capture_wcpay_logs();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->method( 'format_response' )->willReturn( WC_Helper_Intention::create_intention() );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertCount( $expected_warnings, $this->filter_warnings_naming( $logged, $posted_payment_method ) );
	}

	/**
	 * The subscription "new payment method" order note calls prepare_payment_information() on the card gateway while
	 * another gateway is legitimately posted, so preparing the payment information alone logs nothing.
	 */
	public function test_prepare_payment_information_does_not_log_a_posted_payment_method_of_another_gateway() {
		$_POST['payment_method'] = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_amazon_pay';
		$logged                  = $this->capture_wcpay_logs();

		$this->prepare_payment_information( WC_Helper_Order::create_order() );

		$this->assertCount( 0, $this->filter_warnings_naming( $logged, 'woocommerce_payments_amazon_pay' ) );
	}

	/**
	 * Posted payment methods and how many mismatch warnings they log.
	 *
	 * @return array
	 */
	public function provider_payment_method_mismatch_logging(): array {
		return [
			'another gateway'       => [ 'woocommerce_payments_klarna', 1 ],
			'unprefixed value'      => [ 'multibanco', 1 ],
			'express checkout type' => [ 'card', 0 ],
			'Apple Pay gateway'     => [ 'woocommerce_payments_apple_pay', 0 ],
			'Google Pay gateway'    => [ 'woocommerce_payments_google_pay', 0 ],
			'this gateway'          => [ 'woocommerce_payments', 0 ],
		];
	}

	/**
	 * The gateway only uses saved tokens of its own; a token of another gateway ends the payment.
	 */
	public function test_process_payment_refuses_a_saved_token_of_another_gateway() {
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );
		$other_gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_sepa_debit';
		$token            = WC_Helper_Token::create_token( 'pm_sepa_mock', $user_id, $other_gateway_id );
		$order            = WC_Helper_Order::create_order( $user_id );

		$_POST['payment_method']                               = $other_gateway_id;
		$_POST[ 'wc-' . $other_gateway_id . '-payment-token' ] = (string) $token->get_id();

		// Assert: the other gateway's token is never charged.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$error_codes = [];
		$on_failure  = function ( $failed_order, $e ) use ( &$error_codes ) {
			$error_codes[] = $e instanceof Process_Payment_Exception ? $e->get_error_code() : get_class( $e );
		};
		add_action( 'woocommerce_payments_order_failed', $on_failure, 10, 2 );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		remove_action( 'woocommerce_payments_order_failed', $on_failure, 10 );

		$this->assertSame( 'fail', $result['result'] );
		$this->assertSame( [ 'payment_token_gateway_mismatch' ], $error_codes );
	}

	/**
	 * The card gateway still uses the shopper's own saved card when the request names it.
	 */
	public function test_prepare_payment_information_uses_a_saved_token_of_this_gateway() {
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );
		$token = WC_Helper_Token::create_token( 'pm_card_mock', $user_id );

		$_POST['payment_method']                        = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$_POST['wc-woocommerce_payments-payment-token'] = (string) $token->get_id();

		$payment_information = $this->prepare_payment_information( WC_Helper_Order::create_order( $user_id ) );

		$this->assertSame( $token->get_id(), $payment_information->get_payment_token()->get_id() );
	}

	/**
	 * Calls the gateway's protected prepare_payment_information().
	 *
	 * @param WC_Order $order The order being paid.
	 *
	 * @return WCPay\Payment_Information
	 */
	private function prepare_payment_information( WC_Order $order ): WCPay\Payment_Information {
		$method = new ReflectionMethod( WC_Payment_Gateway_WCPay::class, 'prepare_payment_information' );
		$method->setAccessible( true );

		return $method->invoke( $this->mock_wcpay_gateway, $order );
	}

	/**
	 * Payment method values posted to the card gateway.
	 *
	 * @return array
	 */
	public function provider_posted_payment_method(): array {
		return [
			'card gateway ID'          => [ 'woocommerce_payments' ],
			'express checkout type'    => [ 'card' ],
			'Apple Pay gateway ID'     => [ 'woocommerce_payments_apple_pay' ],
			'Google Pay gateway ID'    => [ 'woocommerce_payments_google_pay' ],
			'disabled redirect method' => [ 'woocommerce_payments_klarna' ],
			'disabled debit method'    => [ 'woocommerce_payments_sepa_debit' ],
			'offline method'           => [ 'woocommerce_payments_multibanco' ],
			'unknown method'           => [ 'woocommerce_payments_nonesuch' ],
		];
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

	public function test_save_payment_method_to_platform_for_classic_checkout() {
		$order = new WC_Order();
		$order->set_props(
			[
				'currency'            => Currency_Code::UNITED_STATES_DOLLAR,
				'total'               => self::BILLING_ORDER_TOTAL,
				'created_via'         => 'checkout',
				'billing_email'       => self::CHECKOUT_EMAIL,
				'billing_first_name'  => 'Morgan',
				'billing_last_name'   => 'Lee',
				'billing_phone'       => '+12025550144',
				'billing_company'     => 'Example Billing',
				'shipping_first_name' => 'Cameron',
				'shipping_last_name'  => 'Wong',
				'shipping_phone'      => '+12025550153',
				'shipping_company'    => 'Example Shipping',
			]
		);
		$order->save();

		$gateway = $this->checkout_gateway( WC_Payments::get_order_service() );
		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$sent = [];
		$this->intercept_intent_response( Create_And_Confirm_Intention::class, $sent, WC_Helper_Intention::payment_intent_response() );

		require_once WCPAY_ABSPATH . 'includes/woopay-user/class-woopay-save-user.php';
		$save_user = new WooPay_Save_User();

		$original_post    = $_POST;
		$original_session = WC()->session;
		$original_cart    = WC()->cart;
		$shipping         = WC()->shipping();
		$packages         = $shipping->get_packages();
		$package_state    = new ReflectionProperty( WC_Shipping::class, 'packages' );
		if ( PHP_VERSION_ID < 80100 ) {
			$package_state->setAccessible( true );
		}
		$saves_before = did_action( 'woocommerce_payments_save_user_in_woopay' );

		try {
			$_POST['save_user_in_woopay']     = 'true';
			$_POST['woopay_user_phone_field'] = [ 'full' => self::WOOPAY_PHONE ];
			$_POST['woopay_source_url']       = self::WOOPAY_SOURCE_URL;
			$_POST['woopay_viewport']         = self::WOOPAY_VIEWPORT;

			WC()->session = clone $original_session;
			WC()->session->__unset( WooPay_Session::WOOPAY_SESSION_KEY );
			WC()->cart = new WC_Cart();
			$save_user->init_hooks();

			$result = $gateway->process_payment( $order->get_id() );
		} finally {
			remove_action( 'wp_enqueue_scripts', [ $save_user, 'register_checkout_page_scripts' ] );
			remove_filter( 'wcpay_metadata_from_order', [ $save_user, 'maybe_add_userdata_to_metadata' ] );
			remove_action( 'woocommerce_payment_complete', [ $save_user, 'maybe_clear_session_key' ] );
			$_POST        = $original_post;
			WC()->session = $original_session;
			WC()->cart    = $original_cart;
			$package_state->setValue( $shipping, $packages );
		}

		$this->assertSame( 1, did_action( 'woocommerce_payments_save_user_in_woopay' ) - $saves_before );
		$this->assertSame( 'true', $sent[0]['save_payment_method_to_platform'] ?? null );
		$this->assertSame( 'success', $result['result'] ?? null );
		$this->assertSame( $order->get_id(), $sent[0]['metadata']['order_id'] ?? null );

		$expected_enrollment = [
			'platform_checkout_is_blocks'            => false,
			'platform_checkout_phone'                => '+12025550129',
			'platform_checkout_primary_company'      => 'Example Billing',
			'platform_checkout_primary_first_name'   => 'Morgan',
			'platform_checkout_primary_last_name'    => 'Lee',
			'platform_checkout_primary_phone'        => '+12025550144',
			'platform_checkout_secondary_company'    => 'Example Shipping',
			'platform_checkout_secondary_first_name' => 'Cameron',
			'platform_checkout_secondary_last_name'  => 'Wong',
			'platform_checkout_secondary_phone'      => '+12025550153',
			'platform_checkout_source_url'           => 'https://store.example.org/checkout/',
			'platform_checkout_viewport'             => '1365x768',
		];
		$enrollment          = array_intersect_key( $sent[0]['metadata'] ?? [], $expected_enrollment );
		ksort( $enrollment );
		$this->assertSame( $expected_enrollment, $enrollment );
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

	/**
	 * Build a checkout gateway with the real card definition.
	 *
	 * @param WC_Payments_Order_Service $order_service Order service for this fixture.
	 * @return WC_Payment_Gateway_WCPay
	 */
	private function checkout_gateway( WC_Payments_Order_Service $order_service ): WC_Payment_Gateway_WCPay {
		$card = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );
		return new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$card,
			[ Payment_Method::CARD => $card ],
			$order_service,
			$this->mock_dpps,
			WC_Payments::get_localization_service(),
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$this->mock_rate_limiter
		);
	}

	/**
	 * Create a checkout order with the billing details sent when reusing a card.
	 *
	 * @param int $customer_id Shopper the order belongs to.
	 * @return WC_Order
	 */
	private function create_billing_order( int $customer_id, string $total = self::BILLING_ORDER_TOTAL ): WC_Order {
		$order = new WC_Order();
		$order->set_customer_id( $customer_id );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( $total );
		$order->set_billing_email( self::CHECKOUT_EMAIL );
		$order->set_billing_address_1( self::BILLING_STREET );
		$order->set_billing_city( self::BILLING_CITY );
		$order->set_billing_postcode( self::BILLING_POSTCODE );
		$order->set_billing_state( self::BILLING_STATE );
		$order->set_billing_country( Country_Code::UNITED_STATES );
		$order->save();
		return $order;
	}

	/**
	 * Capture each checkout request at the HTTP boundary and return a processor reply.
	 *
	 * @param class-string<Create_And_Confirm_Intention|Create_And_Confirm_Setup_Intention> $request_class   Request class to intercept.
	 * @param array                                                                     $sent            JSON body from each send.
	 * @param array                                                                     $intent          Synthetic processor response.
	 * @param bool                                                                      $missing_customer Whether the first send returns a missing-customer error.
	 */
	private function intercept_intent_response( string $request_class, array &$sent, array $intent, bool $missing_customer = false ): void {
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->expects( $this->exactly( $missing_customer ? 2 : 1 ) )
			->method( 'remote_request' )
			->willReturnCallback(
				static function ( $request, $body ) use ( &$sent, $intent, $missing_customer ): array {
					$params = json_decode( $body, true );
					$sent[] = $params;
					if ( $missing_customer && 1 === count( $sent ) ) {
						return [
							'response' => [ 'code' => 400 ],
							'headers'  => [ 'content-type' => 'application/json' ],
							'body'     => wp_json_encode(
								[
									'code'    => 'resource_missing',
									'message' => "No such customer: '" . self::CUSTOMER_ID . "'",
								]
							),
						];
					}
					$intent['metadata'] = ( $params['metadata'] ?? [] ) + $intent['metadata'];
					return [
						'response' => [ 'code' => 200 ],
						'headers'  => [ 'content-type' => 'application/json' ],
						'body'     => wp_json_encode( $intent ),
					];
				}
			);
		$api_client = new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() );
		add_filter(
			'wcpay_create_request',
			static function ( $request, $created_class ) use ( $request_class, $api_client, $http ) {
				if ( $request_class === $created_class ) {
					return new $request_class( $api_client, $http );
				}
				return $request;
			},
			10,
			2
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

	public function test_customer_update_runs_in_a_job_after_checkout() {
		// Test mode, so the mode the job gets is not the handler's default.
		WC_Payments::mode()->test();
		$shopper = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$order   = $this->create_billing_order( $shopper->ID );
		$order->set_billing_first_name( 'Test' );
		$order->set_billing_last_name( 'Shopper' );
		$order->save();

		$customer_id = self::CUSTOMER_ID;
		$updates     = [];
		$job         = $this->capture_customer_update_job();
		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->with( $shopper->ID )
			->willReturnCallback(
				static function () use ( &$customer_id ) {
					return $customer_id;
				}
			);
		$this->mock_customer_service
			->method( 'update_customer_for_user' )
			->willReturnCallback(
				static function ( $id, $user, array $billing ) use ( &$updates ) {
					$updates[] = [ $id, $billing ];
					return $id;
				}
			);

		$sent = [];
		$this->intercept_intent_response( Create_And_Confirm_Intention::class, $sent, WC_Helper_Intention::payment_intent_response() );
		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, Payment_Method::CARD ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

		$this->mock_order_service->expects( $this->once() )->method( 'set_customer_id_for_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'set_payment_method_id_for_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'attach_intent_info_to_order' );
		$this->mock_order_service->expects( $this->once() )->method( 'update_order_status_from_intent' );

		$this->exercise_with_isolated_shutdown(
			function () use ( $payment_information, &$customer_id, &$updates, &$sent, $job ) {
				$result = $this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

				$this->assertSame( 'success', $result['result'] );
				$this->assertCount( 0, $updates );
				$this->assertSame( 'cus_mock', $sent[0]['customer'] );
				// Queued only once checkout is done, after any missing-customer recovery.
				$this->assertSame( 0, $job->calls, 'The customer update was queued before checkout finished.' );

				$customer_id = self::REPLACEMENT_CUSTOMER_ID;
			}
		);

		// Nothing waits for the update on `shutdown`: the response would end only after it.
		$this->assertCount( 0, $updates );
		$this->assertSame(
			[
				'order_id'     => $order->get_id(),
				'customer_id'  => 'cus_new',
				'user_id'      => $shopper->ID,
				'is_test_mode' => true,
			],
			$job->args
		);

		$this->run_customer_update_job( $job );

		$this->assertCount( 1, $updates );
		[ $updated_id, $billing ] = $updates[0];
		$this->assertSame( 'cus_new', $updated_id );
		$this->assertSame( 'Test Shopper', $billing['name'] );
		$this->assertSame( 'Name: Test Shopper, Username: ' . $shopper->user_login, $billing['description'] );
		$this->assertSame( 'checkout@example.org', $billing['email'] );
		$this->assertSame(
			[
				'line1'       => '10 Test Street',
				'line2'       => '',
				'postal_code' => '12207',
				'city'        => 'Albany',
				'state'       => 'NY',
				'country'     => 'US',
			],
			$billing['address']
		);
	}

	public function test_woopay_customer_update_runs_on_shutdown() {
		$shopper = self::factory()->user->create_and_get(
			[
				'role'       => 'customer',
				'user_email' => self::WOOPAY_SHOPPER_EMAIL,
			]
		);
		$order   = $this->create_billing_order( $shopper->ID );

		$updates = [];
		$job     = $this->capture_customer_update_job();
		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( self::CUSTOMER_ID );
		// Record the update as the API client sends it: after the `wcpay_api_request_params` filter.
		$this->mock_customer_service->method( 'update_customer_for_user' )->willReturnCallback(
			static function ( $customer_id, $user, array $billing ) use ( &$updates ) {
				$params    = apply_filters( 'wcpay_api_request_params', $billing, 'customers/' . $customer_id, 'POST' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
				$updates[] = [ $customer_id, $params['email'] ];
				return $customer_id;
			}
		);
		$manage = new ReflectionMethod( WC_Payment_Gateway_WCPay::class, 'manage_customer_details_for_order' );
		$manage->setAccessible( true );

		$this->exercise_with_isolated_shutdown(
			function () use ( $manage, $order, &$updates ) {
				$manage->invoke( $this->mock_wcpay_gateway, $order, [ 'is_woopay' => true ] );

				$this->assertSame( [], $updates );
			}
		);

		// WooPay sends the email of the order's user, not the one entered at checkout.
		$this->assertSame( [ [ 'cus_mock', 'woopay-shopper@example.org' ] ], $updates );
		$this->assertSame( 0, $job->calls );
	}

	public function test_redirect_payment_queues_the_customer_update() {
		WC_Payments::mode()->live();
		$shopper = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$order   = $this->create_billing_order( $shopper->ID );

		$updates = [];
		$job     = $this->capture_customer_update_job();
		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->with( $shopper->ID )->willReturn( self::CUSTOMER_ID );
		$this->mock_customer_service->method( 'update_customer_for_user' )->willReturnCallback(
			static function ( $customer_id ) use ( &$updates ) {
				$updates[] = $customer_id;
				return $customer_id;
			}
		);
		$this->mock_wcpay_request( Get_Intention::class, 1, self::REDIRECT_INTENT_ID )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'metadata' => [ 'order_id' => (string) $order->get_id() ] ] ) );

		$this->exercise_with_isolated_shutdown(
			function () use ( $order ) {
				$this->mock_wcpay_gateway->process_redirect_payment( $order, self::REDIRECT_INTENT_ID, false );
			}
		);

		$this->assertSame( [], $updates );
		$this->assertSame(
			[
				'order_id'     => $order->get_id(),
				'customer_id'  => 'cus_mock',
				'user_id'      => $shopper->ID,
				'is_test_mode' => false,
			],
			$job->args
		);
	}

	public function test_customer_update_job_updates_a_guest_customer_as_a_guest() {
		WC_Payments::mode()->live();
		$admin = self::factory()->user->create_and_get( [ 'role' => 'administrator' ] );
		$order = $this->create_billing_order( 0 );
		// The job runner can carry a logged-in user's cookies.
		wp_set_current_user( $admin->ID );

		$updates = [];
		$this->mock_customer_service->expects( $this->never() )->method( 'get_customer_id_by_user_id' );
		$this->mock_customer_service->method( 'update_customer_for_user' )->willReturnCallback(
			static function ( $customer_id, $user, array $billing ) use ( &$updates ) {
				$updates[] = [ $customer_id, $billing['description'] ];
				return $customer_id;
			}
		);

		$this->mock_wcpay_gateway->update_customer_from_order( $order->get_id(), 'cus_guest', 0, false );

		$this->assertSame( [ [ 'cus_guest', 'Name:  , Guest' ] ], $updates );
	}

	public function test_customer_update_job_skips_when_the_store_changed_modes() {
		$shopper     = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$order       = $this->create_billing_order( $shopper->ID );
		$guest_order = $this->create_billing_order( 0 );
		WC_Payments::mode()->live();

		$updated = [];
		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( 'cus_live' );
		$this->mock_customer_service->method( 'update_customer_for_user' )->willReturnCallback(
			static function ( $customer_id ) use ( &$updated ) {
				$updated[] = $customer_id;
				return $customer_id;
			}
		);

		$this->mock_wcpay_gateway->update_customer_from_order( $order->get_id(), 'cus_test', $shopper->ID, true );
		// A guest has no user to check, so only the mode check skips this one.
		$this->mock_wcpay_gateway->update_customer_from_order( $guest_order->get_id(), 'cus_test_guest', 0, true );
		$this->mock_wcpay_gateway->update_customer_from_order( $order->get_id(), 'cus_live', $shopper->ID, false );

		$this->assertSame( [ 'cus_live' ], $updated );
	}

	public function test_customer_update_job_skips_a_deleted_order() {
		WC_Payments::mode()->live();
		$shopper  = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$deleted  = $this->create_billing_order( $shopper->ID );
		$order_id = $deleted->get_id();
		$deleted->delete( true );

		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( self::CUSTOMER_ID );
		$this->mock_customer_service->expects( $this->never() )->method( 'update_customer_for_user' );

		$this->mock_wcpay_gateway->update_customer_from_order( $order_id, self::CUSTOMER_ID, $shopper->ID, false );
	}

	/**
	 * @dataProvider invalid_customer_id_provider
	 */
	public function test_customer_update_job_ignores_an_invalid_customer_id( $customer_id ) {
		WC_Payments::mode()->live();
		// A guest's job skips the user check, so only the customer ID check can stop it.
		$order = $this->create_billing_order( 0 );

		$this->mock_customer_service->expects( $this->never() )->method( 'update_customer_for_user' );

		$this->mock_wcpay_gateway->update_customer_from_order( $order->get_id(), $customer_id, 0, false );
	}

	public function invalid_customer_id_provider(): array {
		return [
			'empty string' => [ '' ],
			'null'         => [ null ],
		];
	}

	public function test_customer_update_job_skips_a_customer_the_user_no_longer_uses() {
		WC_Payments::mode()->live();
		$shopper = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$order   = $this->create_billing_order( $shopper->ID );

		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->with( $shopper->ID )->willReturn( self::REPLACEMENT_CUSTOMER_ID );
		$this->mock_customer_service->expects( $this->never() )->method( 'update_customer_for_user' );

		$this->mock_wcpay_gateway->update_customer_from_order( $order->get_id(), self::CUSTOMER_ID, $shopper->ID, false );
	}

	public function test_customer_update_job_never_recreates_a_missing_customer() {
		WC_Payments::mode()->live();
		$shopper     = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		$user_order  = $this->create_billing_order( $shopper->ID );
		$guest_order = $this->create_billing_order( 0 );
		update_user_option( $shopper->ID, WC_Payments_Customer_Service::WCPAY_LIVE_CUSTOMER_ID_OPTION, self::CUSTOMER_ID );
		WC()->session->set( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY, null );

		$api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->setMethods( [ 'update_customer', 'create_customer' ] )
			->getMock();
		$api_client->expects( $this->exactly( 2 ) )
			->method( 'update_customer' )
			->willThrowException( new API_Exception( 'No such customer', 'resource_missing', 400 ) );
		$api_client->expects( $this->never() )->method( 'create_customer' );
		$customer_service = new WC_Payments_Customer_Service(
			$api_client,
			$this->mock_wcpay_account,
			$this->createMock( WC_Payments_Session_Service::class ),
			$this->mock_order_service
		);

		$property = new ReflectionProperty( WC_Payment_Gateway_WCPay::class, 'customer_service' );
		$property->setAccessible( true );
		$property->setValue( $this->mock_wcpay_gateway, $customer_service );

		$this->mock_wcpay_gateway->update_customer_from_order( $user_order->get_id(), self::CUSTOMER_ID, $shopper->ID, false );
		$this->mock_wcpay_gateway->update_customer_from_order( $guest_order->get_id(), 'cus_guest', 0, false );

		$this->assertSame( 'cus_mock', get_user_option( WC_Payments_Customer_Service::WCPAY_LIVE_CUSTOMER_ID_OPTION, $shopper->ID ) );
		$this->assertNull( WC()->session->get( WC_Payments_Customer_Service::CUSTOMER_ID_SESSION_KEY ) );
	}

	/**
	 * Record the customer-update job a checkout queues.
	 *
	 * @return stdClass `calls` (how many were queued) and `args` (the last one's arguments).
	 */
	private function capture_customer_update_job(): stdClass {
		$job = (object) [
			'calls' => 0,
			'args'  => [],
		];
		$this->mock_action_scheduler_service
			->method( 'schedule_job' )
			->willReturnCallback(
				static function ( $timestamp, $hook, $args ) use ( $job ) {
					if ( 'wcpay_update_customer_from_order' === $hook ) {
						++$job->calls;
						$job->args = $args;
					}
				}
			);
		return $job;
	}

	/**
	 * Run a queued customer-update job the way Action Scheduler does: through the gateway's registered hook.
	 *
	 * @param stdClass $job The job, from capture_customer_update_job().
	 */
	private function run_customer_update_job( stdClass $job ): void {
		$this->assertSame( 1, $job->calls, 'Checkout queued no customer update.' );
		remove_all_actions( 'wcpay_update_customer_from_order' );
		// The mock's payment method has no ID, and only the main gateway registers the job's hook.
		$this->mock_wcpay_gateway->id = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$this->mock_wcpay_gateway->init_hooks();
		do_action_ref_array( 'wcpay_update_customer_from_order', array_values( $job->args ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
	}

	/**
	 * Exercise checkout, then dispatch only the shutdown actions it registered.
	 *
	 * @param callable $exercise Checkout and assertions that must run before shutdown.
	 */
	private function exercise_with_isolated_shutdown( callable $exercise ): void {
		global $wp_filter, $wp_actions;

		$previous_shutdown = $wp_filter['shutdown'] ?? null;
		$previous_count    = $wp_actions['shutdown'] ?? null;
		unset( $wp_filter['shutdown'] );
		try {
			$exercise();
			do_action( 'shutdown' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		} finally {
			unset( $wp_filter['shutdown'], $wp_actions['shutdown'] );
			// Restore only the isolated hook and counter for the next test.
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( null !== $previous_shutdown ) {
				$wp_filter['shutdown'] = $previous_shutdown;
			}
			if ( null !== $previous_count ) {
				$wp_actions['shutdown'] = $previous_count;
			}
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	/**
	 * Test that a missing customer error triggers recovery: recreate customer and retry.
	 */
	public function test_missing_customer_recovery_recreates_and_retries() {
		$order = $this->create_mock_order();
		$order->method( 'get_currency' )->willReturn( Currency_Code::POUND_STERLING );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'recreate_customer_for_user' )
			->willReturn( self::REPLACEMENT_CUSTOMER_ID );

		$sent = [];
		$this->intercept_intent_response(
			Create_And_Confirm_Intention::class,
			$sent,
			WC_Helper_Intention::payment_intent_response(
				[
					'customer' => self::REPLACEMENT_CUSTOMER_ID,
					'currency' => 'gbp',
				]
			),
			true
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

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, Payment_Method::CARD ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$result              = $this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'cus_mock', $sent[0]['customer'] );
		$this->assertSame( 'cus_new', $sent[1]['customer'] );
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
		$shopper = wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
		$order   = $this->create_mock_order( 0 );
		$order->method( 'get_customer_id' )->willReturn( $shopper->ID );
		$order->method( 'get_currency' )->willReturn( Currency_Code::UNITED_STATES_DOLLAR );
		$order->method( 'get_payment_tokens' )->willReturn( [] );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( self::CUSTOMER_ID );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'recreate_customer_for_user' )
			->willReturn( self::REPLACEMENT_CUSTOMER_ID );

		$sent = [];
		$this->intercept_intent_response(
			Create_And_Confirm_Setup_Intention::class,
			$sent,
			[
				'id'             => 'seti_mock',
				'created'        => 1653073538,
				'customer'       => self::REPLACEMENT_CUSTOMER_ID,
				'payment_method' => 'pm_mock',
				'status'         => Intent_Status::SUCCEEDED,
				'client_secret'  => 'seti_mock_secret_mock',
				'metadata'       => [ 'subscription_payment' => 'no' ],
			],
			true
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
			->with( 'pm_mock', $shopper )
			->willReturn( WC_Helper_Token::create_token( 'pm_mock' ) );

		$payment_information = WCPay\Payment_Information::from_payment_request( $_POST, $order, null, null, null, Payment_Method::CARD ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$payment_information->must_save_payment_method_to_store();
		$result = $this->mock_wcpay_gateway->process_payment_for_order( null, $payment_information );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'cus_mock', $sent[0]['customer'] );
		$this->assertSame( 'cus_new', $sent[1]['customer'] );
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
	 * Returns the captured warnings that name a posted value, as the mismatch log JSON-encodes it.
	 *
	 * @param ArrayObject $logged Captured log entries.
	 * @param string      $posted The posted value.
	 * @return array
	 */
	private function filter_warnings_naming( ArrayObject $logged, string $posted ): array {
		return array_values(
			array_filter(
				$logged->getArrayCopy(),
				function ( $entry ) use ( $posted ) {
					return 'warning' === $entry['level'] && false !== strpos( $entry['message'], wp_json_encode( $posted ) );
				}
			)
		);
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
