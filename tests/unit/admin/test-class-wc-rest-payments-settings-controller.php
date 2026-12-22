<?php
/**
 * Class WC_REST_Payments_Settings_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Compatibility_Service;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Request_Account_Capability;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Internal\Service\DisputeReadinessService;
use WCPay\Duplicates_Detection_Service;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\BancontactDefinition;
use WCPay\PaymentMethods\Configs\Definitions\BecsDefinition;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\PaymentMethods\Configs\Definitions\EpsDefinition;
use WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition;
use WCPay\PaymentMethods\Configs\Definitions\IdealDefinition;
use WCPay\PaymentMethods\Configs\Definitions\LinkDefinition;
use WCPay\PaymentMethods\Configs\Definitions\P24Definition;
use WCPay\PaymentMethods\Configs\Definitions\SepaDefinition;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;
use WCPay\Session_Rate_Limiter;

/**
 * WC_REST_Payments_Settings_Controller_Test unit tests.
 */
class WC_REST_Payments_Settings_Controller_Test extends WCPAY_UnitTestCase {

	/**
	 * Tested REST route.
	 * @var string
	 */
	protected static $settings_route;

	/**
	 * The system under test.
	 *
	 * @var WC_REST_Payments_Settings_Controller
	 */
	private $controller;

	/**
	 * Gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $gateway;

	/**
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * Mock Duplicate_Payment_Prevention_Service.
	 *
	 * @var Duplicates_Detection_Service|MockObject
	 */
	private $mock_duplicates_detection_service;

	/**
	 * @var Database_Cache|MockObject
	 */
	private $mock_cache;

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
	 * Mock WC_Payments_Session_Service.
	 *
	 * @var WC_Payments_Session_Service|MockObject
	 */
	private $mock_session_service;

	/**
	 * Mock PM Promotions Service.
	 *
	 * @var WC_Payments_PM_Promotions_Service|MockObject
	 */
	private $mock_pm_promotions_service;

	/**
	 * Domestic currency.
	 *
	 * @var string
	 */
	private $domestic_currency = 'usd';

	/**
	 * Backup of the original payment_gateway_map
	 *
	 * @var array
	 */
	private $original_payment_gateway_map;

	/**
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $original_gateway;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();
		$this->preserve_gateway_settings( WC_Payments::get_gateway(), ...array_values( WC_Payments::get_payment_gateway_map() ) );

		$this->reset_payment_method_registry();

		$this->original_gateway             = WC_Payments::get_gateway();
		$this->original_payment_gateway_map = $this->get_payment_gateway_map();

		self::$settings_route = '/wc/v3/' . ( $this->is_wpcom() ? 'sites/3/' : '' ) . 'payments/settings';

		require_once __DIR__ . '/../helpers/class-wc-blocks-rest-api-registration-preventer.php';
		WC_Blocks_REST_API_Registration_Preventer::prevent();

		wp_set_current_user( 1 );

		$this->_cache     = WC_Payments::get_database_cache();
		$this->mock_cache = $this->createMock( Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );

		$this->mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_wcpay_account                = $this->createMock( WC_Payments_Account::class );
		$this->mock_session_service              = $this->createMock( WC_Payments_Session_Service::class );
		$order_service                           = new WC_Payments_Order_Service( $this->mock_api_client );
		$customer_service                        = new WC_Payments_Customer_Service( $this->mock_api_client, $this->mock_wcpay_account, $this->mock_session_service, $order_service );
		$token_service                           = new WC_Payments_Token_Service( $this->mock_api_client, $customer_service );
		$compatibility_service                   = new Compatibility_Service( $this->mock_api_client );
		$action_scheduler_service                = new WC_Payments_Action_Scheduler_Service( $this->mock_api_client, $order_service, $compatibility_service );
		$mock_rate_limiter                       = $this->createMock( Session_Rate_Limiter::class );
		$mock_dpps                               = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$this->mock_localization_service         = $this->createMock( WC_Payments_Localization_Service::class );
		$this->mock_fraud_service                = $this->createMock( WC_Payments_Fraud_Service::class );
		$this->mock_duplicates_detection_service = $this->createMock( Duplicates_Detection_Service::class );
		$this->mock_pm_promotions_service        = $this->createMock( WC_Payments_PM_Promotions_Service::class );

		$mock_payment_methods = [];

		$payment_method_definitions = [
			CardDefinition::class,
			AmazonPayDefinition::class,
			ApplePayDefinition::class,
			BancontactDefinition::class,
			BecsDefinition::class,
			EpsDefinition::class,
			GooglePayDefinition::class,
			IdealDefinition::class,
			LinkDefinition::class,
			P24Definition::class,
			SepaDefinition::class,
		];

		$mock_cc_payment_method = $this->getMockBuilder( UPE_Payment_Method::class )
			->setConstructorArgs( [ $token_service, CardDefinition::class ] )
			->onlyMethods( [ 'is_subscription_item_in_cart' ] )
			->getMock();
		$mock_cc_payment_method->expects( $this->any() )
			->method( 'is_subscription_item_in_cart' )
			->will( $this->returnValue( false ) );

		$registry = PaymentMethodDefinitionRegistry::instance();
		foreach ( $payment_method_definitions as $definition_class ) {
			$registry->register_payment_method( $definition_class );
		}

		foreach ( $payment_method_definitions as $definition_class ) {
			$mock_payment_method_instance = $this->getMockBuilder( UPE_Payment_Method::class )
				->setConstructorArgs( [ $token_service, $definition_class ] )
				->onlyMethods( [ 'is_subscription_item_in_cart' ] )
				->getMock();
			$mock_payment_method_instance->expects( $this->any() )
				->method( 'is_subscription_item_in_cart' )
				->will( $this->returnValue( false ) );

			$mock_payment_methods[ $mock_payment_method_instance->get_id() ] = $mock_payment_method_instance;
		}

		$this->mock_wcpay_account
			->method( 'get_account_default_currency' )
			->willReturn( $this->domestic_currency );

		$this->gateway    = new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$customer_service,
			$token_service,
			$action_scheduler_service,
			$mock_cc_payment_method,
			$mock_payment_methods,
			$order_service,
			$mock_dpps,
			$this->mock_localization_service,
			$this->mock_fraud_service,
			$this->mock_duplicates_detection_service,
			$mock_rate_limiter
		);
		$this->controller = new WC_REST_Payments_Settings_Controller( $this->mock_api_client, $this->gateway, $this->mock_wcpay_account, $this->mock_pm_promotions_service );

		$this->mock_api_client
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_fees' )
			->willReturn( $mock_payment_methods );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'is_card_present_eligible' )
			->willReturn( true );

		$this->mock_wcpay_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );
	}

	public function tear_down() {
		parent::tear_down();
		WC_Blocks_REST_API_Registration_Preventer::stop_preventing();
		WC_Payments::set_database_cache( $this->_cache );
		$this->set_payment_gateway_map( $this->original_payment_gateway_map );
		WC_Payments::set_gateway( $this->original_gateway );
	}

	public function test_get_settings_fails_if_user_cannot_manage_woocommerce() {
		$response = rest_do_request( new WP_REST_Request( 'GET', self::$settings_route ) );
		$this->assertSame( 200, $response->get_status() );

		$cb = $this->create_manage_woocommerce_cap_denial();
		add_filter( 'user_has_cap', $cb );
		try {
			$response = rest_do_request( new WP_REST_Request( 'GET', self::$settings_route ) );
			$this->assertSame( 403, $response->get_status() );
		} finally {
			remove_filter( 'user_has_cap', $cb );
		}
	}

	public function test_get_settings_returns_enabled_payment_method_ids() {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => 'usd',
			]
		);

		$response           = $this->controller->get_settings();
		$enabled_method_ids = $response->get_data()['enabled_payment_method_ids'];

		$this->assertEquals(
			[ Payment_Method::CARD ],
			$enabled_method_ids
		);
	}

	public function test_get_settings_returns_available_payment_method_ids() {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => 'usd',
			]
		);
		$response             = $this->controller->get_settings();
		$available_method_ids = $response->get_data()['available_payment_method_ids'];

		$expected_method_ids = [
			Payment_Method::AMAZON_PAY,
			Payment_Method::CARD,
			Payment_Method::BECS,
			Payment_Method::BANCONTACT,
			Payment_Method::EPS,
			Payment_Method::IDEAL,
			Payment_Method::SEPA,
			Payment_Method::P24,
			Payment_Method::LINK,
			Payment_Method::APPLE_PAY,
			Payment_Method::GOOGLE_PAY,
		];

		sort( $expected_method_ids );
		sort( $available_method_ids );

		$this->assertEquals(
			$expected_method_ids,
			$available_method_ids
		);
	}

	public function test_get_settings_request_returns_test_mode_flag() {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => 'usd',
			]
		);
		WC_Payments::mode()->dev();
		$this->assertEquals( true, $this->controller->get_settings()->get_data()['is_test_mode_enabled'] );

		$this->gateway->update_option( 'test_mode', 'no' );
		$this->assertEquals( true, $this->controller->get_settings()->get_data()['is_test_mode_enabled'] );

		WC_Payments::mode()->test();
		$this->assertEquals( true, $this->controller->get_settings()->get_data()['is_test_mode_enabled'] );

		WC_Payments::mode()->live();
		$this->assertEquals( false, $this->controller->get_settings()->get_data()['is_test_mode_enabled'] );
	}

	public function test_get_settings_returns_if_wcpay_is_enabled() {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => 'usd',
			]
		);
		$this->gateway->enable();
		$response = $this->controller->get_settings();
		$this->assertTrue( $response->get_data()['is_wcpay_enabled'] );

		$this->gateway->disable();
		$response = $this->controller->get_settings();
		$this->assertFalse( $response->get_data()['is_wcpay_enabled'] );
	}

	public function test_get_settings_without_error_when_faulty_enabled_payment_methods() {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => 'usd',
			]
		);
		$this->capture_option_cache( $this->gateway->get_option_key() );
		$this->restore_captured_option_cache_on_tear_down();
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::LINK ] );
		// Pin the method IDs returned by the gateway after the settings change.
		$this->assertSame( [ 'card', 'link' ], $this->gateway->get_upe_enabled_payment_method_ids() );

		$exclude_link = static function ( array $methods ): array {
			return array_diff( $methods, [ Payment_Method::LINK ] );
		};
		add_filter( 'wcpay_upe_available_payment_methods', $exclude_link );
		try {
			$response = $this->controller->get_settings();
		} finally {
			remove_filter( 'wcpay_upe_available_payment_methods', $exclude_link );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'card', $response->get_data()['available_payment_method_ids'] );
		$this->assertNotContains( 'link', $response->get_data()['available_payment_method_ids'] );
		$this->assertSame( [ 'card' ], $response->get_data()['enabled_payment_method_ids'] );
	}

	public function test_update_settings_enables_wcpay() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_wcpay_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertTrue( $this->gateway->is_enabled() );
	}

	public function test_update_settings_disables_wcpay() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_wcpay_enabled', false );

		$this->controller->update_settings( $request );

		$this->assertFalse( $this->gateway->is_enabled() );
	}

	public function test_update_settings_does_not_toggle_is_wcpay_enabled_if_not_supplied() {
		$status_before_request = $this->gateway->is_enabled();

		$request = new WP_REST_Request();

		$this->controller->update_settings( $request );

		$this->assertEquals( $status_before_request, $this->gateway->is_enabled() );
	}

	public function test_update_settings_returns_error_on_non_bool_is_wcpay_enabled_value() {
		$request = new WP_REST_Request( 'POST', self::$settings_route );
		$request->set_param( 'is_wcpay_enabled', 'foo' );

		$response = rest_do_request( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * The controller and registry use the same card instance when saving settings.
	 */
	private function use_local_card_gateway(): void {
		$gateway_map                         = WC_Payments::get_payment_gateway_map();
		$gateway_map[ Payment_Method::CARD ] = $this->gateway;
		$this->set_payment_gateway_map( $gateway_map );
		WC_Payments::set_gateway( $this->gateway );
	}

