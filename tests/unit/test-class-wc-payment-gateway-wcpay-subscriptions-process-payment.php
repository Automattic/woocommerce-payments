<?php
/**
 * Class WC_Payment_Gateway_WCPay_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_And_Confirm_Setup_Intention;
use WCPay\Core\Server\Request\Create_Setup_Intention;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Method;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Exceptions\API_Exception;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\Session_Rate_Limiter;

/**
 * WC_Payment_Gateway_WCPay unit tests.
 */
class WC_Payment_Gateway_WCPay_Subscriptions_Process_Payment_Test extends WCPAY_UnitTestCase {
	const USER_ID           = 1;
	const CUSTOMER_ID       = 'cus_mock';
	const PAYMENT_METHOD_ID = 'pm_mock';
	const CHARGE_ID         = 'ch_mock';
	const SETUP_INTENT_ID   = 'si_mock';
	const PAYMENT_INTENT_ID = 'pi_mock';
	const TOKEN_REQUEST_KEY = 'wc-' . WC_Payment_Gateway_WCPay::GATEWAY_ID . '-payment-token';
	const SUBSCRIPTION_ID   = 123;

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay_Subscriptions_Compat
	 */
	private $mock_wcpay_gateway;

	/**
	 * Mock WC_Payments_Customer_Service.
	 *
	 * @var WC_Payments_Customer_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock WC_Payments_Token_Service.
	 *
	 * @var WC_Payments_Token_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_token_service;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Action_Scheduler_Service.
	 *
	 * @var WC_Payments_Action_Scheduler_Service|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_action_scheduler_service;

	/**
	 * Mock Session_Rate_Limiter.
	 *
	 * @var Session_Rate_Limiter|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_rate_limiter;

	/**
	 * WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service
	 */
	private $order_service;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_wcpay_account;

	/**
	 * Setup intent to be used during tests.
	 *
	 * @var WC_Payments_API_Setup_Intention
	 */
	private $setup_intent;

	/**
	 * Payment intent to be used during tests.
	 *
	 * @var WC_Payments_API_Payment_Intention
	 */
	private $payment_intent;

	/**
	 * Token to be used during the tests.
	 *
	 * @var WC_Payment_Token
	 */
	private $token;

	/**
	 * WooCommerce notices before the subscription payment request.
	 *
	 * @var array|null
	 */
	private $original_notices;

