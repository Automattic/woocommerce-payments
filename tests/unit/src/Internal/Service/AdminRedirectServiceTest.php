<?php
/**
 * Class AdminRedirectServiceTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Service;

use Automattic\Jetpack\Connection\Tokens;
use Automattic\Jetpack\Constants;
use Exception;
use WC_Payments;
use WCPay\Internal\Proxy\HooksProxy;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\AdminRedirectService;
use WCPAY_UnitTestCase;

/**
 * AdminRedirectService unit tests.
 */
class AdminRedirectServiceTest extends WCPAY_UnitTestCase {
	const BLOG_ID             = 1234;
	const BLOG_TOKEN          = 'blog-token.secret';
	const REGISTERED_METHOD   = 'card';
	const UNREGISTERED_METHOD = 'not_a_method';

	/**
	 * Service under test.
	 *
	 * @var AdminRedirectService
	 */
	private $sut;

	/**
	 * `$_GET` before the test.
	 *
	 * @var array
	 */
	private $original_get;

	/**
	 * `home` option before the test.
	 *
	 * @var string
	 */
	private $original_home;

	/**
	 * `siteurl` option before the test.
	 *
	 * @var string
	 */
	private $original_siteurl;

	/**
	 * Location passed to `wp_redirect`, if any.
	 *
	 * @var string|null
	 */
	private $redirect_location;

	/**
	 * Legacy proxy mock.
	 *
	 * @var LegacyProxy|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $mock_legacy_proxy;

	/**
	 * Jetpack options for the test connection.
	 *
	 * @var array
	 */
	private $jetpack_options;

