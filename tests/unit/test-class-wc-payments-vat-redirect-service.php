<?php
/**
 * Class WC_Payments_VAT_Redirect_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\WC_Payments_VAT_Redirect_Service;

require_once __DIR__ . '/helpers/trait-wcpay-admin-redirect.php';
require_once WCPAY_ABSPATH . '/includes/class-wc-payments-vat-redirect-service.php';

/**
 * WC_Payments_VAT_Redirect_Service unit tests.
 */
class WC_Payments_VAT_Redirect_Service_Test extends WCPAY_UnitTestCase {
	use WCPay_Admin_Redirect;

	const BLOG_ID    = 1234;
	const BLOG_TOKEN = 'blog-token.secret';

	/**
	 * Service under test.
	 *
	 * @var WC_Payments_VAT_Redirect_Service
	 */
	private $sut;

	public function set_up() {
		parent::set_up();
		$this->set_up_redirects();
		$this->sut = new WC_Payments_VAT_Redirect_Service();
	}

	public function tear_down() {
		$this->tear_down_redirects();
		parent::tear_down();
	}

	public function test_unsigned_link_redirects_a_store_manager() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ];
		$this->log_in_store_manager();

		$this->run_template_redirect();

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
		$_GET = [ 'woopayments-vat-details-redirect' => '' ] + $this->signed_params( 'vat-details' );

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

	public function test_signed_link_sends_a_visitor_to_log_in_first() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ] + $this->signed_params( 'vat-details' );

		$this->run_redirect();

		$this->assertSame(
			wp_login_url( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-vat-details-modal=true' ) ),
			$this->redirect_location
		);
	}

	public function test_expired_vat_link_points_to_the_dashboard() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ] + $this->signed_params( 'vat-details', [ 'woopayments-expires' => (string) ( time() - 1 ) ] );

		$this->assert_expired_link_message();
	}

	/**
	 * @dataProvider provider_rejected_vat_links
	 */
	public function test_rejected_link_shows_instructions_without_a_login_link( array $params ) {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ] + $params;

		try {
			$this->sut->maybe_redirect();
			$this->fail( 'Expected sign-in instructions.' );
		} catch ( WPDieException $e ) {
			$this->assertStringContainsString( 'VAT details', $e->getMessage() );
			$this->assertStringNotContainsString( 'href=', $e->getMessage() );
			$this->assertNull( $this->redirect_location );
		}
	}

	public function provider_rejected_vat_links(): array {
		$signed = $this->signed_params( 'vat-details' );

		return [
			'unsigned'           => [ [] ],
			'wrong type'         => [ $this->signed_params( 'overview' ) ],
			'tampered signature' => [ [ 'woopayments-sig' => str_repeat( '0', 64 ) ] + $signed ],
			'added redirect'     => [ $signed + [ 'woopayments-redirect' => 'overview' ] ],
			'added parameter'    => [ $signed + [ 'utm_source' => 'email' ] ],
		];
	}

	public function test_cancelled_redirect_does_not_show_sign_in_instructions() {
		$_GET = [ 'woopayments-vat-details-redirect' => '' ];
		$this->log_in_store_manager();

		$this->cancel_redirect();

		$this->assertSame(
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=woocommerce_payments&woopayments-vat-details-modal=true' ),
			$this->redirect_location
		);
	}

	public function test_redirect_ignores_requests_without_the_query_arg() {
		$this->log_in_store_manager();
		$_GET = [];

		$this->sut->maybe_redirect();

		$this->assertNull( $this->redirect_location );
	}
}
