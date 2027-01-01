<?php
/**
 * Class List_Fraud_Outcome_Transactions_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Fraud_Meta_Box_Type;
use WCPay\Constants\Intent_Status;
use WCPay\Core\Exceptions\Server\Request\Invalid_Request_Parameter_Exception;
use WCPay\Core\Server\Request\List_Fraud_Outcome_Transactions;

/**
 * WCPay\Core\Server\List_Fraud_Outcome_Transactions_Test unit tests.
 */
class List_Fraud_Outcome_Transactions_Test extends WCPAY_UnitTestCase {
	private const EARLIER = 1681136843;
	private const LATER   = 1681136943;

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;
	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_Http_Interface|MockObject
	 */
	private $mock_wc_payments_http_client;

	/**
	 * Set up the unit tests objects.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client              = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_wc_payments_http_client = $this->createMock( WC_Payments_Http_Interface::class );
	}

	public function test_list_fraud_outcome_transactions_request_using_from_rest_request_function() {
		$page        = 2;
		$page_size   = 50;
		$direction   = 'asc';
		$sort        = 'date';
		$search      = [ 'search' ];
		$search_term = 'search_term';
		$status      = 'block';

		$rest_request = new WP_REST_Request( 'GET' );
		$rest_request->set_param( 'page', $page );
		$rest_request->set_param( 'pagesize', $page_size );
		$rest_request->set_param( 'sort', $sort );
		$rest_request->set_param( 'direction', $direction );
		$rest_request->set_param( 'search', $search );
		$rest_request->set_param( 'search_term', $search_term );
		$rest_request->set_param( 'status', $status );

		$request = List_Fraud_Outcome_Transactions::from_rest_request( $rest_request );

		$params = $request->get_params();

		$this->assertIsArray( $params );
		$this->assertSame( $page, $params['page'] );
		$this->assertSame( $page_size, $params['pagesize'] );
		$this->assertSame( $sort, $params['sort'] );
		$this->assertSame( $direction, $params['direction'] );
		$this->assertSame( $search, $params['search'] );
		$this->assertSame( $search_term, $params['search_term'] );
		$this->assertSame( 'GET', $request->get_method() );
		$this->assertSame( WC_Payments_API_Client::FRAUD_OUTCOMES_API . '/status/' . $status, $request->get_api() );
	}

	/**
	 * A search that is no list would be skipped, and the answer would have all outcomes.
	 */
	public function test_list_fraud_outcome_transactions_request_takes_a_single_search_term() {
		$rest_request = new WP_REST_Request( 'GET' );
		$rest_request->set_param( 'status', 'block' );
		$rest_request->set_param( 'search', 'mercer' );

		$request = List_Fraud_Outcome_Transactions::from_rest_request( $rest_request );

		$this->assertSame( [ 'mercer' ], $request->get_param( 'search' ) );
	}

	public function test_list_fraud_outcome_transactions_request_format_response() {
		$first_order = $this->create_order(
			'pi_local_first',
			[
				'billing_first_name' => 'Ada   Lou',
				'billing_last_name'  => 'Mercer',
				'currency'           => Currency_Code::POUND_STERLING,
				'total'              => '43.21',
			]
		);

		$second_order = $this->create_order(
			'pi_local_second',
			[
				'billing_first_name' => 'Benoit',
				'billing_last_name'  => 'Nguyen',
				'currency'           => Currency_Code::JAPANESE_YEN,
				'total'              => '31',
			]
		);

		$reviewed_order = $this->create_order( 'pi_reviewed', [], Fraud_Meta_Box_Type::REVIEW_ALLOWED );
		$captured_order = $this->create_order( 'pi_captured', [], Fraud_Meta_Box_Type::REVIEW, Intent_Status::SUCCEEDED );

		$response = [
			[
				'order_id'          => $first_order->get_id(),
				'created'           => self::EARLIER,
				'payment_intent_id' => 'pi_server_first',
			],
			[
				'order_id' => $second_order->get_id(),
				'created'  => self::LATER,
			],
			[ 'order_id' => $reviewed_order->get_id() ],
			[ 'order_id' => $captured_order->get_id() ],
		];

		$result = $this->request()->format_response( $response );

		$expected = [
			[
				'order_id'            => $first_order->get_id(),
				'created'             => 1681136843,
				'payment_intent'      => [
					'id'     => 'pi_server_first',
					'status' => 'requires_capture',
				],
				'amount'              => 4321,
				'currency'            => 'GBP',
				'customer_name'       => 'Ada Lou Mercer',
				'fraud_meta_box_type' => 'review',
			],
			[
				'order_id'            => $second_order->get_id(),
				'created'             => 1681136943,
				'payment_intent'      => [
					'id'     => 'pi_local_second',
					'status' => 'requires_capture',
				],
				'amount'              => 31,
				'currency'            => 'JPY',
				'customer_name'       => 'Benoit Nguyen',
				'fraud_meta_box_type' => 'review',
			],
		];

		$this->assert_report_rows( $expected, $result );
	}

