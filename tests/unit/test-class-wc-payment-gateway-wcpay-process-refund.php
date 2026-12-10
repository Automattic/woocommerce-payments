<?php
/**
 * Class WC_Payment_Gateway_WCPay_Process_Refund_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Refund_Status;
use WCPay\Core\Server\Request\List_Charge_Refunds;
use WCPay\Core\Server\Request\Refund_Charge;
use WCPay\Core\Server\Response;
use WCPay\Duplicate_Payment_Prevention_Service;
use WCPay\Duplicates_Detection_Service;
use WCPay\Exceptions\API_Exception;
use WCPay\Payment_Methods\UPE_Payment_Method;
use WCPay\PaymentMethods\Configs\Definitions\CardDefinition;
use WCPay\Session_Rate_Limiter;

// Need to use WC_Mock_Data_Store.
require_once __DIR__ . '/helpers/class-wc-mock-wc-data-store.php';

/**
 * WC_Payment_Gateway_WCPay::process_refund unit tests.
 */
class WC_Payment_Gateway_WCPay_Process_Refund_Test extends WCPAY_UnitTestCase {
	/** Refund amount used by the stored payment method type tests. */
	const REFUND_AMOUNT = 10.5;

	/** An IPP channel the mobile apps record on in-person orders. */
	const IPP_CHANNEL = 'mobile_store_management';

	/** Interac Present, as the payment method lookup reports it. */
	const INTERAC_PRESENT = 'interac_present';

	/** Card last digits stored without a type. */
	const LAST4 = '4242';

	/** The IPP channel of the mobile Point of Sale. */
	const MOBILE_POS = 'mobile_pos';

	/** The order's current payment. */
	const INTENT_ID         = 'pi_m05_intent';
	const CHARGE_ID         = 'ch_m05_charge';
	const PAYMENT_METHOD_ID = 'pm_m05_method';

	/** An earlier attempt on the same order. */
	const EARLIER_INTENT_ID         = 'pi_m05_earlier';
	const EARLIER_CHARGE_ID         = 'ch_m05_earlier';
	const EARLIER_PAYMENT_METHOD_ID = 'pm_m05_earlier';

	/** Payment method details as Stripe reports them on a charge. */
	const CARD_DETAILS            = [
		'type' => 'card',
		'card' => [
			'brand' => 'visa',
			'last4' => '4242',
		],
	];
	const CARD_PRESENT_DETAILS    = [
		'type'         => 'card_present',
		'card_present' => [
			'brand' => 'interac',
			'last4' => '0005',
		],
	];
	const INTERAC_PRESENT_DETAILS = [
		'type'            => 'interac_present',
		'interac_present' => [
			'brand' => 'interac',
			'last4' => '0005',
		],
	];

	/**
	 * System under test.
	 *
	 * @var WC_Payment_Gateway_WCPay
	 */
	private $wcpay_gateway;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_api_client;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_wcpay_account;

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
	 * Mock WC_Payments_Order_Service.
	 *
	 * @var WC_Payments_Order_Service&MockObject
	 */
	private $mock_order_service;

