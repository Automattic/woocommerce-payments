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
	 * Redirect location after all `wp_redirect` filters have run.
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
		add_filter( 'wp_redirect_status', [ $this, 'capture_redirect' ], 10, 2 );
	}

	private function tear_down_redirects(): void {
		remove_filter( 'jetpack_options', [ $this, 'filter_jetpack_option' ] );
		remove_filter( 'wp_redirect_status', [ $this, 'capture_redirect' ] );
		$_GET = $this->original_get;
		wp_set_current_user( 0 );
	}

	/**
	 * Records the redirect and stops before `exit`.
	 *
	 * @param int          $status   HTTP status code.
	 * @param string|false $location Redirect location or false if a filter cancelled it.
	 * @return int Unchanged status for cancelled redirects.
	 * @throws Exception To stop a redirect before WordPress sends headers.
	 */
	public function capture_redirect( $status, $location ) {
		if ( ! $location ) {
			return $status;
		}

		$this->redirect_location = $location;
		throw new Exception( 'redirected' );
	}

	public function filter_jetpack_option( $value, $name ) {
		return $this->jetpack_options[ $name ] ?? $value;
	}

	private function signed_params( string $type, array $params = [], string $token = self::BLOG_TOKEN ): array {
		$params += [ 'woopayments-expires' => (string) ( time() + DAY_IN_SECONDS ) ];
		ksort( $params );
		$message = "woopayments-admin-redirect-v1\n" . self::BLOG_ID . "\n" . $type . "\n" . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
		$key     = hash_hkdf( 'sha256', $token, 32, 'woopayments-admin-redirect-v1' );

		$params['woopayments-sig'] = hash_hmac( 'sha256', $message, $key );
		return $params;
	}

	/**
	 * Logs in a user who can manage WooCommerce.
	 */
	private function log_in_store_manager(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
	}

	/**
	 * Runs the redirect until WordPress has filtered its destination.
	 */
	private function run_redirect( ?callable $redirect = null ): void {
		$redirect = $redirect ?? [ $this->sut, 'maybe_redirect' ];

		try {
			$redirect();
		} catch ( Exception $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
			return;
		}

		$this->fail( 'Expected a redirect.' );
	}

	private function assert_expired_link_message(): void {
		try {
			$this->sut->maybe_redirect();
			$this->fail( 'Expected an expiry message.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 200, $e->getCode() );
			$this->assertSame( 'This link has expired. Sign in to your WordPress dashboard and open Payments.', $e->getMessage() );
			$this->assertNull( $this->redirect_location );
		}
	}

	private function run_template_redirect(): void {
		$this->run_redirect( static fn() => do_action( 'template_redirect' ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Dispatch the existing WordPress hook.
	}

	private function cancel_redirect(): void {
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