	public function test_list_fraud_outcome_transactions_request_format_response_invalid_response() {
		$result = $this->request()->format_response( null );

		$this->assertNull( $result );
	}

	public function test_list_fraud_outcome_transactions_request_format_response_correct_order_desc() {
		$earlier_order = $this->create_order( 'pi_earlier' );
		$later_order   = $this->create_order( 'pi_later' );
		$response      = [
			[
				'order_id' => $earlier_order->get_id(),
				'created'  => self::EARLIER,
			],
			[
				'order_id' => $later_order->get_id(),
				'created'  => self::LATER,
			],
		];

		$result = $this->request( 'desc' )->format_response( $response );

		$this->assertSame( [ $later_order->get_id(), $earlier_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	public function test_list_fraud_outcome_transactions_request_format_response_correct_order_asc() {
		$earlier_order = $this->create_order( 'pi_earlier' );
		$later_order   = $this->create_order( 'pi_later' );
		$response      = [
			[
				'order_id' => $later_order->get_id(),
				'created'  => self::LATER,
			],
			[
				'order_id' => $earlier_order->get_id(),
				'created'  => self::EARLIER,
			],
		];

		$result = $this->request()->format_response( $response );

		$this->assertSame( [ $earlier_order->get_id(), $later_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	/**
	 * @dataProvider provider_get_sort_key
	 */
	public function test_list_fraud_outcome_transactions_request_format_response_correct_order_sort_key( $sort_key, $first_timestamp ) {
		$second_order = $this->create_order( 'pi_second' );
		$first_order  = $this->create_order( 'pi_first' );
		$response     = [
			[
				'order_id' => $first_order->get_id(),
				'created'  => $first_timestamp,
			],
			[
				'order_id' => $second_order->get_id(),
				'created'  => self::EARLIER,
			],
		];

		$request = $this->request();
		$request->set_sort_by( $sort_key );
		$result = $request->format_response( $response );

		$this->assertSame( [ $first_order->get_id(), $second_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	public function provider_get_sort_key(): array {
		return [
			[ 'date', self::EARLIER ],
			[ 'invalid-key', self::LATER ],
		];
	}

	public function test_list_fraud_outcome_transactions_request_format_response_filtered_by_search_order_id() {
		$first_order  = $this->create_order( 'pi_first' );
		$second_order = $this->create_order( 'pi_second' );
		$response     = [
			[ 'order_id' => $first_order->get_id() ],
			[ 'order_id' => $second_order->get_id() ],
		];

		$request = $this->request();
		$request->set_search( [ 'Order #' . $first_order->get_id() ] );
		$result = $request->format_response( $response );

		$this->assertSame( [ $first_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	public function test_list_fraud_outcome_transactions_request_format_response_filtered_by_search_multiple_search_parameters() {
		$first_order  = $this->create_order( 'pi_first', [ 'billing_first_name' => 'Ada' ] );
		$second_order = $this->create_order( 'pi_second', [ 'billing_first_name' => 'Benoit' ] );
		$third_order  = $this->create_order( 'pi_third', [ 'billing_first_name' => 'Carla' ] );
		$response     = [
			[
				'order_id' => $first_order->get_id(),
				'created'  => self::EARLIER,
			],
			[
				'order_id' => $second_order->get_id(),
				'created'  => self::LATER,
			],
			[ 'order_id' => $third_order->get_id() ],
		];

		$request = $this->request( 'desc' );
		$request->set_search( [ 'Order #' . $first_order->get_id(), 'Benoit' ] );
		$result = $request->format_response( $response );

		$this->assertSame( [ $second_order->get_id(), $first_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	public function test_list_fraud_outcome_transactions_request_format_response_filtered_by_search_customer_name() {
		$first_order  = $this->create_order( 'pi_first', [ 'billing_last_name' => 'Mercer' ] );
		$second_order = $this->create_order( 'pi_second', [ 'billing_last_name' => 'Nguyen' ] );
		$response     = [
			[ 'order_id' => $first_order->get_id() ],
			[ 'order_id' => $second_order->get_id() ],
		];

		$request = $this->request();
		$request->set_search( [ 'mercer' ] );
		$result = $request->format_response( $response );

		$this->assertSame( [ $first_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	public function test_list_fraud_outcome_transactions_request_filters_out_non_blocked_outcomes() {
		$review_order  = $this->create_order( 'pi_review' );
		$blocked_order = $this->create_order(
			'pi_blocked',
			[
				'billing_first_name' => 'Carla',
				'billing_last_name'  => 'Silva',
				'currency'           => Currency_Code::UNITED_STATES_DOLLAR,
				'total'              => '19.50',
			],
			Fraud_Meta_Box_Type::REVIEW_BLOCKED,
			Intent_Status::CANCELED
		);
		$response      = [
			[
				'order_id' => $review_order->get_id(),
				'created'  => self::EARLIER,
			],
			[
				'order_id' => $blocked_order->get_id(),
				'created'  => self::LATER,
			],
		];

		$request = $this->request( 'desc' );
		$request->set_status( 'block' );
		$result = $request->format_response( $response );

		$expected = [
			[
				'order_id'            => $blocked_order->get_id(),
				'created'             => 1681136943,
				'payment_intent'      => [
					'id'     => 'pi_blocked',
					'status' => 'canceled',
				],
				'amount'              => 1950,
				'currency'            => 'USD',
				'customer_name'       => 'Carla Silva',
				'fraud_meta_box_type' => 'review_blocked',
			],
		];

		$this->assert_report_rows( $expected, $result );
	}

	/**
	 * Checks to see if the get_api method throws an exception if an invalid status is passed.
	 *
	 * @param ?string $status The status to check.
	 *
	 * @return void
	 *
	 * @dataProvider provider_get_api_exception_on_invalid_status
	 */
	public function test_get_api_exception_on_invalid_status( $status ): void {
		$request = new List_Fraud_Outcome_Transactions( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_status( $status );

		$status = $status ?? 'null';

		$this->expectException( Invalid_Request_Parameter_Exception::class );
		$this->expectExceptionMessage( "Invalid fraud outcome status provided: $status" );

		$request->get_api();
	}

	public function provider_get_api_exception_on_invalid_status(): array {
		return [ [ 'invalid' ], [ null ] ];
	}

	/**
	 * Compares report rows in order while allowing fields within each row to be reordered.
	 *
	 * @param array $expected Expected report rows.
	 * @param mixed $actual Returned report rows.
	 */
	private function assert_report_rows( array $expected, $actual ): void {
		$this->assertIsArray( $actual );

		$sort_fields = static function ( $row ) {
			if ( is_array( $row ) ) {
				ksort( $row );
				if ( is_array( $row['payment_intent'] ?? null ) ) {
					ksort( $row['payment_intent'] );
				}
			}

			return $row;
		};

		$this->assertSame( array_map( $sort_fields, $expected ), array_map( $sort_fields, $actual ) );
	}

	/**
	 * Builds a report request with its required default parameters.
	 *
	 * @param string $direction Sort direction.
	 */
	private function request( string $direction = 'asc' ): List_Fraud_Outcome_Transactions {
		$request = new List_Fraud_Outcome_Transactions( $this->mock_api_client, $this->mock_wc_payments_http_client );
		$request->set_sort_direction( $direction );
		$request->set_sort_by( 'date' );
		$request->set_search( [] );
		// This is the request filter value, independent of the fraud meta box type.
		$request->set_status( 'review' );

		return $request;
	}

	/**
	 * Saves just the order fields and metadata read by the report.
	 *
	 * @param string $intent_id Stored payment intent ID.
	 * @param array  $props Order fields for the case.
	 * @param string $review_type Fraud review type.
	 * @param string $intent_status Stored payment intent status.
	 */
	private function create_order( string $intent_id, array $props = [], string $review_type = Fraud_Meta_Box_Type::REVIEW, string $intent_status = Intent_Status::REQUIRES_CAPTURE ): WC_Order {
		$order = new WC_Order();
		$order->set_props( $props );
		$order->update_meta_data( '_intent_id', $intent_id );
		$order->update_meta_data( '_intention_status', $intent_status );
		$order->update_meta_data( '_wcpay_fraud_meta_box_type', $review_type );
		$order->save();

		return $order;
	}
}
