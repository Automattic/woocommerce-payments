<?php
/**
 * Class WC_Payments_VAT_Redirect_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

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

		add_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ], 10, 2 );
		$this->sut               = new WC_Payments_VAT_Redirect_Service();
		$this->redirect_location = null;

		wp_set_current_user( 0 );
		add_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
	}

	public function tear_down() {
		remove_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ] );
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
		$_GET = $this->original_get;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	public function filter_jetpack_option( $value, $name ) {
		$options = [
			'id'         => self::BLOG_ID,
			'blog_token' => self::BLOG_TOKEN,
		];

		return $options[ $name ] ?? $value;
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

	public function test_unsigned_link_tells_the_visitor_how_to_open_vat_details() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ];

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'Sign in with an account that can manage WooCommerce, then open the VAT details link again.' );

		$this->sut->maybe_redirect();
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

	public function test_link_signed_for_another_type_shows_sign_in_instructions() {
		$_GET = [
			'woopayments-vat-details-redirect' => '',
			'woopayments-sig'                  => $this->sign( 'overview' ),
		];

		$this->expectException( WPDieException::class );
		$this->expectExceptionMessage( 'Sign in with an account that can manage WooCommerce, then open the VAT details link again.' );

		$this->sut->maybe_redirect();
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
