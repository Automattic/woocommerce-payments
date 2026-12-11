<?php
/**
 * Class WC_Payments_VAT_Redirect_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Internal\Proxy\HooksProxy;
use WCPay\Internal\Proxy\LegacyProxy;
use WCPay\Internal\Service\AdminRedirectService;
use WCPay\WC_Payments_VAT_Redirect_Service;

require_once WCPAY_ABSPATH . '/includes/class-wc-payments-vat-redirect-service.php';

/**
 * WC_Payments_VAT_Redirect_Service unit tests.
 */
class WC_Payments_VAT_Redirect_Service_Test extends WCPAY_UnitTestCase {
	const BLOG_ID    = 1234;
	const BLOG_TOKEN = 'blog-token.secret';

	/**
	 * Service under test.
	 *
	 * @var WC_Payments_VAT_Redirect_Service
	 */
	private $sut;

	/**
	 * `$_GET` before the test.
	 *
	 * @var array
	 */
	private $original_get;

	/**
	 * Location passed to `wp_redirect`, if any.
	 *
	 * @var string|null
	 */
	private $redirect_location;

	public function set_up() {
		parent::set_up();

		$this->original_get = $_GET;

		$mock_legacy_proxy = $this->createMock( LegacyProxy::class );
		$mock_legacy_proxy->method( 'call_static' )->willReturnCallback(
			function ( string $class_name, string $method_name, ...$parameters ) {
				$options = [
					'id'         => self::BLOG_ID,
					'blog_token' => self::BLOG_TOKEN,
				];

				return 'Jetpack_Options' === $class_name && 'get_option' === $method_name ? ( $options[ $parameters[0] ] ?? false ) : null;
			}
		);

		$this->sut               = new WC_Payments_VAT_Redirect_Service(
			new AdminRedirectService( $mock_legacy_proxy, $this->createMock( HooksProxy::class ) )
		);
		$this->redirect_location = null;

		wp_set_current_user( 0 );
		add_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
		$_GET = $this->original_get;
		wp_set_current_user( 0 );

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

	public function test_unsigned_link_redirects_a_store_manager() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$this->run_redirect();

		$this->assertSame(
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-vat-details-modal=true' ),
			$this->redirect_location
		);
	}

	public function test_redirect_reaches_wp_admin_on_another_host() {
		$original_home    = get_option( 'home' );
		$original_siteurl = get_option( 'siteurl' );
		update_option( 'home', 'http://shop.example.com' );
		update_option( 'siteurl', 'http://admin.example.net' );
		$_GET = [
			'woopayments-vat-details-redirect' => '',
			'woopayments-sig'                  => $this->sign( 'vat-details' ),
		];

		try {
			$this->run_redirect();
		} finally {
			update_option( 'home', $original_home );
			update_option( 'siteurl', $original_siteurl );
		}

		$this->assertSame(
			'http://admin.example.net/wp-admin/admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-vat-details-modal=true',
			$this->redirect_location
		);
	}

	public function test_unsigned_link_does_not_redirect_a_visitor() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_unsigned_link_redirects_a_store_manager_through_the_container_service() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ];
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->sut = new WC_Payments_VAT_Redirect_Service();

		$this->run_redirect();

		$this->assertSame(
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-vat-details-modal=true' ),
			$this->redirect_location
		);
	}

	public function test_signed_link_sends_a_visitor_to_log_in_first() {
		$_GET = [
			'woopayments-vat-details-redirect' => '',
			'woopayments-sig'                  => $this->sign( 'vat-details' ),
		];

		$this->run_redirect();

		$this->assertSame(
			wp_login_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-vat-details-modal=true' ) ),
			$this->redirect_location
		);
	}

	public function test_link_signed_for_another_type_does_not_redirect_a_visitor() {
		$_GET = [
			'woopayments-vat-details-redirect' => '',
			'woopayments-sig'                  => $this->sign( 'overview' ),
		];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	public function test_redirect_ignores_requests_without_the_query_arg() {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$_GET = [];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}

	/**
	 * Signs a link without params, as the contract describes.
	 *
	 * @param string $type Destination type.
	 *
	 * @return string
	 */
	private function sign( string $type ): string {
		$key = hash_hkdf( 'sha256', self::BLOG_TOKEN, 32, 'woopayments-admin-redirect-v1' );

		return hash_hmac( 'sha256', "woopayments-admin-redirect-v1\n" . self::BLOG_ID . "\n" . $type . "\n", $key );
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
