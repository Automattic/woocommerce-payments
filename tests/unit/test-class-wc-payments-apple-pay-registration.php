<?php
/**
 * Class WC_Payments_Apple_Pay_Registration_Test
 *
 * @package WooCommerce\\Payments\\Tests
 */

use WCPay\Tracker;

/**
 * WC_Payments_Apple_Pay_Registration unit tests.
 */
class WC_Payments_Apple_Pay_Registration_Test extends WCPAY_UnitTestCase {

	private const REGISTRATION_EVENTS = [
		'wcpay_apple_pay_domain_registration_success',
		'wcpay_apple_pay_domain_registration_failure',
	];

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Apple_Pay_Registration
	 */
	private $wc_apple_pay_registration;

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
	private $mock_account;

	/**
	 * Mock Gateway (card gateway, passed to constructor).
	 *
	 * @var WC_Payment_Gateway_WCPay|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_gateway;

	/**
	 * Mock Apple Pay Gateway.
	 *
	 * @var WC_Payment_Gateway_WCPay|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_apple_pay_gateway;

	/**
	 * Expected domain name for testing.
	 *
	 * @var string
	 */
	private $expected_domain;

	/**
	 * Original payment_gateway_map.
	 *
	 * @var array
	 */
	private $original_payment_gateway_map;

	/**
	 * Tracks events queued before this case.
	 *
	 * @var array
	 */
	private $original_admin_events;

	/**
	 * Raw error option entry from the autoloaded options before the case.
	 *
	 * @var array
	 */
	private $original_autoloaded_error = [];

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->original_payment_gateway_map = $this->get_payment_gateway_map();
		$this->original_admin_events        = Tracker::get_admin_events();
		$this->original_autoloaded_error    = array_intersect_key(
			wp_load_alloptions(),
			[ WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION => true ]
		);

		$this->expected_domain = wp_parse_url( get_site_url(), PHP_URL_HOST );

		$this->mock_api_client = $this->getMockBuilder( 'WC_Payments_API_Client' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_account = $this->getMockBuilder( 'WC_Payments_Account' )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_apple_pay_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();

		$this->wc_apple_pay_registration = new WC_Payments_Apple_Pay_Registration( $this->mock_api_client, $this->mock_account, $this->mock_gateway );
		$this->wc_apple_pay_registration->init_hooks();
	}

	/**
	 * Tear down test.
	 */
	public function tear_down() {
		$this->set_payment_gateway_map( $this->original_payment_gateway_map );
		foreach ( self::REGISTRATION_EVENTS as $event ) {
			if ( array_key_exists( $event, $this->original_admin_events ) ) {
				Tracker::track_admin( $event, $this->original_admin_events[ $event ] );
			} else {
				Tracker::remove_admin_event( $event );
			}
		}
		parent::tear_down();

		// SQL rolls back the option, but WordPress caches its value and its absence separately.
		$option = WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION;
		wp_cache_delete( $option, 'options' );
		$original_entries = [
			'alloptions' => $this->original_autoloaded_error,
			'notoptions' => [],
		];
		foreach ( $original_entries as $cache_key => $original_entry ) {
			$cached_options = wp_cache_get( $cache_key, 'options' );
			if ( ! is_array( $cached_options ) ) {
				continue;
			}

			$restored_options = $cached_options;
			if ( array_key_exists( $option, $original_entry ) ) {
				$restored_options[ $option ] = $original_entry[ $option ];
			} else {
				unset( $restored_options[ $option ] );
			}
			if ( $restored_options !== $cached_options ) {
				wp_cache_set( $cache_key, $restored_options, 'options' );
			}
		}
	}

	public function test_verify_domain_on_new_settings_when_enabled() {
		$this->mock_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		$this->mock_api_client->expects( $this->once() )
			->method( 'register_domain' )
			->with( $this->expected_domain )
			->willReturn(
				[
					'id'        => 'domain_123',
					'apple_pay' => [ 'status' => 'active' ],
				]
			);

		$this->mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'update_option' )
			->withConsecutive(
				[ 'apple_pay_verified_domain', $this->expected_domain ],
				[ 'apple_pay_domain_set', 'yes' ]
			);