	public function set_up() {
		parent::set_up();

		$this->original_get     = $_GET;
		$this->original_home    = get_option( 'home' );
		$this->original_siteurl = get_option( 'siteurl' );
		$this->jetpack_options  = [
			'id'         => self::BLOG_ID,
			'blog_token' => self::BLOG_TOKEN,
		];

		add_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ], 10, 2 );
		$this->mock_legacy_proxy = $this->createMock( LegacyProxy::class );
		$this->mock_legacy_proxy->method( 'call_static' )->willReturnCallback(
			function ( string $class_name, string $method_name, ...$parameters ) {
				if ( WC_Payments::class === $class_name && 'get_payment_gateway_map' === $method_name ) {
					return [ self::REGISTERED_METHOD => new \stdClass() ];
				}

				return call_user_func_array( [ $class_name, $method_name ], $parameters );
			}
		);

		$this->sut               = new AdminRedirectService( $this->mock_legacy_proxy, new HooksProxy() );
		$this->redirect_location = null;

		wp_set_current_user( 0 );
		add_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
	}

	public function tear_down() {
		remove_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ] );
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
		$_GET = $this->original_get;
		wp_set_current_user( 0 );
		update_option( 'home', $this->original_home );
		update_option( 'siteurl', $this->original_siteurl );

		parent::tear_down();
	}

	/**
	 * Records the redirect and stops before `exit`.
	 *
	 * @param string $location Redirect location.
	 *
	 * @throws Exception Always, to stop the redirect.
	 */
	public function capture_redirect( $location ) {
		$this->redirect_location = $location;
		throw new Exception( 'redirected' );
	}

	public function filter_jetpack_option( $value, $name ) {
		return $this->jetpack_options[ $name ] ?? $value;
	}

	public function test_init_hooks_registers_the_redirect_early_on_template_redirect() {
		$callback = [ $this->sut, 'maybe_redirect' ];
		$this->sut->init_hooks();

		try {
			$this->assertSame( 1, has_action( 'template_redirect', $callback ) );
		} finally {
			remove_action( 'template_redirect', $callback, 1 );
		}
	}

	public function test_signed_link_uses_the_configured_jetpack_blog_token() {
		$this->jetpack_options['blog_token'] = false;
		Constants::set_constant( 'JETPACK_BLOG_TOKEN', self::BLOG_TOKEN );

		try {
			$_GET = $this->signed_query( 'overview' );
			$this->run_redirect();

			$this->assertSame( wp_login_url( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ) ), $this->redirect_location );
		} finally {
			Constants::clear_single_constant( 'JETPACK_BLOG_TOKEN' );
		}
	}

	public function test_signed_link_ignores_a_special_jetpack_blog_token() {
		Constants::set_constant( 'JETPACK_BLOG_TOKEN', ';special;.secret' );

		try {
			$_GET = $this->signed_query( 'overview' );
			$this->run_redirect();

			$this->assertSame( wp_login_url( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ) ), $this->redirect_location );
		} finally {
			Constants::clear_single_constant( 'JETPACK_BLOG_TOKEN' );
		}
	}

	public function test_checking_a_signed_link_leaves_locked_connection_tokens_in_place() {
		( new Tokens() )->set_lock();
		update_option( 'siteurl', 'https://other.example' );
		$_GET   = $this->signed_query( 'overview' );
		$before = did_action( 'jetpack_connection_tokens_deleted' );

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
		$this->assertSame( $before, did_action( 'jetpack_connection_tokens_deleted' ) );
	}

	public function test_signature_matches_the_reference_vector() {
		$params = [
			'utm_campaign' => 'spring 2026',
			'rates-update' => '',
			'method'       => self::REGISTERED_METHOD,
		];

		$this->assertSame(
			'50d7320c16d9a39501a856fa325057f97c951af97335400ad465ecd1c63fd86b',
			$this->sut->get_signature( 'settings', $params )
		);
	}

	public function test_signature_does_not_depend_on_param_order() {
		$params = [
			'transaction_id' => 'txn_456',
			'id'             => 'pi_123',
		];

		$this->assertSame(
			'05eb651d404974dd1fc5872f2afb653e39beb54ea58dbd10d92ca4e500299014',
			$this->sut->get_signature( 'dispute', $params )
		);
		$this->assertSame(
			'05eb651d404974dd1fc5872f2afb653e39beb54ea58dbd10d92ca4e500299014',
			$this->sut->get_signature( 'dispute', array_reverse( $params, true ) )
		);
	}

	public function test_signature_without_params_matches_the_reference_vector() {
		$this->assertSame(
			'9ef1b87b799285e899a52e07c96d0cb34e725e150a3243f4639b4e473502e12a',
			$this->sut->get_signature( 'overview', [] )
		);
	}

	public function test_signature_for_another_blog_matches_the_reference_vector() {
		$this->jetpack_options['id'] = 4321;

		$this->assertSame(
			'b2d00c19b14f85023cab4d4441a7be7b12db974a5df8803ed0c36896183a6b61',
			$this->sut->get_signature( 'overview', [] )
		);
	}

	/**
	 * @dataProvider provider_missing_jetpack_options
	 */
	public function test_signature_is_null_without_a_jetpack_connection( string $name, $value ) {
		$this->jetpack_options[ $name ] = $value;

		$this->assertNull( $this->sut->get_signature( 'overview', [] ) );
	}

	public function provider_missing_jetpack_options(): array {
		return [
			'no blog token'    => [ 'blog_token', false ],
			'empty blog token' => [ 'blog_token', '' ],
			'no blog ID'       => [ 'id', false ],
			'empty blog ID'    => [ 'id', '' ],
		];
	}

	public function test_signature_does_not_redirect_a_visitor_without_a_jetpack_connection() {
		$_GET                                = $this->signed_query( 'overview' );
		$this->jetpack_options['blog_token'] = false;

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_signed_link_sends_a_visitor_to_log_in_first() {
		$_GET = $this->signed_query( 'payout', [ 'id' => 'po_123' ] );

		$this->run_redirect();

		$this->assertSame(
			'http://example.org/wp-login.php?redirect_to=http%3A%2F%2Fexample.org%2Fwp-admin%2Fadmin.php%3Fpage%3Dwc-admin%26path%3D%252Fpayments%252Fpayouts%252Fdetails%26id%3Dpo_123',
			$this->redirect_location
		);
	}

	public function test_signed_link_sends_a_visitor_to_a_hidden_login_page() {
		$hide_login = static function ( $login_url, $redirect ) {
			return add_query_arg( 'redirect_to', rawurlencode( $redirect ), home_url( '/hidden-login/' ) );
		};
		add_filter( 'login_url', $hide_login, 10, 2 );
		$_GET = $this->signed_query( 'payout', [ 'id' => 'po_123' ] );

		try {
			$this->run_redirect();
		} finally {
			remove_filter( 'login_url', $hide_login );
		}

		$this->assertSame(
			'http://example.org/hidden-login/?redirect_to=http%3A%2F%2Fexample.org%2Fwp-admin%2Fadmin.php%3Fpage%3Dwc-admin%26path%3D%252Fpayments%252Fpayouts%252Fdetails%26id%3Dpo_123',
			$this->redirect_location
		);
	}

	public function test_link_sends_nocache_headers_also_when_it_does_not_redirect() {
		$_GET = [ AdminRedirectService::REDIRECT_QUERY_ARG => 'overview' ];

		$this->mock_legacy_proxy->expects( $this->once() )
			->method( 'call_function' )
			->with( 'nocache_headers' );

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_unsigned_link_does_not_redirect_a_visitor() {
		$_GET = [ AdminRedirectService::REDIRECT_QUERY_ARG => 'overview' ];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	/**
	 * @dataProvider provider_invalid_signatures
	 */
	public function test_invalid_signature_does_not_redirect_a_visitor( callable $tamper ) {
		$_GET = $tamper( $this->signed_query( 'payout', [ 'id' => 'po_123' ] ) );

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function provider_invalid_signatures(): array {
		return [
			'changed param'     => [
				function ( array $query ) {
					$query['id'] = 'po_456';
					return $query;
				},
			],
			'added param'       => [
				function ( array $query ) {
					$query['utm_source'] = 'email';
					return $query;
				},
			],
			'changed type'      => [
				function ( array $query ) {
					$query[ AdminRedirectService::REDIRECT_QUERY_ARG ] = 'payouts';
					return $query;
				},
			],
			'uppercase hex'     => [
				function ( array $query ) {
					$query[ AdminRedirectService::SIGNATURE_QUERY_ARG ] = strtoupper( $query[ AdminRedirectService::SIGNATURE_QUERY_ARG ] );
					return $query;
				},
			],
			'array signature'   => [
				function ( array $query ) {
					$query[ AdminRedirectService::SIGNATURE_QUERY_ARG ] = [ $query[ AdminRedirectService::SIGNATURE_QUERY_ARG ] ];
					return $query;
				},
			],
			'empty signature'   => [
				function ( array $query ) {
					$query[ AdminRedirectService::SIGNATURE_QUERY_ARG ] = '';
					return $query;
				},
			],
			'raw token as key'  => [
				function ( array $query ) {
					$query[ AdminRedirectService::SIGNATURE_QUERY_ARG ] = hash_hmac( 'sha256', "woopayments-admin-redirect-v1\n1234\npayout\nid=po_123", 'blog-token.secret' );
					return $query;
				},
			],
			'array param value' => [
				function ( array $query ) {
					$query['id'] = [ 'po_123' ];
					return $query;
				},
			],
		];
	}

	public function test_signature_from_another_site_does_not_redirect_a_visitor() {
		$_GET                        = $this->signed_query( 'overview' );
		$this->jetpack_options['id'] = 5678;

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_signature_made_with_a_rotated_token_does_not_redirect_a_visitor() {
		$_GET                                = $this->signed_query( 'overview' );
		$this->jetpack_options['blog_token'] = 'new-token.secret';

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_signature_made_with_a_rotated_token_redirects_a_store_manager() {
		$_GET                                = $this->signed_query( 'overview' );
		$this->jetpack_options['blog_token'] = 'new-token.secret';
		$this->log_in_store_manager();

		$this->run_redirect();

		$this->assertSame( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ), $this->redirect_location );
	}

	public function test_unsigned_link_redirects_a_store_manager() {
		$_GET = [
			AdminRedirectService::REDIRECT_QUERY_ARG => 'payout',
			'id'                                     => 'po_123',
		];
		$this->log_in_store_manager();

		$this->run_redirect();

		$this->assertSame( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_123' ), $this->redirect_location );
	}

	public function test_unsigned_link_does_not_redirect_a_customer() {
		$_GET = [ AdminRedirectService::REDIRECT_QUERY_ARG => 'overview' ];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	/**
	 * @dataProvider provider_targets
	 */
	public function test_signed_link_redirects_to_the_type_target( string $type, array $params, string $expected_path ) {
		$_GET = $this->signed_query( $type, $params );
		$this->log_in_customer();

		$this->run_redirect();

		$this->assertSame( admin_url( $expected_path ), $this->redirect_location );
	}

	public function provider_targets(): array {
		return [
			'overview'                    => [ 'overview', [], 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ],
			'payouts'                     => [ 'payouts', [], 'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts' ],
			'payout'                      => [ 'payout', [ 'id' => 'po_1AbC' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_1AbC' ],
			'disputes'                    => [ 'disputes', [], 'admin.php?page=wc-admin&path=%2Fpayments%2Fdisputes' ],
			'dispute'                     => [
				'dispute',
				[
					'id'             => 'pi_123',
					'transaction_id' => 'txn_456',
				],
				'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_123&transaction_id=txn_456&type=dispute',
			],
			'transactions'                => [ 'transactions', [], 'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions' ],
			'transaction'                 => [ 'transaction', [ 'id' => 'pi_123' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_123' ],
			'transaction of a charge'     => [
				'transaction',
				[
					'id'               => 'ch_123',
					'transaction_type' => 'charge',
				],
				'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=ch_123&transaction_type=charge',
			],
			'transaction of a py_ charge' => [ 'transaction', [ 'id' => 'py_123' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=py_123' ],
			'documents'                   => [ 'documents', [], 'admin.php?page=wc-admin&path=%2Fpayments%2Fdocuments' ],
			'document'                    => [
				'documents',
				[
					'document_id'   => 'vat_invoice_aB-c_D9',
					'document_type' => 'vat_invoice',
				],
				'admin.php?page=wc-admin&path=%2Fpayments%2Fdocuments&document_id=vat_invoice_aB-c_D9&document_type=vat_invoice',
			],
			'settings'                    => [ 'settings', [], 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ],
			'settings with method, flags' => [
				'settings',
				[
					'method'       => self::REGISTERED_METHOD,
					'rates-update' => '',
					'campaign'     => 'spring_2026',
				],
				'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-card&woopayments-flag-rates-update=1&woopayments-flag-campaign=spring_2026',
			],
			'settings with express row'   => [ 'settings', [ 'method' => 'apple_pay' ], 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23express-checkouts-apple-google-pay' ],
			'stripe dashboard'            => [ 'stripe-dashboard', [ 'type' => 'other' ], 'admin.php?wcpay-link-handler&type=login_link' ],
			'capital offer'               => [ 'capital-offer', [], 'admin.php?wcpay-loan-offer' ],
			'connect'                     => [ 'connect', [], 'admin.php?page=wc-admin&path=%2Fpayments%2Fconnect' ],
			'connect reminder'            => [ 'connect', [ 'reminder' => 'initial' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Fconnect&wcpay-connect-redirect=initial' ],
			'connect weekly reminder'     => [ 'connect', [ 'reminder' => '3' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Fconnect&wcpay-connect-redirect=3' ],
		];
	}

	/**
	 * @dataProvider provider_dropped_params
	 */
	public function test_signed_link_drops_unknown_and_invalid_optional_params( string $type, array $params, string $expected_path ) {
		$_GET = $this->signed_query( $type, $params );
		$this->log_in_customer();

		$this->run_redirect();

		$this->assertSame( admin_url( $expected_path ), $this->redirect_location );
	}

	public function provider_dropped_params(): array {
		return [
			'unknown reminder'           => [ 'connect', [ 'reminder' => '5' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Fconnect' ],
			'unknown params'             => [
				'payout',
				[
					'id'   => 'po_123',
					'page' => 'evil',
					'path' => '/evil',
				],
				'admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_123',
			],
			'unknown transaction type'   => [
				'transaction',
				[
					'id'               => 'pi_123',
					'transaction_type' => 'refund',
				],
				'admin.php?page=wc-admin&path=%2Fpayments%2Ftransactions%2Fdetails&id=pi_123',
			],
			'document ID with a slash'   => [
				'documents',
				[
					'document_id'   => 'a/b',
					'document_type' => 'vat_invoice',
				],
				'admin.php?page=wc-admin&path=%2Fpayments%2Fdocuments&document_type=vat_invoice',
			],
			'uppercase document type'    => [ 'documents', [ 'document_type' => 'VAT' ], 'admin.php?page=wc-admin&path=%2Fpayments%2Fdocuments' ],
			'unregistered method'        => [ 'settings', [ 'method' => self::UNREGISTERED_METHOD ], 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ],
			'method outside the charset' => [ 'settings', [ 'method' => 'Card' ], 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ],
			'flag value outside charset' => [
				'settings',
				[
					'campaign'     => 'spring 2026',
					'rates-update' => '1',
				],
				'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-flag-rates-update=1',
			],
			'flag value over 64 chars'   => [ 'settings', [ 'campaign' => str_repeat( 'a', 65 ) ], 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ],
			'flags that are not allowed' => [ 'settings', [ 'anchor' => 'x' ], 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments' ],
		];
	}

	/**
	 * @dataProvider provider_invalid_targets
	 */
	public function test_signed_invalid_target_does_not_redirect_a_visitor( string $type, array $params ) {
		$_GET = $this->signed_query( $type, $params );

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	/**
	 * @dataProvider provider_invalid_targets
	 */
	public function test_invalid_target_sends_a_store_manager_to_the_overview( string $type, array $params ) {
		$_GET = $this->signed_query( $type, $params );
		$this->log_in_store_manager();

		$this->run_redirect();

		$this->assertSame( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ), $this->redirect_location );
	}

	public function provider_invalid_targets(): array {
		return [
			'unknown type'                 => [ 'wcpay-link-handler', [] ],
			'empty type'                   => [ '', [] ],
			'payout without ID'            => [ 'payout', [] ],
			'payout with a charge ID'      => [ 'payout', [ 'id' => 'ch_123' ] ],
			'payout ID with a newline'     => [ 'payout', [ 'id' => "po_123\n" ] ],
			'payout ID with a slash'       => [ 'payout', [ 'id' => 'po_1/2' ] ],
			'dispute without transaction'  => [ 'dispute', [ 'id' => 'pi_123' ] ],
			'dispute with a charge as txn' => [
				'dispute',
				[
					'id'             => 'pi_123',
					'transaction_id' => 'ch_456',
				],
			],
			'transaction with an order ID' => [ 'transaction', [ 'id' => '123' ] ],
		];
	}

	public function test_legacy_settings_link_still_works_for_store_managers() {
		$_GET = [
			'woopayments-settings-redirect' => '',
			'method'                        => 'card',
		];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );

		$this->log_in_store_manager();
		$this->run_redirect();

		$this->assertSame( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&anchor=%23payment-method-card' ), $this->redirect_location );
	}

	public function test_store_manager_with_an_array_type_goes_to_the_overview() {
		$_GET = [ AdminRedirectService::REDIRECT_QUERY_ARG => [ 'payouts' ] ];
		$this->log_in_store_manager();

		$this->run_redirect();

		$this->assertSame( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ), $this->redirect_location );
	}

	public function test_redirect_sends_a_visitor_straight_to_wp_admin_on_another_host() {
		update_option( 'home', 'http://shop.example.com' );
		update_option( 'siteurl', 'http://admin.example.net' );
		$_GET = $this->signed_query( 'payout', [ 'id' => 'po_123' ] );

		$this->run_redirect();

		$this->assertSame( 'http://admin.example.net/wp-admin/admin.php?page=wc-admin&path=%2Fpayments%2Fpayouts%2Fdetails&id=po_123', $this->redirect_location );
	}

	public function test_redirect_reaches_wp_admin_in_a_subdirectory() {
		update_option( 'home', 'http://shop.example.com' );
		update_option( 'siteurl', 'http://shop.example.com/shop' );
		$_GET = $this->signed_query(
			'dispute',
			[
				'id'             => 'pi_123',
				'transaction_id' => 'txn_456',
			]
		);

		$this->run_redirect();

		$this->assertSame(
			'http://shop.example.com/shop/wp-login.php?redirect_to=http%3A%2F%2Fshop.example.com%2Fshop%2Fwp-admin%2Fadmin.php%3Fpage%3Dwc-admin%26path%3D%252Fpayments%252Ftransactions%252Fdetails%26id%3Dpi_123%26transaction_id%3Dtxn_456%26type%3Ddispute',
			$this->redirect_location
		);
	}

	public function test_redirect_allows_the_admin_host_only_for_its_own_redirect() {
		update_option( 'home', 'http://shop.example.com' );
		update_option( 'siteurl', 'http://admin.example.net' );
		$_GET = $this->signed_query( 'overview' );

		$this->run_redirect();

		$this->assertSame( 'http://fallback.example.org', wp_validate_redirect( 'http://admin.example.net/wp-admin/', 'http://fallback.example.org' ) );
	}

	public function test_redirect_continues_the_request_when_the_redirect_is_not_sent() {
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
		$record_and_cancel = function ( $location ) {
			$this->redirect_location = $location;

			return false;
		};
		add_filter( 'wp_redirect', $record_and_cancel );
		$_GET = $this->signed_query( 'overview' );
		$this->log_in_customer();

		try {
			$this->sut->maybe_redirect();
		} finally {
			remove_filter( 'wp_redirect', $record_and_cancel );
		}

		$this->assertSame( admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Foverview' ), $this->redirect_location );
	}

	public function test_redirect_ignores_requests_without_the_query_arg() {
		$this->log_in_store_manager();
		$_GET = [ 'id' => 'po_123' ];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_redirect_skips_ajax_requests() {
		$_GET = $this->signed_query( 'overview' );
		add_filter( 'wp_doing_ajax', '__return_true' );

		try {
			$this->sut->maybe_redirect();
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}

		$this->assertNull( $this->redirect_location );
	}

	/**
	 * Builds a query signed the way the contract describes, independently of the service.
	 *
	 * @param string $type   Destination type.
	 * @param array  $params Params besides the type and signature.
	 *
	 * @return array
	 */
	private function signed_query( string $type, array $params = [] ): array {
		$canonical = $params;
		ksort( $canonical );
		$message = "woopayments-admin-redirect-v1\n" . self::BLOG_ID . "\n" . $type . "\n" . http_build_query( $canonical, '', '&', PHP_QUERY_RFC3986 );
		$key     = hash_hkdf( 'sha256', self::BLOG_TOKEN, 32, 'woopayments-admin-redirect-v1' );

		return array_merge(
			[ AdminRedirectService::REDIRECT_QUERY_ARG => $type ],
			$params,
			[ AdminRedirectService::SIGNATURE_QUERY_ARG => hash_hmac( 'sha256', $message, $key ) ]
		);
	}

	/**
	 * Logs in a user who can manage WooCommerce.
	 */
	private function log_in_store_manager(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Logs in a user who can't manage WooCommerce, so only a valid signature lets the link through.
	 */
	private function log_in_customer(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'customer' ] ) );
	}

	/**
	 * Runs the redirect, which the `wp_redirect` filter stops with an exception.
	 */
	private function run_redirect(): void {
		try {
			$this->sut->maybe_redirect();
			$this->fail( 'Expected a redirect.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
	}
}
