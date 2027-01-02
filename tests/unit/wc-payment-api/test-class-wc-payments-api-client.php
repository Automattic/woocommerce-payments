<?php
/**
 * Class WC_Payments_API_Client_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Order_Status;
use WCPay\Core\Server\Request\Create_And_Confirm_Intention;
use WCPay\Core\Server\Request\Create_Intention;
use WCPay\Core\Server\Request\List_Fraud_Outcome_Transactions;
use WCPay\Core\Server\Request\Refund_Charge;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;
use WCPay\Exceptions\API_Merchant_Exception;
use WCPay\Internal\DependencyManagement\ExtendedContainer;
use WCPay\Internal\Logger;
use WCPay\Internal\LoggerContext;
use WCPay\Exceptions\Connection_Exception;
use WCPay\Fraud_Prevention\Fraud_Prevention_Service;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * WC_Payments_API_Client unit tests.
 */
class WC_Payments_API_Client_Test extends WCPAY_UnitTestCase {

	/**
	 * System under test
	 *
	 * @var WC_Payments_API_Client
	 */
	private $payments_api_client;

	/**
	 * Mock HTTP client.
	 *
	 * @var WC_Payments_Http&MockObject
	 */
	private $mock_http_client;

	/**
	 * Mock DB wrapper.
	 *
	 * @var WC_Payments_DB&MockObject
	 */
	private $mock_db_wrapper;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_http_client = $this
			->getMockBuilder( 'WC_Payments_Http' )
			->disableOriginalConstructor()
			->setMethods( [ 'get_blog_id', 'is_connected', 'remote_request' ] )
			->getMock();

		$this->mock_db_wrapper = $this
			->getMockBuilder( 'WC_Payments_DB' )
			->disableOriginalConstructor()
			->getMock();