		$this->wc_apple_pay_registration->verify_domain_on_new_settings(
			'option_name',
			[ 'enabled' => 'yes' ]
		);
	}

	public function test_verify_domain_on_new_settings_when_not_enabled() {
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( false );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		$this->mock_api_client->expects( $this->never() )->method( 'register_domain' );
		$this->mock_gateway->expects( $this->never() )->method( 'update_option' );

		$this->wc_apple_pay_registration->verify_domain_on_new_settings(
			'option_name',
			[ 'enabled' => 'no' ]
		);
	}

	public function test_verify_domain_on_updated_settings_when_not_enabled() {
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( false );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		$this->mock_api_client->expects( $this->never() )->method( 'register_domain' );
		$this->mock_gateway->expects( $this->never() )->method( 'update_option' );

		$this->wc_apple_pay_registration->verify_domain_on_updated_settings(
			[ 'enabled' => 'no' ],
			[ 'enabled' => 'no' ]
		);
	}

	public function test_verify_domain_on_updated_settings_when_enabled() {
		$this->mock_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		$this->mock_api_client->expects( $this->once() )
			->method( 'register_domain' )
			->with( $this->expected_domain )
			->willReturn(
				[
					'id'        => 'domain_123',
					'apple_pay' => [ 'status' => 'active' ],
				]
			);

		$this->mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'update_option' )
			->withConsecutive(
				[ 'apple_pay_verified_domain', $this->expected_domain ],
				[ 'apple_pay_domain_set', 'yes' ]
			);

		$this->wc_apple_pay_registration->verify_domain_on_updated_settings(
			[ 'enabled' => 'no' ],
			[ 'enabled' => 'yes' ]
		);
	}

	public function test_verify_domain_on_updated_settings_when_already_enabled() {
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		$this->mock_api_client->expects( $this->never() )->method( 'register_domain' );
		$this->mock_gateway->expects( $this->never() )->method( 'update_option' );

		$this->wc_apple_pay_registration->verify_domain_on_updated_settings(
			[ 'enabled' => 'yes' ],
			[ 'enabled' => 'yes' ]
		);
	}

	public function test_register_domain_stores_error_on_failure() {
		$this->mock_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		$error_message = 'Domain verification failed: invalid domain';

		$this->mock_api_client->expects( $this->once() )
			->method( 'register_domain' )
			->with( $this->expected_domain )
			->willReturn(
				[
					'id'        => 'domain_123',
					'apple_pay' => [
						'status'         => 'failed',
						'status_details' => [ 'error_message' => $error_message ],
					],
				]
			);

		$this->wc_apple_pay_registration->verify_domain_on_new_settings(
			'option_name',
			[ 'enabled' => 'yes' ]
		);

		$this->assertEquals( $error_message, get_option( WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION ) );
	}

	public function test_register_domain_clears_error_on_success() {
		$this->mock_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );

		update_option( WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION, 'Previous error' );

		$this->mock_api_client->expects( $this->once() )
			->method( 'register_domain' )
			->with( $this->expected_domain )
			->willReturn(
				[
					'id'        => 'domain_123',
					'apple_pay' => [ 'status' => 'active' ],
				]
			);

		$this->wc_apple_pay_registration->verify_domain_on_new_settings(
			'option_name',
			[ 'enabled' => 'yes' ]
		);

		$this->assertFalse( get_option( WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION ) );
	}

	public function test_display_error_notice_clears_error_after_display() {
		$this->mock_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );
		$this->mock_account->method( 'get_is_live' )->willReturn( true );
		$this->mock_gateway->method( 'get_option' )
			->with( 'apple_pay_domain_set' )
			->willReturn( 'no' );

		update_option( WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION, 'Test error message' );

		$output = $this->capture_error_notice();

		$this->assertStringContainsString( 'Test error message', $output );
		$this->assertFalse( get_option( WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION ) );
	}

	public function test_display_error_notice_shows_generic_message_when_no_error_stored() {
		$this->mock_gateway->method( 'is_enabled' )->willReturn( true );
		$this->mock_apple_pay_gateway->method( 'is_enabled' )->willReturn( true );
		$this->set_payment_gateway_map( [ 'apple_pay' => $this->mock_apple_pay_gateway ] );
		$this->mock_account->method( 'get_is_live' )->willReturn( true );
		$this->mock_gateway->method( 'get_option' )
			->with( 'apple_pay_domain_set' )
			->willReturn( 'no' );

		delete_option( WC_Payments_Apple_Pay_Registration::APPLE_PAY_DOMAIN_ERROR_OPTION );
		$output = $this->capture_error_notice();

		$this->assertStringContainsString( 'Apple Pay domain verification failed.', $output );
	}

	/**
	 * Capture the rendered notice with a buffer owned by this case.
	 *
	 * @return string
	 */
	private function capture_error_notice(): string {
		ob_start();
		try {
			$this->wc_apple_pay_registration->display_error_notice();
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