	public function set_up() {
		parent::set_up();

		$this->original_notices = WC()->session->get( 'wc_notices' );
		WC()->session->set( 'wc_notices', null );

		wp_set_current_user( self::USER_ID );
		$this->payment_intent = WC_Helper_Intention::create_intention();
		$this->setup_intent   = WC_Helper_Intention::create_setup_intention(
			[
				'id'             => self::SETUP_INTENT_ID,
				'status'         => Intent_Status::SUCCEEDED,
				'client_secret'  => 'test_client_secret',
				'next_action'    => [],
				'payment_method' => self::PAYMENT_METHOD_ID,
			]
		);

		$this->mock_api_client = $this->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_account
			->method( 'get_account_default_currency' )
			->willReturn( 'usd' );

		$this->mock_customer_service = $this->getMockBuilder( 'WC_Payments_Customer_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_token_service = $this->getMockBuilder( 'WC_Payments_Token_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_action_scheduler_service = $this->getMockBuilder( 'WC_Payments_Action_Scheduler_Service' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_rate_limiter = $this->createMock( Session_Rate_Limiter::class );

		$this->order_service = new WC_Payments_Order_Service( $this->mock_api_client );

		$mock_dpps           = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$mock_payment_method = $this->createMock( UPE_Payment_Method::class );
		$mock_payment_method->method( 'is_reusable' )->willReturn( true );
		// The gateway derives its ID from the payment method, so the card gateway needs a card one.
		$mock_payment_method->method( 'get_id' )->willReturn( Payment_Method::CARD );

		$this->mock_wcpay_gateway = $this->getMockBuilder( '\WC_Payment_Gateway_WCPay' )
			->setConstructorArgs(
				[
					$this->mock_api_client,
					$this->mock_wcpay_account,
					$this->mock_customer_service,
					$this->mock_token_service,
					$this->mock_action_scheduler_service,
					$mock_payment_method,
					[ 'card' => $mock_payment_method ],
					$this->order_service,
					$mock_dpps,
					$this->createMock( WC_Payments_Localization_Service::class ),
					$this->createMock( WC_Payments_Fraud_Service::class ),
					$this->createMock( Duplicates_Detection_Service::class ),
					$this->mock_rate_limiter,
				]
			)
			->setMethods(
				[
					'get_return_url',
					'get_level3_data_from_order', // To avoid needing to mock the order items.
					'get_metadata_from_order',
				]
			)
			->getMock();

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_customer_id_by_user_id' )
			->with( get_current_user_id() )
			->willReturn( self::CUSTOMER_ID );

		$this->mock_customer_service
			->expects( $this->any() )
			->method( 'update_customer_for_user' )
			->willReturn( self::CUSTOMER_ID );

		$this->token = WC_Helper_Token::create_token( self::PAYMENT_METHOD_ID, self::USER_ID );

		$_POST = [
			'wcpay-payment-method' => self::PAYMENT_METHOD_ID,
			'payment_method'       => WC_Payment_Gateway_WCPay::GATEWAY_ID,
		];

		// Give both checkout cases metadata that must reach the payment request.
		$this->mock_wcpay_gateway->expects( $this->any() )
			->method( 'get_metadata_from_order' )
			->willReturn( [ 'subscription_checkout' => 'renewable_card' ] );
	}

	public function tear_down() {
		WC()->session->set( 'wc_notices', $this->original_notices );
		$_GET     = [];
		$_POST    = [];
		$_REQUEST = [];
		WC_Subscriptions::set_wcs_get_subscriptions_for_order( null );
		WC_Subscriptions::set_wcs_is_subscription( null );
		WC_Subscriptions::set_wcs_get_subscription( null );
		WC_Subscriptions::wcs_cart_contains_renewal( null );
		remove_all_filters( 'wcpay_refuse_subscription_payment_in_another_currency' );
		parent::tear_down();
	}

	public function test_new_card_subscription() {
		$order        = WC_Helper_Order::create_order( self::USER_ID );
		$subscription = new WC_Subscription();
		$subscription->set_parent( $order );
		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_wcs_get_subscriptions_for_order( [ $subscription ] );
		$this->mock_token_service->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( 'pm_mock', $order->get_user() )
			->willReturn( $this->token );

		$intent = [
			'id'             => self::PAYMENT_INTENT_ID,
			'amount'         => 5000,
			'currency'       => 'usd',
			'status'         => Intent_Status::SUCCEEDED,
			'customer'       => self::CUSTOMER_ID,
			'payment_method' => self::PAYMENT_METHOD_ID,
			'client_secret'  => 'cs_mock',
			'created'        => 1653073538,
			'metadata'       => [ 'order_key' => $order->get_order_key() ],
			'charges'        => [
				'total_count' => 1,
				'data'        => [
					[
						'id'                     => self::CHARGE_ID,
						'created'                => 1653073538,
						'amount'                 => 5000,
						'amount_captured'        => 5000,
						'application_fee_amount' => 0,
						'currency'               => 'usd',
						'status'                 => Intent_Status::SUCCEEDED,
						'captured'               => true,
						'paid'                   => true,
						'payment_intent'         => self::PAYMENT_INTENT_ID,
						'payment_method_details' => [
							'type' => Payment_Method::CARD,
							'card' => [
								'brand' => 'visa',
								'last4' => '4242',
							],
						],
					],
				],
			],
		];
		$sent   = [];
		/** @var WC_Payments_Http&\PHPUnit\Framework\MockObject\MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->expects( $this->once() )->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( $intent, &$sent ) {
				$sent[] = [ $request['method'], wp_parse_url( $request['url'], PHP_URL_PATH ), json_decode( $body, true ) ];
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( $intent ),
				];
			}
		);
		$api_client = new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() );
		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name ) use ( $api_client, $http ) {
				return Create_And_Confirm_Intention::class === $class_name ? new Create_And_Confirm_Intention( $api_client, $http ) : $request;
			},
			10,
			2
		);

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertCount( 1, $sent );
		[ $method, $path, $payment ] = $sent[0];
		$this->assertSame( 'POST', $method );
		$this->assertStringEndsWith( '/wcpay/intentions', $path );
		$this->assertSame( 5000, $payment['amount'] );
		$this->assertSame( 'usd', $payment['currency'] );
		$this->assertSame( 'cus_mock', $payment['customer'] );
		$this->assertSame( 'pm_mock', $payment['payment_method'] );
		$this->assertSame( 'automatic', $payment['capture_method'] );
		$this->assertSame( 'off_session', $payment['setup_future_usage'] ?? null );
		$this->assertArrayNotHasKey( 'off_session', $payment );
		$this->assertContains( $payment['cvc_confirmation'] ?? null, [ null, '' ] );
		$this->assertSame( 'renewable_card', $payment['metadata']['subscription_checkout'] ?? null );

		$stored_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'processing', $stored_order->get_status() );
		$this->assertSame( 'pi_mock', $stored_order->get_transaction_id() );
		$this->assertSame( 'ch_mock', $stored_order->get_meta( '_charge_id', true ) );
		$this->assertSame( [ $this->token->get_id() ], $stored_order->get_payment_tokens() );
		$this->assertSame( [ $this->token->get_id() ], $subscription->get_payment_tokens() );
	}

	public function test_new_card_zero_dollar_subscription() {
		$order         = WC_Helper_Order::create_order( self::USER_ID, 0 );
		$subscriptions = [ new WC_Subscription() ];
		$subscriptions[0]->set_parent( $order );

		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_wcs_get_subscriptions_for_order( $subscriptions );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( self::CUSTOMER_ID );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( self::PAYMENT_METHOD_ID );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $this->setup_intent );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( self::PAYMENT_METHOD_ID, $order->get_user() )
			->willReturn( $this->token );

		$order_id               = $order->get_id();
		$token_id               = $this->token->get_id();
		$statuses_at_attachment = [];
		$capture_attachment     = static function ( $attached_order_id, $attached_token_id ) use ( $order_id, $token_id, &$statuses_at_attachment ) {
			if ( $order_id === $attached_order_id && $token_id === $attached_token_id ) {
				$statuses_at_attachment[] = wc_get_order( $attached_order_id )->get_status();
			}
		};

		$tokens_at_processing = [];
		$capture_tokens       = static function ( $transition_order_id, $processing_order ) use ( $order_id, $subscriptions, &$tokens_at_processing ) {
			if ( $order_id === $transition_order_id ) {
				$tokens_at_processing[] = [
					'order'        => $processing_order->get_payment_tokens(),
					'subscription' => $subscriptions[0]->get_payment_tokens(),
				];
			}
		};

		add_action( 'woocommerce_payment_token_added_to_order', $capture_attachment, 0, 2 );
		add_action( 'woocommerce_order_status_pending_to_processing', $capture_tokens, 10, 2 );
		try {
			$result = $this->mock_wcpay_gateway->process_payment( $order_id );
		} finally {
			remove_action( 'woocommerce_payment_token_added_to_order', $capture_attachment, 0 );
			remove_action( 'woocommerce_order_status_pending_to_processing', $capture_tokens );
		}

		$result_order = wc_get_order( $order_id );
		$this->assertSame( [ 'pending' ], $statuses_at_attachment, 'The order must still be pending when the payment token is added.' );
		$this->assertSame(
			[
				[
					'order'        => [ $this->token->get_id() ],
					'subscription' => [ $this->token->get_id() ],
				],
			],
			$tokens_at_processing,
			'The payment token must be available to the order and subscription when the order reaches processing.'
		);

		$this->assertEquals( Order_Status::PROCESSING, $result_order->get_status() );
		$this->assertEquals( 'success', $result['result'] );

		// Expect add token to order to be called, so it can be reused in renewals.
		// This is an integration test, different scenarios for add_token_to_order method
		// are tested in WC_Payment_Gateway_WCPay_Subscriptions_Test.
		$orders = array_merge( [ $order ], $subscriptions );
		foreach ( $orders as $order ) {
			$payment_tokens = $order->get_payment_tokens();
			$this->assertEquals( $this->token->get_id(), end( $payment_tokens ) );
		}
	}

	public function test_zero_dollar_subscription_with_confirmation_token() {
		$confirmation_token = 'ctoken_mock';
		$order              = $this->create_zero_total_order();
		$subscriptions      = [ new WC_Subscription() ];
		$subscriptions[0]->set_parent( $order );

		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_wcs_get_subscriptions_for_order( $subscriptions );

		$_POST = [
			'wcpay-confirmation-token' => $confirmation_token,
			'payment_method'           => WC_Payment_Gateway_WCPay::GATEWAY_ID,
		];

		// For ECE confirmation tokens, Create_Setup_Intention is used (unconfirmed).
		// The frontend will confirm the intent with the confirmation token.
		$unconfirmed_setup_intent = WC_Helper_Intention::create_setup_intention(
			[
				'id'                => self::SETUP_INTENT_ID,
				'status'            => Intent_Status::REQUIRES_PAYMENT_METHOD,
				'client_secret'     => 'test_client_secret',
				'next_action'       => [],
				'payment_method_id' => null, // Frontend confirmation will attach the payment method.
			]
		);

		$request = $this->mock_wcpay_request( Create_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( self::CUSTOMER_ID );

		// For ECE, set_payment_method_types is called instead of set_payment_method.
		$request->expects( $this->once() )
			->method( 'set_payment_method_types' );

		$request->expects( $this->once() )
			->method( 'set_metadata' );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $unconfirmed_setup_intent );

		// No token is added at this point - the payment method is unknown until frontend confirmation.
		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result       = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$result_order = wc_get_order( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'ctoken_mock', $result['payment_method'] );
		$redirect_parts = explode( ':', $result['redirect'] );
		$this->assertCount( 5, $redirect_parts );
		[ $action, $order_id, $client_secret, $nonce, $token ] = $redirect_parts;
		$this->assertSame( '#wcpay-confirm-si', $action );
		$this->assertSame( (string) $order->get_id(), $order_id );
		$this->assertSame( 'test_client_secret', $client_secret );
		$this->assertNotSame( '', $nonce );
		$this->assertSame( 'ctoken_mock', $token );
		$this->assertSame( 'pending', $result_order->get_status() );
		$this->assertNull( $result_order->get_date_paid() );
		$this->assertSame( [], $result_order->get_payment_tokens() );
		$this->assertSame( '', WC_Payments::get_order_service()->get_payment_method_id_for_order( $result_order ) );
	}

	public function test_saved_card_subscription() {
		$order         = WC_Helper_Order::create_order( self::USER_ID );
		$subscriptions = [ new WC_Subscription() ];
		$subscriptions[0]->set_parent( $order );

		$_POST = [
			'payment_method'        => WC_Payment_Gateway_WCPay::GATEWAY_ID,
			self::TOKEN_REQUEST_KEY => $this->token->get_id(),
		];

		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_wcs_get_subscriptions_for_order( $subscriptions );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( self::CUSTOMER_ID );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( self::PAYMENT_METHOD_ID );

		$request->expects( $this->once() )
			->method( 'set_cvc_confirmation' )
			->with( null );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( 5000 )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_currency_code' )
			->with( 'usd' )
			->willReturn( $request );

		$request->expects( $this->never() )
			->method( 'setup_future_usage' );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false );

		$request->expects( $this->once() )
			->method( 'set_off_session' )
			->with( false );

		$request->expects( $this->once() )
			->method( 'set_capture_method' )
			->with( false )
			->willReturn( $request );

		$request->expects( $this->once() )
			->method( 'set_metadata' )
			->with( [ 'subscription_checkout' => 'renewable_card' ] );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $this->payment_intent );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result       = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$result_order = wc_get_order( $order->get_id() );

		$this->assertEquals( Order_Status::PROCESSING, $result_order->get_status() );
		$this->assertEquals( 'success', $result['result'] );

		// Expect add token to order to be called, so it can be reused in renewals.
		// This is an integration test, different scenarios for add_token_to_order method
		// are tested in WC_Payment_Gateway_WCPay_Subscriptions_Test.
		$orders = array_merge( [ $order ], $subscriptions );
		foreach ( $orders as $order ) {
			$payment_tokens = $order->get_payment_tokens();
			$this->assertEquals( $this->token->get_id(), end( $payment_tokens ) );
		}
	}

	public function test_renewal_in_its_subscription_currency_is_charged() {
		$order = WC_Helper_Order::create_order( self::USER_ID );
		$order->set_currency( Currency_Code::POUND_STERLING );
		$order->save();
		$subscription = new WC_Subscription();
		$subscription->set_currency( Currency_Code::POUND_STERLING );
		WC_Subscriptions::mock_related_subscription( $order, 'renewal', $subscription );
		$this->mock_wcs_order_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_subscription( '__return_false' );
		$this->expect_charge_in( 'gbp', WC_Helper_Intention::create_intention( [ 'currency' => 'gbp' ] ) );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	/**
	 * Pays with the saved token and expects one intent, in the given currency.
	 *
	 * @param string                 $currency_code The currency code the intent is created in.
	 * @param WC_Payments_API_Intent $intention     The intent the request returns.
	 */
	private function expect_charge_in( string $currency_code, $intention ) {
		$_POST = [
			'payment_method'        => WC_Payment_Gateway_WCPay::GATEWAY_ID,
			self::TOKEN_REQUEST_KEY => $this->token->get_id(),
		];

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->method( 'set_amount' )->willReturn( $request );
		$request->method( 'set_capture_method' )->willReturn( $request );
		$request->expects( $this->once() )
			->method( 'set_currency_code' )
			->with( $currency_code )
			->willReturn( $request );
		$request->method( 'format_response' )->willReturn( $intention );
	}

	/**
	 * Outside WooPay's preflight check, the cart can hold a renewal that has nothing to do with the order being paid,
	 * such as an order paid on the order-pay page.
	 */
	public function test_order_unrelated_to_a_cart_renewal_in_another_currency_is_charged() {
		$order        = WC_Helper_Order::create_order( self::USER_ID );
		$subscription = new WC_Subscription();
		$subscription->set_currency( Currency_Code::POUND_STERLING );
		$this->mock_wcs_order_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_subscription( '__return_false' );
		WC_Subscriptions::wcs_cart_contains_renewal(
			function () {
				return [ 'subscription_renewal' => [ 'subscription_id' => self::SUBSCRIPTION_ID ] ];
			}
		);
		WC_Subscriptions::set_wcs_get_subscription(
			function ( $subscription_id ) use ( $subscription ) {
				return self::SUBSCRIPTION_ID === $subscription_id ? $subscription : false;
			}
		);
		$this->expect_charge_in( 'usd', $this->payment_intent );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_renewal_in_another_currency_is_charged_when_a_filter_allows_it() {
		$order        = WC_Helper_Order::create_order( self::USER_ID );
		$subscription = new WC_Subscription();
		$subscription->set_currency( Currency_Code::POUND_STERLING );
		WC_Subscriptions::mock_related_subscription( $order, 'renewal', $subscription );
		$this->mock_wcs_order_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_subscription( '__return_false' );
		add_filter( 'wcpay_refuse_subscription_payment_in_another_currency', '__return_false' );
		$this->expect_charge_in( 'usd', $this->payment_intent );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_saved_card_zero_dollar_subscription() {
		$order         = WC_Helper_Order::create_order( self::USER_ID, 0 );
		$subscriptions = [ new WC_Subscription() ];
		$subscriptions[0]->set_parent( $order );

		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_wcs_get_subscriptions_for_order( $subscriptions );

		$_POST = [
			'payment_method'        => WC_Payment_Gateway_WCPay::GATEWAY_ID,
			self::TOKEN_REQUEST_KEY => $this->token->get_id(),
		];

		// The card is already saved and there's no payment needed, so no Setup Intent needs to be created.
		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		// We're not saving a new payment method, so we don't need to add the payment method to
		// a user account.
		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result       = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$result_order = wc_get_order( $order->get_id() );

		$this->assertEquals( 'processing', $result_order->get_status() );
		$this->assertEquals( 'success', $result['result'] );

		// We do need to add the payment method to the order so we can charge it when it's time to
		// renew the order or when the free trial is over.
		// This is an integration test, different scenarios for add_token_to_order method
		// are tested in WC_Payment_Gateway_WCPay_Subscriptions_Test.
		$orders = array_merge( [ $order ], $subscriptions );
		foreach ( $orders as $order ) {
			$payment_tokens = $order->get_payment_tokens();
			$this->assertEquals( $this->token->get_id(), end( $payment_tokens ) );
		}
	}

	public function test_card_is_saved_when_updating_subscription_payment_method() {
		$order = $this->create_zero_total_order();

		$_GET = [ 'change_payment_method' => 10 ];

		$this->mock_wcs_order_contains_subscription( false );

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);

		$this->mock_wcs_get_subscriptions_for_order( [] );
		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );

		$request->expects( $this->once() )
			->method( 'set_customer' )
			->with( self::CUSTOMER_ID );

		$request->expects( $this->once() )
			->method( 'set_payment_method' )
			->with( self::PAYMENT_METHOD_ID );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $this->setup_intent );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->with( self::PAYMENT_METHOD_ID, $order->get_user() )
			->willReturn( $this->token );

		$result       = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$result_order = wc_get_order( $order->get_id() );

		// A card change only saves the card: the SetupIntent must not mark the order paid.
		$this->assertSame( 'pending', $result_order->get_status() );
		foreach ( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			$this->assertStringNotContainsString( 'si_mock', $note->content );
		}
		$this->assertEquals( 'success', $result['result'] );
		// Expect add token to order to be called, so it can be reused in renewals.
		// This is an integration test, different scenarios for add_token_to_order method
		// are tested in WC_Payment_Gateway_WCPay_Subscriptions_Test.
		$payment_tokens = $order->get_payment_tokens();
		$this->assertEquals( $this->token->get_id(), end( $payment_tokens ) );
	}

	public function test_card_change_is_not_checked_against_the_subscription_it_resubscribed_from() {
		$subscription = WC_Helper_Order::create_order( self::USER_ID, 0 );
		$_GET         = [ 'change_payment_method' => 10 ];
		$this->mock_wcs_order_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_subscription( '__return_true' );
		// A resubscribe links the new subscription to the old one, which may be in another currency.
		$old_subscription = new WC_Subscription();
		$old_subscription->set_currency( Currency_Code::POUND_STERLING );
		WC_Subscriptions::mock_related_subscription( $subscription, 'resubscribe', $old_subscription );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->method( 'format_response' )->willReturn( $this->setup_intent );
		$this->mock_token_service
			->method( 'add_payment_method_to_user' )
			->willReturn( $this->token );

		$result = $this->mock_wcpay_gateway->process_payment( $subscription->get_id() );

		$this->assertSame( 'success', $result['result'] );
	}

	public function test_card_change_counts_declines_in_the_session_only() {
		$order = $this->create_zero_total_order();

		$_GET = [ 'change_payment_method' => 10 ];

		$this->mock_wcs_order_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);
		$this->mock_wcs_get_subscriptions_for_order( [] );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Your card was declined.', 'card_declined', 402 ) );

		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'is_limited_or_reserve' )
			->with( null );
		$this->mock_rate_limiter
			->expects( $this->once() )
			->method( 'bump' )
			->with( null );

		$this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertSame( [ 'Your card was declined.' ], array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	public function test_card_is_saved_when_updating_subscription_using_saved_payment_method() {
		$order = $this->create_zero_total_order();

		$_POST = [
			'payment_method'        => WC_Payment_Gateway_WCPay::GATEWAY_ID,
			self::TOKEN_REQUEST_KEY => $this->token->get_id(),
		];
		$_GET  = [ 'change_payment_method' => 10 ];

		$this->mock_wcs_order_contains_subscription( false );

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);
		$this->mock_wcs_get_subscriptions_for_order( [] );

		$this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class, 0 );

		$this->mock_token_service
			->expects( $this->never() )
			->method( 'add_payment_method_to_user' );

		$result       = $this->mock_wcpay_gateway->process_payment( $order->get_id() );
		$result_order = wc_get_order( $order->get_id() );

		// A card change saves the card but must not complete the order, so it stays pending.
		$this->assertEquals( 'pending', $result_order->get_status() );
		$this->assertEquals( 'success', $result['result'] );
		// Expect add token to order to be called, so it can be reused in renewals.
		// This is an integration test, different scenarios for add_token_to_order method
		// are tested in WC_Payment_Gateway_WCPay_Subscriptions_Test.
		$payment_tokens = $order->get_payment_tokens();
		$this->assertEquals( $this->token->get_id(), end( $payment_tokens ) );
	}

