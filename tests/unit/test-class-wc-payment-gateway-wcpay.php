<?php
/**
 * Class WC_Payment_Gateway_WCPay_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Cancel_Intention;
use WCPay\Core\Server\Request\Capture_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Core\Server\Request\Get_Setup_Intention;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Initiated_By;
use WCPay\Constants\Payment_Method;
use WCPay\Constants\Payment_Type;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Exceptions\Amount_Too_Small_Exception;
use WCPay\Exceptions\API_Exception;
use WCPay\Exceptions\Invalid_Address_Exception;
use WCPay\Exceptions\Process_Payment_Exception;
use WCPay\Fraud_Prevention\Fraud_Prevention_Service;
use WCPay\Internal\Logger as InternalLogger;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\Level3Service;
use WCPay\Internal\Service\OrderService;
use WCPay\Payment_Information;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\Payment_Methods\WC_Helper_Site_Currency;
use WCPay\WooPay\WooPay_Session;
use WCPay\WooPay\WooPay_Utilities;
use WCPay\Session_Rate_Limiter;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;

// Need to use WC_Mock_Data_Store.
require_once __DIR__ . '/helpers/class-wc-mock-wc-data-store.php';

/**
 * WC_Payment_Gateway_WCPay unit tests.
 */
class WC_Payment_Gateway_WCPay_Test extends WCPAY_UnitTestCase {
	const REDIRECT_ORDER_TOTAL       = '50.00';
	const REDIRECT_ORDER_CUSTOMER_ID = 1;

	const NO_REQUIREMENTS      = false;
	const PENDING_REQUIREMENTS = true;

	/**
	 * The intent of a WooPayments attempt on an order another gateway took over.
	 */
	const EARLIER_ATTEMPT_INTENT_ID = 'pi_earlier_attempt';

	/**
	 * The intent saved as the order's transaction ID.
	 */
	const ORDER_PAYMENT_INTENT_ID = 'pi_order_payment';

	/**
	 * When another gateway took the order over.
	 */
	const PAYMENT_DETAILS_REMOVED_AT = 1700000000;

	/**
	 * The intent of a declined card retry, which the API error carries.
	 */
	const DECLINED_RETRY_INTENT_ID = 'pi_declined_retry';

	/**
	 * The Link payment method of an earlier attempt.
	 */
	const EARLIER_ATTEMPT_PAYMENT_METHOD_ID = 'pm_earlier_link';

	/**
	 * An express checkout confirmation token.
	 */
	const CONFIRMATION_TOKEN = 'ctoken_express_retry';

	/**
	 * System under test.
	 *
	 * The card gateway is predominantly used for testing compared to other gateways,
	 * therefore it is assigned its own variable.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $card_gateway;

	/**
	 * Real gateways requested by the current test, keyed by payment method ID.
	 *
	 * @var WC_Payment_Gateway_WCPay[]
	 */
	private $gateways;

	/**
	 * Arrays of payment methods.
	 *
	 * Useful when testing operations involving multiple payment methods.
	 *
	 * @var WCPay\Payment_Methods\UPE_Payment_Method[]
	 */
	private $payment_methods;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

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
	 * Mock WC_Payments_Action_Scheduler_Service.
	 *
	 * @var WC_Payments_Action_Scheduler_Service|MockObject
	 */
	private $mock_action_scheduler_service;

	/**
	 * WC_Payments_Account instance.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * Session_Rate_Limiter instance.
	 *
	 * @var Session_Rate_Limiter|MockObject
	 */
	private $mock_rate_limiter;

	/**
	 * UPE_Payment_Method instance.
	 *
	 * @var UPE_Payment_Method|MockObject
	 */
	private $mock_payment_method;

	/**
	 * WC_Payments_Order_Service instance.
	 *
	 * @var WC_Payments_Order_Service
	 */
	private $order_service;

	/**
	 * WooPay_Utilities instance.
	 *
	 * @var WooPay_Utilities
	 */
	private $woopay_utilities;

	/**
	 * Duplicate_Payment_Prevention_Service instance.
	 * @var Duplicate_Payment_Prevention_Service|MockObject
	 */
	private $mock_dpps;

	/**
	 * WC_Payments_Localization_Service instance.
	 *
	 * @var WC_Payments_Localization_Service|MockObject
	 */
	private $mock_localization_service;

	/**
	 * Mock Fraud Service.
	 *
	 * @var WC_Payments_Fraud_Service|MockObject
	 */
	private $mock_fraud_service;

		/**
		 * Mock Duplicates Detection Service.
		 *
		 * @var Duplicates_Detection_Service
		 */
	private $mock_duplicates_detection_service;

	/**
	 * Backup of WC locale data
	 *
	 * @var array
	 */
	private $locale_backup;


	/**
	 * Backup of $wp->query_vars
	 *
	 * @var array
	 */
	private $wp_query_vars_backup;

	/**
	 * Session customer's billing country before a test changed it, or null when unchanged.
	 *
	 * @var string|null
	 */
	private $original_customer_billing_country = null;

	/**
	 * Backup of $wp_query->query_vars
	 *
	 * @var array
	 */
	private $wp_query_query_vars_backup;

	/**
	 * Backup of the original payment_gateway_map
	 *
	 * @var array
	 */
	private $original_payment_gateway_map;

	/**
	 * Backup of the original payment_method_map
	 *
	 * @var array
	 */
	private $original_payment_method_map;

	/**
	 * Request globals before the test arranges HTTP input.
	 *
	 * @var array
	 */
	private $original_request_globals;

	/**
	 * Cart before a payment-method availability test arranges an amount.
	 *
	 * @var WC_Cart|null
	 */
	private $original_checkout_cart;

	/**
	 * WooCommerce notices before this test.
	 *
	 * @var array|null
	 */
	private $original_notices;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->original_request_globals = [ $_GET, $_POST, $_REQUEST, $_SERVER ];
		$this->original_notices         = WC()->session->get( 'wc_notices' );
		WC()->session->set( 'wc_notices', null );
		update_option( 'woocommerce_store_postcode', '94110' );
		update_option( 'woocommerce_woocommerce_payments_settings', [ 'saved_cards' => 'yes' ] );

		$this->reset_payment_method_registry();

		$this->original_payment_gateway_map = $this->get_payment_gateway_map();
		$this->original_payment_method_map  = $this->get_payment_method_map();

