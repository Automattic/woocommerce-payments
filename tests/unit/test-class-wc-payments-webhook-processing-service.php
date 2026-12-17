<?php
/**
 * Class WC_Payments_Webhook_Processing_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Payment_Method;
use WCPay\Constants\Refund_Status;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;
use WCPay\Exceptions\Invalid_Payment_Method_Exception;
use WCPay\Exceptions\Invalid_Webhook_Data_Exception;
use WCPay\Exceptions\Order_Not_Found_Exception;
use WCPay\Exceptions\Rest_Request_Exception;

// Need to use WC_Mock_Data_Store.
require_once __DIR__ . '/helpers/class-wc-mock-wc-data-store.php';

/**
 * WC_Payments_Webhook_Processing_Service unit tests.
 */
class WC_Payments_Webhook_Processing_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * When another gateway took an order over from a WooPayments attempt.
	 */
	const PAYMENT_DETAILS_REMOVED_AT = 1700000000;

	/**
	 * The intent of a payment for that order.
	 */
	const LATE_INTENT_ID = 'pi_late_payment';

	/**
	 * The intent, charge, mode and stored status of a WooPayments payment that went through after the takeover.
	 */
	const LATER_PAYMENT_INTENT_ID     = 'pi_later_payment';
	const LATER_PAYMENT_CHARGE_ID     = 'ch_later_payment';
	const LATER_PAYMENT_MODE          = 'prod';
	const LATER_PAYMENT_INTENT_STATUS = 'succeeded';

	/**
	 * The stored status of a WooPayments payment authorized after the takeover, with manual capture on.
	 */
	const LATER_AUTHORIZATION_INTENT_STATUS = 'requires_capture';

	/**
	 * The intent of a declined retry, which replaces the order's intent.
	 */
	const DECLINED_RETRY_INTENT_ID = 'pi_declined_retry';

	/**
	 * The intent and stored status of a bank debit retry that is still being processed.
	 */
	const BANK_DEBIT_RETRY_INTENT_ID     = 'pi_bank_debit_retry';
	const BANK_DEBIT_RETRY_INTENT_STATUS = 'processing';

	/**
	 * The charge of that payment.
	 */
	const LATE_CHARGE_ID = 'ch_late_payment';

	/**
	 * The payment method of that payment.
	 */
	const LATE_PAYMENT_METHOD_ID = 'pm_late_payment';

	/**
	 * The intent, charge and payment method of the payment an order was settled with.
	 */
	const ORDER_INTENT_ID         = 'pi_order_payment';
	const ORDER_CHARGE_ID         = 'ch_order_payment';
	const ORDER_PAYMENT_METHOD_ID = 'pm_order_payment';

	/**
	 * The fee stored with the payment an order was settled with.
	 */
	const ORDER_TRANSACTION_FEE = '0.74';

	/**
	 * The intent of an earlier attempt that was declined.
	 */
	const DECLINED_INTENT_ID = 'pi_declined_attempt';

	/**
	 * The intent of an authorization the `amount_capturable_updated` tests send.
	 */
	const AUTHORIZATION_INTENT_ID = 'pi_mock';

	/**
	 * The intent of a later attempt the order is waiting on.
	 */
	const CURRENT_INTENT_ID = 'pi_current_attempt';

	/**
	 * The intent of an authorization the `charge.expired` tests send.
	 */
	const EXPIRED_INTENT_ID = 'pi_expired';

	/**
	 * The charge of that authorization.
	 */
	const EXPIRED_CHARGE_ID = 'ch_expired';

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Webhook_Processing_Service
	 */
	private $webhook_processing_service;

	/**
	 * @var WC_Payments_DB&MockObject
	 */
	private $mock_db_wrapper;

	/**
	 * @var WC_Payments_Remote_Note_Service&MockObject
	 */
	private $mock_remote_note_service;

	/**
	 * @var WC_Payments_Order_Service&MockObject
	 */
	private $order_service;

	/**
	 * receipt_service
	 *
	 * @var WC_Payments_In_Person_Payments_Receipts_Service&MockObject
	 */
	private $mock_receipt_service;

	/**
	 * mock_wcpay_gateway
	 *
	 * @var WC_Payment_Gateway_WCPay&MockObject
	 */
	private $mock_wcpay_gateway;

	/**
	 * Mock customer service
	 *
	 * @var WC_Payments_Customer_Service&MockObject
	 */
	private $mock_customer_service;

	/**
	 * Mock database cache
	 *
	 * @var Database_Cache&MockObject
	 */
	private $mock_database_cache;

	/**
	 * Mock onboarding service.
	 *
	 * @var WC_Payments_Onboarding_Service&MockObject
	 */
	private $mock_onboarding_service;

	/**
	 * Mock token service.
	 *
	 * @var WC_Payments_Token_Service&MockObject
	 */
	private $mock_token_service;

	/**
	 * @var array
	 */
	private $event_body;

	/**
	 * @var WC_Order&MockObject
	 */
	private $mock_order;

	/**
	 * @var WC_Payments_API_Client&MockObject
	 */
	private $mock_api_client;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		/** @var WC_Payments_API_Client|MockObject $mock_api_client */
		$this->mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->getMock();

		$this->order_service = $this->getMockBuilder( 'WC_Payments_Order_Service' )
			->setConstructorArgs( [ $this->createMock( WC_Payments_API_Client::class ) ] )
			->onlyMethods(
				[
					'get_wcpay_refund_id_for_order',
					'add_note_and_metadata_for_created_refund',
					'create_refund_for_order',
					'mark_terminal_payment_failed',
					'handle_insufficient_balance_for_refund',
					'handle_failed_refund',
				]
			)
			->getMock();

		$this->mock_db_wrapper = $this->getMockBuilder( WC_Payments_DB::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'order_from_charge_id', 'order_from_intent_id', 'order_from_order_id' ] )
			->getMock();

		$this->mock_remote_note_service = $this->createMock( WC_Payments_Remote_Note_Service::class );

		$this->mock_receipt_service = $this->createMock( WC_Payments_In_Person_Payments_Receipts_Service::class );

		$this->mock_wcpay_gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );

		$this->mock_customer_service = $this->createMock( WC_Payments_Customer_Service::class );

		$this->mock_database_cache = $this->createMock( Database_Cache::class );

		$this->mock_onboarding_service = $this->createMock( WC_Payments_Onboarding_Service::class );

		$this->mock_token_service = $this->createMock( WC_Payments_Token_Service::class );

		/** @var WC_Payments_Account&MockObject $mock_account */
		$mock_account                     = $this->createMock( WC_Payments_Account::class );
		$this->webhook_processing_service = $this->create_webhook_processor(
			$this->mock_api_client,
			$this->mock_db_wrapper,
			$this->order_service,
			$mock_account
		);

		// Build the event body data.
		$event_object = [];

		$event_data           = [];
		$event_data['object'] = $event_object;

		$this->event_body         = [ 'id' => uniqid( 'evt_' ) ];
		$this->event_body['data'] = $event_data;

		$this->mock_order = $this->createMock( WC_Order::class );
		$this->mock_order
			->expects( $this->any() )
			->method( 'get_id' )
			->willReturn( 1234 );
		WC_Payments::mode()->live();
	}

	/**
	 * Build the processor with the collaborators selected by each case.
	 *
	 * @param WC_Payments_API_Client    $api_client    Client that decodes payment intents.
	 * @param WC_Payments_DB            $db            Order lookup service.
	 * @param WC_Payments_Order_Service $order_service Order reconciliation service.
	 * @param WC_Payments_Account       $account       Account service.
	 */
	private function create_webhook_processor( WC_Payments_API_Client $api_client, WC_Payments_DB $db, WC_Payments_Order_Service $order_service, WC_Payments_Account $account ): WC_Payments_Webhook_Processing_Service {
		return new WC_Payments_Webhook_Processing_Service(
			$api_client,
			$db,
			$account,
			$this->mock_remote_note_service,
			$order_service,
			$this->mock_receipt_service,
			$this->mock_wcpay_gateway,
			$this->mock_database_cache,
			$this->mock_onboarding_service,
			$this->mock_token_service
		);
	}

	/**
	 * Use production order lookup, intent decoding and WooCommerce persistence.
	 */
	private function use_persisted_webhook_orders(): void {
		$this->webhook_processing_service = $this->create_webhook_processor(
			WC_Payments::get_payments_api_client(),
			new WC_Payments_DB(),
			WC_Payments::get_order_service(),
			WC_Payments::get_account_service()
		);
	}

	/**
	 * Let the webhook enqueue real jobs. WordPress rolls back the rows, while the
	 * scheduler service's in-memory deduplication state needs explicit restoration.
	 *
	 * @param int    $order_id  Order that owns the fee jobs.
	 * @param string $intent_id Payment intent that owns the fee jobs.
	 */
	private function process_webhook_with_isolated_fee_scheduler( int $order_id, string $intent_id ): void {
		$scheduler            = WC_Payments::get_action_scheduler_service();
		$scheduled_in_request = new ReflectionProperty( WC_Payments_Action_Scheduler_Service::class, 'scheduled_in_request' );
		if ( PHP_VERSION_ID < 80100 ) {
			$scheduled_in_request->setAccessible( true );
		}
		$previous_jobs = $scheduled_in_request->getValue( $scheduler );
		$request_jobs  = $previous_jobs;
		if ( $request_jobs ) {
			$args = [
				'order_id'     => $order_id,
				'intent_id'    => $intent_id,
				'is_test_mode' => WC_Payments::mode()->is_test(),
			];
			foreach ( [ WC_Payments_Order_Service::ADD_FEE_BREAKDOWN_TO_ORDER_NOTES, WC_Payments_Order_Service::ADD_FEE_BREAKDOWN_TO_ORDER_NOTES_FALLBACK ] as $hook ) {
				$key = md5( (string) wp_json_encode( [ $hook, $args, WC_Payments_Action_Scheduler_Service::GROUP_ID ] ) );
				unset( $request_jobs[ $key ] );
			}
		}

		try {
			$scheduled_in_request->setValue( $scheduler, $request_jobs );
			$this->webhook_processing_service->process( $this->event_body );
		} finally {
			$scheduled_in_request->setValue( $scheduler, $previous_jobs );
		}
	}

	/**
	 * Test processing a webhook that requires no action.
	 */
	public function test_unknown_webhook_is_delivered_without_creating_a_note() {
		$this->event_body['type']     = 'unknown.webhook.event';
		$this->event_body['livemode'] = true;
		$this->event_body['data']     = [
			'title'   => 'test',
			'content' => 'hello',
		];
		$this->mock_remote_note_service->expects( $this->never() )->method( 'put_note' );

		$before   = 'woocommerce_payments_before_webhook_delivery';
		$after    = 'woocommerce_payments_after_webhook_delivery';
		$observed = [];
		$callback = static function ( string $type, array $event ) use ( &$observed ) {
			$observed[] = [ current_action(), $type, $event ];
		};

		add_action( $before, $callback, 10, 2 );
		add_action( $after, $callback, 10, 2 );
		try {
			$this->webhook_processing_service->process( $this->event_body );
		} finally {
			remove_action( $before, $callback );
			remove_action( $after, $callback );
		}

		$this->assertSame(
			[
				[ 'woocommerce_payments_before_webhook_delivery', 'unknown.webhook.event', $this->event_body ],
				[ 'woocommerce_payments_after_webhook_delivery', 'unknown.webhook.event', $this->event_body ],
			],
			$observed
		);
	}

	/**
	 * Test a webhook with no type property.
	 */
	public function test_webhook_with_no_type_property() {

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'type not found in array' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a webhook with a live event for a gateway in test mode.
	 */
	public function test_webhook_with_live_event_and_test_gateway() {
		$this->event_body['type']     = 'wcpay.notification';
		$this->event_body['livemode'] = true;
		$this->event_body['data']     = [
			'title'   => 'test',
			'content' => 'hello',
		];

		WC_Payments::mode()->test();

		$this->mock_remote_note_service
			->expects( $this->never() )
			->method( 'put_note' )
			->with(
				[
					'title'   => 'test',
					'content' => 'hello',
				]
			);

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a webhook with no object property.
	 */
	public function test_webhook_with_no_object_property() {
		// Setup test request data.
		$this->event_body['type']     = 'charge.refund.updated';
		$this->event_body['livemode'] = true;
		unset( $this->event_body['data']['object'] );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'object not found in array' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a webhook with no data property.
	 */
	public function test_webhook_with_no_data_property() {
		// Setup test request data.
		$this->event_body['type']     = 'charge.refund.updated';
		$this->event_body['livemode'] = true;
		unset( $this->event_body['data'] );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'data not found in array' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a failed refund without matched WC Refunds.
	 */
	public function test_failed_refund_update_webhook_without_matched_wc_refund() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'   => 'failed',
			'charge'   => 'test_charge_id',
			'id'       => 'test_refund_id',
			'amount'   => 999,
			'currency' => 'gbp',
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'handle_failed_refund' )
			->with( $this->mock_order, 'test_refund_id', 999, 'gbp', null );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a failed refund with matched WC Refunds.
	 */
	public function test_failed_refund_update_webhook_with_matched_wc_refund() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'   => 'failed',
			'charge'   => 'test_charge_id',
			'id'       => 'test_refund_id',
			'amount'   => 999,
			'currency' => 'usd',
		];

		$mock_refund_1 = $this->createMock( WC_Order_Refund::class );
		$mock_refund_2 = $this->createMock( WC_Order_Refund::class );
		$this->order_service
			->expects( $this->exactly( 2 ) )
			->method( 'get_wcpay_refund_id_for_order' )
			->withConsecutive(
				[ $mock_refund_1 ],
				[ $mock_refund_2 ]
			)->willReturnOnConsecutiveCalls(
				'another_test_refund_id',
				'test_refund_id'
			);

		$this->mock_order->method( 'get_refunds' )->willReturn(
			[
				$mock_refund_1,
				$mock_refund_2,
			]
		);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'handle_failed_refund' )
			->with( $this->mock_order, 'test_refund_id', 999, 'usd', $mock_refund_2 );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a refund update with status `cancelled`
	 */
	public function test_cancelled_refund_update_webhook_with_matched_wc_refund() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'   => Refund_Status::CANCELED,
			'charge'   => 'test_charge_id',
			'id'       => 'test_refund_id',
			'amount'   => 999,
			'currency' => 'usd',
		];

		$mock_refund_1 = $this->createMock( WC_Order_Refund::class );
		$mock_refund_2 = $this->createMock( WC_Order_Refund::class );
		$this->order_service
			->expects( $this->exactly( 2 ) )
			->method( 'get_wcpay_refund_id_for_order' )
			->withConsecutive(
				[ $mock_refund_1 ],
				[ $mock_refund_2 ]
			)->willReturnOnConsecutiveCalls(
				'another_test_refund_id',
				'test_refund_id'
			);

		$this->mock_order->method( 'get_refunds' )->willReturn(
			[
				$mock_refund_1,
				$mock_refund_2,
			]
		);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'handle_failed_refund' )
			->with( $this->mock_order, 'test_refund_id', 999, 'usd', $mock_refund_2, true );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a failed refund update webhook with insufficient funds.
	 */
	public function test_failed_refund_update_webhook_with_insufficient_funds() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'         => 'failed',
			'charge'         => 'charge_id',
			'id'             => 'test_refund_id',
			'amount'         => 999,
			'currency'       => 'gbp',
			'failure_reason' => 'insufficient_funds',
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'handle_failed_refund' )
			->with( $this->mock_order, 'test_refund_id', 999, 'gbp', null, false, 'insufficient_funds' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a refund does not set failed meta.
	 */
	public function test_succeeded_refund_update_webhook_without_matched_wc_refund() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'   => Refund_Status::SUCCEEDED,
			'charge'   => 'test_charge_id',
			'id'       => 'test_refund_id',
			'amount'   => 999,
			'currency' => 'usd',
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->never() )
			->method( 'add_note_and_metadata_for_created_refund' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a valid failed refund update webhook.
	 */
	public function test_succeeded_refund_update_webhook_with_matched_wc_refund() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'              => 'succeeded',
			'charge'              => 'test_charge_id',
			'id'                  => 'test_refund_id',
			'amount'              => 999,
			'currency'            => 'usd',
			'balance_transaction' => 'txn_balance_transaction',
		];

		$mock_refund_1 = $this->createMock( WC_Order_Refund::class );
		$mock_refund_2 = $this->createMock( WC_Order_Refund::class );
		$this->order_service
			->expects( $this->exactly( 2 ) )
			->method( 'get_wcpay_refund_id_for_order' )
			->withConsecutive(
				[ $mock_refund_1 ],
				[ $mock_refund_2 ]
			)->willReturnOnConsecutiveCalls(
				'another_test_refund_id',
				'test_refund_id'
			);

		$this->mock_order->method( 'get_refunds' )->willReturn(
			[
				$mock_refund_1,
				$mock_refund_2,
			]
		);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'add_note_and_metadata_for_created_refund' )
			->with( $this->mock_order, $mock_refund_2, 'test_refund_id', 'txn_balance_transaction' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test a failed refund update webhook with an unknown charge ID.
	 */
	public function test_failed_refund_update_webhook_with_unknown_charge_id() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'   => 'failed',
			'charge'   => 'unknown_charge_id',
			'id'       => 'test_refund_id',
			'amount'   => 999,
			'currency' => 'gbp',
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'unknown_charge_id' )
			->willReturn( false );

		$this->expectException( Invalid_Payment_Method_Exception::class );
		$this->expectExceptionMessage( 'Could not find order via charge ID: unknown_charge_id' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Test an invalid status refund update webhook
	 */
	public function test_invalid_status_refund_update_webhook_throws_exceptions() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.refund.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'status'   => 'invalid_status',
			'charge'   => 'test_charge_id',
			'id'       => 'test_refund_id',
			'amount'   => 999,
			'currency' => 'gbp',
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'Invalid refund update status: invalid_status' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a remote note webhook handles service exceptions.
	 */
	public function test_remote_note_fails_returns_expected_webhook_exception() {
		// Setup test request data.
		$this->event_body['type']     = 'wcpay.notification';
		$this->event_body['livemode'] = true;
		$this->event_body['data']     = [
			'foo' => 'bar',
		];
		$this->mock_remote_note_service
			->expects( $this->once() )
			->method( 'put_note' )
			->willThrowException( new Rest_Request_Exception( 'Invalid note.' ) );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'Invalid note.' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * The delivery hooks bracket notification handling even if both callbacks throw.
	 */
	public function test_action_hook_exception_returns_response() {
		$before   = 'woocommerce_payments_before_webhook_delivery';
		$after    = 'woocommerce_payments_after_webhook_delivery';
		$observed = [];
		$callback = static function ( string $event_type, array $event ) use ( &$observed ) {
			$observed[] = [ current_action(), $event_type, $event ];
			throw new Exception( 'Extension webhook callback failed' );
		};

		// Setup test request data.
		$this->event_body['type']     = 'wcpay.notification';
		$this->event_body['livemode'] = true;
		$this->event_body['data']     = [
			'title'   => 'test',
			'content' => 'hello',
		];
		$this->mock_remote_note_service
			->expects( $this->once() )
			->method( 'put_note' )
			->willReturnCallback(
				static function ( array $note ) use ( &$observed ): bool {
					$observed[] = [ 'put_note', $note ];
					return true;
				}
			);

		$hooks         = &$GLOBALS['wp_filter'];
		$action_counts = &$GLOBALS['wp_actions'];
		$active_hooks  = &$GLOBALS['wp_current_filter'];
		$saved_hooks   = $hooks;
		$saved_counts  = $action_counts;
		$saved_active  = $active_hooks;
		try {
			// Use fresh hooks so an earlier throwing extension cannot preempt these observers.
			unset( $hooks[ $before ], $hooks[ $after ] );
			add_action( $before, $callback, 10, 2 );
			add_action( $after, $callback, 10, 2 );
			$this->webhook_processing_service->process( $this->event_body );
		} finally {
			// WordPress leaves a throwing action on the active stack.
			$hooks         = $saved_hooks;
			$action_counts = $saved_counts;
			$active_hooks  = $saved_active;
		}

		$expected = [
			[ 'woocommerce_payments_before_webhook_delivery', 'wcpay.notification', $this->event_body ],
			[ 'put_note', $this->event_body['data'] ],
			[ 'woocommerce_payments_after_webhook_delivery', 'wcpay.notification', $this->event_body ],
		];
		$this->assertJsonStringEqualsJsonString( wp_json_encode( $expected ), wp_json_encode( $observed ) );
	}

	/**
	 * A payment from a WooPayments attempt made before another gateway took the order over leaves the order
	 * alone, and the merchant gets a note naming it so they can refund it.
	 */
	public function test_payment_intent_succeeded_ignores_an_attempt_from_before_another_gateway_took_the_order() {
		$order = $this->create_order_taken_over_by_another_gateway();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*ch_late_payment.*after this order was paid with another payment, so the order was not updated/', $this->get_order_notes_text( $order ) );
	}

	/**
	 * When the takeover could not cancel the earlier attempt, its payment can succeed on an order the other
	 * gateway hasn't paid. That gateway may still be taking its own payment, so the order keeps its status, and
	 * the note asks the merchant to check it before keeping or refunding this payment.
	 *
	 * @dataProvider provider_unpaid_order_statuses
	 *
	 * @param string $status          The status the order is in when the payment succeeds.
	 * @param string $expected_status The order's status afterwards.
	 */
	public function test_payment_intent_succeeded_leaves_an_unpaid_order_for_an_attempt_from_before_another_gateway_took_it( string $status, string $expected_status ) {
		$order = $this->create_order_taken_over_by_another_gateway( $status );
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_status, $order->get_status() );
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_charge_id' ) );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*ch_late_payment.*switched to another payment method.*If that payment method has paid or authorized this order, refund this payment/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * A redelivered event for a late payment the order already records leaves the order with a single note.
	 */
	public function test_payment_intent_succeeded_notes_a_late_payment_once_when_the_event_is_redelivered() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PENDING );
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );
		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_wcpay_superseded_payment_succeeded' ) );
		$this->assertSame( 1, substr_count( $this->get_order_notes_text( $order ), 'switched to another payment method' ) );
	}

	/**
	 * A payment that completes after the order was paid with another WooPayments payment, such as a 3DS
	 * challenge finished after the shopper paid with a second card, leaves the order's payment alone. Refunds
	 * and disputes follow the charge stored on the order. The merchant gets a note naming both payments.
	 */
	public function test_payment_intent_succeeded_keeps_the_payment_of_an_order_settled_with_another_payment() {
		$order = $this->create_order_settled_with_another_payment( Order_Status::PROCESSING, Intent_Status::SUCCEEDED );
		$this->set_up_late_payment_intent_succeeded( $order, time() );
		$this->event_body['data']['object']['charges']['data'][0]['application_fee_amount'] = 99;
		// A recurring order is where the late payment's card would otherwise be saved for renewals.
		$this->mock_wcpay_gateway
			->method( 'is_payment_recurring' )
			->willReturn( true );
		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'ensure_payment_method_token_for_order' );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_order_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'ch_order_payment', $order->get_meta( '_charge_id' ) );
		$this->assertSame( 'pm_order_payment', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '0.74', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 'pi_order_payment', $order->get_transaction_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_wcpay_superseded_payment_succeeded' ) );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*ch_late_payment.*pi_order_payment.*needs a refund/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * An order on hold with an authorized payment is settled too: a late payment does not complete it or
	 * replace the authorization the merchant captures.
	 */
	public function test_payment_intent_succeeded_keeps_the_authorization_of_an_order_on_hold() {
		$order = $this->create_order_settled_with_another_payment( Order_Status::ON_HOLD, Intent_Status::REQUIRES_CAPTURE );
		$this->set_up_late_payment_intent_succeeded( $order, time() );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_order_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'requires_capture', $order->get_meta( '_intention_status' ) );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*needs a refund/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * An order that names another payment, but is not settled with it, is completed by the payment that does
	 * succeed.
	 *
	 * @dataProvider provider_orders_naming_a_payment_they_are_not_settled_with
	 *
	 * @param string $order_status   The order's status.
	 * @param string $intent_status  The stored status of the order's payment.
	 * @param string $transaction_id The order's transaction ID.
	 */
	public function test_payment_intent_succeeded_completes_an_order_not_settled_with_the_payment_it_names( string $order_status, string $intent_status, string $transaction_id ) {
		$order = $this->create_order_settled_with_another_payment( $order_status, $intent_status, $transaction_id );
		$order->add_product( WC_Helper_Product::create_simple_product(), 4 );
		$this->set_up_late_payment_intent_succeeded( $order, time() );

		$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'ch_late_payment', $order->get_meta( '_charge_id' ) );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertStringNotContainsString( 'needs a refund', $this->get_order_notes_text( $order ) );
	}

	/**
	 * The Amazon Pay webhook schedules the merchant's Fee details note.
	 */
	public function test_payment_intent_succeeded_enqueues_amazon_pay_fee_details() {
		$order = $this->create_order_settled_with_another_payment( Order_Status::PENDING, Intent_Status::SUCCEEDED, '' );
		$order->add_product( WC_Helper_Product::create_simple_product(), 4 );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . Payment_Method::AMAZON_PAY );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, 1700000000 );

		$before = time();
		$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );
		$after = time();

		$note_job = as_next_scheduled_action(
			'wcpay_add_fee_breakdown_to_order_notes',
			[
				'order_id'     => $order->get_id(),
				'intent_id'    => 'pi_late_payment',
				'is_test_mode' => false,
			],
			'woocommerce_payments'
		);
		$this->assertIsInt( $note_job );
		$this->assertGreaterThanOrEqual( $before, $note_job );
		$this->assertLessThanOrEqual( $after, $note_job );
	}

	/**
	 * Orders that name a payment they are not settled with.
	 *
	 * @return array
	 */
	public function provider_orders_naming_a_payment_they_are_not_settled_with(): array {
		return [
			// A bank debit is processed for days and can still fail. The payment that does succeed takes the
			// order, so a failed debit can't leave a charged shopper with a Failed order.
			'an order on hold on a payment still being processed' => [ Order_Status::ON_HOLD, Intent_Status::PROCESSING, self::ORDER_INTENT_ID ],
			// As a renewal that copied the payment details of its subscription.
			'an unpaid order carrying a payment it was not paid with' => [ Order_Status::PENDING, Intent_Status::SUCCEEDED, '' ],
		];
	}

	/**
	 * A redelivered event for the extra payment leaves a single note.
	 */
	public function test_payment_intent_succeeded_notes_an_extra_payment_once_when_the_event_is_redelivered() {
		$order = $this->create_order_settled_with_another_payment( Order_Status::PROCESSING, Intent_Status::SUCCEEDED );
		$this->set_up_late_payment_intent_succeeded( $order, time() );

		$this->webhook_processing_service->process( $this->event_body );
		$this->webhook_processing_service->process( $this->event_body );

		$this->assertSame( 1, substr_count( $this->get_order_notes_text( $order ), 'needs a refund' ) );
	}

	/**
	 * An order whose own WooPayments attempt was declined gets the payment that succeeds.
	 *
	 * @dataProvider provider_orders_naming_a_declined_attempt
	 *
	 * @param string $payment_method The order's payment method.
	 * @param string $order_status   The order's status.
	 */
	public function test_payment_intent_succeeded_attaches_the_payment_to_an_order_naming_a_declined_attempt( string $payment_method, string $order_status ) {
		$order = $this->create_webhook_checkout_order();
		$order->add_product( WC_Helper_Product::create_simple_product(), 4 );
		$order->set_payment_method( $payment_method );
		$order->set_status( $order_status );
		$order->update_meta_data( '_intent_id', self::DECLINED_INTENT_ID );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_PAYMENT_METHOD );
		$order->update_meta_data( '_wcpay_mode', 'prod' );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, time() );

		$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'ch_late_payment', $order->get_meta( '_charge_id' ) );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertStringNotContainsString( 'needs a refund', $this->get_order_notes_text( $order ) );
	}

	/**
	 * Orders that still name a declined WooPayments attempt.
	 *
	 * @return array
	 */
	public function provider_orders_naming_a_declined_attempt(): array {
		return [
			// The event can arrive before the checkout request saves its intent on the order.
			'an unpaid order, completed by whichever payment succeeds' => [ WC_Payment_Gateway_WCPay::GATEWAY_ID, Order_Status::FAILED ],
			// Such as a cash on delivery order that kept a declined attempt, collected on a card reader.
			'a paid order whose WooPayments payment never went through' => [ 'cod', Order_Status::PROCESSING ],
		];
	}

	/**
	 * Creates an order that names a WooPayments payment of its own, with the charge and fee recorded for it.
	 *
	 * @param string $status         The order's status.
	 * @param string $intent_status  The stored status of the order's payment.
	 * @param string $transaction_id The order's transaction ID.
	 *
	 * @return WC_Order
	 */
	private function create_order_settled_with_another_payment( string $status, string $intent_status, string $transaction_id = self::ORDER_INTENT_ID ): WC_Order {
		$order = $this->create_order_waiting_on_a_payment( $status, $intent_status );
		$order->set_transaction_id( $transaction_id );
		$order->update_meta_data( '_charge_id', self::ORDER_CHARGE_ID );
		$order->update_meta_data( '_wcpay_transaction_fee', self::ORDER_TRANSACTION_FEE );
		$order->update_meta_data( '_wcpay_mode', 'prod' );
		$order->save();

		return $order;
	}

	/**
	 * An order on hold waits on the payment it names. A retry with the same saved card shares its payment
	 * method with the earlier, declined attempt, whose failure can arrive after the retry was authorized.
	 * A note names both payments, so the merchant can tell why the failure was ignored.
	 */
	public function test_payment_intent_failed_leaves_an_order_on_hold_for_another_payment() {
		$order = $this->create_order_waiting_on_a_payment( Order_Status::ON_HOLD, Intent_Status::REQUIRES_CAPTURE );
		$this->set_up_payment_intent_failed( $order, self::LATE_INTENT_ID );

		$this->webhook_processing_service->process( $this->event_body );
		// Stripe can deliver the same event again.
		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'requires_capture', $order->get_meta( '_intention_status' ) );
		$notes = $this->get_order_notes_text( $order );
		$this->assertSame( 1, substr_count( $notes, 'A WooPayments payment <code>pi_late_payment</code> failed, but this order is on hold for payment <code>pi_order_payment</code>, so the order was not updated.' ) );
		$this->assertStringNotContainsString( 'failed</strong>', $notes );
	}

	/**
	 * The failure of the payment an order is on hold for still fails it, as when a bank debit is returned.
	 */
	public function test_payment_intent_failed_fails_an_order_on_hold_for_that_payment() {
		$order = $this->create_order_waiting_on_a_payment( Order_Status::ON_HOLD, Intent_Status::PROCESSING );
		$this->set_up_payment_intent_failed( $order, self::ORDER_INTENT_ID );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertStringContainsString( 'pi_order_payment', $this->get_order_notes_text( $order ) );
	}

	/**
	 * Records current behavior, not a requirement: only an order on hold ignores the failure of a payment it
	 * no longer names, so a late failure of an earlier attempt still fails a pending order waiting on a
	 * retry's 3DS. Extending the check to pending orders is left to WOOPMNT-6681.
	 */
	public function test_payment_intent_failed_still_fails_a_pending_order_that_names_another_payment() {
		$order = $this->create_order_waiting_on_a_payment( Order_Status::PENDING, Intent_Status::REQUIRES_ACTION );
		$this->set_up_payment_intent_failed( $order, self::LATE_INTENT_ID );

		$this->webhook_processing_service->process( $this->event_body );

		$this->assertSame( 'failed', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * An order on hold that names no WooPayments payment is not waiting on one, so a failure leaves it alone.
	 */
	public function test_payment_intent_failed_leaves_an_order_on_hold_that_names_no_payment() {
		$order = $this->create_order_waiting_on_a_payment( Order_Status::ON_HOLD, '' );
		$order->update_meta_data( '_intent_id', '' );
		$order->save();
		$this->set_up_payment_intent_failed( $order, self::LATE_INTENT_ID );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertStringContainsString( 'A WooPayments payment <code>pi_late_payment</code> failed, but this order is not on hold for it, so the order was not updated.', $this->get_order_notes_text( $order ) );
	}

	/**
	 * A card reader payment's intent is not on the order beforehand, so its failure is handled whatever
	 * payment an order on hold names.
	 */
	public function test_payment_intent_failed_still_handles_a_card_reader_failure_on_an_order_on_hold() {
		$order = $this->create_order_waiting_on_a_payment( Order_Status::ON_HOLD, Intent_Status::REQUIRES_CAPTURE );
		$this->set_up_payment_intent_failed( $order, self::LATE_INTENT_ID );
		$this->event_body['data']['object']['last_payment_error']['payment_method']['type'] = Payment_Method::CARD_PRESENT;
		$this->order_service
			->expects( $this->once() )
			->method( 'mark_terminal_payment_failed' )
			->with( $order, 'pi_late_payment', 'requires_payment_method', 'ch_late_payment', $this->anything() );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Creates a saved pending checkout order for webhook reconciliation.
	 */
	private function create_webhook_checkout_order(): WC_Order {
		$order = new WC_Order();
		$order->set_status( Order_Status::PENDING );
		$order->set_customer_id( 1 );
		$order->set_billing_email( 'admin@example.org' );
		$order->set_created_via( 'checkout' );
		$order->set_total( '50' );

		// Load the real gateway status filters used when WooCommerce completes payment.
		$gateway = WC()->payment_gateways()->payment_gateways()['bacs'];
		$order->set_payment_method( $gateway->id );
		$order->set_payment_method_title( $gateway->get_title() );
		$order->save();

		return $order;
	}

	/**
	 * Creates a WooPayments order that names a payment.
	 *
	 * @param string $status        The order's status.
	 * @param string $intent_status The stored status of the order's payment.
	 *
	 * @return WC_Order
	 */
	private function create_order_waiting_on_a_payment( string $status, string $intent_status ): WC_Order {
		$order = $this->create_webhook_checkout_order();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_transaction_id( self::ORDER_INTENT_ID );
		$order->set_status( $status );
		$order->update_meta_data( '_intent_id', self::ORDER_INTENT_ID );
		$order->update_meta_data( '_payment_method_id', self::ORDER_PAYMENT_METHOD_ID );
		$order->update_meta_data( '_intention_status', $intent_status );
		$order->save();

		return $order;
	}

	/**
	 * Sets up a payment failed event for a card payment made with the order's payment method.
	 *
	 * @param WC_Order $order     The order the event resolves to.
	 * @param string   $intent_id The intent that failed.
	 */
	private function set_up_payment_intent_failed( WC_Order $order, string $intent_id ): void {
		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => $intent_id,
			'object'             => 'payment_intent',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
			'charges'            => [ 'data' => [ [ 'id' => self::LATE_CHARGE_ID ] ] ],
			'last_payment_error' => [
				'code'           => 'card_declined',
				'message'        => 'Your card was declined.',
				'payment_method' => [
					'id'   => self::ORDER_PAYMENT_METHOD_ID,
					'type' => 'card',
				],
			],
			'metadata'           => [ 'order_id' => $order->get_id() ],
		];

		// The intent of an earlier attempt is not on the order, so the order resolves through its ID.
		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->willReturn( null );
		$this->mock_db_wrapper
			->method( 'order_from_order_id' )
			->willReturn( $order );
	}

	public function provider_unpaid_order_statuses(): array {
		return [
			'Pending'   => [ Order_Status::PENDING, 'pending' ],
			'Failed'    => [ Order_Status::FAILED, 'failed' ],
			'On hold'   => [ Order_Status::ON_HOLD, 'on-hold' ],
			'Cancelled' => [ Order_Status::CANCELLED, 'cancelled' ],
		];
	}

	/**
	 * A pending order with a successful payment from before the takeover isn't cancelled as unpaid when the stock
	 * hold runs out, so the shopper isn't charged for a cancelled order.
	 */
	public function test_payment_intent_succeeded_keeps_a_pending_order_from_the_unpaid_order_cancel() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PENDING );
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		/** This filter is documented in WooCommerce's wc_cancel_unpaid_orders(). */
		$this->assertFalse( apply_filters( 'woocommerce_cancel_unpaid_order', true, wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * A payment started after another gateway took the order over, such as an in-person payment, is recorded.
	 */
	public function test_payment_intent_succeeded_records_a_payment_started_after_another_gateway_took_the_order() {
		$order = $this->create_order_taken_over_by_another_gateway();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT + 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pm_late_payment', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_intent_id' ) );
	}

	/**
	 * A new WooPayments attempt after a failed takeover is recorded even when the store's clock puts the
	 * takeover after the intent's creation: the attempt's mode marks it as new. For a method that pays later,
	 * this webhook is what completes the order.
	 *
	 * The new attempt makes WooPayments the order's gateway again. Left on `cod`, Cash on delivery's
	 * `woocommerce_payment_complete_order_status` filter would complete the order wherever that gateway is loaded.
	 */
	public function test_payment_intent_succeeded_records_a_new_attempt_the_clocks_put_before_the_takeover() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PENDING );
		$order->add_product( WC_Helper_Product::create_simple_product(), 4 );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, 'test' );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'processing', $order->get_status() );
	}

	/**
	 * A new attempt left waiting for 3DS can succeed after a declined retry replaced it on the order. With a
	 * store clock ahead of Stripe's it looks older than the takeover, but the order holds no payment that went
	 * through, so the attempt's mode still vouches for it and the shopper isn't left charged on an unpaid order.
	 */
	public function test_payment_intent_succeeded_records_a_new_attempt_a_declined_retry_replaced_on_the_order() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::FAILED );
		$order->add_product( WC_Helper_Product::create_simple_product(), 4 );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, 'test' );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::DECLINED_RETRY_INTENT_ID );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertStringNotContainsString( 'another payment method', $this->get_order_notes_text( $order ) );
	}

	/**
	 * With manual capture on, a later WooPayments payment is only authorized and the order stays on hold,
	 * which WooCommerce doesn't count as paid. An older attempt that succeeds then is noted as coming after
	 * another payment, not after a switch to another payment method: that would point the merchant at the
	 * wrong payment, and they could keep both.
	 */
	public function test_payment_intent_succeeded_notes_an_older_attempt_after_a_later_authorization() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::ON_HOLD );
		$this->put_a_later_authorization_on( $order );
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_later_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'on-hold', $order->get_status() );
		$notes = $this->get_order_notes_text( $order );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*after this order was paid with another payment, so the order was not updated/s', $notes );
		$this->assertStringNotContainsString( 'switched to another payment method', $notes );
	}

	/**
	 * A bank debit retry is still being processed and can fail, so it is not a payment that went through:
	 * another payment for the order that succeeds meanwhile is recorded, even when the store's clock puts it
	 * before the takeover. Skipped, it would be left off the order if the debit failed.
	 */
	public function test_payment_intent_succeeded_records_a_payment_while_a_bank_debit_retry_is_processing() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::ON_HOLD );
		$order->add_product( WC_Helper_Product::create_simple_product(), 4 );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, 'test' );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::BANK_DEBIT_RETRY_INTENT_ID );
		$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, self::BANK_DEBIT_RETRY_INTENT_STATUS );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_late_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertStringNotContainsString( 'another payment method', $this->get_order_notes_text( $order ) );
	}

	/**
	 * An attempt left waiting for 3DS that the order no longer named at the takeover can succeed after a new
	 * WooPayments payment went through. That payment's mode doesn't vouch for it: the order keeps the payment
	 * it holds, so refunds go to the card that paid.
	 */
	public function test_payment_intent_succeeded_ignores_an_older_attempt_after_a_later_woopayments_payment() {
		$order = $this->create_order_taken_over_by_another_gateway();
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, self::LATER_PAYMENT_MODE );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::LATER_PAYMENT_INTENT_ID );
		$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, self::LATER_PAYMENT_INTENT_STATUS );
		$order->update_meta_data( WC_Payments_Order_Service::CHARGE_ID_META_KEY, self::LATER_PAYMENT_CHARGE_ID );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_later_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'ch_later_payment', $order->get_meta( '_charge_id' ) );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*after this order was paid with another payment, so the order was not updated/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * The intent the cleanup removed is known by name, so its payment is ignored even when the store's clock
	 * puts the takeover before the intent's creation.
	 */
	public function test_payment_intent_succeeded_ignores_the_removed_intent_whatever_its_time() {
		$order = $this->create_order_taken_over_by_another_gateway();
		$order->update_meta_data( WC_Payments_Order_Service::SUPERSEDED_INTENT_IDS_META_KEY, [ self::LATE_INTENT_ID ] );
		$order->save();
		$this->set_up_late_payment_intent_succeeded( $order, self::PAYMENT_DETAILS_REMOVED_AT + 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertMatchesRegularExpression( '/pi_late_payment.*after this order was paid with another payment, so the order was not updated/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * Creates an order paid with cash on delivery after a WooPayments attempt, as the cleanup leaves it.
	 *
	 * @param string $status The order's status.
	 *
	 * @return WC_Order
	 */
	private function create_order_taken_over_by_another_gateway( string $status = Order_Status::PROCESSING ): WC_Order {
		$order = $this->create_webhook_checkout_order();
		$order->set_payment_method( 'cod' );
		$order->set_status( $status );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY, (string) self::PAYMENT_DETAILS_REMOVED_AT );
		$order->save();

		return $order;
	}

	/**
	 * Puts a WooPayments payment authorized after the takeover on the order, as manual capture leaves it.
	 *
	 * @param WC_Order $order The order another gateway took over.
	 */
	private function put_a_later_authorization_on( WC_Order $order ): void {
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, self::LATER_PAYMENT_MODE );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::LATER_PAYMENT_INTENT_ID );
		$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, self::LATER_AUTHORIZATION_INTENT_STATUS );
		$order->save();
	}

	/**
	 * Builds a payment_intent.succeeded event for the order, for an intent created at the given time.
	 *
	 * @param WC_Order $order      The order the intent was created for.
	 * @param int      $created_at When the intent was created.
	 */
	private function set_up_late_payment_intent_succeeded( WC_Order $order, int $created_at ): void {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => self::LATE_INTENT_ID,
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'created'  => $created_at,
			'charges'  => [
				'data' => [
					[
						'id'                     => self::LATE_CHARGE_ID,
						'payment_method'         => self::LATE_PAYMENT_METHOD_ID,
						'payment_method_details' => [ 'type' => 'card' ],
					],
				],
			],
			'currency' => 'usd',
			'status'   => Intent_Status::SUCCEEDED,
			'metadata' => [ 'order_id' => $order->get_id() ],
		];

		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->willReturn( $order );

		$this->mock_api_client
			->method( 'deserialize_payment_intention_object_from_array' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'       => self::LATE_INTENT_ID,
						'metadata' => [ 'order_id' => $order->get_id() ],
					]
				)
			);
	}

	/**
	 * Tests that a payment_intent.succeeded event will complete the order.
	 */
	public function test_payment_intent_successful_and_completes_order() {
		$intent_id = 'pi_order_payment';
		$amount    = '15.00';
		$created   = 1700000000;
		$product   = WC_Helper_Product::create_simple_product();

		$sibling = new WC_Order();
		$sibling->set_currency( Currency_Code::EURO );
		$sibling->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$sibling->set_total( $amount );
		$sibling->update_meta_data( '_intent_id', 'pi_unrelated_payment' );
		$sibling->update_meta_data( '_charge_id', 'ch_unrelated_payment' );
		$sibling->save();

		$order = new WC_Order();
		// WooCommerce lists newer orders first. A lookup by meta key alone would select the sibling.
		$order->set_date_created( time() - DAY_IN_SECONDS );
		$order->set_currency( Currency_Code::EURO );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_payment_method_title( 'Card' );
		$order->add_product(
			$product,
			1,
			[
				'subtotal' => $amount,
				'total'    => $amount,
			]
		);
		$order->set_total( $amount );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->save();

		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'            => $intent_id,
			'object'        => 'payment_intent',
			'amount'        => 1500,
			'created'       => $created,
			'client_secret' => '',
			'charges'       => [
				'total_count' => 1,
				'data'        => [
					[
						'id'                     => 'ch_order_payment',
						'amount'                 => 1500,
						'created'                => $created,
						'payment_method'         => 'pm_foo',
						'payment_method_details' => [
							'type' => Payment_Method::LINK,
							'link' => [ 'funding_source_group' => 'lfsg_003' ],
						],
					],
				],
			],
			'currency'      => 'eur',
			'status'        => Intent_Status::SUCCEEDED,
			'metadata'      => [],
		];

		$this->mock_receipt_service->expects( $this->never() )->method( 'send_customer_ipp_receipt_email' );
		$this->mock_wcpay_gateway->expects( $this->never() )->method( 'get_option' );

		$this->use_persisted_webhook_orders();
		$note_query                   = [ 'order_id' => $order->get_id() ];
		$existing_notes               = wp_list_pluck( wc_get_order_notes( $note_query ), 'id', 'id' );
		$payment_method_at_completion = null;
		$capture_title                = static function ( $order_id ) use ( &$payment_method_at_completion ) {
			$rows                         = wc_get_order( $order_id )->get_order_item_totals();
			$payment_method_at_completion = $rows['payment_method']['value'];
		};
		add_action( 'woocommerce_order_status_pending_to_processing', $capture_title, 1 );
		try {
			$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), $intent_id );
		} finally {
			remove_action( 'woocommerce_order_status_pending_to_processing', $capture_title, 1 );
		}

		$this->assertSame( 'Link (bank)', $payment_method_at_completion );

		$paid_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $paid_order->get_status() );
		$this->assertSame( 'pi_order_payment', $paid_order->get_transaction_id() );
		$this->assertSame( 'pi_order_payment', $paid_order->get_meta( '_intent_id' ) );
		$this->assertSame( 'pi_order_payment', $paid_order->get_meta( '_wcpay_completed_intent_id' ) );
		$this->assertSame( 'ch_order_payment', $paid_order->get_meta( '_charge_id' ) );
		$this->assertSame( 'pm_foo', $paid_order->get_meta( '_payment_method_id' ) );
		$this->assertSame( 'eur', $paid_order->get_meta( '_wcpay_intent_currency' ) );
		$this->assertSame( 'succeeded', $paid_order->get_meta( '_intention_status' ) );
		// The webhook pairs the Link details with their charge, even when it arrives before checkout saves the charge.
		$this->assertSame( 'ch_order_payment', $paid_order->get_meta( '_wcpay_payment_method_details_charge_id' ) );
		$this->assertSame(
			[
				'type' => 'link',
				'link' => [ 'funding_source_group' => 'lfsg_003' ],
			],
			$this->order_service->get_payment_method_details_for_current_charge( $paid_order )
		);
		$notes        = wp_list_pluck( wc_get_order_notes( $note_query ), 'content', 'id' );
		$charge_notes = array_filter(
			array_diff_key( $notes, $existing_notes ),
			static function ( string $note ): bool {
				$text = html_entity_decode( wp_strip_all_tags( $note ) );
				return preg_match( '/\bsuccessfully\s+charged\b/u', $text ) && preg_match( '/\bpi_order_payment\b/', $text );
			}
		);
		$this->assertCount( 1, $charge_notes );

		$unrelated_order = wc_get_order( $sibling->get_id() );
		$this->assertSame( 'pending', $unrelated_order->get_status() );
		$this->assertSame( '', $unrelated_order->get_transaction_id() );
		$this->assertSame( 'pi_unrelated_payment', $unrelated_order->get_meta( '_intent_id' ) );
		$this->assertSame( 'ch_unrelated_payment', $unrelated_order->get_meta( '_charge_id' ) );
	}

	/**
	 * A card payment must not show the Link funding source of an earlier attempt in the processing email.
	 *
	 * @dataProvider provider_link_details_saved_before_the_webhook
	 *
	 * @param string $saved_intent_id The intent the order's Link details came from.
	 * @param string $expected_title  The payment method shown when the order completes.
	 */
	public function test_payment_intent_succeeded_keeps_link_details_only_for_the_same_intent( string $saved_intent_id, string $expected_title ) {
		$order = $this->create_webhook_checkout_order();
		$order->add_product( WC_Helper_Product::create_simple_product(), 1 );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_payment_method_title( 'Card' );
		$order->update_meta_data( '_intent_id', $saved_intent_id );
		$order->update_meta_data( '_wcpay_mode', 'prod' );
		$order->save();
		$this->order_service->store_payment_method_details(
			$order,
			[
				'type' => Payment_Method::LINK,
				'link' => [ 'funding_source_group' => 'lfsg_003' ],
			]
		);
		$this->set_up_late_payment_intent_succeeded( $order, time() );

		$payment_method_at_completion = null;
		$capture_title                = static function ( $order_id ) use ( &$payment_method_at_completion ) {
			$rows                         = wc_get_order( $order_id )->get_order_item_totals();
			$payment_method_at_completion = $rows['payment_method']['value'];
		};
		add_action( 'woocommerce_order_status_pending_to_processing', $capture_title, 1 );
		try {
			$this->process_webhook_with_isolated_fee_scheduler( $order->get_id(), self::LATE_INTENT_ID );
		} finally {
			remove_action( 'woocommerce_order_status_pending_to_processing', $capture_title, 1 );
		}

		$this->assertSame( $expected_title, $payment_method_at_completion );
	}

	/**
	 * Link details saved on the order by the succeeding intent or by an earlier one.
	 *
	 * @return array
	 */
	public function provider_link_details_saved_before_the_webhook(): array {
		return [
			'an earlier bank attempt' => [ self::DECLINED_INTENT_ID, 'Card' ],
			'the succeeding intent'   => [ self::LATE_INTENT_ID, 'Link (bank)' ],
		];
	}

	/**
	 * Tests that a payment_intent.succeeded event saves a token before completing a recurring order.
	 */
	public function test_payment_intent_successful_saves_token_before_completing_recurring_order() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_123123123123123',
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_foo',
						'payment_method_details' => [
							'type' => 'card',
						],
					],
				],
			],
			'currency' => 'eur',
			'status'   => Intent_Status::SUCCEEDED,
			'metadata' => [],
		];
		$user                               = new WP_User( self::factory()->user->create() );
		$token_saved                        = false;

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => 1500,
						'currency'               => 'eur',
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_user' )
			->willReturn( $user );
		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->method( 'get_currency' )
			->willReturn( Currency_Code::EURO );

		$this->mock_order
			->method( 'has_status' )
			->willReturn( false );
		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );
		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );
		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' )
			->willReturnCallback(
				function () use ( &$token_saved ) {
					$this->assertTrue( $token_saved );
				}
			);

		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'is_payment_recurring' )
			->with( 1234 )
			->willReturn( true );
		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'ensure_payment_method_token_for_order' )
			->with( $this->mock_order, 'pm_foo', $user )
			->willReturnCallback(
				function () use ( &$token_saved ) {
					$token_saved = true;
				}
			);

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Pins a deliberate narrowing: a paid order with no token also skips the webhook save,
	 * leaving recovery to the renewal-time repair.
	 */
	public function test_payment_intent_successful_skips_token_save_when_order_paid_without_token() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_123123123123123',
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_foo',
						'payment_method_details' => [
							'type' => 'card',
						],
					],
				],
			],
			'currency' => 'eur',
			'status'   => Intent_Status::SUCCEEDED,
			'metadata' => [],
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );
		$this->mock_order
			->method( 'has_status' )
			->willReturn( false );
		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );
		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );
		$this->mock_order
			->method( 'is_paid' )
			->willReturn( true );
		$this->mock_order
			->method( 'get_payment_tokens' )
			->willReturn( [] );

		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'is_payment_recurring' )
			->with( 1234 )
			->willReturn( true );
		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'ensure_payment_method_token_for_order' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a recurring payment_intent.succeeded event handles an expanded intent payment method fallback.
	 */
	public function test_payment_intent_successful_saves_token_from_expanded_intent_payment_method() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'pi_123123123123123',
			'object'         => 'payment_intent',
			'amount'         => 1500,
			'charges'        => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method_details' => [
							'type' => 'card',
						],
					],
				],
			],
			'currency'       => 'eur',
			'payment_method' => [
				'id'     => 'pm_expanded',
				'object' => 'payment_method',
			],
			'status'         => Intent_Status::SUCCEEDED,
			'metadata'       => [],
		];
		$user                               = new WP_User( self::factory()->user->create() );
		$stored_payment_method_id           = null;

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => 1500,
						'currency'               => 'eur',
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_user' )
			->willReturn( $user );
		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->method( 'get_currency' )
			->willReturn( Currency_Code::EURO );

		$this->mock_order
			->method( 'has_status' )
			->willReturn( false );
		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );
		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );
		$this->mock_order
			->expects( $this->atLeastOnce() )
			->method( 'update_meta_data' )
			->willReturnCallback(
				function ( $key, $value ) use ( &$stored_payment_method_id ) {
					if ( '_payment_method_id' === $key ) {
						$stored_payment_method_id = $value;
					}
				}
			);
		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'is_payment_recurring' )
			->with( 1234 )
			->willReturn( true );
		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'ensure_payment_method_token_for_order' )
			->with( $this->mock_order, 'pm_expanded', $user );

		$this->webhook_processing_service->process( $this->event_body );

		$this->assertSame( 'pm_expanded', $stored_payment_method_id );
	}

	/**
	 * Tests that token repair notes when a webhook replaces an existing subscription token.
	 */
	public function test_payment_intent_successful_notes_when_token_repair_replaces_existing_token() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_123123123123123',
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_new',
						'payment_method_details' => [
							'type' => 'card',
						],
					],
				],
			],
			'currency' => 'eur',
			'status'   => Intent_Status::SUCCEEDED,
			'metadata' => [],
		];
		$user                               = new WP_User( self::factory()->user->create() );
		$token                              = $this->createMock( WC_Payment_Token::class );
		$repair_note_added                  = false;

		$token
			->method( 'get_id' )
			->willReturn( 22 );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => 1500,
						'currency'               => 'eur',
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_user' )
			->willReturn( $user );
		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->method( 'get_currency' )
			->willReturn( Currency_Code::EURO );

		$this->mock_order
			->method( 'has_status' )
			->willReturn( false );
		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );
		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );
		$this->mock_order
			->method( 'get_payment_tokens' )
			->willReturn( [ 11 ] );
		$this->mock_order
			->method( 'add_order_note' )
			->willReturnCallback(
				function ( $note ) use ( &$repair_note_added ) {
					if ( false !== strpos( $note, 'updated the subscription payment method token from token #11 to #22' ) ) {
						$repair_note_added = true;
					}
				}
			);
		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'is_payment_recurring' )
			->with( 1234 )
			->willReturn( true );
		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'ensure_payment_method_token_for_order' )
			->with( $this->mock_order, 'pm_new', $user )
			->willReturn( $token );

		$this->webhook_processing_service->process( $this->event_body );

		$this->assertTrue( $repair_note_added );
	}

	/**
	 * Tests that a recurring payment_intent.succeeded event completes the order when token saving fails.
	 */
	public function test_payment_intent_successful_completes_recurring_order_when_token_saving_fails() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_123123123123123',
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_foo',
						'payment_method_details' => [
							'type' => 'card',
						],
					],
				],
			],
			'currency' => 'eur',
			'status'   => Intent_Status::SUCCEEDED,
			'metadata' => [],
		];
		$user                               = new WP_User( self::factory()->user->create() );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => 1500,
						'currency'               => 'eur',
						'status'                 => Intent_Status::SUCCEEDED,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_user' )
			->willReturn( $user );
		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'add_order_note' )
			->withConsecutive(
				[ $this->stringContains( 'Unable to save payment method for subscription.' ) ],
				[ $this->stringContains( 'A payment of' ) ]
			);
		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->method( 'get_currency' )
			->willReturn( Currency_Code::EURO );

		$this->mock_order
			->method( 'has_status' )
			->willReturn( false );
		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );
		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );
		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'is_payment_recurring' )
			->with( 1234 )
			->willReturn( true );
		$this->mock_wcpay_gateway
			->expects( $this->once() )
			->method( 'ensure_payment_method_token_for_order' )
			->with( $this->mock_order, 'pm_foo', $user )
			->willThrowException( new Exception( 'Unable to save payment method for subscription.' ) );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.succeeded event will ignore the order due to key mismatch.
	 */
	public function test_payment_intent_successful_ignores_order_due_to_key_mismatch() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_123123123123123', // payment_intent's ID.
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id' => 'py_123123123123123',
					],
				],
			],
			'currency' => 'eur',
			'metadata' => [
				'order_key' => 'abcd',
			],
		];

		$this->mock_order->expects( $this->any() )
			->method( 'get_order_key' )
			->willReturn( 'xyz' );

		$this->mock_order->expects( $this->never() )->method( 'update_meta_data' );
		$this->mock_order->expects( $this->never() )->method( 'save' );
		$this->mock_order->expects( $this->never() )->method( 'payment_complete' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.succeeded event will add relevant metadata.
	 *
	 * @dataProvider provider_payment_intent_successful_fee_data
	 *
	 * @param int    $amount               The charge amount, in cents.
	 * @param array  $fee_data             The charge's fee fields.
	 * @param float  $expected_fee         The fee saved on the order.
	 * @param string $expected_fee_currency The fee currency saved on the order.
	 * @param float  $expected_net         The net saved on the order.
	 */
	public function test_payment_intent_successful_adds_relevant_metadata( int $amount, array $fee_data, float $expected_fee, string $expected_fee_currency, float $expected_net ) {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => $id            = 'pi_123123123123123', // payment_intent's ID.
			'object'   => 'payment_intent',
			'amount'   => $amount,
			'charges'  => [
				'data' => [
					array_merge(
						[
							'id'                     => $charge_id         = 'py_123123123123123',
							'payment_method'         => $payment_method_id = 'pm_foo',
							'payment_method_details' => [
								'type' => 'card',
							],
							'captured'               => true,
						],
						$fee_data
					),
				],
			],
			'currency' => $currency      = 'eur',
			'status'   => $intent_status = Intent_Status::SUCCEEDED,
			'metadata' => [],
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => $amount,
						'currency'               => 'eur',
						'status'                 => $intent_status,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_order
			->expects( $this->exactly( 9 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_intent_id', $id ],
				[ '_charge_id', $charge_id ],
				[ '_payment_method_id', $payment_method_id ],
				[ WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, $currency ],
				[ '_wcpay_transaction_fee', $expected_fee ],
				[ '_wcpay_transaction_fee_currency', $expected_fee_currency ],
				[ '_wcpay_net', $expected_net ],
				[ '_wcpay_completed_intent_id', 'pi_mock' ],
				[ '_intention_status', $intent_status ],
			);

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'save' );

		$this->mock_order
			->method( 'get_total' )
			->willReturn( $amount / 100 );

		$this->mock_order
			->method( 'get_currency' )
			->willReturn( Currency_Code::EURO );

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'has_status' )
			->with(
				[
					Order_Status::PROCESSING,
					Order_Status::COMPLETED,
				]
			)
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );

		$this->mock_receipt_service
			->expects( $this->never() )
			->method( 'send_customer_ipp_receipt_email' );

		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'get_option' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	public function provider_payment_intent_successful_fee_data(): array {
		return [
			'Application fee, in the charge currency'   => [ 1500, [ 'application_fee_amount' => 100 ], 1.0, 'EUR', 14.00 ],
			'Fee breakdown, in the settlement currency' => [
				1700,
				[
					'application_fee_amount' => 119,
					'fee_breakdown_v1'       => [
						'totals' => [
							'fee' => [
								'amount'   => 130,
								'currency' => 'usd',
							],
							'net' => [
								'amount'   => 1725,
								'currency' => 'usd',
							],
						],
					],
				],
				1.3,
				'USD',
				17.25,
			],
		];
	}

	/**
	 * Tests that a payment_intent.succeeded event will complete the order even if the intent was not properly attached into the order.
	 */
	public function test_payment_intent_successful_and_completes_order_without_intent_id() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => $id            = 'pi_123123123123123', // payment_intent's ID.
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => $charge_id         = 'py_123123123123123',
						'payment_method'         => $payment_method_id = 'pm_foo',
						'payment_method_details' => [
							'type' => 'card',
						],
					],
				],
			],
			'currency' => $currency      = 'eur',
			'status'   => $intent_status = Intent_Status::SUCCEEDED,
			'metadata' => [ 'order_id' => 'id_1323' ], // Using order_id inside of the intent metadata to find the order.
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => 1500,
						'currency'               => 'eur',
						'status'                 => $intent_status,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_order
			->expects( $this->exactly( 6 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_intent_id', $id ],
				[ '_charge_id', $charge_id ],
				[ '_payment_method_id', $payment_method_id ],
				[ WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, $currency ],
				[ '_wcpay_completed_intent_id', 'pi_mock' ],
				[ '_intention_status', $intent_status ]
			);

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'save' );

			$this->mock_order
				->method( 'get_total' )
				->willReturn( 15.00 );

			$this->mock_order
				->method( 'get_currency' )
				->willReturn( Currency_Code::EURO );

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'has_status' )
			->with(
				[
					Order_Status::PROCESSING,
					Order_Status::COMPLETED,
				]
			)
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( null );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_order_id' )
			->with( 'id_1323' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );

		$this->mock_receipt_service
			->expects( $this->never() )
			->method( 'send_customer_ipp_receipt_email' );

		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'get_option' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.succeeded event will not complete the order
	 * if it is already completed/processed.
	 */
	public function test_payment_intent_successful_when_retrying() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => $id            = 'pi_123123123123123', // payment_intent's ID.
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'             => $charge_id         = 'py_123123123123123',
						'payment_method' => $payment_method_id = 'pm_foo',
					],
				],
			],
			'currency' => $currency      = 'eur',
			'status'   => $intent_status = Intent_Status::SUCCEEDED,
			'metadata' => [],
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'status' => $intent_status,
					]
				)
			);

		$this->mock_order
			->expects( $this->exactly( 4 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_intent_id', $id ],
				[ '_charge_id', $charge_id ],
				[ '_payment_method_id', $payment_method_id ],
				[ WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, $currency ]
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'save' );

		$this->mock_order
			->expects( $this->once() )
			->method( 'has_status' )
			->with(
				[
					Order_Status::PROCESSING,
					Order_Status::COMPLETED,
				]
			)
			->willReturn( true );

		$this->mock_order
			->expects( $this->never() )
			->method( 'payment_complete' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_receipt_service
			->expects( $this->never() )
			->method( 'send_customer_ipp_receipt_email' );

		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'get_option' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.succeeded event for a Stripe Billing invoice records the charge
	 * but leaves the order status to the invoice handlers.
	 */
	public function test_payment_intent_successful_for_invoice_does_not_complete_order() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_invoice123',
			'object'   => 'payment_intent',
			'amount'   => 1000,
			'charges'  => [
				'data' => [
					[
						'id'             => 'ch_invoice123',
						'payment_method' => 'pm_foo',
					],
				],
			],
			'currency' => 'usd',
			'status'   => Intent_Status::SUCCEEDED,
			'invoice'  => 'in_renewal123',
			'metadata' => [],
		];

		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->with( 'pi_invoice123' )
			->willReturn( $order );

		$this->mock_api_client
			->method( 'deserialize_payment_intention_object_from_array' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::SUCCEEDED ] ) );

		$this->webhook_processing_service->process( $this->event_body );

		$stored_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $stored_order->get_status() );
		$this->assertSame( 'ch_invoice123', $stored_order->get_meta( '_charge_id' ) );
	}

	/**
	 * Tests that a payment_intent.succeeded event will complete the order and
	 * send the card reader receipt to the customer.
	 */
	public function test_payment_intent_successful_and_send_card_reader_receipt() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_123123123123123', // payment_intent's ID.
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method_details' => [
							'type' => 'card_present',
						],
					],
				],
			],
			'currency' => 'eur',
			'status'   => $intent_status    = Intent_Status::SUCCEEDED,
			'metadata' => [],
		];

		$mock_merchant_settings = [
			'business_name' => 'Test Business',
			'support_info'  => [
				'address' => [],
				'phone'   => '42424',
				'email'   => 'some@example.com',
			],
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'   => 1500,
						'currency' => 'eur',
						'status'   => $intent_status,
					]
				)
			);

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'has_status' )
			->with(
				[
					Order_Status::PROCESSING,
					Order_Status::COMPLETED,
				]
			)
			->willReturn( false );

			$this->mock_order
				->method( 'get_total' )
				->willReturn( 15.00 );

			$this->mock_order
				->method( 'get_currency' )
				->willReturn( Currency_Code::EURO );

		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );

		$this->mock_receipt_service
			->expects( $this->once() )
			->method( 'send_customer_ipp_receipt_email' )
			->with(
				$this->mock_order,
				$mock_merchant_settings,
				$this->event_body['data']['object']['charges']['data'][0]
			);

		$this->mock_wcpay_gateway
			->expects( $this->exactly( 4 ) )
			->method( 'get_option' )
			->withConsecutive(
				[ 'account_business_name' ],
				[ 'account_business_support_address' ],
				[ 'account_business_support_phone' ],
				[ 'account_business_support_email' ]
			)
			->willReturnOnConsecutiveCalls(
				$mock_merchant_settings['business_name'],
				$mock_merchant_settings['support_info']['address'],
				$mock_merchant_settings['support_info']['phone'],
				$mock_merchant_settings['support_info']['email']
			);

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.succeeded event will save mandate.
	 */
	public function test_payment_intent_successful_and_save_mandate() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => $id            = 'pi_123123123123123', // payment_intent's ID.
			'object'   => 'payment_intent',
			'amount'   => 1500,
			'charges'  => [
				'data' => [
					[
						'id'                     => $charge_id         = 'py_123123123123123',
						'payment_method'         => $payment_method_id = 'pm_foo',
						'payment_method_details' => [
							'card' => [
								'mandate' => $mandate_id = 'mandate_123123123',
							],
							'type' => 'card',
						],
					],
				],
			],
			'currency' => $currency      = 'eur',
			'status'   => $intent_status = Intent_Status::SUCCEEDED,
			'metadata' => [],
		];

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'deserialize_payment_intention_object_from_array' )
			->with( $this->event_body['data']['object'] )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount'                 => 1500,
						'currency'               => 'eur',
						'status'                 => $intent_status,
						'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
					]
				)
			);

		$this->mock_order
			->expects( $this->exactly( 7 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[ '_intent_id', $id ],
				[ '_charge_id', $charge_id ],
				[ '_payment_method_id', $payment_method_id ],
				[ WC_Payments_Utils::ORDER_INTENT_CURRENCY_META_KEY, $currency ],
				[ '_stripe_mandate_id', $mandate_id ],
				[ '_wcpay_completed_intent_id', 'pi_mock' ],
				[ '_intention_status', $intent_status ]
			);

			$this->mock_order
				->method( 'get_total' )
				->willReturn( 15.00 );

			$this->mock_order
				->method( 'get_currency' )
				->willReturn( Currency_Code::EURO );

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'save' );

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'has_status' )
			->with(
				[
					Order_Status::PROCESSING,
					Order_Status::COMPLETED,
				]
			)
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'payment_complete' );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_order
			->method( 'get_meta' )
			->willReturn( '' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		$this->mock_receipt_service
			->expects( $this->never() )
			->method( 'send_customer_ipp_receipt_email' );

		$this->mock_wcpay_gateway
			->expects( $this->never() )
			->method( 'get_option' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event set order status to failed and adds a respective order note.
	 */
	public function test_payment_intent_fails_and_fails_order() {
		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_123123123123123', // Payment method ID.
						'payment_method_details' => [
							'type' => 'us_bank_account',
						],
					],
				],
			],
			'metadata'           => [],
			'last_payment_error' => [
				'message'        => 'error message',
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => 'us_bank_account',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( 'pm_123123123123123' );

			$this->mock_order
				->method( 'get_total' )
				->willReturn( 15.00 );

		$this->mock_order
			->expects( $this->exactly( 5 ) )
			->method( 'has_status' )
			->withConsecutive(
				[ 'on-hold' ],
				[ [ Order_Status::PROCESSING, Order_Status::COMPLETED ] ],
				[ [ Order_Status::PROCESSING, Order_Status::COMPLETED ] ],
				[ [ 'cancelled', 'refunded' ] ],
				[ [ Order_Status::FAILED ] ]
			)
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->stringContains(
					'With the following message: <code>error message</code>'
				)
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'update_status' )
			->with( Order_Status::FAILED );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for an order that was cancelled in the meantime,
	 * for example a webhook delivered late, leaves the order status alone and only adds a note.
	 */
	public function test_payment_intent_fails_on_cancelled_order_keeps_order_status() {
		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_123123123123123', // Payment method ID.
						'payment_method_details' => [
							'type' => Payment_Method::CARD,
						],
					],
				],
			],
			'metadata'           => [],
			'last_payment_error' => [
				'message'        => 'error message',
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => Payment_Method::CARD,
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( 'pm_123123123123123' );

		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		// The order is cancelled: only the cancelled/refunded check matches.
		$this->mock_order
			->method( 'has_status' )
			->willReturnCallback(
				function ( $status ) {
					return [ 'cancelled', 'refunded' ] === $status;
				}
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'arrived after this order was cancelled or refunded, so the order status was not changed' ),
					$this->stringContains( 'With the following message: <code>error message</code>' )
				)
			);

		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event without charges set order status to failed and adds a respective order note.
	 */
	public function test_payment_intent_without_charges_fails_and_fails_order() {
		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => 'card_declined',
				'decline_code'   => 'debit_notification_undelivered',
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => 'us_bank_account',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( 'pm_123123123123123' );

			$this->mock_order
				->method( 'get_total' )
				->willReturn( 15.00 );

		$this->mock_order
			->expects( $this->exactly( 5 ) )
			->method( 'has_status' )
			->withConsecutive(
				[ 'on-hold' ],
				[ [ Order_Status::PROCESSING, Order_Status::COMPLETED ] ],
				[ [ Order_Status::PROCESSING, Order_Status::COMPLETED ] ],
				[ [ 'cancelled', 'refunded' ] ],
				[ [ Order_Status::FAILED ] ]
			)
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->stringContains(
					"The customer's bank could not send pre-debit notification for the payment"
				)
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'update_status' )
			->with( Order_Status::FAILED );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a decline that is not retryable
	 * keeps the generic failure message.
	 */
	public function test_payment_intent_fails_with_non_retryable_decline_uses_generic_message() {
		$error_code    = 'payment_intent_payment_attempt_failed';
		$decline_code  = 'generic_decline';
		$error_message = 'error message';

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [
				'data' => [
					[
						'id'                     => 'py_123123123123123',
						'payment_method'         => 'pm_123123123123123', // Payment method ID.
						'payment_method_details' => [
							'type' => 'us_bank_account',
						],
					],
				],
			],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => $error_code,
				'decline_code'   => $decline_code,
				'message'        => $error_message,
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => 'us_bank_account',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( 'pm_123123123123123' );

		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->expects( $this->exactly( 5 ) )
			->method( 'has_status' )
			->withConsecutive(
				[ 'on-hold' ],
				[ [ Order_Status::PROCESSING, Order_Status::COMPLETED ] ],
				[ [ Order_Status::PROCESSING, Order_Status::COMPLETED ] ],
				[ [ 'cancelled', 'refunded' ] ],
				[ [ Order_Status::FAILED ] ]
			)
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'With the following message: <code>error message</code>' ),
					$this->logicalNot( $this->stringContains( 'Decline code:' ) )
				)
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'update_status' )
			->with( Order_Status::FAILED );

		$this->mock_order
			->method( 'get_data_store' )
			->willReturn( new \WC_Mock_WC_Data_Store() );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a BNPL payment method adds an order
	 * note with the provider's error details, without changing the order status, so the customer
	 * can retry with a different payment method.
	 */
	public function test_payment_intent_fails_with_bnpl_decline_adds_order_note_without_failing_order() {
		$error_code        = 'payment_intent_payment_attempt_failed';
		$decline_code      = 'klarna_payment_declined';
		$error_message     = 'The customer declined the payment.';
		$doc_url           = 'https://docs.example.com/klarna-decline';
		$payment_method_id = 'pm_123123123123123';

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => $error_code,
				'decline_code'   => $decline_code,
				'message'        => $error_message,
				'doc_url'        => $doc_url,
				'payment_method' => [
					'id'   => $payment_method_id,
					'type' => 'klarna',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( $payment_method_id );

		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->expects( $this->once() )
			->method( 'has_status' )
			->with( [ Order_Status::PROCESSING, Order_Status::COMPLETED ] )
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'A payment of' ),
					$this->stringContains( '<strong>failed</strong> using WooPayments' ),
					$this->stringContains( 'pi_123123123123123' ),
					$this->stringContains( 'With the following message: <code>The customer declined the payment.</code>' ),
					$this->stringContains( 'Decline code: <code>klarna_payment_declined</code>' ),
					$this->stringContains( '<a href="https://docs.example.com/klarna-decline" target="_blank" rel="noopener noreferrer">More information</a>' )
				)
			);

		// The order is left pending so the customer can retry with a different payment method.
		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a BNPL payment method without a decline
	 * code or doc URL, e.g. when the provider's payment session expires, adds an order note with
	 * the provider's message only, without changing the order status.
	 */
	public function test_payment_intent_fails_with_bnpl_decline_without_decline_code_and_doc_url() {
		$error_message     = 'The payment session has expired.';
		$payment_method_id = 'pm_123123123123123';

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'message'        => $error_message,
				'payment_method' => [
					'id'   => $payment_method_id,
					'type' => 'klarna',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( $payment_method_id );

		$this->mock_order
			->method( 'get_total' )
			->willReturn( 15.00 );

		$this->mock_order
			->expects( $this->once() )
			->method( 'has_status' )
			->with( [ Order_Status::PROCESSING, Order_Status::COMPLETED ] )
			->willReturn( false );

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'A payment of' ),
					$this->stringContains( '<strong>failed</strong> using WooPayments' ),
					$this->stringContains( 'With the following message: <code>The payment session has expired.</code>' ),
					$this->logicalNot( $this->stringContains( 'Decline code:' ) ),
					$this->logicalNot( $this->stringContains( 'More information' ) )
				)
			);

		// The order is left pending so the customer can retry with a different payment method.
		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a payment method that is neither BNPL
	 * nor actionable adds no order note and does not fail the order.
	 */
	public function test_payment_intent_fails_with_non_bnpl_non_actionable_method_is_ignored() {
		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'message'        => 'The payment session has expired.',
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => 'sepa_debit',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->never() )
			->method( 'get_meta' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'add_order_note' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_db_wrapper
			->expects( $this->never() )
			->method( 'order_from_intent_id' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a BNPL payment method adds no order
	 * note when the intent's payment method is not the order's current payment method.
	 */
	public function test_payment_intent_fails_with_bnpl_decline_and_mismatched_payment_method_adds_no_note() {
		$payment_method_id       = 'pm_999999999999999';
		$order_payment_method_id = 'pm_123123123123123';

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => 'payment_intent_payment_attempt_failed',
				'decline_code'   => 'klarna_payment_declined',
				'message'        => 'The customer declined the payment.',
				'payment_method' => [
					'id'   => $payment_method_id,
					'type' => 'klarna',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( $order_payment_method_id );

		$this->mock_order
			->expects( $this->never() )
			->method( 'has_status' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'add_order_note' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a BNPL payment method adds no order
	 * note when the order has already been paid.
	 */
	public function test_payment_intent_fails_with_bnpl_decline_on_paid_order_adds_no_note() {
		$payment_method_id = 'pm_123123123123123';

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => 'payment_intent_payment_attempt_failed',
				'decline_code'   => 'klarna_payment_declined',
				'message'        => 'The customer declined the payment.',
				'payment_method' => [
					'id'   => $payment_method_id,
					'type' => 'klarna',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_meta' )
			->with( '_payment_method_id' )
			->willReturn( $payment_method_id );

		$this->mock_order
			->expects( $this->once() )
			->method( 'has_status' )
			->with( [ Order_Status::PROCESSING, Order_Status::COMPLETED ] )
			->willReturn( true );

		$this->mock_order
			->expects( $this->never() )
			->method( 'add_order_note' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a payment_intent.payment_failed event for a BNPL payment method adds an order
	 * note even when the order has already failed, e.g. when an abandoned payment retry does
	 * not reset the failed status, without changing the order status.
	 */
	public function test_payment_intent_fails_with_bnpl_decline_on_failed_order_adds_note() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_payment_method_id', 'pm_123123123123123' );
		$order->update_status( Order_Status::FAILED );
		$order->save();

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => 'payment_intent_payment_attempt_failed',
				'decline_code'   => 'klarna_payment_declined',
				'message'        => 'The customer declined the payment.',
				'doc_url'        => 'https://docs.example.com/klarna-decline',
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => 'klarna',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertCount( 1, preg_grep( '/<strong>failed<\/strong> using WooPayments/', $contents ) );
		$this->assertCount( 1, preg_grep( '/Decline code: <code>klarna_payment_declined<\/code>/', $contents ) );

		// Only a note is added; the order stays failed.
		$this->assertSame( Order_Status::FAILED, wc_get_order( $order->get_id() )->get_status() );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests that a re-delivered payment_intent.payment_failed event for a BNPL payment method
	 * does not duplicate the order note, and leaves the order pending.
	 */
	public function test_payment_intent_fails_with_bnpl_decline_does_not_duplicate_the_note() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_payment_method_id', 'pm_123123123123123' );
		$order->save();

		$this->event_body['type']           = 'payment_intent.payment_failed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'                 => 'pi_123123123123123', // Payment_intent's ID.
			'object'             => 'payment_intent',
			'amount'             => 1500,
			'charges'            => [],
			'metadata'           => [],
			'last_payment_error' => [
				'code'           => 'payment_intent_payment_attempt_failed',
				'decline_code'   => 'klarna_payment_declined',
				'message'        => 'The customer declined the payment.',
				'doc_url'        => 'https://docs.example.com/klarna-decline',
				'payment_method' => [
					'id'   => 'pm_123123123123123',
					'type' => 'klarna',
				],
			],
			'currency'           => 'usd',
			'status'             => Intent_Status::REQUIRES_PAYMENT_METHOD,
		];

		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->with( 'pi_123123123123123' )
			->willReturn( $order );

		$this->webhook_processing_service->process( $this->event_body );
		$this->webhook_processing_service->process( $this->event_body );

		$contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertCount( 1, preg_grep( '/<strong>failed<\/strong> using WooPayments/', $contents ) );
		$this->assertSame( Order_Status::PENDING, wc_get_order( $order->get_id() )->get_status() );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests that a dispute created event adds a respective order note.
	 */
	public function test_dispute_created_order_note() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.dispute.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'               => 'test_dispute_id',
			'charge'           => 'test_charge_id',
			'reason'           => 'test_reason',
			'amount'           => 9900,
			'status'           => 'test_status',
			'evidence_details' => [
				'due_by' => 'test_due_by',
			],
		];

		$this->mock_order->method( 'get_currency' )->willReturn( Currency_Code::UNITED_STATES_DOLLAR );

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/Payment has been disputed/'
				)
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'update_status' )
			->with( Order_Status::ON_HOLD );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * A dispute created event for an unknown charge throws a handled exception
	 * rather than fatalling on a null order.
	 */
	public function test_dispute_created_with_unknown_charge_id_throws() {
		$this->event_body['type']           = 'charge.dispute.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'               => 'test_dispute_id',
			'charge'           => 'unknown_charge_id',
			'reason'           => 'test_reason',
			'amount'           => 9900,
			'status'           => 'test_status',
			'evidence_details' => [
				'due_by' => 'test_due_by',
			],
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'unknown_charge_id' )
			->willReturn( false );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'Could not find order via charge ID: unknown_charge_id' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a dispute closed event adds a respective order note.
	 */
	public function test_dispute_closed_order_note() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.dispute.closed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'     => 'test_dispute_id',
			'charge' => 'test_charge_id',
			'status' => 'test_status',
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/Dispute has been closed with status test_status/'
				)
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'update_status' )
			->with( Order_Status::COMPLETED );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a dispute closed event leaves the order alone while another dispute on the same
	 * charge is still open, which requires the event's dispute ID to reach the order service.
	 */
	public function test_dispute_closed_leaves_order_alone_while_sibling_dispute_open() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.dispute.closed';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'     => 'dp_first',
			'charge' => 'test_charge_id',
			'status' => 'won',
		];

		$this->mock_order
			->method( 'get_meta' )
			->willReturn( [ 'dp_first', 'dp_second' ] );

		$this->mock_order
			->expects( $this->never() )
			->method( 'update_status' );

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'add_order_note' )
			->withConsecutive(
				[
					$this->matchesRegularExpression(
						'/was not marked as completed because 1 other dispute on this payment is still open/'
					),
				],
				[
					$this->matchesRegularExpression(
						'/Dispute has been closed with status won.*\(Dispute ID: dp_first\)/'
					),
				]
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a dispute updated event adds a respective order note.
	 */
	public function test_dispute_updated_order_note() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.dispute.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'     => 'test_dispute_id',
			'charge' => 'test_charge_id',
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'Payment dispute has been updated' ),
					$this->stringContains( '(Dispute ID: test_dispute_id)' )
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a dispute funds withdrawn event adds a respective order note.
	 */
	public function test_dispute_funds_withdrawn_order_note() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.dispute.funds_withdrawn';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'     => 'test_dispute_id',
			'charge' => 'test_charge_id',
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/Payment dispute and fees have been deducted from your next payout/'
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a dispute funds reinstated event adds a respective order note.
	 */
	public function test_dispute_funds_reinstated_order_note() {
		// Setup test request data.
		$this->event_body['type']           = 'charge.dispute.funds_reinstated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'     => 'test_dispute_id',
			'charge' => 'test_charge_id',
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/Payment dispute funds have been reinstated/'
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Two disputes on one charge produce the same message, so without the dispute ID
	 * their notes are identical and only the first one is ever recorded.
	 */
	public function test_dispute_updated_records_a_note_per_dispute() {
		$order = WC_Helper_Order::create_order();

		$this->event_body['type']     = 'charge.dispute.funds_withdrawn';
		$this->event_body['livemode'] = true;

		$this->mock_db_wrapper
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $order );

		$this->event_body['data']['object'] = [
			'id'     => 'dp_first',
			'charge' => 'test_charge_id',
		];
		$this->webhook_processing_service->process( $this->event_body );

		$this->event_body['data']['object'] = [
			'id'     => 'dp_second',
			'charge' => 'test_charge_id',
		];
		$this->webhook_processing_service->process( $this->event_body );

		$contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertCount( 2, preg_grep( '/deducted from your next payout/', $contents ) );
		$this->assertCount( 1, preg_grep( '/\(Dispute ID: dp_first\)/', $contents ) );
		$this->assertCount( 1, preg_grep( '/\(Dispute ID: dp_second\)/', $contents ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * A re-delivered event still has to be a no-op for the order timeline, while the
	 * dispute caches get cleared either way — the event fired because data changed.
	 */
	public function test_dispute_updated_redelivery_does_not_duplicate_the_note() {
		$order = WC_Helper_Order::create_order();

		$this->event_body['type']           = 'charge.dispute.funds_withdrawn';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'     => 'dp_first',
			'charge' => 'test_charge_id',
		];

		$this->mock_db_wrapper
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $order );

		$this->mock_database_cache
			->expects( $this->exactly( 2 ) )
			->method( 'delete_dispute_caches' );

		$this->webhook_processing_service->process( $this->event_body );
		$this->webhook_processing_service->process( $this->event_body );

		$contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertCount( 1, preg_grep( '/deducted from your next payout/', $contents ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * The dispute ID is only there to keep notes apart, so an event without one still
	 * has to record its note rather than fail.
	 */
	public function test_dispute_updated_without_dispute_id_still_adds_note() {
		$this->event_body['type']           = 'charge.dispute.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'charge' => 'test_charge_id',
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->logicalAnd(
					$this->stringContains( 'Payment dispute has been updated' ),
					$this->logicalNot( $this->stringContains( 'Dispute ID' ) )
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an early fraud warning created event stores the meta and adds an order note.
	 */
	public function test_early_fraud_warning_created_order_note() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => true,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[
					'_wcpay_early_fraud_warning',
					[
						'efw_id'         => 'issfr_123',
						'efw_actionable' => true,
						'efw_type'       => 'made_with_stolen_card',
						'created'        => 1719800000,
					],
				],
				[ '_wcpay_early_fraud_warning_actionable', 1719800000 ]
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/Payment has received an early fraud warning with reason &quot;Made with stolen card&quot;/'
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that a created event with no `fraud_type` key still stores the warning and adds a
	 * note (without a reason line), rather than aborting webhook processing. `fraud_type` only
	 * drives a descriptive label, so a missing value must degrade gracefully.
	 */
	public function test_early_fraud_warning_created_stores_warning_when_fraud_type_missing() {
		// Setup test request data — note the absent `fraud_type` key.
		$this->event_body['type']           = 'radar.early_fraud_warning.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => true,
			'created'        => 1719800000,
		];

		$this->mock_order
			->expects( $this->exactly( 2 ) )
			->method( 'update_meta_data' )
			->withConsecutive(
				[
					'_wcpay_early_fraud_warning',
					[
						'efw_id'         => 'issfr_123',
						'efw_actionable' => true,
						'efw_type'       => '',
						'created'        => 1719800000,
					],
				],
				[ '_wcpay_early_fraud_warning_actionable', 1719800000 ]
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/Payment has received an early fraud warning\. <a [^>]+>Refunding/'
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an early fraud warning updated event resolves a previously stored warning.
	 */
	public function test_early_fraud_warning_updated_resolves_existing_warning() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => false,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		// Arrange: The order has a previously stored, actionable warning.
		$this->mock_order
			->method( 'get_meta' )
			->with( '_wcpay_early_fraud_warning', true )
			->willReturn(
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => true,
					'efw_type'       => 'made_with_stolen_card',
					'created'        => 1719800000,
				]
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'update_meta_data' )
			->with(
				'_wcpay_early_fraud_warning',
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => false,
					'efw_type'       => 'made_with_stolen_card',
					'created'        => 1719800000,
				]
			);

		$this->mock_order
			->expects( $this->once() )
			->method( 'add_order_note' )
			->with(
				$this->matchesRegularExpression(
					'/The early fraud warning received for this payment is no longer actionable/'
				)
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an early fraud warning updated event is ignored when the store never
	 * received the corresponding created event (e.g. it was skipped because the charge
	 * was already disputed).
	 */
	public function test_early_fraud_warning_updated_is_ignored_without_existing_warning() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => false,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_order
			->expects( $this->never() )
			->method( 'update_meta_data' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'add_order_note' );

		$this->mock_database_cache
			->expects( $this->never() )
			->method( 'delete_early_fraud_warning_caches' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that storing an early fraud warning invalidates the cached warning list.
	 */
	public function test_early_fraud_warning_created_invalidates_warning_orders_cache() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => true,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'delete_early_fraud_warning_caches' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an update leaving the actionable flag untouched does not drop the cache,
	 * since that flag is the only thing the cached list is built from.
	 */
	public function test_early_fraud_warning_updated_keeps_cache_when_actionable_is_unchanged() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => true,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_order
			->method( 'get_meta' )
			->with( '_wcpay_early_fraud_warning', true )
			->willReturn(
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => true,
					'efw_type'       => 'made_with_stolen_card',
					'created'        => 1719800000,
				]
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->mock_database_cache
			->expects( $this->never() )
			->method( 'delete_early_fraud_warning_caches' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that resolving a warning invalidates the cached warning list.
	 */
	public function test_early_fraud_warning_updated_invalidates_cache_when_actionable_changes() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'test_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => false,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_order
			->method( 'get_meta' )
			->with( '_wcpay_early_fraud_warning', true )
			->willReturn(
				[
					'efw_id'         => 'issfr_123',
					'efw_actionable' => true,
					'efw_type'       => 'made_with_stolen_card',
					'created'        => 1719800000,
				]
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->mock_database_cache
			->expects( $this->once() )
			->method( 'delete_early_fraud_warning_caches' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an early fraud warning event for an unknown charge throws.
	 */
	public function test_early_fraud_warning_throws_exception_when_order_not_found() {
		// Setup test request data.
		$this->event_body['type']           = 'radar.early_fraud_warning.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'charge'         => 'unknown_charge_id',
			'payment_intent' => 'pi_123',
			'actionable'     => true,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'unknown_charge_id' )
			->willReturn( false );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'Could not find order via charge ID: unknown_charge_id' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an early fraud warning payload missing a required field throws. Unlike the
	 * optional `fraud_type`, the `charge` reference is load-bearing — without it the order
	 * cannot be resolved, so processing must abort with the standard exception.
	 */
	public function test_early_fraud_warning_throws_exception_when_charge_missing() {
		// Setup test request data — note the absent `charge` key.
		$this->event_body['type']           = 'radar.early_fraud_warning.created';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => 'issfr_123',
			'payment_intent' => 'pi_123',
			'actionable'     => true,
			'fraud_type'     => 'made_with_stolen_card',
			'created'        => 1719800000,
		];

		$this->mock_db_wrapper
			->expects( $this->never() )
			->method( 'order_from_charge_id' );

		$this->expectException( Invalid_Webhook_Data_Exception::class );
		$this->expectExceptionMessage( 'charge not found in array' );

		// Run the test.
		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_full_refund_succeeded(): void {
		[ $refund, $original_item_id ] = $this->process_external_refund( 1800 );

		$this->assertSame( 18.0, (float) $refund->get_amount() );
		$this->assertSame( -18.0, (float) $refund->get_total() );
		$items = $refund->get_items();
		$this->assertCount( 1, $items );
		$item = reset( $items );
		$this->assertSame( $original_item_id, (int) $item->get_meta( '_refunded_item_id' ) );
		$this->assertSame( -2, $item->get_quantity() );
	}

	public function test_process_partial_refund_succeeded(): void {
		[ $refund ] = $this->process_external_refund( 900 );

		$this->assertSame( 9.0, (float) $refund->get_amount() );
		$this->assertSame( -9.0, (float) $refund->get_total() );
		$this->assertSame( [], $refund->get_items() );
	}

	/**
	 * Deliver an external refund for one of two paid orders and read its credit back from WooCommerce.
	 *
	 * @param int $amount Minor units refunded by the payment provider.
	 * @return array{WC_Order_Refund, int} The refund and its original order item ID.
	 */
	private function process_external_refund( int $amount ): array {
		$order_total = '18.00';

		$sibling = new WC_Order();
		$sibling->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$sibling->set_status( Order_Status::PROCESSING );
		$sibling->set_total( $order_total );
		$sibling->update_meta_data( '_charge_id', 'ch_refund_sibling' );
		$sibling->save();

		$order = new WC_Order();
		// WooCommerce lists newer orders first. A lookup by meta key alone would select the sibling.
		$order->set_date_created( time() - DAY_IN_SECONDS );
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_status( Order_Status::PROCESSING );
		$order->set_total( $order_total );
		$order->update_meta_data( '_charge_id', 'ch_external_refund' );

		$item = new WC_Order_Item_Product();
		$item->set_name( 'Test order item' );
		$item->set_quantity( 2 );
		$item->set_subtotal( $order_total );
		$item->set_total( $order_total );
		$order->add_item( $item );
		$order->save();

		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'ch_external_refund',
			'refunds'  => [
				'data' => [
					[
						'id'                  => 're_external_refund',
						'status'              => Refund_Status::SUCCEEDED,
						'amount'              => $amount,
						'currency'            => 'usd',
						'reason'              => 'requested_by_customer',
						'balance_transaction' => 'txn_123',
					],
				],
			],
			'status'   => Intent_Status::SUCCEEDED,
			'amount'   => 1800,
			'currency' => 'usd',
			'captured' => true,
		];

		$this->use_persisted_webhook_orders();
		$this->webhook_processing_service->process( $this->event_body );

		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$this->assertCount( 1, $refunds );
		$refund = reset( $refunds );
		$this->assertSame( $order->get_id(), $refund->get_parent_id() );
		$this->assertSame( 'USD', $refund->get_currency() );
		$this->assertSame( 'requested_by_customer', $refund->get_reason() );
		$this->assertSame( 're_external_refund', $refund->get_meta( '_wcpay_refund_id' ) );
		$this->assertSame( 'txn_123', $refund->get_meta( '_wcpay_refund_transaction_id' ) );
		$this->assertSame( [], wc_get_order( $sibling->get_id() )->get_refunds() );

		return [ $refund, $item->get_id() ];
	}

	public function test_process_refund_ignores_processed_event(): void {
		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'test_charge_id',
			'refunds'  => [
				'data' => [
					[
						'id'                  => 'test_refund_id',
						'amount'              => 1800,
						'currency'            => 'usd',
						'reason'              => 'requested_by_customer',
						'balance_transaction' => 'txn_123',
					],
				],
			],
			'status'   => 'succeeded',
			'amount'   => 1800,
			'currency' => 'usd',
			'captured' => true,
		];

		$this->mock_order
			->expects( $this->never() )
			->method( 'get_total' );

		$this->mock_order
			->expects( $this->never() )
			->method( 'get_items' );

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_refunds' )
			->willReturn(
				[
					$this->createMock( WC_Order_Refund::class ),
				]
			);

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->with( 'test_charge_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'get_wcpay_refund_id_for_order' )
			->willReturn( 'test_refund_id' );

		$this->order_service
			->expects( $this->never() )
			->method( 'create_refund_for_order' );

		$this->order_service
			->expects( $this->never() )
			->method( 'add_note_and_metadata_for_created_refund' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_refund_ignores_event(): void {
		$this->event_body['type'] = 'charge.refunded.updated';

		$this->mock_db_wrapper
			->expects( $this->never() )
			->method( 'order_from_charge_id' );

		$this->order_service
			->expects( $this->never() )
			->method( 'add_note_and_metadata_for_created_refund' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_refund_ignores_failed_refund_event(): void {
		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'test_charge_id',
			'refunds'  => [
				'data' => [
					[
						'id'       => 'test_refund_id',
						'amount'   => 1500,
						'currency' => 'usd',
						'reason'   => 'requested_by_customer',
					],
				],
			],
			'status'   => 'failed',
			'amount'   => 1800,
			'currency' => 'usd',
			'captured' => true,
		];

		$this->mock_db_wrapper
			->expects( $this->never() )
			->method( 'order_from_charge_id' );

		$this->order_service
			->expects( $this->never() )
			->method( 'add_note_and_metadata_for_created_refund' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_refund_throws_when_order_not_found(): void {
		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'test_charge_id',
			'refunds'  => [
				'data' => [
					[
						'id'       => 'test_refund_id',
						'amount'   => 1500,
						'currency' => 'usd',
						'reason'   => 'requested_by_customer',
					],
				],
			],
			'status'   => 'succeeded',
			'amount'   => 1800,
			'currency' => 'usd',
			'captured' => true,
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->willReturn( false );

		$this->expectException( Order_Not_Found_Exception::class );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_refund_throws_with_negative_amount(): void {
		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'test_charge_id',
			'refunds'  => [
				'data' => [
					[
						'id'       => 'test_refund_id',
						'amount'   => 1500,
						'currency' => 'usd',
						'reason'   => 'requested_by_customer',
					],
				],
			],
			'status'   => 'succeeded',
			'amount'   => -1800,
			'currency' => 'usd',
			'captured' => true,
		];

		$this->mock_order
			->expects( $this->never() )
			->method( 'get_total' );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->willReturn( $this->mock_order );

		$this->expectException( Invalid_Webhook_Data_Exception::class );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_refund_throws_with_invalid_refunded_amount(): void {
		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'test_charge_id',
			'refunds'  => [
				'data' => [
					[
						'id'       => 'test_refund_id',
						'amount'   => 4200,
						'currency' => 'usd',
						'reason'   => 'requested_by_customer',
					],
				],
			],
			'status'   => 'succeeded',
			'amount'   => 1800,
			'currency' => 'usd',
			'captured' => true,
		];

		$this->mock_order
			->expects( $this->once() )
			->method( 'get_total' )
			->willReturn( 18 );

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_charge_id' )
			->willReturn( $this->mock_order );

		$this->expectException( Invalid_Webhook_Data_Exception::class );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_refund_ignores_uncaptured_charge(): void {
		$this->event_body['type']           = 'charge.refunded';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'test_charge_id',
			'refunds'  => [
				'data' => [
					[
						'id'                  => 'test_refund_id',
						'status'              => Refund_Status::SUCCEEDED,
						'amount'              => 1800,
						'currency'            => 'usd',
						'reason'              => 'requested_by_customer',
						'balance_transaction' => 'txn_123',
					],
				],
			],
			'status'   => 'succeeded',
			'amount'   => 1800,
			'currency' => 'usd',
			'captured' => false, // Not captured - this is a canceled authorization.
		];

		// The webhook should return early before fetching the order since captured = false.
		$this->mock_db_wrapper
			->expects( $this->never() )
			->method( 'order_from_charge_id' );

		// Refund processing should be skipped for uncaptured charges.
		$this->order_service
			->expects( $this->never() )
			->method( 'get_wcpay_refund_id_for_order' );

		$this->order_service
			->expects( $this->never() )
			->method( 'create_refund_for_order' );

		$this->order_service
			->expects( $this->never() )
			->method( 'add_note_and_metadata_for_created_refund' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * @dataProvider provider_mode_mismatch_detection
	 */
	public function test_mode_mismatch_detection( ?bool $livemode, int $expected_note_count ) {
		$note = [
			'title'   => 'test',
			'content' => 'hello',
			'name'    => 'account-review-required',
		];

		$this->event_body['type'] = 'wcpay.notification';
		$this->event_body['id']   = 'evt_XYZ';
		$this->event_body['data'] = $note;
		if ( ! is_null( $livemode ) ) {
			$this->event_body['livemode'] = $livemode;
		}

		$this->mock_remote_note_service->expects( $this->exactly( $expected_note_count ) )
			->method( 'put_note' )
			->with(
				[
					'title'   => 'test',
					'content' => 'hello',
					'name'    => 'account-review-required',
				]
			);

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function provider_mode_mismatch_detection() {
		return [
			'Live mode webhook is processed.' => [ true, 1 ],
			'Test mode is not processed.'     => [ false, 0 ],
			'No mode proceeds'                => [ null, 1 ],
		];
	}

	public function test_process_throws_exception_when_order_not_found_for_successful_intent_id() {
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['data']['object'] = [
			'id'       => 'unresolvable_intent_id',
			'currency' => 'usd',
			'metadata' => [],
			'charges'  => [
				'data' => [],
			],
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'unresolvable_intent_id' )
			->willReturn( null );

		$this->mock_order
			->expects( $this->never() )
			->method( 'save' );

		$this->expectException( WCPay\Exceptions\Invalid_Payment_Method_Exception::class );
		$this->expectExceptionMessage( 'Could not find order via intent ID: unresolvable_intent_id' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_process_throws_exception_when_refund_found_for_successful_intent_id() {
		$mock_refund                        = $this->createMock( WC_Order_Refund::class );
		$this->event_body['type']           = 'payment_intent.succeeded';
		$this->event_body['data']['object'] = [
			'id'       => 'intent_id',
			'currency' => 'usd',
			'metadata' => [],
			'charges'  => [
				'data' => [],
			],
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->with( 'intent_id' )
			->willReturn( $mock_refund );

		$mock_refund
			->expects( $this->never() )
			->method( 'save' );

		$this->expectException( WCPay\Exceptions\Invalid_Payment_Method_Exception::class );
		$this->expectExceptionMessage( 'Could not find order via intent ID: intent_id' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	public function test_payment_intent_failed_handles_terminal_payment() {
		$this->event_body = [
			'id'       => uniqid( 'evt_' ),
			'type'     => 'payment_intent.payment_failed',
			'livemode' => true,
			'data'     => [
				'object' => [
					'id'                 => 'pi_123',
					'status'             => 'requires_payment_method',
					'created'            => 1706745600,
					'charges'            => [
						'data' => [
							[
								'id'                     => 'ch_123',
								'created'                => 1706745600,
								'payment_method_details' => [ 'type' => 'card_present' ],
							],
						],
					],
					'metadata'           => [],
					'last_payment_error' => [
						'message'        => 'Card declined',
						'payment_method' => [
							'id'   => 'pm_123',
							'type' => Payment_Method::CARD_PRESENT,
						],
					],
				],
			],
		];

		$this->mock_db_wrapper
			->expects( $this->once() )
			->method( 'order_from_intent_id' )
			->willReturn( $this->mock_order );

		$this->order_service
			->expects( $this->once() )
			->method( 'mark_terminal_payment_failed' )
			->with(
				$this->mock_order,
				'pi_123',
				'requires_payment_method',
				'ch_123',
				'With the following message: <code>Card declined</code>'
			);

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an account.updated webhook refreshes account data and clears cached payment methods.
	 */
	public function test_account_updated_webhook() {
		// Setup test request data.
		$this->event_body['type']     = 'account.updated';
		$this->event_body['livemode'] = true;
		$this->event_body['data']     = [
			'object' => [
				'id' => 'acct_test_account_id',
			],
		];

		// Mock expectations.
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account
			->expects( $this->once() )
			->method( 'refresh_account_data' );

		$this->mock_token_service
			->expects( $this->once() )
			->method( 'clear_all_cached_payment_methods' );

		// Create webhook processing service with the mocked account.
		$webhook_processing_service = new WC_Payments_Webhook_Processing_Service(
			$this->mock_api_client,
			$this->mock_db_wrapper,
			$mock_account,
			$this->mock_remote_note_service,
			$this->order_service,
			$this->mock_receipt_service,
			$this->mock_wcpay_gateway,
			$this->mock_database_cache,
			$this->mock_onboarding_service,
			$this->mock_token_service
		);

		// Run the test.
		$webhook_processing_service->process( $this->event_body );
	}

	/**
	 * Tests that an account.deleted webhook cleans up onboarding data, deletes options, and refreshes account data.
	 */
	public function test_account_deleted_webhook() {
		// Setup test request data.
		$this->event_body['type']     = 'account.deleted';
		$this->event_body['livemode'] = true;
		$this->event_body['data']     = [
			'object' => [
				'id' => 'acct_test_account_id',
			],
		];

		update_option( WC_Payments_Account::NOX_PROFILE_OPTION_KEY, 'test_value' );
		update_option( WC_Payments_Account::NOX_ONBOARDING_LOCKED_KEY, 'yes' );

		// Mock expectations.
		$mock_account = $this->createMock( WC_Payments_Account::class );
		$mock_account
			->expects( $this->once() )
			->method( 'refresh_account_data' );

		$this->mock_onboarding_service
			->expects( $this->once() )
			->method( 'cleanup_on_account_reset' );

		// Create webhook processing service with the mocked account.
		$webhook_processing_service = new WC_Payments_Webhook_Processing_Service(
			$this->mock_api_client,
			$this->mock_db_wrapper,
			$mock_account,
			$this->mock_remote_note_service,
			$this->order_service,
			$this->mock_receipt_service,
			$this->mock_wcpay_gateway,
			$this->mock_database_cache,
			$this->mock_onboarding_service,
			$this->mock_token_service
		);

		// Run the test.
		$webhook_processing_service->process( $this->event_body );

		// Verify that the options were deleted.
		// Note: These are integration tests since we can't easily mock WordPress delete_option function
		// but the important behavior (method calls) is tested above.
		$this->assertFalse( get_option( WC_Payments_Account::NOX_PROFILE_OPTION_KEY ) );
		$this->assertFalse( get_option( WC_Payments_Account::NOX_ONBOARDING_LOCKED_KEY ) );
	}

	/**
	 * Tests that an authorization moves a pending order to On hold and links its charge,
	 * for when the shopper leaves before the browser updates the order after 3DS.
	 */
	public function test_amount_capturable_updated_puts_pending_order_on_hold() {
		$order = $this->create_webhook_checkout_order();
		$this->set_up_amount_capturable_updated_event( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'ch_mock', $order->get_meta( '_charge_id' ) );
		$this->assertSame( 'requires_capture', $order->get_meta( '_intention_status' ) );
		$this->assertStringContainsString( 'was <strong>authorized</strong> using WooPayments', $this->get_order_notes_text( $order ) );
	}

	/**
	 * A failed order keeps that status when the shopper retries it on the classic checkout or the order-pay page,
	 * so an authorization after 3DS the browser never reported puts it on hold too.
	 */
	public function test_amount_capturable_updated_puts_failed_order_on_hold() {
		$order = $this->create_webhook_checkout_order();
		$order->update_status( Order_Status::FAILED );
		$this->set_up_amount_capturable_updated_event( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'ch_mock', $order->get_meta( '_charge_id' ) );
		$this->assertSame( 'requires_capture', $order->get_meta( '_intention_status' ) );
		$this->assertStringContainsString( 'was <strong>authorized</strong> using WooPayments', $this->get_order_notes_text( $order ) );
	}

	/**
	 * A cancelled order is not reopened by an authorization.
	 */
	public function test_amount_capturable_updated_leaves_cancelled_order_unchanged() {
		$order = $this->create_webhook_checkout_order();
		$order->update_status( Order_Status::CANCELLED );
		$this->set_up_amount_capturable_updated_event( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cancelled', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_charge_id' ) );
	}

	/**
	 * An authorization from an earlier attempt leaves a pending order waiting on a later payment alone, so that
	 * payment's own return still matches the order, and the merchant gets a note naming both payments.
	 */
	public function test_amount_capturable_updated_ignores_an_attempt_the_order_is_not_waiting_on() {
		$order = $this->create_webhook_checkout_order();
		$order->update_meta_data( '_intent_id', self::CURRENT_INTENT_ID );
		$order->save();
		$this->set_up_amount_capturable_updated_event( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 'pi_current_attempt', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_charge_id' ) );
		$this->assertMatchesRegularExpression( '/pi_mock.*was authorized, but this order is waiting on payment.*pi_current_attempt/s', $this->get_order_notes_text( $order ) );
		// The order can still be updated with this payment by the request that created it, so the note is conditional.
		$this->assertMatchesRegularExpression( '/Unless the order is later updated with payment.*pi_mock.*expires on its own/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * An authorization of the payment the order is waiting on puts it on hold.
	 */
	public function test_amount_capturable_updated_puts_on_hold_the_order_waiting_on_that_payment() {
		$order = $this->create_webhook_checkout_order();
		$order->update_meta_data( '_intent_id', self::AUTHORIZATION_INTENT_ID );
		$order->save();
		$this->set_up_amount_capturable_updated_event( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'ch_mock', $order->get_meta( '_charge_id' ) );
	}

	/**
	 * Tests that an order the browser already put On hold is left as it is.
	 */
	public function test_amount_capturable_updated_leaves_on_hold_order_unchanged() {
		$order = $this->create_webhook_checkout_order();
		$order->update_status( Order_Status::ON_HOLD );
		$notes_before = count( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		$this->set_up_amount_capturable_updated_event( $order );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_charge_id' ) );
		$this->assertCount( $notes_before, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	/**
	 * Tests that in-person payments, which are always captured manually, keep their order status.
	 *
	 * @dataProvider provider_in_person_payment_method_types
	 *
	 * @param string $payment_method_type The in-person payment method type.
	 */
	public function test_amount_capturable_updated_ignores_in_person_payments( $payment_method_type ) {
		$order = $this->create_webhook_checkout_order();
		$this->set_up_amount_capturable_updated_event( $order, $payment_method_type );

		$this->webhook_processing_service->process( $this->event_body );

		$this->assertSame( 'pending', wc_get_order( $order->get_id() )->get_status() );
	}

	public function provider_in_person_payment_method_types() {
		return [
			'Card present'    => [ Payment_Method::CARD_PRESENT ],
			'Interac present' => [ Payment_Method::INTERAC_PRESENT ],
		];
	}

	/**
	 * Tests that an authorization without a matching order still succeeds and clears the cache.
	 */
	public function test_amount_capturable_updated_without_order_clears_cache() {
		$this->event_body['type']           = 'payment_intent.amount_capturable_updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => 'pi_mock',
			'status'   => Intent_Status::REQUIRES_CAPTURE,
			'metadata' => [],
			'charges'  => [ 'data' => [ [ 'payment_method_details' => [ 'type' => Payment_Method::CARD ] ] ] ],
		];

		$this->mock_db_wrapper->method( 'order_from_intent_id' )->willReturn( false );
		$this->mock_database_cache
			->expects( $this->exactly( 2 ) )
			->method( 'delete' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * An authorization from a WooPayments attempt made before another gateway took the order over leaves a
	 * pending order alone instead of putting it on hold and writing the attempt's details back, and the
	 * merchant gets a note naming it. A pending order is where the handler acted before this fix.
	 */
	public function test_amount_capturable_updated_ignores_an_attempt_from_before_another_gateway_took_the_order() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PENDING );
		$this->set_up_amount_capturable_updated_event( $order, Payment_Method::CARD, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertMatchesRegularExpression( '/pi_mock.*authorized after this order was switched to another payment method, so the order was not updated/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * On an order that is already paid, the note about an authorization from before another gateway took the
	 * order over says the order was paid with another payment: that payment can be another gateway's or a
	 * later WooPayments payment, such as one collected in person.
	 */
	public function test_amount_capturable_updated_notes_an_older_authorization_on_a_paid_order() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PROCESSING );
		$this->set_up_amount_capturable_updated_event( $order, Payment_Method::CARD, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertMatchesRegularExpression( '/pi_mock.*authorized after this order was paid with another payment, so the order was not updated/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * An older authorization that arrives while the order holds a later WooPayments authorization is noted as
	 * coming after another payment, although WooCommerce doesn't count the order on hold as paid.
	 */
	public function test_amount_capturable_updated_notes_an_older_authorization_after_a_later_authorization() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::ON_HOLD );
		$this->put_a_later_authorization_on( $order );
		$this->set_up_amount_capturable_updated_event( $order, Payment_Method::CARD, self::PAYMENT_DETAILS_REMOVED_AT - 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_later_payment', $order->get_meta( '_intent_id' ) );
		$notes = $this->get_order_notes_text( $order );
		$this->assertMatchesRegularExpression( '/pi_mock.*authorized after this order was paid with another payment, so the order was not updated/s', $notes );
		$this->assertStringNotContainsString( 'switched to another payment method', $notes );
	}

	/**
	 * An authorization whose intent the cleanup removed is ignored on a pending order whatever its creation
	 * time, because the order names the intent.
	 */
	public function test_amount_capturable_updated_ignores_the_removed_intent_whatever_its_time() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PENDING );
		$order->update_meta_data( WC_Payments_Order_Service::SUPERSEDED_INTENT_IDS_META_KEY, [ self::AUTHORIZATION_INTENT_ID ] );
		$order->save();
		$this->set_up_amount_capturable_updated_event( $order, Payment_Method::CARD, self::PAYMENT_DETAILS_REMOVED_AT + 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertMatchesRegularExpression( '/pi_mock.*authorized after this order was switched to another payment method, so the order was not updated/s', $this->get_order_notes_text( $order ) );
	}

	/**
	 * An authorization started after another gateway took the order over is recorded as usual.
	 */
	public function test_amount_capturable_updated_puts_on_hold_a_payment_started_after_another_gateway_took_the_order() {
		$order = $this->create_order_taken_over_by_another_gateway( Order_Status::PENDING );
		$this->set_up_amount_capturable_updated_event( $order, Payment_Method::CARD, self::PAYMENT_DETAILS_REMOVED_AT + 60 );

		$this->webhook_processing_service->process( $this->event_body );

		$this->assertSame( 'on-hold', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * An expired authorization fails its order when the order never got the charge ID,
	 * and stores the charge ID so later webhooks find the order.
	 *
	 * @dataProvider provider_charge_expired_order_statuses_waiting_for_payment
	 *
	 * @param string $status The order status before the authorization expires.
	 */
	public function test_charge_expired_fails_order_without_charge_id( string $status ) {
		$order = $this->create_order_for_charge_expired( $status, WC_Payment_Gateway_WCPay::GATEWAY_ID, '' );
		$this->set_up_charge_expired_event( $order );
		$this->mock_wcpay_request( Get_Intention::class, 1, self::EXPIRED_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'id'     => self::EXPIRED_INTENT_ID,
						'status' => Intent_Status::CANCELED,
					]
				)
			);

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertSame( 'ch_expired', $order->get_meta( '_charge_id' ) );
	}

	public function provider_charge_expired_order_statuses_waiting_for_payment(): array {
		return [
			'On hold' => [ Order_Status::ON_HOLD ],
			'Pending' => [ Order_Status::PENDING ],
		];
	}

	/**
	 * When fetching the intent fails, the charge ID isn't stored yet, so the server's retry
	 * finds the order by its intent again and checks it again.
	 */
	public function test_charge_expired_does_not_store_charge_id_when_intent_request_fails() {
		$order = $this->create_order_for_charge_expired( Order_Status::ON_HOLD, WC_Payment_Gateway_WCPay::GATEWAY_ID, '' );
		$this->set_up_charge_expired_event( $order );
		$this->mock_wcpay_request( Get_Intention::class, 1, self::EXPIRED_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Server error.', 'server_error', 500 ) );

		try {
			$this->webhook_processing_service->process( $this->event_body );
			$this->fail( 'The failed request should reach the server as an error, so that it retries.' );
		} catch ( API_Exception $e ) {
			$this->assertSame( 'server_error', $e->get_error_code() );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( '', $order->get_meta( '_charge_id' ) );
	}

	/**
	 * An expired authorization that matches no order is an error.
	 */
	public function test_charge_expired_throws_when_no_order_matches() {
		$this->set_up_charge_expired_event( null );

		$this->expectException( Invalid_Payment_Method_Exception::class );
		$this->expectExceptionMessage( 'Could not find order via charge ID: ch_expired' );

		$this->webhook_processing_service->process( $this->event_body );
	}

	/**
	 * An expired authorization leaves alone an order found by its intent that no longer waits for that payment,
	 * without an error that would make the server send the event again.
	 *
	 * @dataProvider provider_charge_expired_orders_not_waiting_for_payment
	 *
	 * @param string $status         The order status.
	 * @param string $payment_method The order's payment method.
	 * @param string $charge_id      The charge ID stored on the order.
	 */
	public function test_charge_expired_leaves_order_not_waiting_for_payment( string $status, string $payment_method, string $charge_id ) {
		$order = $this->create_order_for_charge_expired( $status, $payment_method, $charge_id );
		$this->set_up_charge_expired_event( $order );
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $status, $order->get_status() );
		$this->assertSame( $charge_id, $order->get_meta( '_charge_id' ) );
	}

	public function provider_charge_expired_orders_not_waiting_for_payment(): array {
		return [
			'Processing'         => [ Order_Status::PROCESSING, WC_Payment_Gateway_WCPay::GATEWAY_ID, '' ],
			'Cancelled'          => [ Order_Status::CANCELLED, WC_Payment_Gateway_WCPay::GATEWAY_ID, '' ],
			'Has another charge' => [ Order_Status::ON_HOLD, WC_Payment_Gateway_WCPay::GATEWAY_ID, 'ch_other' ],
		];
	}

	/**
	 * An expired authorization leaves an order the shopper paid another way as it is, and notes it.
	 * The order stores the canceled intent status, so completing it later doesn't fetch the intent.
	 *
	 * @dataProvider provider_charge_expired_stored_charge_ids
	 *
	 * @param string $stored_charge_id The charge ID stored on the order.
	 */
	public function test_charge_expired_notes_order_paid_with_another_gateway( string $stored_charge_id ) {
		$order = $this->create_order_for_charge_expired( Order_Status::ON_HOLD, 'bacs', $stored_charge_id );
		$this->set_up_charge_expired_event( $order, '' !== $stored_charge_id );
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( $stored_charge_id, $order->get_meta( '_charge_id' ) );
		$this->assertSame( 'canceled', $order->get_meta( '_intention_status' ) );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_expired" target="_blank" rel="noopener noreferrer">pi_expired</a>) expired. This order now uses another payment method, so its status was not changed.', $this->get_order_notes_text( $order ) );
	}

	/**
	 * WooPayments took no money for an order paid another way, so its fee from the authorization goes.
	 */
	public function test_charge_expired_removes_fee_from_order_paid_with_another_gateway() {
		$order = $this->create_order_for_charge_expired( Order_Status::ON_HOLD, 'bacs', self::EXPIRED_CHARGE_ID );
		$order->update_meta_data( '_wcpay_transaction_fee', 0.59 );
		$order->update_meta_data( '_wcpay_transaction_fee_currency', 'USD' );
		$order->update_meta_data( '_wcpay_net', 9.41 );
		$order->save();
		$this->set_up_charge_expired_event( $order, true );

		$this->webhook_processing_service->process( $this->event_body );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_transaction_fee_currency' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_net' ) );
	}

	/**
	 * A repeated expiry event for an order paid another way doesn't repeat the note.
	 */
	public function test_charge_expired_notes_order_paid_with_another_gateway_once() {
		$order = $this->create_order_for_charge_expired( Order_Status::ON_HOLD, 'bacs', self::EXPIRED_CHARGE_ID );
		$this->set_up_charge_expired_event( $order, true );

		$this->webhook_processing_service->process( $this->event_body );
		$this->webhook_processing_service->process( $this->event_body );

		$this->assertSame( 1, substr_count( $this->get_order_notes_text( $order ), 'This order now uses another payment method' ) );
	}

	public function provider_charge_expired_stored_charge_ids(): array {
		return [
			'Found by charge ID' => [ self::EXPIRED_CHARGE_ID ],
			'Found by intent ID' => [ '' ],
		];
	}

	/**
	 * Creates an order whose WooPayments authorization is about to expire.
	 *
	 * @param string $status         The order status.
	 * @param string $payment_method The order's payment method.
	 * @param string $charge_id      The charge ID stored on the order.
	 *
	 * @return WC_Order
	 */
	private function create_order_for_charge_expired( string $status, string $payment_method, string $charge_id ): WC_Order {
		$order = $this->create_webhook_checkout_order();
		$order->set_payment_method( $payment_method );
		$order->set_status( $status );
		$order->update_meta_data( '_intent_id', self::EXPIRED_INTENT_ID );
		$order->update_meta_data( '_charge_id', $charge_id );
		$order->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
		$order->save();

		return $order;
	}

	/**
	 * Sets up a `charge.expired` event for an order.
	 *
	 * @param WC_Order|null $order           The order the lookups find, or null when neither finds one.
	 * @param bool          $found_by_charge Whether the lookup by charge finds the order, or only the one by intent.
	 */
	private function set_up_charge_expired_event( ?WC_Order $order, bool $found_by_charge = false ) {
		$this->event_body['type']           = 'charge.expired';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'             => self::EXPIRED_CHARGE_ID,
			'payment_intent' => self::EXPIRED_INTENT_ID,
		];

		$this->mock_db_wrapper
			->method( 'order_from_charge_id' )
			->with( 'ch_expired' )
			->willReturn( $found_by_charge ? $order : false );

		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->with( 'pi_expired' )
			->willReturn( $order ?? false );
	}

	/**
	 * Sets up a `payment_intent.amount_capturable_updated` event for an authorized order.
	 *
	 * @param WC_Order $order               The order the intent belongs to.
	 * @param string   $payment_method_type The charge's payment method type.
	 * @param int      $created_at          When the intent was created; 0 when unknown.
	 */
	private function set_up_amount_capturable_updated_event( $order, $payment_method_type = Payment_Method::CARD, int $created_at = 0 ) {
		$this->event_body['type']           = 'payment_intent.amount_capturable_updated';
		$this->event_body['livemode']       = true;
		$this->event_body['data']['object'] = [
			'id'       => self::AUTHORIZATION_INTENT_ID,
			'status'   => Intent_Status::REQUIRES_CAPTURE,
			'created'  => $created_at,
			'metadata' => [ 'order_id' => $order->get_id() ],
			'charges'  => [ 'data' => [ [ 'payment_method_details' => [ 'type' => $payment_method_type ] ] ] ],
		];

		$this->mock_db_wrapper
			->method( 'order_from_intent_id' )
			->willReturn( $order );

		$this->mock_api_client
			->method( 'deserialize_payment_intention_object_from_array' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'status' => Intent_Status::REQUIRES_CAPTURE,
						'charge' => [ 'captured' => false ],
					]
				)
			);
	}

	/**
	 * Gets the text of all the order's notes.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return string
	 */
	private function get_order_notes_text( $order ) {
		return implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}
}
