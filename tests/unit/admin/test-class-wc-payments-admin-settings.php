<?php
/**
 * Class WC_Payments_Admin_Settings_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Database_Cache;

/**
 * WC_Payments_Admin_Settings unit tests.
 */
class WC_Payments_Admin_Settings_Test extends WCPAY_UnitTestCase {

	/**
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_account;

	/**
	 * @var WC_Payment_Gateway_WCPay|MockObject
	 */
	private $mock_gateway;

	/**
	 * @var WC_Payments_Admin_Settings
	 */
	private $payments_admin_settings;

	/**
	 * @var string
	 */
	private $attempted_redirect_location = '';

	public function set_up() {
		parent::set_up();

		$this->mock_gateway = $this->getMockBuilder( WC_Payment_Gateway_WCPay::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_account = $this->getMockBuilder( WC_Payments_Account::class )
			->disableOriginalConstructor()
			->getMock();

		$this->payments_admin_settings = new WC_Payments_Admin_Settings( $this->mock_gateway, $this->mock_account );
		add_filter( 'wp_redirect', [ $this, 'block_and_save_attempted_redirect' ] );
	}

	public function tear_down() {
		WC_Payments::mode()->live();
		remove_filter( 'wp_redirect', [ $this, 'block_and_save_attempted_redirect' ] );
		$this->attempted_redirect_location = '';
		parent::tear_down();
	}

	public function block_and_save_attempted_redirect( $location ) {
		$this->attempted_redirect_location = $location;

		return false;
	}

	public function test_it_does_not_show_test_mode_notice_when_not_connected() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( false );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'WooPayments is in test mode.', $result );
	}

	public function test_it_does_not_show_test_mode_notice_when_stripe_account_is_invalid() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( false );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'WooPayments is in test mode.', $result );
	}

	public function test_it_hides_test_mode_notice_for_live_account() {
		// Arrange.
		WC_Payments::mode()->live();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'WooPayments is in test mode.', $result );
	}

	public function test_it_hides_test_mode_notice_for_test_account() {
		// Arrange.
		WC_Payments::mode()->live();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( false );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => true,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'WooPayments is in test mode.', $result );
	}

	public function test_it_hides_test_mode_notice_for_sandbox_account() {
		// Arrange.
		WC_Payments::mode()->live();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( false );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'WooPayments is in test mode.', $result );
	}

	public function test_it_renders_test_mode_notice_for_live_account() {
		// Arrange.
		WC_Payments::mode()->test();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => true,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringContainsStringIgnoringCase( 'WooPayments is in test mode', $result );
		$this->assertStringContainsString( 'test card numbers', $result );
		$this->assertStringNotContainsString( 'Your store is in development mode', $result );
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
	}

	public function test_it_renders_test_mode_notice_with_dev_mode_explanation() {
		// Arrange.
		WC_Payments::mode()->dev();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_mode_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringContainsString( '<b>Your store is in development mode, so payments are simulated.</b> Real payments only work on your live store.', $result );
		$this->assertStringContainsString( 'test-accounts/#developer-notes', $result );
		$this->assertStringNotContainsString( 'WooPayments is in test mode', $result );
		$this->assertStringNotContainsString( 'test card numbers', $result );
	}

	public function test_does_not_show_test_account_notice_when_not_connected() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( false );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
	}

	public function test_it_hides_test_account_notice_for_invalid_stripe_account() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( false );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
	}

	public function test_it_hides_test_account_notice_for_live_account() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => true,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
	}

	public function test_it_hides_test_account_notice_for_sandbox_account() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
	}

	public function test_it_renders_test_account_notice_for_test_account() {
		// Arrange.
		WC_Payments::mode()->live();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( false );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => true,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringContainsString( 'You are using a test account.', $result );
		$this->assertStringNotContainsString( 'WooPayments is in test mode', $result );
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
	}

	public function test_it_renders_test_account_notice_with_dev_mode_explanation() {
		// Arrange.
		WC_Payments::mode()->dev();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( false );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => true,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_test_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringContainsString( '<b>Your store is in development mode, so payments are simulated.</b> Real payments only work on your live store.', $result );
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
		$this->assertStringNotContainsString( 'wcpay-activate-payments-button', $result );
	}

	public function test_it_names_the_dev_mode_trigger_in_the_test_account_notice() {
		// Arrange.
		$mode_property = new ReflectionProperty( WC_Payments::class, 'mode' );
		$mode_property->setAccessible( true );
		$original_mode = $mode_property->getValue();
		$mock_mode     = $this->getMockBuilder( \WCPay\Core\Mode::class )
			->setMethods( [ 'is_wcpay_dev_mode_defined', 'get_wp_environment_type', 'wp_get_development_mode' ] )
			->getMock();
		$mock_mode->method( 'is_wcpay_dev_mode_defined' )->willReturn( false );
		$mock_mode->method( 'get_wp_environment_type' )->willReturn( 'staging' );
		$mock_mode->method( 'wp_get_development_mode' )->willReturn( '' );

		$this->mock_gateway->method( 'is_connected' )->willReturn( true );
		$this->mock_account->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->mock_account->method( 'get_is_live' )->willReturn( false );
		$this->mock_account->method( 'get_account_status_data' )->willReturn(
			[
				'isLive'    => false,
				'testDrive' => true,
			]
		);

		// Act.
		$mode_property->setValue( null, $mock_mode );
		try {
			ob_start();
			$this->payments_admin_settings->maybe_show_test_account_notice();
			$result = ob_get_clean();
		} finally {
			$mode_property->setValue( null, $original_mode );
		}

		// Assert.
		$this->assertStringContainsString( 'payments are simulated.</b> This site is set up as a staging site. Real payments only work on your live store.', $result );
	}

	public function test_it_does_not_show_sandbox_account_notice_when_not_connected() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( false );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_sandbox_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
	}

	public function test_it_hides_sandbox_account_notice_for_invalid_stripe_account() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( false );

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_sandbox_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
	}

	public function test_it_hides_sandbox_account_notice_for_live_account() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => true,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_sandbox_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
	}

	public function test_it_hides_sandbox_account_notice_for_test_account() {
		// Arrange.
		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => true,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_sandbox_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
	}

	public function test_it_renders_sandbox_account_notice_for_sandbox_account() {
		// Arrange.
		WC_Payments::mode()->live();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( false );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_sandbox_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringContainsString( 'You are using a sandbox test account.', $result );
		$this->assertStringNotContainsString( 'You are using a test account.', $result );
		$this->assertStringNotContainsString( 'WooPayments is in test mode', $result );
	}

	public function test_it_renders_sandbox_account_notice_with_dev_mode_explanation() {
		// Arrange.
		WC_Payments::mode()->dev();

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'is_connected' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'is_stripe_account_valid' )
			->willReturn( true );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_is_live' )
			->willReturn( false );
		$this->mock_account
			->expects( $this->any() )
			->method( 'get_account_status_data' )
			->willReturn(
				[
					'isLive'    => false,
					'testDrive' => false,
				]
			);

		// Act.
		ob_start();
		$this->payments_admin_settings->maybe_show_sandbox_account_notice();
		$result = ob_get_clean();

		// Assert.
		$this->assertStringContainsString( '<b>Your store is in development mode, so payments are simulated.</b> Real payments only work on your live store.', $result );
		$this->assertStringNotContainsString( 'You are using a sandbox test account.', $result );
		$this->assertStringNotContainsString( 'reset your account', $result );
	}

	public function test_it_adds_plugin_links() {
		$links = $this->payments_admin_settings->add_plugin_links( [ '<a href="#some-link">Mock link</a>' ] );

		$this->assertCount( 2, $links );
		$this->assertSame( '<a href="#some-link">Mock link</a>', $links[1] );

		$document = new DOMDocument();
		$document->loadHTML( $links[0] );
		$anchors = $document->getElementsByTagName( 'a' );
		$this->assertCount( 1, $anchors );
		$link = $anchors->item( 0 );
		$this->assertInstanceOf( DOMElement::class, $link );
		$xpath = new DOMXPath( $document );
		$this->assertSame( 'Settings', $xpath->evaluate( 'normalize-space(.)', $link ) );

		$query = explode( '?', $link->getAttribute( 'href' ), 2 )[1] ?? '';
		parse_str( $query, $arguments );
		ksort( $arguments );
		$this->assertSame(
			[
				'page'    => 'wc-settings',
				'section' => 'woocommerce_payments',
				'tab'     => 'checkout',
			],
			$arguments
		);
	}

	public function test_maybe_redirect_payment_method_settings_redirects_payment_method_urls() {
		$this->mock_current_user_is_admin();

		$this->run_settings_redirect(
			[
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => 'woocommerce_payments_klarna',
			]
		);

		$this->assertStringContainsString( '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments', $this->attempted_redirect_location );
	}

	public function test_maybe_redirect_payment_method_settings_does_not_redirect_main_settings() {
		$this->mock_current_user_is_admin();

		$this->run_settings_redirect(
			[
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => 'woocommerce_payments',
			]
		);

		$this->assertEmpty( $this->attempted_redirect_location );
	}

	public function test_maybe_redirect_payment_method_settings_does_not_redirect_other_sections() {
		$this->mock_current_user_is_admin();

		$this->run_settings_redirect(
			[
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => 'stripe',
			]
		);

		$this->assertEmpty( $this->attempted_redirect_location );
	}

	public function test_maybe_redirect_payment_method_settings_does_not_redirect_without_permissions() {
		wp_set_current_user( 0 );

		$this->run_settings_redirect(
			[
				'page'    => 'wc-settings',
				'tab'     => 'checkout',
				'section' => 'woocommerce_payments_klarna',
			]
		);

		$this->assertEmpty( $this->attempted_redirect_location );
	}

	/**
	 * @dataProvider provider_get_settings_url
	 */
	public function test_get_settings_url( bool $feature_enabled, array $query_args, string $expected_path ): void {
		if ( $feature_enabled && ! function_exists( 'wp_register_entity_fields' ) ) {
			$this->markTestSkipped( 'Requires WordPress Entity Fields API.' );
		}

		require_once WCPAY_ABSPATH . 'tests/fixtures/settings-screen/settings-screen-stub.php';

		$feature_filter = $feature_enabled
			? static fn( array $features ) => array_merge( $features, [ 'experimental-admin-screens' ] )
			: static fn() => [];
		add_filter( 'woocommerce_admin_features', $feature_filter, PHP_INT_MAX );

		try {
			set_current_screen( 'front' );
			$this->assertSame(
				admin_url( $expected_path ),
				WC_Payments_Admin_Settings::get_settings_url( $query_args )
			);
			$this->assertSame(
				admin_url(
					add_query_arg(
						array_merge(
							[
								'page'    => 'wc-settings',
								'tab'     => 'checkout',
								'section' => 'woocommerce_payments',
							],
							$query_args
						),
						'admin.php'
					)
				),
				WC_Payments_Admin_Settings::get_classic_settings_url( $query_args )
			);
		} finally {
			remove_filter( 'woocommerce_admin_features', $feature_filter, PHP_INT_MAX );
		}
	}

	public function provider_get_settings_url(): array {
		return [
			'flag off returns classic URL'                 => [
				false,
				[],
				'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments',
			],
			'flag on with no args returns new URL'         => [
				true,
				[],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments',
			],
			'flag on with args preserves args'             => [
				true,
				[ 'from' => 'overview' ],
				'admin.php?page=wc-settings-screen-wp-admin&p=%2Fsettings%2Fpayments%2Fwoopayments&from=overview',
			],
			'flag on with woopay method returns woopay sub-page' => [
				true,
				[ 'method' => 'woopay' ],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/woopay',
			],
			'flag on with payment_request method returns apple/google sub-page' => [
				true,
				[ 'method' => 'payment_request' ],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/apple-pay-google-pay',
			],
			'flag on with amazon_pay method returns amazon pay sub-page' => [
				true,
				[ 'method' => 'amazon_pay' ],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments/amazon-pay',
			],
			'flag on with unknown method returns main URL' => [
				true,
				[ 'method' => 'other' ],
				'admin.php?page=wc-settings-screen-wp-admin&p=/settings/payments/woopayments',
			],
		];
	}

	/**
	 * Runs the admin redirect with the query for this case.
	 *
	 * @param array $query Settings request query.
	 */
	private function run_settings_redirect( array $query ): void {
		$previous_get = array_intersect_key( $GLOBALS, [ '_GET' => true ] );
		$_GET         = $query;

		try {
			$this->payments_admin_settings->maybe_redirect_payment_method_settings();
		} finally {
			if ( array_key_exists( '_GET', $previous_get ) ) {
				$_GET = $previous_get['_GET'];
			} else {
				unset( $_GET );
			}
		}
	}

	/**
	 * Helper method to mock current user as admin.
	 */
	private function mock_current_user_is_admin() {
		$admin_user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_user );
	}
}