	public function test_stock_is_not_reduced_when_changing_subscription_payment_method() {
		$product = $this->create_stock_managed_product( 10 );
		$order   = WC_Helper_Order::create_order( self::USER_ID, 0, $product );

		$_GET = [ 'change_payment_method' => 10 ];

		$this->mock_wcs_order_contains_subscription( false );
		WC_Subscriptions::set_wcs_is_subscription(
			function ( $_unused_order ) {
				return true;
			}
		);
		$this->mock_wcs_get_subscriptions_for_order( [] );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Setup_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $this->setup_intent );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( $this->token );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( 10, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertEmpty( wc_get_order( $order->get_id() )->get_meta( '_order_stock_reduced', true ) );
	}

	public function test_stock_is_reduced_for_regular_subscription_purchase() {
		$product = $this->create_stock_managed_product( 10 );
		$order   = WC_Helper_Order::create_order( self::USER_ID, 50, $product );

		$subscriptions = [ new WC_Subscription() ];
		$subscriptions[0]->set_parent( $order );

		$this->mock_wcs_order_contains_subscription( true );
		$this->mock_wcs_get_subscriptions_for_order( $subscriptions );

		$request = $this->mock_wcpay_request( Create_And_Confirm_Intention::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $this->payment_intent );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'add_payment_method_to_user' )
			->willReturn( $this->token );