		$this->mock_api_client = $this
			->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->setMethods(
				[
					'is_server_connected',
					'get_blog_id',
					'get_payment_method',
					'get_timeline',
					'get_latest_fraud_ruleset',
				]
			)
			->getMock();
		$this->mock_api_client->expects( $this->any() )->method( 'is_server_connected' )->willReturn( true );
		$this->mock_api_client->expects( $this->any() )->method( 'get_blog_id' )->willReturn( 1234567 );

		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );

		// Mock the main class's cache service.
		$this->_cache     = WC_Payments::get_database_cache();
		$this->mock_cache = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );

		$this->mock_customer_service = $this->createMock( WC_Payments_Customer_Service::class );

		$this->mock_token_service = $this->createMock( WC_Payments_Token_Service::class );

		$this->mock_action_scheduler_service = $this->createMock( WC_Payments_Action_Scheduler_Service::class );

		$this->mock_rate_limiter = $this->createMock( Session_Rate_Limiter::class );

		$this->order_service = new WC_Payments_Order_Service( $this->mock_api_client );

		$this->mock_dpps = $this->createMock( Duplicate_Payment_Prevention_Service::class );

		$this->mock_localization_service = $this->createMock( WC_Payments_Localization_Service::class );
		$this->mock_localization_service->expects( $this->any() )
			->method( 'get_country_locale_data' )
			->willReturn(
				[
					'currency_code' => 'usd',
				]
			);
		$this->mock_fraud_service                = $this->createMock( WC_Payments_Fraud_Service::class );
		$this->mock_duplicates_detection_service = $this->createMock( Duplicates_Detection_Service::class );

		$this->mock_payment_method = $this->getMockBuilder( UPE_Payment_Method::class )
			->setConstructorArgs( [ $this->mock_token_service, \WCPay\PaymentMethods\Configs\Definitions\CardDefinition::class ] )
			->setMethods( [ 'is_subscription_item_in_cart' ] )
			->getMock();

		$this->init_payment_methods();
		$this->gateways     = [];
		$this->card_gateway = $this->get_gateway( Payment_Method::CARD );

		// Replace the main class's gateway for testing purposes.
		$this->_gateway = WC_Payments::get_gateway();
		WC_Payments::set_gateway( $this->card_gateway );

		$this->woopay_utilities = new WooPay_Utilities();

		// Mock the level3 service to always return an empty array.
		$mock_level3_service = $this->createMock( Level3Service::class );
		$mock_level3_service->expects( $this->any() )
			->method( 'get_data_from_order' )
			->willReturn( [] );
		wcpay_get_test_container()->replace( Level3Service::class, $mock_level3_service );

		// Mock the order service to always return an empty array for meta.
		$mock_order_service = $this->createMock( OrderService::class );
		$mock_order_service->expects( $this->any() )
			->method( 'get_payment_metadata' )
			->willReturn( [] );
		wcpay_get_test_container()->replace( OrderService::class, $mock_order_service );

		$this->locale_backup = WC()->countries->get_country_locale();

		global $wp;
		global $wp_query;
		$this->wp_query_vars_backup       = $wp->query_vars;
		$this->wp_query_query_vars_backup = $wp_query->query_vars;
	}

	/**
	 * Post-test teardown
	 */
	public function tear_down() {
		WC_Payments::get_action_scheduler_service()->reset_scheduled_in_request();
		parent::tear_down();

		// Restore the cache service in the main class.
		WC_Payments::set_database_cache( $this->_cache );

		// Some tests stand in for a request WooPay signed.
		remove_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		// Restore the gateway in the main class.
		WC_Payments::set_gateway( $this->_gateway );

		// Restore the fraud prevention service that some tests replace with a mock.
		Fraud_Prevention_Service::set_instance( null );

		// Restore the original payment gateway map to prevent test pollution.
		$this->set_payment_gateway_map( $this->original_payment_gateway_map );

		// Restore the original payment method map to prevent test pollution.
		$this->set_payment_method_map( $this->original_payment_method_map );

		[ $_GET, $_POST, $_REQUEST, $_SERVER ] = $this->original_request_globals;

		wcpay_get_test_container()->reset_all_replacements();
		WC()->session->set( 'wc_notices', $this->original_notices );
		if ( null !== $this->original_checkout_cart ) {
			WC()->cart                    = $this->original_checkout_cart;
			$this->original_checkout_cart = null;
		}
		WC()->countries->locale = $this->locale_backup;

		global $wp;
		global $wp_query;
		$wp->query_vars       = $this->wp_query_vars_backup;
		$wp_query->query_vars = $this->wp_query_query_vars_backup;

		if ( null !== $this->original_customer_billing_country ) {
			WC()->customer->set_billing_country( $this->original_customer_billing_country );
			$this->original_customer_billing_country = null;
		}
	}

	public function test_process_redirect_payment_intent_processing() {
		$order               = WC_Helper_Order::create_order();
		$order_id            = $order->get_id();
		$save_payment_method = false;
		wp_get_current_user();
		$intent_status     = Intent_Status::PROCESSING;
		$intent_metadata   = [ 'order_id' => (string) $order_id ];
		$charge_id         = 'ch_mock';
		$customer_id       = 'cus_mock';
		$intent_id         = 'pi_mock';
		$payment_method_id = 'pm_mock';

		// Supply the order with the intent id so that it can be retrieved during the redirect payment processing.
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status'   => $intent_status,
				'metadata' => $intent_metadata,
			]
		);

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->returnValue( $payment_intent ) );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( $customer_id ) );

		$this->card_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		$result_order = wc_get_order( $order_id );
		$note         = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];

		$this->assertStringContainsString( 'authorized', $note->content );
		$this->assertEquals( $intent_id, $result_order->get_meta( '_intent_id', true ) );
		$this->assertEquals( $charge_id, $result_order->get_meta( '_charge_id', true ) );
		$this->assertEquals( $intent_status, $result_order->get_meta( '_intention_status', true ) );
		$this->assertEquals( $payment_method_id, $result_order->get_meta( '_payment_method_id', true ) );
		$this->assertEquals( $customer_id, $result_order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( Order_Status::ON_HOLD, $result_order->get_status() );
	}

	public function test_maybe_process_upe_redirect_ignores_create_account_form_post() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', 'pi_mock' );
		$order->save();

		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		set_query_var( 'order-received', $order->get_id() );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		// The block checkout "Create Account" form POSTs back to the very URL the shopper was
		// returned to, so the query string still carries a valid redirect return: everything
		// below would be processed if this were a GET. The request-method gate is the only
		// thing that may stop it.
		$_GET['wc_payment_method']            = 'woocommerce_payments';
		$_GET['_wpnonce']                     = wp_create_nonce( 'wcpay_process_redirect_order_nonce_' . $order->get_id() );
		$_GET['payment_intent']               = 'pi_mock';
		$_GET['payment_intent_client_secret'] = 'pi_mock_secret';
		$_GET['key']                          = $order->get_order_key();

		// ...but submitted by the form, which posts its own nonce.
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['create-account']   = '1';
		$_POST['_wpnonce']         = wp_create_nonce( 'wc_create_account' );
		$_REQUEST['_wpnonce']      = $_POST['_wpnonce'];

		$this->card_gateway->maybe_process_upe_redirect();

		// The POST is not a return: the order is left untouched, and there's no fatal
		// "the link you followed has expired" nonce die.
		$this->assertSame( Order_Status::PENDING, wc_get_order( $order->get_id() )->get_status() );

		remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_GET['wc_payment_method'],
			$_GET['_wpnonce'],
			$_GET['payment_intent'],
			$_GET['payment_intent_client_secret'],
			$_GET['key'],
			$_POST['create-account']
		);
	}

	public function test_maybe_process_upe_redirect_does_not_fatal_on_stale_nonce() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', 'pi_mock' );
		$order->save();

		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		set_query_var( 'order-received', $order->get_id() );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		// An otherwise processable return, so the nonce is the only thing that may stop it.
		$_SERVER['REQUEST_METHOD']            = 'GET';
		$_GET['wc_payment_method']            = 'woocommerce_payments';
		$_GET['_wpnonce']                     = 'not-a-valid-nonce';
		$_GET['payment_intent']               = 'pi_mock';
		$_GET['payment_intent_client_secret'] = 'pi_mock_secret';
		$_GET['key']                          = $order->get_order_key();

		$this->card_gateway->maybe_process_upe_redirect();

		// A stale or refreshed return URL quietly no-ops rather than hard-dying.
		$this->assertSame( Order_Status::PENDING, wc_get_order( $order->get_id() )->get_status() );

		remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_GET['wc_payment_method'],
			$_GET['_wpnonce'],
			$_GET['payment_intent'],
			$_GET['payment_intent_client_secret'],
			$_GET['key']
		);
	}

	public function test_maybe_process_upe_redirect_ignores_setup_intent_not_attached_to_zero_amount_order() {
		$order = WC_Helper_Order::create_order();
		$order->set_total( 0 );
		$order->save();

		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		set_query_var( 'order-received', $order->get_id() );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		// An otherwise processable return, so the unattached intent is the only thing that may stop it.
		$_SERVER['REQUEST_METHOD']          = 'GET';
		$_GET['wc_payment_method']          = 'woocommerce_payments';
		$_GET['_wpnonce']                   = wp_create_nonce( 'wcpay_process_redirect_order_nonce_' . $order->get_id() );
		$_GET['setup_intent']               = 'seti_mock';
		$_GET['setup_intent_client_secret'] = 'seti_mock_secret';
		$_GET['key']                        = $order->get_order_key();

		$this->mock_wcpay_request( Get_Setup_Intention::class, 0 );

		$this->card_gateway->maybe_process_upe_redirect();

		$this->assertSame( Order_Status::PENDING, wc_get_order( $order->get_id() )->get_status() );

		remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_GET['wc_payment_method'],
			$_GET['_wpnonce'],
			$_GET['setup_intent'],
			$_GET['setup_intent_client_secret'],
			$_GET['key']
		);
	}

	public function test_maybe_process_upe_redirect_ignores_previous_nonce_format() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', 'pi_mock' );
		$order->save();

		global $wp;
		$wp->query_vars['order-received'] = $order->get_id();
		set_query_var( 'order-received', $order->get_id() );
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		// An otherwise processable return, so the nonce is the only thing that may stop it.
		$_SERVER['REQUEST_METHOD']            = 'GET';
		$_GET['wc_payment_method']            = 'woocommerce_payments';
		$_GET['_wpnonce']                     = wp_create_nonce( 'wcpay_process_redirect_order_nonce' );
		$_GET['payment_intent']               = 'pi_mock';
		$_GET['payment_intent_client_secret'] = 'pi_mock_secret';
		$_GET['key']                          = $order->get_order_key();

		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->card_gateway->maybe_process_upe_redirect();

		$this->assertSame( Order_Status::PENDING, wc_get_order( $order->get_id() )->get_status() );

		remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
		unset(
			$_SERVER['REQUEST_METHOD'],
			$_GET['wc_payment_method'],
			$_GET['_wpnonce'],
			$_GET['payment_intent'],
			$_GET['payment_intent_client_secret'],
			$_GET['key']
		);
	}

	public function test_process_redirect_payment_intent_succeded() {
		$order = WC_Helper_Order::create_order();

		$order_id            = $order->get_id();
		$save_payment_method = false;
		wp_get_current_user();
		$intent_status     = Intent_Status::SUCCEEDED;
		$intent_metadata   = [ 'order_id' => (string) $order_id ];
		$charge_id         = 'ch_mock';
		$customer_id       = 'cus_mock';
		$intent_id         = 'pi_mock';
		$payment_method_id = 'pm_mock';

		// Supply the order with the intent id so that it can be retrieved during the redirect payment processing.
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status'   => $intent_status,
				'metadata' => $intent_metadata,
			]
		);

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $payment_intent );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( $customer_id ) );

		$this->card_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		$result_order = wc_get_order( $order_id );

		$this->assertEquals( $intent_id, $result_order->get_meta( '_intent_id', true ) );
		$this->assertEquals( $charge_id, $result_order->get_meta( '_charge_id', true ) );
		$this->assertEquals( $intent_status, $result_order->get_meta( '_intention_status', true ) );
		$this->assertEquals( $payment_method_id, $result_order->get_meta( '_payment_method_id', true ) );
		$this->assertEquals( $customer_id, $result_order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( Order_Status::PROCESSING, $result_order->get_status() );
	}

	/**
	 * Data provider for payment method title tests.
	 *
	 * @return array[] Test cases with payment_details, expected_title, and expected_gateway.
	 */
	public function payment_method_title_provider() {
		return [
			'Visa credit card'       => [
				'payment_details'  => [
					'type' => 'card',
					'card' => [
						'network' => 'visa',
						'funding' => 'credit',
					],
				],
				'expected_title'   => 'Visa credit card',
				'expected_gateway' => 'woocommerce_payments',
			],
			'Visa debit card'        => [
				'payment_details'  => [
					'type' => 'card',
					'card' => [
						'network' => 'visa',
						'funding' => 'debit',
					],
				],
				'expected_title'   => 'Visa debit card',
				'expected_gateway' => 'woocommerce_payments',
			],
			'Mastercard credit'      => [
				'payment_details'  => [
					'type' => 'card',
					'card' => [
						'network' => 'mastercard',
						'funding' => 'credit',
					],
				],
				'expected_title'   => 'Mastercard credit card',
				'expected_gateway' => 'woocommerce_payments',
			],
			'Bancontact'             => [
				'payment_details'  => [ 'type' => 'bancontact' ],
				'expected_title'   => 'Bancontact',
				'expected_gateway' => 'woocommerce_payments_bancontact',
			],
			'EPS'                    => [
				'payment_details'  => [ 'type' => 'eps' ],
				'expected_title'   => 'EPS',
				'expected_gateway' => 'woocommerce_payments_eps',
			],
			'Przelewy24 (P24)'       => [
				'payment_details'  => [ 'type' => 'p24' ],
				'expected_title'   => 'Przelewy24 (P24)',
				'expected_gateway' => 'woocommerce_payments_p24',
			],
			'iDEAL | Wero'           => [
				'payment_details'  => [ 'type' => 'ideal' ],
				'expected_title'   => 'iDEAL | Wero',
				'expected_gateway' => 'woocommerce_payments_ideal',
			],
			'SEPA Direct Debit'      => [
				'payment_details'  => [ 'type' => 'sepa_debit' ],
				'expected_title'   => 'SEPA Direct Debit',
				'expected_gateway' => 'woocommerce_payments_sepa_debit',
			],
			'BECS Direct Debit'      => [
				'payment_details'  => [ 'type' => 'au_becs_debit' ],
				'expected_title'   => 'BECS Direct Debit',
				'expected_gateway' => 'woocommerce_payments_au_becs_debit',
			],
			'GrabPay'                => [
				'payment_details'  => [ 'type' => 'grabpay' ],
				'expected_title'   => 'GrabPay',
				'expected_gateway' => 'woocommerce_payments_grabpay',
			],
			'Link'                   => [
				'payment_details'  => [ 'type' => 'link' ],
				'expected_title'   => 'Link',
				'expected_gateway' => 'woocommerce_payments',
			],
			'Link (via card wallet)' => [
				'payment_details'  => [
					'type' => 'card',
					'card' => [
						'wallet' => [
							'type' => 'link',
						],
					],
				],
				'expected_title'   => 'Link',
				'expected_gateway' => 'woocommerce_payments',
			],
		];
	}

	/**
	 * Test that payment methods set the correct title and gateway ID for orders.
	 *
	 * @dataProvider payment_method_title_provider
	 *
	 * @param array  $payment_details  The payment method details from Stripe.
	 * @param string $expected_title   The expected payment method title.
	 * @param string $expected_gateway The expected gateway ID.
	 */
	public function test_correct_payment_method_title_for_order( $payment_details, $expected_title, $expected_gateway ) {
		$order = WC_Helper_Order::create_order();

		$this->card_gateway->set_payment_method_title_for_order( $order, $payment_details['type'], $payment_details );

		$this->assertEquals( $expected_title, $order->get_payment_method_title(), "Payment method title mismatch for {$payment_details['type']}" );
		$this->assertEquals( $expected_gateway, $order->get_payment_method(), "Payment method (gateway ID) mismatch for {$payment_details['type']}" );
	}

	/**
	 * Data provider for Express Checkout payment method tests.
	 *
	 * @return array[] Test cases with express_type, stripe_type, expected_title, and payment_details.
	 */
	public function express_checkout_payment_method_provider() {
		return [
			'Google Pay' => [
				'express_type'     => 'google_pay',
				'stripe_type'      => 'card',
				'expected_title'   => 'Google Pay (WooPayments)',
				'expected_gateway' => 'woocommerce_payments',
				'payment_details'  => [
					'type' => 'card',
					'card' => [
						'network' => 'visa',
						'funding' => 'credit',
					],
				],
			],
			'Apple Pay'  => [
				'express_type'     => 'apple_pay',
				'stripe_type'      => 'card',
				'expected_title'   => 'Apple Pay (WooPayments)',
				'expected_gateway' => 'woocommerce_payments',
				'payment_details'  => [
					'type' => 'card',
					'card' => [
						'network' => 'visa',
						'funding' => 'credit',
					],
				],
			],
			'Link'       => [
				'express_type'     => 'link',
				'stripe_type'      => 'link',
				'expected_title'   => 'Link',
				'expected_gateway' => 'woocommerce_payments',
				'payment_details'  => [
					'type' => 'link',
				],
			],
			'Amazon Pay' => [
				'express_type'     => 'amazon_pay',
				'stripe_type'      => 'amazon_pay',
				'expected_title'   => 'Amazon Pay (WooPayments)',
				'expected_gateway' => 'woocommerce_payments_amazon_pay',
				'payment_details'  => [
					'type' => 'amazon_pay',
				],
			],
		];
	}

	/**
	 * Test that Express Checkout payments set the correct gateway ID and title
	 * when the express checkout type is already stored in order meta (e.g. set by JS earlier in the flow).
	 *
	 * @dataProvider express_checkout_payment_method_provider
	 *
	 * @param string $express_type     The express checkout type stored in order meta.
	 * @param string $stripe_type      The Stripe payment method type.
	 * @param string $expected_title   The expected payment method title.
	 * @param string $expected_gateway The expected gateway ID.
	 * @param array  $payment_details  The payment method details from Stripe.
	 */
	public function test_express_checkout_payment_method_for_order( $express_type, $stripe_type, $expected_title, $expected_gateway, $payment_details ) {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', $express_type );
		$order->save();

		$this->card_gateway->set_payment_method_title_for_order( $order, $stripe_type, $payment_details );

		$this->assertEquals( $expected_gateway, $order->get_payment_method(), "$express_type should use correct gateway" );
		$this->assertEquals( $expected_title, $order->get_payment_method_title(), "$express_type title should be set by the gateway" );
	}

	/**
	 * Data provider for wallet-based express checkout detection tests.
	 *
	 * These test the scenario where no `_wcpay_express_checkout_payment_method` meta
	 * exists on the order, and the gateway detects the express type from Stripe's
	 * `card.wallet.type` field.
	 *
	 * @return array[]
	 */
	public function wallet_detection_provider() {
		return [
			'Google Pay detected from wallet' => [
				'wallet_type'      => 'google_pay',
				'expected_title'   => 'Google Pay (WooPayments)',
				'expected_gateway' => 'woocommerce_payments',
			],
			'Apple Pay detected from wallet'  => [
				'wallet_type'      => 'apple_pay',
				'expected_title'   => 'Apple Pay (WooPayments)',
				'expected_gateway' => 'woocommerce_payments',
			],
		];
	}

	/**
	 * Test that express checkout type is detected from Stripe's card.wallet.type
	 * when no meta is pre-set on the order, and the title and meta are set correctly.
	 *
	 * @dataProvider wallet_detection_provider
	 *
	 * @param string $wallet_type      The Stripe wallet type.
	 * @param string $expected_title   The expected payment method title.
	 * @param string $expected_gateway The expected gateway ID.
	 */
	public function test_wallet_detection_sets_title_and_meta( $wallet_type, $expected_title, $expected_gateway ) {
		$order           = WC_Helper_Order::create_order();
		$payment_details = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'wallet'  => [
					'type' => $wallet_type,
				],
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'card', $payment_details );

		$this->assertEquals( $expected_title, $order->get_payment_method_title(), "$wallet_type title should be set from wallet detection" );
		$this->assertEquals( $expected_gateway, $order->get_payment_method(), "$wallet_type should use correct gateway" );
		$this->assertEquals( $wallet_type, $order->get_meta( '_wcpay_express_checkout_payment_method' ), "$wallet_type meta should be persisted" );
	}

	/**
	 * Test that Amazon Pay is detected as an express checkout wallet from the top-level
	 * payment_method_details.type when no meta is pre-set on the order. Amazon Pay does
	 * not nest its wallet info under card.wallet, so we need a separate detection path.
	 */
	public function test_amazon_pay_detection_sets_express_checkout_meta() {
		$order           = WC_Helper_Order::create_order();
		$payment_details = [
			'type'       => 'amazon_pay',
			'amazon_pay' => [
				'funding' => [
					'card' => [
						'brand' => 'Visa',
						'last4' => '4242',
					],
					'type' => 'card',
				],
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'amazon_pay', $payment_details );

		$this->assertEquals( 'amazon_pay', $order->get_meta( '_wcpay_express_checkout_payment_method' ), 'amazon_pay meta should be persisted' );
	}

	/**
	 * Test that the express checkout title suffix can be customized via filter.
	 */
	public function test_express_checkout_title_suffix_filter() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', 'google_pay' );
		$order->save();

		$callback = function () {
			return 'Custom Suffix';
		};
		add_filter( 'wcpay_payment_request_payment_method_title_suffix', $callback );

		$payment_details = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'funding' => 'credit',
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'card', $payment_details );

		$this->assertEquals( 'Google Pay (Custom Suffix)', $order->get_payment_method_title() );

		remove_filter( 'wcpay_payment_request_payment_method_title_suffix', $callback );
	}

	/**
	 * Test that an empty suffix filter produces a title without parentheses.
	 */
	public function test_express_checkout_title_empty_suffix() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', 'apple_pay' );
		$order->save();

		add_filter( 'wcpay_payment_request_payment_method_title_suffix', '__return_empty_string' );

		$payment_details = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'funding' => 'credit',
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'card', $payment_details );

		$this->assertEquals( 'Apple Pay', $order->get_payment_method_title() );

		remove_filter( 'wcpay_payment_request_payment_method_title_suffix', '__return_empty_string' );
	}

	/**
	 * Test that pre-existing meta takes precedence over wallet detection.
	 * If JS already set the meta earlier in the flow, the gateway should use that
	 * rather than detecting from Stripe's wallet info.
	 */
	public function test_existing_meta_takes_precedence_over_wallet_detection() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', 'google_pay' );
		$order->save();

		// Stripe wallet says apple_pay, but meta says google_pay — meta wins.
		$payment_details = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'wallet'  => [
					'type' => 'apple_pay',
				],
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'card', $payment_details );

		$this->assertEquals( 'Google Pay (WooPayments)', $order->get_payment_method_title() );
		$this->assertEquals( 'google_pay', $order->get_meta( '_wcpay_express_checkout_payment_method' ), 'Meta should remain unchanged' );
	}

	/**
	 * Data provider for Link title tests across account countries.
	 *
	 * @return array[]
	 */
	public function link_title_by_account_country_provider() {
		$link_charge        = [ 'type' => 'link' ];
		$link_wallet_charge = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'wallet'  => [
					'type' => 'link',
				],
			],
		];

		return [
			'GB, Link charge'      => [ 'GB', $link_charge, 'Onelink' ],
			'GB, Link card wallet' => [ 'GB', $link_wallet_charge, 'Onelink' ],
			'US, Link charge'      => [ 'US', $link_charge, 'Link' ],
			'US, Link card wallet' => [ 'US', $link_wallet_charge, 'Link' ],
		];
	}

	/**
	 * Test that every Link charge shape gets the same, account-country-aware title, with no
	 * express checkout suffix. Link is never offered by the Express Checkout Element.
	 *
	 * @dataProvider link_title_by_account_country_provider
	 *
	 * @param string $account_country The merchant's account country.
	 * @param array  $payment_details The payment method details from Stripe.
	 * @param string $expected_title  The expected payment method title.
	 */
	public function test_link_title_uses_account_country( $account_country, $payment_details, $expected_title ) {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( $account_country );
		$order = WC_Helper_Order::create_order();

		$this->card_gateway->set_payment_method_title_for_order( $order, $payment_details['type'], $payment_details );

		$this->assertSame( $expected_title, $order->get_payment_method_title() );
		$this->assertSame( 'woocommerce_payments', $order->get_payment_method() );
	}

	/**
	 * Test that a Link card wallet charge still records the express checkout meta, which the
	 * order-received page uses to render the Link logo, even though the title has no suffix.
	 */
	public function test_link_card_wallet_keeps_express_checkout_meta() {
		$order           = WC_Helper_Order::create_order();
		$payment_details = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'wallet'  => [
					'type' => 'link',
				],
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'card', $payment_details );

		$this->assertSame( 'link', $order->get_meta( '_wcpay_express_checkout_payment_method' ) );
	}

	/**
	 * Test that the express checkout title suffix filter does not apply to Link.
	 */
	public function test_express_checkout_title_suffix_filter_skips_link() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_wcpay_express_checkout_payment_method', 'link' );
		$order->save();

		$callback = function () {
			return 'Custom Suffix';
		};
		add_filter( 'wcpay_payment_request_payment_method_title_suffix', $callback );

		$this->card_gateway->set_payment_method_title_for_order( $order, 'link', [ 'type' => 'link' ] );

		remove_filter( 'wcpay_payment_request_payment_method_title_suffix', $callback );
		$this->assertSame( 'Link', $order->get_payment_method_title() );
	}

	/**
	 * Test that a regular card payment (no wallet, no meta) sets the standard card title,
	 * not an express checkout title.
	 */
	public function test_regular_card_payment_not_detected_as_express() {
		$order           = WC_Helper_Order::create_order();
		$payment_details = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'funding' => 'credit',
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'card', $payment_details );

		$this->assertEmpty( $order->get_meta( '_wcpay_express_checkout_payment_method' ), 'Regular card should not have express meta' );
		$this->assertEquals( 'woocommerce_payments', $order->get_payment_method() );
	}

	/**
	 * Regression test: Amazon Pay subscriptions showing as "Via Card" in the
	 * "My Subscriptions" view. The subscription is created before Stripe has
	 * confirmed the payment method, so it inherits the default card title from
	 * the parent order. `set_payment_method_title_for_order` is the first point
	 * where the true payment method is known, and it must propagate that to
	 * any subscriptions attached to the order.
	 */
	public function test_amazon_pay_propagates_payment_method_and_title_to_subscriptions() {
		$order        = WC_Helper_Order::create_order();
		$subscription = new WC_Subscription();
		$subscription->set_parent( $order );
		$subscription->set_payment_method( 'woocommerce_payments' );
		$subscription->set_payment_method_title( 'Credit card / debit card' );
		$subscription->save();

		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			function () use ( $subscription ) {
				return [ $subscription->get_id() => $subscription ];
			}
		);

		$payment_details = [
			'type'       => 'amazon_pay',
			'amazon_pay' => [
				'funding' => [
					'card' => [
						'brand' => 'Visa',
						'last4' => '4242',
					],
					'type' => 'card',
				],
			],
		];

		$this->card_gateway->set_payment_method_title_for_order( $order, 'amazon_pay', $payment_details );

		$this->assertEquals(
			'woocommerce_payments_amazon_pay',
			$subscription->get_payment_method(),
			'Subscription gateway should be synced to the Amazon Pay split gateway.'
		);
		$this->assertStringContainsString(
			'Amazon Pay',
			$subscription->get_payment_method_title(),
			'Subscription title should reflect Amazon Pay, not the default card title.'
		);
		$this->assertEquals(
			$order->get_payment_method(),
			$subscription->get_payment_method(),
			'Subscription gateway should match the parent order.'
		);
		$this->assertEquals(
			$order->get_payment_method_title(),
			$subscription->get_payment_method_title(),
			'Subscription title should match the parent order.'
		);
	}

	public function test_payment_methods_show_correct_default_outputs() {
		$this->set_checkout_cart_total( 0 );

		$mock_token = WC_Helper_Token::create_token( 'pm_mock' );
		$this->mock_token_service->expects( $this->any() )
			->method( 'add_payment_method_to_user' )
			->will(
				$this->returnValue( $mock_token )
			);

		$mock_user              = 'mock_user';
		$mock_payment_method_id = 'pm_mock';

		$mock_visa_details       = [
			'type' => 'card',
			'card' => [
				'network' => 'visa',
				'funding' => 'debit',
			],
		];
		$mock_mastercard_details = [
			'type' => 'card',
			'card' => [
				'network' => 'mastercard',
				'funding' => 'credit',
			],
		];
		$mock_p24_details        = [
			'type' => 'p24',
		];
		$mock_bancontact_details = [
			'type' => 'bancontact',
		];
		$mock_eps_details        = [
			'type' => 'eps',
		];
		$mock_sepa_details       = [
			'type' => 'sepa_debit',
		];
		$mock_ideal_details      = [
			'type' => 'ideal',
		];
		$mock_becs_details       = [
			'type' => 'au_becs_debit',
		];
		$mock_affirm_details     = [
			'type' => 'affirm',
		];
		$mock_afterpay_details   = [
			'type' => 'afterpay_clearpay',
		];
		$mock_grabpay_details    = [
			'type' => 'grabpay',
		];

		$card_method       = $this->payment_methods['card'];
		$p24_method        = $this->payment_methods['p24'];
		$bancontact_method = $this->payment_methods['bancontact'];
		$eps_method        = $this->payment_methods['eps'];
		$sepa_method       = $this->payment_methods['sepa_debit'];
		$ideal_method      = $this->payment_methods['ideal'];
		$becs_method       = $this->payment_methods['au_becs_debit'];
		$affirm_method     = $this->payment_methods['affirm'];
		$afterpay_method   = $this->payment_methods['afterpay_clearpay'];
		$grabpay_method    = $this->payment_methods['grabpay'];
		$this->assertEquals( 'card', $card_method->get_id() );
		$this->assertEquals( 'Card', $card_method->get_title() );
		$this->assertEquals( 'Visa debit card', $card_method->get_title( 'US', $mock_visa_details ) );
		$this->assertEquals( 'Mastercard credit card', $card_method->get_title( 'US', $mock_mastercard_details ) );
		$this->assertTrue( $card_method->is_enabled_at_checkout( 'US' ) );
		$this->assertTrue( $card_method->is_reusable() );
		$this->assertEquals( $mock_token, $card_method->get_payment_token_for_user( $mock_user, $mock_payment_method_id ) );

		$this->assertEquals( 'p24', $p24_method->get_id() );
		$this->assertEquals( 'Przelewy24 (P24)', $p24_method->get_title() );
		$this->assertEquals( 'Przelewy24 (P24)', $p24_method->get_title( 'US', $mock_p24_details ) );
		$this->assertTrue( $p24_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $p24_method->is_reusable() );

		$this->assertEquals( 'bancontact', $bancontact_method->get_id() );
		$this->assertEquals( 'Bancontact', $bancontact_method->get_title() );
		$this->assertEquals( 'Bancontact', $bancontact_method->get_title( 'US', $mock_bancontact_details ) );
		$this->assertTrue( $bancontact_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $bancontact_method->is_reusable() );

		$this->assertEquals( 'eps', $eps_method->get_id() );
		$this->assertEquals( 'EPS', $eps_method->get_title() );
		$this->assertEquals( 'EPS', $eps_method->get_title( 'US', $mock_eps_details ) );
		$this->assertTrue( $eps_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $eps_method->is_reusable() );

		$this->assertEquals( 'sepa_debit', $sepa_method->get_id() );
		$this->assertEquals( 'SEPA Direct Debit', $sepa_method->get_title() );
		$this->assertEquals( 'SEPA Direct Debit', $sepa_method->get_title( 'US', $mock_sepa_details ) );
		$this->assertTrue( $sepa_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $sepa_method->is_reusable() );

		$this->assertEquals( 'ideal', $ideal_method->get_id() );
		$this->assertEquals( 'iDEAL | Wero', $ideal_method->get_title() );
		$this->assertEquals( 'iDEAL | Wero', $ideal_method->get_title( 'US', $mock_ideal_details ) );
		$this->assertTrue( $ideal_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $ideal_method->is_reusable() );

		$this->assertEquals( 'au_becs_debit', $becs_method->get_id() );
		$this->assertEquals( 'BECS Direct Debit', $becs_method->get_title() );
		$this->assertEquals( 'BECS Direct Debit', $becs_method->get_title( 'US', $mock_becs_details ) );
		$this->assertTrue( $becs_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $becs_method->is_reusable() );

		$this->assertSame( 'affirm', $affirm_method->get_id() );
		$this->assertSame( 'Affirm', $affirm_method->get_title() );
		$this->assertSame( 'Affirm', $affirm_method->get_title( 'US', $mock_affirm_details ) );
		$this->assertTrue( $affirm_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $affirm_method->is_reusable() );

		$this->assertSame( 'afterpay_clearpay', $afterpay_method->get_id() );
		$this->assertSame( 'Afterpay', $afterpay_method->get_title() );
		$this->assertSame( 'Afterpay', $afterpay_method->get_title( 'US', $mock_afterpay_details ) );
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'US' ) );
		$this->assertFalse( $afterpay_method->is_reusable() );

		$this->assertSame( 'afterpay_clearpay', $afterpay_method->get_id() );
		$this->assertSame( 'Clearpay', $afterpay_method->get_title( 'GB' ) );
		$this->assertSame( 'Clearpay', $afterpay_method->get_title( 'GB', $mock_afterpay_details ) );
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'GB' ) );
		$this->assertFalse( $afterpay_method->is_reusable() );

		$this->assertEquals( 'grabpay', $grabpay_method->get_id() );
		$this->assertEquals( 'GrabPay', $grabpay_method->get_title() );
		$this->assertEquals( 'GrabPay', $grabpay_method->get_title( 'SG', $mock_grabpay_details ) );
		$this->assertTrue( $grabpay_method->is_enabled_at_checkout( 'SG' ) );
		$this->assertFalse( $grabpay_method->is_reusable() );
	}

	public function test_only_reusable_payment_methods_enabled_with_subscription_item_in_cart() {
		$original_subscription_cart = WC_Subscriptions_Cart::cart_contains_subscription();
		$original_manual_renewal    = WC_Subscriptions::$wcs_is_manual_renewal_enabled;
		$account_country            = Country_Code::UNITED_STATES;

		unset( $_GET['change_payment_method'] );
		WC_Subscriptions::set_wcs_is_manual_renewal_enabled( '__return_false' );

		try {
			WC_Subscriptions_Cart::set_cart_contains_subscription( false );
			$this->assertTrue( $this->payment_methods['bancontact']->is_enabled_at_checkout( $account_country ) );

			WC_Subscriptions_Cart::set_cart_contains_subscription( true );
			$this->assert_only_reusable_methods_available_for_subscriptions();
		} finally {
			WC_Subscriptions_Cart::set_cart_contains_subscription( $original_subscription_cart );
			WC_Subscriptions::set_wcs_is_manual_renewal_enabled( $original_manual_renewal );
		}
	}

	/**
	 * Checks the method decisions when a subscription requires a reusable payment method.
	 */
	private function assert_only_reusable_methods_available_for_subscriptions(): void {
		$this->assertTrue( $this->payment_methods['card']->is_enabled_at_checkout( 'US' ) );
		foreach ( [ Payment_Method::BANCONTACT, Payment_Method::EPS, Payment_Method::SEPA, Payment_Method::P24, Payment_Method::IDEAL, Payment_Method::BECS, Payment_Method::AFFIRM, Payment_Method::AFTERPAY ] as $method ) {
			$this->assertFalse( $this->payment_methods[ $method ]->is_enabled_at_checkout( 'US' ), $method );
		}
		$this->assertFalse( $this->payment_methods['grabpay']->is_enabled_at_checkout( 'SG' ), 'grabpay' );
	}

	/**
	 * Arranges a checkout total and a product line for a paid cart without changing the shared cart.
	 *
	 * @param int $total Cart total in major currency units.
	 */
	private function set_checkout_cart_total( int $total ): void {
		if ( null === $this->original_checkout_cart ) {
			$this->original_checkout_cart = WC()->cart;
			WC()->cart                    = clone WC()->cart;
		}

		$items = [];
		if ( $total > 0 ) {
			$product = new WC_Product_Simple();
			$product->set_name( 'Checkout product' );
			$product->set_regular_price( (string) $total );
			$product->set_price( (string) $total );
			$product_id = $product->save();
			$item_key   = WC()->cart->generate_cart_id( $product_id );

			$items[ $item_key ] = [
				'key'               => $item_key,
				'product_id'        => $product_id,
				'variation_id'      => 0,
				'variation'         => [],
				'quantity'          => 1,
				'data'              => $product,
				'data_hash'         => wc_get_cart_item_data_hash( $product ),
				'line_subtotal'     => $total,
				'line_subtotal_tax' => 0,
				'line_total'        => $total,
				'line_tax'          => 0,
				'line_tax_data'     => [
					'subtotal' => [],
					'total'    => [],
				],
			];
		}
		WC()->cart->set_cart_contents( $items );
		WC()->cart->set_totals( [ 'total' => $total ] );
	}

	public function test_payment_methods_enabled_based_on_currency_limits() {
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		// Total is 10 USD, which is below Affirm minimum but above AfterPay minimum.
		$this->set_checkout_cart_total( 10 );

		$affirm_method   = $this->payment_methods['affirm'];
		$afterpay_method = $this->payment_methods['afterpay_clearpay'];

		$this->assertFalse( $affirm_method->is_enabled_at_checkout( 'US' ) ); // Affirm minimum is 35 USD.
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'US' ) ); // AfterPay minimum is 1 USD.

		// Currency Limits check for affirm can be skipped by passing a second parameter (this is a workaround for the blocks editor).
		$this->assertTrue( $affirm_method->is_enabled_at_checkout( 'US', true ) );

		// Total is 100 USD, which is above both payment methods (Affirm and AfterPay) minimums.
		$this->set_checkout_cart_total( 100 );

		$this->assertTrue( $affirm_method->is_enabled_at_checkout( 'US' ) );
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'US' ) );
	}

	public function test_payment_methods_disabled_based_on_currency_limits() {
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		// Total is 30 USD, which is below Affirm minimum.
		$this->set_checkout_cart_total( 30 );

		$affirm_method   = $this->payment_methods['affirm'];
		$afterpay_method = $this->payment_methods['afterpay_clearpay'];

		$this->assertFalse( $affirm_method->is_enabled_at_checkout( 'US' ) );
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'US' ) );
	}

	public function test_payment_methods_enabled_based_on_currency_limits_in_order_pay() {
		global $wp;
		global $wp_query;

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		// Total is 100 USD, which is above both payment methods (Affirm and AfterPay) minimums.
		$order                = WC_Helper_Order::create_order( 1, 100 );
		$order_id             = $order->get_id();
		$wp->query_vars       = [ 'order-pay' => strval( $order_id ) ];
		$wp_query->query_vars = [ 'order-pay' => strval( $order_id ) ];
		$this->authorize_order_pay_request( $order );

		$affirm_method   = $this->payment_methods['affirm'];
		$afterpay_method = $this->payment_methods['afterpay_clearpay'];

		$this->assertTrue( $affirm_method->is_enabled_at_checkout( 'US' ) );
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'US' ) );
	}

	public function test_payment_methods_disabled_based_on_currency_limits_in_order_pay() {
		global $wp;
		global $wp_query;

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		// Total is 30 USD, which is below Affirm minimum.
		$order                = WC_Helper_Order::create_order( 1, 30 );
		$order_id             = $order->get_id();
		$wp->query_vars       = [ 'order-pay' => strval( $order_id ) ];
		$wp_query->query_vars = [ 'order-pay' => strval( $order_id ) ];
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$this->authorize_order_pay_request( $order );

		$affirm_method   = $this->payment_methods['affirm'];
		$afterpay_method = $this->payment_methods['afterpay_clearpay'];

		$this->assertFalse( $affirm_method->is_enabled_at_checkout( 'US' ) );
		$this->assertTrue( $afterpay_method->is_enabled_at_checkout( 'US' ) );
	}

	public function test_payment_method_ids_ignoring_amount_limits_include_methods_outside_their_limits() {
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( Country_Code::UNITED_STATES );
		$this->mock_wcpay_account
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => [
						'card_payments'   => 'active',
						'affirm_payments' => 'active',
					],
					'capability_requirements' => [
						'card_payments'   => [],
						'affirm_payments' => [],
					],
				]
			);
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::CARD, Payment_Method::AFFIRM ];

		// Total is 10 USD, below Affirm's 35 USD minimum.
		$this->set_checkout_cart_total( 10 );

		$this->assertSame( [ 'card' ], array_values( $this->card_gateway->get_payment_method_ids_enabled_at_checkout() ) );
		$this->assertSame( [ 'card', 'affirm' ], array_values( $this->card_gateway->get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits() ) );
	}

	/**
	 * @dataProvider provider_payment_method_ids_enabled_at_checkout_read_the_account_country_once_for_all_methods
	 *
	 * @param bool     $in_admin               Whether the list is built in an admin context, which skips the currency check.
	 * @param int      $expected_country_reads How many times the account's country is read.
	 * @param string[] $expected_ids           The enabled payment method IDs.
	 */
	public function test_payment_method_ids_enabled_at_checkout_read_the_account_country_once_for_all_methods( bool $in_admin, int $expected_country_reads, array $expected_ids ) {
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;
		if ( $in_admin ) {
			// The WordPress test case's tear_down resets the screen.
			set_current_screen( 'dashboard' );
		}

		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->expects( $this->exactly( $expected_country_reads ) )->method( 'get_account_country' )->willReturn( Country_Code::UNITED_STATES );
		$this->mock_wcpay_account
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities' => [
						'card_payments'       => 'active',
						'affirm_payments'     => 'active',
						'bancontact_payments' => 'active',
					],
				]
			);
		// At checkout, a method that fails a check must not end the loop: Affirm's minimum is 35 USD and Bancontact only takes EUR.
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::AFFIRM, Payment_Method::BANCONTACT, Payment_Method::CARD ];
		$this->set_checkout_cart_total( 10 );

		$this->assertSame( $expected_ids, array_values( $this->card_gateway->get_payment_method_ids_enabled_at_checkout() ) );
	}

	public function provider_payment_method_ids_enabled_at_checkout_read_the_account_country_once_for_all_methods(): array {
		return [
			// Once for the country each method is checked against, once to work out the domestic currency.
			'checkout' => [ false, 2, [ 'card' ] ],
			// The amount limits and the currency check are skipped, so the domestic currency is not worked out.
			'admin'    => [ true, 1, [ 'affirm', 'bancontact', 'card' ] ],
		];
	}

	/**
	 * @dataProvider provider_klarna_limits_follow_customer_billing_country
	 *
	 * @param string $account_country Merchant's account country.
	 * @param string $billing_country Customer's billing country.
	 * @param int    $cart_total      Cart total in euros.
	 * @param bool   $expected        Whether Klarna should be enabled at checkout.
	 */
	public function test_klarna_limits_follow_customer_billing_country( string $account_country, string $billing_country, int $cart_total, bool $expected ) {
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::EURO;

		$this->original_customer_billing_country = WC()->customer->get_billing_country();
		WC()->customer->set_billing_country( $billing_country );

		$this->set_checkout_cart_total( $cart_total );

		$this->assertSame( $expected, $this->payment_methods['klarna']->is_enabled_at_checkout( $account_country ) );
	}

	public function provider_klarna_limits_follow_customer_billing_country(): array {
		return [
			'DE merchant, FR customer over the FR limit'  => [ Country_Code::GERMANY, Country_Code::FRANCE, 4500, false ],
			'DE merchant, FR customer within FR limit'    => [ Country_Code::GERMANY, Country_Code::FRANCE, 3500, true ],
			'DE merchant, DE customer over the FR limit'  => [ Country_Code::GERMANY, Country_Code::GERMANY, 4500, true ],
			'FR merchant, DE customer over the FR limit'  => [ Country_Code::FRANCE, Country_Code::GERMANY, 4500, true ],
			'DE merchant, unknown customer country'       => [ Country_Code::GERMANY, '', 4500, true ],
			'FR merchant, unknown customer country'       => [ Country_Code::FRANCE, '', 4500, false ],
			'DE merchant, customer country without limit' => [ Country_Code::GERMANY, Country_Code::PORTUGAL, 4500, true ],
		];
	}

	public function test_klarna_limits_follow_order_billing_country_in_order_pay() {
		global $wp;
		global $wp_query;

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::EURO;

		// The session customer is in Germany, but the order being paid is billed to France.
		$this->original_customer_billing_country = WC()->customer->get_billing_country();
		WC()->customer->set_billing_country( Country_Code::GERMANY );

		$order = WC_Helper_Order::create_order( 1, 4500 );
		$order->set_currency( Currency_Code::EURO );
		$order->set_billing_country( Country_Code::FRANCE );
		$order->save();
		$wp->query_vars       = [ 'order-pay' => strval( $order->get_id() ) ];
		$wp_query->query_vars = [ 'order-pay' => strval( $order->get_id() ) ];
		$this->authorize_order_pay_request( $order );

		$this->assertFalse( $this->payment_methods['klarna']->is_enabled_at_checkout( Country_Code::GERMANY ) );
	}

	public function test_payment_methods_ignore_order_total_in_order_pay_without_order_key() {
		global $wp;
		global $wp_query;

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		// Cart total is 100 USD, which is above Affirm minimum.
		WC()->session->init();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 10 );
		WC()->cart->calculate_totals();

		// Order total is 30 USD, which is below Affirm minimum.
		$order                = WC_Helper_Order::create_order( 1, 30 );
		$wp->query_vars       = [ 'order-pay' => strval( $order->get_id() ) ];
		$wp_query->query_vars = [ 'order-pay' => strval( $order->get_id() ) ];
		$_GET['key']          = 'wc_order_wrongkey';
		wp_set_current_user( $order->get_user_id() );

		$this->assertTrue( $this->payment_methods['affirm']->is_enabled_at_checkout( 'US' ) );

		WC()->cart->empty_cart();
	}

	public function test_only_valid_payment_methods_returned_for_currency() {
		$card_method       = $this->payment_methods['card'];
		$bancontact_method = $this->payment_methods['bancontact'];
		$eps_method        = $this->payment_methods['eps'];
		$sepa_method       = $this->payment_methods['sepa_debit'];
		$p24_method        = $this->payment_methods['p24'];
		$ideal_method      = $this->payment_methods['ideal'];
		$becs_method       = $this->payment_methods['au_becs_debit'];
		$affirm_method     = $this->payment_methods['affirm'];
		$afterpay_method   = $this->payment_methods['afterpay_clearpay'];
		$grabpay_method    = $this->payment_methods['grabpay'];

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::EURO;

		$account_domestic_currency = Currency_Code::UNITED_STATES_DOLLAR;
		$this->assertTrue( $card_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $bancontact_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $eps_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $sepa_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $p24_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $ideal_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $becs_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $grabpay_method->is_currency_valid( $account_domestic_currency ) );
		// BNPLs can accept only domestic payments.
		$this->assertFalse( $affirm_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $afterpay_method->is_currency_valid( $account_domestic_currency ) );

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		$this->assertTrue( $card_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $bancontact_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $eps_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $sepa_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $p24_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $ideal_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $becs_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $grabpay_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $affirm_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $afterpay_method->is_currency_valid( $account_domestic_currency ) );

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::AUSTRALIAN_DOLLAR;
		$this->assertTrue( $becs_method->is_currency_valid( $account_domestic_currency ) );

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::SINGAPORE_DOLLAR;
		$this->assertTrue( $card_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $grabpay_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $grabpay_method->is_currency_valid( 'SGD' ) );

		// BNPLs can accept only domestic payments.
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;
		$account_domestic_currency                   = Currency_Code::CANADIAN_DOLLAR;
		$this->assertFalse( $affirm_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $afterpay_method->is_currency_valid( $account_domestic_currency ) );

		WC_Helper_Site_Currency::$mock_site_currency = '';
	}

	public function test_payment_method_compares_correct_currency() {
		$card_method       = $this->payment_methods['card'];
		$bancontact_method = $this->payment_methods['bancontact'];
		$eps_method        = $this->payment_methods['eps'];
		$sepa_method       = $this->payment_methods['sepa_debit'];
		$p24_method        = $this->payment_methods['p24'];
		$ideal_method      = $this->payment_methods['ideal'];
		$becs_method       = $this->payment_methods['au_becs_debit'];
		$affirm_method     = $this->payment_methods['affirm'];
		$afterpay_method   = $this->payment_methods['afterpay_clearpay'];

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::EURO;
		$account_domestic_currency                   = Currency_Code::UNITED_STATES_DOLLAR;

		$this->assertTrue( $card_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $bancontact_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $eps_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $sepa_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $p24_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $ideal_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $becs_method->is_currency_valid( $account_domestic_currency ) );

		global $wp;
		$order          = WC_Helper_Order::create_order();
		$order_id       = $order->get_id();
		$wp->query_vars = [ 'order-pay' => strval( $order_id ) ];
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$this->authorize_order_pay_request( $order );

		$this->assertTrue( $card_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $bancontact_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $eps_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $sepa_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $p24_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $ideal_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $becs_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $affirm_method->is_currency_valid( $account_domestic_currency ) );
		$this->assertTrue( $afterpay_method->is_currency_valid( $account_domestic_currency ) );

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;
		$wp->query_vars                              = [];
	}

	public function test_payment_method_ignores_order_currency_in_order_pay_without_order_key() {
		global $wp;

		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::EURO;
		$account_domestic_currency                   = Currency_Code::UNITED_STATES_DOLLAR;

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->save();
		$wp->query_vars = [ 'order-pay' => strval( $order->get_id() ) ];
		$_GET['key']    = 'wc_order_wrongkey';
		wp_set_current_user( $order->get_user_id() );

		$this->assertTrue( $this->payment_methods['bancontact']->is_currency_valid( $account_domestic_currency ) );
		$this->assertFalse( $this->payment_methods['affirm']->is_currency_valid( $account_domestic_currency ) );
	}

	public function test_create_token_from_setup_intent_adds_token() {
		$mock_token           = WC_Helper_Token::create_token( 'pm_mock' );
		$mock_setup_intent_id = 'si_mock';
		$mock_user            = wp_get_current_user();

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, $mock_setup_intent_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'             => $mock_setup_intent_id,
						'payment_method' => 'pm_mock',
					]
				)
			);

		$this->mock_token_service->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( 'pm_mock', $mock_user )
			->will(
				$this->returnValue( $mock_token )
			);

		$this->assertEquals( $mock_token, $this->card_gateway->create_token_from_setup_intent( $mock_setup_intent_id, $mock_user ) );
	}

	public function test_remove_link_payment_method_if_card_disabled() {
		$link_gateway = $this->get_gateway( Payment_Method::LINK );
		$link_gateway->settings['upe_enabled_payment_method_ids'] = [ 'link' ];

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => [
						'link_payments' => 'active',
					],
					'capability_requirements' => [
						'link_payments' => [],
					],
				]
			);

		$this->assertSame( $link_gateway->get_payment_method_ids_enabled_at_checkout(), [] );
	}

	public function test_remove_duplicate_link_payment_methods_if_card_disabled() {
		WC_Helper_Site_Currency::$mock_site_currency = Currency_Code::UNITED_STATES_DOLLAR;

		$link_gateway = $this->get_gateway( Payment_Method::LINK );
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( Country_Code::UNITED_STATES );
		$this->mock_wcpay_account->method( 'get_cached_account_data' )->willReturn(
			[
				'capabilities' => [
					'card_payments' => 'active',
					'link_payments' => 'active',
				],
			]
		);

		$link_gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::LINK, Payment_Method::LINK, Payment_Method::CARD ];
		$this->assertSame( [ 'link', 'link', 'card' ], $link_gateway->get_payment_method_ids_enabled_at_checkout() );
		$this->assertSame( [ 'link', 'link', 'card' ], $link_gateway->get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits() );

		$link_gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::LINK, Payment_Method::LINK ];
		$this->assertSame( [], $link_gateway->get_payment_method_ids_enabled_at_checkout() );
		$this->assertSame( [], $link_gateway->get_payment_method_ids_enabled_at_checkout_ignoring_amount_limits() );
	}

	/**
	 * @dataProvider available_payment_methods_provider
	 */
	public function test_get_upe_available_payment_methods( $payment_methods, $expected_result ) {
		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_fees' )
			->willReturn( $payment_methods );

		$this->assertEquals( $expected_result, $this->card_gateway->get_upe_available_payment_methods() );
	}

	public function available_payment_methods_provider() {
		return [
			'card only'                  => [
				[ 'card' => [ 'base' => 0.1 ] ],
				[ 'card', 'apple_pay', 'google_pay' ],
			],
			'no match with fees'         => [
				[ 'some_other_payment_method' => [ 'base' => 0.1 ] ],
				[],
			],
			'multiple matches with fees' => [
				[
					'card'       => [ 'base' => 0.1 ],
					'bancontact' => [ 'base' => 0.2 ],
				],
				[ 'card', 'bancontact', 'apple_pay', 'google_pay' ],
			],
			'no fees no methods'         => [
				[],
				[],
			],
		];
	}

	// This test uses a mock of the gateway class due to get_selected_payment_method()'s reliance on the static method WC_Payments::get_payment_method_map(), which can't be mocked. Refactoring the gateway class to avoid using this static method would allow mocking it in tests.
	public function test_process_redirect_setup_intent_succeded() {
		$order = WC_Helper_Order::create_order();

		/** @var WC_Payment_Gateway_WCPay */
		$mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->setConstructorArgs(
				[
					$this->mock_api_client,
					$this->mock_wcpay_account,
					$this->mock_customer_service,
					$this->mock_token_service,
					$this->mock_action_scheduler_service,
					$this->payment_methods['card'],
					[ $this->payment_methods ],
					$this->order_service,
					$this->mock_dpps,
					$this->mock_localization_service,
					$this->mock_fraud_service,
					$this->mock_duplicates_detection_service,
					$this->mock_rate_limiter,
				]
			)
			->onlyMethods(
				[
					'manage_customer_details_for_order',
					'get_selected_payment_method',
				]
			)
			->getMock();

		$order_id            = $order->get_id();
		$save_payment_method = true;
		$user                = wp_get_current_user();
		$intent_status       = Intent_Status::SUCCEEDED;
		$client_secret       = 'cs_mock';
		$customer_id         = 'cus_mock';
		$intent_id           = 'si_mock';
		$payment_method_id   = 'pm_mock';
		$token               = WC_Helper_Token::create_token( $payment_method_id );

		// Supply the order with the intent id so that it can be retrieved during the redirect payment processing.
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		$card_method = $this->payment_methods['card'];

		$order->set_shipping_total( 0 );
		$order->set_shipping_tax( 0 );
		$order->set_cart_tax( 0 );
		$order->set_total( 0 );
		$order->save();

		$setup_intent = WC_Helper_Intention::create_setup_intention(
			[
				'id'                     => $intent_id,
				'client_secret'          => $client_secret,
				'status'                 => $intent_status,
				'payment_method'         => $payment_method_id,
				'payment_method_options' => [
					'card' => [
						'request_three_d_secure' => 'automatic',
					],
				],
				'last_setup_error'       => [],
				'metadata'               => [ 'order_id' => (string) $order_id ],
			]
		);

		$mock_gateway->expects( $this->once() )
			->method( 'manage_customer_details_for_order' )
			->will(
				$this->returnValue( [ $user, $customer_id ] )
			);

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, $intent_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $setup_intent );

		$this->mock_token_service->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->will(
				$this->returnValue( $token )
			);

		$mock_gateway->expects( $this->any() )
			->method( 'get_selected_payment_method' )
			->willReturn( $card_method );

		// Simulate is_changing_payment_method_for_subscription being true so that is_enabled_at_checkout() checks if the payment method is reusable().
		$_GET['change_payment_method'] = 10;
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) {
				// Only the subscription id (10), not the order being completed, is a subscription.
				return is_numeric( $order ) && 10 === (int) $order;
			}
		);

		$mock_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		$result_order = wc_get_order( $order_id );

		$this->assertEquals( $intent_id, $result_order->get_meta( '_intent_id', true ) );
		$this->assertEquals( $intent_status, $result_order->get_meta( '_intention_status', true ) );
		$this->assertEquals( $payment_method_id, $result_order->get_meta( '_payment_method_id', true ) );
		$this->assertEquals( $customer_id, $result_order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( Order_Status::PROCESSING, $result_order->get_status() );
		$this->assertEquals( 1, count( $result_order->get_payment_tokens() ) );
	}

	/**
	 * @dataProvider foreign_redirect_intent_provider
	 *
	 * @param int    $total Order total to select the payment or setup intent path.
	 * @param string $request_class Request expected for the matching intent ID.
	 * @param string $intent_id Intent ID attached to the order and returned by the processor.
	 */
	public function test_process_redirect_rejects_an_intent_for_another_order( int $total, string $request_class, string $intent_id ): void {
		$order = WC_Helper_Order::create_order( 1, $total );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		$redirect_url = null;
		$mock_gateway = $this->get_gateway_mock_intercepting_redirect( $redirect_url );
		$intent_data  = [
			'id'       => $intent_id,
			'status'   => Intent_Status::SUCCEEDED,
			'metadata' => [ 'order_id' => (string) ( $order->get_id() + 1 ) ],
		];
		$intent       = 0 === $total ? WC_Helper_Intention::create_setup_intention( $intent_data ) : WC_Helper_Intention::create_intention( $intent_data );

		$this->mock_wcpay_request( $request_class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$mock_gateway->process_redirect_payment( $order, $intent_id, false );

		$result_order = wc_get_order( $order->get_id() );
		$this->assertFalse( $result_order->is_paid() );
		// Check the stored WooCommerce status after rejecting the unrelated intent.
		$this->assertSame( 'pending', $result_order->get_status() );
		$this->assertSame(
			add_query_arg( 'upe_process_redirect_order_id_mismatched', 'yes', wc_get_checkout_url() ),
			$redirect_url
		);
		$this->assertSame(
			[ "We're not able to process this payment due to the order ID mismatch. Please try again later." ],
			array_column( wc_get_notices( 'error' ), 'notice' )
		);
	}

	/**
	 * @return array[]
	 */
	public function foreign_redirect_intent_provider(): array {
		return [
			'foreign setup intent on a zero-amount order' => [ 0, Get_Setup_Intention::class, 'seti_for_another_order' ],
			'foreign payment intent on a payable order'   => [ 50, Get_Intention::class, 'pi_for_another_order' ],
		];
	}

	/**
	 * Test that a declined setup intent for a zero-amount order fails the order and records
	 * the payment provider's decline details.
	 */
	public function test_process_redirect_payment_with_setup_intent_error_marks_order_failed() {
		$setup_intent_id = 'seti_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_total( 0 );
		$order->update_meta_data( '_intent_id', $setup_intent_id );
		$order->save();

		$redirect_url = null;
		$mock_gateway = $this->get_gateway_mock_intercepting_redirect( $redirect_url );

		$this->mock_wcpay_request( Get_Setup_Intention::class, 1, $setup_intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'               => $setup_intent_id,
						'status'           => Intent_Status::REQUIRES_PAYMENT_METHOD,
						'metadata'         => [ 'order_id' => (string) $order->get_id() ],
						'last_setup_error' => [
							'code'         => 'setup_intent_authentication_failure',
							'message'      => 'The bank declined the setup.',
							'decline_code' => 'generic_decline',
						],
					]
				)
			);

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$mock_gateway->process_redirect_payment( $order, $setup_intent_id, false );

		$result_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $result_order->get_status() );
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( '<strong>failed</strong> using WooPayments (<code>seti_mock</code>)', $note_text );
		$this->assertStringContainsString( 'With the following message: <code>The bank declined the setup.</code>. Decline code: <code>generic_decline</code>.', $note_text );
		$this->assertStringNotContainsString( 'UPE payment failed', $note_text );
		$this->assertEquals( wc_get_checkout_url(), $redirect_url );
	}

	// This test uses a mock of the gateway class due to get_selected_payment_method()'s reliance on the static method WC_Payments::get_payment_method_map(), which can't be mocked. Refactoring the gateway class to avoid using this static method would allow mocking it in tests.
	public function test_process_redirect_payment_save_payment_token() {
		/** @var WC_Payment_Gateway_WCPay */
		$mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->setConstructorArgs(
				[
					$this->mock_api_client,
					$this->mock_wcpay_account,
					$this->mock_customer_service,
					$this->mock_token_service,
					$this->mock_action_scheduler_service,
					$this->payment_methods['card'],
					[ $this->payment_methods ],
					$this->order_service,
					$this->mock_dpps,
					$this->mock_localization_service,
					$this->mock_fraud_service,
					$this->mock_duplicates_detection_service,
					$this->mock_rate_limiter,
				]
			)
			->onlyMethods(
				[
					'manage_customer_details_for_order',
					'get_selected_payment_method',
				]
			)
			->getMock();

		$order               = WC_Helper_Order::create_order();
		$order_id            = $order->get_id();
		$save_payment_method = true;
		$user                = wp_get_current_user();
		$intent_status       = Intent_Status::PROCESSING;
		$intent_metadata     = [ 'order_id' => (string) $order_id ];
		$charge_id           = 'ch_mock';
		$customer_id         = 'cus_mock';
		$intent_id           = 'pi_mock';
		$payment_method_id   = 'pm_mock';
		$token               = WC_Helper_Token::create_token( $payment_method_id );

		// Supply the order with the intent id so that it can be retrieved during the redirect payment processing.
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		$card_method = $this->payment_methods['card'];

		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status'   => $intent_status,
				'metadata' => $intent_metadata,
			]
		);

		$mock_gateway->expects( $this->once() )
			->method( 'manage_customer_details_for_order' )
			->will(
				$this->returnValue( [ $user, $customer_id ] )
			);

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $payment_intent );

		$this->mock_token_service->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->will(
				$this->returnValue( $token )
			);

		$mock_gateway->expects( $this->any() )
			->method( 'get_selected_payment_method' )
			->willReturn( $card_method );

		// Simulate is_changing_payment_method_for_subscription being true so that is_enabled_at_checkout() checks if the payment method is reusable().
		$_GET['change_payment_method'] = 10;
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) {
				// Only the subscription id (10), not the order being completed, is a subscription.
				return is_numeric( $order ) && 10 === (int) $order;
			}
		);

		$mock_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		$result_order = wc_get_order( $order_id );
		$note         = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];

		$this->assertStringContainsString( 'authorized', $note->content );
		$this->assertEquals( $intent_id, $result_order->get_meta( '_intent_id', true ) );
		$this->assertEquals( $charge_id, $result_order->get_meta( '_charge_id', true ) );
		$this->assertEquals( $intent_status, $result_order->get_meta( '_intention_status', true ) );
		$this->assertEquals( $payment_method_id, $result_order->get_meta( '_payment_method_id', true ) );
		$this->assertEquals( $customer_id, $result_order->get_meta( '_stripe_customer_id', true ) );
		$this->assertEquals( Order_Status::ON_HOLD, $result_order->get_status() );
		$this->assertEquals( 1, count( $result_order->get_payment_tokens() ) );
	}

	/**
	 * Builds a gateway mock that captures the redirect URL instead of exiting.
	 *
	 * @param string|null $redirect_url Filled with the redirected URL, passed by reference.
	 *
	 * @return WC_Payment_Gateway_WCPay|MockObject
	 */
	private function get_gateway_mock_intercepting_redirect( &$redirect_url ) {
		$mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->setConstructorArgs(
				[
					$this->mock_api_client,
					$this->mock_wcpay_account,
					$this->mock_customer_service,
					$this->mock_token_service,
					$this->mock_action_scheduler_service,
					$this->payment_methods['card'],
					[ $this->payment_methods ],
					$this->order_service,
					$this->mock_dpps,
					$this->mock_localization_service,
					$this->mock_fraud_service,
					$this->mock_duplicates_detection_service,
					$this->mock_rate_limiter,
				]
			)
			->onlyMethods( [ 'redirect_and_exit' ] )
			->getMock();

		$mock_gateway->expects( $this->once() )
			->method( 'redirect_and_exit' )
			->willReturnCallback(
				function ( $url ) use ( &$redirect_url ) {
					$redirect_url = $url;
				}
			);

		return $mock_gateway;
	}

	/**
	 * Runs process_redirect_payment() with an intent carrying the given last payment error,
	 * capturing the redirect URL instead of exiting.
	 *
	 * @param array       $last_payment_error The last payment error of the intent.
	 * @param string|null $redirect_url       Filled with the redirected URL, passed by reference.
	 *
	 * @return WC_Order The order after processing.
	 */
	private function process_redirect_payment_with_last_error( array $last_payment_error, &$redirect_url ): WC_Order {
		$intent_id           = 'pi_mock';
		$save_payment_method = false;

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();
		$order_id = $order->get_id();

		wp_get_current_user();

		$redirect_url = null;
		$mock_gateway = $this->get_gateway_mock_intercepting_redirect( $redirect_url );

		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
				'metadata'           => [ 'order_id' => (string) $order_id ],
				'last_payment_error' => $last_payment_error,
			]
		);

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $payment_intent );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( 'cus_mock' ) );

		$mock_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		return wc_get_order( $order_id );
	}

	/**
	 * Gets the combined text of all notes of an order.
	 *
	 * @param int $order_id The order ID.
	 *
	 * @return string
	 */
	private function get_order_notes_text( int $order_id ): string {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' ) );
	}

	/**
	 * A shopper can approve a redirect payment after the order was cancelled, which cancels its payment. The
	 * shopper is told nothing was charged instead of seeing the order received page, and the order is left as is.
	 */
	public function test_process_redirect_payment_with_cancelled_intent_keeps_order_cancelled_and_tells_shopper() {
		$intent_id = 'pi_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->set_status( Order_Status::CANCELLED );
		$order->save();
		$notes_before = $this->get_order_notes_text( $order->get_id() );

		wp_get_current_user();

		$redirect_url = null;
		$mock_gateway = $this->get_gateway_mock_intercepting_redirect( $redirect_url );

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'status'   => Intent_Status::CANCELED,
						'metadata' => [ 'order_id' => (string) $order->get_id() ],
					]
				)
			);

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$mock_gateway->process_redirect_payment( $order, $intent_id, false );

		$result_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cancelled', $result_order->get_status() );
		$this->assertSame( $notes_before, $this->get_order_notes_text( $result_order->get_id() ) );
		$this->assertEquals( wc_get_checkout_url(), $redirect_url );
		$notices = WC()->session->get( 'wc_notices' );
		$this->assertSame( 'This order was cancelled before its payment was completed, so you have not been charged.', $notices['error'][0]['notice'] );
	}

	/**
	 * A payment cancelled while its order is still pending, for example from the Stripe dashboard,
	 * cancels the order when the shopper returns, as before.
	 */
	public function test_process_redirect_payment_with_cancelled_intent_cancels_pending_order() {
		$intent_id = 'pi_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		wp_get_current_user();

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'status'   => Intent_Status::CANCELED,
						'metadata' => [ 'order_id' => (string) $order->get_id() ],
					]
				)
			);

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$this->card_gateway->process_redirect_payment( $order, $intent_id, false );

		$result_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cancelled', $result_order->get_status() );
		$this->assertStringContainsString( 'Payment authorization was successfully <strong>cancelled</strong>', $this->get_order_notes_text( $result_order->get_id() ) );
		$this->assertEmpty( WC()->session->get( 'wc_notices' )['error'] ?? [] );
	}

	public function test_process_redirect_payment_with_retryable_decline_keeps_order_pending() {
		$error_code    = 'payment_intent_authentication_failure';
		$error_message = 'The customer declined the payment.';
		$decline_code  = 'klarna_payment_declined';
		$doc_url       = 'https://docs.example.com/klarna-decline';

		$redirect_url = null;

		$result_order = $this->process_redirect_payment_with_last_error(
			[
				'code'         => $error_code,
				'message'      => $error_message,
				'decline_code' => $decline_code,
				'doc_url'      => $doc_url,
			],
			$redirect_url
		);

		// The order is left pending so the customer can retry with a different payment method.
		$this->assertEquals( Order_Status::PENDING, $result_order->get_status() );

		// The payment provider's error details are recorded in an order note, in the same
		// format as other payment failure notes.
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( 'A payment of', $note_text );
		$this->assertStringContainsString( '50.00', $note_text );
		$this->assertStringContainsString( '<strong>failed</strong> using WooPayments', $note_text );
		$this->assertStringContainsString( 'pi_mock', $note_text );
		$this->assertStringContainsString( 'With the following message: <code>The customer declined the payment.</code>', $note_text );
		$this->assertStringContainsString( 'Decline code: <code>klarna_payment_declined</code>', $note_text );
		$this->assertStringContainsString( '<a href="https://docs.example.com/klarna-decline" target="_blank" rel="noopener noreferrer">More information</a>', $note_text );

		// The customer is sent to the pay-for-order page to retry with a different payment method.
		$this->assertEquals( $result_order->get_checkout_payment_url(), $redirect_url );

		// A customer-facing error notice is shown.
		$notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $notices['error'] );
	}

	public function test_process_redirect_payment_with_retryable_decline_and_no_doc_url() {
		$error_code    = 'payment_intent_authentication_failure';
		$error_message = 'The customer declined the payment.';
		$decline_code  = 'klarna_payment_declined';

		$redirect_url = null;

		$result_order = $this->process_redirect_payment_with_last_error(
			[
				'code'         => $error_code,
				'message'      => $error_message,
				'decline_code' => $decline_code,
			],
			$redirect_url
		);

		// The order is left pending so the customer can retry with a different payment method.
		$this->assertEquals( Order_Status::PENDING, $result_order->get_status() );

		// The order note records the provider's message and decline code, without a doc URL.
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( 'A payment of', $note_text );
		$this->assertStringContainsString( '<strong>failed</strong> using WooPayments', $note_text );
		$this->assertStringContainsString( 'With the following message: <code>The customer declined the payment.</code>', $note_text );
		$this->assertStringContainsString( 'Decline code: <code>klarna_payment_declined</code>', $note_text );
		$this->assertStringNotContainsString( 'More information', $note_text );

		$this->assertEquals( $result_order->get_checkout_payment_url(), $redirect_url );
	}

	/**
	 * Test that a Klarna decline arriving with the payment attempt failed error code, as
	 * delivered by the payment_intent.payment_failed webhook, also leaves the order pending
	 * so the customer can retry with a different payment method.
	 */
	public function test_process_redirect_payment_with_retryable_klarna_attempt_failed_keeps_order_pending() {
		$redirect_url = null;

		$result_order = $this->process_redirect_payment_with_last_error(
			[
				'code'         => 'payment_intent_payment_attempt_failed',
				'message'      => 'The customer declined the payment.',
				'decline_code' => 'klarna_payment_declined',
				'doc_url'      => 'https://docs.example.com/klarna-decline',
			],
			$redirect_url
		);

		// The order is left pending so the customer can retry with a different payment method.
		$this->assertEquals( Order_Status::PENDING, $result_order->get_status() );

		// The payment provider's error details are recorded in an order note, in the same
		// format as other payment failure notes.
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( 'A payment of', $note_text );
		$this->assertStringContainsString( '<strong>failed</strong> using WooPayments', $note_text );
		$this->assertStringContainsString( 'With the following message: <code>The customer declined the payment.</code>', $note_text );
		$this->assertStringContainsString( 'Decline code: <code>klarna_payment_declined</code>', $note_text );
		$this->assertStringContainsString( '<a href="https://docs.example.com/klarna-decline" target="_blank" rel="noopener noreferrer">More information</a>', $note_text );

		// The customer is sent to the pay-for-order page to retry with a different payment method.
		$this->assertEquals( $result_order->get_checkout_payment_url(), $redirect_url );

		// A customer-facing error notice is shown.
		$notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $notices['error'] );
	}

	/**
	 * Data provider for provider decline codes that leave the order pending for a retry.
	 *
	 * @return array[] Test cases with the decline code.
	 */
	public function retryable_provider_decline_codes_provider(): array {
		return [
			'partner high risk customer' => [ 'partner_high_risk_customer' ],
			'partner generic decline'    => [ 'partner_generic_decline' ],
		];
	}

	/**
	 * Test that provider declines with a retryable decline code keep the order pending,
	 * so the customer can retry with a different payment method.
	 *
	 * @dataProvider retryable_provider_decline_codes_provider
	 *
	 * @param string $decline_code The decline code returned by the payment provider.
	 */
	public function test_process_redirect_payment_with_provider_decline_keeps_order_pending( string $decline_code ) {
		$error_code    = 'payment_method_provider_decline';
		$error_message = 'The payment provider declined the payment.';

		$redirect_url = null;

		$result_order = $this->process_redirect_payment_with_last_error(
			[
				'code'         => $error_code,
				'message'      => $error_message,
				'decline_code' => $decline_code,
			],
			$redirect_url
		);

		// The order is left pending so the customer can retry with a different payment method.
		$this->assertEquals( Order_Status::PENDING, $result_order->get_status() );

		// The payment provider's error details are recorded in an order note, in the same
		// format as other payment failure notes.
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( 'A payment of', $note_text );
		$this->assertStringContainsString( '<strong>failed</strong> using WooPayments', $note_text );
		$this->assertStringContainsString( 'With the following message: <code>The payment provider declined the payment.</code>', $note_text );
		$this->assertStringContainsString( '<code>' . $decline_code . '</code>', $note_text );

		// The customer is sent to the pay-for-order page to retry with a different payment method.
		$this->assertEquals( $result_order->get_checkout_payment_url(), $redirect_url );

		// A customer-facing error notice is shown.
		$notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $notices['error'] );
	}

	/**
	 * Data provider for last payment errors that are not retryable declines.
	 *
	 * @return array[] Test cases with the last payment error of the intent.
	 */
	public function non_retryable_last_payment_errors_provider(): array {
		return [
			'unknown provider decline code'                => [
				[
					'code'         => 'payment_method_provider_decline',
					'message'      => 'The payment provider declined the payment.',
					'decline_code' => 'some_other_decline',
				],
			],
			'klarna decline code with a wrong error code'  => [
				[
					'code'         => 'card_error',
					'message'      => 'The card was declined.',
					'decline_code' => 'klarna_payment_declined',
				],
			],
			'partner decline code with a wrong error code' => [
				[
					'code'         => 'card_error',
					'message'      => 'The card was declined.',
					'decline_code' => 'partner_high_risk_customer',
				],
			],
			'generic decline code'                         => [
				[
					'message'      => 'The payment could not be processed.',
					'decline_code' => 'generic_decline',
				],
			],
		];
	}

	/**
	 * Test that errors that are not retryable declines keep the previous behavior:
	 * the order is failed and the customer is sent back to the checkout page.
	 *
	 * @dataProvider non_retryable_last_payment_errors_provider
	 *
	 * @param array $last_payment_error The last payment error of the intent.
	 */
	public function test_process_redirect_payment_with_non_retryable_error_marks_order_failed( array $last_payment_error ) {
		$redirect_url = null;

		$result_order = $this->process_redirect_payment_with_last_error( $last_payment_error, $redirect_url );

		// Errors that are not retryable declines keep the previous behavior: the order is failed.
		$this->assertEquals( Order_Status::FAILED, $result_order->get_status() );

		// The note records the provider's decline details.
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( 'With the following message: <code>' . esc_html( $last_payment_error['message'] ) . '</code>', $note_text );
		$this->assertStringNotContainsString( 'UPE payment failed', $note_text );

		// The customer is sent back to the checkout page.
		$this->assertEquals( wc_get_checkout_url(), $redirect_url );
	}

	/**
	 * Test that an exception without the payment provider's error details, e.g. a failed request
	 * to the server, still fails the order with the generic failure message.
	 */
	public function test_process_redirect_payment_without_provider_error_marks_order_failed_with_generic_note() {
		$intent_id           = 'pi_mock';
		$save_payment_method = false;

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		wp_get_current_user();

		$redirect_url = null;
		$mock_gateway = $this->get_gateway_mock_intercepting_redirect( $redirect_url );

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Server unavailable', 'server_error', 500 ) );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		$mock_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		$result_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $result_order->get_status() );
		$note_text = $this->get_order_notes_text( $result_order->get_id() );
		$this->assertStringContainsString( 'UPE payment failed: Server unavailable', $note_text );
		$this->assertStringNotContainsString( 'With the following message', $note_text );
		$this->assertEquals( wc_get_checkout_url(), $redirect_url );
	}

	/**
	 * Test that a retryable decline does not duplicate the order note when the customer
	 * returns from the payment provider's page after the webhook already recorded the failure.
	 */
	public function test_process_redirect_payment_with_retryable_decline_does_not_duplicate_the_note() {
		$intent_id           = 'pi_mock';
		$save_payment_method = false;

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();
		$order_id = $order->get_id();

		wp_get_current_user();

		$redirect_url = null;
		$mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->setConstructorArgs(
				[
					$this->mock_api_client,
					$this->mock_wcpay_account,
					$this->mock_customer_service,
					$this->mock_token_service,
					$this->mock_action_scheduler_service,
					$this->payment_methods['card'],
					[ $this->payment_methods ],
					$this->order_service,
					$this->mock_dpps,
					$this->mock_localization_service,
					$this->mock_fraud_service,
					$this->mock_duplicates_detection_service,
					$this->mock_rate_limiter,
				]
			)
			->onlyMethods( [ 'redirect_and_exit' ] )
			->getMock();

		$mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'redirect_and_exit' )
			->willReturnCallback(
				function ( $url ) use ( &$redirect_url ) {
					$redirect_url = $url;
				}
			);

		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
				'metadata'           => [ 'order_id' => (string) $order_id ],
				'last_payment_error' => [
					'code'         => 'payment_intent_authentication_failure',
					'message'      => 'The customer declined the payment.',
					'decline_code' => 'klarna_payment_declined',
					'doc_url'      => 'https://docs.example.com/klarna-decline',
				],
			]
		);

		// Each call to process_redirect_payment() sends its own Get_Intention request.
		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $payment_intent );
		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $payment_intent );

		$this->mock_customer_service
			->expects( $this->exactly( 2 ) )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( 'cus_mock' ) );

		$mock_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );
		$mock_gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );

		// The note is added only once, and the order is left pending for a retry.
		$note_text = $this->get_order_notes_text( $order_id );
		$this->assertSame( 1, substr_count( $note_text, 'A payment of' ) );
		$this->assertSame( 1, substr_count( $note_text, 'Decline code: <code>klarna_payment_declined</code>' ) );
		$this->assertEquals( Order_Status::PENDING, wc_get_order( $order_id )->get_status() );
	}

	/**
	 * Data provider for BNPL failures reported by both the webhook and the redirect return.
	 *
	 * @return array[] Test cases with the payment method type, decline code, whether the webhook
	 *                 arrives first, the expected order status and whether the customer returns to the pay-for-order page.
	 */
	public function bnpl_failure_reported_twice_provider(): array {
		return [
			'retryable klarna decline, webhook first'  => [ Payment_Method::KLARNA, 'klarna_payment_declined', true, 'pending', true ],
			'retryable klarna decline, redirect first' => [ Payment_Method::KLARNA, 'klarna_payment_declined', false, 'pending', true ],
			'non-retryable afterpay decline, webhook first' => [ Payment_Method::AFTERPAY, 'generic_decline', true, 'failed', false ],
			'non-retryable afterpay decline, redirect first' => [ Payment_Method::AFTERPAY, 'generic_decline', false, 'failed', false ],
		];
	}

	/**
	 * A BNPL failure reported by both the webhook and the redirect return must result in a single
	 * failure note, whichever arrives first, and the order status must not depend on the order.
	 *
	 * @dataProvider bnpl_failure_reported_twice_provider
	 *
	 * @param string $payment_method_type     The BNPL payment method type.
	 * @param string $decline_code            The decline code of the last payment error.
	 * @param bool   $webhook_first           Whether the webhook arrives before the customer returns.
	 * @param string $expected_status         The expected order status.
	 * @param bool   $expect_pay_for_order    Whether the customer is sent to the pay-for-order page.
	 */
	public function test_bnpl_failure_reported_by_webhook_and_redirect_adds_a_single_note(
		string $payment_method_type,
		string $decline_code,
		bool $webhook_first,
		string $expected_status,
		bool $expect_pay_for_order
	) {
		$intent_id           = 'pi_mock';
		$payment_method_id   = 'pm_mock';
		$save_payment_method = false;
		$error               = [
			'code'           => 'payment_intent_payment_attempt_failed',
			'message'        => 'The customer has terminated the authorization flow.',
			'decline_code'   => $decline_code,
			'doc_url'        => 'https://docs.example.com/decline',
			'payment_method' => [
				'id'   => $payment_method_id,
				'type' => $payment_method_type,
			],
		];

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_payment_method_id', $payment_method_id );
		$order->save();
		$order_id = $order->get_id();

		$intent    = WC_Helper_Intention::create_intention(
			[
				'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
				'metadata'           => [ 'order_id' => (string) $order_id ],
				'last_payment_error' => $error,
			]
		);
		$charge_id = $intent->get_charge()->get_id();

		$db = $this->createMock( WC_Payments_DB::class );
		$db->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_mock' )
			->willReturn( $order );

		$webhook         = new WC_Payments_Webhook_Processing_Service(
			$this->mock_api_client,
			$db,
			$this->mock_wcpay_account,
			$this->createMock( WC_Payments_Remote_Note_Service::class ),
			$this->order_service,
			$this->createMock( WC_Payments_In_Person_Payments_Receipts_Service::class ),
			$this->card_gateway,
			$this->mock_cache,
			$this->createMock( WC_Payments_Onboarding_Service::class ),
			$this->mock_token_service
		);
		$process_webhook = function () use ( $webhook, $intent_id, $order_id, $charge_id, $error ) {
			$webhook->process(
				[
					'id'       => 'evt_mock',
					'type'     => 'payment_intent.payment_failed',
					'livemode' => WC_Payments::mode()->is_live(),
					'data'     => [
						'object' => [
							'id'                 => $intent_id,
							'metadata'           => [ 'order_id' => (string) $order_id ],
							'charges'            => [ 'data' => [ [ 'id' => $charge_id ] ] ],
							'last_payment_error' => $error,
						],
					],
				]
			);
		};

		wp_get_current_user();
		$redirect_url = null;
		$gateway      = $this->get_gateway_mock_intercepting_redirect( $redirect_url );
		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );
		$this->mock_customer_service->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_mock' );

		if ( $webhook_first ) {
			$process_webhook();
			// The webhook only notes the failure, it doesn't change the order status.
			$this->assertSame( 'pending', wc_get_order( $order_id )->get_status() );
			$this->assertCount( 1, wc_get_order_notes( [ 'order_id' => $order_id ] ) );
			$gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );
		} else {
			$gateway->process_redirect_payment( $order, $intent_id, $save_payment_method );
			$process_webhook();
		}

		$note_text = $this->get_order_notes_text( $order_id );
		$this->assertSame( 1, substr_count( $note_text, '<strong>failed</strong>' ) );
		$this->assertSame( 1, substr_count( $note_text, "Decline code: <code>{$decline_code}</code>" ) );
		$this->assertStringNotContainsString( 'UPE payment failed', $note_text );
		// Besides the failure note, a failed order only gets the status change note.
		$this->assertCount( 'failed' === $expected_status ? 2 : 1, wc_get_order_notes( [ 'order_id' => $order_id ] ) );
		$this->assertSame( $expected_status, wc_get_order( $order_id )->get_status() );
		$this->assertSame( $expect_pay_for_order ? $order->get_checkout_payment_url() : wc_get_checkout_url(), $redirect_url );
	}

	public function test_get_payment_methods_with_post_request_context() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$_POST['payment_method'] = 'woocommerce_payments';

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );

		unset( $_POST['payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public function test_get_payment_methods_without_post_request_context() {
		$token               = WC_Helper_Token::create_token( 'pm_mock' );
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order, null, $token );

		unset( $_POST['payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );
	}

	/**
	 * A Store API request can post no payment_method and no saved token. The types stay empty, as before the
	 * change, and the payments server decides what to accept.
	 */
	public function test_get_payment_method_types_is_empty_without_posted_payment_method_or_token() {
		$payment_information = new Payment_Information( 'pm_mock', WC_Helper_Order::create_order() );

		unset( $_POST['payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification

		$this->assertSame( [], $this->card_gateway->get_payment_method_types( $payment_information ) );
		$this->assertSame( [], $this->get_gateway( Payment_Method::SEPA )->get_payment_method_types( $payment_information ) );
	}

	/**
	 * Renewals and the card setup intent request post nothing, and the card gateway still creates a card intent.
	 */
	public function test_get_payment_method_to_use_for_intent_is_card_without_posted_payment_method() {
		unset( $_POST['payment_method'] ); // phpcs:ignore WordPress.Security.NonceVerification

		$this->assertSame( 'card', $this->card_gateway->get_payment_method_to_use_for_intent() );
	}

	/**
	 * A split gateway follows its own payment method whatever the request posts, including the card values the
	 * card gateway accepts as aliases.
	 *
	 * @dataProvider provider_payment_method_posted_to_a_split_gateway
	 *
	 * @param string $posted_payment_method The payment_method value the client posted.
	 */
	public function test_split_gateway_uses_its_own_payment_method_whatever_is_posted( string $posted_payment_method ) {
		$sepa_gateway        = $this->get_gateway( Payment_Method::SEPA );
		$payment_information = new Payment_Information( 'pm_mock', WC_Helper_Order::create_order() );

		$_POST['payment_method'] = $posted_payment_method;

		$this->assertSame( [ 'sepa_debit' ], $sepa_gateway->get_payment_method_types( $payment_information ) );
		$this->assertSame( 'sepa_debit', $sepa_gateway->get_payment_method_to_use_for_intent() );
	}

	/**
	 * The card aliases are exempt from the mismatch log only on the card gateway; a split gateway logs them.
	 *
	 * @dataProvider provider_payment_method_posted_to_a_split_gateway
	 *
	 * @param string $posted_payment_method The payment_method value the client posted.
	 * @param int    $expected_warnings     How many warnings naming the posted value the split gateway logs.
	 */
	public function test_split_gateway_logs_a_posted_payment_method_of_another_gateway( string $posted_payment_method, int $expected_warnings ) {
		$sepa_gateway = $this->get_gateway( Payment_Method::SEPA );
		$this->set_payment_gateway_map( [ Payment_Method::SEPA => $sepa_gateway ] );
		$order    = WC_Helper_Order::create_order();
		$warnings = $this->capture_warnings();

		$_POST = [
			'wcpay-payment-method' => 'pm_mock',
			'payment_method'       => $posted_payment_method,
		];

		$this->get_fraud_prevention_service_mock()
			->method( 'is_enabled' )
			->willReturn( false );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->method( 'format_response' )
			->willThrowException( new API_Exception( 'Error', 'error', 500 ) );

		$sepa_gateway->process_payment( $order->get_id() );

		$this->assertCount( $expected_warnings, $this->filter_warnings_naming( $warnings, $posted_payment_method ) );
	}

	/**
	 * Payment method values posted to the SEPA gateway, and how many mismatch warnings each logs.
	 *
	 * @return array
	 */
	public function provider_payment_method_posted_to_a_split_gateway(): array {
		return [
			'express checkout card type' => [ 'card', 1 ],
			'card gateway ID'            => [ 'woocommerce_payments', 1 ],
			'Apple Pay gateway ID'       => [ 'woocommerce_payments_apple_pay', 1 ],
			'Google Pay gateway ID'      => [ 'woocommerce_payments_google_pay', 1 ],
			'another split gateway ID'   => [ 'woocommerce_payments_klarna', 1 ],
			'this gateway ID'            => [ 'woocommerce_payments_sepa_debit', 0 ],
		];
	}

	public function test_get_payment_methods_from_gateway_id_upe() {
		WC_Helper_Order::create_order();

		$gateway = WC_Payments::get_gateway();

		$payment_methods = $this->card_gateway->get_payment_methods_from_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . Payment_Method::BANCONTACT );
		$this->assertSame( [ Payment_Method::BANCONTACT ], $payment_methods );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => [
						'link_payments' => 'active',
						'card_payments' => 'active',
					],
					'capability_requirements' => [
						'link_payments' => [],
						'card_payments' => [],
					],
				]
			);
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::LINK, Payment_Method::CARD ];
		WC_Payments::set_gateway( $this->card_gateway );
		$payment_methods = $this->card_gateway->get_payment_methods_from_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->assertSame( [ Payment_Method::CARD, Payment_Method::LINK ], $payment_methods );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::CARD ];
		$payment_methods = $this->card_gateway->get_payment_methods_from_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );

		WC_Payments::set_gateway( $gateway );
	}

	public function test_get_payment_methods_from_gateway_id_returns_card_for_apple_pay_and_google_pay() {
		$gateway = WC_Payments::get_gateway();

		// Apple Pay and Google Pay are wrappers around card payments for Stripe.
		$payment_methods = $this->card_gateway->get_payment_methods_from_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_apple_pay' );
		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );

		$payment_methods = $this->card_gateway->get_payment_methods_from_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_google_pay' );
		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );

		// Amazon Pay uses its own payment method, not card.
		$payment_methods = $this->card_gateway->get_payment_methods_from_gateway_id( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_amazon_pay' );
		$this->assertSame( [ 'amazon_pay' ], $payment_methods );

		WC_Payments::set_gateway( $gateway );
	}

	public function test_display_gateway_html() {
		foreach ( $this->get_gateways() as $gateway ) {
			/**
			* This tests each payment method output separately without concatenating the output
			* into 1 single buffer. Each iteration has 1 assertion.
			*/
			ob_start();
			$gateway->display_gateway_html();
			$actual_output = ob_get_contents();
			ob_end_clean();

			$this->assertStringContainsString( '<div class="wcpay-upe-element" data-payment-method-type="' . $gateway->get_payment_method()->get_id() . '"></div>', $actual_output );
		}
	}

	public function test_should_not_use_stripe_platform_on_checkout_page_for_non_card() {
		$this->set_up_paid_platform_checkout();
		$this->card_gateway->update_option( 'platform_checkout', 'yes' );
		$this->assertTrue( $this->card_gateway->should_use_stripe_platform_on_checkout_page() );

		foreach ( $this->get_gateways( [ Payment_Method::CARD ] ) as $gateway ) {
			$gateway->update_option( 'platform_checkout', 'yes' );
			$this->assertFalse( $gateway->should_use_stripe_platform_on_checkout_page(), $gateway->id );
		}
	}

	public function test_attach_exchange_info_to_order_with_no_conversion() {
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		$this->card_gateway->attach_exchange_info_to_order( $order, $charge_id );

		// The meta key should not be set.
		$this->assertEquals( '', $order->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_attach_exchange_info_to_order_with_different_account_currency_no_conversion() {
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'jpy' );

		$this->card_gateway->attach_exchange_info_to_order( $order, $charge_id );

		// The meta key should not be set.
		$this->assertEquals( '', $order->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_attach_exchange_info_to_order_with_zero_decimal_order_currency() {
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->set_currency( Currency_Code::JAPANESE_YEN );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );

		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'id'                  => 'ch_123456',
					'amount'              => 4500,
					'balance_transaction' => [
						'amount'        => 4450,
						'fee'           => 50,
						'currency'      => Currency_Code::UNITED_STATES_DOLLAR,
						'exchange_rate' => 0.9414,
					],
				]
			);

		$this->card_gateway->attach_exchange_info_to_order( $order, $charge_id );
		$this->assertEquals( 0.009414, $order->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_attach_exchange_info_to_order_with_different_order_currency() {
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->set_currency( Currency_Code::EURO );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'id'                  => 'ch_123456',
					'amount'              => 4500,
					'balance_transaction' => [
						'amount'        => 4450,
						'fee'           => 50,
						'currency'      => Currency_Code::UNITED_STATES_DOLLAR,
						'exchange_rate' => 0.853,
					],
				]
			);

		$this->card_gateway->attach_exchange_info_to_order( $order, $charge_id );
		$this->assertEquals( 0.853, $order->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_attach_exchange_info_to_order_fetches_the_requested_charge_when_another_was_remembered() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::EURO );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		// A reused gateway (CLI, cron, renewals) still remembers the previous intent's charge, with its own rate.
		$intent_charge = new ReflectionProperty( $this->card_gateway, 'intent_charge' );
		$intent_charge->setAccessible( true );
		$intent_charge->setValue(
			$this->card_gateway,
			WC_Helper_Intention::create_charge(
				[
					'id'                  => 'ch_previous',
					'balance_transaction' => [
						'id'            => 'txn_previous',
						'exchange_rate' => 0.65,
					],
				]
			)
		);

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.853 ] ] );

		$this->card_gateway->attach_exchange_info_to_order( $order, 'ch_mock' );

		$this->assertEquals( 0.853, wc_get_order( $order->get_id() )->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_attach_exchange_info_to_order_fetches_the_charge_when_its_request_filter_has_a_callback() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::EURO );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		// The intent's charge carries a usable rate, which would normally save the fetch.
		$intent_charge = new ReflectionProperty( $this->card_gateway, 'intent_charge' );
		$intent_charge->setAccessible( true );
		$intent_charge->setValue(
			$this->card_gateway,
			WC_Helper_Intention::create_charge( [ 'balance_transaction' => [ 'exchange_rate' => 0.65 ] ] )
		);

		$filter_calls = 0;
		add_filter(
			'wcpay_get_charge_request',
			function ( $request ) use ( &$filter_calls ) {
				++$filter_calls;
				return $request;
			}
		);
		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( [ 'balance_transaction' => [ 'exchange_rate' => 0.853 ] ] );

		$this->card_gateway->attach_exchange_info_to_order( $order, 'ch_mock' );

		$this->assertSame( 1, $filter_calls );
		$this->assertEquals( 0.853, wc_get_order( $order->get_id() )->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	/**
	 * The gateway must not keep the intent charge once the exchange rate is attached, whichever way that returns.
	 *
	 * @dataProvider provider_attach_exchange_info_to_order_return_paths
	 *
	 * @param string $charge_id        ID of the charge to attach the exchange rate from.
	 * @param string $order_currency   The order currency.
	 * @param string $account_currency The account default currency.
	 */
	public function test_attach_exchange_info_to_order_clears_the_intent_charge( string $charge_id, string $order_currency, string $account_currency ) {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );
		$order->save();

		$this->mock_wcpay_account
			->method( 'get_account_default_currency' )
			->willReturn( $account_currency );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$intent_charge = new ReflectionProperty( $this->card_gateway, 'intent_charge' );
		$intent_charge->setAccessible( true );
		$intent_charge->setValue(
			$this->card_gateway,
			WC_Helper_Intention::create_charge( [ 'balance_transaction' => [ 'exchange_rate' => 0.65 ] ] )
		);

		$this->card_gateway->attach_exchange_info_to_order( $order, $charge_id );

		$this->assertNull( $intent_charge->getValue( $this->card_gateway ) );
	}

	/**
	 * Each way attach_exchange_info_to_order() can return.
	 *
	 * @return array
	 */
	public function provider_attach_exchange_info_to_order_return_paths(): array {
		return [
			'no charge ID'                        => [ '', Currency_Code::EURO, 'usd' ],
			'store and account currencies differ' => [ 'ch_mock', Currency_Code::EURO, 'eur' ],
			'order in the account currency'       => [ 'ch_mock', Currency_Code::UNITED_STATES_DOLLAR, 'usd' ],
			'rate read from the intent charge'    => [ 'ch_mock', Currency_Code::EURO, 'usd' ],
		];
	}

	public function test_attach_exchange_info_to_order_swallows_charge_lookup_failure() {
		// The Stripe exchange rate is analytics-only enrichment (the _wcpay_multi_currency_order_exchange_rate
		// meta is the reporting fallback), so a Get_Charge failure must not propagate and break the
		// payment-completion flow that calls this. WOOPMNT-6209.
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->set_currency( 'EUR' );
		$order->save();

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		$charge_request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_mock' );
		$charge_request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new \Exception( 'server unavailable' ) );

		// Must not throw — a failed exchange-rate lookup cannot block checkout.
		$this->card_gateway->attach_exchange_info_to_order( $order, $charge_id );

		// And no exchange-rate meta is written on failure.
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_save_payment_method_checkbox_displayed() {
		// Use a callback to get and test the output (also suppresses the output buffering being printed to the CLI).
		$this->setOutputCallback(
			function ( $output ) {
				$input_element = preg_match_all( '/.*<input.*id="wc-woocommerce_payments-new-payment-method".*\/>.*/', $output );
				$parent_div    = preg_match_all( '/<div >.*<\/div>/s', $output );

				$this->assertSame( 1, $input_element );
				$this->assertSame( 1, $parent_div );
			}
		);

		$this->card_gateway->save_payment_method_checkbox();
	}

	public function test_save_payment_method_checkbox_not_displayed_when_force_checked() {
		$this->setOutputCallback(
			function ( $output ) {
				$input_element = preg_match_all( '/.*<input.*id="wc-woocommerce_payments-new-payment-method".*\/>.*/', $output );
				$parent_div    = preg_match_all( '/<div style="display:none;">.*<\/div>/s', $output );

				$this->assertSame( 1, $input_element );
				$this->assertSame( 1, $parent_div );
			}
		);

		$this->card_gateway->save_payment_method_checkbox( true );
	}

	public function test_save_payment_method_checkbox_not_displayed_when_stripe_platform_account_used() {
		$this->set_up_paid_platform_checkout();
		$this->card_gateway->update_option( 'platform_checkout', 'yes' );

		$this->setOutputCallback(
			function ( $output ) {
				$input_element = preg_match_all( '/.*<input.*id="wc-woocommerce_payments-new-payment-method".*\/>.*/', $output );
				$parent_div    = preg_match_all( '/<div style="display:none;">.*<\/div>/s', $output );

				$this->assertSame( 1, $input_element );
				$this->assertSame( 1, $parent_div );
			}
		);

		$this->card_gateway->save_payment_method_checkbox( false );
	}

	public function test_capture_charge_success() {
		$order    = $this->create_capture_order();
		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_method_title( 'Flat rate' );
		$shipping->set_total( '10' );
		$order->add_item( $shipping );
		$order->calculate_totals( false );

		$sent = [];
		$this->intercept_capture( $sent, $order, 6000 );

		$result = $this->card_gateway->capture_charge(
			$order,
			true,
			[
				'customer_name' => 'Card Reader Customer',
				'reader_ID'     => 'wisepad',
			]
		);

		$this->assertSame( 'intentions/pi_mock/capture', $sent[0]['api'] );
		$this->assertSame( 6000, $sent[0]['params']['amount_to_capture'] );
		$this->assertSame( 'Card Reader Customer', $sent[0]['params']['metadata']['customer_name'] ?? null );
		$this->assertSame( 'wisepad', $sent[0]['params']['metadata']['reader_ID'] ?? null );
		$this->assertSame( 'buyer@example.test', $sent[0]['params']['metadata']['customer_email'] ?? null );
		$this->assertSame( $order->get_id(), $sent[0]['params']['metadata']['order_id'] );
		$this->assertSame( 'Test mug', $sent[0]['params']['level3']['line_items'][0]->product_description ?? null );
		$this->assertSame( 5000, $sent[0]['params']['level3']['line_items'][0]->unit_cost );
		$this->assertSame( 1000, $sent[0]['params']['level3']['shipping_amount'] );
		$this->assert_successful_capture( $order, $result, 'pi_mock', '/(?<![+\x{2212}0-9-])\$60\.00(?![.,]?[0-9])/u' );
	}

	public function test_capture_charge_success_non_usd() {
		$order = $this->create_capture_order( Currency_Code::JAPANESE_YEN, '2450', 'pi_capture_jpy' );

		$sent = [];
		$this->intercept_capture( $sent, $order, 2450 );

		$result = $this->card_gateway->capture_charge( $order );

		$this->assertSame( 'intentions/pi_capture_jpy/capture', $sent[0]['api'] );
		$this->assertSame( 2450, $sent[0]['params']['amount_to_capture'] );
		$this->assert_successful_capture( $order, $result, 'pi_capture_jpy', '/(?<![+\x{2212}0-9-])¥2,450(?:\.00)?(?![.,]?[0-9])/u' );
	}

	public function test_capture_charge_failure() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );

		$mock_intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_CAPTURE ] );

		$capture_intent_request = $this->mock_wcpay_request( Capture_Intention::class, 1, $intent_id );
		$capture_intent_request->expects( $this->once() )
			->method( 'set_amount_to_capture' )
			->with( $mock_intent->get_amount() );
		$capture_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$result = $this->card_gateway->capture_charge( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		// Assert the returned data contains fields required by the REST endpoint.
		$this->assertEquals(
			[
				'status'        => Intent_Status::REQUIRES_CAPTURE,
				'id'            => $intent_id,
				'message'       => null,
				'http_code'     => 502,
				'error_code'    => null,
				'extra_details' => [],
			],
			$result
		);
		$this->assertStringContainsString( 'failed', $note->content );
		$this->assertStringContainsString( wc_price( $order->get_total() ), $note->content );
		$this->assertEquals( Intent_Status::REQUIRES_CAPTURE, $order->get_meta( '_intention_status', true ) );
		$this->assertEquals( Order_Status::ON_HOLD, $order->get_status() );
	}

	public function test_capture_charge_failure_non_usd() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );
		$order->set_currency( Currency_Code::EURO );

		$mock_intent = WC_Helper_Intention::create_intention(
			[
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'currency' => 'eur',
			]
		);

		$capture_intent_request = $this->mock_wcpay_request( Capture_Intention::class, 1, $intent_id );
		$capture_intent_request->expects( $this->once() )
			->method( 'set_amount_to_capture' )
			->with( $mock_intent->get_amount() );
		$capture_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$result = $this->card_gateway->capture_charge( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		$note_currency = WC_Payments_Explicit_Price_Formatter::get_explicit_price( wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ), $order );

		// Assert the returned data contains fields required by the REST endpoint.
		$this->assertEquals(
			[
				'status'        => Intent_Status::REQUIRES_CAPTURE,
				'id'            => $intent_id,
				'message'       => null,
				'http_code'     => 502,
				'error_code'    => null,
				'extra_details' => [],
			],
			$result
		);
		$this->assertStringContainsString( 'failed', $note->content );
		$this->assertStringContainsString( $note_currency, $note->content );
		$this->assertEquals( Intent_Status::REQUIRES_CAPTURE, $order->get_meta( '_intention_status', true ) );
		$this->assertEquals( Order_Status::ON_HOLD, $order->get_status() );
	}

	public function test_capture_charge_api_failure() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );

		$mock_intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_CAPTURE ] );

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->exactly( 1 ) )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$capture_intent_request = $this->mock_wcpay_request( Capture_Intention::class, 1, $intent_id );
		$capture_intent_request->expects( $this->once() )
			->method( 'set_amount_to_capture' )
			->with( $mock_intent->get_amount() );
		$capture_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'test exception', 'server_error', 500 ) ) );

		$result = $this->card_gateway->capture_charge( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		// Assert the returned data contains fields required by the REST endpoint.
		$this->assertEquals(
			[
				'status'        => 'failed',
				'id'            => $intent_id,
				'message'       => 'test exception',
				'http_code'     => 500,
				'error_code'    => 'server_error',
				'extra_details' => [],
			],
			$result
		);
		$this->assertStringContainsString( 'failed', $note->content );
		$this->assertStringContainsString( 'test exception', $note->content );
		$this->assertStringContainsString( wc_price( $order->get_total() ), $note->content );
		$this->assertEquals( Intent_Status::REQUIRES_CAPTURE, $order->get_meta( '_intention_status', true ) );
		$this->assertEquals( Order_Status::ON_HOLD, $order->get_status() );
	}

	public function test_capture_charge_api_failure_non_usd() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );
		WC_Payments_Utils::set_order_intent_currency( $order, Currency_Code::EURO );

		$mock_intent = WC_Helper_Intention::create_intention(
			[
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'currency' => 'jpy',
			]
		);

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->exactly( 1 ) )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$capture_intent_request = $this->mock_wcpay_request( Capture_Intention::class, 1, $intent_id );
		$capture_intent_request->expects( $this->once() )
			->method( 'set_amount_to_capture' )
			->with( $mock_intent->get_amount() );
		$capture_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'test exception', 'server_error', 500 ) ) );

		$result = $this->card_gateway->capture_charge( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		$note_currency = WC_Payments_Explicit_Price_Formatter::get_explicit_price( wc_price( $order->get_total(), [ 'currency' => $order->get_currency() ] ), $order );

		// Assert the returned data contains fields required by the REST endpoint.
		$this->assertEquals(
			[
				'status'        => 'failed',
				'id'            => $intent_id,
				'message'       => 'test exception',
				'http_code'     => 500,
				'error_code'    => 'server_error',
				'extra_details' => [],
			],
			$result
		);
		$this->assertStringContainsString( 'failed', $note->content );
		$this->assertStringContainsString( 'test exception', $note->content );
		$this->assertStringContainsString( $note_currency, $note->content );
		$this->assertEquals( Intent_Status::REQUIRES_CAPTURE, $order->get_meta( '_intention_status', true ) );
		$this->assertEquals( Order_Status::ON_HOLD, $order->get_status() );
	}

	public function test_capture_charge_expired() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );

		$mock_intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] );

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->exactly( 1 ) )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$capture_intent_request = $this->mock_wcpay_request( Capture_Intention::class, 1, $intent_id );
		$capture_intent_request->expects( $this->once() )
			->method( 'set_amount_to_capture' )
			->with( $mock_intent->get_amount() );
		$capture_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'test exception', 'server_error', 500 ) ) );

		$result = $this->card_gateway->capture_charge( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		// Assert the returned data contains fields required by the REST endpoint.
		$this->assertEquals(
			[
				'status'        => 'failed',
				'id'            => $intent_id,
				'message'       => 'test exception',
				'http_code'     => 500,
				'error_code'    => 'server_error',
				'extra_details' => [],
			],
			$result
		);
		$this->assertStringContainsString( 'expired', $note->content );
		$this->assertSame( Intent_Status::CANCELED, $order->get_meta( '_intention_status', true ) );
		$this->assertSame( Order_Status::FAILED, $order->get_status() );
	}

	public function test_capture_charge_without_level3() {
		$order = $this->create_capture_order();
		$sent  = [];
		$this->intercept_capture( $sent, $order, 5000 );

		$result = $this->card_gateway->capture_charge( $order, false );

		$this->assertSame( 'intentions/pi_mock/capture', $sent[0]['api'] );
		$this->assertSame( 5000, $sent[0]['params']['amount_to_capture'] );
		$this->assertSame( [], $sent[0]['params']['level3'] );
		$this->assert_successful_capture( $order, $result, 'pi_mock', '/(?<![+\x{2212}0-9-])\$50\.00(?![.,]?[0-9])/u' );
	}

	/**
	 * @dataProvider capture_payment_method_provider
	 */
	public function test_capture_charge_uses_authorized_method_for_level3( string $gateway_id, ?string $authorized_method, bool $expect_level3 ) {
		$order = $this->create_capture_order();
		$order->set_payment_method( $gateway_id );
		$order->save();
		if ( null !== $authorized_method ) {
			$this->order_service->store_payment_method_details( $order, [ 'type' => $authorized_method ] );
		}
		$sent = [];
		$this->intercept_capture( $sent, $order, 5000, $authorized_method ?? Payment_Method::KLARNA );

		$result = $this->card_gateway->capture_charge( $order );

		$this->assertSame( 'succeeded', $result['status'] );
		$this->assertSame( $expect_level3, ! empty( $sent[0]['params']['level3'] ) );
	}

	public function capture_payment_method_provider(): array {
		$card_gateway   = WC_Payment_Gateway_WCPay::GATEWAY_ID;
		$klarna_gateway = $card_gateway . '_' . Payment_Method::KLARNA;

		return [
			'Klarna without cached details' => [ $klarna_gateway, null, false ],
			'Klarna changed to card'        => [ $card_gateway, Payment_Method::KLARNA, false ],
			'card changed to Klarna'        => [ $klarna_gateway, Payment_Method::CARD, true ],
		];
	}

	/**
	 * Check the merchant's capture result, note and saved order state.
	 *
	 * @param WC_Order $order          Captured order.
	 * @param array    $result         Merchant action response.
	 * @param string   $intent_id      Expected processor intent ID.
	 * @param string   $amount_pattern Expected formatted note amount.
	 */
	private function assert_successful_capture( WC_Order $order, array $result, string $intent_id, string $amount_pattern ): void {
		$order = wc_get_order( $order->get_id() );
		$notes = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);
		$this->assertSame(
			[
				// Pin the status returned to the capture caller independently of the intent fixture.
				'status'        => 'succeeded',
				'id'            => $intent_id,
				'message'       => null,
				'http_code'     => 200,
				'error_code'    => null,
				'extra_details' => [],
			],
			$result
		);
		$this->assertStringContainsString( 'successfully captured', $notes[0]->content );
		$note_text = html_entity_decode( wp_strip_all_tags( $notes[0]->content ) );
		$this->assertMatchesRegularExpression( $amount_pattern, $note_text );
		$this->assertStringContainsString( $intent_id, $note_text );
		// Capture keeps the charge ID saved at authorization.
		$this->assertSame( 'ch_mock', $order->get_meta( '_charge_id', true ) );
		$this->assertSame( 'succeeded', $order->get_meta( '_intention_status', true ) );
		$this->assertSame( 'processing', $order->get_status() );
	}

	/**
	 * Set up a US merchant's authorized order with a shippable item that qualifies for Level 3.
	 *
	 * @param string $currency Order currency.
	 * @param string $total    Order amount in major units.
	 * @param string $intent_id Open authorization.
	 * @return WC_Order
	 */
	private function create_capture_order( string $currency = Currency_Code::UNITED_STATES_DOLLAR, string $total = '50', string $intent_id = 'pi_mock' ): WC_Order {
		$product = new WC_Product_Simple();
		$product->set_name( 'Test mug' );
		$product->set_regular_price( $total );
		$product->save();

		$item = new WC_Order_Item_Product();
		$item->set_product( $product );
		$item->set_subtotal( $total );
		$item->set_total( $total );

		$order = new WC_Order();
		$order->set_currency( $currency );
		$order->set_transaction_id( $intent_id );
		$order->set_billing_first_name( 'Store' );
		$order->set_billing_last_name( 'Customer' );
		$order->set_billing_email( 'buyer@example.test' );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', 'ch_mock' );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->set_status( Order_Status::ON_HOLD );
		$order->add_item( $item );
		$order->set_total( $total );
		$order->save();

		$container = wcpay_get_test_container();
		$container->reset_replacement( OrderService::class );
		$this->mock_wcpay_account->method( 'get_account_country' )->willReturn( Country_Code::UNITED_STATES );
		$container->replace(
			Level3Service::class,
			new Level3Service( $container->get( OrderService::class ), $this->mock_wcpay_account, $container->get( LegacyProxy::class ) )
		);
		return $order;
	}

	/**
	 * Supply the processor response while recording the real capture request.
	 *
	 * @param array    $sent           Outgoing capture details.
	 * @param WC_Order $order          Authorized order.
	 * @param int      $amount         Processor amount in minor units.
	 * @param string   $payment_method Authorized payment method.
	 */
	private function intercept_capture( array &$sent, WC_Order $order, int $amount, string $payment_method = Payment_Method::CARD ): void {
		$intent_id = $order->get_transaction_id();
		$currency  = strtolower( $order->get_currency() );
		$response  = [
			'id'            => $intent_id,
			'currency'      => $currency,
			'amount'        => $amount,
			'created'       => 1653073538,
			'status'        => Intent_Status::SUCCEEDED,
			'client_secret' => 'cs_mock',
			'metadata'      => [ 'order_key' => $order->get_order_key() ],
			'charges'       => [
				'total_count' => 1,
				'data'        => [
					[
						'id'                     => 'ch_captured',
						'currency'               => $currency,
						'amount'                 => $amount,
						'amount_captured'        => $amount,
						'created'                => 1653073538,
						'status'                 => Intent_Status::SUCCEEDED,
						'captured'               => true,
						'paid'                   => true,
						'payment_intent'         => $intent_id,
						'payment_method_details' => [ 'type' => $payment_method ],
						'application_fee_amount' => 0,
					],
				],
			],
		];

		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		/** @var WC_Payments_API_Client&MockObject $api_client */
		$api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->setConstructorArgs( [ 'test', $http, new WC_Payments_DB() ] )
			->onlyMethods( [ 'send_request' ] )
			->getMock();
		$api_client->expects( $this->once() )
			->method( 'send_request' )
			->willReturnCallback(
				static function ( Capture_Intention $request ) use ( &$sent, $response ): array {
					$sent[] = [
						'api'    => $request->get_api(),
						'params' => $request->get_params(),
					];
					return $response;
				}
			);

		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name, $intent_id ) use ( $api_client, $http ) {
				return Capture_Intention::class === $class_name ? new Capture_Intention( $api_client, $http, $intent_id ) : $request;
			},
			10,
			3
		);
	}

	public function test_capture_cancelling_order_cancels_authorization() {
		$intent_id = uniqid( 'pi_' );
		$charge_id = uniqid( 'ch_' );

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );

		$mock_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => $intent_id,
				'status' => Intent_Status::REQUIRES_CAPTURE,
				'charge' => [
					'amount_captured' => 0,
					'status'          => Intent_Status::SUCCEEDED,
					'id'              => $charge_id,
				],
			]
		);

		$mock_canceled_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => $intent_id,
				'status' => Intent_Status::CANCELED,
				'charge' => [
					'status' => Intent_Status::CANCELED,
					'id'     => $charge_id,
				],
			]
		);

		$get_intent_request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$get_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $mock_intent );

		$cancel_intent_request = $this->mock_wcpay_request( Cancel_Intention::class, 1, $intent_id );
		$cancel_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $mock_canceled_intent );

		$order->set_status( Order_Status::CANCELLED );
		$order->save();

		$order = wc_get_order( $order->get_id() );

		$this->assertSame( Intent_Status::CANCELED, $order->get_meta( '_intention_status', true ) );
		$this->assertSame( Order_Status::CANCELLED, $order->get_status() );
	}

	/**
	 * Test for various scenarios where we don't want to cancel existing
	 * payment intent.
	 *
	 * @dataProvider provider_capture_cancelling_order_does_not_cancel_captured_authorization
	 */
	public function test_capture_cancelling_order_does_not_cancel_captured_authorization( WC_Payments_API_Payment_Intention $intent ) {
		$intent_id = $intent->get_id();
		$charge    = $intent->get_charge();
		$charge_id = null !== $charge ? $charge->get_id() : null;

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		if ( null !== $charge_id ) {
			$order->update_meta_data( '_charge_id', $charge_id );
		}
		$order->update_meta_data( '_intention_status', $intent->get_status() );
		$order->update_status( Order_Status::PROCESSING );

		if ( in_array( $intent->get_status(), [ Intent_Status::SUCCEEDED, Intent_Status::CANCELED ], true ) ) {
			// There is no need to call an API if the intent state is final.
			$this->mock_wcpay_request( Get_Intention::class, 0, $intent_id );
		} else {
			$get_intent_request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
			$get_intent_request->expects( $this->once() )
				->method( 'format_response' )
				->willReturn( $intent );
		}
		$this->mock_wcpay_request( Cancel_Intention::class, 0, $intent_id );

		$order->set_status( Order_Status::CANCELLED );
		$order->save();

		$order = wc_get_order( $order->get_id() );

		$this->assertSame( $intent->get_status(), $order->get_meta( '_intention_status', true ), 'Intent status is not modified' );
		$this->assertSame( Order_Status::CANCELLED, $order->get_status(), 'Order should become cancelled' );
	}

	/**
	 * Provider for test_capture_cancelling_order_does_not_cancel_captured_authorization.
	 *
	 * @return array
	 */
	public function provider_capture_cancelling_order_does_not_cancel_captured_authorization() {
		return [
			'Captured intent'                     => [
				WC_Helper_Intention::create_intention(
					[
						'id'     => uniqid( 'pi_' ),
						'status' => Intent_Status::SUCCEEDED,
						'charge' => [
							'status' => Intent_Status::SUCCEEDED,
							'id'     => uniqid( 'ch_' ),
						],
					]
				),
			],
			'Intent without charge'               => [
				WC_Helper_Intention::create_intention(
					[
						'id'     => uniqid( 'pi_' ),
						'status' => Intent_Status::SUCCEEDED,
					],
					false
				),
			],
			'Canceled intent'                     => [
				WC_Helper_Intention::create_intention(
					[
						'id'     => uniqid( 'pi_' ),
						'status' => Intent_Status::CANCELED,
						'charge' => [
							'status' => Intent_Status::SUCCEEDED,
							'id'     => uniqid( 'ch_' ),
						],
					]
				),
			],
			'Captured charge, intent out of sync' => [
				WC_Helper_Intention::create_intention(
					[
						'id'     => uniqid( 'pi_' ),
						'status' => Intent_Status::REQUIRES_CAPTURE,
						'charge' => [
							'status'   => Intent_Status::SUCCEEDED,
							'id'       => uniqid( 'ch_' ),
							'captured' => true,
						],
					]
				),
			],
			'Failed charge, intent out of sync'   => [
				WC_Helper_Intention::create_intention(
					[
						'id'     => uniqid( 'pi_' ),
						'status' => Intent_Status::REQUIRES_CAPTURE,
						'charge' => [
							'status'   => 'failed',
							'id'       => uniqid( 'ch_' ),
							'captured' => false,
						],
					]
				),
			],
		];
	}

	/**
	 * The authorization REST routes accept only the order's transaction ID, so the gateway must act on that intent.
	 */
	public function test_capture_charge_captures_the_transaction_id_when_intent_meta_differs() {
		$order         = $this->create_order_with_authorization_and_other_intent_meta();
		$requested_ids = $this->record_request_ids( Capture_Intention::class );
		$this->mock_wcpay_request( Capture_Intention::class, 1, self::ORDER_PAYMENT_INTENT_ID )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->card_gateway->capture_charge( $order );

		$this->assertSame( [ 'pi_order_payment' ], $requested_ids->getArrayCopy() );
	}

	/**
	 * The authorization REST routes accept only the order's transaction ID, so the gateway must act on that intent.
	 */
	public function test_cancel_authorization_voids_the_transaction_id_when_intent_meta_differs() {
		$order         = $this->create_order_with_authorization_and_other_intent_meta();
		$requested_ids = $this->record_request_ids( Cancel_Intention::class );
		$this->mock_wcpay_request( Cancel_Intention::class, 1, self::ORDER_PAYMENT_INTENT_ID )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] ) );

		$this->card_gateway->cancel_authorization( $order );

		$this->assertSame( [ 'pi_order_payment' ], $requested_ids->getArrayCopy() );
	}

	private function create_order_with_authorization_and_other_intent_meta(): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( self::ORDER_PAYMENT_INTENT_ID );
		$order->update_meta_data( '_intent_id', self::EARLIER_ATTEMPT_INTENT_ID );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );
		return $order;
	}

	/**
	 * Records the ID each request of a class is created with; mock_wcpay_request() returns its mock whatever the ID.
	 */
	private function record_request_ids( string $request_class ): ArrayObject {
		$ids = new ArrayObject();
		add_filter(
			'wcpay_create_request',
			function ( $request, $class_name, $id ) use ( $request_class, $ids ) {
				if ( $request_class === $class_name ) {
					$ids[] = $id;
				}
				return $request;
			},
			5,
			3
		);
		return $ids;
	}

	public function test_cancel_authorization_handles_api_exception_when_canceling() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );

		$cancel_intent_request = $this->mock_wcpay_request( Cancel_Intention::class, 1, $intent_id );
		$cancel_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'test exception', 'test', 123 ) ) );

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] ) );

		$this->card_gateway->cancel_authorization( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		$this->assertStringContainsString( 'cancelled', strtolower( $note->content ) );
		$this->assertEquals( Order_Status::CANCELLED, $order->get_status() );
	}

	public function test_cancel_authorization_handles_all_api_exceptions() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';

		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( $intent_id );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->update_status( Order_Status::ON_HOLD );

		$cancel_intent_request = $this->mock_wcpay_request( Cancel_Intention::class, 1, $intent_id );
		$cancel_intent_request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'test exception', 'test', 123 ) ) );

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new API_Exception( 'ignore this', 'test', 123 ) ) );

		$this->card_gateway->cancel_authorization( $order );

		$note = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		)[0];

		$this->assertStringContainsString( 'failed', $note->content );
		$this->assertStringContainsString( 'test exception', $note->content );
		$this->assertEquals( Order_Status::ON_HOLD, $order->get_status() );
	}

	public function test_add_payment_method_no_method() {
		$result = $this->card_gateway->add_payment_method();
		$this->assertEquals( 'error', $result['result'] );

		$notices = wc_get_notices( 'error' );
		wc_clear_notices();
		$this->assertStringContainsString( 'payment method was not provided', $notices[0]['notice'] );
	}

	public function test_create_and_confirm_setup_intent_existing_customer() {
		$_POST = [ 'wcpay-payment-method' => 'pm_mock' ];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( 'cus_12345' ) );

		$this->mock_customer_service
			->expects( $this->never() )
			->method( 'create_customer_for_user' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( 'cus_12345' );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( 'pm_mock' );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[ 'id' => 'seti_mock_123' ]
				)
			);

		$result = $this->card_gateway->create_and_confirm_setup_intent();

		$this->assertSame( 'seti_mock_123', $result->get_id() );
	}

	public function test_create_and_confirm_setup_intent_no_customer() {
		$_POST = [ 'wcpay-payment-method' => 'pm_mock' ];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( null ) );

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'create_customer_for_user' )
			->will( $this->returnValue( 'cus_12345' ) );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( 'cus_12345' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[ 'id' => 'seti_mock_123' ]
				)
			);

		$result = $this->card_gateway->create_and_confirm_setup_intent();

		$this->assertSame( 'seti_mock_123', $result->get_id() );
	}

	public function test_create_setup_intent_ajax_does_not_create_setup_intent_when_gateway_is_disabled() {
		$this->card_gateway->update_option( 'enabled', 'no' );

		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$_POST = [ 'wcpay-payment-method' => 'pm_mock' ];

		[ $response ] = $this->call_create_setup_intent_ajax_without_session();

		$this->assertFalse( $response['success'] );
		$this->assertSame( "We're not able to add this payment method. Please try again later.", $response['data']['error']['message'] );
	}

	public function test_create_setup_intent_ajax_does_not_create_setup_intent_when_saved_cards_are_disabled() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$this->card_gateway->update_option( 'saved_cards', 'no' );

		$this->mock_customer_service->expects( $this->never() )->method( 'create_customer_for_user' );
		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$_POST = [ 'wcpay-payment-method' => 'pm_mock' ];

		[ $response ] = $this->call_create_setup_intent_ajax_without_session();

		$this->assertFalse( $response['success'] );
		$this->assertSame( "We're not able to add this payment method. Please try again later.", $response['data']['error']['message'] );
	}

	public function test_create_setup_intent_ajax_rejects_invalid_fraud_token_when_session_is_not_loaded() {
		$this->card_gateway->update_option( 'enabled', 'yes' );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();
		$fraud_prevention_service_mock
			->method( 'is_enabled' )
			->willReturn( true );
		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'wrong_token' )
			->willReturn( false );

		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$_POST = [
			'wcpay-payment-method'         => 'pm_mock',
			'wcpay-fraud-prevention-token' => 'wrong_token',
		];

		[ $response, $session_was_loaded ] = $this->call_create_setup_intent_ajax_without_session();

		$this->assertTrue( $session_was_loaded );
		$this->assertFalse( $response['success'] );
		$this->assertSame( "We're not able to add this payment method. Please refresh the page and try again.", $response['data']['error']['message'] );
	}

	public function test_create_setup_intent_ajax_creates_setup_intent_with_valid_fraud_token_when_session_is_not_loaded() {
		$this->card_gateway->update_option( 'enabled', 'yes' );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();
		$fraud_prevention_service_mock
			->method( 'is_enabled' )
			->willReturn( true );
		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'valid_token' )
			->willReturn( true );

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_12345' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[ 'id' => 'seti_mock_123' ]
				)
			);

		$_POST = [
			'wcpay-payment-method'         => 'pm_mock',
			'wcpay-fraud-prevention-token' => 'valid_token',
		];

		[ $response ] = $this->call_create_setup_intent_ajax_without_session();

		$this->assertTrue( $response['success'] );
		$this->assertSame( 'seti_mock_123', $response['data']['id'] );
	}

	public function test_process_payment_keeps_customer_billing_when_changing_subscription_card(): void {
		$shopper = self::factory()->user->create_and_get( [ 'role' => 'customer' ] );
		wp_set_current_user( $shopper->ID );
		$order = new WC_Order();
		$order->set_customer_id( $shopper->ID );
		$order->set_billing_first_name( 'Stale' );
		$order->set_billing_last_name( 'Name' );
		$order->set_billing_email( 'stale@example.org' );
		$order->save();

		$_GET  = [ 'change_payment_method' => $order->get_id() ];
		$_POST = [ 'wcpay-payment-method' => 'pm_replacement_card' ];
		WC_Subscriptions::set_wcs_is_subscription(
			static function ( $subscription ) use ( $order ): bool {
				$id = $subscription instanceof WC_Order ? $subscription->get_id() : (int) $subscription;
				return $order->get_id() === $id;
			}
		);

		$updates = [];
		$this->mock_customer_service->method( 'get_customer_id_by_user_id' )->willReturn( 'cus_existing' );
		$this->mock_customer_service->method( 'update_customer_for_user' )->willReturnCallback(
			static function ( $customer_id, WP_User $user, array $billing ) use ( &$updates ) {
				$updates[] = [ $customer_id, $user->ID, $billing ];
				return $customer_id;
			}
		);
		$this->mock_token_service->method( 'add_payment_method_to_user' )
			->willReturn( WC_Helper_Token::create_token( 'pm_replacement_card', $shopper->ID ) );
		// The update of a returning customer runs in a job, so no update means no job either.
		$jobs = [];
		$this->mock_action_scheduler_service->method( 'schedule_job' )->willReturnCallback(
			static function ( $timestamp, $hook ) use ( &$jobs ) {
				$jobs[] = $hook;
			}
		);

		$sent = [];
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( &$sent ): array {
				$sent[] = [ $request['method'], wp_parse_url( $request['url'], PHP_URL_PATH ), json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						[
							'id'             => 'seti_new_card',
							'customer'       => 'cus_existing',
							'payment_method' => 'pm_replacement_card',
							'status'         => Intent_Status::SUCCEEDED,
							'created'        => 1653073538,
							'client_secret'  => 'seti_new_card_secret',
							'metadata'       => [],
						]
					),
				];
			}
		);
		$api_client = new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() );
		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name, $id ) use ( $api_client, $http ) {
				return Create_And_Confirm_Setup_Intention::class === $class_name ? new Create_And_Confirm_Setup_Intention( $api_client, $http, $id ) : $request;
			},
			10,
			3
		);

		global $wp_filter, $wp_actions;
		$previous_shutdown = $wp_filter['shutdown'] ?? null;
		$previous_count    = $wp_actions['shutdown'] ?? null;
		unset( $wp_filter['shutdown'] );
		try {
			$result = $this->card_gateway->process_payment( $order->get_id() );
			do_action( 'shutdown' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		} finally {
			unset( $wp_filter['shutdown'], $wp_actions['shutdown'] );
			// Restore the shutdown callbacks and action count for the rest of the suite.
			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( null !== $previous_shutdown ) {
				$wp_filter['shutdown'] = $previous_shutdown;
			}
			if ( null !== $previous_count ) {
				$wp_actions['shutdown'] = $previous_count;
			}
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertCount( 1, $sent );
		[ $method, $path, $setup ] = $sent[0];
		$this->assertSame( 'POST', $method );
		$this->assertSame( '/wpcom/v2/sites/%s/wcpay/setup_intents', $path );
		$this->assertSame( 'cus_existing', $setup['customer'] );
		$this->assertSame( 'pm_replacement_card', $setup['payment_method'] );
		$this->assertSame( [], $updates );
		$this->assertNotContains( 'wcpay_update_customer_from_order', $jobs );
	}

	public function test_add_payment_method_success() {
		$shopper_id = wp_insert_user(
			[
				'user_login' => 'saved-method-shopper',
				'user_pass'  => wp_generate_password(),
				'role'       => 'customer',
			]
		);
		$this->assertIsInt( $shopper_id );

		$shopper     = wp_set_current_user( $shopper_id );
		$customer_id = 'cus_saved_method_shopper';
		$_POST       = [ 'wcpay-setup-intent' => 'sti_mock' ];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( $shopper_id )
			->willReturn( $customer_id );

		$requested_intent_id = null;
		add_filter(
			'wcpay_create_request',
			static function ( $request, $request_class, $id ) use ( &$requested_intent_id ) {
				if ( Get_Setup_Intention::class === $request_class ) {
					$requested_intent_id = $id;
				}
				return $request;
			},
			10,
			3
		);

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, 'sti_mock' );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'status'            => Intent_Status::SUCCEEDED,
						'customer_id'       => $customer_id,
						'payment_method_id' => 'pm_mock',
					]
				)
			);

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( 'pm_mock', $shopper );

		$result = $this->card_gateway->add_payment_method();

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'sti_mock', $requested_intent_id );
	}

	public function test_add_payment_method_rejects_intent_for_another_customer() {
		$_POST = [ 'wcpay-setup-intent' => 'seti_other' ];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_12345' );

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, 'seti_other' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'                => 'seti_other',
						'status'            => Intent_Status::SUCCEEDED,
						'customer_id'       => 'cus_other',
						'payment_method_id' => 'pm_other',
					]
				)
			);

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result = $this->card_gateway->add_payment_method();

		$this->assertEquals( 'error', $result['result'] );
		$this->assertSame( "We're not able to add this payment method. Please try again later", wc_get_notices( 'error' )[0]['notice'] );
		wc_clear_notices();
	}

	public function test_add_payment_method_no_customer() {
		$_POST = [ 'wcpay-setup-intent' => 'sti_mock' ];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( null ) );

		$this->mock_wcpay_request( Get_Setup_Intention::class, 0 );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result = $this->card_gateway->add_payment_method();

		$this->assertEquals( 'error', $result['result'] );
	}

	public function test_add_payment_method_cancelled_intent() {
		$_POST = [ 'wcpay-setup-intent' => 'sti_mock' ];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( 'cus_12345' ) );

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, 'sti_mock' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_setup_intention( [ 'status' => Intent_Status::CANCELED ] ) );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result = $this->card_gateway->add_payment_method();

		$this->assertEquals( 'error', $result['result'] );
		wc_clear_notices();
	}

	/**
	 * Creates the persisted order fields used by order tracking.
	 *
	 * @param string $gateway Payment gateway on the order.
	 * @param string $payment_method_id Identifier from the payment provider.
	 * @param string $tracking_complete Whether the new order was already tracked.
	 * @return WC_Order
	 */
	private function create_order_for_tracking( string $gateway = WC_Payment_Gateway_WCPay::GATEWAY_ID, string $payment_method_id = 'pm_123', string $tracking_complete = '' ): WC_Order {
		$order = new WC_Order();
		$order->set_payment_method( $gateway );
		if ( '' !== $payment_method_id ) {
			$order->update_meta_data( '_payment_method_id', $payment_method_id );
		}
		if ( '' !== $tracking_complete ) {
			$order->update_meta_data( '_new_order_tracking_complete', $tracking_complete );
		}
		$order->save();

		return $order;
	}

	public function test_schedule_order_tracking_with_wrong_payment_gateway() {
		$order = $this->create_order_for_tracking( 'square' );

		// If the payment gateway isn't WC Pay, this function should never get called.
		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->mock_fraud_service
			->expects( $this->once() )
			->method( 'get_fraud_services_config' )
			->willReturn(
				[
					'stripe' => [],
					'sift'   => [],
				]
			);

		$this->card_gateway->schedule_order_tracking( $order->get_id(), $order );
	}

	public function test_schedule_order_tracking_with_sift_disabled() {
		$order = $this->create_order_for_tracking();

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->mock_fraud_service
			->expects( $this->once() )
			->method( 'get_fraud_services_config' )
			->willReturn(
				[
					'stripe' => [],
				]
			);

		$this->card_gateway->schedule_order_tracking( $order->get_id(), $order );
	}

	public function test_schedule_order_tracking_with_no_payment_method_id() {
		$order = $this->create_order_for_tracking( WC_Payment_Gateway_WCPay::GATEWAY_ID, '' );

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->mock_fraud_service
			->expects( $this->once() )
			->method( 'get_fraud_services_config' )
			->willReturn(
				[
					'stripe' => [],
					'sift'   => [],
				]
			);

		$this->card_gateway->schedule_order_tracking( $order->get_id(), $order );
	}

	public function test_schedule_order_tracking() {
		$order = $this->create_order_for_tracking();

		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'schedule_job' )
			->with( $this->anything(), 'wcpay_track_new_order', $this->identicalTo( [ 'order_id' => $order->get_id() ] ) );

		$this->mock_fraud_service
			->expects( $this->once() )
			->method( 'get_fraud_services_config' )
			->willReturn(
				[
					'stripe' => [],
					'sift'   => [],
				]
			);

		$this->card_gateway->schedule_order_tracking( $order->get_id() );
	}

	public function test_schedule_order_tracking_on_already_created_order() {
		$order = $this->create_order_for_tracking( WC_Payment_Gateway_WCPay::GATEWAY_ID, 'pm_123', 'yes' );

		$this->mock_action_scheduler_service
			->expects( $this->once() )
			->method( 'schedule_job' )
			->with( $this->anything(), 'wcpay_track_update_order', $this->identicalTo( [ 'order_id' => $order->get_id() ] ) );

		$this->mock_fraud_service
			->expects( $this->once() )
			->method( 'get_fraud_services_config' )
			->willReturn(
				[
					'stripe' => [],
					'sift'   => [],
				]
			);

		$this->card_gateway->schedule_order_tracking( $order->get_id(), $order );
	}

	public function test_schedule_order_tracking_skips_during_new_order_tracking_action() {
		$order = $this->create_order_for_tracking();

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->mock_fraud_service
			->expects( $this->never() )
			->method( 'get_fraud_services_config' );

		// Simulate being inside the wcpay_track_new_order action callback.
		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Necessary to simulate doing_action() in tests.
		$wp_current_filter[] = 'wcpay_track_new_order';

		try {
			$this->card_gateway->schedule_order_tracking( $order->get_id(), $order );
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	public function test_schedule_order_tracking_skips_during_update_order_tracking_action() {
		$order = $this->create_order_for_tracking();

		$this->mock_action_scheduler_service
			->expects( $this->never() )
			->method( 'schedule_job' );

		$this->mock_fraud_service
			->expects( $this->never() )
			->method( 'get_fraud_services_config' );

		// Simulate being inside the wcpay_track_update_order action callback.
		global $wp_current_filter;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Necessary to simulate doing_action() in tests.
		$wp_current_filter[] = 'wcpay_track_update_order';

		try {
			$this->card_gateway->schedule_order_tracking( $order->get_id(), $order );
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	public function test_outputs_payments_settings_screen() {
		ob_start();
		$this->card_gateway->output_payments_settings_screen();
		$output = ob_get_clean();
		$this->assertStringMatchesFormat( '%aid="wcpay-account-settings-container"%a', $output );
		$this->assertStringMatchesFormat( '%ahref="admin.php?page=wc-settings&#038;tab=checkout"%a', $output );
	}

	public function test_outputs_express_checkout_settings_screen() {
		$_GET['method'] = 'foo';
		ob_start();
		$this->card_gateway->output_payments_settings_screen();
		$output = ob_get_clean();
		$this->assertStringMatchesFormat( '%aid="wcpay-express-checkout-settings-container"%a', $output );
		$this->assertStringMatchesFormat( '%adata-method-id="foo"%a', $output );
		$this->assertStringMatchesFormat( '%ahref="admin.php?page=wc-settings&#038;tab=checkout&#038;section=woocommerce_payments"%a', $output );
	}

	/**
	 * Tests account statement descriptor validator
	 *
	 * @dataProvider account_statement_descriptor_validation_provider
	 */
	public function test_validate_account_statement_descriptor_field( $is_valid, $value, $expected = null ) {
		$key = 'account_statement_descriptor';
		if ( $is_valid ) {
			$validated_value = $this->card_gateway->validate_account_statement_descriptor_field( $key, $value );
			$this->assertEquals( $expected ?? $value, $validated_value );
		} else {
			$this->expectExceptionMessage( 'Customer bank statement is invalid.' );
			$this->card_gateway->validate_account_statement_descriptor_field( $key, $value );
		}
	}

	public function account_statement_descriptor_validation_provider() {
		return [
			'valid'          => [ true, 'WCPAY dev' ],
			'allow_digits'   => [ true, 'WCPay dev 2020' ],
			'allow_special'  => [ true, 'WCPay-Dev_2020' ],
			'allow_amp'      => [ true, 'WCPay&Dev_2020' ],
			'strip_slashes'  => [ true, 'WCPay\\\\Dev_2020', 'WCPay\\Dev_2020' ],
			'allow_long_amp' => [ true, 'aaaaaaaaaaaaaaaaaaa&aa' ],
			'trim_valid'     => [ true, '   good_descriptor  ', 'good_descriptor' ],
			'empty'          => [ false, '' ],
			'short'          => [ false, 'WCP' ],
			'long'           => [ false, 'WCPay_dev_WCPay_dev_WCPay_dev_WCPay_dev' ],
			'no_*'           => [ false, 'WCPay * dev' ],
			'no_sqt'         => [ false, 'WCPay \'dev\'' ],
			'no_dqt'         => [ false, 'WCPay "dev"' ],
			'no_lt'          => [ false, 'WCPay<dev' ],
			'no_gt'          => [ false, 'WCPay>dev' ],
			'req_latin'      => [ false, 'дескриптор' ],
			'req_letter'     => [ false, '123456' ],
			'trim_too_short' => [ false, '  aaa    ' ],
		];
	}

	/**
	 * Runs a callback with the `init` hook made to look as though it has not fired yet.
	 *
	 * Mirrors with_uninitialized_action_scheduler() in the action scheduler service tests.
	 *
	 * @param callable $callback The callback to run.
	 */
	private function with_uninitialized_init( callable $callback ) {
		global $wp_actions;

		$original_action = $wp_actions['init'] ?? null;

		unset( $wp_actions['init'] );

		try {
			$callback();
		} finally {
			if ( null !== $original_action ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the $wp_actions snapshot taken above.
				$wp_actions['init'] = $original_action;
			}
		}
	}

	/**
	 * Reads a private method's return value off the card gateway.
	 *
	 * @param string $name The method name.
	 * @return mixed
	 */
	private function call_private_gateway_method( string $name ) {
		$method = new ReflectionMethod( WC_Payment_Gateway_WCPay::class, $name );
		$method->setAccessible( true );

		return $method->invoke( $this->card_gateway );
	}

	/**
	 * Without translations loaded, the untranslated copy must match the translated definitions
	 * exactly, so the fields do not change shape when `init` runs. See WOOPMNT-5380.
	 */
	public function test_untranslated_form_fields_match_translated_definitions() {
		$untranslated = ( new ReflectionClassConstant( WC_Payment_Gateway_WCPay::class, 'MAIN_GATEWAY_UNTRANSLATED_FORM_FIELDS' ) )->getValue();
		$translated   = $this->call_private_gateway_method( 'get_main_gateway_translated_form_fields' );

		$this->assertSame(
			$translated,
			$untranslated,
			'Both sets should be exactly the same in English.'
		);
	}

	/**
	 * After `init` the field labels are translated, since WooCommerce's payment gateways REST
	 * endpoint returns them. See WOOPMNT-5380.
	 */
	public function test_form_field_labels_are_translated_after_init() {
		$translate = function ( $translation, $text, $domain ) {
			return 'woocommerce-payments' === $domain && 'Manual capture' === $text ? 'Captura manual' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );

		$fields = $this->card_gateway->get_form_fields();

		$this->assertSame( 'Captura manual', $fields['manual_capture']['title'] );
	}

	/**
	 * Runs a callback while recording every text domain passed through the translation functions.
	 *
	 * @param callable $callback The callback to run.
	 * @return string[] The text domains, one entry per translation call.
	 */
	private function translation_domains_used_by( callable $callback ): array {
		$domains = [];
		$spy     = function ( $translation, $text, $domain ) use ( &$domains ) {
			$domains[] = $domain;
			return $translation;
		};

		add_filter( 'gettext', $spy, 10, 3 );
		try {
			$callback();
		} finally {
			remove_filter( 'gettext', $spy, 10 );
		}

		return $domains;
	}

	/**
	 * Translates the WooPay terms message as a Spanish site would.
	 *
	 * @param string $translation The current translation.
	 * @param string $text        The source text.
	 * @param string $domain      The text domain.
	 * @return string
	 */
	public function translate_woopay_message_to_spanish( $translation, $text, $domain ) {
		if ( 'woocommerce-payments' === $domain && 'By placing this order, you agree to our [terms] and understand our [privacy_policy].' === $text ) {
			return 'Al realizar este pedido, aceptas nuestros [términos] y entiendes nuestra [política_privacidad].';
		}

		return $translation;
	}

	/**
	 * Before `init`, building the fields must not ask for any of this plugin's translations, or it
	 * triggers the _load_textdomain_just_in_time notice. See WOOPMNT-5380.
	 */
	public function test_form_fields_ask_for_no_translations_before_init() {
		$domains = $this->translation_domains_used_by(
			function () {
				$this->with_uninitialized_init(
					function () {
						$this->card_gateway->get_form_fields();
					}
				);
			}
		);

		$this->assertNotContains( 'woocommerce-payments', $domains );
	}

	/**
	 * Shoppers see the WooPay terms message, so once translations are available its default is
	 * in the site's language.
	 */
	public function test_woopay_custom_message_default_is_translated_after_init() {
		add_filter( 'gettext', [ $this, 'translate_woopay_message_to_spanish' ], 10, 3 );

		$fields = $this->card_gateway->get_form_fields();

		$this->assertSame(
			'Al realizar este pedido, aceptas nuestros [términos] y entiendes nuestra [política_privacidad].',
			$fields['platform_checkout_custom_message']['default']
		);
	}

	/**
	 * On a fresh install the defaults are first read on `plugins_loaded`, in English. They are
	 * read again as `init` starts, before install_actions() runs the migrations that can make the
	 * first save, so the WooPay terms message is stored in the site's language, as it was before
	 * this fix. See WOOPMNT-5380.
	 */
	public function test_fresh_install_defaults_are_read_again_once_translations_load() {
		delete_option( 'woocommerce_woocommerce_payments_settings' );
		add_filter( 'gettext', [ $this, 'translate_woopay_message_to_spanish' ], 10, 3 );

		$this->with_uninitialized_init(
			function () {
				$this->card_gateway->init_settings();
			}
		);
		$this->assertSame(
			'By placing this order, you agree to our [terms] and understand our [privacy_policy].',
			$this->card_gateway->settings['platform_checkout_custom_message']
		);

		$this->card_gateway->init_hooks();
		$this->assertSame( 0, has_action( 'init', [ $this->card_gateway, 'init_settings' ] ) );
		$this->assertSame( 10, has_action( 'init', [ WC_Payments::class, 'install_actions' ] ) );

		$this->card_gateway->init_settings();
		$this->card_gateway->update_option( 'test_mode', 'yes' );

		$stored = get_option( 'woocommerce_woocommerce_payments_settings' );
		$this->assertSame(
			'Al realizar este pedido, aceptas nuestros [términos] y entiendes nuestra [política_privacidad].',
			$stored['platform_checkout_custom_message']
		);
	}

	/**
	 * With no settings row, the stored settings must come out the same whether they were
	 * populated before or after `init`. This is what keeps saved cards working on a fresh
	 * install, where the defaults are read during `plugins_loaded`. See WOOPMNT-5380.
	 */
	public function test_defaults_resolve_the_same_before_and_after_init() {
		delete_option( 'woocommerce_woocommerce_payments_settings' );

		$this->card_gateway->init_settings();
		$after_init = $this->card_gateway->settings;

		$before_init = null;
		$this->with_uninitialized_init(
			function () use ( &$before_init ) {
				$this->card_gateway->init_settings();
				$before_init = $this->card_gateway->settings;
			}
		);

		$this->assertSame( $after_init, $before_init, 'The settings populated from defaults should not depend on when they were read.' );
		$this->assertSame( 'yes', $before_init['saved_cards'] );
		$this->assertSame( 'no', $before_init['manual_capture'] );
		$this->assertSame( [ 'card' ], $before_init['upe_enabled_payment_method_ids'] );

		$this->card_gateway->init_settings();
		$this->assertTrue( $this->card_gateway->is_saved_cards_enabled() );
	}

	public function test_payment_request_form_field_defaults() {
		// need to delete the existing options to ensure nothing is in the DB from the `setUp` phase, where the method is instantiated.
		delete_option( 'woocommerce_woocommerce_payments_settings' );

		$this->assertEquals(
			[
				'product',
				'cart',
				'checkout',
			],
			$this->card_gateway->get_option( 'payment_request_button_locations' )
		);
		$this->assertEquals(
			'medium',
			$this->card_gateway->get_option( 'payment_request_button_size' )
		);

		$form_fields = $this->card_gateway->get_form_fields();

		$this->assertEquals(
			[
				'default',
				'buy',
				'donate',
				'book',
			],
			array_keys( $form_fields['payment_request_button_type']['options'] )
		);
		$this->assertEquals(
			[
				'dark',
				'light',
				'light-outline',
			],
			array_keys( $form_fields['payment_request_button_theme']['options'] )
		);
	}

	public function test_payment_gateway_enabled_for_supported_currency() {
		$current_currency = strtolower( get_woocommerce_currency() );
		$this->mock_wcpay_account->expects( $this->once() )->method( 'get_account_customer_supported_currencies' )->will(
			$this->returnValue(
				[
					$current_currency,
				]
			)
		);
		$this->assertTrue( $this->card_gateway->is_available_for_current_currency() );
	}

	public function test_payment_gateway_enabled_for_empty_supported_currency_list() {
		// We want to avoid disabling the gateway in case the API doesn't give back any currency suppported.
		$this->mock_wcpay_account->expects( $this->once() )->method( 'get_account_customer_supported_currencies' )->will(
			$this->returnValue(
				[]
			)
		);
		$this->assertTrue( $this->card_gateway->is_available_for_current_currency() );
	}

	public function test_payment_gateway_disabled_for_unsupported_currency() {
		$this->mock_wcpay_account->expects( $this->once() )->method( 'get_account_customer_supported_currencies' )->will(
			$this->returnValue(
				[
					'btc',
				]
			)
		);
		$this->assertFalse( $this->card_gateway->is_available_for_current_currency() );
	}

	public function test_process_payment_for_order_not_from_request() {
		// There is no payment method data within the request. This is the case e.g. for the automatic subscription renewals.
		$_POST['payment_method'] = '';

		$token = WC_Helper_Token::create_token( 'pm_mock' );

		$expected_upe_payment_method = 'card';
		$order                       = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->add_payment_token( $token );
		$order->save();

		$pi = new Payment_Information( 'pm_test', $order, null, $token, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_payment_methods' )
			->with( [ $expected_upe_payment_method ] );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	/**
	 * The mode is stored by the same save as the payment method: the cleanup for orders another gateway
	 * takes over reads the mode to tell a new WooPayments attempt from the one it already removed, so the
	 * payment method and the customer must never be stored without it.
	 */
	public function test_process_payment_for_order_stores_the_mode_with_the_payment_method() {
		WC_Payments::mode()->test();
		$_POST['payment_method'] = '';

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->add_payment_token( $token );
		$order->save();
		$pi = new Payment_Information( 'pm_test', $order, null, $token, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		// The setter fires this action right after its save, so a fresh load shows what that save persisted.
		$mode_when_payment_method_saved = null;
		$read_persisted_mode            = function () use ( $order, &$mode_when_payment_method_saved ) {
			if ( null === $mode_when_payment_method_saved ) {
				$mode_when_payment_method_saved = wc_get_order( $order->get_id() )->get_meta( '_wcpay_mode' );
			}
		};
		add_action( 'wcpay_order_payment_method_id_updated', $read_persisted_mode );
		try {
			$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
		} finally {
			remove_action( 'wcpay_order_payment_method_id_updated', $read_persisted_mode );
		}

		$this->assertSame( 'test', $mode_when_payment_method_saved );
	}

	/**
	 * The WC Tracker reports test orders from WooCommerce's payment mode. An earlier attempt in the other mode can
	 * leave its mode on the order, and the charge must replace it.
	 *
	 * @dataProvider provider_process_payment_for_order_records_the_payment_mode
	 */
	public function test_process_payment_for_order_records_the_payment_mode( bool $store_is_live, string $stale_payment_mode, string $expected_payment_mode ) {
		$this->skip_without_payment_mode();
		$store_is_live ? WC_Payments::mode()->live() : WC_Payments::mode()->test();
		$_POST['payment_method'] = '';

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->add_payment_token( $token );
		$order->set_payment_mode( $stale_payment_mode );
		$order->save();
		$pi = new Payment_Information( 'pm_test', $order, null, $token, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->assertSame( $expected_payment_mode, wc_get_order( $order->get_id() )->get_payment_mode() );
	}

	public function provider_process_payment_for_order_records_the_payment_mode(): array {
		return [
			'test charge after a live attempt' => [ false, 'live', 'test' ],
			'live charge after a test attempt' => [ true, 'test', 'live' ],
		];
	}

	public function test_no_billing_details_update_for_legacy_card_object() {
		$legacy_card = 'card_mock';

		// There is no payment method data within the request. This is the case e.g. for the automatic subscription renewals.
		$_POST['payment_method'] = '';

		$token = WC_Helper_Token::create_token( $legacy_card );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->add_payment_token( $token );
		$order->save();

		$pi             = new Payment_Information( $legacy_card, $order, null, $token, null, null, null, '', 'card' );
		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status' => 'success',
			]
		);

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->returnValue( $payment_intent ) );

		$request->expects( $this->never() )
			->method( 'set_payment_method_update_data' );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_no_billing_details_update_for_legacy_card_object_src() {
		$legacy_card = 'src_mock';

		// There is no payment method data within the request. This is the case e.g. for the automatic subscription renewals.
		$_POST['payment_method'] = '';

		$token = WC_Helper_Token::create_token( $legacy_card );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->add_payment_token( $token );
		$order->save();

		$pi             = new Payment_Information( $legacy_card, $order, null, $token, null, null, null, '', 'card' );
		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status' => 'success',
			]
		);

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->returnValue( $payment_intent ) );

		$request->expects( $this->never() )
			->method( 'set_payment_method_update_data' );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_billing_details_update_if_not_empty() {
		// There is no payment method data within the request. This is the case e.g. for the automatic subscription renewals.
		$_POST['payment_method'] = '';

		$token = WC_Helper_Token::create_token( 'pm_mock' );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->add_payment_token( $token );
		$order->save();

		$pi = new Payment_Information( 'pm_mock', $order, null, $token, null, null, null, '', 'card' );

		$payment_intent = WC_Helper_Intention::create_intention(
			[
				'status' => 'success',
			]
		);

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->returnValue( $payment_intent ) );

		$request->expects( $this->once() )
			->method( 'set_payment_method_update_data' )
			->with(
				$this->matches_payment_address_payload(
					[
						'billing_details' => [
							'address' => [
								'country'     => 'US',
								'line1'       => 'WooAddress',
								'line2'       => '',
								'city'        => 'WooCity',
								'state'       => 'NY',
								'postal_code' => '12345',
							],
							'phone'   => '555-32123',
							'email'   => 'admin@example.org',
							'name'    => 'Jeroen Sormani',
						],
					]
				)
			);

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	/**
	 * Matches every address field as a string independently of associative key order.
	 *
	 * @param array $expected Expected payment request payload.
	 * @return \PHPUnit\Framework\Constraint\Callback
	 */
	private function matches_payment_address_payload( array $expected ): \PHPUnit\Framework\Constraint\Callback {
		return $this->callback(
			function ( array $actual ) use ( $expected ): bool {
				$this->assertEquals( $expected, $actual );
				$this->assertContainsOnly( 'string', new RecursiveIteratorIterator( new RecursiveArrayIterator( $actual, RecursiveArrayIterator::CHILD_ARRAYS_ONLY ) ) );

				return true;
			}
		);
	}

	public function test_process_payment_for_order_rejects_with_cached_minimum_amount() {
		set_transient( 'wcpay_minimum_amount_usd', '50', DAY_IN_SECONDS );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 0.45 );
		$order->save();

		$pi = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'The selected payment method requires a total amount of at least $0.50.' );
		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_process_payment_for_order_rejects_if_the_payment_information_has_an_error() {
		set_transient( 'wcpay_minimum_amount_usd', '50', DAY_IN_SECONDS );

		$order = WC_Helper_Order::create_order();
		$pi    = new Payment_Information( Payment_Information::PAYMENT_METHOD_ERROR, $order, null, null, null, null, null, '', 'card' );
		$pi->set_error( new \WP_Error( 'invalid_card', 'Invalid Card' ) );

		try {
			$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
			$this->fail( 'Expected exception was not thrown.' );
		} catch ( \Exception $e ) {
			$this->assertSame( 'Invalid Card', $e->getMessage() );
		}

		// Ensure the error sentinel was not persisted as the payment method ID on the order.
		$this->assertNotEquals( Payment_Information::PAYMENT_METHOD_ERROR, $order->get_meta( '_payment_method_id', true ) );
	}

	public function test_process_payment_for_order_rejects_with_order_id_mismatch() {
		$order                = WC_Helper_Order::create_order();
		$intent_meta_order_id = 0;
		$woopay_intent_id     = 'woopay_invalid_intent_id_mock';
		$payment_intent       = WC_Helper_Intention::create_intention(
			[
				'status'   => 'success',
				'metadata' => [ 'order_id' => (string) $intent_meta_order_id ],
			]
		);

		$_POST['platform-checkout-intent'] = $woopay_intent_id;

		$payment_information = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$this->mock_wcpay_request( Get_Intention::class, 1, $woopay_intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $payment_intent );

		$this->expectException( 'WCPay\Exceptions\Order_ID_Mismatch_Exception' );
		$this->expectExceptionMessage( 'We&#039;re not able to process this payment. Please try again later. WooPayMeta: intent_meta_order_id: ' . $intent_meta_order_id . ', order_id: ' . $order->get_id() );
		$this->card_gateway->process_payment_for_order( WC()->cart, $payment_information );
	}

	public function test_process_payment_for_order_ignores_a_woopay_intent_that_is_not_a_string() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->save();

		$_POST['platform-checkout-intent'] = [ 'pi_mock' ];

		$pi = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		try {
			$result = $this->card_gateway->process_payment_for_order( WC()->cart, $pi );
		} finally {
			unset( $_POST['platform-checkout-intent'] );
		}

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_process_payment_for_order_ignores_a_woopay_setup_intent_that_is_not_a_string() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 0 );
		$order->save();

		$this->mock_customer_service
			->method( 'get_customer_id_by_user_id' )
			->willReturn( 'cus_12345' );

		$_POST['platform-checkout-intent'] = [ 'seti_mock' ];

		$pi = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );
		$pi->must_save_payment_method_to_store();

		$this->mock_wcpay_request( Get_Setup_Intention::class, 0 );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_setup_intention( [ 'id' => 'seti_mock_123' ] ) );

		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( new WC_Payment_Token_CC() );

		try {
			$result = $this->card_gateway->process_payment_for_order( WC()->cart, $pi );
		} finally {
			unset( $_POST['platform-checkout-intent'] );
		}

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_set_mandate_data_to_payment_intent_if_not_required() {
		$payment_method = 'woocommerce_payments_sepa_debit';
		$order          = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );
		$request->expects( $this->never() )
			->method( 'set_mandate_data' );

		// Mandate data is required for SEPA and Link only, $this->card_gateway is created with card hence mandate data should not be added.
		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_set_mandate_data_to_payment_intent_if_required() {
		// Mandate data is required for SEPA and Link, hence creating the gateway with a SEPA payment method should add mandate data.
		$gateway        = $this->get_gateway( Payment_Method::SEPA );
		$payment_method = 'woocommerce_payments_sepa_debit';
		$order          = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$request->expects( $this->once() )
			->method( 'set_mandate_data' )
			->with(
				$this->callback(
					function ( $data ) {
								return isset( $data['customer_acceptance']['type'] ) &&
								'online' === $data['customer_acceptance']['type'] &&
								isset( $data['customer_acceptance']['online'] ) &&
								is_array( $data['customer_acceptance']['online'] );
					}
				)
			);

		$gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_set_mandate_data_with_setup_intent_request_when_link_is_disabled() {
		// Disabled link is reflected in upe_enabled_payment_method_ids: when link is disabled, the array contains only card.
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];

		$payment_method = 'woocommerce_payments';
		$order          = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 0 );
		$order->save();
		$customer = 'cus_12345';

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( $customer ) );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );
		$pi->must_save_payment_method_to_store();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[ 'id' => 'seti_mock_123' ]
				)
			);
		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( new WC_Payment_Token_CC() );

			$request->expects( $this->never() )
				->method( 'set_mandate_data' );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_set_mandate_data_with_setup_intent_request_when_link_is_enabled() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$payment_method = 'woocommerce_payments';
		$order          = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 0 );
		$order->save();
		$customer = 'cus_12345';

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( $customer ) );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );
		$pi->must_save_payment_method_to_store();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[ 'id' => 'seti_mock_123' ]
				)
			);
		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( new WC_Payment_Token_CC() );

			$request->expects( $this->once() )
				->method( 'set_mandate_data' )
				->with(
					$this->callback(
						function ( $data ) {
									return isset( $data['customer_acceptance']['type'] ) &&
									'online' === $data['customer_acceptance']['type'] &&
									isset( $data['customer_acceptance']['online'] ) &&
									is_array( $data['customer_acceptance']['online'] );
						}
					)
				);

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_is_mandate_data_required_card_and_link() {
		$this->card_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::LINK ] );
		$this->assertTrue( $this->card_gateway->is_mandate_data_required() );
	}

	public function test_is_mandate_data_required_sepa() {
		$sepa = $this->get_gateway( Payment_Method::SEPA );
		$this->assertTrue( $sepa->is_mandate_data_required() );
	}

	public function test_is_mandate_data_required_returns_false() {
		foreach ( $this->get_gateways( [ Payment_Method::SEPA, Payment_Method::CARD ] ) as $gateway ) {
			$this->assertFalse( $gateway->is_mandate_data_required() );
		}
	}

	public function test_mandate_data_uses_order_customer_ip_address() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '203.0.113.10' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		// $_SERVER['REMOTE_ADDR'] is 127.0.0.1 here, set by WC_Helper_Order::create_order().
		// The order's IP must win over it.
		$request->expects( $this->once() )
			->method( 'set_mandate_data' )
			->with(
				$this->callback(
					function ( $data ) {
						return '203.0.113.10' === $data['customer_acceptance']['online']['ip_address'];
					}
				)
			);

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_mandate_data_uses_order_customer_ip_when_request_has_no_ip() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '203.0.113.10' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		// This is the reported bug: a scheduled renewal running outside an HTTP request.
		$this->simulate_no_request_ip_address();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$request->expects( $this->once() )
			->method( 'set_mandate_data' )
			->with(
				$this->callback(
					function ( $data ) {
						return '203.0.113.10' === $data['customer_acceptance']['online']['ip_address'];
					}
				)
			);

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_mandate_data_falls_back_to_request_ip_when_order_has_no_ip() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		// Regression guard for the on-session checkout path: with no order IP, the live
		// request is still the correct source.
		$_SERVER['REMOTE_ADDR'] = '198.51.100.20';

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$request->expects( $this->once() )
			->method( 'set_mandate_data' )
			->with(
				$this->callback(
					function ( $data ) {
						return '198.51.100.20' === $data['customer_acceptance']['online']['ip_address'];
					}
				)
			);

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_mandate_data_uses_order_customer_ip_for_setup_intent() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 0 );
		$order->set_customer_ip_address( '203.0.113.10' );
		$order->save();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( 'cus_12345' ) );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );
		$pi->must_save_payment_method_to_store();

		// The $0 setup-intent call site has the same defect as the payment-intent one.
		$this->simulate_no_request_ip_address();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_setup_intention( [ 'id' => 'seti_mock_123' ] ) );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( new WC_Payment_Token_CC() );

		$request->expects( $this->once() )
			->method( 'set_mandate_data' )
			->with(
				$this->callback(
					function ( $data ) {
						return '203.0.113.10' === $data['customer_acceptance']['online']['ip_address'];
					}
				)
			);

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_mandate_data_is_skipped_when_no_valid_ip_is_available() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		// Neither source has an IP: an imported or admin-created subscription renewing
		// under CLI cron. Sending mandate data here is a guaranteed Stripe rejection.
		$this->simulate_no_request_ip_address();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$request->expects( $this->never() )
			->method( 'set_mandate_data' );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_mandate_data_is_skipped_for_sepa_without_a_valid_ip() {
		// The IP guard is uniform across payment methods. Sending mandate data with an
		// unusable IP is a guaranteed Stripe rejection for SEPA as much as for card, so the
		// request is omitted and logged rather than sent to fail. SEPA's normal path still
		// sends it: see test_set_mandate_data_to_payment_intent_if_required().
		$gateway = $this->get_gateway( Payment_Method::SEPA );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments_sepa_debit';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$this->simulate_no_request_ip_address();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$request->expects( $this->never() )
			->method( 'set_mandate_data' );

		$gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_mandate_data_is_skipped_for_merchant_initiated_card_renewal() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '203.0.113.10' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, Payment_Type::RECURRING(), null, Payment_Initiated_By::MERCHANT(), null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		// Off-session card and Link renewals are authorised through the MIT framework, not
		// mandate data, so it must be omitted even though this order carries a usable IP.
		$request->expects( $this->never() )
			->method( 'set_mandate_data' );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_mandate_data_is_skipped_for_merchant_initiated_sepa() {
		// The merchant-initiated rule is uniform: no payment method sends mandate data
		// off-session. SEPA cannot actually reach this state in production, because it is
		// not reusable and maybe_force_subscription_to_manual() puts every SEPA subscription
		// on manual renewal, keeping the customer present for each payment. This pins the
		// rule as method-agnostic so no per-method carve-out creeps back in.
		$gateway = $this->get_gateway( Payment_Method::SEPA );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_customer_ip_address( '203.0.113.10' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments_sepa_debit';
		$pi                                    = new Payment_Information( 'pm_test', $order, Payment_Type::RECURRING(), null, Payment_Initiated_By::MERCHANT(), null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$request->expects( $this->never() )
			->method( 'set_mandate_data' );

		$gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_mandate_data_is_skipped_for_setup_intent_when_no_valid_ip_is_available() {
		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card', 'link' ];

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 0 );
		$order->set_customer_ip_address( '' );
		$order->save();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( 'cus_12345' ) );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = 'woocommerce_payments';
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );
		$pi->must_save_payment_method_to_store();

		// Neither the order nor the request has an IP on the $0 setup-intent path either.
		$this->simulate_no_request_ip_address();

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_setup_intention( [ 'id' => 'seti_mock_123' ] ) );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( new WC_Payment_Token_CC() );

		$request->expects( $this->once() )
			->method( 'set_payment_method_types' );

		$request->expects( $this->never() )
			->method( 'set_mandate_data' );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );

		$this->card_gateway->settings['upe_enabled_payment_method_ids'] = [ 'card' ];
	}

	public function test_non_reusable_gateways_not_available_when_changing_payment_method_for_card() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::AFTERPAY ] );
		$this->prepare_gateway_for_availability_testing( $afterpay );
		$this->set_checkout_cart_total( 50 );
		$this->original_customer_billing_country = WC()->customer->get_billing_country();
		WC()->customer->set_billing_country( Country_Code::UNITED_STATES );

		$original_cart         = WC_Subscriptions_Cart::cart_contains_subscription();
		$original_subscription = WC_Subscriptions::$wcs_is_subscription;
		$original_manual       = WC_Subscriptions::$wcs_is_manual_renewal_enabled;
		$subscription_id       = 10;

		unset( $_GET['change_payment_method'] );
		WC_Subscriptions_Cart::set_cart_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_manual_renewal_enabled( '__return_false' );

		try {
			$this->assertTrue( $afterpay->is_available() );

			$_GET['change_payment_method'] = (string) $subscription_id;
			WC_Subscriptions::set_wcs_is_subscription(
				static function ( $order ) use ( $subscription_id ) {
					return (string) $subscription_id === $order;
				}
			);

			$this->assert_only_reusable_methods_available_for_subscriptions();
			foreach ( $this->get_gateways( [ Payment_Method::CARD ] ) as $gateway ) {
				$this->assertFalse( $gateway->is_available(), $gateway->id );
			}
		} finally {
			WC_Subscriptions_Cart::set_cart_contains_subscription( $original_cart );
			WC_Subscriptions::set_wcs_is_subscription( $original_subscription );
			WC_Subscriptions::set_wcs_is_manual_renewal_enabled( $original_manual );
		}
	}

	public function test_gateway_enabled_when_payment_method_is_enabled() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::AFTERPAY, Payment_Method::CARD, Payment_Method::P24, Payment_Method::BANCONTACT ] );
		$this->prepare_gateway_for_availability_testing( $afterpay );

		$this->assertTrue( $afterpay->is_available() );
	}

	public function test_gateway_disabled_when_payment_method_is_disabled() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::P24, Payment_Method::BANCONTACT ] );
		$this->prepare_gateway_for_availability_testing( $afterpay );

		$this->assertFalse( $afterpay->is_available() );
	}

	public function test_disabled_split_gateway_is_unavailable_without_reading_the_account() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'enabled', 'no' );
		$afterpay->init_settings();

		// Each per-method check reads the account: its country, capabilities, supported currencies or status.
		$this->mock_wcpay_account->expects( $this->never() )->method( $this->anything() );

		$this->assertFalse( $afterpay->is_available() );
	}

	/**
	 * @dataProvider manual_capture_gateway_provider
	 */
	public function test_manual_capture_keeps_only_payment_methods_that_can_capture_later( $payment_method_id ) {
		$this->card_gateway->update_option( 'manual_capture', 'yes' );
		$gateway = $this->get_gateway( $payment_method_id );
		$gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::LINK, Payment_Method::KLARNA, Payment_Method::AMAZON_PAY, Payment_Method::BANCONTACT ] );

		$this->assertSame(
			[ 'card', 'link', 'klarna', 'amazon_pay' ],
			array_values( $gateway->get_upe_enabled_payment_method_ids_based_on_manual_capture() )
		);
	}

	public function manual_capture_gateway_provider() {
		return [
			'card'       => [ Payment_Method::CARD ],
			'amazon_pay' => [ Payment_Method::AMAZON_PAY ],
			'klarna'     => [ Payment_Method::KLARNA ],
		];
	}

	public function test_gateway_disabled_when_card_gateway_is_disabled() {
		$this->card_gateway->update_option( 'enabled', 'no' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::AFTERPAY, Payment_Method::CARD, Payment_Method::P24, Payment_Method::BANCONTACT ] );
		$this->prepare_gateway_for_availability_testing( $afterpay );

		$this->assertFalse( $afterpay->is_available() );
	}

	public function test_gateway_disabled_when_payment_method_capability_not_active() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::AFTERPAY, Payment_Method::CARD, Payment_Method::P24, Payment_Method::BANCONTACT ] );

		// Simulate capability status is not 'active'.
		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => [
						'afterpay_clearpay_payments' => 'inactive',
						'card_payments'              => 'active',
					],
					'capability_requirements' => [
						'afterpay_clearpay_payments' => [],
						'card_payments'              => [],
					],
				]
			);

		$this->assertFalse( $afterpay->is_available() );
	}

	public function test_gateway_disabled_when_payment_method_capability_missing() {
		$this->card_gateway->update_option( 'enabled', 'yes' );
		$afterpay = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::AFTERPAY, Payment_Method::CARD, Payment_Method::P24, Payment_Method::BANCONTACT ] );

		// Simulate capability key is missing.
		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => [
						'card_payments' => 'active',
					],
					'capability_requirements' => [
						'card_payments' => [],
					],
				]
			);

		$this->assertFalse( $afterpay->is_available() );
	}

	public function provider_test_bnpl_on_order_pay_page(): array {
		return [
			[ Payment_Method::AFTERPAY ],
			[ Payment_Method::AFFIRM ],
		];
	}

	/**
	 * Gives the request the order key from the order's payment link, as the order's customer.
	 *
	 * @param WC_Order $order Order being paid.
	 */
	private function authorize_order_pay_request( WC_Order $order ) {
		$_GET['key'] = $order->get_order_key();
		wp_set_current_user( $order->get_user_id() );
	}

	/**
	 * Tests that BNPL gateways are disabled on the order pay page when shipping data is missing.
	 *
	 * @dataProvider provider_test_bnpl_on_order_pay_page
	 */
	public function test_bnpl_gateway_disabled_on_order_pay_page_when_missing_shipping_data( string $gateway_id ): void {
		global $wp;

		// Create order with insufficient address data for BNPL.
		$order = WC_Helper_Order::create_order();
		$order->set_billing_address_1( '' );
		$order->set_billing_city( '' );
		$order->set_billing_state( '' );
		$order->set_billing_postcode( '' );
		$order->set_billing_country( '' );
		$order->set_shipping_address_1( '' );
		$order->set_shipping_city( '' );
		$order->set_shipping_state( '' );
		$order->set_shipping_postcode( '' );
		$order->set_shipping_country( '' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$this->authorize_order_pay_request( $order );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		$bnpl_gateway = $this->get_gateway( $gateway_id );
		$bnpl_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, $gateway_id ] );
		$this->prepare_gateway_for_availability_testing( $bnpl_gateway );

		$this->assertFalse( $bnpl_gateway->is_available() );
	}

	/**
	 * Tests that BNPL gateways are enabled on the order pay page when sufficient shipping data is available.
	 *
	 * @dataProvider provider_test_bnpl_on_order_pay_page
	 */
	public function test_bnpl_gateway_enabled_on_order_pay_page_when_sufficient_shipping_data_available( string $gateway_id ): void {
		global $wp;

		// Create order with sufficient address data for BNPL.
		$order = WC_Helper_Order::create_order();
		$order->set_shipping_last_name( 'Tribbiani' );
		$order->set_shipping_address_1( '123 Main St' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( 'US' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$this->authorize_order_pay_request( $order );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		$bnpl_gateway = $this->get_gateway( $gateway_id );
		$bnpl_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, $gateway_id ] );
		$this->prepare_gateway_for_availability_testing( $bnpl_gateway );

		$this->assertTrue( $bnpl_gateway->is_available() );
	}

	public function test_affirm_gateway_disabled_on_order_pay_page_when_missing_name() {
		global $wp;

		// Create order with sufficient address data but missing name for Affirm.
		$order = WC_Helper_Order::create_order();
		$order->set_shipping_address_1( '123 Main St' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_first_name( '' );
		$order->set_shipping_last_name( '' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$this->authorize_order_pay_request( $order );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		$affirm_gateway = $this->get_gateway( Payment_Method::AFFIRM );
		$affirm_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::AFFIRM ] );
		$this->prepare_gateway_for_availability_testing( $affirm_gateway );

		$this->assertFalse( $affirm_gateway->is_available() );
	}

	public function test_affirm_gateway_enabled_on_order_pay_page_when_name_present() {
		global $wp;

		// Create order with sufficient address data and name for Affirm.
		$order = WC_Helper_Order::create_order();
		$order->set_shipping_address_1( '123 Main St' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_first_name( 'John' );
		$order->set_shipping_last_name( 'Doe' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$this->authorize_order_pay_request( $order );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		$affirm_gateway = $this->get_gateway( Payment_Method::AFFIRM );
		$affirm_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::AFFIRM ] );
		$this->prepare_gateway_for_availability_testing( $affirm_gateway );

		$this->assertTrue( $affirm_gateway->is_available() );
	}

	public function test_affirm_gateway_ignores_order_address_on_order_pay_page_without_order_key() {
		global $wp;

		// Missing name, which would disable Affirm if the order were read.
		$order = WC_Helper_Order::create_order();
		$order->set_shipping_address_1( '123 Main St' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_first_name( '' );
		$order->set_shipping_last_name( '' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$_GET['key'] = 'wc_order_wrongkey';
		wp_set_current_user( $order->get_user_id() );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		$affirm_gateway = $this->get_gateway( Payment_Method::AFFIRM );
		$affirm_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::AFFIRM ] );
		$this->prepare_gateway_for_availability_testing( $affirm_gateway );

		$this->assertTrue( $affirm_gateway->is_available() );
	}

	public function test_afterpay_gateway_not_affected_by_name_validation() {
		global $wp;

		// Create order with sufficient address data but missing name.
		$order = WC_Helper_Order::create_order();
		$order->set_shipping_address_1( '123 Main St' );
		$order->set_shipping_city( 'New York' );
		$order->set_shipping_state( 'NY' );
		$order->set_shipping_postcode( '10001' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_first_name( '' );
		$order->set_shipping_last_name( '' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$this->authorize_order_pay_request( $order );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		$afterpay_gateway = $this->get_gateway( Payment_Method::AFTERPAY );
		$afterpay_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::AFTERPAY ] );
		$this->prepare_gateway_for_availability_testing( $afterpay_gateway );

		// Afterpay should not be affected by missing name validation.
		$this->assertTrue( $afterpay_gateway->is_available() );
	}

	public function test_non_bnpl_gateway_not_affected_by_order_pay_validation() {
		global $wp;

		// Create order with insufficient address data.
		$order = WC_Helper_Order::create_order();
		$order->set_billing_address_1( '' );
		$order->set_billing_city( '' );
		$order->set_billing_state( '' );
		$order->set_billing_postcode( '' );
		$order->set_billing_country( '' );
		$order->save();

		set_query_var( 'order-pay', $order->get_id() );
		$wp->set_query_var( 'order-pay', $order->get_id() );
		$this->authorize_order_pay_request( $order );

		$this->card_gateway->update_option( 'enabled', 'yes' );

		// Test that card gateway is not affected by order-pay validation.
		$card_gateway = $this->get_gateway( Payment_Method::CARD );
		$card_gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::AFTERPAY, Payment_Method::CARD, Payment_Method::AFFIRM ] );
		$this->prepare_gateway_for_availability_testing( $card_gateway );

		$this->assertTrue( $card_gateway->is_available() );
	}

	public function test_process_payment_for_order_cc_payment_method() {
		$payment_method                              = 'woocommerce_payments';
		$expected_upe_payment_method_for_pi_creation = 'card';
		$order                                       = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_payment_methods' )
			->with( [ $expected_upe_payment_method_for_pi_creation ] );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function test_process_payment_for_order_upe_payment_method() {
		$payment_method                              = 'woocommerce_payments_sepa_debit';
		$expected_upe_payment_method_for_pi_creation = 'sepa_debit';
		$order                                       = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', 'sepa_debit' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_payment_methods' )
			->with( [ $expected_upe_payment_method_for_pi_creation ] );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );

		$this->get_gateway( Payment_Method::SEPA )->process_payment_for_order( WC()->cart, $pi );
	}

	/**
	 * @dataProvider process_payment_for_order_afterpay_clearpay_provider
	 */
	public function test_process_payment_for_order_afterpay_clearpay( array $billing_address, array $shipping_address, array $locale_data, ?array $expected_shipping ) {
		$payment_method = Payment_Method::AFTERPAY;
		$order          = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( 100 );
		$order->set_address(
			$billing_address + [
				'first_name' => 'Alex',
				'last_name'  => 'Hill',
				'address_1'  => '12 Hill Road',
				'email'      => 'alex@example.org',
				'phone'      => '555-32123',
			],
			'billing'
		);
		$order->set_address( $shipping_address, 'shipping' );
		$order->save();

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';
		$_POST['payment_method']               = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . $payment_method;
		$pi                                    = new Payment_Information( 'pm_test', $order, null, null, null, null, null, '', $payment_method );

		if ( null === $expected_shipping ) {
			$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );
			$this->expectException( Invalid_Address_Exception::class );
		} else {
			$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
			$request->expects( $this->once() )
				->method( 'set_payment_methods' )
				->with( [ 'afterpay_clearpay' ] );
			$request->expects( $this->once() )
				->method( 'set_shipping' )
				->with( $this->matches_payment_address_payload( $expected_shipping ) );
			$request->expects( $this->once() )
				->method( 'format_response' )
				->willReturn( WC_Helper_Intention::create_intention( [ 'status' => 'success' ] ) );
		}

		WC()->countries->locale = $locale_data;

		$afterpay_gateway = $this->get_gateway( $payment_method );

		$afterpay_gateway->process_payment_for_order( WC()->cart, $pi );
	}

	public function process_payment_for_order_afterpay_clearpay_provider() {
		return [
			'valid full billing address used as fallback'  => [
				'billing_address'   => [
					'city'     => 'WooCity',
					'state'    => 'NY',
					'postcode' => '12345',
					'country'  => Country_Code::UNITED_STATES,
				],
				'shipping_address'  => [
					'city'    => 'Boston',
					'country' => Country_Code::UNITED_STATES,
				],
				// An empty locale data means all fields should be required.
				'locale_data'       => [],
				'expected_shipping' => [
					'name'    => 'Alex Hill',
					'address' => [
						'country'     => 'US',
						'line1'       => '12 Hill Road',
						'line2'       => '',
						'city'        => 'WooCity',
						'state'       => 'NY',
						'postal_code' => '12345',
					],
				],
			],
			'with incomplete address'                      => [
				'billing_address'   => [
					'city'     => 'WooCity',
					'state'    => '',
					'postcode' => '12345',
					'country'  => Country_Code::UNITED_STATES,
				],
				'shipping_address'  => [],
				'locale_data'       => [
					// A missing `required` attribute means that the field will be required.
					Country_Code::UNITED_STATES => [ 'state' => [ 'label' => 'State' ] ],
				],
				'expected_shipping' => null,
			],
			'valid shipping preferred with optional state' => [
				'billing_address'   => [
					'city'     => 'London',
					'state'    => '',
					'postcode' => 'HA9 9LY',
					'country'  => Country_Code::UNITED_KINGDOM,
				],
				'shipping_address'  => [
					'first_name' => 'Jamie',
					'last_name'  => 'River',
					'address_1'  => '34 River Street',
					'address_2'  => 'Unit 2',
					'city'       => 'Chester',
					'state'      => '',
					'postcode'   => 'CH1 1AA',
					'country'    => Country_Code::UNITED_KINGDOM,
				],
				'locale_data'       => [
					Country_Code::UNITED_KINGDOM => [ 'state' => [ 'required' => false ] ],
				],
				'expected_shipping' => [
					'name'    => 'Jamie River',
					'address' => [
						'country'     => 'GB',
						'line1'       => '34 River Street',
						'line2'       => 'Unit 2',
						'city'        => 'Chester',
						'state'       => '',
						'postal_code' => 'CH1 1AA',
					],
				],
			],
			'optional state and postcode'                  => [
				'billing_address'   => [
					'city'     => 'London',
					'state'    => '',
					'postcode' => '',
					'country'  => Country_Code::UNITED_KINGDOM,
				],
				'shipping_address'  => [],
				'locale_data'       => [
					Country_Code::UNITED_KINGDOM => [
						'state'    => [ 'required' => false ],
						'postcode' => [ 'required' => false ],
					],
				],
				'expected_shipping' => [
					'name'    => 'Alex Hill',
					'address' => [
						'country'     => 'GB',
						'line1'       => '12 Hill Road',
						'line2'       => '',
						'city'        => 'London',
						'state'       => '',
						'postal_code' => '',
					],
				],
			],
			'optional state, invalid address'              => [
				'billing_address'   => [
					'city'     => '',
					'state'    => 'London',
					'postcode' => 'HA9 9LY',
					'country'  => Country_Code::UNITED_KINGDOM,
				],
				'shipping_address'  => [],
				'locale_data'       => [
					Country_Code::UNITED_KINGDOM => [ 'state' => [ 'required' => false ] ],
				],
				'expected_shipping' => null,
			],
		];
	}

	public function test_process_payment_caches_mimimum_amount_and_displays_error_upon_exception() {
		delete_transient( 'wcpay_minimum_amount_usd' );

		$amount   = 0.45;
		$customer = 'cus_12345';

		$order = WC_Helper_Order::create_order();
		$order->set_total( $amount );
		$order->save();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->will( $this->returnValue( $customer ) );

		$_POST = [
			'wcpay-payment-method' => $pm = 'pm_mock',
			'payment_method'       => 'woocommerce_payments',
		];

		$this->get_fraud_prevention_service_mock()
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( false );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( (int) ( $amount * 100 ) );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( $pm );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( $customer );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->will( $this->throwException( new Amount_Too_Small_Exception( 'Error: Amount must be at least $60 usd', 6000, 'usd', 400 ) ) );

		$this->card_gateway->process_payment( $order->get_id() );
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( 'The selected payment method requires a total amount of at least $60.00.', $error_notices['error'][0]['notice'] );
		$this->assertEquals( '6000', get_transient( 'wcpay_minimum_amount_usd' ) );
	}

	public function test_process_payment_through_another_payment_method_gateway_uses_manual_capture() {
		$this->card_gateway->update_option( 'manual_capture', 'yes' );
		$amazon_pay_gateway = $this->get_gateway( Payment_Method::AMAZON_PAY );
		$this->set_payment_gateway_map( [ Payment_Method::AMAZON_PAY => $amazon_pay_gateway ] );
		$order = WC_Helper_Order::create_order();

		$_POST = [
			'wcpay-payment-method' => 'pm_mock',
			'payment_method'       => 'woocommerce_payments_amazon_pay',
		];

		$this->get_fraud_prevention_service_mock()
			->method( 'is_enabled' )
			->willReturn( false );

		// process_payment() catches every exception, a failed mock expectation included, so the
		// argument is recorded and checked after the call instead.
		$capture_methods = [];
		$request         = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->method( 'set_capture_method' )
			->willReturnCallback(
				function ( $manual_capture ) use ( &$capture_methods ) {
					$capture_methods[] = $manual_capture;
				}
			);
		$request->method( 'format_response' )
			->willThrowException( new API_Exception( 'Error', 'error', 500 ) );

		$amazon_pay_gateway->process_payment( $order->get_id() );

		$this->assertSame( [ true ], $capture_methods );
	}

	public function test_process_payment_rejects_if_missing_fraud_prevention_token() {
		$order = WC_Helper_Order::create_order();

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->card_gateway->process_payment( $order->get_id() );

		$this->assertSame(
			[
				'result'   => 'fail',
				'redirect' => '',
			],
			$result
		);
		$this->assertSame( [ "We're not able to process this payment. Please refresh the page and try again." ], array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	public function test_process_payment_still_checks_fraud_when_the_request_only_looks_like_woopay() {
		$order = WC_Helper_Order::create_order();

		// A Cart-Token plus `User-Agent: WooPay`, which is what any visitor can send. The
		// companion test below pins that consulting the service is what a real vouch skips.
		$_SERVER['HTTP_USER_AGENT'] = 'WooPay';
		$_SERVER['HTTP_CART_TOKEN'] = 'the.cart.token';

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( false );

		try {
			$this->card_gateway->process_payment( $order->get_id() );
		} finally {
			unset( $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_CART_TOKEN'] );
		}
	}

	public function test_process_payment_still_checks_fraud_when_the_vouch_is_stale() {
		$order = WC_Helper_Order::create_order();

		Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );

		// Sealed correctly, but outside the freshness window.
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header( time() - 3600 );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( false );

		try {
			$this->card_gateway->process_payment( $order->get_id() );
		} finally {
			unset( $_SERVER[ WooPay_Session::VOUCH_HEADER ], $_SERVER['HTTP_CART_TOKEN'] );
		}
	}

	public function test_process_payment_rejects_if_invalid_fraud_prevention_token() {
		$order = WC_Helper_Order::create_order();

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'incorrect-token' )
			->willReturn( false );

		$_POST['wcpay-fraud-prevention-token'] = 'incorrect-token';

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->card_gateway->process_payment( $order->get_id() );

		$this->assertSame(
			[
				'result'   => 'fail',
				'redirect' => '',
			],
			$result
		);
		$this->assertSame( [ "We're not able to process this payment. Please refresh the page and try again." ], array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	public function test_process_payment_marks_order_as_blocked_for_fraud() {
		$order = WC_Helper_Order::create_order();

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'is_stripe_connected' )
			->willReturn( true );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'correct-token' )
			->willReturn( true );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( false );

		$mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$mock_order_service
			->expects( $this->once() )
			->method( 'mark_order_blocked_for_fraud' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway(
			[ 'prepare_payment_information', 'process_payment_for_order' ],
			[ WC_Payments_Order_Service::class => $mock_order_service ]
		);

		$error_message = "There's a problem with this payment. Please try again or use a different payment method.";

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new API_Exception( $error_message, 'wcpay_blocked_by_fraud_rule', 400, 'card_error' ) );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );
		$this->assertEquals( 'fail', $result['result'] );
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $error_message, $error_notices['error'][0]['notice'] );
	}

	public function test_process_payment_marks_order_as_blocked_for_fraud_avs_mismatch() {
		$ruleset_config = [
			[
				'key'     => 'avs_verification',
				'outcome' => 'block',
				'check'   => [
					'key'      => 'avs_mismatch',
					'operator' => 'equals',
					'value'    => true,
				],
			],
		];
		set_transient( 'wcpay_fraud_protection_settings', $ruleset_config, DAY_IN_SECONDS );

		$order = WC_Helper_Order::create_order();

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'is_stripe_connected' )
			->willReturn( true );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'correct-token' )
			->willReturn( true );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( false );

		$mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$mock_order_service
			->expects( $this->once() )
			->method( 'mark_order_blocked_for_fraud' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway(
			[ 'prepare_payment_information', 'process_payment_for_order' ],
			[ WC_Payments_Order_Service::class => $mock_order_service ]
		);

		$error_message = "There's a problem with this payment. Please try again or use a different payment method.";

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new API_Exception( $error_message, 'incorrect_zip', 400, 'card_error' ) );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );
		$this->assertEquals( 'fail', $result['result'] );
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $error_message, $error_notices['error'][0]['notice'] );

		delete_transient( 'wcpay_fraud_protection_settings' );
	}

	public function test_process_payment_marks_order_as_blocked_for_postal_code_mismatch() {
		$ruleset_config = [
			[
				'key'     => 'address_mismatch',
				'outcome' => 'block',
				'check'   => [
					'key'      => 'address_mismatch',
					'operator' => 'equals',
					'value'    => true,
				],
			],
		];
		set_transient( 'wcpay_fraud_protection_settings', $ruleset_config, DAY_IN_SECONDS );

		$order = WC_Helper_Order::create_order();

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'is_stripe_connected' )
			->willReturn( true );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'correct-token' )
			->willReturn( true );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( false );

		$mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$mock_order_service
			->expects( $this->never() )
			->method( 'mark_order_blocked_for_fraud' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway(
			[ 'prepare_payment_information', 'process_payment_for_order' ],
			[ WC_Payments_Order_Service::class => $mock_order_service ]
		);

		$error_message = 'We couldn’t verify the postal code in your billing address. Make sure the information is current with your card issuing bank and try again.';

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new API_Exception( $error_message, 'incorrect_zip', 400, 'card_error' ) );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );
		$this->assertEquals( 'fail', $result['result'] );
		$error_notices = WC()->session->get( 'wc_notices' );
		$this->assertNotEmpty( $error_notices );
		$this->assertEquals( $error_message, $error_notices['error'][0]['notice'] );

		delete_transient( 'wcpay_fraud_protection_settings' );
	}

	/**
	 * Regression test for WOOPMNT-6145.
	 *
	 * When the payment intent has already succeeded but a third-party plugin
	 * hooked into a post-payment WooCommerce hook (e.g. Square's inventory sync
	 * on woocommerce_reduce_order_stock) throws an exception that escapes
	 * process_payment_for_order(), the catch block must NOT flip the order to
	 * Failed nor return 'fail' to the checkout. Doing so caused merchants to
	 * see successfully-paid orders marked Failed, customers to retry payments,
	 * and resulting duplicate charges.
	 */
	public function test_process_payment_does_not_mark_failed_when_intent_succeeded_and_downstream_throws() {
		$order = WC_Helper_Order::create_order();

		$mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$mock_order_service
			->expects( $this->any() )
			->method( 'get_intention_status_for_order' )
			->willReturn( Intent_Status::SUCCEEDED );

		$expected_redirect = 'https://example.com/test-redirect';

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway(
			[ 'prepare_payment_information', 'process_payment_for_order', 'get_return_url' ],
			[ WC_Payments_Order_Service::class => $mock_order_service ]
		);

		$mock_wcpay_gateway
			->expects( $this->any() )
			->method( 'get_return_url' )
			->willReturn( $expected_redirect );

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new Exception( 'Auth credentials missing' ) );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $expected_redirect, $result['redirect'] );

		// WC_Helper_Order::create_order() produces a 'pending' order; the
		// guard must leave the status unchanged when the downstream throw is
		// caught after the intent has succeeded.
		$persisted_order = wc_get_order( $order->get_id() );
		$this->assertSame( Order_Status::PENDING, $persisted_order->get_status() );

		$notes               = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$matching_note_count = count(
			array_filter(
				$notes,
				function ( $note ) {
					return false !== stripos( $note->content, 'Auth credentials missing' );
				}
			)
		);
		$this->assertGreaterThan( 0, $matching_note_count, 'Expected an order note containing the downstream error message.' );
	}

	/**
	 * Sanity counterpart to the WOOPMNT-6145 regression test above.
	 *
	 * When the intent has not succeeded, a thrown exception must still flip
	 * the order to Failed and return 'fail' to the checkout. Locks in the
	 * existing behavior so the new guard does not over-broaden.
	 */
	public function test_process_payment_still_marks_failed_when_intent_not_succeeded_and_downstream_throws() {
		$order = WC_Helper_Order::create_order();

		$mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		$mock_order_service
			->expects( $this->any() )
			->method( 'get_intention_status_for_order' )
			->willReturn( '' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway(
			[ 'prepare_payment_information', 'process_payment_for_order' ],
			[ WC_Payments_Order_Service::class => $mock_order_service ]
		);

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );

		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new Exception( 'Genuine payment failure' ) );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'fail', $result['result'] );

		$persisted_order = wc_get_order( $order->get_id() );
		$this->assertSame( Order_Status::FAILED, $persisted_order->get_status() );

		// Counterpart assertion: the WOOPMNT-6145 guard must NOT fire on the
		// failure path, so the diagnostic note must be absent.
		$notes      = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$guard_note = array_filter(
			$notes,
			function ( $note ) {
				return false !== stripos( $note->content, 'Payment succeeded, but a downstream error occurred' );
			}
		);
		$this->assertEmpty( $guard_note, 'Guard diagnostic note must not appear on the failure path.' );
	}

	/**
	 * A subscription keeps the succeeded intent of an earlier card change, and nothing clears it. A later
	 * card change that is declined must still fail and bump the failed-transaction limiter, rather than reuse
	 * that stale succeeded status and report success. A real decline throws before a new setup intent is
	 * attached, so the stored intent id is unchanged from before the attempt.
	 */
	public function test_process_payment_fails_when_declined_card_change_follows_an_earlier_succeeded_intent() {
		$order = WC_Helper_Order::create_order();

		// Stored state left by an earlier successful card change on the subscription.
		$this->order_service->set_intent_id_for_order( $order, 'seti_earlier_change' );
		$this->order_service->set_intention_status_for_order( $order, Intent_Status::SUCCEEDED );

		$_GET['change_payment_method'] = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );

		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new API_Exception( 'Your card was declined.', 'card_declined', 402, 'card_error' ) );

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'bump' );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'fail', $result['result'] );
	}

	public function test_declined_retry_removes_earlier_payment_method_details() {
		$order              = $this->create_order_with_link_attempt();
		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock', $order ) );
		$mock_wcpay_gateway
			->method( 'process_payment_for_order' )
			->willThrowException( $this->create_decline_with_intent( self::DECLINED_RETRY_INTENT_ID ) );

		$mock_wcpay_gateway->process_payment( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details' ) );
		$this->assertSame( 'pi_declined_retry', $order->get_meta( '_intent_id' ) );
	}

	public function test_declined_retry_on_the_same_intent_keeps_payment_method_details() {
		$order              = $this->create_order_with_link_attempt();
		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock', $order ) );
		$mock_wcpay_gateway
			->method( 'process_payment_for_order' )
			->willThrowException( $this->create_decline_with_intent( self::EARLIER_ATTEMPT_INTENT_ID ) );

		$mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( [ 'type' => 'link' ], $this->order_service->get_payment_method_details( wc_get_order( $order->get_id() ) ) );
	}

	public function test_declined_subscription_payment_method_change_keeps_payment_method_details() {
		$order                         = $this->create_order_with_link_attempt();
		$_GET['change_payment_method'] = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );
		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock', $order ) );
		$mock_wcpay_gateway
			->method( 'process_payment_for_order' )
			->willThrowException( $this->create_decline_with_intent( self::DECLINED_RETRY_INTENT_ID ) );

		$mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( [ 'type' => 'link' ], $this->order_service->get_payment_method_details( wc_get_order( $order->get_id() ) ) );
	}

	public function test_declined_confirmation_token_retry_removes_earlier_payment_method_id() {
		$order              = $this->create_order_with_link_attempt();
		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( self::CONFIRMATION_TOKEN, $order ) );
		$mock_wcpay_gateway
			->method( 'process_payment_for_order' )
			->willThrowException( $this->create_decline_with_intent( self::DECLINED_RETRY_INTENT_ID ) );

		$mock_wcpay_gateway->process_payment( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details' ) );
	}

	/**
	 * Creates an order whose earlier attempt was a Link payment.
	 */
	private function create_order_with_link_attempt(): WC_Order {
		$order = WC_Helper_Order::create_order();
		$this->order_service->set_payment_method_id_for_order( $order, self::EARLIER_ATTEMPT_PAYMENT_METHOD_ID );
		$this->order_service->set_intent_id_for_order( $order, self::EARLIER_ATTEMPT_INTENT_ID );
		$this->order_service->store_payment_method_details( $order, [ 'type' => 'link' ] );
		return $order;
	}

	/**
	 * Creates a card decline that names the intent the declined attempt created.
	 *
	 * @param string $intent_id The declined intent.
	 */
	private function create_decline_with_intent( string $intent_id ): API_Exception {
		return new API_Exception( 'Your card was declined.', 'card_declined', 402, 'card_error', null, 0, null, null, $intent_id );
	}

	/**
	 * Counterpart: the guard must still protect a genuine post-success downstream error on a subscription
	 * card change. When this attempt attaches a new setup intent and a later hook throws, the order status is
	 * preserved and the checkout completes as success.
	 */
	public function test_process_payment_preserves_success_when_subscription_card_change_attaches_new_intent_then_downstream_throws() {
		$order = WC_Helper_Order::create_order();

		$mock_order_service = $this->getMockBuilder( WC_Payments_Order_Service::class )
			->disableOriginalConstructor()
			->getMock();

		// The subscription carries an earlier change's intent before the attempt; this attempt then attaches
		// a new one, so the id read in the catch differs from the one captured before the try.
		$mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturnOnConsecutiveCalls( 'seti_earlier_change', 'seti_new_change' );

		$mock_order_service
			->method( 'get_intention_status_for_order' )
			->willReturn( Intent_Status::SUCCEEDED );

		$_GET['change_payment_method'] = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway(
			[ 'prepare_payment_information', 'process_payment_for_order', 'get_return_url' ],
			[ WC_Payments_Order_Service::class => $mock_order_service ]
		);

		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->method( 'get_return_url' )
			->willReturn( 'https://example.com/return' );

		// The card change succeeds (new intent attached above), then a downstream hook throws.
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' )
			->willThrowException( new Exception( 'Downstream hook failed after the card change succeeded' ) );

		$this->mock_rate_limiter
			->expects( $this->never() )
			->method( 'bump' );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_process_payment_continues_if_valid_fraud_prevention_token() {
		$order = WC_Helper_Order::create_order();

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'verify_token' )
			->with( 'correct-token' )
			->willReturn( true );

		$_POST['wcpay-fraud-prevention-token'] = 'correct-token';

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( false );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' );

		$mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_process_payment_continues_if_missing_fraud_prevention_token_but_request_is_vouched_by_woopay() {
		$order = WC_Helper_Order::create_order();

		// The credential itself, rather than a filter standing in for one. Turning
		// card-testing protection off is not something a shopper should be able to ask for.
		Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );

		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header();

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->never() )
			->method( 'is_enabled' );

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( false );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' );

		$mock_wcpay_gateway->process_payment( $order->get_id() );

		unset( $_SERVER[ WooPay_Session::VOUCH_HEADER ], $_SERVER['HTTP_CART_TOKEN'] );
	}

	public function test_process_payment_continues_if_missing_fraud_prevention_token_but_request_is_signed_on_the_signed_path() {
		$order = WC_Helper_Order::create_order();

		// A store the platform keeps on the signed path, where WooPay signs the checkout
		// instead of sending a vouch envelope.
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => true ] );
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->never() )
			->method( 'is_enabled' );

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( false );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'process_payment_for_order' );

		$mock_wcpay_gateway->process_payment( $order->get_id() );
	}

	public function test_process_payment_still_checks_fraud_for_a_signature_off_the_signed_path() {
		$order = WC_Helper_Order::create_order();

		// A store the platform moved off the signed path refuses a signature however well
		// formed, so it is no reason to skip card-testing protection there.
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => false ] );
		add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );

		$fraud_prevention_service_mock = $this->get_fraud_prevention_service_mock();

		$fraud_prevention_service_mock
			->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( false );

		$this->card_gateway->process_payment( $order->get_id() );
	}

	/**
	 * Seals a vouch envelope the way WooPay does, and encodes it for the header.
	 *
	 * @param int|null $timestamp Envelope timestamp, defaulting to now.
	 *
	 * @return string The header value.
	 */
	private function build_woopay_vouch_header( ?int $timestamp = null ): string {
		// Bound to the cart the request carries, as WooPay seals it.
		$_SERVER['HTTP_CART_TOKEN'] = 'the.cart.token';

		$key        = WooPay_Utilities::derive_key_for( WooPay_Utilities::VOUCH_KEY_PURPOSE );
		$iv         = openssl_random_pseudo_bytes( openssl_cipher_iv_length( 'aes-256-cbc' ) );
		$plaintext  = wp_json_encode(
			[
				'timestamp'  => $timestamp ?? time(),
				'cart_token' => hash( 'sha256', $_SERVER['HTTP_CART_TOKEN'] ),
			]
		);
		$ciphertext = openssl_encrypt( $plaintext, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv );

		$envelope = array_map(
			'base64_encode',
			[
				'data' => $ciphertext,
				'iv'   => $iv,
				'hash' => hash_hmac( 'sha256', $iv . $ciphertext, $key ),
			]
		);

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return base64_encode( wp_json_encode( $envelope ) );
	}

	public function test_get_upe_enabled_payment_method_statuses_with_empty_cache() {
		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn( [] );

		$this->assertEquals(
			[
				'card_payments' => [
					'status'       => 'active',
					'requirements' => [],
				],
			],
			$this->card_gateway->get_upe_enabled_payment_method_statuses()
		);
	}

	public function test_get_upe_enabled_payment_method_statuses_with_cache() {
		$caps             = [
			'card_payments'       => 'active',
			'sepa_debit_payments' => 'active',
		];
		$cap_requirements = [
			'card_payments'       => [],
			'sepa_debit_payments' => [],
		];
		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => $caps,
					'capability_requirements' => $cap_requirements,
				]
			);

		$this->assertEquals(
			[
				'card_payments'       => [
					'status'       => 'active',
					'requirements' => [],
				],
				'sepa_debit_payments' => [
					'status'       => 'active',
					'requirements' => [],
				],
			],
			$this->card_gateway->get_upe_enabled_payment_method_statuses()
		);
	}

	public function test_woopay_form_field_defaults() {
		// need to delete the existing options to ensure nothing is in the DB from the `setUp` phase, where the method is instantiated.
		delete_option( 'woocommerce_woocommerce_payments_settings' );

		$this->assertEquals(
			[ 'payment_request', 'woopay', 'amazon_pay' ],
			$this->card_gateway->get_option( 'express_checkout_product_methods' )
		);

		$this->assertEquals(
			[ 'payment_request', 'woopay', 'amazon_pay' ],
			$this->card_gateway->get_option( 'express_checkout_cart_methods' )
		);

		$this->assertEquals(
			[ 'payment_request', 'woopay', 'amazon_pay' ],
			$this->card_gateway->get_option( 'express_checkout_checkout_methods' )
		);

		$this->assertEquals(
			'By placing this order, you agree to our [terms] and understand our [privacy_policy].',
			$this->card_gateway->get_option( 'platform_checkout_custom_message' )
		);
	}

	public function test_is_woopay_enabled_returns_true() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->card_gateway->update_option( 'platform_checkout', 'yes' );
		wp_set_current_user( 1 );
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		$this->assertTrue( $this->woopay_utilities->should_enable_woopay( $this->card_gateway ) );

		remove_filter( 'woocommerce_is_checkout', '__return_true' );
	}

	public function test_update_is_woopay_enabled_turning_woopay_off_clears_woopay_enabled_by_default_flag() {
		$this->card_gateway->update_option( 'platform_checkout', 'yes' );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$this->card_gateway->update_is_woopay_enabled( false );

		$this->assertSame( 'no', $this->card_gateway->get_option( 'platform_checkout' ) );
		$this->assertFalse( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_update_is_woopay_enabled_false_while_already_off_keeps_woopay_enabled_by_default_flag() {
		// A settings save posts is_woopay_enabled even when unchanged; that is not a choice to turn WooPay off.
		$this->card_gateway->update_option( 'platform_checkout', 'no' );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$this->card_gateway->update_is_woopay_enabled( false );

		$this->assertSame( 'no', $this->card_gateway->get_option( 'platform_checkout' ) );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	public function test_update_is_woopay_enabled_true_keeps_woopay_enabled_by_default_flag() {
		$this->card_gateway->update_option( 'platform_checkout', 'no' );
		set_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT, true, DAY_IN_SECONDS );

		$this->card_gateway->update_is_woopay_enabled( true );

		$this->assertSame( 'yes', $this->card_gateway->get_option( 'platform_checkout' ) );
		$this->assertTrue( get_transient( WC_Payments_Account::WOOPAY_ENABLED_BY_DEFAULT_TRANSIENT ) );
	}

	/**
	 * Arranges a checkout page with a payable cart and the given account eligibility.
	 *
	 * @param bool $eligible Whether the account qualifies for platform checkout.
	 */
	private function set_up_paid_platform_checkout( bool $eligible = true ): void {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => $eligible ] );
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		$this->set_checkout_cart_total( 50 );
	}

	public function test_should_use_stripe_platform_on_checkout_page_not_woopay_eligible() {
		$this->set_up_paid_platform_checkout( false );
		$this->card_gateway->update_option( 'platform_checkout', 'yes' );

		$this->assertFalse( $this->card_gateway->should_use_stripe_platform_on_checkout_page() );
	}

	public function test_should_use_stripe_platform_on_checkout_page_not_woopay() {
		$this->set_up_paid_platform_checkout();
		$this->card_gateway->update_option( 'platform_checkout', 'no' );

		$this->assertFalse( $this->card_gateway->should_use_stripe_platform_on_checkout_page() );
	}

	/**
	 * Create a partial mock for WC_Payment_Gateway_WCPay class.
	 *
	 * @param array $methods                 Method names that need to be mocked.
	 * @param array $constructor_replacement Array of constructor arguments that need to be replaced.
	 * The key is the class name and the value is the replacement object.
	 * [ WC_Payments_Order_Service::class => $mock_order_service ]
	 *
	 * @return MockObject|WC_Payment_Gateway_WCPay
	 */
	private function get_partial_mock_for_gateway( array $methods = [], array $constructor_replacement = [] ) {
		$constructor_args = [
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$this->mock_payment_method,
			[ $this->mock_payment_method ],
			$this->order_service,
			$this->mock_dpps,
			$this->mock_localization_service,
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$this->mock_rate_limiter,
		];

		foreach ( $constructor_replacement as $key => $value ) {
			foreach ( $constructor_args as $index => $arg ) {
				if ( $arg instanceof $key ) {
					$constructor_args[ $index ] = $value;
				}
			}
		}

		return $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->setConstructorArgs( $constructor_args )
			->setMethods( $methods )
			->getMock();
	}


	/**
	 * Tests that no payment is processed when the $_POST 'is-woopay-preflight-check` is present.
	 */
	public function test_no_payment_is_processed_for_woopay_preflight_check_request() {
		Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );

		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header();
		$_POST['is-woopay-preflight-check']      = true;

		// Arrange: Create an order to test with.
		$order_data = [
			'status' => 'draft',
			'total'  => '100',
		];

		$order = wc_create_order( $order_data );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'process_payment_for_order' ] );

		// Assert: No payment was processed.
		$mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'process_payment_for_order' );

		// Act: process payment.
		try {
			$result = $mock_wcpay_gateway->process_payment( $order->get_id() );
		} finally {
			unset( $_SERVER[ WooPay_Session::VOUCH_HEADER ], $_SERVER['HTTP_CART_TOKEN'] );
		}

		$this->assertSame(
			[
				'result'   => 'success',
				'redirect' => '',
			],
			$result
		);
		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * An unverified preflight must neither charge the shopper nor report success.
	 */
	public function test_payment_is_rejected_for_an_unverified_preflight_check_request() {
		// A Cart-Token and `User-Agent: WooPay`, but no vouch or signature.
		$_SERVER['HTTP_USER_AGENT']         = 'WooPay';
		$_SERVER['HTTP_CART_TOKEN']         = 'the.cart.token';
		$_POST['is-woopay-preflight-check'] = true;

		$order = WC_Helper_Order::create_order();

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );

		// Assert: A failed preflight must not become a payment attempt.
		$mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'process_payment_for_order' );

		// Act: process payment.
		try {
			$result = $mock_wcpay_gateway->process_payment( $order->get_id() );
			$this->assertSame(
				[
					'result'   => 'fail',
					'redirect' => '',
				],
				$result
			);
			$this->assertFalse( wc_get_order( $order->get_id() )->is_paid() );
		} finally {
			unset( $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_CART_TOKEN'], $_POST['is-woopay-preflight-check'] );
		}
	}

	/**
	 * Coupon usage limits still apply when a preflight can't be verified.
	 *
	 * @dataProvider invalid_preflight_proof_provider
	 * @param string $proof Invalid or missing WooPay credential.
	 */
	public function test_unverified_preflight_keeps_coupon_usage_limits( string $proof ) {
		$server = $_SERVER;
		Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );
		$_SERVER['HTTP_USER_AGENT'] = 'WooPay';
		$_SERVER['HTTP_CART_TOKEN'] = 'the.cart.token';
		unset( $_SERVER[ WooPay_Session::VOUCH_HEADER ] );

		if ( 'malformed' === $proof ) {
			$_SERVER[ WooPay_Session::VOUCH_HEADER ] = 'invalid!';
		} elseif ( 'stale' === $proof ) {
			$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header( time() - 3600 );
		} elseif ( 'different_cart' === $proof ) {
			$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header();
			$_SERVER['HTTP_CART_TOKEN']              = 'another.cart.token';
		} elseif ( 'signature_off_signed_path' === $proof ) {
			$this->mock_cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => false ] );
			add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
		}

		$order   = WC_Helper_Order::create_order( 0 );
		$request = $this->create_woopay_preflight_request();

		try {
			$response = $this->card_gateway->remove_all_actions_on_preflight_check( null, [], $request );

			foreach ( [ 'global', 'per_user' ] as $limit ) {
				$coupon = new WC_Coupon();
				$coupon->set_code( 'spent-' . $limit );
				$coupon->set_discount_type( 'fixed_cart' );
				$coupon->set_amount( 25 );
				if ( 'global' === $limit ) {
					$coupon->set_usage_limit( 1 );
				} else {
					$coupon->set_usage_limit_per_user( 1 );
				}
				$coupon->save();
				$coupon->increase_usage_count( $order->get_billing_email() );

				$validation = $order->apply_coupon( $coupon );
				$this->assertWPError( $validation );
				$this->assertStringContainsStringIgnoringCase( 'usage limit', $validation->get_error_message() );
				$this->assertSame( 1, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
			}

			$this->assertWPError( $response );
			$this->assertSame( 'wcpay_invalid_woopay_preflight', $response->get_error_code() );
		} finally {
			$_SERVER = $server;
			remove_filter( 'woocommerce_coupon_hold_minutes', '__return_zero', PHP_INT_MAX );
		}
	}

	/**
	 * @return array Invalid WooPay credentials.
	 */
	public function invalid_preflight_proof_provider(): array {
		return [
			'missing'                   => [ 'missing' ],
			'malformed'                 => [ 'malformed' ],
			'stale'                     => [ 'stale' ],
			'different cart'            => [ 'different_cart' ],
			'signature off signed path' => [ 'signature_off_signed_path' ],
		];
	}

	/**
	 * The last coupon use must remain available after an authenticated dry run.
	 *
	 * @dataProvider valid_preflight_proof_provider
	 * @param string $proof WooPay credential used for the preflight.
	 */
	public function test_verified_preflight_preserves_the_last_coupon_use( string $proof ) {
		$server          = $_SERVER;
		$applied_coupons = WC()->cart->get_applied_coupons();
		if ( 'vouch' === $proof ) {
			Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );
			$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header();
		} else {
			$this->mock_cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => true ] );
			add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
		}

		$order = WC_Helper_Order::create_order();
		$order->set_status( 'checkout-draft' );
		$order->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( 'last-use' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 25 );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->save();
		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( $coupon->get_code() );
		$coupon_item->set_discount( 25 );
		$order->add_item( $coupon_item );
		$order->save();
		WC()->cart->set_applied_coupons( [ $coupon->get_code() ] );

		$discounts = new WC_Discounts( $order );
		$gateway   = $this->get_partial_mock_for_gateway( [ 'process_payment_for_order' ] );
		$gateway->expects( $this->never() )->method( 'process_payment_for_order' );
		$_POST['is-woopay-preflight-check'] = true;
		// Another plugin setting its own hold time must not bring the hold back.
		$hold_minutes = function () {
			return 60;
		};
		add_filter( 'woocommerce_coupon_hold_minutes', $hold_minutes, 20 );

		try {
			$response = $gateway->remove_all_actions_on_preflight_check( null, [], $this->create_woopay_preflight_request() );
			$this->assertNull( $response );
			$order->hold_applied_coupons( $order->get_billing_email() );
			$this->assertTrue( $discounts->is_coupon_valid( new WC_Coupon( $coupon->get_id() ) ) );
			$this->assertSame(
				[
					'result'   => 'success',
					'redirect' => '',
				],
				$gateway->process_payment( $order->get_id() )
			);
			$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
			$this->assertSame( 0, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		} finally {
			$_SERVER = $server;
			unset( $_POST['is-woopay-preflight-check'] );
			remove_filter( 'woocommerce_coupon_hold_minutes', '__return_zero', PHP_INT_MAX );
			remove_filter( 'woocommerce_coupon_hold_minutes', $hold_minutes, 20 );
			$order->get_data_store()->release_held_coupons( $order );
			WC()->cart->set_applied_coupons( $applied_coupons );
		}

		$this->assertTrue( $discounts->is_coupon_valid( new WC_Coupon( $coupon->get_id() ) ) );
		$order->payment_complete();
		$this->assertSame( 1, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		$this->assertWPError( $discounts->is_coupon_valid( new WC_Coupon( $coupon->get_id() ) ) );
	}

	/**
	 * @return array Supported WooPay credentials.
	 */
	public function valid_preflight_proof_provider(): array {
		return [
			'vouch'     => [ 'vouch' ],
			'signature' => [ 'signature' ],
		];
	}

	/**
	 * On a fully discounted cart the preflight completes the order, so it must keep per-customer limits.
	 *
	 * @dataProvider valid_preflight_proof_provider
	 * @param string $proof WooPay credential used for the preflight.
	 */
	public function test_verified_preflight_keeps_per_customer_limit_on_a_free_cart( string $proof ) {
		$server = $_SERVER;
		if ( 'vouch' === $proof ) {
			Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );
			$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header();
		} else {
			$this->mock_cache->method( 'get' )->willReturn( [ 'platform_woopay_force_signed_requests' => true ] );
			add_filter( 'wcpay_woopay_is_signed_with_blog_token', '__return_true' );
		}
		wp_set_current_user( 0 );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( true );
		$product->set_regular_price( 25 );
		$product->save();

		$coupon = new WC_Coupon();
		$coupon->set_code( 'free-once-per-customer' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 100 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->save();
		$coupon->increase_usage_count( 'guest@example.com' );

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id() );
		WC()->cart->apply_coupon( $coupon->get_code() );

		$request = $this->create_woopay_preflight_request();
		$request->set_param(
			'billing_address',
			[
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
				'address_1'  => '60 29th Street',
				'city'       => 'San Francisco',
				'state'      => 'CA',
				'postcode'   => '94110',
				'country'    => 'US',
				'email'      => 'guest@example.com',
				'phone'      => '555-32123',
			]
		);
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		add_filter( 'rest_request_before_callbacks', [ $this->card_gateway, 'remove_all_actions_on_preflight_check' ], 10, 3 );
		// A free order needs no gateway, and other tests leave partly built ones registered.
		$gateways                                  = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = [];

		// The checkout trace uses a per-process source and persists beyond the test transaction.
		$discard_checkout_trace = static function ( $message, $level, $context ) {
			$is_checkout_trace = 'debug' === $level
				&& 0 === strpos( $context['source'] ?? '', 'place-order-debug-' )
				&& is_string( $message ) && 0 === strpos( $message, '[Store API #' );

			return $is_checkout_trace ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_checkout_trace, 10, 3 );

		try {
			$response = rest_do_request( $request );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $discard_checkout_trace );
			WC()->payment_gateways()->payment_gateways = $gateways;
			$_SERVER                                   = $server;
			remove_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
			remove_filter( 'rest_request_before_callbacks', [ $this->card_gateway, 'remove_all_actions_on_preflight_check' ], 10 );
			remove_filter( 'woocommerce_coupon_hold_minutes', '__return_zero', PHP_INT_MAX );
			WC()->cart->empty_cart();
			// Store API keeps the draft order ID in the session, which outlives this test's order.
			WC()->session->set( 'store_api_draft_order', null );
		}

		$this->assertSame( 'woocommerce_rest_cart_coupon_errors', $response->get_data()['code'] ?? null );
		$this->assertSame( 1, ( new WC_Coupon( $coupon->get_id() ) )->get_usage_count() );
		$this->assertSame( [], wc_get_orders( [ 'status' => [ 'processing', 'completed' ] ] ) );
	}

	/**
	 * A request an earlier filter already rejected keeps that error, and is not treated as a preflight.
	 */
	public function test_preflight_check_returns_an_earlier_error_unchanged() {
		Jetpack_Options::update_option( 'blog_token', 'test.blog.token' );
		$_SERVER[ WooPay_Session::VOUCH_HEADER ] = $this->build_woopay_vouch_header();
		$error                                   = new WP_Error( 'earlier_error', 'An earlier filter rejected this request.' );

		try {
			$response = $this->card_gateway->remove_all_actions_on_preflight_check( $error, [], $this->create_woopay_preflight_request() );
		} finally {
			unset( $_SERVER[ WooPay_Session::VOUCH_HEADER ], $_SERVER['HTTP_CART_TOKEN'] );
		}

		$this->assertSame( $error, $response );
		$this->assertFalse( has_filter( 'woocommerce_coupon_hold_minutes', '__return_zero' ) );
	}

	/**
	 * Each REST request is checked for its own preflight flag.
	 */
	public function test_preflight_flag_is_read_from_each_rest_request() {
		$first = $this->card_gateway->remove_all_actions_on_preflight_check( null, [], $this->create_woopay_preflight_request() );
		$this->assertWPError( $first );
		$this->assertSame( 'wcpay_invalid_woopay_preflight', $first->get_error_code() );
		$this->assertSame( [ 'status' => 403 ], $first->get_error_data() );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$this->assertNull( $this->card_gateway->remove_all_actions_on_preflight_check( null, [], $request ) );
	}

	/**
	 * @return WP_REST_Request Store API request carrying the preflight marker.
	 */
	private function create_woopay_preflight_request(): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$request->set_body_params(
			[
				'payment_data' => [
					[
						'key'   => 'is-woopay-preflight-check',
						'value' => '1',
					],
				],
			]
		);
		return $request;
	}

	public function test_process_payment_keeps_subscription_status_when_card_change_is_rate_limited() {
		$order = WC_Helper_Order::create_order();
		$order->update_status( Order_Status::PROCESSING );

		$_GET['change_payment_method'] = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( true );

		wc_clear_notices();
		$failed_hook_count = did_action( 'woocommerce_payments_order_failed' );

		$result = $this->card_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'fail', $result['result'] );
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );

		// The rest of the catch still runs for the subscription.
		$this->assertSame( [ 'Your payment was not processed.' ], array_column( wc_get_notices( 'error' ), 'notice' ) );
		$this->assertSame( 1, did_action( 'woocommerce_payments_order_failed' ) - $failed_hook_count );
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$this->assertNotEmpty( preg_grep( '/too many failed transactions/', $notes ) );

		wc_clear_notices();
	}

	/**
	 * A subscription card change that pairs the card gateway with another gateway's saved token is refused,
	 * and the subscription keeps its status: WooCommerce would store a failed subscription as pending.
	 */
	public function test_process_payment_keeps_subscription_status_when_card_change_uses_a_token_of_another_gateway() {
		$user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $user_id );
		$other_gateway_id = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_sepa_debit';
		$token            = WC_Helper_Token::create_token( 'pm_sepa_mock', $user_id, $other_gateway_id );
		$order            = WC_Helper_Order::create_order( $user_id );
		$order->update_status( Order_Status::PROCESSING );

		$_GET['change_payment_method'] = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );
		$_POST['payment_method']                               = $other_gateway_id;
		$_POST[ 'wc-' . $other_gateway_id . '-payment-token' ] = (string) $token->get_id();

		// The other gateway's token is never charged or saved.
		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );
		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$error_codes = [];
		$on_failure  = function ( $failed_order, $e ) use ( &$error_codes ) {
			$error_codes[] = $e instanceof Process_Payment_Exception ? $e->get_error_code() : get_class( $e );
		};
		add_action( 'woocommerce_payments_order_failed', $on_failure, 10, 2 );

		$result = $this->card_gateway->process_payment( $order->get_id() );

		remove_action( 'woocommerce_payments_order_failed', $on_failure, 10 );
		wc_clear_notices();

		$this->assertSame( 'fail', $result['result'] );
		$this->assertSame( [ 'payment_token_gateway_mismatch' ], $error_codes );
		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
	}

	public function test_process_payment_returns_failure_when_rate_limited() {
		$order = WC_Helper_Order::create_order();

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->willReturn( true );
		$this->mock_rate_limiter
			->expects( $this->never() )
			->method( 'bump' );
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'release' );

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 0 );

		$result = $this->card_gateway->process_payment( $order->get_id() );

		$this->assertSame(
			[
				'result'   => 'fail',
				'redirect' => '',
			],
			$result
		);
		$this->assertSame( [ 'Your payment was not processed.' ], array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	public function test_process_payment_releases_the_reserved_attempt_when_the_payment_is_not_declined() {
		$order = WC_Helper_Order::create_order();

		$this->get_fraud_prevention_service_mock()
			->method( 'is_enabled' )
			->willReturn( false );

		$this->mock_rate_limiter
			->method( 'is_limited_or_reserve' )
			->willReturn( false );
		$this->mock_rate_limiter
			->expects( $this->never() )
			->method( 'bump' );
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'release' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->method( 'process_payment_for_order' )
			->willReturn(
				[
					'result'   => 'success',
					'redirect' => 'https://example.com/order-received',
				]
			);

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_process_payment_releases_the_reserved_attempt_when_the_payment_fails_without_a_decline() {
		$order = WC_Helper_Order::create_order();

		$this->get_fraud_prevention_service_mock()
			->method( 'is_enabled' )
			->willReturn( false );

		$this->mock_rate_limiter
			->method( 'is_limited_or_reserve' )
			->willReturn( false );
		$this->mock_rate_limiter
			->expects( $this->never() )
			->method( 'bump' );
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'release' );

		$mock_wcpay_gateway = $this->get_partial_mock_for_gateway( [ 'prepare_payment_information', 'process_payment_for_order' ] );
		$mock_wcpay_gateway
			->method( 'prepare_payment_information' )
			->willReturn( new Payment_Information( 'pm_mock' ) );
		$mock_wcpay_gateway
			->method( 'process_payment_for_order' )
			->willThrowException( new API_Exception( 'Error: something went wrong on our end.', 'processing_error', 500 ) );

		$result = $mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'fail', $result['result'] );
	}

	public function test_process_payment_returns_correct_redirect() {
		$order = new WC_Order();
		$order->set_customer_id( self::REDIRECT_ORDER_CUSTOMER_ID );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( self::REDIRECT_ORDER_TOTAL );
		$order->save();
		$_POST = [
			'wcpay-payment-method' => 'pm_mock',
			'payment_method'       => 'woocommerce_payments',
			'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-new-payment-method' => 'true',
		];

		$this->mock_wcpay_request( Create_And_Confirm_Intention::class, 1 )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::PROCESSING ] )
			);

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( new WC_Payment_Token_CC() );

		$result = $this->card_gateway->process_payment( $order->get_id() );

		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( $order->get_checkout_order_received_url(), $result['redirect'] );
	}

	public function test_is_proper_intent_used_with_order_returns_false_for_mismatched_intent() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', 'pi_attached' );
		$order->save();

		$this->assertFalse( $this->card_gateway->is_proper_intent_used_with_order( $order, 'pi_from_request' ) );
	}

	public function test_is_proper_intent_used_with_order_returns_true_for_matching_intent() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', 'pi_attached' );
		$order->save();

		$this->assertTrue( $this->card_gateway->is_proper_intent_used_with_order( $order, 'pi_attached' ) );
	}

	public function test_get_recommended_payment_method() {
		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_recommended_payment_methods' )
			->with( 'US' );
		$this->card_gateway->get_recommended_payment_methods( 'US' );
	}

	public function get_recommended_payment_method_no_country_code_provider() {
		return [
			'provider connected'     => [ true, 'test' ],
			'provider not connected' => [ false, 'US' ],
		];
	}

	/**
	 * @dataProvider get_recommended_payment_method_no_country_code_provider
	 */
	public function test_get_recommended_payment_method_no_country_code_provided( $is_provider_connected, $country_code ) {
		// Set base country fallback to US.
		$filter_callback = function () {
			return 'US';
		};
		add_filter( 'woocommerce_countries_base_country', $filter_callback );

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'is_provider_connected' )
			->willReturn( $is_provider_connected );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'is_stripe_connected' )
			->willReturn( true );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_account_country' )
			->willReturn( $country_code );

		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_recommended_payment_methods' )
			->with( $country_code );

		$this->assertSame( [], $this->card_gateway->get_recommended_payment_methods( '' ) );

		// Clean up.
		remove_filter( 'woocommerce_countries_base_country', $filter_callback );
	}

	/**
	 * @testWith [true]
	 *           [false]
	 */
	public function test_updating_subscription_with_a_new_card_requires_a_saved_token( bool $token_saved ) {
		$order                         = WC_Helper_Order::create_order( 1, 0 );
		$_GET['change_payment_method'] = $order->get_id();
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );

		$pi = new Payment_Information( 'pm_mock', $order, null, null, null, null, null, '', 'card' );
		$pi->must_save_payment_method_to_store();
		$pi->set_is_changing_payment_method_for_subscription( true );
		$save_token = $this->mock_token_service->method( 'add_payment_method_to_user' );
		if ( $token_saved ) {
			$save_token->willReturn( WC_Helper_Token::create_token( 'pm_mock' ) );
		} else {
			$save_token->willThrowException( new Exception( 'Token save failed.' ) );
		}
		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->method( 'format_response' )->willReturn( WC_Helper_Intention::create_setup_intention() );

		add_filter(
			'woocommerce_subscriptions_update_payment_via_pay_shortcode',
			[ $this->card_gateway, 'update_payment_method_for_subscriptions' ],
			10,
			3
		);

		$this->assertEquals(
			10,
			has_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [ $this->card_gateway, 'update_payment_method_for_subscriptions' ] ),
			'Hook should be registered before payment processing'
		);

		$changes = did_action( 'woocommerce_payments_changed_subscription_payment_method' );
		try {
			$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
		} catch ( Exception $e ) {
			$this->assertSame( 'Unable to save payment method for subscription. Please try again or use a different payment method.', $e->getMessage() );
		}

		$this->assertSame( $token_saved ? 1 : 0, did_action( 'woocommerce_payments_changed_subscription_payment_method' ) - $changes );
		if ( ! $token_saved ) {
			return;
		}
		$this->assertFalse(
			has_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [ $this->card_gateway, 'update_payment_method_for_subscriptions' ] ),
			'Hook should be removed after processing payment for subscription with non-3DS card'
		);
	}

	public function test_updating_subscription_for_3ds_cards_sets_delayed_update_payment_method_all() {
		$_GET['change_payment_method'] = 10;
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);

		$order = WC_Helper_Order::create_order();

		// Set up POST data including update_all_subscriptions_payment_method.
		$_POST = [
			'payment_method'                          => 'woocommerce_payments',
			'update_all_subscriptions_payment_method' => '1',
		];

		$pi = new Payment_Information( 'pm_test', $order, null, new WC_Payment_Token_CC(), null, null, null, '', 'card' );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'set_payment_methods' )
			->with( [ 'card' ] );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'status'      => 'requires_action',
						'next_action' => [
							'type' => 'use_stripe_sdk',
						],
					]
				)
			);

		try {
			// The test exits early so we need to handle the exception.
			$this->card_gateway->process_payment_for_order( WC()->cart, $pi );
		} catch ( Exception $e ) {
			$this->assertEquals(
				'woocommerce_payments',
				$order->get_meta( '_delayed_update_payment_method_all' ),
				'Order metadata for delayed payment method update was not set correctly'
			);
		}
	}

	/**
	 * Mocks Fraud_Prevention_Service.
	 *
	 * @return MockObject|Fraud_Prevention_Service
	 */
	private function get_fraud_prevention_service_mock() {
		$fraud_prevention_service_mock = $this->getMockBuilder( Fraud_Prevention_Service::class )
			->disableOriginalConstructor()
			->getMock();

		Fraud_Prevention_Service::set_instance( $fraud_prevention_service_mock );

		return $fraud_prevention_service_mock;
	}

	/**
	 * Calls `create_setup_intent_ajax()` with no session loaded.
	 *
	 * @return array The decoded JSON response, and whether the handler loaded a session.
	 */
	private function call_create_setup_intent_ajax_without_session(): array {
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wcpay_create_setup_intent_nonce' );

		$session      = WC()->session;
		WC()->session = null;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->create_setup_intent_ajax();
			$response           = json_decode( ob_get_clean(), true );
			$session_was_loaded = null !== WC()->session;
		} finally {
			WC()->session = $session;
			unset( $_REQUEST['_ajax_nonce'] );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		return [ $response, $session_was_loaded ];
	}

	private function prepare_gateway_for_availability_testing( $gateway ) {
		WC_Payments::mode()->test();
		$current_currency = strtolower( get_woocommerce_currency() );
		$this->mock_wcpay_account->expects( $this->any() )->method( 'get_account_customer_supported_currencies' )->will(
			$this->returnValue(
				[
					$current_currency,
				]
			)
		);

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities'            => [
						'afterpay_clearpay_payments' => 'active',
						'affirm_payments'            => 'active',
						'card_payments'              => 'active',
					],
					'capability_requirements' => [
						'afterpay_clearpay_payments' => [],
						'affirm_payments'            => [],
						'card_payments'              => [],
					],
				]
			);

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'is_stripe_connected' )
			->willReturn( true );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'paymentsEnabled' => true,
				]
			);

		$gateway->update_option( WC_Payment_Gateway_WCPay::METHOD_ENABLED_KEY, 'yes' );
		$gateway->init_settings();
	}

	private function init_payment_methods() {
		$payment_methods = [];

		$payment_method_definitions = [
			\WCPay\PaymentMethods\Configs\Definitions\CardDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\AffirmDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\AfterpayDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\BancontactDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\BecsDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\EpsDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\GrabPayDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\IdealDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\LinkDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\MultibancoDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\KlarnaDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\P24Definition::class,
			\WCPay\PaymentMethods\Configs\Definitions\SepaDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition::class,
			\WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::class,
		];

		$registry = PaymentMethodDefinitionRegistry::instance();
		foreach ( $payment_method_definitions as $definition_class ) {
			$registry->register_payment_method( $definition_class );
			$payment_method                               = new UPE_Payment_Method( $this->mock_token_service, $definition_class );
			$payment_methods[ $payment_method->get_id() ] = $payment_method;
		}

		$this->payment_methods = $payment_methods;

		// Also update WC_Payments::$payment_method_map so get_selected_payment_method works.
		$current_map = $this->get_payment_method_map();
		$this->set_payment_method_map( array_merge( $current_map, $payment_methods ) );
	}

	private function get_gateways( array $excluded_payment_method_ids = [] ): array {
		$payment_method_ids = array_diff( array_keys( $this->payment_methods ), $excluded_payment_method_ids );

		return array_map( [ $this, 'get_gateway' ], $payment_method_ids );
	}

	/**
	 * Routes WooPayments logs to a list and returns the messages logged at warning level.
	 * The container replacement and the mode are restored after each test.
	 *
	 * @return ArrayObject Warning messages, filled as they are logged.
	 */
	private function capture_warnings(): ArrayObject {
		$warnings    = new ArrayObject();
		$mock_logger = $this->getMockBuilder( 'WC_Logger' )
			->setMethods( [ 'log' ] )
			->getMock();
		$mock_logger
			->method( 'log' )
			->willReturnCallback(
				function ( $level, $message ) use ( $warnings ) {
					if ( 'warning' === $level ) {
						$warnings[] = $message;
					}
				}
			);

		wcpay_get_test_container()->replace( InternalLogger::class, new InternalLogger( $mock_logger, WC_Payments::mode() ) );
		// The logger only writes in dev mode or with logging enabled.
		WC_Payments::mode()->dev();

		return $warnings;
	}

	/**
	 * Returns the captured warnings that name a posted value, as the mismatch log JSON-encodes it.
	 *
	 * @param ArrayObject $warnings Captured warning messages.
	 * @param string      $posted   The posted value.
	 * @return array
	 */
	private function filter_warnings_naming( ArrayObject $warnings, string $posted ): array {
		return array_values(
			array_filter(
				$warnings->getArrayCopy(),
				function ( string $message ) use ( $posted ) {
					return false !== strpos( $message, wp_json_encode( $posted ) );
				}
			)
		);
	}

	private function get_gateway( string $payment_method_id ): WC_Payment_Gateway_WCPay {
		if ( ! isset( $this->gateways[ $payment_method_id ] ) ) {
			$this->gateways[ $payment_method_id ] = new WC_Payment_Gateway_WCPay(
				$this->mock_api_client,
				$this->mock_wcpay_account,
				$this->mock_customer_service,
				$this->mock_token_service,
				$this->mock_action_scheduler_service,
				$this->payment_methods[ $payment_method_id ],
				$this->payment_methods,
				$this->order_service,
				$this->mock_dpps,
				$this->mock_localization_service,
				$this->mock_fraud_service,
				$this->mock_duplicates_detection_service,
				$this->mock_rate_limiter
			);
		}

		return $this->gateways[ $payment_method_id ];
	}

	public function test_is_payment_request_enabled_returns_true_when_google_pay_enabled() {
		// Mock Google Pay gateway as enabled.
		$google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$google_pay_gateway->method( 'is_enabled' )
			->willReturn( true );

		// Mock WC_Payments::get_payment_gateway_by_id.
		$this->set_payment_gateway_map(
			[
				'google_pay' => $google_pay_gateway,
			]
		);

		$this->assertTrue( $this->card_gateway->is_payment_request_enabled() );
	}

	public function test_is_payment_request_enabled_returns_true_when_apple_pay_enabled() {
		// Mock Google Pay gateway as unavailable.
		// Mock Apple Pay gateway as enabled.
		$apple_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$apple_pay_gateway->method( 'is_enabled' )
			->willReturn( true );

		// Mock WC_Payments::get_payment_gateway_by_id.
		$this->set_payment_gateway_map(
			[
				'apple_pay' => $apple_pay_gateway,
			]
		);

		$this->assertTrue( $this->card_gateway->is_payment_request_enabled() );
	}

	public function test_is_payment_request_enabled_returns_false_when_both_disabled() {
		// Mock both gateways as disabled.
		$google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$google_pay_gateway->method( 'is_enabled' )
			->willReturn( false );

		$apple_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$apple_pay_gateway->method( 'is_enabled' )
			->willReturn( false );

		// Mock WC_Payments::get_payment_gateway_by_id.
		$this->set_payment_gateway_map(
			[
				'google_pay' => $google_pay_gateway,
				'apple_pay'  => $apple_pay_gateway,
			]
		);

		$this->assertFalse( $this->card_gateway->is_payment_request_enabled() );
	}

	public function test_is_payment_request_enabled_returns_false_when_both_unavailable() {
		// Mock both gateways as unavailable by setting empty map.
		$this->set_payment_gateway_map( [] );

		$this->assertFalse( $this->card_gateway->is_payment_request_enabled() );
	}

	public function test_is_payment_request_enabled_prioritizes_google_pay() {
		// Mock both gateways as enabled.
		$google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$google_pay_gateway->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$apple_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		// Apple Pay should not be checked since Google Pay returns true.
		$apple_pay_gateway->expects( $this->never() )
			->method( 'is_enabled' );

		// Mock WC_Payments::get_payment_gateway_by_id.
		$this->set_payment_gateway_map(
			[
				'google_pay' => $google_pay_gateway,
				'apple_pay'  => $apple_pay_gateway,
			]
		);

		$this->assertTrue( $this->card_gateway->is_payment_request_enabled() );
	}

	public function test_has_custom_place_order_button_set_for_express_checkout_when_feature_enabled() {
		// The feature requires WooCommerce 10.6.0+.
		if ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, '10.6.0', '<' ) ) {
			$this->markTestSkipped( 'Test requires WooCommerce 10.6.0+' );
		}

		update_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );
		$this->card_gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		$amazon_pay_payment_method = new UPE_Payment_Method(
			$this->mock_token_service,
			\WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition::class
		);

		$gateway = new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$amazon_pay_payment_method,
			$this->payment_methods,
			$this->order_service,
			$this->mock_dpps,
			$this->mock_localization_service,
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$this->mock_rate_limiter
		);

		$this->assertTrue( $gateway->has_custom_place_order_button );

		delete_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME );
	}

	public function test_has_custom_place_order_button_not_set_for_express_checkout_when_feature_disabled() {
		delete_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME );

		$amazon_pay_payment_method = new UPE_Payment_Method(
			$this->mock_token_service,
			\WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition::class
		);

		$gateway = new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$amazon_pay_payment_method,
			$this->payment_methods,
			$this->order_service,
			$this->mock_dpps,
			$this->mock_localization_service,
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$this->mock_rate_limiter
		);

		$this->assertFalse( isset( $gateway->has_custom_place_order_button ) && $gateway->has_custom_place_order_button );
	}

	public function test_has_custom_place_order_button_not_set_for_non_express_checkout() {
		update_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );

		$card_payment_method = new UPE_Payment_Method( $this->mock_token_service, CardDefinition::class );

		$gateway = new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$card_payment_method,
			$this->payment_methods,
			$this->order_service,
			$this->mock_dpps,
			$this->mock_localization_service,
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$this->mock_rate_limiter
		);

		$this->assertFalse( isset( $gateway->has_custom_place_order_button ) && $gateway->has_custom_place_order_button );

		delete_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME );
	}

	public function test_get_payment_method_types_validates_express_types_strips_unavailable() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$this->reset_registry_with_definitions(
			[
				\WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::class,
				\WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition::class,
			]
		);

		$mock_google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_google_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_google_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( true );

		$mock_amazon_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_amazon_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_amazon_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( false );

		$this->set_payment_gateway_map(
			[
				'google_pay' => $mock_google_pay_gateway,
				'amazon_pay' => $mock_amazon_pay_gateway,
			]
		);

		$_POST['payment_method']                     = 'woocommerce_payments';
		$_POST['wcpay-express-payment-method-types'] = wp_json_encode( [ 'card', 'amazon_pay' ] );

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		$this->assertSame( [ 'card' ], $payment_methods );

		unset( $_POST['payment_method'], $_POST['wcpay-express-payment-method-types'] );
	}

	public function test_get_payment_method_types_falls_through_when_all_express_types_invalid() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$this->reset_registry_with_definitions( [] );
		$this->set_payment_gateway_map( [] );

		$_POST['payment_method']                     = 'woocommerce_payments';
		$_POST['wcpay-express-payment-method-types'] = wp_json_encode( [ 'affirm', 'klarna' ] );

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );

		unset( $_POST['payment_method'], $_POST['wcpay-express-payment-method-types'] );
	}

	public function test_get_payment_method_types_passes_all_valid_express_types() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$this->reset_registry_with_definitions(
			[
				\WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::class,
				\WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition::class,
			]
		);

		$mock_google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_google_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_google_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( true );

		$mock_amazon_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_amazon_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_amazon_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( true );

		$this->set_payment_gateway_map(
			[
				'google_pay' => $mock_google_pay_gateway,
				'amazon_pay' => $mock_amazon_pay_gateway,
			]
		);

		$_POST['payment_method']                     = 'woocommerce_payments';
		$_POST['wcpay-express-payment-method-types'] = wp_json_encode( [ 'card', 'amazon_pay' ] );

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		$this->assertSame( [ 'card', 'amazon_pay' ], $payment_methods );

		unset( $_POST['payment_method'], $_POST['wcpay-express-payment-method-types'] );
	}

	public function test_get_payment_method_types_strips_injected_non_express_type() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$this->reset_registry_with_definitions(
			[
				\WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::class,
				\WCPay\PaymentMethods\Configs\Definitions\AffirmDefinition::class,
			]
		);

		$mock_google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_google_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_google_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( true );

		$this->set_payment_gateway_map(
			[
				'google_pay' => $mock_google_pay_gateway,
			]
		);

		$_POST['payment_method']                     = 'woocommerce_payments';
		$_POST['wcpay-express-payment-method-types'] = wp_json_encode( [ 'card', 'affirm' ] );

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		$this->assertSame( [ 'card' ], $payment_methods );

		unset( $_POST['payment_method'], $_POST['wcpay-express-payment-method-types'] );
	}

	public function test_get_payment_method_types_falls_through_when_express_types_sent_as_array() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$this->reset_registry_with_definitions( [] );
		$this->set_payment_gateway_map( [] );

		// Simulate wcpay-express-payment-method-types[]=card (PHP array in $_POST).
		$_POST['payment_method']                     = 'woocommerce_payments';
		$_POST['wcpay-express-payment-method-types'] = [ 'card' ];

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		// Non-string field treated as empty; falls through to standard resolution.
		$this->assertSame( [ Payment_Method::CARD ], $payment_methods );

		unset( $_POST['payment_method'], $_POST['wcpay-express-payment-method-types'] );
	}

	public function test_get_payment_method_types_ignores_nested_arrays_in_express_types_json() {
		$order               = WC_Helper_Order::create_order();
		$payment_information = new Payment_Information( 'pm_mock', $order );

		$this->reset_registry_with_definitions(
			[ \WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::class ]
		);

		$mock_google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_google_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$mock_google_pay_gateway->method( 'is_available_for_express_checkout' )->willReturn( true );

		$this->set_payment_gateway_map( [ 'google_pay' => $mock_google_pay_gateway ] );

		// JSON payload with a mix of a valid string type and nested array/object entries.
		$_POST['payment_method']                     = 'woocommerce_payments';
		$_POST['wcpay-express-payment-method-types'] = wp_json_encode( [ 'card', [ 'nested' => 'array' ], 42, null ] );

		$payment_methods = $this->card_gateway->get_payment_method_types( $payment_information );

		// Only the valid string 'card' passes through; non-strings are stripped.
		$this->assertSame( [ 'card' ], $payment_methods );

		unset( $_POST['payment_method'], $_POST['wcpay-express-payment-method-types'] );
	}

	public function test_ensure_payment_method_token_for_order_reuses_existing_amazon_pay_token() {
		$user_id = self::factory()->user->create();
		$user    = new WP_User( $user_id );
		$order   = WC_Helper_Order::create_order( $user_id );
		$order->set_payment_method( 'woocommerce_payments_amazon_pay' );
		$order->save();
		$token = WC_Helper_Token::create_amazon_pay_token( 'pm_amazon_mock', $user_id );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result = $this->card_gateway->ensure_payment_method_token_for_order( $order, 'pm_amazon_mock', $user );

		$this->assertSame( $token->get_id(), $result->get_id() );
		$this->assertSame( [ $token->get_id() ], wc_get_order( $order->get_id() )->get_payment_tokens() );
	}

	/**
	 * Reset the PaymentMethodDefinitionRegistry singleton and register specific definitions.
	 *
	 * @param array $definition_classes Array of definition class names to register.
	 */
	private function reset_registry_with_definitions( array $definition_classes ) {
		$reflection = new \ReflectionClass( PaymentMethodDefinitionRegistry::class );

		$instance_property = $reflection->getProperty( 'instance' );
		$instance_property->setAccessible( true );
		$instance_property->setValue( null, null );
		$instance_property->setAccessible( false );

		$registry = PaymentMethodDefinitionRegistry::instance();

		$available_definitions = $reflection->getProperty( 'available_definitions' );
		$available_definitions->setAccessible( true );
		$available_definitions->setValue( $registry, [] );
		$available_definitions->setAccessible( false );

		$payment_methods = $reflection->getProperty( 'payment_methods' );
		$payment_methods->setAccessible( true );
		$payment_methods->setValue( $registry, [] );
		$payment_methods->setAccessible( false );

		foreach ( $definition_classes as $definition_class ) {
			$registry->register_payment_method( $definition_class );
		}
	}

	/**
	 * @testWith [false, false]
	 *           [true, false]
	 *           [false, true]
	 */
	public function test_update_order_status_does_not_complete_payment_when_changing_subscription_payment_method( bool $invoice_declined, bool $repeated_callback ) {
		// A 3DS card change finishes here; marking the subscription paid would pay its last unpaid renewal.
		$product = $this->create_stock_managed_product( 10 );
		$order   = WC_Helper_Order::create_order( 1, 50, $product );

		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );
		$order->add_payment_token( WC_Helper_Token::create_token( 'pm_old' ) );
		$token = WC_Helper_Token::create_token( 'pm_mock', $order->get_customer_id() );
		if ( $repeated_callback ) {
			// The first callback already saved the card and retried the renewal.
			$order->add_payment_token( $token );
		}
		$order->save();

		$intent_id = 'seti_mock_pm_change';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );
		$this->order_service->set_intention_status_for_order( $order, $repeated_callback ? Intent_Status::SUCCEEDED : Intent_Status::REQUIRES_ACTION );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'              => 'update_order_status',
			'order_id'            => $order->get_id(),
			'intent_id'           => $intent_id,
			'is_changing_payment' => 'true',
			'_wpnonce'            => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'             => $intent_id,
						'metadata'       => [ 'order_id' => $order->get_id() ],
						'status'         => Intent_Status::SUCCEEDED,
						'payment_method' => 'pm_mock',
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		$changes = [];
		add_action(
			'woocommerce_payments_changed_subscription_payment_method',
			static function ( $subscription, $new_token ) use ( &$changes, $invoice_declined ) {
				$changes[] = [ $subscription->get_id(), $new_token->get_token() ];
				if ( $invoice_declined ) {
					throw new Exception( 'Invoice payment declined.' );
				}
			},
			10,
			2
		);
		try {
			ob_start();
			$this->card_gateway->update_order_status();
			$response = json_decode( ob_get_clean(), true );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$result_order = wc_get_order( $order->get_id() );
		$this->assertSame( $repeated_callback ? [] : [ [ $order->get_id(), 'pm_mock' ] ], $changes );
		if ( $invoice_declined ) {
			$this->assertSame( 'Invoice payment declined.', $response['error']['message'] ?? null );
			$this->assertSame( 'requires_action', $this->order_service->get_intention_status_for_order( $result_order ) );
			return;
		}

		$this->assertArrayHasKey( 'return_url', $response );
		$this->assertArrayNotHasKey( 'error', $response );
		$this->assertContains( $token->get_id(), $result_order->get_payment_tokens() );
		$this->assertSame( 'pending', $result_order->get_status() );
		$this->assertSame( '', $result_order->get_transaction_id() );
		$this->assertSame( 'succeeded', $this->order_service->get_intention_status_for_order( $result_order ) );
		foreach ( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			$this->assertStringNotContainsString( 'seti_mock_pm_change', $note->content );
		}
		$this->assertEquals( 10, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertEmpty( $result_order->get_meta( '_order_stock_reduced', true ) );
	}

	public function test_update_order_status_completes_recurring_order_before_returning_token_save_error() {
		$order = WC_Helper_Order::create_order();

		WC()->cart = new WC_Cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );
		$this->assertFalse( WC()->cart->is_empty() );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willThrowException( new Exception( 'Token could not be saved.' ) );

		$gateway = $this->get_partial_mock_for_gateway( [ 'is_payment_recurring' ] );
		$gateway
			->expects( $this->once() )
			->method( 'is_payment_recurring' )
			->with( $order->get_id() )
			->willReturn( true );

		$intent_id = 'pi_mock_recurring_token_failure';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce' );
		$_POST                = [
			'action'    => 'update_order_status',
			'order_id'  => $order->get_id(),
			'intent_id' => $intent_id,
			'_wpnonce'  => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'                => $intent_id,
						'status'            => Intent_Status::SUCCEEDED,
						'payment_method_id' => 'pm_mock',
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$gateway->update_order_status();
			$response = json_decode( ob_get_clean(), true );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$this->assertSame( Order_Status::PROCESSING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertTrue( WC()->cart->is_empty() );
		$this->assertSame(
			'Unable to save payment method for subscription. Please try again or use a different payment method.',
			$response['error']['message']
		);
	}

	public function test_update_order_status_sets_branded_payment_method_title_from_charge_details() {
		// A payment confirmed asynchronously (e.g. 3DS/SCA) that saves the payment method lands here.
		// The order's payment method title must reflect the actual card from the charge, not a generic
		// "Card" label. This also propagates to the subscription. Regression guard for WOOPMNT-2882.
		// Scope: this and the two 3DS tests below cover only the save (token-present) sub-path; the no-save
		// path is covered by test_update_order_status_brands_title_and_card_meta_when_not_saving_payment_method.
		$order = WC_Helper_Order::create_order();

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( $token );

		$intent_id = 'pi_mock_3ds_renewal';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'true',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'                     => $intent_id,
						'metadata'               => [ 'order_id' => $order->get_id() ],
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [] ],
						// Declare the charge explicitly so the asserted title is traceable to its inputs
						// (network + funding) rather than relying on WC_Helper_Intention::create_charge() defaults.
						'charge'                 => [
							'payment_method_details' => [
								'type' => 'card',
								'card' => [
									'network' => 'visa',
									'funding' => 'credit',
								],
							],
						],
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$this->assertSame( 'Visa credit card', wc_get_order( $order->get_id() )->get_payment_method_title() );
	}

	public function test_update_order_status_stores_card_last4_and_brand_meta_from_charge_details() {
		// The asynchronous (3DS/SCA) confirmation path must record the same last4/brand order meta as the
		// synchronous path, so order/email displays and reporting reflect the actual card. WOOPMNT-2882.
		$order = WC_Helper_Order::create_order();

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( $token );

		$intent_id = 'pi_mock_3ds_renewal_meta';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'true',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'                     => $intent_id,
						'metadata'               => [ 'order_id' => $order->get_id() ],
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [] ],
						'charge'                 => [
							'payment_method_details' => [
								'type' => 'card',
								'card' => [
									'network' => 'visa',
									'brand'   => 'visa',
									'last4'   => '4242',
									'funding' => 'credit',
								],
							],
						],
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$saved = wc_get_order( $order->get_id() );
		$this->assertSame( '4242', $saved->get_meta( 'last4' ) );
		$this->assertSame( 'visa', $saved->get_meta( '_card_brand' ) );
	}

	public function test_update_order_status_sets_branded_title_before_status_transition() {
		// The branded title must be on the order BEFORE the status transition, because that transition
		// (payment_complete) synchronously fires the customer/renewal email, which renders the title.
		// If the title is set afterwards, the email falls back to a generic "Card". WOOPMNT-2882.
		$order = WC_Helper_Order::create_order();

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( $token );

		$intent_id = 'pi_mock_3ds_renewal_email';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'true',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'                     => $intent_id,
						'metadata'               => [ 'order_id' => $order->get_id() ],
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [] ],
						'charge'                 => [
							'payment_method_details' => [
								'type' => 'card',
								'card' => [
									'network' => 'visa',
									'funding' => 'credit',
								],
							],
						],
					]
				)
			);

		// Capture the title at the order-status transition (the same moment WC fires the email).
		$title_at_transition = 'NOT_CAPTURED';
		$capture             = function ( $order_id ) use ( &$title_at_transition ) {
			$title_at_transition = wc_get_order( $order_id )->get_payment_method_title();
		};
		add_action( 'woocommerce_order_status_changed', $capture, 1, 1 );

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
			remove_action( 'woocommerce_order_status_changed', $capture, 1 );
		}

		// This guards the ordering invariant, not the exact wording: the title must be present and
		// branded (carry the card network) at the moment the email fires. The verbatim "Visa credit card"
		// string is pinned once, by test_update_order_status_sets_branded_payment_method_title_from_charge_details,
		// so a future wording change touches one test instead of weakening this ordering guard.
		$this->assertNotSame( 'NOT_CAPTURED', $title_at_transition, 'The status transition that fires the email must have run.' );
		$this->assertStringContainsString( 'Visa', $title_at_transition, 'Title must be branded at the status transition that fires the email.' );
	}

	public function test_update_order_status_brands_title_and_card_meta_when_not_saving_payment_method() {
		// A one-off payment confirmed in the browser (e.g. 3DS) saves no token, so the charge is the only
		// source for the title. process_payment() ran before confirmation and could only set a generic title.
		$order = WC_Helper_Order::create_order();

		// No token is created on this path; assert it is never requested rather than relying on a stub.
		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$intent_id = 'pi_mock_3ds_no_save';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'false',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'                     => $intent_id,
						'metadata'               => [ 'order_id' => $order->get_id() ],
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [] ],
						'charge'                 => [
							'payment_method_details' => [
								'type' => 'card',
								'card' => [
									'network' => 'visa',
									'brand'   => 'visa',
									'last4'   => '4242',
									'funding' => 'credit',
								],
							],
						],
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$saved = wc_get_order( $order->get_id() );
		$this->assertSame( 'Visa credit card', $saved->get_payment_method_title() );
		$this->assertSame( '4242', $saved->get_meta( 'last4' ) );
		$this->assertSame( 'visa', $saved->get_meta( '_card_brand' ) );
	}

	public function test_update_order_status_does_not_brand_title_or_card_meta_when_charge_is_declined() {
		// After 3DS passes, the issuer can still decline: the intent goes back to requires_payment_method
		// but keeps the failed charge, and the browser still calls update_order_status.
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method_title( 'Card' );
		$order->save();

		$intent_id = 'pi_mock_3ds_declined';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'false',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'       => $intent_id,
						'metadata' => [ 'order_id' => $order->get_id() ],
						'status'   => Intent_Status::REQUIRES_PAYMENT_METHOD,
						'charge'   => [
							'status'                 => 'failed',
							'payment_method_details' => [
								'type' => 'card',
								'card' => [
									'network' => 'visa',
									'brand'   => 'visa',
									'last4'   => '0002',
									'funding' => 'credit',
								],
							],
						],
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$saved = wc_get_order( $order->get_id() );
		$this->assertSame( 'Card', $saved->get_payment_method_title() );
		$this->assertEmpty( $saved->get_meta( 'last4' ) );
		$this->assertEmpty( $saved->get_meta( '_card_brand' ) );
	}

	/**
	 * @dataProvider provider_link_charge_payment_method_details
	 */
	public function test_update_order_status_sets_link_title_when_not_saving_payment_method( $payment_method_details, $expected_title ) {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method_title( 'Card' );
		$order->save();

		$intent_id = 'pi_mock_link_no_save';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'false',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'       => $intent_id,
						'metadata' => [ 'order_id' => $order->get_id() ],
						'status'   => Intent_Status::SUCCEEDED,
						'charge'   => [ 'payment_method_details' => $payment_method_details ],
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$saved = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_title, $saved->get_payment_method_title() );
		$this->assertSame( 'woocommerce_payments', $saved->get_payment_method() );
		$this->assertEmpty( $saved->get_meta( 'last4' ) );
	}

	public function provider_link_charge_payment_method_details() {
		return [
			'link type'        => [
				[
					'type' => 'link',
					'link' => [ 'country' => '' ],
				],
				'Link',
			],
			'card with wallet' => [
				[
					'type' => 'card',
					'card' => [
						'brand'  => 'visa',
						'last4'  => '4242',
						'wallet' => [ 'type' => 'link' ],
					],
				],
				'Link',
			],
		];
	}

	public function test_update_order_status_keeps_branded_title_on_zero_amount_setup_intent_when_saving() {
		// A $0 free-trial signup whose SetupIntent required frontend authentication lands in
		// update_order_status()'s $0 (SetupIntent) branch. That branch has no charge, so it sources the card
		// from the confirmed payment method and brands the title BEFORE the email fires. Because the order
		// saves the payment method (recurring), the later `! empty( $token )` block re-applies the title from
		// the method-scoped $payment_method_details. Regression guard: those details must carry the real card,
		// or that re-apply overwrites the saved order / synced subscription title back to a generic "Card"
		// after the email. WOOPMNT-2882.
		$order = WC_Helper_Order::create_order();
		$order->set_total( 0 ); // $0 free trial routes to the SetupIntent branch.
		$order->save();

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( $token );

		// The $0 SetupIntent carries no charge; the card is sourced from the confirmed payment method.
		$this->mock_api_client
			->method( 'get_payment_method' )
			->with( 'pm_mock' )
			->willReturn(
				[
					'type' => 'card',
					'card' => [
						'network' => 'visa',
						'brand'   => 'visa',
						'last4'   => '4242',
						'funding' => 'credit',
					],
				]
			);

		$intent_id = 'seti_mock_free_trial';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'true',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'                => $intent_id,
						'metadata'          => [ 'order_id' => $order->get_id() ],
						'status'            => Intent_Status::SUCCEEDED,
						'payment_method_id' => 'pm_mock',
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$saved = wc_get_order( $order->get_id() );
		$this->assertSame( 'Visa credit card', $saved->get_payment_method_title(), 'The saved title must stay branded after the token-save block re-applies it.' );
		$this->assertSame( '4242', $saved->get_meta( 'last4' ) );
		$this->assertSame( 'visa', $saved->get_meta( '_card_brand' ) );
	}

	public function test_update_order_status_does_not_store_card_meta_for_link_on_zero_amount_setup_intent() {
		// Stripe reports Link as type='card' with card.wallet.type='link'. On the $0 SetupIntent path the
		// payment method type stays 'card' (it is not normalized to Link before storing meta), so without a
		// guard the underlying card's brand/last4 would be persisted as the order's card meta. Regression
		// guard: a $0 free trial paid with Link must not store last4/_card_brand. WOOPMNT-2882.
		$order = WC_Helper_Order::create_order();
		$order->set_total( 0 ); // $0 free trial routes to the SetupIntent branch.
		$order->save();

		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( $token );

		// Link-as-card shape: a card wrapped by Link. The card sub-details carry brand/last4, but the wallet
		// type marks it as Link, so the card meta must not be persisted.
		$this->mock_api_client
			->method( 'get_payment_method' )
			->with( 'pm_mock' )
			->willReturn(
				[
					'type' => 'card',
					'card' => [
						'network' => 'visa',
						'brand'   => 'visa',
						'last4'   => '4242',
						'funding' => 'credit',
						'wallet'  => [ 'type' => 'link' ],
					],
				]
			);

		$intent_id = 'seti_mock_link_free_trial';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'                     => 'update_order_status',
			'order_id'                   => $order->get_id(),
			'intent_id'                  => $intent_id,
			'should_save_payment_method' => 'true',
			'_wpnonce'                   => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		$request = $this->mock_wcpay_request( Get_Setup_Intention::class, 1, $intent_id );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'                => $intent_id,
						'metadata'          => [ 'order_id' => $order->get_id() ],
						'status'            => Intent_Status::SUCCEEDED,
						'payment_method_id' => 'pm_mock',
					]
				)
			);

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_end_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$saved = wc_get_order( $order->get_id() );
		$this->assertEmpty( $saved->get_meta( 'last4' ), 'Link must not persist the underlying card last4.' );
		$this->assertEmpty( $saved->get_meta( '_card_brand' ), 'Link must not persist the underlying card brand.' );
		$this->assertNotSame( 'Visa credit card', $saved->get_payment_method_title(), 'A Link payment must not be titled as a branded card.' );
	}

	/**
	 * @dataProvider provider_unauthorized_update_order_status_nonces
	 *
	 * @param string $nonce_action The nonce action an unauthorized caller might present.
	 */
	public function test_update_order_status_rejects_a_nonce_not_bound_to_the_target_order( string $nonce_action ) {
		// Regression guard for WOOPMNT-6380: the update_order_status nonce is bound to
		// the order id. A caller must not be able to write an attacker-controlled note
		// into an order it does not own via the empty_intent_id / intent_id_mismatch
		// branch. This covers both the documented exploit (the general, pre-fix nonce
		// every guest received) and a nonce a shopper obtained for a different order.
		$victim_order = WC_Helper_Order::create_order();

		if ( '__foreign_order__' === $nonce_action ) {
			$nonce_action = 'wcpay_update_order_status_nonce_' . ( $victim_order->get_id() + 1 );
		}

		$nonce                = wp_create_nonce( $nonce_action );
		$_POST                = [
			'action'    => 'update_order_status',
			'order_id'  => $victim_order->get_id(),
			'intent_id' => 'attacker-supplied-value',
			'_wpnonce'  => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			$output = ob_get_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$this->assertStringContainsString(
			'Please refresh the page and try again',
			$output,
			'A nonce not bound to the target order must be rejected as an invalid referrer.'
		);

		$notes = wc_get_order_notes( [ 'order_id' => $victim_order->get_id() ] );
		foreach ( $notes as $note ) {
			$this->assertStringNotContainsString(
				'attacker-supplied-value',
				$note->content,
				'No attacker-controlled note may be written to an order the caller does not own.'
			);
		}
	}

	public function provider_unauthorized_update_order_status_nonces(): array {
		return [
			'general pre-fix nonce'        => [ 'wcpay_update_order_status_nonce' ],
			'nonce bound to another order' => [ '__foreign_order__' ],
		];
	}

	public function test_update_order_status_accepts_a_nonce_bound_to_the_same_order() {
		// A correctly scoped request (nonce bound to the same order) must still write the
		// legitimate intent-mismatch diagnostic note. Behaviour preserved from before
		// WOOPMNT-6380.
		$order = WC_Helper_Order::create_order();
		$this->order_service->set_intent_id_for_order( $order, 'pi_stored_on_order' );

		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = [
			'action'    => 'update_order_status',
			'order_id'  => $order->get_id(),
			'intent_id' => 'pi_does_not_match',
			'_wpnonce'  => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		try {
			ob_start();
			$this->card_gateway->update_order_status();
			ob_get_clean();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = wp_list_pluck( $notes, 'content' );
		$found    = false;
		foreach ( $contents as $content ) {
			if ( false !== strpos( $content, 'pi_does_not_match' ) ) {
				$found = true;
				break;
			}
		}
		$this->assertTrue(
			$found,
			'A nonce bound to the same order must still allow the intent-mismatch diagnostic note.'
		);
	}

	/**
	 * Completing a WooPayments attempt on an order another gateway took over leaves the order alone. The
	 * cleanup removed the attempt's intent, so the callback has no intent to fetch and writes nothing; the
	 * existing note names the intent the browser sent.
	 */
	public function test_update_order_status_ignores_an_earlier_attempt_on_an_order_paid_another_way() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'cod' );
		$order->set_status( Order_Status::PROCESSING );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY, self::PAYMENT_DETAILS_REMOVED_AT );
		$order->save();
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$response = $this->call_update_order_status( $order, self::EARLIER_ATTEMPT_INTENT_ID );

		$this->assertArrayHasKey( 'error', $response );
		$this->assertArrayNotHasKey( 'return_url', $response );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '1700000000', (string) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY ) );
		$this->assertMatchesRegularExpression( '/pi_earlier_attempt.*does not match any payments for this order/', $this->get_order_notes_text( $order->get_id() ) );
	}

	/**
	 * A new payment for the order stops the order naming an attempt left waiting, then cancels it. A result
	 * reported for that attempt can read the order just before and fetch the intent just after. It must not
	 * write what it fetched: a cancelled intent would cancel the order the new payment is about to pay.
	 *
	 * The same goes for an attempt that went through while the cancel was out: the order is completed by the
	 * retry, which looks at the attempt again, or by the webhook, not by a result for a payment the order does
	 * not name.
	 *
	 * @dataProvider provider_intents_the_order_names_after_a_retry
	 *
	 * @param string $named_by_the_retry The intent the retry leaves on the order while the result is fetched.
	 * @param string $fetched_status     The status the reported intent is fetched with.
	 */
	public function test_update_order_status_ignores_a_result_for_an_attempt_a_new_payment_replaced_meanwhile( string $named_by_the_retry, string $fetched_status ) {
		// The hardest storage for this check: with HPOS data caching on, a forced read of the order's meta still
		// answers from this request's cache, which the retry, in another process, cannot clear.
		$this->store_orders_in_hpos_with_data_caching();
		$order = WC_Helper_Order::create_order();
		$this->order_service->set_intent_id_for_order( $order, self::EARLIER_ATTEMPT_INTENT_ID );
		$order_id = $order->get_id();

		$this->mock_wcpay_request( Get_Intention::class, 1, self::EARLIER_ATTEMPT_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturnCallback(
				function () use ( $order_id, $named_by_the_retry, $fetched_status ) {
					// The retry, in another request, while this one waits for the server.
					$this->write_intent_id_in_another_request( $order_id, $named_by_the_retry );

					return WC_Helper_Intention::create_intention(
						[
							'id'       => self::EARLIER_ATTEMPT_INTENT_ID,
							'status'   => $fetched_status,
							'metadata' => [ 'order_id' => $order_id ],
						]
					);
				}
			);

		$response = $this->call_update_order_status( $order, self::EARLIER_ATTEMPT_INTENT_ID );

		$order = wc_get_order( $order_id );
		$this->assertArrayHasKey( 'error', $response );
		$this->assertArrayNotHasKey( 'return_url', $response );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( $named_by_the_retry, $this->order_service->get_stored_intent_id( $order ) );
		$this->assertSame( '', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertMatchesRegularExpression( '/pi_earlier_attempt.*does not match any payments for this order/', $this->get_order_notes_text( $order_id ) );
	}

	/**
	 * What the order names while a retry is under way, nothing during the cancel, then its own payment, and
	 * the status the reported attempt is fetched with.
	 *
	 * @return array
	 */
	public function provider_intents_the_order_names_after_a_retry(): array {
		return [
			'nothing, while the cancel is out'             => [ '', Intent_Status::CANCELED ],
			'the payment of the retry'                     => [ 'pi_payment_of_the_retry', Intent_Status::CANCELED ],
			'nothing, and the attempt went through'        => [ '', Intent_Status::SUCCEEDED ],
			'the payment of the retry, attempt authorized' => [ 'pi_payment_of_the_retry', Intent_Status::REQUIRES_CAPTURE ],
		];
	}

	/**
	 * @dataProvider provider_intent_metadata_not_matching_order
	 *
	 * @param callable $build_metadata Builds the intent metadata for the order being paid.
	 */
	public function test_update_order_status_does_not_complete_order_with_intent_created_for_another_order( callable $build_metadata ) {
		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_paid_for_another_order';
		$order->update_status( Order_Status::FAILED );
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'       => $intent_id,
						'status'   => Intent_Status::SUCCEEDED,
						'metadata' => $build_metadata( $order ),
					]
				)
			);

		$this->call_update_order_status( $order, $intent_id );

		$order = wc_get_order( $order->get_id() );
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertSame( 'failed', $order->get_status() );
		$this->assertFalse( $order->is_paid() );
		$this->assertNotEmpty(
			preg_grep( '/pi_paid_for_another_order.*does not match any payments for this order/', $notes )
		);
	}

	public function provider_intent_metadata_not_matching_order(): array {
		return [
			'intent for another order'         => [
				function ( WC_Order $order ) {
					return [ 'order_id' => $order->get_id() + 1 ];
				},
			],
			'intent without an order'          => [
				function () {
					return [];
				},
			],
			'order number without WooPay flag' => [
				function ( WC_Order $order ) {
					return [ 'order_number' => $order->get_id() ];
				},
			],
		];
	}

	public function test_update_order_status_does_not_complete_zero_amount_order_with_setup_intent_for_another_order() {
		$order     = WC_Helper_Order::create_order();
		$intent_id = 'seti_for_another_order';
		$order->set_total( 0 );
		$order->save();
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$this->mock_wcpay_request( Get_Setup_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'       => $intent_id,
						'status'   => Intent_Status::SUCCEEDED,
						'metadata' => [ 'order_id' => $order->get_id() + 1 ],
					]
				)
			);

		$this->call_update_order_status( $order, $intent_id );

		$order = wc_get_order( $order->get_id() );
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertFalse( $order->is_paid() );
		$this->assertNotEmpty(
			preg_grep( '/seti_for_another_order.*does not match any payments for this order/', $notes )
		);
	}

	public function test_update_order_status_leaves_zero_amount_order_put_on_hold_after_completion_on_hold() {
		$order     = WC_Helper_Order::create_order();
		$intent_id = 'seti_mock_free_trial';
		$order->set_total( 0 );
		$order->save();
		$this->order_service->set_intent_id_for_order( $order, $intent_id );
		$this->mock_succeeded_setup_intent( $intent_id, $order );
		$this->call_update_order_status( $order, $intent_id );
		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'seti_mock_free_trial', $order->get_meta( '_wcpay_completed_intent_id' ) );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();
		$this->mock_succeeded_setup_intent( $intent_id, $order );

		$this->call_update_order_status( $order, $intent_id );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertCount( 1, preg_grep( '/successfully charged/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) ) );
	}

	public function test_update_order_status_leaves_zero_amount_order_completed_before_the_completed_intent_was_stored_on_hold() {
		$order     = WC_Helper_Order::create_order();
		$intent_id = 'seti_mock_free_trial';
		$order->set_total( 0 );
		$order->save();
		$this->order_service->set_intent_id_for_order( $order, $intent_id );
		$this->mock_succeeded_setup_intent( $intent_id, $order );
		$this->call_update_order_status( $order, $intent_id );
		$order = wc_get_order( $order->get_id() );
		$order->delete_meta_data( WC_Payments_Order_Service::COMPLETED_INTENT_ID_META_KEY );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();
		$this->mock_succeeded_setup_intent( $intent_id, $order );
		add_filter(
			'wc_price_args',
			function ( $args ) {
				return array_merge( $args, [ 'decimal_separator' => ',' ] );
			}
		);

		$this->call_update_order_status( $order, $intent_id );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertCount( 1, preg_grep( '/successfully charged/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) ) );
	}

	public function test_update_order_status_completes_order_with_woopay_intent_for_its_order_number() {
		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_paid_on_woopay';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );

		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'       => $intent_id,
						'status'   => Intent_Status::SUCCEEDED,
						'metadata' => [
							'paid_on_woopay' => 'true',
							'order_number'   => $order->get_id(),
						],
					]
				)
			);

		$this->call_update_order_status( $order, $intent_id );

		$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
	}

	/**
	 * @testWith [true]
	 *           [false]
	 */
	public function test_update_order_status_preserves_the_regular_cart_only_for_isolated_checkout( bool $isolated_cart ) {
		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_confirmed';
		$this->order_service->set_intent_id_for_order( $order, $intent_id );
		$this->mock_wcpay_request( Get_Intention::class, 1, $intent_id )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'       => $intent_id,
						'status'   => Intent_Status::SUCCEEDED,
						'metadata' => [ 'order_id' => $order->get_id() ],
					]
				)
			);

		$cart_key = WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 2 );
		try {
			$response = $this->call_update_order_status( $order, $intent_id, $isolated_cart ? [ 'wcpay_isolated_cart' => '1' ] : [] );
			$cart     = WC()->cart->get_cart();
			$this->assertSame( $isolated_cart ? 2 : 0, $cart[ $cart_key ]['quantity'] ?? 0 );
			parse_str( wp_parse_url( $response['return_url'], PHP_URL_QUERY ), $query );
			$this->assertSame( $isolated_cart ? '1' : null, $query['woopayments-custom-session'] ?? null );
			$this->assertSame( $order->get_order_key(), $query['key'] );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Expects one fetch of a succeeded SetupIntent for the order.
	 *
	 * @param string   $intent_id The SetupIntent ID.
	 * @param WC_Order $order     The order it belongs to.
	 */
	private function mock_succeeded_setup_intent( string $intent_id, WC_Order $order ): void {
		$this->mock_wcpay_request( Get_Setup_Intention::class, 1, $intent_id )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_setup_intention(
					[
						'id'       => $intent_id,
						'status'   => Intent_Status::SUCCEEDED,
						'metadata' => [ 'order_id' => $order->get_id() ],
					]
				)
			);
	}

	/**
	 * Calls update_order_status() as the checkout does after authentication.
	 *
	 * @param WC_Order $order      The order to update.
	 * @param string   $intent_id  The intent ID the shopper authenticated.
	 * @param array    $extra_post Additional checkout fields.
	 *
	 * @return array The JSON response sent to the checkout.
	 */
	private function call_update_order_status( WC_Order $order, string $intent_id, array $extra_post = [] ): array {
		$nonce                = wp_create_nonce( 'wcpay_update_order_status_nonce_' . $order->get_id() );
		$_POST                = $extra_post + [
			'action'    => 'update_order_status',
			'order_id'  => $order->get_id(),
			'intent_id' => $intent_id,
			'_wpnonce'  => $nonce,
		];
		$_REQUEST['_wpnonce'] = $nonce;

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );

		ob_start();
		try {
			$this->card_gateway->update_order_status();
		} finally {
			$response = (string) ob_get_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', [ $this, 'return_ajax_wp_die_handler' ] );
		}

		return (array) json_decode( $response, true );
	}

	public function return_ajax_wp_die_handler() {
		return [ $this, 'ajax_wp_die_handler' ];
	}

	public function ajax_wp_die_handler( $_unused_message ) {
		// Do nothing - prevents wp_die from terminating the test.
	}

	private function create_stock_managed_product( int $stock_quantity ): WC_Product_Simple {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock_quantity );
		$product->save();

		return wc_get_product( $product->get_id() );
	}

	/**
	 * Removes every $_SERVER key WC_Geolocation::get_ip_address() reads, simulating an
	 * execution context with no HTTP request, such as CLI cron or WP-CLI.
	 *
	 * WC_Helper_Order::create_order() sets REMOTE_ADDR, so this must be called *after*
	 * the order is created. tear_down() restores it.
	 */
	private function simulate_no_request_ip_address() {
		unset( $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR'] );
	}
}