	public function set_up() {
		parent::set_up();

		$this->mock_api_client               = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_wcpay_account            = $this->createMock( WC_Payments_Account::class );
		$this->mock_customer_service         = $this->createMock( WC_Payments_Customer_Service::class );
		$this->mock_token_service            = $this->createMock( WC_Payments_Token_Service::class );
		$this->mock_action_scheduler_service = $this->createMock( WC_Payments_Action_Scheduler_Service::class );
		$this->mock_rate_limiter             = $this->createMock( Session_Rate_Limiter::class );
		$this->mock_order_service            = $this->getMockBuilder( WC_Payments_Order_Service::class )->disableOriginalConstructor()->onlyMethods( [ 'get_charge_id_for_order', 'get_payment_method_id_for_order', 'get_intent_id_for_order', 'get_intention_status_for_order', 'get_wcpay_refund_status_for_order', 'get_wcpay_intent_currency_for_order', 'handle_insufficient_balance_for_refund' ] )->getMock();
		$mock_dpps                           = $this->createMock( Duplicate_Payment_Prevention_Service::class );
		$mock_payment_method                 = $this->createMock( UPE_Payment_Method::class );

		$this->wcpay_gateway = new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$mock_payment_method,
			[ 'card' => $mock_payment_method ],
			$this->mock_order_service,
			$mock_dpps,
			$this->createMock( WC_Payments_Localization_Service::class ),
			$this->createMock( WC_Payments_Fraud_Service::class ),
			$this->createMock( Duplicates_Detection_Service::class ),
			$this->mock_rate_limiter
		);
	}

	public function test_process_refund_should_work_without_payment_method_id_meta() {

		$charge_id = 'ch_yyyyyyyyy';
		$order     = WC_Helper_Order::create_order();
		$order->update_meta_data( '_charge_id', 'ch_yyyyyyyyy' );
		$order->save();
		$amount = 5000;

		wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => $amount / 100,
			]
		);

		// Arrange: Mock Stripe's call with an empty payment method ID.
		$this->mock_api_client->method( 'get_payment_method' )->with( '' )->willThrowException( new Exception( 'Missing required parameter: type.' ) );
		$response = new Response(
			[
				'id'       => 're_123456789',
				'amount'   => $amount,
				'currency' => 'usd',
				'status'   => 'succeeded',
			]
		);
		$request  = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( $amount );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $response );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), $order->get_total() );

		$this->assertTrue( $result );
	}

	/**
	 * Test saving WCPay refund id to WC Refund meta and WC Order Note.
	 */
	public function test_process_refund_save_wcpay_refund_id_to_refund_meta_and_order_note() {
		$order    = $this->create_order_for_refund();
		$order_id = $order->get_id();
		$earlier  = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 5,
			]
		);
		$refund   = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 19.99,
			]
		);

		$sent = [];
		$this->intercept_refund_response( $sent, 1999, 'usd' );
		$this->mock_order_service->method( 'get_charge_id_for_order' )
			->willReturnCallback( [ WC_Payments::get_order_service(), 'get_charge_id_for_order' ] );

		$result = $this->wcpay_gateway->process_refund( $order_id, 19.99 );

		$this->assertTrue( $result );
		$this->assertSame( 'ch_refund_order', $sent[0]['charge'] );
		$this->assertSame( 1999, $sent[0]['amount'] );

		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund->get_id() );
		$this->assertSame( 'successful', $order->get_meta( '_wcpay_refund_status', true ) );
		$this->assertSame( $order_id, $refund->get_parent_id() );
		$this->assertSame( 19.99, (float) $refund->get_amount() );
		$this->assertSame( 're_123456789', $refund->get_meta( '_wcpay_refund_id', true ) );
		$this->assertSame( 'txn_987654321', $refund->get_meta( '_wcpay_refund_transaction_id', true ) );
		$this->assertSame( '', wc_get_order( $earlier->get_id() )->get_meta( '_wcpay_refund_id', true ) );

		$note = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];
		$this->assertStringContainsString( 'successfully processed', $note->content );
		$this->assertMatchesRegularExpression( '/(?<![+\x{2212}0-9-])\$19\.99(?![.,]?[0-9])/u', html_entity_decode( wp_strip_all_tags( $note->content ) ) );
		$this->assertStringContainsString( 're_123456789', $note->content );
	}

	public function test_process_refund_non_usd() {
		$order_id = $this->create_order_for_refund( Currency_Code::JAPANESE_YEN, '2450' )->get_id();
		wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 1250,
			]
		);

		$sent = [];
		$this->intercept_refund_response( $sent, 1250, 'jpy' );
		$this->mock_order_service->method( 'get_charge_id_for_order' )
			->willReturnCallback( [ WC_Payments::get_order_service(), 'get_charge_id_for_order' ] );

		$result = $this->wcpay_gateway->process_refund( $order_id, 1250 );

		$this->assertTrue( $result );
		$this->assertSame( 'ch_refund_order', $sent[0]['charge'] );
		$this->assertSame( 1250, $sent[0]['amount'] );

		$note = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];
		$this->assertStringContainsString( 'successfully processed', $note->content );
		$this->assertMatchesRegularExpression( '/(?<![-0-9])¥1,250(?:\.00)?(?![.,]?[0-9])/u', html_entity_decode( wp_strip_all_tags( $note->content ) ) );
	}

	/**
	 * Supply the processor response while recording the real refund request.
	 *
	 * @param array  $sent     Outgoing refund parameters.
	 * @param int    $amount   Refunded amount in processor units.
	 * @param string $currency Processor currency code.
	 */
	private function intercept_refund_response( array &$sent, int $amount, string $currency ): void {
		/** @var WC_Payments_API_Client&MockObject $api_client */
		$api_client = $this->createMock( WC_Payments_API_Client::class );
		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$api_client->expects( $this->once() )
			->method( 'send_request' )
			->willReturnCallback(
				static function ( Refund_Charge $request ) use ( &$sent, $amount, $currency ): array {
					$sent[] = $request->get_params();
					return [
						'id'                  => 're_123456789',
						'object'              => 'refund',
						'charge'              => 'ch_refund_order',
						'amount'              => $amount,
						'currency'            => $currency,
						'status'              => Intent_Status::SUCCEEDED,
						'balance_transaction' => 'txn_987654321',
					];
				}
			);

		add_filter(
			'wcpay_create_request',
			static function ( $request, $class_name ) use ( $api_client, $http ) {
				return Refund_Charge::class === $class_name ? new Refund_Charge( $api_client, $http ) : $request;
			},
			10,
			2
		);
	}

	/**
	 * Save a paid order with enough value for a partial refund.
	 *
	 * @param string $currency Currency in which the order was paid.
	 * @param string $total    Order amount in major units.
	 * @return WC_Order
	 */
	private function create_order_for_refund( string $currency = Currency_Code::UNITED_STATES_DOLLAR, string $total = '50' ): WC_Order {
		$order = new WC_Order();
		$order->set_currency( $currency );
		$order->set_total( $total );
		$order->set_status( Order_Status::PROCESSING );
		$order->update_meta_data( '_charge_id', 'ch_refund_order' );
		$order->save();
		return $order;
	}

	public function test_process_refund_with_reason_non_usd() {
		$intent_id = 'pi_xxxxxxxxxxxxx';
		$charge_id = 'ch_yyyyyyyyyyyyy';
		$amount    = 19.99;
		$currency  = 'eur';
		$reason    = 'some reason';

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::EURO );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->save();
		$this->assertSame( 'EUR', wc_get_order( $order->get_id() )->get_currency() );

		wc_create_refund(
			[
				'amount'   => $amount,
				'order_id' => $order->get_id(),
				'reason'   => $reason,
			]
		);

		$response = new Response(
			[
				'id'                       => 're_123456789',
				'object'                   => 'refund',
				'amount'                   => $amount,
				'balance_transaction'      => 'txn_987654321',
				'charge'                   => 'ch_121212121212',
				'created'                  => 1610123467,
				'payment_intent'           => 'pi_1234567890',
				'reason'                   => null,
				'receipt_number'           => null,
				'source_transfer_reversal' => null,
				'status'                   => Intent_Status::SUCCEEDED,
				'transfer_reversal'        => null,
				'currency'                 => $currency,
			]
		);
		$request  = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( WC_Payments_Utils::prepare_amount( $amount, $currency ) );

		$request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );

		$request->expects( $this->once() )
			->method( 'set_full_reason' )
			->with( $reason );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $response );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), $amount, $reason );

		$notes             = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);
		$latest_wcpay_note = $notes[0];

		$this->assertStringContainsString( 'successfully processed', $latest_wcpay_note->content );
		$this->assertStringContainsString( 'some reason', $latest_wcpay_note->content );
		$this->assertStringContainsString( WC_Payments_Multi_Currency()->get_backend_formatted_wc_price( 19.99, [ 'currency' => strtoupper( $currency ) ] ), $latest_wcpay_note->content );
		$this->assertTrue( $result );
	}

	public function test_process_refund_interac_present() {
		$intent_id         = 'pi_xxxxxxxxxxxxx';
		$charge_id         = 'ch_yyyyyyyyyyyyy';
		$payment_method_id = 'pm_zzzzzzzzzzzzz';
		$amount            = 19.99;
		$currency          = Currency_Code::EURO;

		$order = WC_Helper_Order::create_order( null, 30 );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_payment_method_id', $payment_method_id );
		$order->update_meta_data( WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, $currency );
		$order->save();

		update_post_meta( $order->get_id(), '_order_currency', $currency );

		wc_create_refund(
			[
				'amount'   => $amount,
				'order_id' => $order->get_id(),
			]
		);

		$this->mock_order_service
			->method( 'get_payment_method_id_for_order' )
			->willReturn( $payment_method_id );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn(
				[
					'id'     => $payment_method_id,
					'object' => 'payment_method',
					'type'   => 'interac_present',
				]
			);

		$list_request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$list_request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );

		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'data' => [
							[
								'id'                       => 're_123456789',
								'object'                   => 'refund',
								'amount'                   => 1999,
								'balance_transaction'      => 'txn_987654321',
								'charge'                   => 'ch_121212121212',
								'created'                  => 1610123467,
								'payment_intent'           => 'pi_1234567890',
								'reason'                   => null,
								'receipt_number'           => null,
								'source_transfer_reversal' => null,
								'status'                   => Intent_Status::SUCCEEDED,
								'transfer_reversal'        => null,
								'currency'                 => 'eur',
							],
						],
					]
				)
			);

		$this->mock_wcpay_request( Refund_Charge::class, 0 );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), $amount );

		$notes             = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);
		$latest_wcpay_note = $notes[0];

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'successfully processed', $latest_wcpay_note->content );
		$this->assertStringContainsString( WC_Payments_Multi_Currency()->get_backend_formatted_wc_price( $amount, [ 'currency' => $currency ] ), $latest_wcpay_note->content );
	}

	public function test_process_refund_interac_present_without_payment_method_id_meta() {
		$intent_id = 'pi_mock';
		$charge_id = 'ch_mock';
		$amount    = 50;

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->save();

		wc_create_refund(
			[
				'amount'   => $amount,
				'order_id' => $order->get_id(),
			]
		);

		$this->mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturn( $intent_id );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

			// Arrange: Mock Stripe's call with an empty payment method ID.
			$this->mock_api_client->method( 'get_payment_method' )->with( '' )->willThrowException( new Exception( 'Missing required parameter: type.' ) );

			$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );
			$request->expects( $this->once() )
				->method( 'format_response' )
				->willReturn(
					WC_Helper_Intention::create_intention( [ 'charge' => [ 'payment_method_details' => [ 'type' => 'interac_present' ] ] ] )
				);

		$list_request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$list_request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );
		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'data' => [
						[
							'id'                       => 're_123456789',
							'object'                   => 'refund',
							'amount'                   => $amount * 100,
							'balance_transaction'      => 'txn_987654321',
							'charge'                   => 'ch_121212121212',
							'created'                  => 1610123467,
							'payment_intent'           => 'pi_1234567890',
							'reason'                   => null,
							'receipt_number'           => null,
							'source_transfer_reversal' => null,
							'status'                   => Intent_Status::SUCCEEDED,
							'transfer_reversal'        => null,
							'currency'                 => 'usd',
						],
					],
				]
			);

		$this->mock_wcpay_request( Refund_Charge::class, 0 );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), $order->get_total() );

		$notes             = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);
		$latest_wcpay_note = $notes[0];

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'successfully processed', $latest_wcpay_note->content );
		$this->assertStringContainsString( WC_Payments_Multi_Currency()->get_backend_formatted_wc_price( $amount, [ 'currency' => 'USD' ] ), $latest_wcpay_note->content );
	}

	public function test_process_refund_interac_present_without_app_refund() {
		$intent_id         = 'pi_xxxxxxxxxxxxx';
		$charge_id         = 'ch_yyyyyyyyyyyyy';
		$payment_method_id = 'pm_zzzzzzzzzzzzz';

		$order = WC_Helper_Order::create_order( null, 30 );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_payment_method_id', $payment_method_id );
		$order->update_meta_data( WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, Currency_Code::EURO );
		$order->save();

		$this->mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturn( $intent_id );

		$this->mock_order_service
			->method( 'get_payment_method_id_for_order' )
			->willReturn( $payment_method_id );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn(
				[
					'id'     => $payment_method_id,
					'object' => 'payment_method',
					'type'   => 'interac_present',
				]
			);

		$list_request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$list_request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );
		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'data' => [],
				]
			);

		$this->mock_wcpay_request( Refund_Charge::class, 0 );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 19.99 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_edit_order_refund_not_possible', $result->get_error_code() );
	}

	public function test_process_refund_interac_present_with_unsuccessful_app_refund() {
		$intent_id         = 'pi_xxxxxxxxxxxxx';
		$charge_id         = 'ch_yyyyyyyyyyyyy';
		$payment_method_id = 'pm_zzzzzzzzzzzzz';

		$order = WC_Helper_Order::create_order( null, 30 );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_payment_method_id', $payment_method_id );
		$order->update_meta_data( WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, Currency_Code::EURO );
		$order->save();

		$this->mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturn( $intent_id );

		$this->mock_order_service
			->method( 'get_payment_method_id_for_order' )
			->willReturn( $payment_method_id );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn(
				[
					'id'     => $payment_method_id,
					'object' => 'payment_method',
					'type'   => 'interac_present',
				]
			);

		$list_request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$list_request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );
		$list_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				[
					'data' => [
						[
							'id'                       => 're_123456789',
							'object'                   => 'refund',
							'amount'                   => 1999,
							'balance_transaction'      => 'txn_987654321',
							'charge'                   => 'ch_121212121212',
							'created'                  => 1610123467,
							'payment_intent'           => 'pi_1234567890',
							'reason'                   => null,
							'receipt_number'           => null,
							'source_transfer_reversal' => null,
							'status'                   => 'failed',
							'transfer_reversal'        => null,
							'currency'                 => 'eur',
						],
					],
				]
			);

		$this->mock_wcpay_request( Refund_Charge::class, 0 );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 19.99 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_edit_order_refund_not_possible', $result->get_error_code() );
	}

	public function test_process_refund_card_present() {
		$intent_id         = 'pi_xxxxxxxxxxxxx';
		$charge_id         = 'ch_yyyyyyyyyyyyy';
		$payment_method_id = 'pm_zzzzzzzzzzzzz';
		$amount            = 19.99;
		$currency          = 'eur';

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_payment_method_id', $payment_method_id );
		$order->save();

		update_post_meta( $order->get_id(), '_order_currency', strtoupper( $currency ) );

		wc_create_refund(
			[
				'amount'   => $amount,
				'order_id' => $order->get_id(),
			]
		);

		$this->mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturn( $intent_id );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$this->mock_order_service
			->method( 'get_payment_method_id_for_order' )
			->willReturn( $payment_method_id );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( $payment_method_id )
			->willReturn(
				[
					'id'     => $payment_method_id,
					'object' => 'payment_method',
					'type'   => 'card_present',
				]
			);

		$response = new Response(
			[
				'id'                       => 're_123456789',
				'object'                   => 'refund',
				'amount'                   => $amount,
				'balance_transaction'      => 'txn_987654321',
				'charge'                   => 'ch_121212121212',
				'created'                  => 1610123467,
				'payment_intent'           => 'pi_1234567890',
				'reason'                   => null,
				'receipt_number'           => null,
				'source_transfer_reversal' => null,
				'status'                   => Intent_Status::SUCCEEDED,
				'transfer_reversal'        => null,
				'currency'                 => $currency,
			]
		);
		$request  = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );
		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( WC_Payments_Utils::prepare_amount( $amount, $currency ) );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $response );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), $amount );

		$notes             = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);
		$latest_wcpay_note = $notes[0];

		$this->assertTrue( $result );
		$this->assertStringContainsString( 'successfully processed', $latest_wcpay_note->content );
		$this->assertStringContainsString( WC_Payments_Multi_Currency()->get_backend_formatted_wc_price( $amount, [ 'currency' => strtoupper( $currency ) ] ), $latest_wcpay_note->content );
	}

	public function test_process_refund_on_uncaptured_payment() {
		$order = new WC_Order();
		$order->set_total( '50' );
		$order->set_status( Order_Status::ON_HOLD );
		$order->update_meta_data( '_intent_id', 'pi_uncaptured_order' );
		$order->update_meta_data( '_charge_id', 'ch_uncaptured_order' );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->save();

		$order_service = WC_Payments::get_order_service();
		$this->mock_order_service->method( 'get_intention_status_for_order' )
			->willReturnCallback( [ $order_service, 'get_intention_status_for_order' ] );
		$this->mock_order_service->method( 'get_intent_id_for_order' )
			->willReturnCallback( [ $order_service, 'get_intent_id_for_order' ] );
		$this->mock_order_service->method( 'get_charge_id_for_order' )
			->willReturnCallback( [ $order_service, 'get_charge_id_for_order' ] );
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$this->mock_wcpay_request( List_Charge_Refunds::class, 0 );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_uncaptured_order', $this->mock_order_service->get_intent_id_for_order( $order ) );
		$this->assertSame( 'ch_uncaptured_order', $this->mock_order_service->get_charge_id_for_order( $order ) );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 19.99 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'uncaptured-payment', $result->get_error_code() );
	}

	public function test_process_refund_on_zero_amount() {
		$order = $this->create_order_for_refund();
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$this->mock_wcpay_request( List_Charge_Refunds::class, 0 );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 0 );

		$this->assertTrue( $result );
	}

	public function test_process_refund_on_invalid_amount() {
		$order = $this->create_order_for_refund();
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$this->mock_wcpay_request( List_Charge_Refunds::class, 0 );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), -5 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid-amount', $result->get_error_code() );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 51 );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'invalid-amount', $result->get_error_code() );
	}

	public function test_process_refund_failure_sets_refund_failed_meta() {
		$order   = $this->create_order_for_refund();
		$request = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )->method( 'set_charge' )->with( 'ch_refund_order' );
		$request->expects( $this->once() )->method( 'format_response' )->willThrowException( new Exception( 'Test message' ) );
		$this->mock_order_service->method( 'get_charge_id_for_order' )->willReturn( 'ch_refund_order' );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 19.99 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_edit_order_refund_failure', $result->get_error_code() );
		$this->assertSame( 'Test message', $result->get_error_message() );
		$this->assertSame( 'failed', wc_get_order( $order->get_id() )->get_meta( '_wcpay_refund_status', true ) );
	}

	/**
	 * @dataProvider provider_has_refund_failed
	 */
	public function test_has_refund_failed_reflects_the_refund_status( $refund_status, $expected ) {
		$order = new WC_Order();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->save();

		$order_service = WC_Payments::get_order_service();
		if ( '' !== $refund_status ) {
			$order_service->set_wcpay_refund_status_for_order( $order, $refund_status );
		}

		$stored_order = wc_get_order( $order->get_id() );
		$this->mock_order_service
			->expects( $this->once() )
			->method( 'get_wcpay_refund_status_for_order' )
			->with( $stored_order )
			->willReturnCallback( [ $order_service, 'get_wcpay_refund_status_for_order' ] );

		$this->assertSame( $expected, $this->wcpay_gateway->has_refund_failed( $stored_order ) );
	}

	public function provider_has_refund_failed() {
		return [
			'failed'    => [ Refund_Status::FAILED, true ],
			'succeeded' => [ Refund_Status::SUCCEEDED, false ],
			'pending'   => [ Refund_Status::PENDING, false ],
			'no status' => [ '', false ],
		];
	}

	public function test_process_refund_on_api_error() {
		$intent_id = 'pi_xxxxxxxxxxxxx';
		$charge_id = 'ch_yyyyyyyyyyyyy';

		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '50' );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->set_status( Order_Status::PROCESSING );
		$order->save();

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturn( $intent_id );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$order_id = $order->get_id();

		$request = $this->mock_wcpay_request( Refund_Charge::class );

		$request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new \Exception( 'Test message' ) );

		$result = $this->wcpay_gateway->process_refund( $order_id, 19.99 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'wcpay_edit_order_refund_failure', $result->get_error_code() );
		$this->assertEquals( 'Test message', $result->get_error_message() );
	}

	public function test_process_refund_on_api_error_non_usd() {
		$intent_id = 'pi_xxxxxxxxxxxxx';
		$charge_id = 'ch_yyyyyyyyyyyyy';

		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '50' );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		WC_Payments_Utils::set_order_intent_currency( $order, Currency_Code::EURO );
		$order->set_status( Order_Status::PROCESSING );
		$order->save();

		$request = $this->mock_wcpay_request( Get_Intention::class, 1, $intent_id );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention() );

		$this->mock_order_service
			->method( 'get_intent_id_for_order' )
			->willReturn( $intent_id );

		$this->mock_order_service
			->method( 'get_wcpay_intent_currency_for_order' )
			->willReturnCallback( [ WC_Payments::get_order_service(), 'get_wcpay_intent_currency_for_order' ] );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$order_id     = $order->get_id();
		$stored_order = wc_get_order( $order_id );
		$this->assertSame( 'USD', $stored_order->get_currency() );
		$this->assertSame( 'EUR', WC_Payments::get_order_service()->get_wcpay_intent_currency_for_order( $stored_order ) );

		$request = $this->mock_wcpay_request( Refund_Charge::class );

		$request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );

		$request
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Test message', 'server_error', 500 ) );

		$result = $this->wcpay_gateway->process_refund( $order_id, 19.99 );

		$notes             = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);
		$latest_wcpay_note = $notes[0];

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertEquals( 'wcpay_edit_order_refund_failure', $result->get_error_code() );
		$this->assertEquals( 'Test message', $result->get_error_message() );
		$this->assertStringContainsString( 'failed to complete', $latest_wcpay_note->content );
		$this->assertStringContainsString( 'Test message', $latest_wcpay_note->content );
		$this->assertStringContainsString( wc_price( 19.99, [ 'currency' => 'EUR' ] ), $latest_wcpay_note->content );
	}

	public function test_process_refund_insufficient_balance_reaches_failure_tracking() {
		$order   = $this->create_order_for_refund();
		$request = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )->method( 'set_charge' )->with( 'ch_refund_order' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Balance too low', 'insufficient_balance_for_refund', 400 ) );
		$this->mock_order_service->method( 'get_charge_id_for_order' )->willReturn( 'ch_refund_order' );
		$this->mock_order_service->method( 'handle_insufficient_balance_for_refund' )
			->willReturnCallback( [ WC_Payments::get_order_service(), 'handle_insufficient_balance_for_refund' ] );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), 19.99 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_edit_order_refund_failure', $result->get_error_code() );
		$this->assertSame( 'Balance too low', $result->get_error_message() );
		$this->assertSame( 'failed', wc_get_order( $order->get_id() )->get_meta( '_wcpay_refund_status', true ) );

		$notes = array_values(
			array_filter(
				wc_get_order_notes( [ 'order_id' => $order->get_id() ] ),
				static function ( $note ) {
					return false !== strpos( $note->content, 'insufficient funds' );
				}
			)
		);
		$this->assertCount( 1, $notes );
		$this->assertMatchesRegularExpression( '/(?<![+\x{2212}0-9-])\$19\.99(?![.,]?[0-9])/u', html_entity_decode( wp_strip_all_tags( $notes[0]->content ) ) );
	}

	public function test_process_refund_returns_error_when_refund_not_found() {
		$intent_id = 'pi_xxxxxxxxxxxxx';
		$charge_id = 'ch_yyyyyyyyyyyyy';

		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '50' );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->save();

		$response = new Response(
			[
				'id'                       => 're_123456789',
				'object'                   => 'refund',
				'amount'                   => $amount = 19.99,
				'balance_transaction'      => 'txn_987654321',
				'charge'                   => 'ch_121212121212',
				'created'                  => 1610123467,
				'payment_intent'           => 'pi_1234567890',
				'reason'                   => null,
				'receipt_number'           => null,
				'source_transfer_reversal' => null,
				'status'                   => Intent_Status::SUCCEEDED,
				'transfer_reversal'        => null,
				'currency'                 => 'usd',
			]
		);
		$request  = $this->mock_wcpay_request( Refund_Charge::class );

		$request->expects( $this->once() )
			->method( 'set_charge' )
			->with( $charge_id );

		$request->expects( $this->once() )
			->method( 'set_amount' )
			->with( WC_Payments_Utils::prepare_amount( $amount ) );

		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $response );

		$this->mock_order_service
			->method( 'get_charge_id_for_order' )
			->willReturn( $charge_id );

		$result = $this->wcpay_gateway->process_refund( $order->get_id(), $amount );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'wcpay_edit_order_refund_not_found', $result->get_error_code() );
		$this->assertSame( sprintf( 'A refund cannot be found for order: %1$s', $order->get_id() ), $result->get_error_message() );
	}

	public function test_process_refund_reads_a_card_payment_from_the_details_of_its_charge_without_a_lookup() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_order();
		$this->attach_payment( $order, self::INTENT_ID, self::CHARGE_ID, self::PAYMENT_METHOD_ID, Intent_Status::SUCCEEDED, self::CARD_DETAILS );
		$this->create_pending_wc_refund( $order );

		$this->mock_api_client->expects( $this->never() )->method( 'get_payment_method' );
		$this->mock_wcpay_request( Get_Intention::class, 0 );
		$this->mock_wcpay_request( List_Charge_Refunds::class, 0 );
		$request = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )->method( 'set_charge' )->with( 'ch_m05_charge' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( $this->refund_response() ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	/**
	 * An earlier card_present attempt left its details; the success webhook then recorded an Interac Present charge
	 * without replacing them. The refund must be found among the reader's refunds, not created online.
	 */
	public function test_process_refund_looks_up_interac_present_when_details_of_an_earlier_card_present_attempt_remain() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_order();
		$this->attach_payment( $order, self::EARLIER_INTENT_ID, self::EARLIER_CHARGE_ID, self::EARLIER_PAYMENT_METHOD_ID, Intent_Status::REQUIRES_PAYMENT_METHOD, self::CARD_PRESENT_DETAILS );
		$this->record_success_webhook( $order, self::MOBILE_POS );
		$this->create_pending_wc_refund( $order );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( self::INTERAC_PRESENT_DETAILS );
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$request->expects( $this->once() )->method( 'set_charge' )->with( 'ch_m05_charge' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( [ 'data' => [ $this->refund_response() ] ] ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	public function test_process_refund_looks_up_the_payment_method_when_card_details_belong_to_an_earlier_charge() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_order();
		$this->attach_payment( $order, self::EARLIER_INTENT_ID, self::EARLIER_CHARGE_ID, self::EARLIER_PAYMENT_METHOD_ID, Intent_Status::REQUIRES_PAYMENT_METHOD, self::CARD_DETAILS );
		$this->record_success_webhook( $order );
		$this->create_pending_wc_refund( $order );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( self::INTERAC_PRESENT_DETAILS );
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$request->expects( $this->once() )->method( 'set_charge' )->with( 'ch_m05_charge' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( [ 'data' => [ $this->refund_response() ] ] ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	public function test_process_refund_looks_up_the_payment_method_when_card_details_were_stored_without_their_charge() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_refundable_order( self::CARD_DETAILS );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( self::CARD_DETAILS );
		$this->mock_wcpay_request( List_Charge_Refunds::class, 0 );
		$request = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )->method( 'set_charge' )->with( 'ch_m05_charge' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( $this->refund_response() ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	public function test_process_refund_looks_up_an_in_person_payment_even_with_the_details_of_its_charge() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_order();
		$this->attach_payment( $order, self::INTENT_ID, self::CHARGE_ID, self::PAYMENT_METHOD_ID, Intent_Status::SUCCEEDED, self::INTERAC_PRESENT_DETAILS, self::MOBILE_POS );
		$this->create_pending_wc_refund( $order );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( self::INTERAC_PRESENT_DETAILS );
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( [ 'data' => [ $this->refund_response() ] ] ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	public function test_process_refund_looks_up_the_payment_method_when_a_card_payment_carries_an_ipp_channel() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_order();
		$this->attach_payment( $order, self::INTENT_ID, self::CHARGE_ID, self::PAYMENT_METHOD_ID, Intent_Status::SUCCEEDED, self::CARD_DETAILS, self::IPP_CHANNEL );
		$this->create_pending_wc_refund( $order );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( self::INTERAC_PRESENT_DETAILS );
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( [ 'data' => [ $this->refund_response() ] ] ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	public function test_process_refund_looks_up_the_payment_method_when_the_ipp_channel_is_not_a_string() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_order();
		$this->attach_payment( $order, self::INTENT_ID, self::CHARGE_ID, self::PAYMENT_METHOD_ID, Intent_Status::SUCCEEDED, self::CARD_DETAILS );
		$order->update_meta_data( WC_Payments_Order_Service::IPP_CHANNEL_META_KEY, [ self::MOBILE_POS ] );
		$order->save();
		$this->create_pending_wc_refund( $order );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( self::CARD_DETAILS );
		$this->mock_wcpay_request( List_Charge_Refunds::class, 0 );
		$request = $this->mock_wcpay_request( Refund_Charge::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( $this->refund_response() ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	public function test_process_refund_looks_up_the_payment_method_when_the_order_stores_no_type() {
		$gateway = $this->create_gateway_with_real_order_service();
		$order   = $this->create_refundable_order( [ 'card' => [ 'last4' => self::LAST4 ] ] );

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_payment_method' )
			->with( 'pm_m05_method' )
			->willReturn( [ 'type' => self::INTERAC_PRESENT ] );
		$this->mock_wcpay_request( Refund_Charge::class, 0 );
		$request = $this->mock_wcpay_request( List_Charge_Refunds::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( new Response( [ 'data' => [ $this->refund_response() ] ] ) );

		$result = $gateway->process_refund( $order->get_id(), self::REFUND_AMOUNT );

		$this->assertTrue( $result );
	}

	/**
	 * Builds the gateway on the real order service, so the order meta it reads is the stored one. Only the
	 * outgoing API client is a double.
	 *
	 * @return WC_Payment_Gateway_WCPay
	 */
	private function create_gateway_with_real_order_service(): WC_Payment_Gateway_WCPay {
		$mock_payment_method = $this->createMock( UPE_Payment_Method::class );

		return new WC_Payment_Gateway_WCPay(
			$this->mock_api_client,
			$this->mock_wcpay_account,
			$this->mock_customer_service,
			$this->mock_token_service,
			$this->mock_action_scheduler_service,
			$mock_payment_method,
			[ 'card' => $mock_payment_method ],
			new WC_Payments_Order_Service( $this->mock_api_client ),
			$this->createMock( Duplicate_Payment_Prevention_Service::class ),
			$this->createMock( WC_Payments_Localization_Service::class ),
			$this->createMock( WC_Payments_Fraud_Service::class ),
			$this->createMock( Duplicates_Detection_Service::class ),
			$this->mock_rate_limiter
		);
	}

	/**
	 * Creates a USD order awaiting payment.
	 *
	 * @return WC_Order
	 */
	private function create_order(): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->save();

		return $order;
	}

	/**
	 * Attaches a payment attempt to the order through the order service, as checkout and the apps' capture do.
	 *
	 * @param WC_Order    $order                  The order.
	 * @param string      $intent_id              The payment intent ID.
	 * @param string      $charge_id              The charge ID.
	 * @param string      $payment_method_id      The payment method ID.
	 * @param string      $status                 The payment intent status.
	 * @param array       $payment_method_details The charge's payment method details.
	 * @param string|null $ipp_channel            The IPP channel in the intent metadata, if any.
	 */
	private function attach_payment( WC_Order $order, string $intent_id, string $charge_id, string $payment_method_id, string $status, array $payment_method_details, ?string $ipp_channel = null ): void {
		$intent = WC_Helper_Intention::create_intention(
			[
				'id'                => $intent_id,
				'payment_method_id' => $payment_method_id,
				'status'            => $status,
				'metadata'          => null === $ipp_channel ? [] : [ 'ipp_channel' => $ipp_channel ],
				'charge'            => [
					'id'                     => $charge_id,
					'payment_method'         => $payment_method_id,
					'payment_method_details' => $payment_method_details,
				],
			]
		);

		( new WC_Payments_Order_Service( $this->mock_api_client ) )->attach_intent_info_to_order( $order, $intent );
	}

	/**
	 * Records the current payment as the payment_intent.succeeded webhook does: it updates the intent, charge and
	 * payment method IDs and the IPP channel, and leaves the stored payment method details as they are.
	 *
	 * @param WC_Order    $order       The order.
	 * @param string|null $ipp_channel The IPP channel in the intent metadata, if any.
	 */
	private function record_success_webhook( WC_Order $order, ?string $ipp_channel = null ): void {
		$order->update_meta_data( '_intent_id', self::INTENT_ID );
		$order->update_meta_data( '_charge_id', self::CHARGE_ID );
		$order->update_meta_data( '_payment_method_id', self::PAYMENT_METHOD_ID );
		$order->update_meta_data( '_intention_status', Intent_Status::SUCCEEDED );
		$order->save();

		if ( null !== $ipp_channel ) {
			( new WC_Payments_Order_Service( $this->mock_api_client ) )->set_ipp_channel_for_order( $order, $ipp_channel );
		}
	}

	/**
	 * Creates the pending WooCommerce refund that exists when WooCommerce calls the gateway.
	 *
	 * @param WC_Order $order The order.
	 */
	private function create_pending_wc_refund( WC_Order $order ): void {
		wc_create_refund(
			[
				'amount'   => self::REFUND_AMOUNT,
				'order_id' => $order->get_id(),
			]
		);
	}

	/**
	 * Creates a paid USD order whose payment method details were stored without the charge they came from, as on
	 * orders paid before that was recorded, with a WooCommerce refund pending.
	 *
	 * @param array $payment_method_details The payment method details stored on the order.
	 * @return WC_Order
	 */
	private function create_refundable_order( array $payment_method_details ): WC_Order {
		$order = $this->create_order();
		$order->update_meta_data( '_intent_id', self::INTENT_ID );
		$order->update_meta_data( '_charge_id', self::CHARGE_ID );
		$order->update_meta_data( '_payment_method_id', self::PAYMENT_METHOD_ID );
		$order->update_meta_data( '_intention_status', Intent_Status::SUCCEEDED );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_DETAILS_META_KEY, wp_json_encode( $payment_method_details ) );
		$order->save();

		$this->create_pending_wc_refund( $order );

		return $order;
	}

	/**
	 * A succeeded refund of REFUND_AMOUNT, as the server returns it.
	 *
	 * @return array
	 */
	private function refund_response(): array {
		return [
			'id'                  => 're_m05_refund',
			'object'              => 'refund',
			'amount'              => 1050,
			'balance_transaction' => 'txn_m05',
			'charge'              => 'ch_m05_charge',
			'status'              => Intent_Status::SUCCEEDED,
			'currency'            => 'usd',
		];
	}
}