		$this->payments_api_client = new WC_Payments_API_Client(
			'Unit Test Agent/0.1.0',
			$this->mock_http_client,
			$this->mock_db_wrapper
		);
	}

	/**
	 * @dataProvider order_ip_addresses_provider
	 *
	 * @param string $stored_ip_address Stored order IP address.
	 * @param string $expected_ip_address IP address exposed to clients.
	 */
	public function test_build_order_info_validates_ip_address( $stored_ip_address, $expected_ip_address ) {
		$order = new WC_Order();
		$order->set_status( Order_Status::PENDING );
		$order->set_created_via( 'checkout' );
		$order->set_customer_id( 1 );
		$order->set_customer_ip_address( $stored_ip_address );
		$order->save();

		$result = $this->payments_api_client->build_order_info( $order );

		$this->assertSame( $expected_ip_address, $result['ip_address'] );
		$this->assertSame( $stored_ip_address, wc_get_order( $order->get_id() )->get_customer_ip_address() );
	}

	/**
	 * @return array Accepted and rejected order IP addresses.
	 */
	public function order_ip_addresses_provider() {
		return [
			'ipv4'           => [ '203.0.113.5', '203.0.113.5' ],
			'private_ipv4'   => [ '192.168.1.1', '192.168.1.1' ],
			'loopback_ipv4'  => [ '127.0.0.1', '127.0.0.1' ],
			'zero_ipv4'      => [ '0.0.0.0', '0.0.0.0' ],
			'ipv6'           => [ '2001:db8::1', '2001:db8::1' ],
			'full_ipv6'      => [ '2001:0db8:0000:0000:0000:0000:0000:0001', '2001:0db8:0000:0000:0000:0000:0000:0001' ],
			'loopback_ipv6'  => [ '::1', '::1' ],
			'mapped_ipv6'    => [ '::ffff:192.0.2.1', '::ffff:192.0.2.1' ],
			'empty'          => [ '', '' ],
			'malformed_text' => [ 'not an IP address', '' ],
			'invalid_octets' => [ '999.2.3.4', '' ],
			'proxy_list'     => [ '203.0.113.5, 192.0.2.1', '' ],
			'ipv4_with_port' => [ '203.0.113.5:443', '' ],
			'bracketed_ipv6' => [ '[2001:db8::1]', '' ],
			'ipv6_with_port' => [ '[2001:db8::1]:443', '' ],
			'whitespace'     => [ ' 203.0.113.5 ', '' ],
		];
	}

	public function test_dispute_and_charge_responses_keep_invalid_order_ip_empty() {
		$order = WC_Helper_Order::create_order();
		$order->set_customer_ip_address( 'not an IP address' );
		$order->save();
		$this->mock_db_wrapper->method( 'order_from_charge_id' )->with( 'ch_test123' )->willReturn( $order );

		$draft_writes = [];
		$this->mock_http_client
			->method( 'remote_request' )
			->willReturnCallback(
				function ( $request, $body ) use ( &$draft_writes ) {
					$dispute = [
						'id'       => 'dp_test123',
						'charge'   => 'ch_test123',
						'reason'   => 'fraudulent',
						'status'   => 'needs_response',
						'evidence' => [ 'customer_purchase_ip' => '203.0.113.9' ],
					];
					if ( 'POST' === $request['method'] ) {
						$draft_writes[]                 = [ $request['url'], json_decode( $body, true ) ];
						$dispute['evidence']['receipt'] = 'file_receipt';
					}

					return [
						'body'     => wp_json_encode( $dispute ),
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
					];
				}
			);

		$dispute = $this->payments_api_client->get_dispute( 'dp_test123' );
		$updated = $this->update_dispute_with_fresh_cache( 'dp_test123', [ 'receipt' => 'file_receipt' ], false, [] );
		$charge  = $this->payments_api_client->add_additional_info_to_charge( [ 'id' => 'ch_test123' ] );

		$this->assertCount( 1, $draft_writes );
		[ $draft_url, $draft_body ] = $draft_writes[0];
		$this->assertSame( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/disputes/dp_test123', $draft_url );
		$this->assertSame( [ 'receipt' => 'file_receipt' ], $draft_body['evidence'] ?? null );
		$this->assertFalse( $draft_body['submit'] ?? null );
		$this->assertSame( 'needs_response', $updated['status'] ?? null );
		$this->assertSame( 'file_receipt', $updated['evidence']['receipt'] ?? null );
		$this->assertSame( '', $dispute['order']['ip_address'] );
		$this->assertSame( '', $updated['order']['ip_address'] );
		$this->assertSame( '', $charge['order']['ip_address'] );
		$this->assertSame( '203.0.113.9', $dispute['evidence']['customer_purchase_ip'] );
		$this->assertSame( '203.0.113.9', $updated['evidence']['customer_purchase_ip'] );
	}

	/**
	 * The transactions list takes a single term too. Without it here, the summary would count all transactions.
	 */
	public function test_get_transactions_summary_searches_for_a_single_term() {
		$url = '';
		$this->mock_http_client->method( 'remote_request' )->willReturnCallback(
			function ( $data ) use ( &$url ) {
				$url = $data['url'];
				return [
					'body'     => '{"count":1}',
					'response' => [ 'code' => 200 ],
				];
			}
		);

		$this->payments_api_client->get_transactions_summary( [ 'search' => 'ch_123' ] );

		$query = [];
		wp_parse_str( wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( [ 'ch_123' ], $query['search'] );
	}

	/**
	 * The server sends all fraud outcomes at once, so only this method knows how many there are.
	 */
	public function test_list_fraud_outcome_transactions_names_the_total_of_all_pages() {
		$request = $this->getMockBuilder( List_Fraud_Outcome_Transactions::class )
			->setConstructorArgs( [ $this->createMock( WC_Payments_API_Client::class ), $this->mock_http_client ] )
			->onlyMethods( [ 'format_response' ] )
			->getMock();
		$request->method( 'format_response' )->willReturn( [ 'a', 'b', 'c', 'd', 'e' ] );
		$request->set_status( 'block' );
		$request->set_page( 2 );
		$request->set_page_size( 2 );

		$this->assertSame(
			[
				'data'        => [ 'c', 'd' ],
				'total_count' => 5,
			],
			$this->payments_api_client->list_fraud_outcome_transactions( $request )
		);
	}

	/**
	 * Test a successful fetch of a single transaction.
	 *
	 * @throws Exception In case of test failure.
	 */
	public function test_get_transaction_success() {
		$transaction_id = 'txn_231mdaism';

		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/transactions/txn_231mdaism?test_mode=0',
			'GET',
			[
				'id'        => $transaction_id,
				'type'      => 'charge',
				'charge_id' => 'ch_ji3djhabvh23',
			]
		);

		$transaction = $this->payments_api_client->get_transaction( $transaction_id );
		$this->assertEquals( $transaction_id, $transaction['id'] );
	}

	/**
	 * Test fetching of non existing transaction.
	 *
	 * @throws Exception In case of test failure.
	 */
	public function test_get_transaction_not_found() {
		$transaction_id = 'txn_231mdaism';
		$error_code     = 'resource_missing';
		$error_message  = 'No such balance transaction';

		$this->set_http_mock_response(
			404,
			[
				'error' => [
					'code'    => $error_code,
					'message' => $error_message,
				],
			]
		);
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( "Error: $error_message" );

		$this->payments_api_client->get_transaction( $transaction_id );
	}

	/**
	 * Test that a % in a site-specific path survives the HTTP client inserting the blog ID.
	 *
	 * @throws Exception In case of test failure.
	 */
	public function test_site_specific_request_escapes_percent_in_path() {
		$export_id = 'id%s%d';
		$blog_id   = 123;

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $data ) use ( $blog_id ): bool {
						$this->assertSame(
							'https://public-api.wordpress.com/wpcom/v2/sites/123/wcpay/deposits/download/id%s%d?test_mode=0',
							sprintf( $data['url'], $blog_id )
						);
						return true;
					}
				)
			)
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'download_url' => 'https://example.com/export.csv' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$this->payments_api_client->get_payouts_export_url( $export_id );
	}

	/**
	 * Test that a fraud rule block error surfaces the ruleset results shipped with the error body.
	 */
	public function test_fraud_rule_block_error_carries_ruleset_results() {
		$this->set_http_mock_response(
			403,
			[
				'code'    => 'wcpay_blocked_by_fraud_rule',
				'message' => "There's a problem with this payment.",
				'data'    => [
					'status'          => 403,
					'ruleset_results' => [ 'avs_verification' => 'block' ],
				],
			]
		);

		try {
			$this->payments_api_client->get_transaction( 'txn_mock' );
			$this->fail( 'Expected Blocked_By_Fraud_Rules_Exception to be thrown.' );
		} catch ( \WCPay\Exceptions\Blocked_By_Fraud_Rules_Exception $e ) {
			$this->assertSame( 'wcpay_blocked_by_fraud_rule', $e->get_error_code() );
			$this->assertSame( [ 'avs_verification' => 'block' ], $e->get_ruleset_results() );
		}
	}

	/**
	 * Test creating a customer.
	 *
	 * @throws API_Exception
	 */
	public function test_create_customer_success() {
		$customer_data = [
			'name'        => 'Test Customer',
			'email'       => 'test.customer@example.com',
			'description' => 'Test Customer Description',
		];

		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/customers',
			'POST',
			[
				'id'   => 'cus_test12345',
				'type' => 'customer',
			],
			200,
			[
				'name'        => 'Test Customer',
				'email'       => 'test.customer@example.com',
				'description' => 'Test Customer Description',
			]
		);

		$customer_id = $this->payments_api_client->create_customer( $customer_data );

		$this->assertSame( 'cus_test12345', $customer_id );
	}

	/**
	 * Test updating a customer.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_success() {
		$name        = 'Test Customer';
		$email       = 'test.customer@example.com';
		$description = 'Test Customer Description';

		// Mock the HTTP client manually so that we can assert against the request used.
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $data ): bool {
						$this->validate_default_remote_request_params( $data, 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/customers/cus_test12345', 'POST' );
						return true;
					}
				),
				wp_json_encode(
					[
						'test_mode'   => false,
						'name'        => 'Test Customer',
						'email'       => 'test.customer@example.com',
						'description' => 'Test Customer Description',
					]
				),
				true,
				false
			)
			->will(
				$this->returnValue(
					[
						'body'     => wp_json_encode(
							[
								'id'   => 'cus_test12345',
								'type' => 'customer',
							]
						),
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
					]
				)
			);

		$this->payments_api_client->update_customer(
			'cus_test12345',
			[
				'name'        => $name,
				'email'       => $email,
				'description' => $description,
			]
		);
	}

	/**
	 * Test updating a customer with null customer ID.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_with_null_customer_id() {
		// Ensure we don't make a call to the server.
		$this->mock_http_client
			->expects( $this->never() )
			->method( 'remote_request' );

		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Customer ID is required' );

		$this->payments_api_client->update_customer( null );
	}

	/**
	 * Test updating a customer with an empty string customer ID.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_with_empty_string_customer_id() {
		// Ensure we don't make a call to the server.
		$this->mock_http_client
			->expects( $this->never() )
			->method( 'remote_request' );

		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Customer ID is required' );

		$this->payments_api_client->update_customer( '' );
	}

	/**
	 * Test updating a customer with an empty string customer ID.
	 *
	 * @throws API_Exception
	 */
	public function test_update_customer_with_whitespace_customer_id() {
		// Ensure we don't make a call to the server.
		$this->mock_http_client
			->expects( $this->never() )
			->method( 'remote_request' );

		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Customer ID is required' );

		$this->payments_api_client->update_customer( ' ' );
	}

	/**
	 * Test getting initial onboarding data.
	 *
	 * @throws API_Exception
	 */
	public function test_get_onboarding_data() {
		update_option( 'woocommerce_store_id', 'test-store-id-12345' );

		$site_data = [
			'site_username' => 'admin',
			'site_locale'   => 'en_US',
		];

		$user_data = [
			'user_id'           => 1,
			'ip_address'        => '0.0.0.0',
			'browser'           => [
				'user_agent'       => 'Unit Test Agent/0.1.0',
				'accept_language'  => 'en-US,en;q=0.5',
				'content_language' => 'en-US,en;q=0.5',
			],
			'referer'           => 'https://example.com',
			'onboarding_source' => 'test_source',
		];

		$account_data = [];

		$actioned_notes = [
			'd' => 4,
			'e' => 5,
			'f' => 6,
		];

		$default_wc_pages = $this->create_woocommerce_default_pages();

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $data ): bool {
						$this->validate_default_remote_request_params( $data, 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/onboarding/init', 'POST' );
						$this->assertSame( 'POST', $data['method'] );
						return true;
					}
				),
				wp_json_encode(
					[
						'test_mode'                   => false,
						'return_url'                  => 'http://localhost',
						'site_data'                   => $site_data,
						'user_data'                   => $user_data,
						'account_data'                => $account_data,
						'actioned_notes'              => $actioned_notes,
						'create_live_account'         => true,
						'collect_payout_requirements' => false,
						'woocommerce_store_id'        => 'test-store-id-12345',
						'compatibility_data'          => $this->get_mock_compatibility_data(),
						'referral_code'               => null,
					]
				),
				true,
				true // get_onboarding_data should use user token auth.
			)
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'url' => false ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		// Call the method under test.
		$result = $this->payments_api_client->get_onboarding_data(
			true,
			'http://localhost',
			$site_data,
			$user_data,
			$account_data,
			$actioned_notes
		);

		// Assert the response is correct.
		$this->assertEquals( [ 'url' => false ], $result );

		// Remove test pages created.
		$this->delete_test_posts( $default_wc_pages );
	}

	/**
	 * Test getting onboarding business types.
	 *
	 * @throws API_Exception
	 */
	public function test_get_onboarding_business_types() {
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->containsIdentical( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/onboarding/business_types?test_mode=0' ),
				null,
				true,
				true // get_onboarding_business_types should use user token auth.
			);

		$this->payments_api_client->get_onboarding_business_types();
	}

	public function test_get_link() {
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $data ): bool {
						$this->validate_default_remote_request_params( $data, 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/links', 'POST' );
						return true;
					}
				),
				wp_json_encode(
					[
						'test_mode' => false,
						'type'      => 'login_link',
						'param'     => 'some_other_param',
					]
				),
				true,
				true // get_link should use user token auth.
			)
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'url' => 'https://login.url' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$result = $this->payments_api_client->get_link(
			[
				'type'  => 'login_link',
				'param' => 'some_other_param',
			]
		);

		$this->assertEquals( [ 'url' => 'https://login.url' ], $result );
	}

	public function test_get_currency_rates() {
		$currency_from = Currency_Code::UNITED_STATES_DOLLAR;

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				// Please note the use of the V2 API endpoint - `/transact/` instead of `/wcpay/`.
				$this->containsIdentical( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/transact/currency/rates?test_mode=0&currency_from=USD' ),
				null,
				true,
				false
			)->willReturn(
				[
					'body'     => wp_json_encode(
						[
							'GBP' => 0.75,
							'EUR' => 0.82,
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$result = $this->payments_api_client->get_currency_rates( $currency_from );

		$this->assertEquals(
			[
				'GBP' => 0.75,
				'EUR' => 0.82,
			],
			$result
		);
	}


	public function test_create_terminal_location_validation_array() {
		$this->expectException( API_Exception::class );
		$this->expectExceptionMessageMatches( '~address.*required~i' );
		$this->payments_api_client->create_terminal_location( 'Example', '' );
	}

	public function test_create_terminal_location_validation_values() {
		$this->expectException( API_Exception::class );
		$this->expectExceptionMessageMatches( '~address.*required~i' );
		$this->payments_api_client->create_terminal_location(
			'Example',
			[
				'country' => Country_Code::UNITED_STATES,
			]
		);
	}

	public function test_create_terminal_location_success() {
		$location = [
			'display_name' => 'Example',
			'address'      => [
				'country' => Country_Code::UNITED_STATES,
				'line1'   => 'Some Str. 2',
			],
			'metadata'     => [],
		];

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $request ) {
						return 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/terminal/locations' === $request['url'] && 'POST' === $request['method'];
					}
				),
				$this->callback(
					function ( $body ) use ( $location ) {
						$flags = [ 'test_mode' => false ];

						return wp_json_encode( array_merge( $flags, $location ) ) === $body;
					}
				)
			)
			->will(
				$this->returnValue(
					[
						'body'     => wp_json_encode( $location ),
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
					]
				)
			);

		$result = $this->payments_api_client->create_terminal_location( $location['display_name'], $location['address'] );
		// The returned value is an object, even though Stripe specifies an array.
		$result['metadata'] = (array) $result['metadata'];
		$this->assertSame( $location, $result );
	}

	public function test_delete_terminal_location_success() {
		$delete_location_response = [
			'id'      => 'tml_XXXXXXX',
			'object'  => 'terminal.deleted',
			'deleted' => true,
		];

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->containsIdentical( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/terminal/locations/tml_XXXXXXX?test_mode=0' ),
				null,
				true,
				false
			)
			->will(
				$this->returnValue(
					[
						'body'     => wp_json_encode( $delete_location_response ),
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
					]
				)
			);

		$this->assertSame(
			$this->payments_api_client->delete_terminal_location( 'tml_XXXXXXX' ),
			$delete_location_response
		);
	}

	/**
	 * @dataProvider data_get_intent_description
	 */
	public function test_get_intent_description( $order_id, $blog_id, $expected_intent_description ) {
		$this->mock_http_client
			->method( 'is_connected' )
			->willReturn( true );

		$this->mock_http_client
			->method( 'get_blog_id' )
			->willReturn( $blog_id );

		$actual_intent_description = PHPUnit_Utils::call_method(
			$this->payments_api_client,
			'get_intent_description',
			[ $order_id ]
		);

		$this->assertSame( $expected_intent_description, $actual_intent_description );
	}

	/**
	 * Data provider for test_get_intent_description
	 */
	public function data_get_intent_description() {
		return [
			'no_order_id'               => [
				0,
				999,
				'Online Payment for example.org blog_id 999',
			],
			'no_blog_id'                => [
				100,
				null,
				'Online Payment for Order #100 for example.org',
			],
			'with_order_id_and_blog_id' => [
				100,
				999,
				'Online Payment for Order #100 for example.org blog_id 999',
			],
		];
	}

	/**
	 * Test a successful fetch of a single invoice.
	 *
	 * @throws Exception In case of test failure.
	 */
	public function test_get_invoice_success() {
		$invoice_id = 'in_test_invoice';

		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/invoices/in_test_invoice?test_mode=0',
			'GET',
			[
				'id'     => $invoice_id,
				'object' => 'invoice',
			]
		);

		$invoice = $this->payments_api_client->get_invoice( $invoice_id );
		$this->assertEquals( $invoice_id, $invoice['id'] );
	}

	/**
	 * Test a successful call to cancel subscription.
	 *
	 * @throws Exception - In the event of test failure.
	 */
	public function test_cancel_subscription() {
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->containsIdentical( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/subscriptions/sub_test?test_mode=0' ),
				null,
				true,
				false
			)
			->will(
				$this->returnValue(
					[
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
						'body'     => wp_json_encode(
							[
								'id'     => 'sub_test',
								'object' => 'subscription',
							]
						),
					]
				)
			);

		$result = $this->payments_api_client->cancel_subscription( 'sub_test' );
		$this->assertSame( 'sub_test', $result['id'] );
		$this->assertSame( 'subscription', $result['object'] );
	}

	/**
	 * Test redacting request params.
	 *
	 * @dataProvider redacting_params_data
	 * @throws Exception - In the event of test failure.
	 */
	public function test_redacting_params( $request_arguments, $logger_num_calls ) {
		$mock_logger          = $this->getMockBuilder( 'WC_Logger' )
			->setMethods( [ 'log' ] )
			->getMock();
		$mock_internal_logger = new Logger( $mock_logger, WC_Payments::mode() );

		$mock_logger
			->expects( $this->exactly( $logger_num_calls ) )
			->method( 'log' )
			->with(
				$this->anything(),
				$this->callback(
					function ( $message ) {
						return false === strpos( $message, 'some-secret' );
					}
				)
			);

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->will(
				$this->returnValue(
					[
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
						'body'     => wp_json_encode(
							[
								'status' => true,
							]
						),
					]
				)
			);

		$this->request_with_logger( $mock_internal_logger, $request_arguments );
	}

	/**
	 * Data provider for test_redacting_params
	 */
	public function redacting_params_data() {
		return [
			'delete' => [
				[ [ 'client_secret' => 'some-secret' ], 'abc', 'DELETE' ],
				2,
			],
			'get'    => [
				[ [ 'client_secret' => 'some-secret' ], 'abc', 'GET' ],
				2,
			],
			'post'   => [
				[ [ 'client_secret' => 'some-secret' ], 'abc', 'POST' ],
				2,
			],
		];
	}

	/**
	 * Test that sensitive keys are redacted from the logged request and response bodies.
	 *
	 * @dataProvider redacting_body_keys_data
	 * @throws Exception - In the event of test failure.
	 */
	public function test_redacting_request_and_response_bodies( array $payload ) {
		$mock_logger          = $this->getMockBuilder( 'WC_Logger' )
			->setMethods( [ 'log' ] )
			->getMock();
		$mock_internal_logger = new Logger( $mock_logger, WC_Payments::mode() );

		$logged_entries = [];
		$mock_logger
			->expects( $this->exactly( 2 ) )
			->method( 'log' )
			->willReturnCallback(
				function ( $level, $message, $context ) use ( &$logged_entries ) {
					$logged_entries[] = $message . ' ' . wp_json_encode( $context );
				}
			);

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->will(
				$this->returnValue(
					[
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
						'body'     => wp_json_encode( $payload ),
					]
				)
			);

		$this->request_with_logger( $mock_internal_logger, [ $payload, 'abc', 'POST' ] );

		foreach ( $logged_entries as $entry ) {
			$this->assertStringContainsString( '(redacted)', $entry );
			$this->assertStringNotContainsString( 'some-secret', $entry );
		}
	}

	/**
	 * Data provider for test_redacting_request_and_response_bodies
	 */
	public function redacting_body_keys_data() {
		return [
			'WooPay webhook secret'     => [ [ 'webhook_secret' => 'some-secret' ] ],
			'Terminal connection token' => [ [ 'secret' => 'some-secret' ] ],
			'customer description'      => [ [ 'description' => 'Name: some-secret, Guest' ] ],
			'order key in metadata'     => [ [ 'metadata' => [ 'order_key' => 'some-secret' ] ] ],
			'search terms'              => [ [ 'search' => [ 'some-secret' ] ] ],
			'search term'               => [ [ 'search_term' => 'some-secret' ] ],
			'user email'                => [ [ 'user_email' => 'some-secret' ] ],
			'download URL'              => [ [ 'download_url' => 'https://example.com/some-secret' ] ],
		];
	}

	/**
	 * Test that data in GET request query parameters is redacted in the log context URL.
	 *
	 * Regression test for WOOPMNT-5954: the raw URL (containing e.g. email, name) was
	 * passed directly into the log context, while the human-readable log message correctly
	 * used the redacted URL.
	 */
	public function test_get_request_url_is_redacted_in_log_context() {
		$mock_logger          = $this->getMockBuilder( 'WC_Logger' )
			->setMethods( [ 'log' ] )
			->getMock();
		$mock_internal_logger = new Logger( $mock_logger, WC_Payments::mode() );

		$captured_context = null;
		$mock_logger
			->expects( $this->atLeastOnce() )
			->method( 'log' )
			->willReturnCallback(
				function ( $level, $message, $context ) use ( &$captured_context ) {
					if ( false !== strpos( $message, 'API REQUEST' ) ) {
						$captured_context = $context;
					}
				}
			);

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->will(
				$this->returnValue(
					[
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
						'body'     => wp_json_encode( [ 'status' => true ] ),
					]
				)
			);

		$request_params = [
			'email'  => 'customer@example.com',
			'search' => [ 'some-secret' ],
		];
		$this->request_with_logger( $mock_internal_logger, [ $request_params, 'abc', 'GET' ] );

		$this->assertNotNull( $captured_context, 'API REQUEST log entry was not captured.' );
		$this->assertArrayHasKey( 'request', $captured_context );
		$this->assertArrayHasKey( 'url', $captured_context['request'] );
		$logged_url = $captured_context['request']['url'];
		$this->assertStringNotContainsString( 'customer@example.com', rawurldecode( $logged_url ) );
		$this->assertStringNotContainsString( 'some-secret', $logged_url );
		parse_str( (string) wp_parse_url( $logged_url, PHP_URL_QUERY ), $query );
		$this->assertSame(
			'(redacted)',
			$query['email'] ?? null,
			'The email query value must be redacted in the log context URL.'
		);
	}

	/**
	 * Captures API diagnostics using the case's logger during the request.
	 *
	 * @param Logger $logger Logger that captures the messages for this case.
	 * @param array  $arguments API request arguments.
	 */
	private function request_with_logger( Logger $logger, array $arguments ): void {
		$container    = wcpay_get_test_container();
		$replacements = new ReflectionProperty( ExtendedContainer::class, 'replacements' );
		$replacements->setAccessible( true );
		$original_replacements = $replacements->getValue( $container );
		$fixture_services      = [
			Logger::class        => $logger,
			LoggerContext::class => new LoggerContext(),
		];

		try {
			// The first log entry initializes context from the request and mode.
			foreach ( $fixture_services as $service => $instance ) {
				$container->replace( $service, $instance );
			}
			WC_Payments::mode()->dev();

			$request_method = new ReflectionMethod( $this->payments_api_client, 'request' );
			$request_method->setAccessible( true );
			$request_method->invokeArgs( $this->payments_api_client, $arguments );
		} finally {
			$current_replacements  = array_diff_key( $replacements->getValue( $container ) ?? [], $fixture_services );
			$current_replacements += array_intersect_key( $original_replacements ?? [], $fixture_services );
			$replacements->setValue( $container, [] === $current_replacements && null === $original_replacements ? null : $current_replacements );
		}
	}

	/**
	 * Test a sucessful fetch of disputes summary
	 *
	 * @throws Exception
	 */
	public function test_get_disputes_summary_success() {
		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/disputes/summary?test_mode=0&status_is=needs_response&search%5B0%5D=won&search%5B1%5D=lost',
			'GET',
			[
				'data' => [
					'count' => 4,
				],
			]
		);

		$disputes_summary = $this->payments_api_client->get_disputes_summary(
			[
				'status_is' => 'needs_response',
				'search'    => [ 'won', 'lost' ],
			]
		);
		$this->assertSame( 4, $disputes_summary['data']['count'] );
	}

	public function test_get_woopay_eligibility_success() {
		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/accounts/platform_checkout?test_mode=0',
			'GET',
			[
				'platform_checkout_eligible' => true,
			]
		);

		$response = $this->payments_api_client->get_woopay_eligibility();
		$this->assertTrue( $response['platform_checkout_eligible'] );
	}

	public function test_request_capability_is_deprecated_and_still_sends_request() {
		$this->setExpectedDeprecated( 'WC_Payments_API_Client::request_capability' );
		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/accounts/capabilities',
			'POST',
			[
				'status' => 'pending',
			]
		);

		$response = $this->payments_api_client->request_capability( 'card_payments', true );

		$this->assertSame( 'pending', $response['status'] );
	}

	/**
	 * Test a sucessful fetch of documents summary
	 *
	 * @throws Exception
	 */
	public function test_get_documents_summary_success() {
		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/documents/summary?test_mode=0',
			'GET',
			[
				'data' => [
					'count' => 12,
				],
			]
		);

		$documents_summary = $this->payments_api_client->get_documents_summary();
		$this->assertSame( 12, $documents_summary['data']['count'] );
	}

	/**
	 * Test a successful fetch of a document
	 *
	 * @throws Exception
	 */
	public function test_get_document_success() {
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $request ) {
						$this->assertSame( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/documents/someDocument?test_mode=0', $request['url'] );
						$this->assertSame( 'GET', $request['method'] );
						return true;
					}
				)
			)
			->will(
				$this->returnValue(
					[
						'headers'  => [ 'content-type' => 'text/html' ],
						'body'     => '<html><body>Document</body></html>',
						'response' => [
							'code'    => 200,
							'message' => 'OK',
						],
					]
				)
			);

		$documents_summary = $this->payments_api_client->get_document( 'someDocument' );
		$this->assertSame( '<html><body>Document</body></html>', $documents_summary['body'] );
		$this->assertSame( 'text/html', $documents_summary['headers']['content-type'] );
	}

	/**
	 * Test fetch of a document that errors
	 *
	 * @throws Exception
	 */
	public function test_get_document_error() {
		$this->set_http_mock_response(
			404,
			[
				'code'    => 'wcpay_document_not_found',
				'message' => 'Document not found',
				'data'    => [ 'status' => 404 ],
			]
		);

		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Error: Document not found' );

		$this->payments_api_client->get_document( 'someDocument' );
	}

	/**
	 * A file over the site's upload limit is rejected with that limit in the message.
	 *
	 * @dataProvider provider_upload_file_over_site_limit
	 *
	 * @param array  $file_params The file params PHP gives the request.
	 * @param string $ini_setting The PHP setting that rejected the file.
	 */
	public function test_upload_file_over_site_limit_names_the_limit( array $file_params, string $ini_setting ) {
		// Multisite media quotas lower wp_max_upload_size() but don't apply to evidence.
		$media_quota_filter = function () {
			return 1;
		};
		add_filter( 'upload_size_limit', $media_quota_filter );
		$php_limit = size_format( wp_convert_hr_to_bytes( ini_get( $ini_setting ) ) );

		$request = new WP_REST_Request( 'POST' );
		$request->set_file_params( $file_params );

		$this->mock_http_client->expects( $this->never() )->method( 'remote_request' );

		try {
			$this->payments_api_client->upload_file( $request );
			$this->fail( 'Expected an API_Exception.' );
		} catch ( API_Exception $e ) {
			$this->assertSame( "This file exceeds the maximum upload size of $php_limit for this site.", $e->getMessage() );
			$this->assertSame( 'wcpay_evidence_file_max_size', $e->get_error_code() );
		} finally {
			remove_filter( 'upload_size_limit', $media_quota_filter );
		}
	}

	public function provider_upload_file_over_site_limit(): array {
		return [
			'over upload_max_filesize' => [ [ 'file' => [ 'error' => UPLOAD_ERR_INI_SIZE ] ], 'upload_max_filesize' ],
			'over post_max_size'       => [ [], 'post_max_size' ],
		];
	}

	/**
	 * Test that API client will retry request in case of network error
	 *
	 * POST calls have `Idempotency-Key` set in the `request`, thus are
	 * possible to retry.
	 *
	 * @throws Exception in case of the test failure.
	 */
	public function test_request_retries_post_on_network_failure() {
		$keys = [];
		$this->mock_http_client
			->expects( $this->exactly( 4 ) )
			->method( 'remote_request' )
			->with( $this->capture_post_idempotency_keys( 'intentions', $keys ) )
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'result' => 'error' ] ),
					'response' => [
						'code'    => 0,
						'message' => 'Unknown network error',
					],
				]
			);

		$request = $this->create_intention_request();
		$start   = microtime( true );
		$result  = $this->payments_api_client->send_request( $request );
		$waited  = microtime( true ) - $start;

		$this->assertSame( [ 'result' => 'error' ], $result );
		$this->assertGreaterThanOrEqual( 1.75, $waited, 'The retries wait 250, 500 and 1,000 ms.' );
		$this->assert_retries_used_one_idempotency_key( $keys );
	}

	/**
	 * Test that API client will retry request in case of network error
	 * indicated by Connection_Exception.
	 *
	 * POST calls have `Idempotency-Key` set in the `request`, thus are
	 * possible to retry.
	 *
	 * @throws Exception in case of the test failure.
	 */
	public function test_request_retries_post_on_network_failure_exception() {
		$keys        = [];
		$early_error = $this->throwException( new Connection_Exception( 'Http request failed. Reason: Connection reset', 'wcpay_http_request_failed', 500 ) );
		$last_error  = $this->throwException( new Connection_Exception( 'Http request failed. Reason: Connection timed out', 'wcpay_http_request_failed', 500 ) );
		$this->mock_http_client
			->expects( $this->exactly( 4 ) )
			->method( 'remote_request' )
			->with( $this->capture_post_idempotency_keys( 'intentions', $keys ) )
			->willReturnOnConsecutiveCalls( $early_error, $early_error, $early_error, $last_error );

		$request = $this->create_intention_request();
		try {
			$this->payments_api_client->send_request( $request );
		} catch ( Connection_Exception $exception ) {
			$this->assertSame( 'wcpay_http_request_failed', $exception->get_error_code() );
			$this->assertSame( 'Http request failed. Reason: Connection timed out', $exception->getMessage() );
			$this->assert_retries_used_one_idempotency_key( $keys );
			return;
		}

		$this->fail( 'The request should throw a connection error after retries are exhausted.' );
	}

	/**
	 * Test that API client will retry request in case of network error
	 * and stop on success.
	 *
	 * POST calls have `Idempotency-Key` set in the `request`, thus are
	 * possible to retry.
	 *
	 * @throws Exception in case of the test failure.
	 */
	public function test_request_retries_post_on_network_failure_exception_and_stops_on_success() {
		$keys = [];
		$this->mock_http_client
			->expects( $this->exactly( 3 ) )
			->method( 'remote_request' )
			->with( $this->capture_post_idempotency_keys( 'intentions', $keys ) )
			->willReturnOnConsecutiveCalls(
				$this->throwException(
					new Connection_Exception( 'HTTP request failed', 'wcpay_http_request_failed', 500 )
				),
				$this->throwException(
					new Connection_Exception( 'HTTP request failed', 'wcpay_http_request_failed', 500 )
				),
				[
					'body'     => wp_json_encode(
						[
							'id'            => 'pi_recovered123',
							'object'        => 'payment_intent',
							'amount'        => 1250,
							'currency'      => strtolower( Currency_Code::UNITED_STATES_DOLLAR ),
							'status'        => Intent_Status::REQUIRES_PAYMENT_METHOD,
							'client_secret' => 'pi_recovered123_secret_example',
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$request = $this->create_intention_request();
		$result  = $this->payments_api_client->send_request( $request );
		ksort( $result );

		$this->assertSame(
			[
				'amount'        => 1250,
				'client_secret' => 'pi_recovered123_secret_example',
				'currency'      => 'usd',
				'id'            => 'pi_recovered123',
				'object'        => 'payment_intent',
				'status'        => 'requires_payment_method',
			],
			$result
		);
		$this->assert_retries_used_one_idempotency_key( $keys );
	}

	/**
	 * Test that API client will not retry if connection exception indicates there
	 * was a response.
	 *
	 * @throws Exception in case of the test failure.
	 */
	public function test_request_doesnt_retry_on_other_exceptions() {
		$this->mock_http_client
			->expects( $this->exactly( 1 ) )
			->method( 'remote_request' )
			->willThrowException(
				new Exception( 'Random exception' )
			);

		$this->expectException( Exception::class );

		PHPUnit_Utils::call_method(
			$this->payments_api_client,
			'request',
			[ [], 'intentions', 'POST' ]
		);
	}

	/**
	 * Test that API client will retry request in case of network error with
	 * Idempotency-Key header
	 *
	 * @throws Exception in case of the test failure.
	 */
	public function test_request_retries_get_with_idempotency_header_on_network_failure() {
		$this->mock_http_client
			->expects( $this->exactly( 4 ) )
			->method( 'remote_request' )
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'result' => 'error' ] ),
					'response' => [
						'code'    => 0,
						'message' => 'Unknown network error',
					],
				]
			);

		$callable = function ( $headers ) {
			$headers['Idempotency-Key'] = 'ik_42';
			return $headers;
		};

		add_filter(
			'wcpay_api_request_headers',
			$callable,
			10,
			2
		);

		PHPUnit_Utils::call_method(
			$this->payments_api_client,
			'request',
			[ [], 'intentions', 'GET' ]
		);

		remove_filter(
			'wcpay_api_request_headers',
			$callable,
			10
		);
	}

	/**
	 * Test that API client won't retry GET request without Idemptency-Key header.
	 *
	 * @throws Exception in case of the test failure.
	 */
	public function test_request_doesnt_retry_get_without_idempotency_header_on_network_failure() {
		$this->mock_http_client
			->expects( $this->exactly( 1 ) )
			->method( 'remote_request' )
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'result' => 'error' ] ),
					'response' => [
						'code'    => 0,
						'message' => 'Unknown network error',
					],
				]
			);

		PHPUnit_Utils::call_method(
			$this->payments_api_client,
			'request',
			[ [], 'intentions', 'GET' ]
		);
	}

	public function test_update_compatibility_data() {
		// Arrange: Set expectation and return for remote_request.
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'result' => 'success' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		// Act: Get the result of updating the data.
		$result = $this->payments_api_client->update_compatibility_data(
			[
				'woocommerce_core_version' => WC_VERSION,
			]
		);

		// Assert: Confirm we get the expected response.
		$this->assertSame( 'success', $result['result'] );
	}

	public function test_get_readers_charge_summary() {
		$transaction_id = uniqid( 'trx_' );
		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->willReturn(
				[
					'body'     => wp_json_encode(
						[
							'result' => 'success',
							'data'   => [
								(object) [
									'reader_id' => 'reader_1',
									'count'     => 1,
									'status'    => 'active',
									'fee'       => [
										'amount'   => 100,
										'currency' => Currency_Code::UNITED_STATES_DOLLAR,
									],
								],
							],
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$result = $this->payments_api_client->get_readers_charge_summary( '2024-01-01', $transaction_id );
		$this->assertSame( 1, $result['data'][0]['count'] );
	}


	public function test_get_tracking_info() {
		$expect = [ 'hosting-provider' => 'test' ];

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->willReturn(
				[
					'body'     => wp_json_encode( $expect ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$result = $this->payments_api_client->get_tracking_info();

		$this->assertEquals( $expect, $result );
	}

	public function test_throws_api_merchant_exception() {
		$mock_response                  = [];
		$mock_response['error']['code'] = 'card_declined';
		$mock_response['error']['payment_intent']['charges']['data'][0]['outcome']['seller_message'] = 'Bank declined';
		$this->set_http_mock_response(
			401,
			$mock_response
		);

		try {
			// This is a dummy call to trigger the response so that our test can validate the exception.
			$this->payments_api_client->create_subscription();
			$this->fail( 'Expected API_Merchant_Exception was not thrown.' );
		} catch ( API_Merchant_Exception $e ) {
			$this->assertSame( 'card_declined', $e->get_error_code() );
			$this->assertSame( 'Bank declined', $e->get_merchant_message() );
		}
	}

	public function test_api_merchant_exception_includes_payment_intent_id() {
		$mock_response                                  = [];
		$mock_response['error']['code']                 = 'card_declined';
		$mock_response['error']['payment_intent']['id'] = 'pi_mock_failed_123';
		$mock_response['error']['payment_intent']['charges']['data'][0]['outcome']['seller_message'] = 'Bank declined';
		$this->set_http_mock_response(
			401,
			$mock_response
		);

		try {
			$this->payments_api_client->create_subscription();
			$this->fail( 'Expected API_Merchant_Exception was not thrown.' );
		} catch ( API_Merchant_Exception $e ) {
			$this->assertSame( 'pi_mock_failed_123', $e->get_intent_id() );
		}
	}

	public function test_api_exception_includes_payment_intent_id() {
		$mock_response                                  = [];
		$mock_response['error']['code']                 = 'incorrect_cvc';
		$mock_response['error']['type']                 = 'card_error';
		$mock_response['error']['payment_intent']['id'] = 'pi_mock_failed_456';
		$this->set_http_mock_response(
			402,
			$mock_response
		);

		try {
			$this->payments_api_client->create_subscription();
			$this->fail( 'Expected API_Exception was not thrown.' );
		} catch ( API_Exception $e ) {
			$this->assertSame( 'pi_mock_failed_456', $e->get_intent_id() );
		}
	}

	public function test_api_exception_intent_id_is_null_when_no_payment_intent() {
		$mock_response                     = [];
		$mock_response['error']['code']    = 'resource_missing';
		$mock_response['error']['message'] = 'No such payment_method: pm_123.';
		$this->set_http_mock_response(
			400,
			$mock_response
		);

		try {
			$this->payments_api_client->create_subscription();
			$this->fail( 'Expected API_Exception was not thrown.' );
		} catch ( API_Exception $e ) {
			$this->assertNull( $e->get_intent_id() );
		}
	}

	/**
	 * Test sending store setup data.
	 */
	public function test_send_store_setup() {
		$store_setup_data = [
			'store_name'    => 'Test Store',
			'store_url'     => 'https://example.com',
			'store_country' => 'US',
		];

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $data ): bool {
						$this->validate_default_remote_request_params( $data, 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/accounts/store_setup', 'POST', false );
						return true;
					}
				),
				wp_json_encode(
					[
						'test_mode' => false,
						'snapshot'  => [
							'store_name'    => 'Test Store',
							'store_url'     => 'https://example.com',
							'store_country' => 'US',
						],
					]
				),
				true,
				false
			)
			->willReturn(
				[
					'body'     => wp_json_encode(
						[
							'result' => 'success',
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$result = $this->payments_api_client->send_store_setup( $store_setup_data );

		$this->assertSame( 'success', $result['result'] );
	}

	/**
	 * Set up http mock response.
	 *
	 * @param int $status_code status code for the mocked response.
	 * @param array $body body for the mocked response.
	 * @param array $headers headers for the mocked response.
	 * @param array $cookies cookies to be used in the mocked response.
	 */
	private function set_http_mock_response( $status_code, $body = [], $headers = [], $cookies = [] ) {
		$this->mock_http_client
			->expects( $this->any() )
			->method( 'remote_request' )
			->will(
				$this->returnValue(
					[
						'headers'  => $headers,
						'body'     => wp_json_encode( $body ),
						'response' => [
							'code'    => $status_code,
							'message' => 'OK',
						],
						'cookies'  => $cookies,
						'filename' => null,
					]
				)
			);
	}

	/**
	 * Expects one request to the given URL and method and returns the given response.
	 *
	 * @param string $url                  The expected URL.
	 * @param string $method               The expected HTTP method.
	 * @param array  $body                 The response body.
	 * @param int    $status_code           The response HTTP status.
	 * @param array  $expected_json_fields  Fields and values to verify in the request body.
	 */
	private function expect_http_request( string $url, string $method, array $body, int $status_code = 200, array $expected_json_fields = [] ) {
		$request_matchers = [
			$this->callback(
				function ( $request ) use ( $url, $method ) {
					$this->assertSame( $url, $request['url'] );
					$this->assertSame( $method, $request['method'] );
					return true;
				}
			),
		];
		if ( $expected_json_fields ) {
			$request_matchers[] = $this->callback(
				function ( $json ) use ( $expected_json_fields ) {
					$fields = json_decode( $json, true );
					foreach ( $expected_json_fields as $field => $value ) {
						$this->assertSame( $value, $fields[ $field ] ?? null, $field );
					}
					return true;
				}
			);
		}

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with( ...$request_matchers )
			->willReturn(
				[
					'headers'  => [],
					'body'     => wp_json_encode( $body ),
					'response' => [
						'code'    => $status_code,
						'message' => get_status_header_desc( $status_code ),
					],
					'cookies'  => [],
					'filename' => null,
				]
			);
	}

	/**
	 * Mock/validate default remote HTTP Params
	 *
	 * @param array $data The request args.
	 * @param string $url The expected URL.
	 * @param string $method The expected HTTP method.
	 * @param bool $blocking Whether the request is blocking. Default true.
	 */
	private function validate_default_remote_request_params( $data, $url, $method, $blocking = true ) {
		$this->assertIsArray( $data );
		$this->assertCount( 6, $data );
		$this->assertArrayHasKey( 'url', $data );
		$this->assertSame( $url, $data['url'] );
		$this->assertNotFalse( filter_var( $data['url'], FILTER_VALIDATE_URL ) );
		$this->assertArrayHasKey( 'method', $data );
		$this->assertSame( $method, $data['method'] );
		$this->assertArrayHasKey( 'headers', $data );
		$this->assertArrayHasKey( 'Idempotency-Key', $data['headers'] );
		$this->assertNotEmpty( $data['headers']['Idempotency-Key'] );
		$this->assertArrayHasKey( 'User-Agent', $data['headers'] );
		$this->assertNotEmpty( $data['headers']['User-Agent'] );
		$this->assertArrayHasKey( 'Content-Type', $data['headers'] );
		$this->assertSame( 'application/json; charset=utf-8', $data['headers']['Content-Type'] );
		$this->assertArrayHasKey( 'url', $data );
		$this->assertArrayHasKey( 'timeout', $data );
		$this->assertSame( 70, $data['timeout'] );
		$this->assertArrayHasKey( 'connect_timeout', $data );
		$this->assertSame( 70, $data['connect_timeout'] );
		$this->assertArrayHasKey( 'blocking', $data );
		$this->assertSame( $blocking, $data['blocking'] );
	}

	/**
	 * Returns the mock compatibility data.
	 *
	 * @param array $args If any values need to be overridden, the values can be added here.
	 *
	 * @return array
	 */
	private function get_mock_compatibility_data( array $args = [] ): array {
		return array_merge(
			[
				'woopayments_version'    => WCPAY_VERSION_NUMBER,
				'woocommerce_version'    => WC_VERSION,
				'woocommerce_permalinks' => get_option( 'woocommerce_permalinks' ),
				'woocommerce_shop'       => get_permalink( wc_get_page_id( 'shop' ) ),
				'woocommerce_cart'       => get_permalink( wc_get_page_id( 'cart' ) ),
				'woocommerce_checkout'   => get_permalink( wc_get_page_id( 'checkout' ) ),
				'blog_theme'             => 'default',
				'active_plugins'         => [],
				'post_types_count'       => [
					'post'       => 0,
					'page'       => 4,
					'attachment' => 0,
					'product'    => 0,
				],
			],
			$args
		);
	}

	/**
	 * Creates the default WooCommerce pages for test purposes.
	 *
	 * @return array Array of post IDs that were created.
	 */
	private function create_woocommerce_default_pages(): array {
		// Note: Inspired by WC_Install::create_pages().

		$pages = [
			'shop'           => [
				'name'    => 'shop',
				'title'   => 'Shop',
				'content' => '',
			],
			'cart'           => [
				'name'    => 'cart',
				'title'   => 'Cart',
				'content' => '',
			],
			'checkout'       => [
				'name'    => 'checkout',
				'title'   => 'Checkout',
				'content' => '',
			],
			'myaccount'      => [
				'name'    => 'my-account',
				'title'   => 'My account',
				'content' => '',
			],
			'refund_returns' => [
				'name'        => 'refund_returns',
				'title'       => 'Refund and Returns Policy',
				'content'     => '',
				'post_status' => 'draft',
			],
		];

		$page_ids = [];
		foreach ( $pages as $key => $page ) {
			$page_ids[] = wc_create_page(
				esc_sql( $page['name'] ),
				'woocommerce_' . $key . '_page_id',
				$page['title'],
				$page['content'],
				'',
				! empty( $page['post_status'] ) ? $page['post_status'] : 'publish'
			);
		}

		return $page_ids;
	}

	/**
	 * @dataProvider data_suggested_dispute_product_type
	 *
	 * @param array  $item_types Item fixtures to add to the order.
	 * @param string $expected_product_type Evidence product type shown to the merchant.
	 * @param string $evidence_types_flag Whether additional evidence types are enabled.
	 */
	public function test_build_order_info_suggests_dispute_product_type( array $item_types, string $expected_product_type, string $evidence_types_flag = '1' ) {
		$order    = new WC_Order();
		$products = [];
		foreach ( $item_types as $type ) {
			if ( 'shipping' === $type ) {
				$order->add_item( new WC_Order_Item_Shipping() );
				continue;
			}

			$item = new WC_Order_Item_Product();
			$order->add_item( $item );
			if ( 'missing' === $type ) {
				$products[ spl_object_id( $item ) ] = false;
				continue;
			}

			if ( in_array( $type, [ 'booking', 'physical_booking' ], true ) ) {
				// Provide the type exposed by the WooCommerce Bookings extension.
				$product = new class() extends WC_Product_Simple {
					public function get_type() {
						return 'booking';
					}
				};
			} else {
				$product = new WC_Product_Simple();
			}
			$product->set_virtual( in_array( $type, [ 'virtual', 'booking' ], true ) );
			$products[ spl_object_id( $item ) ] = $product;
		}

		$get_order_item_product = static function ( $product, WC_Order_Item_Product $item ) use ( $products ) {
			return $products[ spl_object_id( $item ) ] ?? $product;
		};
		$include_shipping       = static function ( $items, $source_order, $types ) use ( $order ) {
			if ( $source_order === $order && [ 'line_item' ] === $types ) {
				$items += $order->get_items( 'shipping' );
			}
			return $items;
		};
		$evidence_option        = 'pre_option_' . WC_Payments_Features::DISPUTE_ADDITIONAL_EVIDENCE_TYPES;
		$get_evidence_flag      = static function () use ( $evidence_types_flag ) {
			return $evidence_types_flag;
		};

		add_filter( $evidence_option, $get_evidence_flag );
		add_filter( 'woocommerce_order_item_product', $get_order_item_product, 10, 2 );
		if ( in_array( 'shipping', $item_types, true ) ) {
			// WooCommerce normally requests only line items. Exercise a list extended by a filter.
			add_filter( 'woocommerce_order_get_items', $include_shipping, 10, 3 );
		}
		try {
			$result = $this->payments_api_client->build_order_info( $order );

			$this->assertSame( $expected_product_type, $result['suggested_product_type'] );
		} finally {
			remove_filter( 'woocommerce_order_get_items', $include_shipping, 10 );
			remove_filter( 'woocommerce_order_item_product', $get_order_item_product, 10 );
			remove_filter( $evidence_option, $get_evidence_flag );
		}
	}

	/**
	 * Test updating a dispute with or without Visa compliance flag based on dispute reason.
	 *
	 * @dataProvider data_update_dispute_visa_compliance
	 * @throws API_Exception
	 */
	public function test_update_dispute_visa_compliance_flag( $dispute_reason, $should_have_flag ) {
		$dispute_id = 'dp_test123';
		$evidence   = [
			'product_description'    => 'Product description',
			'customer_name'          => 'Customer Name',
			'uncategorized_text'     => 'Additional details',
			'customer_email_address' => 'customer@example.com',
			'customer_purchase_ip'   => '1.2.3.4',
			'billing_address'        => '123 Main St',
			'receipt'                => 'file_123',
			'customer_signature'     => 'file_456',
			'shipping_documentation' => 'file_789',
		];
		$submit     = true;
		$metadata   = [ 'order_id' => '123' ];

		// Mock the HTTP client to first return dispute details, then accept the update.
		$this->mock_http_client
			->expects( $this->exactly( 2 ) )
			->method( 'remote_request' )
			->willReturnCallback(
				function ( $data, $body, $is_site_specific ) use ( $dispute_id, $evidence, $metadata, $dispute_reason, $should_have_flag ) {
					// First call: GET dispute to check the reason.
					if ( strpos( $data['url'], '/disputes/' . $dispute_id ) !== false && 'GET' === $data['method'] ) {
						return [
							'body'     => wp_json_encode(
								[
									'id'     => $dispute_id,
									'charge' => 'ch_test123',
									'reason' => $dispute_reason,
									'status' => 'needs_response',
								]
							),
							'response' => [
								'code'    => 200,
								'message' => 'OK',
							],
						];
					}

					// Second call: POST to update the dispute.
					if ( strpos( $data['url'], '/disputes/' . $dispute_id ) !== false && 'POST' === $data['method'] ) {
						$this->assertTrue( $is_site_specific );
						// Validate the request parameters.
						$this->validate_default_remote_request_params(
							$data,
							'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/disputes/' . $dispute_id,
							'POST'
						);

						// Validate the body contains or doesn't contain the Visa compliance flag.
						$decoded = json_decode( $body, true );

						// Verify the standard evidence is present.
						$this->assertArrayHasKey( 'evidence', $decoded );
						// Verify the Visa compliance flag presence based on dispute reason.
						if ( $should_have_flag ) {
							$this->assertArrayHasKey( 'enhanced_evidence', $decoded['evidence'] );
							$this->assertArrayHasKey( 'visa_compliance', $decoded['evidence']['enhanced_evidence'] );
							$this->assertArrayHasKey( 'fee_acknowledged', $decoded['evidence']['enhanced_evidence']['visa_compliance'] );
							$this->assertEquals( 'true', $decoded['evidence']['enhanced_evidence']['visa_compliance']['fee_acknowledged'] );
							$evidence_without_flag = $decoded['evidence'];
							unset( $evidence_without_flag['enhanced_evidence'] );
							$this->assertEquals( $evidence, $evidence_without_flag );
						} else {
							// Evidence shouldn't be modified.
							$this->assertEquals( $evidence, $decoded['evidence'] );
						}

						// Verify the submit flag is set.
						$this->assertArrayHasKey( 'submit', $decoded );
						$this->assertTrue( $decoded['submit'] );

						// Verify the metadata is present.
						$this->assertArrayHasKey( 'metadata', $decoded );
						$this->assertEquals( $metadata, $decoded['metadata'] );

						return [
							'body'     => wp_json_encode(
								[
									'id'       => $dispute_id,
									'charge'   => 'ch_test123',
									'reason'   => $dispute_reason,
									'status'   => 'under_review',
									'evidence' => $evidence,
								]
							),
							'response' => [
								'code'    => 200,
								'message' => 'OK',
							],
						];
					}

					return [
						'body'     => wp_json_encode( [] ),
						'response' => [
							'code'    => 404,
							'message' => 'Not Found',
						],
					];
				}
			);

		// Call the method under test.
		$result = $this->update_dispute_with_fresh_cache( $dispute_id, $evidence, $submit, $metadata );

		$this->assertSame( 'dp_test123', $result['id'] );
		$this->assertSame( 'under_review', $result['status'] ?? null );
	}

	/**
	 * Uses a real cache so the dispute update can invalidate it without clearing
	 * the caller's in-memory values.
	 *
	 * @param string $dispute_id Dispute ID.
	 * @param array  $evidence Merchant evidence.
	 * @param bool   $submit Whether to submit the evidence.
	 * @param array  $metadata Dispute metadata.
	 * @return array Updated dispute.
	 */
	private function update_dispute_with_fresh_cache( string $dispute_id, array $evidence, bool $submit, array $metadata ) {
		$original_cache = WC_Payments::get_database_cache();
		WC_Payments::set_database_cache( new Database_Cache() );

		try {
			return $this->payments_api_client->update_dispute( $dispute_id, $evidence, $submit, $metadata );
		} finally {
			WC_Payments::set_database_cache( $original_cache );
		}
	}

	/**
	 * Data provider for test_update_dispute_visa_compliance_flag.
	 */
	public function data_update_dispute_visa_compliance() {
		return [
			'noncompliant_dispute_should_have_flag'   => [
				'dispute_reason'   => 'noncompliant',
				'should_have_flag' => true,
			],
			'fraudulent_dispute_should_not_have_flag' => [
				'dispute_reason'   => 'fraudulent',
				'should_have_flag' => false,
			],
			'product_unacceptable_dispute_should_not_have_flag' => [
				'dispute_reason'   => 'product_unacceptable',
				'should_have_flag' => false,
			],
		];
	}

	public function data_suggested_dispute_product_type() {
		return [
			'empty_order'                              => [ [], 'physical_product' ],
			'single_physical_product'                  => [ [ 'physical' ], 'physical_product' ],
			'single_virtual_product'                   => [ [ 'virtual' ], 'digital_product_or_service' ],
			'multiple_products_mixed'                  => [ [ 'physical', 'virtual' ], 'multiple' ],
			'multiple_physical_products'               => [ [ 'physical', 'physical' ], 'multiple' ],
			'multiple_virtual_products'                => [ [ 'virtual', 'virtual' ], 'multiple' ],
			'order_with_non_product_items'             => [ [ 'virtual', 'shipping' ], 'digital_product_or_service' ],
			'order_with_invalid_product'               => [ [ 'missing' ], 'physical_product' ],
			'single_booking_product'                   => [ [ 'booking' ], 'booking_reservation' ],
			'single_booking_product_flag_off'          => [ [ 'booking' ], 'digital_product_or_service', '0' ],
			'single_booking_product_physical_flag_off' => [ [ 'physical_booking' ], 'physical_product', '0' ],
			'multiple_booking_products'                => [ [ 'booking', 'booking' ], 'multiple' ],
			'booking_physical_mixed'                   => [ [ 'booking', 'physical' ], 'multiple' ],
		];
	}

	/**
	 * Delete test posts that were created during a unit test.
	 *
	 * @param array $post_ids Array of post IDs to delete.
	 */
	private function delete_test_posts( array $post_ids = [] ) {
		foreach ( $post_ids as $post_id ) {
			wp_delete_post( (int) $post_id, true );
		}
	}

	/**
	 * Tests that get_dispute_summary returns correct data for a valid dispute ID.
	 */
	public function test_get_dispute_summary_success(): void {
		$dispute_id = 'dp_123456789';

		// Mock the expected response from the API.
		$expected_response = [
			'id'              => $dispute_id,
			'fee'             => 1500,
			'network_cost'    => 500,
			'currency'        => 'usd',
			'disputed_amount' => 5000,
			'exchange_rate'   => 1,
		];

		$this->expect_http_request( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/disputes/dp_123456789/summary?test_mode=0', 'GET', $expected_response );

		// Act: Call the method.
		$result = $this->payments_api_client->get_dispute_summary( $dispute_id );

		// Assert: Check that the response matches the expected data.
		$this->assertEquals( $expected_response, $result );
	}

	/**
	 * Tests that get_dispute_summary throws exception for invalid dispute ID.
	 */
	public function test_get_dispute_summary_invalid_id(): void {
		$dispute_id = 'invalid_id_with_special_chars!';

		// Expect an API exception to be thrown.
		$this->expectException( API_Exception::class );
		$this->expectExceptionMessage( 'Route param validation failed.' );

		// Act: Call the method with invalid ID.
		$this->payments_api_client->get_dispute_summary( $dispute_id );
	}

	/**
	 * Tests that get_dispute_summary handles API errors correctly.
	 */
	public function test_get_dispute_summary_api_error(): void {
		$dispute_id = 'dp_123456789';
		$this->expect_http_request(
			'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/disputes/dp_123456789/summary?test_mode=0',
			'GET',
			[
				'error' => [
					'code'    => 'resource_missing',
					'message' => "No such dispute: 'dp_123456789'",
				],
			],
			404
		);

		try {
			$this->payments_api_client->get_dispute_summary( $dispute_id );
		} catch ( API_Exception $exception ) {
			$this->assertSame( 404, $exception->get_http_code() );
			$this->assertSame( 'resource_missing', $exception->get_error_code() );
			$this->assertStringContainsString( "No such dispute: 'dp_123456789'", $exception->getMessage() );
			return;
		}

		$this->fail( 'A missing remote dispute should throw an API exception.' );
	}

	public function test_request_uses_caller_supplied_idempotency_key_and_strips_it_from_body(): void {
		$captured_headers = [];
		$captured_body    = null;

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $args ) use ( &$captured_headers ) {
						$captured_headers = $args['headers'];
						return true;
					}
				),
				$this->callback(
					function ( $body ) use ( &$captured_body ) {
						$captured_body = $body;
						return true;
					}
				)
			)
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'id' => 're_1' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		PHPUnit_Utils::call_method(
			$this->payments_api_client,
			'request',
			[
				[
					'charge'          => 'ch_1',
					'idempotency_key' => 'ik_agent_123',
				],
				'refunds',
				'POST',
			]
		);

		$this->assertSame( 'ik_agent_123', $captured_headers['Idempotency-Key'] );
		$this->assertStringNotContainsString( 'idempotency_key', (string) $captured_body );
	}

	public function test_request_auto_generates_idempotency_key_when_caller_omits_it(): void {
		$keys = [];
		$this->mock_http_client
			->expects( $this->exactly( 2 ) )
			->method( 'remote_request' )
			->with( $this->capture_post_idempotency_keys( 'refunds', $keys ) )
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'id' => 're_test123' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		// Separate partial refunds can carry identical data.
		for ( $i = 0; $i < 2; ++$i ) {
			$request = new Refund_Charge( $this->payments_api_client, $this->mock_http_client );
			$request->set_charge( 'ch_test123' );
			$request->set_amount( 500 );
			$this->payments_api_client->send_request( $request );
		}

		foreach ( $keys as $key ) {
			$this->assertIsString( $key );
			$this->assertNotSame( '', $key );
		}
		$this->assertNotSame( $keys[0], $keys[1] );
	}

	/**
	 * Creates a payment intention request for the retry scenarios.
	 *
	 * @return Create_Intention
	 */
	private function create_intention_request(): Create_Intention {
		$request = new Create_Intention( $this->payments_api_client, $this->mock_http_client );
		$request->set_amount( 1250 );
		$request->set_currency_code( strtolower( Currency_Code::UNITED_STATES_DOLLAR ) );

		return $request;
	}

	/**
	 * Verifies the outgoing POST route and records every attempt's key.
	 *
	 * @param string $endpoint Expected endpoint path.
	 * @param array  $keys     Captured request keys.
	 * @return \PHPUnit\Framework\Constraint\Callback
	 */
	private function capture_post_idempotency_keys( string $endpoint, array &$keys ) {
		return $this->callback(
			function ( $request ) use ( $endpoint, &$keys ) {
				$this->assertSame( 'POST', $request['method'] );
				$this->assertSame( 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/' . $endpoint, $request['url'] );
				$keys[] = $request['headers']['Idempotency-Key'] ?? null;
				return true;
			}
		);
	}

	/**
	 * Requires every attempt of one write to use its original nonempty key.
	 *
	 * @param array $keys Captured request keys in attempt order.
	 */
	private function assert_retries_used_one_idempotency_key( array $keys ): void {
		$this->assertIsString( $keys[0] );
		$this->assertNotSame( '', $keys[0] );
		foreach ( array_slice( $keys, 1 ) as $retry_key ) {
			$this->assertSame( $keys[0], $retry_key );
		}
	}

	public function test_upload_evidence_file_contents_posts_base64_payload_to_files_api(): void {
		$captured_url  = '';
		$captured_body = null;

		$this->mock_http_client
			->expects( $this->once() )
			->method( 'remote_request' )
			->with(
				$this->callback(
					function ( $data ) use ( &$captured_url ): bool {
						$captured_url = $data['url'];
						return true;
					}
				),
				$this->callback(
					function ( $body ) use ( &$captured_body ): bool {
						$captured_body = $body;
						return true;
					}
				)
			)
			->willReturn(
				[
					'body'     => wp_json_encode( [ 'id' => 'file_1' ] ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				]
			);

		$result = $this->payments_api_client->upload_evidence_file_contents(
			'YmFzZTY0ZGF0YQ==',
			'receipt.pdf',
			'application/pdf',
			'dispute_evidence',
			false
		);

		$this->assertSame( [ 'id' => 'file_1' ], $result );
		$this->assertStringContainsString( '/wcpay/files', $captured_url );
		$this->assertStringContainsString( 'YmFzZTY0ZGF0YQ==', (string) $captured_body );
		$this->assertStringContainsString( 'receipt.pdf', (string) $captured_body );
		$this->assertStringContainsString( 'dispute_evidence', (string) $captured_body );
	}

	/**
	 * A charge can have more than one dispute, so the additive `disputes` array
	 * on the server response must survive deserialization onto the charge model.
	 */
	public function test_deserialize_payment_intention_carries_charge_disputes() {
		$disputes = [
			[
				'id'     => 'dp_1',
				'status' => 'needs_response',
			],
			[
				'id'     => 'dp_2',
				'status' => 'under_review',
			],
		];

		$intention_array = [
			'id'            => 'pi_mock',
			'amount'        => 1500,
			'currency'      => Currency_Code::UNITED_STATES_DOLLAR,
			'created'       => ( new DateTime() )->getTimestamp(),
			'status'        => Intent_Status::SUCCEEDED,
			'client_secret' => 'pi_mock_secret',
			'metadata'      => [],
			'charges'       => [
				'total_count' => 1,
				'data'        => [
					[
						'id'       => 'ch_mock',
						'amount'   => 1500,
						'created'  => ( new DateTime() )->getTimestamp(),
						'dispute'  => [ 'id' => 'dp_1' ],
						'disputed' => true,
						'disputes' => $disputes,
					],
				],
			],
		];

		$intent = $this->payments_api_client->deserialize_payment_intention_object_from_array( $intention_array );
		$charge = $intent->get_charge();

		$this->assertSame(
			[
				[
					'id'     => 'dp_1',
					'status' => 'needs_response',
				],
				[
					'id'     => 'dp_2',
					'status' => 'under_review',
				],
			],
			$charge->get_disputes()
		);

		$this->assertSame( [ 'id' => 'dp_1' ], $charge->get_dispute() );

		$this->assertTrue( $charge->get_disputed() );
	}

	/**
	 * Back-compat: a charge with no `disputes` array still deserializes, and the
	 * singular dispute fields are untouched.
	 */
	public function test_deserialize_payment_intention_without_charge_disputes() {
		$intention_array = [
			'id'            => 'pi_mock',
			'amount'        => 1500,
			'currency'      => Currency_Code::UNITED_STATES_DOLLAR,
			'created'       => ( new DateTime() )->getTimestamp(),
			'status'        => Intent_Status::SUCCEEDED,
			'client_secret' => 'pi_mock_secret',
			'metadata'      => [],
			'charges'       => [
				'total_count' => 1,
				'data'        => [
					[
						'id'      => 'ch_mock',
						'amount'  => 1500,
						'created' => ( new DateTime() )->getTimestamp(),
						'dispute' => [ 'id' => 'dp_1' ],
					],
				],
			],
		];

		$intent = $this->payments_api_client->deserialize_payment_intention_object_from_array( $intention_array );
		$charge = $intent->get_charge();

		$this->assertNull( $charge->get_disputes() );

		$this->assertSame( [ 'id' => 'dp_1' ], $charge->get_dispute() );
	}
}
