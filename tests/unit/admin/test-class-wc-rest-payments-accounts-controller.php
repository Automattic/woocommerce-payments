<?php
/**
 * Class WC_REST_Payments_Accounts_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\Core\Server\Request\Get_Account;
use WCPay\Core\Server\Response;
use WCPay\Database_Cache;
use WCPay\Exceptions\API_Exception;

/**
 * WC_REST_Payments_Accounts_Controller unit tests.
 */
class WC_REST_Payments_Accounts_Controller_Test extends WCPAY_UnitTestCase {
	/**
	 * Controller under test.
	 *
	 * @var WC_REST_Payments_Accounts_Controller
	 */
	private $controller;

	/**
	 * @var WC_Payments_API_Client&MockObject
	 */
	private $mock_api_client;

	public function set_up() {
		parent::set_up();

		wp_set_current_user( 1 );
		WC_Payments::mode()->test();
		update_option( 'woocommerce_default_country', Country_Code::CANADA );
		update_option( 'woocommerce_currency', Currency_Code::CANADIAN_DOLLAR );

		$this->mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->getMock();
		$this->controller      = new WC_REST_Payments_Accounts_Controller( $this->mock_api_client );

		$cache           = new Database_Cache();
		$account_service = new WC_Payments_Account(
			$this->mock_api_client,
			$cache,
			WC_Payments::get_action_scheduler_service(),
			new WC_Payments_Onboarding_Service( $this->mock_api_client, $cache, WC_Payments::get_session_service() ),
			new WC_Payments_Redirect_Service( $this->mock_api_client )
		);
		$account_service->clear_cache();
		WC_Payments::set_account_service( $account_service );
	}

	public function test_get_account_data_with_connected_account() {
		$this->mock_api_client
			->expects( $this->atLeastOnce() )
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				// We are providing only some of fields, needed for the assertions we are relying to.
				new Response(
					[
						'is_live'          => true,
						'country'          => Country_Code::GERMANY,
						'status'           => 'complete',
						'store_currencies' => [ 'default' => Currency_Code::EURO ],
					]
				)
			);

		$response      = $this->controller->get_account_data();
		$response_data = $response->get_data();

		$this->assertSame( 200, $response->status );
		$this->assertTrue( $response_data['test_mode'] );
		$this->assertSame( 'complete', $response_data['status'] );
		// Pin the country code returned to REST clients independently of the account fixture.
		$this->assertSame( 'DE', $response_data['country'] );
		$this->assertSame( 'EUR', $response_data['store_currencies']['default'] );
	}

	public function test_get_account_data_without_connected_account_and_enabled_onboarding() {
		$this->mock_api_client
			->expects( $this->atLeastOnce() )
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				// Indicates that server connection is ok, but no connected accounts available.
				new Response( [] )
			);

		$response      = $this->controller->get_account_data();
		$response_data = $response->get_data();

		$this->assertSame( 200, $response->status );
		$this->assertTrue( $response_data['test_mode'] );
		$this->assertSame( 'NOACCOUNT', $response_data['status'] );
		$this->assertSame( 'CA', $response_data['country'] );
		$this->assertSame( 'CAD', $response_data['store_currencies']['default'] );
	}

	public function test_get_account_data_without_connected_account_and_disabled_onboarding() {
		$this->mock_api_client
			->expects( $this->atLeastOnce() )
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException(
				new API_Exception( 'On-boarding unavailable.', 'wcpay_on_boarding_disabled', 401 )
			);

		$response      = $this->controller->get_account_data();
		$response_data = $response->get_data();

		$this->assertSame( 200, $response->status );
		$this->assertTrue( $response_data['test_mode'] );
		$this->assertSame( 'ONBOARDING_DISABLED', $response_data['status'] );
		$this->assertSame( 'CA', $response_data['country'] );
		$this->assertSame( 'CAD', $response_data['store_currencies']['default'] );
	}

	public function test_get_account_data_with_card_eligible_present_true() {
		$this->mock_api_client
			->expects( $this->atLeastOnce() )
			->method( 'is_server_connected' )
			->willReturn( true );

		$this->mock_wcpay_request( Get_Account::class )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				new Response(
					[
						'is_live'               => true,
						'card_present_eligible' => true,
					]
				)
			);

		$response      = $this->controller->get_account_data();
		$response_data = $response->get_data();

		$this->assertSame( 200, $response->status );
		$this->assertTrue( $response_data['test_mode'] );
		$this->assertFalse( $response_data['card_present_eligible'] );
	}
}