		$result = $this->mock_wcpay_gateway->process_payment( $order->get_id() );

		$this->assertEquals( 'success', $result['result'] );
		$this->assertEquals( 6, wc_get_product( $product->get_id() )->get_stock_quantity() );
	}

	/**
	 * Save a pending order for setup and card-change paths that do not complete payment.
	 */
	private function create_zero_total_order(): WC_Order {
		$order = new WC_Order();
		$order->set_customer_id( self::USER_ID );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '0' );
		$order->save();
		return $order;
	}

	private function create_stock_managed_product( int $stock_quantity ): WC_Product_Simple {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( $stock_quantity );
		$product->save();

		return wc_get_product( $product->get_id() );
	}

	private function mock_wcs_order_contains_subscription( $value ) {
		WC_Subscriptions::set_wcs_order_contains_subscription(
			function ( $_unused_order ) use ( $value ) {
				return $value;
			}
		);
	}

	private function mock_wcs_get_subscriptions_for_order( $subscriptions ) {
		WC_Subscriptions::set_wcs_get_subscriptions_for_order(
			function ( $_unused_order ) use ( $subscriptions ) {
				return $subscriptions;
			}
		);
	}

	private function match_order_id( $order_id ) {
		return function ( $order ) use ( $order_id ) {
			return $order_id === $order->get_id();
		};
	}

	private function match_order_status( $status ) {
		return function ( $order ) use ( $status ) {
			return $status === $order->get_status();
		};
	}
}
