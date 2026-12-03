<?php
/**
 * Class WCPay_Multi_Currency_Utils_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WCPay\MultiCurrency\Utils unit tests.
 */
class WCPay_Multi_Currency_Utils_Tests extends WCPAY_UnitTestCase {
	/**
	 * WCPay\MultiCurrency\Utils instance.
	 *
	 * @var WCPay\MultiCurrency\Utils
	 */
	private $utils;

	/**
	 * $_SERVER values the is_admin_api_request() tests overwrite.
	 *
	 * @var array
	 */
	private $original_server;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->utils           = new WCPay\MultiCurrency\Utils();
		$this->original_server = $_SERVER;
	}

	/**
	 * Restores $_SERVER so a leftover wp-admin referer does not make later suites look like admin requests.
	 */
	public function tear_down() {
		$_SERVER = $this->original_server;

		parent::tear_down();
	}

	public function test_is_call_in_backtrace_return_false() {
		$this->assertFalse( $this->utils->is_call_in_backtrace( [ 'test' ] ) );
	}

	public function test_is_call_in_backtrace_return_true() {
		$this->assertTrue( $this->utils->is_call_in_backtrace( [ 'WCPay_Multi_Currency_Utils_Tests->test_is_call_in_backtrace_return_true' ] ) );
	}

	public function test_get_object_from_backtrace_within_returns_the_calling_object() {
		$this->assertSame(
			$this,
			$this->utils->get_object_from_backtrace_within(
				[ 'WCPay_Multi_Currency_Utils_Tests->test_get_object_from_backtrace_within_returns_the_calling_object' ],
				5
			)
		);
	}

	public function test_get_object_from_backtrace_within_returns_null_without_a_match() {
		$this->assertNull( $this->utils->get_object_from_backtrace_within( [ 'test' ], 5 ) );
	}

	/**
	 * A frame beyond the scanned depth is not reached, so the limit is honoured here too.
	 */
	public function test_get_object_from_backtrace_within_honours_the_limit() {
		$deep = function () {
			return $this->utils->get_object_from_backtrace_within(
				[ 'WCPay_Multi_Currency_Utils_Tests->test_get_object_from_backtrace_within_honours_the_limit' ],
				1
			);
		};

		$this->assertNull( $deep() );
	}

	/**
	 * The first frame scanned is the helper itself, so the direct caller is the second: a limit of 2
	 * reaches it and a limit of 1 does not.
	 */
	public function test_get_object_from_backtrace_within_limit_boundary() {
		$calls = [ 'WCPay_Multi_Currency_Utils_Tests->test_get_object_from_backtrace_within_limit_boundary' ];

		$this->assertNull( $this->utils->get_object_from_backtrace_within( $calls, 1 ) );
		$this->assertSame( $this, $this->utils->get_object_from_backtrace_within( $calls, 2 ) );
	}

	/**
	 * A matched static call has no object to hand back.
	 */
	public function test_get_object_from_backtrace_within_returns_null_for_a_static_frame() {
		$this->assertNull( self::get_object_from_static_frame( $this->utils ) );
	}

	/**
	 * Calls the helper from a static method, so the matched frame has no object.
	 *
	 * @param WCPay\MultiCurrency\Utils $utils The instance under test.
	 *
	 * @return object|null
	 */
	private static function get_object_from_static_frame( $utils ) {
		return $utils->get_object_from_backtrace_within( [ 'WCPay_Multi_Currency_Utils_Tests::get_object_from_static_frame' ], 5 );
	}

	public function test_is_page_with_vars_return_false() {
		$this->assertFalse( $this->utils->is_page_with_vars( [ 'test' ], [ 'test' ] ) );
	}

	public function test_is_page_with_vars_return_true() {
		global $wp;
		$wp->query_vars = [
			'pagename'       => 'checkout',
			'order-received' => '42',
		];
		$this->assertTrue( $this->utils->is_page_with_vars( [ 'checkout' ], [ 'order-received' ] ) );
	}

	public function test_is_admin_api_request_returns_false() {
		$_SERVER['HTTP_REFERER'] = 'http://example.org/';
		$_SERVER['REQUEST_URI']  = trailingslashit( rest_get_url_prefix() );
		$this->assertFalse( $this->utils->is_admin_api_request() );
	}

	public function test_is_admin_api_request_returns_true() {
		$_SERVER['HTTP_REFERER'] = 'http://example.org/wp-admin/';
		$_SERVER['REQUEST_URI']  = trailingslashit( rest_get_url_prefix() );
		$this->assertTrue( $this->utils->is_admin_api_request() );
	}

	public function test_is_admin_api_request_returns_false_with_store_api() {
		$_SERVER['HTTP_REFERER'] = 'http://example.org/wp-admin/';
		$_SERVER['REQUEST_URI']  = trailingslashit( rest_get_url_prefix() ) . 'wc/store/v1/checkout';

		$this->assertFalse( $this->utils->is_admin_api_request() );

		unset( $_REQUEST['rest_route'] );
	}

	public function test_matched_store_api_route_takes_precedence_over_the_url() {
		$_SERVER['HTTP_REFERER'] = 'http://example.org/wp-admin/';
		$_SERVER['REQUEST_URI']  = trailingslashit( rest_get_url_prefix() ) . 'batch/v1';

		$this->assertFalse( $this->utils->is_store_api_request() );
		$this->assertTrue( $this->utils->is_admin_api_request() );

		$this->utils->set_matched_store_api_route( true );

		try {
			$this->assertTrue( $this->utils->is_store_api_request() );
			$this->assertFalse( $this->utils->is_admin_api_request() );
		} finally {
			$this->utils->set_matched_store_api_route( false );
		}
	}
}
