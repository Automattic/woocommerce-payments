<?php
/**
 * Class WC_REST_Payments_Customer_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Payment_Method;

/**
 * WC_REST_Payments_Customer_Controller_Test unit tests.
 */
class WC_REST_Payments_Customer_Controller_Test extends WCPAY_UnitTestCase {
	/**
	 * Controller under test.
	 *
	 * @var WC_REST_Payments_Customer_Controller
	 */
	private $controller;

	/**
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * @var WC_Payments_Customer_Service|MockObject
	 */
	private $mock_customer_service;

	public function set_up() {
		parent::set_up();

		$gateway = WC_Payments::get_gateway();
		$this->preserve_gateway_settings( $gateway );
		$gateway->settings['upe_enabled_payment_method_ids'] = [ Payment_Method::CARD ];

		$this->mock_api_client       = $this->createMock( WC_Payments_API_Client::class );
		$this->mock_customer_service = $this->createMock( WC_Payments_Customer_Service::class );
		$this->controller            = new WC_REST_Payments_Customer_Controller( $this->mock_api_client, $this->mock_customer_service );
	}

	public function test_get_customer_payment_methods_endpoint_will_return_correct_response_for_card() {

		$request = new WP_REST_Request( 'GET' );
		$request->set_param( 'customer_id', 'cus_saved_cards_fixture' );
		$payment_method         = $this->get_base_payment_method_data();
		$payment_method['type'] = 'card';
		$payment_method['card'] = [
			'brand'                => 'mastercard',
			'checks'               => [
				'address_line1_check'       => 'fail',
				'address_postal_code_check' => 'unchecked',
				'cvc_check'                 => 'pass',
			],
			'country'              => Country_Code::UNITED_STATES,
			'exp_month'            => 11,
			'exp_year'             => 2030,
			'fingerprint'          => 'RSTUvWXZa1b2c3Y4',
			'funding'              => 'debit',
			'generated_from'       => null,
			'last4'                => '5678',
			'networks'             => [
				'available' => [ 'mastercard' ],
				'preferred' => null,
			],
			'three_d_secure_usage' => [
				'supported' => false,
			],
			'wallet'               => null,
		];

		$this->mock_customer_service
			->expects( $this->once() )
			->method( 'get_payment_methods_for_customer' )
			->with( 'cus_saved_cards_fixture', 'card' )
			->willReturn( [ $payment_method ] );

		$response = $this->controller->get_customer_payment_methods( $request );

		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertSame( [ 0 ], array_keys( $data ) );

		$expected_card = [
			'id'              => 'pm_mock',
			'type'            => 'card',
			'billing_details' => [
				'address' => [
					'city'        => 'Los Angeles',
					'country'     => 'US',
					'line1'       => '123 Sunset Blvd',
					'line2'       => 'Apt 456',
					'postal_code' => '90028',
					'state'       => 'CA',
				],
				'email'   => 'john.doe@example.com',
				'name'    => 'John Doe',
				'phone'   => '1234567890',
			],
			'card'            => [
				'brand'     => 'mastercard',
				'last4'     => '5678',
				'exp_month' => 11,
				'exp_year'  => 2030,
			],
		];
		$this->assertSame( $this->sort_response_keys( $expected_card ), $this->sort_response_keys( $data[0] ) );
	}

	/**
	 * Sort the fields of a response object and its nested objects for strict comparisons.
	 *
	 * @param mixed $value Response object or field value.
	 * @return mixed
	 */
	private function sort_response_keys( $value ) {
		if ( is_array( $value ) ) {
			ksort( $value, SORT_STRING );
			foreach ( $value as $key => $field ) {
				$value[ $key ] = $this->sort_response_keys( $field );
			}
		}

		return $value;
	}

	/**
	 * Get base payment method data.
	 *
	 * @return array[]
	 */
	private function get_base_payment_method_data() {
		return [

			'id'              => 'pm_mock',
			'object'          => 'payment_method',
			'billing_details' => [
				'address' => [
					'city'        => 'Los Angeles',
					'country'     => Country_Code::UNITED_STATES,
					'line1'       => '123 Sunset Blvd',
					'line2'       => 'Apt 456',
					'postal_code' => '90028',
					'state'       => 'CA',
				],
				'email'   => 'john.doe@example.com',
				'name'    => 'John Doe',
				'phone'   => '1234567890',
			],
			'created'         => 1692367890,
			'customer'        => 'cus_mock',
			'livemode'        => true,
			'metadata'        => [],
		];
	}
}