	public function test_update_settings_saves_enabled_payment_methods() {
		$this->use_local_card_gateway();
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );

		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );

		$request = new WP_REST_Request();

		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );

		$this->controller->update_settings( $request );

		$stored_settings = get_option( 'woocommerce_woocommerce_payments_settings' );
		$this->assertSame( [ 'card', 'ideal' ], $stored_settings['upe_enabled_payment_method_ids'] );
		$this->assertSame( [ 'card', 'ideal' ], WC_Payments::get_gateway()->get_option( 'upe_enabled_payment_method_ids' ) );
	}

	public function test_update_settings_requests_capability_absent_from_cached_account_data() {
		// On a fresh account the cached account data does not enumerate every capability.
		// Enabling such a method must still request its capability from the server, otherwise
		// it shows as enabled in settings while never being activated on the account.
		WC_Payments::get_gateway()->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );

		$this->mock_wcpay_account
			->method( 'get_cached_account_data' )
			->willReturn(
				[
					'capabilities' => [ 'card_payments' => 'active' ],
				]
			);

		$capability_request = $this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );
		$capability_request->expects( $this->once() )->method( 'set_capability_id' )->with( 'ideal_payments' );
		$capability_request->expects( $this->once() )->method( 'set_requested' )->with( true );

		$request = new WP_REST_Request();
		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );

		$this->controller->update_settings( $request );
	}

	public function test_update_settings_calls_promotion_activation_for_newly_enabled_payment_methods() {
		// Set up initial state: CARD is already enabled.
		WC_Payments::get_gateway()->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );

		// Create a mock that expects maybe_activate_promotion_for_payment_method to be called only for IDEAL (the newly enabled method).
		$mock_pm_promotions_service = $this->createMock( WC_Payments_PM_Promotions_Service::class );
		$mock_pm_promotions_service->expects( $this->once() )
			->method( 'maybe_activate_promotion_for_payment_method' )
			->with( Payment_Method::IDEAL );

		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );

		// Create controller with the specific mock.
		$controller = new WC_REST_Payments_Settings_Controller(
			$this->mock_api_client,
			$this->gateway,
			$this->mock_wcpay_account,
			$mock_pm_promotions_service
		);

		$request = new WP_REST_Request();
		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );

		$controller->update_settings( $request );
	}

	public function test_update_settings_does_not_call_promotion_activation_when_no_new_payment_methods() {
		// Set up initial state: CARD is already enabled.
		WC_Payments::get_gateway()->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );

		// Create a mock that expects maybe_activate_promotion_for_payment_method to never be called.
		$mock_pm_promotions_service = $this->createMock( WC_Payments_PM_Promotions_Service::class );
		$mock_pm_promotions_service->expects( $this->never() )
			->method( 'maybe_activate_promotion_for_payment_method' );

		// Create controller with the specific mock.
		$controller = new WC_REST_Payments_Settings_Controller(
			$this->mock_api_client,
			$this->gateway,
			$this->mock_wcpay_account,
			$mock_pm_promotions_service
		);

		$request = new WP_REST_Request();
		// Request with the same enabled payment methods (no change).
		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD ] );

		$controller->update_settings( $request );
	}

	public function test_update_settings_fails_if_user_cannot_manage_woocommerce() {
		$cb = $this->create_manage_woocommerce_cap_denial();
		add_filter( 'user_has_cap', $cb );
		try {
			$response = rest_do_request( new WP_REST_Request( 'POST', self::$settings_route ) );
			$this->assertSame( 403, $response->get_status() );
		} finally {
			remove_filter( 'user_has_cap', $cb );
		}

		$request = new WP_REST_Request( 'POST', self::$settings_route );
		$request->set_param( 'is_wcpay_enabled', true );
		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD ] );

		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$response = rest_do_request( new WP_REST_Request( 'POST', self::$settings_route ) );
		$this->assertSame( 200, $response->get_status() );
	}

	public function test_update_settings_enables_manual_capture() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'yes', $this->gateway->get_option( 'manual_capture' ) );
	}

	public function test_update_settings_manual_capture_keeps_payment_methods_with_capture_later_capability() {
		$this->use_local_card_gateway();
		$this->gateway->update_option( 'manual_capture', 'no' );
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );

		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );

		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', true );
		$request->set_param(
			'enabled_payment_method_ids',
			[ Payment_Method::CARD, Payment_Method::GOOGLE_PAY, Payment_Method::AMAZON_PAY, Payment_Method::IDEAL ]
		);

		$this->controller->update_settings( $request );

		$stored_settings = get_option( 'woocommerce_woocommerce_payments_settings' );
		$enabled_lists   = [
			'Stored methods'  => $stored_settings['upe_enabled_payment_method_ids'] ?? null,
			'Gateway methods' => WC_Payments::get_gateway()->get_option( 'upe_enabled_payment_method_ids' ),
		];
		foreach ( $enabled_lists as $source => $methods ) {
			$this->assertIsArray( $methods, $source );
			$this->assertSame( [ 0, 1, 2 ], array_keys( $methods ), $source );
			sort( $methods, SORT_STRING );
			$this->assertSame( [ 'amazon_pay', 'card', 'google_pay' ], $methods, $source );
		}
	}

	public function test_update_settings_disables_manual_capture() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', false );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'no', $this->gateway->get_option( 'manual_capture' ) );
	}

	public function test_update_settings_does_not_toggle_is_manual_capture_enabled_if_not_supplied() {
		$status_before_request = $this->gateway->get_option( 'manual_capture' );

		$request = new WP_REST_Request();

		$this->controller->update_settings( $request );

		$this->assertEquals( $status_before_request, $this->gateway->get_option( 'manual_capture' ) );
	}

	public function test_update_settings_returns_error_on_non_bool_is_manual_capture_enabled_value() {
		$request = new WP_REST_Request( 'POST', self::$settings_route );
		$request->set_param( 'is_manual_capture_enabled', 'foo' );

		$response = rest_do_request( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_update_settings_saves_debug_log() {
		$this->assertEquals( 'no', $this->gateway->get_option( 'enable_logging' ) );

		$request = new WP_REST_Request();
		$request->set_param( 'is_debug_log_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'yes', $this->gateway->get_option( 'enable_logging' ) );
	}

	public function test_get_settings_returns_fraud_prevention_proxy_support_default_true() {
		$this->assertTrue( $this->controller->get_settings()->get_data()['fraud_prevention_proxy_support'] );
	}

	public function test_update_settings_saves_fraud_prevention_proxy_support_false() {
		$request = new WP_REST_Request();
		$request->set_param( 'fraud_prevention_proxy_support', false );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'no', $this->gateway->get_option( 'fraud_prevention_proxy_support' ) );
		$this->assertFalse( $this->controller->get_settings()->get_data()['fraud_prevention_proxy_support'] );
	}

	public function test_update_settings_saves_fraud_prevention_proxy_support_true() {
		$this->gateway->update_option( 'fraud_prevention_proxy_support', 'no' );

		$request = new WP_REST_Request();
		$request->set_param( 'fraud_prevention_proxy_support', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'yes', $this->gateway->get_option( 'fraud_prevention_proxy_support' ) );
		$this->assertTrue( $this->controller->get_settings()->get_data()['fraud_prevention_proxy_support'] );
	}

	public function test_update_settings_leaves_fraud_prevention_proxy_support_when_not_supplied() {
		$this->gateway->update_option( 'fraud_prevention_proxy_support', 'no' );

		$this->controller->update_settings( new WP_REST_Request() );

		$this->assertEquals( 'no', $this->gateway->get_option( 'fraud_prevention_proxy_support' ) );
	}

	public function test_update_settings_returns_error_on_non_bool_fraud_prevention_proxy_support() {
		$request = new WP_REST_Request( 'POST', self::$settings_route );
		$request->set_param( 'fraud_prevention_proxy_support', 'maybe' );

		$response = rest_do_request( $request );

		$this->assertEquals( 400, $response->get_status() );
	}

	public function test_update_settings_does_not_save_debug_log_when_dev_mode_enabled() {
		WC_Payments::mode()->dev();
		$this->assertEquals( 'no', $this->gateway->get_option( 'enable_logging' ) );

		$request = new WP_REST_Request();
		$request->set_param( 'is_debug_log_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'no', $this->gateway->get_option( 'enable_logging' ) );
		WC_Payments::mode()->live();
	}

	public function test_update_settings_saves_test_mode() {
		WC_Payments::mode()->live();
		$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );

		try {
			$enable_request = new WP_REST_Request();
			$enable_request->set_param( 'is_test_mode_enabled', true );

			$enable_response = $this->controller->update_settings( $enable_request );

			$this->assertEquals( 'yes', $this->gateway->get_option( 'test_mode' ) );
			$this->assertTrue( $enable_response->get_data()->get_data()['is_test_mode_enabled'] );

			$disable_request = new WP_REST_Request();
			$disable_request->set_param( 'is_test_mode_enabled', false );

			$disable_response = $this->controller->update_settings( $disable_request );

			$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );
			$this->assertFalse( $disable_response->get_data()->get_data()['is_test_mode_enabled'] );
		} finally {
			WC_Payments::mode()->live();
		}
	}

	public function test_update_settings_does_not_save_test_mode_when_dev_mode_enabled() {
		WC_Payments::mode()->dev();
		$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );
		$this->assertEquals( true, WC_Payments::mode()->is_test() );

		$request = new WP_REST_Request();
		$request->set_param( 'is_test_mode_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );
		$this->assertEquals( true, WC_Payments::mode()->is_test() );

		WC_Payments::mode()->live();
	}

	public function test_update_settings_does_not_save_test_mode_when_test_mode_onboarding_enabled() {
		WC_Payments::mode()->test_mode_onboarding();
		$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );

		try {
			$request = new WP_REST_Request();
			$request->set_param( 'is_test_mode_enabled', false );

			$response = $this->controller->update_settings( $request );

			$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );
			$this->assertTrue( $response->get_data()->get_data()['is_test_mode_enabled'] );
			$this->assertTrue( WC_Payments::mode()->is_test_mode_onboarding() );
		} finally {
			WC_Payments::mode()->live();
		}
	}

	public function test_update_settings_respects_wcpay_test_mode_filter_in_response() {
		WC_Payments::mode()->live();
		$force_test_mode = static function () {
			return true;
		};
		add_filter( 'wcpay_test_mode', $force_test_mode );

		try {
			$request = new WP_REST_Request();
			$request->set_param( 'is_test_mode_enabled', false );

			$response = $this->controller->update_settings( $request );

			$this->assertEquals( 'no', $this->gateway->get_option( 'test_mode' ) );
			$this->assertTrue( $response->get_data()->get_data()['is_test_mode_enabled'] );
			$this->assertTrue( WC_Payments::mode()->is_test() );
		} finally {
			remove_filter( 'wcpay_test_mode', $force_test_mode );
			WC_Payments::mode()->live();
		}
	}

	public function test_update_settings_saves_account() {
		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'update_stripe_account' )
			->with(
				$this->equalTo(
					[
						'statement_descriptor'            => 'test statement descriptor',
						'business_name'                   => 'test business_name',
						'business_url'                    => 'test business_url',
						'business_support_address'        => 'test business_support_address',
						'business_support_email'          => 'test business_support_email',
						'business_support_phone'          => 'test business_support_phone',
						'branding_logo'                   => 'test branding_logo',
						'branding_icon'                   => 'test branding_icon',
						'branding_primary_color'          => 'test branding_primary_color',
						'branding_secondary_color'        => 'test branding_secondary_color',
						'deposit_schedule_interval'       => 'test deposit_schedule_interval',
						'deposit_schedule_weekly_anchor'  => 'test deposit_schedule_weekly_anchor',
						'deposit_schedule_monthly_anchor' => 'test deposit_schedule_monthly_anchor',
					]
				)
			);

		$request = new WP_REST_Request();
		$request->set_param( 'account_statement_descriptor', 'test statement descriptor' );
		$request->set_param( 'account_business_name', 'test business_name' );
		$request->set_param( 'account_business_url', 'test business_url' );
		$request->set_param( 'account_business_support_address', 'test business_support_address' );
		$request->set_param( 'account_business_support_email', 'test business_support_email' );
		$request->set_param( 'account_business_support_phone', 'test business_support_phone' );
		$request->set_param( 'account_branding_logo', 'test branding_logo' );
		$request->set_param( 'account_branding_icon', 'test branding_icon' );
		$request->set_param( 'account_branding_primary_color', 'test branding_primary_color' );
		$request->set_param( 'account_branding_secondary_color', 'test branding_secondary_color' );
		$request->set_param( 'deposit_schedule_interval', 'test deposit_schedule_interval' );
		$request->set_param( 'deposit_schedule_weekly_anchor', 'test deposit_schedule_weekly_anchor' );
		$request->set_param( 'deposit_schedule_monthly_anchor', 'test deposit_schedule_monthly_anchor' );

		$this->controller->update_settings( $request );
	}

	public function test_update_settings_updates_account_cache_and_clears_descriptor_confirmation() {
		update_option(
			DisputeReadinessService::STATEMENT_DESCRIPTOR_CONFIRMATION_OPTION,
			[
				'confirmed'             => true,
				'normalized_descriptor' => 'olddescriptor',
			]
		);

		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'update_stripe_account' )
			->with( [ 'statement_descriptor' => 'MY STORE' ] );
		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'update_account_data' )
			->with( 'statement_descriptor', 'MY STORE' );

		$request = new WP_REST_Request();
		$request->set_param( 'account_statement_descriptor', 'MY STORE' );

		$this->controller->update_settings( $request );

		$this->assertFalse( get_option( DisputeReadinessService::STATEMENT_DESCRIPTOR_CONFIRMATION_OPTION ) );
	}

	public function test_update_settings_returns_field_targeted_error_when_error_param_maps_to_setting() {
		$this->mock_wcpay_account
			->method( 'update_stripe_account' )
			->willReturn(
				new WP_Error(
					'wcpay_failed_to_update_stripe_account',
					'Invalid Japanese phone number.',
					[ 'param' => 'business_support_phone' ]
				)
			);

		$request = new WP_REST_Request();
		$request->set_param( 'account_business_support_phone', '+15555555555' );

		$response = $this->controller->update_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'wcpay_server_error', $data['code'] );
		$this->assertArrayNotHasKey( 'server_error', $data );
		$this->assertSame(
			'Invalid Japanese phone number.',
			$data['data']['details']['account_business_support_phone']['message']
		);
		$this->assertSame(
			'wcpay_failed_to_update_stripe_account',
			$data['data']['details']['account_business_support_phone']['code']
		);
		$this->assertSame(
			'Invalid Japanese phone number.',
			$data['data']['params']['account_business_support_phone']
		);
	}

	public function test_update_settings_falls_back_to_server_error_for_raw_stripe_param_form() {
		// The server resolves Stripe's raw bracketed params (e.g.
		// `business_profile[support_phone]`) to the request field name before responding.
		// If a raw form ever reaches this client unmapped, it must not be guessed at —
		// the legacy notice keeps the message visible.
		$this->mock_wcpay_account
			->method( 'update_stripe_account' )
			->willReturn(
				new WP_Error(
					'wcpay_failed_to_update_stripe_account',
					'Invalid Japanese phone number.',
					[ 'param' => 'business_profile[support_phone]' ]
				)
			);

		$request = new WP_REST_Request();
		$request->set_param( 'account_business_support_phone', '+15555555555' );

		$response = $this->controller->update_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Invalid Japanese phone number.', $data['server_error'] );
		$this->assertArrayNotHasKey( 'details', $data['data'] ?? [] );
	}

	public function test_update_settings_falls_back_to_server_error_for_fields_without_inline_ui() {
		// `business_name` maps to the `account_business_name` setting, but no client
		// component renders its errors inline, so the legacy shape must be kept.
		$this->mock_wcpay_account
			->method( 'update_stripe_account' )
			->willReturn(
				new WP_Error(
					'wcpay_failed_to_update_stripe_account',
					'Invalid business name.',
					[ 'param' => 'business_name' ]
				)
			);

		$request = new WP_REST_Request();
		$request->set_param( 'account_business_name', 'Some name' );

		$response = $this->controller->update_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Invalid business name.', $data['server_error'] );
		$this->assertArrayNotHasKey( 'details', $data['data'] ?? [] );
	}

	public function test_update_settings_falls_back_to_server_error_when_stripe_param_does_not_map() {
		$this->mock_wcpay_account
			->method( 'update_stripe_account' )
			->willReturn(
				new WP_Error(
					'wcpay_failed_to_update_stripe_account',
					'Account is restricted.',
					[ 'param' => 'unrelated_field' ]
				)
			);

		$request = new WP_REST_Request();
		$request->set_param( 'account_business_support_phone', '+15555555555' );

		$response = $this->controller->update_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Account is restricted.', $data['server_error'] );
		$this->assertArrayNotHasKey( 'details', $data['data'] ?? [] );
	}

	public function test_update_settings_falls_back_to_server_error_when_no_param_provided() {
		$this->mock_wcpay_account
			->method( 'update_stripe_account' )
			->willReturn(
				new WP_Error(
					'wcpay_failed_to_update_stripe_account',
					'Generic Stripe failure.'
				)
			);

		$request = new WP_REST_Request();
		$request->set_param( 'account_business_support_phone', '+15555555555' );

		$response = $this->controller->update_settings( $request );
		$data     = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Generic Stripe failure.', $data['server_error'] );
		$this->assertArrayNotHasKey( 'details', $data['data'] ?? [] );
	}

	public function test_update_settings_calls_store_setup_sync() {
		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'store_setup_sync' );

		$request = new WP_REST_Request();
		$request->set_param( 'is_wcpay_enabled', true );

		$this->controller->update_settings( $request );
	}

	public function test_update_settings_saves_payment_request_button_theme() {
		$this->assertEquals( 'dark', $this->gateway->get_option( 'payment_request_button_theme' ) );

		$request = new WP_REST_Request();
		$request->set_param( 'payment_request_button_theme', 'light' );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'light', $this->gateway->get_option( 'payment_request_button_theme' ) );
	}

	public function test_update_settings_saves_payment_request_button_size() {
		$this->assertEquals( 'medium', $this->gateway->get_option( 'payment_request_button_size' ) );

		$request = new WP_REST_Request();
		$request->set_param( 'payment_request_button_size', 'default' );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'default', $this->gateway->get_option( 'payment_request_button_size' ) );
	}

	public function test_update_settings_saves_payment_request_button_type() {
		$this->assertEquals( 'default', $this->gateway->get_option( 'payment_request_button_type' ) );

		$request = new WP_REST_Request();
		$request->set_param( 'payment_request_button_type', 'book' );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'book', $this->gateway->get_option( 'payment_request_button_type' ) );
	}

	public function test_update_settings_enables_express_checkout_in_payment_methods() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_express_checkout_in_payment_methods_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'yes', $this->gateway->get_option( 'express_checkout_in_payment_methods' ) );
	}

	public function test_update_settings_disables_express_checkout_in_payment_methods() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_express_checkout_in_payment_methods_enabled', false );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'no', $this->gateway->get_option( 'express_checkout_in_payment_methods' ) );
	}

	public function test_update_settings_does_not_toggle_express_checkout_in_payment_methods_if_not_supplied() {
		$this->gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );
		$status_before_request = $this->gateway->get_option( 'express_checkout_in_payment_methods' );

		$request = new WP_REST_Request();

		$this->controller->update_settings( $request );

		$this->assertEquals( $status_before_request, $this->gateway->get_option( 'express_checkout_in_payment_methods' ) );
	}

	public function test_update_settings_does_not_save_account_if_not_supplied() {
		$request = new WP_REST_Request();

		$this->mock_wcpay_account->expects( $this->never() )
			->method( 'update_stripe_account' )
			->with( $this->anything() );

		$this->controller->update_settings( $request );
	}

	public function test_update_settings_enables_saved_cards() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_saved_cards_enabled', true );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'yes', $this->gateway->get_option( 'saved_cards' ) );
	}

	public function test_update_settings_disables_saved_cards() {
		$request = new WP_REST_Request();
		$request->set_param( 'is_saved_cards_enabled', false );

		$this->controller->update_settings( $request );

		$this->assertEquals( 'no', $this->gateway->get_option( 'saved_cards' ) );
	}

	public function test_update_settings_disables_wcpay_subscriptions() {
		// Set initial value to enabled.
		$flag_name = WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME;
		update_option( $flag_name, '1' );
		// Verify it was set correctly.
		$this->assertEquals( '1', get_option( $flag_name ) );

		// Mock store_setup_sync to avoid side effects.
		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'store_setup_sync' );

		$request = new WP_REST_Request();
		$request->set_param( 'is_wcpay_subscriptions_enabled', false );

		$this->controller->update_settings( $request );

		$this->assertEquals( '0', get_option( $flag_name ) );
	}

	public function test_update_settings_does_not_enable_wcpay_subscriptions() {
		// Set initial value to disabled.
		update_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, '0' );

		// Mock store_setup_sync to avoid side effects.
		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'store_setup_sync' );

		$request = new WP_REST_Request();
		$request->set_param( 'is_wcpay_subscriptions_enabled', true );

		$this->controller->update_settings( $request );

		// Should remain disabled - feature is deprecated and cannot be re-enabled.
		$this->assertEquals( '0', get_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME ) );
	}

	public function test_update_settings_does_not_toggle_wcpay_subscriptions_if_not_supplied() {
		// Set initial value to enabled.
		update_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, '1' );
		$status_before_request = get_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME );

		// Mock store_setup_sync to avoid side effects.
		$this->mock_wcpay_account->expects( $this->once() )
			->method( 'store_setup_sync' );

		$request = new WP_REST_Request();

		$this->controller->update_settings( $request );

		// Should remain unchanged when parameter is not supplied.
		$this->assertEquals( $status_before_request, get_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME ) );
	}

	public function deposit_schedules_data_provider() {
		return [
			[
				[ 'deposit_schedule_interval' => 'daily' ],
				[ 'deposit_schedule_interval' => 'daily' ],
				'manual',
			],
			[
				[
					'deposit_schedule_interval'      => 'weekly',
					'deposit_schedule_weekly_anchor' => 'tuesday',
				],
				[
					'deposit_schedule_interval'      => 'weekly',
					'deposit_schedule_weekly_anchor' => 'tuesday',
				],
			],
			[
				// If only the weekly anchor is sent through as an update, we should re-send through the previously set interval.
				[ 'deposit_schedule_weekly_anchor' => 'tuesday' ],
				[
					'deposit_schedule_interval'      => 'weekly',
					'deposit_schedule_weekly_anchor' => 'tuesday',
				],
				'weekly',
			],
			[
				[
					'deposit_schedule_interval'       => 'monthly',
					'deposit_schedule_monthly_anchor' => '3',
				],
				[
					'deposit_schedule_interval'       => 'monthly',
					'deposit_schedule_monthly_anchor' => '3',
				],
			],
			[
				// If only the monthly anchor is sent through as an update, we should re-send through the previously set interval.
				[ 'deposit_schedule_monthly_anchor' => '6' ],
				[
					'deposit_schedule_interval'       => 'monthly',
					'deposit_schedule_monthly_anchor' => '6',
				],
				'monthly',
			],
			[
				[ 'deposit_schedule_interval' => 'manual' ],
				[ 'deposit_schedule_interval' => 'manual' ],
			],
			[
				// we don't expect to send an update request if the settings match the current settings.
				[ 'deposit_schedule_interval' => 'daily' ],
				null,
				'daily',
			],
		];
	}

	/**
	 * @dataProvider deposit_schedules_data_provider
	 */
	public function test_update_account_deposit_schedule( $request_params, $expected_updates, $initial_period = '' ) {

		$this->mock_wcpay_account->method( 'get_deposit_schedule_interval' )->willReturn( $initial_period );
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );

		$request = new WP_REST_Request();
		foreach ( $request_params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$this->mock_wcpay_account->expects( null === $expected_updates ? $this->never() : $this->once() )
			->method( 'update_stripe_account' )
			->with( $expected_updates );

		$this->controller->update_settings( $request );
	}


	/**
	 * @return Closure
	 */
	private function create_manage_woocommerce_cap_denial() {
		return static function ( $allcaps ) {
			$allcaps['manage_woocommerce'] = false;

			return $allcaps;
		};
	}

	public function test_get_settings_card_eligible_flag(): void {
		// Enable Cash on Delivery gateway for the purpose of this test.
		$cod_gateway          = WC()->payment_gateways()->payment_gateways()['cod'];
		$cod_gateway->enabled = 'yes';

		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => 'usd',
			]
		);

		$response = $this->controller->get_settings();

		$this->assertArrayHasKey( 'is_card_present_eligible', $response->get_data() );
		$this->assertTrue( $response->get_data()['is_card_present_eligible'] );

		// Disable Cash on Delivery gateway.
		$cod_gateway->enabled = 'no';
	}

	public function test_get_settings_domestic_currency(): void {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn(
			[
				'currency_code' => $this->domestic_currency,
			]
		);
		$this->mock_wcpay_account
			->expects( $this->never() )
			->method( 'get_account_default_currency' );

		$response = $this->controller->get_settings();

		$this->assertArrayHasKey( 'account_domestic_currency', $response->get_data() );
		$this->assertSame( $this->domestic_currency, $response->get_data()['account_domestic_currency'] );
	}

	public function test_get_settings_domestic_currency_fallbacks_to_default_currency(): void {
		$this->mock_localization_service->method( 'get_country_locale_data' )->willReturn( [] );
		$this->mock_wcpay_account
			->expects( $this->once() )
			->method( 'get_account_default_currency' )
			->willReturn( $this->domestic_currency );
		$response = $this->controller->get_settings();

		$this->assertArrayHasKey( 'account_domestic_currency', $response->get_data() );
		$this->assertSame( $this->domestic_currency, $response->get_data()['account_domestic_currency'] );
	}

	public function test_get_settings_is_woopay_enabled_returns_true(): void {
		$current_platform_checkout = $this->gateway->get_option( 'platform_checkout' );

		$this->gateway->update_option( 'platform_checkout', 'yes' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );

		$response = $this->controller->get_settings();

		$this->assertArrayHasKey( 'is_woopay_enabled', $response->get_data() );
		$this->assertTrue( $response->get_data()['is_woopay_enabled'] );
		$this->gateway->update_option( 'platform_checkout', $current_platform_checkout );
	}

	public function test_get_settings_is_woopay_enabled_returns_false_if_it_is_not_eligible(): void {
		$current_platform_checkout = $this->gateway->get_option( 'platform_checkout' );

		$this->gateway->update_option( 'platform_checkout', 'yes' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => false ] );

		$response = $this->controller->get_settings();

		$this->assertArrayHasKey( 'is_woopay_enabled', $response->get_data() );
		$this->assertFalse( $response->get_data()['is_woopay_enabled'] );
		$this->gateway->update_option( 'platform_checkout', $current_platform_checkout );
	}

	public function test_get_settings_returns_express_checkout_in_payment_methods_enabled_true(): void {
		$this->gateway->update_option( 'express_checkout_in_payment_methods', 'yes' );

		$response = $this->controller->get_settings();

		$this->assertTrue( $response->get_data()['is_express_checkout_in_payment_methods_enabled'] );
	}

	public function test_get_settings_returns_express_checkout_in_payment_methods_enabled_false(): void {
		$this->gateway->update_option( 'express_checkout_in_payment_methods', 'no' );

		$response = $this->controller->get_settings();

		$this->assertFalse( $response->get_data()['is_express_checkout_in_payment_methods_enabled'] );
	}

	public function test_get_settings_returns_express_checkout_in_payment_methods_enabled_false_by_default(): void {
		$this->gateway->update_option( 'express_checkout_in_payment_methods', '' );

		$response = $this->controller->get_settings();

		$this->assertFalse( $response->get_data()['is_express_checkout_in_payment_methods_enabled'] );
	}

	/**
	 * Tests account business support address validator
	 *
	 * @dataProvider account_business_support_address_validation_provider
	 */
	public function test_validate_business_support_address( $value, $request, $param, $expected ) {
		$return = $this->controller->validate_business_support_address( $value, $request, $param );
		$this->assertEquals( $return, $expected );
	}

	/**
	 * Provider for test_validate_business_support_address.
	 * @return array[] test method params.
	 */
	public function account_business_support_address_validation_provider() {
		$request = new WP_REST_Request();
		return [
			[
				[
					'city'    => 'test city',
					'country' => Country_Code::UNITED_STATES,
				],
				$request,
				'account_business_support_address',
				true,
			],
			[
				[
					'invalid_param' => 'value',
				],
				$request,
				'account_business_support_address',
				new WP_Error( 'rest_invalid_pattern', 'Error: Invalid address format!' ),
			],
		];
	}

	/**
	 * Tests account business support email validator
	 *
	 * @dataProvider account_business_support_email_validation_provider
	 */
	public function test_validate_business_support_email( $value, $request, $param, $expected ) {
		$return = $this->controller->validate_business_support_email_address( $value, $request, $param );
		$this->assertEquals( $return, $expected );
	}

	/**
	 * Provider for test_validate_business_support_email.
	 * @return array[] test method params.
	 */
	public function account_business_support_email_validation_provider() {
		$request = new WP_REST_Request();
		return [
			[
				'test@test.com',
				$request,
				'account_business_support_email',
				true,
			],
			[
				'', // Empty value should trigger error.
				$request,
				'account_business_support_email',
				true,
			],
			[
				'test@test',
				$request,
				'account_business_support_email',
				new WP_Error( 'rest_invalid_pattern', 'Error: Invalid email address: test@test' ),
			],
		];
	}

	/**
	 * Tests account business support phone validator
	 *
	 * @dataProvider account_business_support_phone_validation_provider
	 */
	public function test_validate_business_support_phone( $value, $request, $param, $expected ) {
		$return = $this->controller->validate_business_support_phone( $value, $request, $param );
		$this->assertEquals( $return, $expected );
	}

	/**
	 * Provider for test_validate_business_support_phone.
	 * @return array[] test method params.
	 */
	public function account_business_support_phone_validation_provider() {
		$request = new WP_REST_Request();
		return [
			[
				'123-123456',
				$request,
				'account_business_support_phone',
				true,
			],
			[
				'', // Empty value should be allowed.
				$request,
				'account_business_support_phone',
				true,
			],
			[
				'123test',
				$request,
				'account_business_support_phone',
				new WP_Error( 'rest_invalid_pattern', 'Error: Invalid phone number: 123test' ),
			],
		];
	}

	/**
	 * Tests account communications email validator
	 *
	 * @dataProvider account_communications_email_validation_provider
	 */
	public function test_validate_account_communications_email( $value, $request, $param, $expected ) {
		$return = $this->controller->validate_account_communications_email( $value, $request, $param );
		$this->assertEquals( $return, $expected );
	}

	/**
	 * Provider for test_validate_account_communications_email.
	 * @return array[] test method params.
	 */
	public function account_communications_email_validation_provider() {
		$request = new WP_REST_Request();
		return [
			[
				'test@test.com',
				$request,
				'account_communications_email',
				true,
			],
			[
				'', // Empty value should trigger error.
				$request,
				'account_communications_email',
				new WP_Error( 'rest_invalid_pattern', 'Error: Communications email is required.' ),
			],
			[
				'invalid-email',
				$request,
				'account_communications_email',
				new WP_Error( 'rest_invalid_pattern', 'Error: Invalid email address: invalid-email' ),
			],
		];
	}

	public function test_get_settings_returns_account_communications_email() {
		$test_email = 'test@example.com';
		$this->mock_wcpay_account
			->method( 'is_stripe_connected' )
			->willReturn( true );
		$this->mock_wcpay_account
			->method( 'get_communications_email' )
			->willReturn( $test_email );

		$response = $this->controller->get_settings();

		$this->assertEquals( $test_email, $response->get_data()['account_communications_email'] );
	}

	public function test_update_is_payment_request_enabled_updates_google_pay_and_apple_pay() {
		$google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$google_pay_gateway->expects( $this->once() )->method( 'enable' );

		$apple_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$apple_pay_gateway->expects( $this->once() )->method( 'enable' );

		$this->set_payment_gateway_map(
			[
				'google_pay' => $google_pay_gateway,
				'apple_pay'  => $apple_pay_gateway,
			]
		);

		$request = new WP_REST_Request();
		$request->set_param( 'is_payment_request_enabled', true );

		$this->controller->update_settings( $request );
	}

	public function test_update_is_payment_request_disabled_updates_google_pay_and_apple_pay() {
		$google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$google_pay_gateway->expects( $this->once() )->method( 'disable' );

		$apple_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$apple_pay_gateway->expects( $this->once() )->method( 'disable' );

		$this->set_payment_gateway_map(
			[
				'google_pay' => $google_pay_gateway,
				'apple_pay'  => $apple_pay_gateway,
			]
		);

		$request = new WP_REST_Request();
		$request->set_param( 'is_payment_request_enabled', false );

		$this->controller->update_settings( $request );
	}

	public function test_get_is_payment_request_enabled_reads_from_google_pay() {
		$google_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$google_pay_gateway->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$this->set_payment_gateway_map( [ 'google_pay' => $google_pay_gateway ] );

		$request  = new WP_REST_Request();
		$response = $this->controller->get_settings( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['is_payment_request_enabled'] );
	}

	public function test_get_is_payment_request_enabled_falls_back_to_apple_pay() {
		$apple_pay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$apple_pay_gateway->expects( $this->once() )
			->method( 'is_enabled' )
			->willReturn( true );

		$this->set_payment_gateway_map( [ 'apple_pay' => $apple_pay_gateway ] );

		$request  = new WP_REST_Request();
		$response = $this->controller->get_settings( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['is_payment_request_enabled'] );
	}

	public function test_get_is_payment_request_enabled_returns_false_when_both_unavailable() {
		$this->set_payment_gateway_map( [] );

		$request  = new WP_REST_Request();
		$response = $this->controller->get_settings( $request );
		$data     = $response->get_data();

		$this->assertFalse( $data['is_payment_request_enabled'] );
	}

	/**
	 * @dataProvider provider_wrong_typed_params
	 */
	public function test_update_settings_rejects_wrong_typed_param( string $param, $value ) {
		$request = new WP_REST_Request( 'POST', self::$settings_route );
		$request->set_param( $param, $value );

		$response = rest_do_request( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertArrayHasKey( $param, $response->get_data()['data']['params'] );
	}

	public function provider_wrong_typed_params(): array {
		return [
			'support email as array'        => [ 'account_business_support_email', [ 'test@test.com' ] ],
			'support phone as array'        => [ 'account_business_support_phone', [ '123-123456' ] ],
			'communications email as array' => [ 'account_communications_email', [ 'test@test.com' ] ],
			'support address as string'     => [ 'account_business_support_address', 'not an object' ],
		];
	}

	/**
	 * @dataProvider provider_manual_capture_stripe_billing_conflict
	 */
	public function test_update_settings_rejects_manual_capture_and_stripe_billing_conflict(
		string $stored_manual_capture,
		string $stored_stripe_billing,
		array $params
	): void {
		$this->gateway->update_option( 'manual_capture', $stored_manual_capture );
		update_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME, $stored_stripe_billing );
		$this->gateway->update_option( 'enable_logging', 'no' );

		$request = new WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$request->set_param( 'is_debug_log_enabled', true );

		$response = $this->controller->update_settings( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'wcpay_manual_capture_stripe_billing_conflict', $response->get_error_code() );
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertSame( 'no', $this->gateway->get_option( 'enable_logging' ) );
		$this->assertSame( $stored_manual_capture, $this->gateway->get_option( 'manual_capture' ) );
		$this->assertSame( $stored_stripe_billing, get_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME ) );
	}

	public function provider_manual_capture_stripe_billing_conflict(): array {
		return [
			'enable manual capture while stripe billing is on' => [ 'no', '1', [ 'is_manual_capture_enabled' => true ] ],
			'enable stripe billing while manual capture is on' => [ 'yes', '0', [ 'is_stripe_billing_enabled' => true ] ],
			'enable both together' => [
				'no',
				'0',
				[
					'is_manual_capture_enabled' => true,
					'is_stripe_billing_enabled' => true,
				],
			],
		];
	}

	/**
	 * @dataProvider provider_legacy_both_on_saves
	 */
	public function test_update_settings_allows_save_when_manual_capture_and_stripe_billing_are_already_both_on(
		array $params,
		string $expected_manual_capture,
		string $expected_stripe_billing
	): void {
		$this->gateway->update_option( 'manual_capture', 'yes' );
		update_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME, '1' );
		$this->gateway->update_option( 'enable_logging', 'no' );

		$request = new WP_REST_Request();
		$request->set_param( 'is_debug_log_enabled', true );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'yes', $this->gateway->get_option( 'enable_logging' ) );
		$this->assertSame( $expected_manual_capture, $this->gateway->get_option( 'manual_capture' ) );
		$this->assertSame( $expected_stripe_billing, get_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME ) );
	}

	public function provider_legacy_both_on_saves(): array {
		return [
			'unrelated setting only'  => [ [], 'yes', '1' ],
			'classic sends both true' => [
				[
					'is_manual_capture_enabled' => true,
					'is_stripe_billing_enabled' => true,
				],
				'yes',
				'1',
			],
			'turn off stripe billing' => [
				[
					'is_manual_capture_enabled' => true,
					'is_stripe_billing_enabled' => false,
				],
				'yes',
				'0',
			],
			'turn off manual capture' => [
				[
					'is_manual_capture_enabled' => false,
					'is_stripe_billing_enabled' => true,
				],
				'no',
				'1',
			],
		];
	}

	public function test_update_settings_disabling_manual_capture_allows_enabling_immediate_capture_method(): void {
		$this->use_local_card_gateway();
		$this->gateway->update_option( 'manual_capture', 'yes' );
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );
		$this->mock_wcpay_request( Request_Account_Capability::class, 1, null, [ 'status' => 'pending' ] );

		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', false );
		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'no', $this->gateway->get_option( 'manual_capture' ) );
		$this->assertSame( [ 'card', 'ideal' ], $this->gateway->get_upe_enabled_payment_method_ids() );
	}

	public function test_update_settings_manual_capture_only_strips_incompatible_payment_methods(): void {
		$this->use_local_card_gateway();
		$this->gateway->update_option( 'manual_capture', 'no' );
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );

		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', true );

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'yes', $this->gateway->get_option( 'manual_capture' ) );
		$this->assertSame( [ 'card' ], $this->gateway->get_upe_enabled_payment_method_ids() );
	}

	public function test_update_settings_manual_capture_only_keeps_card_when_account_fees_lookup_fails(): void {
		$this->use_local_card_gateway();
		$this->gateway->update_option( 'manual_capture', 'no' );
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );
		add_filter( 'wcpay_upe_available_payment_methods', '__return_empty_array', PHP_INT_MAX );

		try {
			$this->assertSame( [], $this->gateway->get_upe_available_payment_methods() );

			$request = new WP_REST_Request();
			$request->set_param( 'is_manual_capture_enabled', true );

			$response = $this->controller->update_settings( $request );

			$this->assertNotWPError( $response );
			$this->assertSame( 'yes', $this->gateway->get_option( 'manual_capture' ) );
			$this->assertSame( [ 'card' ], $this->gateway->get_upe_enabled_payment_method_ids() );
		} finally {
			remove_filter( 'wcpay_upe_available_payment_methods', '__return_empty_array', PHP_INT_MAX );
		}
	}

	public function test_update_settings_failed_basic_preset_save_leaves_manual_capture_off_and_stripe_billing_on(): void {
		update_option( 'current_protection_level', 'advanced' );
		$this->gateway->update_option( 'manual_capture', 'no' );
		update_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME, '1' );
		$this->mock_api_client->expects( $this->once() )
			->method( 'save_fraud_ruleset' )
			->willThrowException( new API_Exception( 'Service unavailable', 'server_error', 503 ) );

		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', true );
		$request->set_param( 'is_stripe_billing_enabled', false );
		$request->set_param( 'current_protection_level', 'basic' );

		$response = $this->controller->update_settings( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'wcpay_fraud_ruleset_save_failed', $response->get_error_code() );
		$this->assertSame( 'Unable to save fraud protection settings. Please try again.', $response->get_error_message() );
		$this->assertSame( [ 'status' => 503 ], $response->get_error_data() );
		$this->assertSame( 'no', $this->gateway->get_option( 'manual_capture' ) );
		$this->assertSame( '1', get_option( WC_Payments_Features::STRIPE_BILLING_FLAG_NAME ) );
		$this->assertSame( 'advanced', get_option( 'current_protection_level' ) );
	}

	public function test_update_settings_enabled_methods_only_filters_incompatible_when_manual_capture_is_stored_on(): void {
		$this->use_local_card_gateway();
		$this->gateway->update_option( 'manual_capture', 'yes' );
		$this->gateway->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );

		$request = new WP_REST_Request();
		$request->set_param( 'enabled_payment_method_ids', [ Payment_Method::CARD, Payment_Method::IDEAL ] );

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( [ 'card' ], $this->gateway->get_upe_enabled_payment_method_ids() );
	}

	/**
	 * @dataProvider provider_invalid_partial_fraud_updates
	 */
	public function test_update_settings_rejects_invalid_fraud_protection_updates_before_writing(
		string $stored_level,
		array $params,
		string $expected_code,
		?string $expected_message = null
	): void {
		update_option( 'current_protection_level', $stored_level );
		set_transient( 'wcpay_fraud_protection_settings', [], DAY_IN_SECONDS );
		$this->gateway->update_option( 'manual_capture', 'no' );
		$this->mock_api_client->expects( $this->never() )->method( 'save_fraud_ruleset' );

		$request = new WP_REST_Request();
		$request->set_param( 'is_manual_capture_enabled', true );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = $this->controller->update_settings( $request );

		$this->assertWPError( $response );
		$this->assertSame( $expected_code, $response->get_error_code() );
		if ( null !== $expected_message ) {
			$this->assertSame( $expected_message, $response->get_error_message() );
		}
		$this->assertSame( 400, $response->get_error_data()['status'] );
		$this->assertSame( 'no', $this->gateway->get_option( 'manual_capture' ) );
		$this->assertSame( $stored_level, get_option( 'current_protection_level' ) );
	}

	public function provider_invalid_partial_fraud_updates(): array {
		$valid_rule = WCPay\Fraud_Prevention\Fraud_Risk_Tools::get_standard_protection_settings();

		return [
			'invalid protection level'       => [ 'basic', [ 'current_protection_level' => 'bogus' ], 'rest_invalid_param' ],
			'rule-only save under basic'     => [ 'basic', [ 'advanced_fraud_protection_settings' => $valid_rule ], 'wcpay_invalid_fraud_protection_update' ],
			'level-only switch to advanced'  => [
				'basic',
				[ 'current_protection_level' => 'advanced' ],
				'wcpay_invalid_fraud_ruleset',
				'At least one risk filter needs to be enabled for advanced protection.',
			],
			'advanced with error string'     => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => 'error',
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'advanced with empty ruleset'    => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [],
				],
				'wcpay_invalid_fraud_ruleset',
				'At least one risk filter needs to be enabled for advanced protection.',
			],
			'malformed non-array rule'       => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [ 'not-an-array' ],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'malformed non-array checklist'  => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						[
							'key'     => 'purchase_price_threshold',
							'outcome' => 'block',
							'check'   => [
								'operator' => 'or',
								'checks'   => 'not-an-array',
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'malformed non-array subcheck'   => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						[
							'key'     => 'purchase_price_threshold',
							'outcome' => 'block',
							'check'   => [
								'operator' => 'or',
								'checks'   => [ 'not-a-check' ],
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'malformed non-string rule key'  => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						[
							'key'     => [ 'invalid' ],
							'outcome' => 'block',
							'check'   => [
								'key'      => 'avs_mismatch',
								'operator' => 'equals',
								'value'    => true,
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'malformed non-string check key' => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						[
							'key'     => 'avs_verification',
							'outcome' => 'block',
							'check'   => [
								'key'      => [ 'invalid' ],
								'operator' => 'equals',
								'value'    => true,
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'single check with extra checks' => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						[
							'key'     => 'avs_verification',
							'outcome' => 'block',
							'check'   => [
								'key'      => 'avs_mismatch',
								'operator' => 'equals',
								'value'    => true,
								'checks'   => 'not-an-array',
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'associative ruleset object'     => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						'rule_a' => [
							'key'     => 'avs_verification',
							'outcome' => 'block',
							'check'   => [
								'key'      => 'avs_mismatch',
								'operator' => 'equals',
								'value'    => true,
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
			'associative checklist object'   => [
				'basic',
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => [
						[
							'key'     => 'purchase_price_threshold',
							'outcome' => 'block',
							'check'   => [
								'operator' => 'or',
								'checks'   => [
									'first' => [
										'key'      => 'order_total',
										'operator' => 'less_than',
										'value'    => '100|usd',
									],
								],
							],
						],
					],
				],
				'wcpay_invalid_fraud_ruleset',
			],
		];
	}

	public function test_update_settings_saves_partial_fraud_protection_updates(): void {
		$valid_rule = WCPay\Fraud_Prevention\Fraud_Risk_Tools::get_standard_protection_settings();
		update_option( 'current_protection_level', 'advanced' );
		set_transient( 'wcpay_fraud_protection_settings', [], DAY_IN_SECONDS );
		$this->mock_api_client->expects( $this->exactly( 2 ) )
			->method( 'save_fraud_ruleset' )
			->withConsecutive( [ $valid_rule ], [ [] ] );

		// Rule-only update under advanced saves the new ruleset.
		$rules_request = new WP_REST_Request();
		$rules_request->set_param( 'advanced_fraud_protection_settings', $valid_rule );
		$rules_response = $this->controller->update_settings( $rules_request );
		$this->assertNotWPError( $rules_response );
		$this->assertSame( 'advanced', get_option( 'current_protection_level' ) );
		$this->assertSame( $valid_rule, get_transient( 'wcpay_fraud_protection_settings' ) );

		// Level-only switch from advanced to basic saves the basic preset.
		$basic_request = new WP_REST_Request();
		$basic_request->set_param( 'current_protection_level', 'basic' );
		$basic_response = $this->controller->update_settings( $basic_request );
		$this->assertNotWPError( $basic_response );
		$this->assertSame( 'basic', get_option( 'current_protection_level' ) );
		$this->assertSame( [], get_transient( 'wcpay_fraud_protection_settings' ) );
	}

	public function test_update_settings_allows_level_only_switch_to_advanced_when_stored_rules_exist(): void {
		$stored_rules = WCPay\Fraud_Prevention\Fraud_Risk_Tools::get_standard_protection_settings();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		update_option( 'current_protection_level', 'standard' );
		set_transient( 'wcpay_fraud_protection_settings', $stored_rules, DAY_IN_SECONDS );
		$this->mock_api_client->expects( $this->once() )
			->method( 'save_fraud_ruleset' )
			->with( $stored_rules );

		$request = new WP_REST_Request();
		$request->set_param( 'current_protection_level', 'advanced' );

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'advanced', get_option( 'current_protection_level' ) );
		$this->assertSame( $stored_rules, get_transient( 'wcpay_fraud_protection_settings' ) );
	}

	/**
	 * @dataProvider provider_unchanged_fraud_protection_skips
	 */
	public function test_update_settings_skips_unchanged_fraud_protection_save(
		string $stored_level,
		$stored_rules,
		array $params
	): void {
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		update_option( 'current_protection_level', $stored_level );
		if ( null === $stored_rules ) {
			delete_transient( 'wcpay_fraud_protection_settings' );
		} else {
			set_transient( 'wcpay_fraud_protection_settings', $stored_rules, DAY_IN_SECONDS );
		}
		$this->gateway->update_option( 'enable_logging', 'no' );
		$this->mock_api_client->expects( $this->never() )->method( 'save_fraud_ruleset' );

		$request = new WP_REST_Request();
		$request->set_param( 'is_debug_log_enabled', true );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'yes', $this->gateway->get_option( 'enable_logging' ) );
		$this->assertSame( $stored_level, get_option( 'current_protection_level' ) );
	}

	public function provider_unchanged_fraud_protection_skips(): array {
		$standard_rules = WCPay\Fraud_Prevention\Fraud_Risk_Tools::get_standard_protection_settings();

		return [
			'classic echoes error on advanced after recovery' => [
				'advanced',
				$standard_rules,
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => 'error',
				],
			],
			'classic echoes error fallback basic on advanced' => [
				'advanced',
				null,
				[
					'current_protection_level'           => 'basic',
					'advanced_fraud_protection_settings' => 'error',
				],
			],
			'partial save omits rules on unchanged basic' => [
				'basic',
				[],
				[
					'current_protection_level' => 'basic',
				],
			],
			'classic full save posts unchanged basic preset' => [
				'basic',
				[],
				[
					'current_protection_level'           => 'basic',
					'advanced_fraud_protection_settings' => [],
				],
			],
			'classic full save posts unchanged standard preset' => [
				'standard',
				$standard_rules,
				[
					'current_protection_level'           => 'standard',
					'advanced_fraud_protection_settings' => $standard_rules,
				],
			],
			'partial save omits rules on unchanged advanced' => [
				'advanced',
				$standard_rules,
				[
					'current_protection_level' => 'advanced',
				],
			],
			'classic full save posts unchanged advanced rules' => [
				'advanced',
				$standard_rules,
				[
					'current_protection_level'           => 'advanced',
					'advanced_fraud_protection_settings' => $standard_rules,
				],
			],
		];
	}

	public function test_update_settings_resends_standard_preset_when_cached_ruleset_is_outdated(): void {
		$current_standard_rules = WCPay\Fraud_Prevention\Fraud_Risk_Tools::get_standard_protection_settings();
		$this->mock_wcpay_account->method( 'is_stripe_connected' )->willReturn( true );
		update_option( 'current_protection_level', 'standard' );
		set_transient( 'wcpay_fraud_protection_settings', [], DAY_IN_SECONDS );
		$this->mock_api_client->expects( $this->once() )
			->method( 'save_fraud_ruleset' )
			->with( $current_standard_rules );

		$request = new WP_REST_Request();
		$request->set_param( 'current_protection_level', 'standard' );
		$request->set_param( 'advanced_fraud_protection_settings', [] );

		$response = $this->controller->update_settings( $request );

		$this->assertNotWPError( $response );
		$this->assertSame( 'standard', get_option( 'current_protection_level' ) );
		$this->assertSame( $current_standard_rules, get_transient( 'wcpay_fraud_protection_settings' ) );
	}

	public function test_update_settings_invalid_level_does_not_load_default_rules(): void {
		$mock_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$mock_gateway->method( 'get_option' )
			->willReturnCallback(
				function ( string $key ) {
					$this->assertNotSame( 'current_protection_level', $key, 'Invalid level should fail before reading current_protection_level.' );
					return 'no';
				}
			);
		$controller = new WC_REST_Payments_Settings_Controller( $this->mock_api_client, $mock_gateway, $this->mock_wcpay_account, $this->mock_pm_promotions_service );
		$this->mock_api_client->expects( $this->never() )->method( 'save_fraud_ruleset' );

		$request = new WP_REST_Request();
		$request->set_param( 'current_protection_level', 'bogus' );

		$response = $controller->update_settings( $request );

		$this->assertWPError( $response );
		$this->assertSame( 'rest_invalid_param', $response->get_error_code() );
	}
}
