<?php
/**
 * Test helpers for signed WooPayments email links.
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * Shared Jetpack connection and redirect capture.
 */
trait WCPay_Admin_Redirect {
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

	/**
	 * Jetpack options for the test connection.
	 *
	 * @var array
	 */
	private $jetpack_options;

	private function set_up_redirects(): void {
		$this->original_get    = $_GET;
		$this->jetpack_options = [
			'id'         => self::BLOG_ID,
			'blog_token' => self::BLOG_TOKEN,
		];

		wp_set_current_user( 0 );
		add_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ], 10, 2 );
		add_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
	}

	private function tear_down_redirects(): void {
		remove_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ] );
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
		$_GET = $this->original_get;
		wp_set_current_user( 0 );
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

	private function sign( string $type, array $params = [] ): string {
		ksort( $params );
		$message = "woopayments-admin-redirect-v1\n" . self::BLOG_ID . "\n" . $type . "\n" . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		$key     = hash_hkdf( 'sha256', self::BLOG_TOKEN, 32, 'woopayments-admin-redirect-v1' );

		return hash_hmac( 'sha256', $message, $key );
	}

	/**
	 * Logs in a user who can manage WooCommerce.
	 */
	private function log_in_store_manager(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Runs the redirect, which the `wp_redirect` filter stops with an exception.
	 */
	private function run_redirect( ?callable $redirect = null ): void {
		$redirect = $redirect ?? [ $this->sut, 'maybe_redirect' ];

		try {
			$redirect();
			$this->fail( 'Expected a redirect.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
	}

	private function cancel_redirect(): void {
		remove_filter( 'wp_redirect', [ $this, 'capture_redirect' ] );
		$record_and_cancel = function ( $location ) {
			$this->redirect_location = $location;

			return false;
		};
		add_filter( 'wp_redirect', $record_and_cancel );

		try {
			$this->sut->maybe_redirect();
		} finally {
			remove_filter( 'wp_redirect', $record_and_cancel );
		}
	}
}
