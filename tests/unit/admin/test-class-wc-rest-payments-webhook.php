<?php
/**
 * Class WC_REST_Payments_Webhook_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Connection\Rest_Authentication;
use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Exceptions\Invalid_Webhook_Data_Exception;

/**
 * WC_REST_Payments_Webhook_Controller unit tests.
 */
class WC_REST_Payments_Webhook_Controller_Test extends WCPAY_UnitTestCase {

	const WEBHOOK_ROUTE = '/wc/v3/payments/webhook';

	/**
	 * The system under test.
	 *
	 * @var WC_REST_Payments_Webhook_Controller
	 */
	private $controller;

	/**
	 * @var WP_REST_Request
	 */
	private $request;

	/**
	 * @var array
	 */
	private $request_body;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		// There are checks for is_admin() along with tests for test requests, this allows them to pass.
		set_current_screen( 'admin' );

		// An administrator, so the permission tests can show the capability alone is not enough.
		wp_set_current_user( 1 );

		/** @var WC_Payments_API_Client|MockObject $mock_api_client */
		$mock_api_client = $this->getMockBuilder( WC_Payments_API_Client::class )
			->disableOriginalConstructor()
			->getMock();

		$this->mock_webhook_processing_service = $this->createMock( WC_Payments_Webhook_Processing_Service::class );

		$this->controller = new WC_REST_Payments_Webhook_Controller( $mock_api_client, $this->mock_webhook_processing_service );

		// Setup a test request.
		$this->request = new WP_REST_Request(
			'POST',
			'/wc/v3/payments/webhook'
		);

		$this->request->set_header( 'Content-Type', 'application/json' );

		// Build the test request data.
		$event_object = [];

		$event_data           = [];
		$event_data['object'] = $event_object;

		$this->request_body         = [];
		$this->request_body['data'] = $event_data;

		$this->request->set_body( wp_json_encode( $this->request_body ) );
	}

	public function tear_down() {
		remove_filter( 'wcpay_webhook_is_signed_with_blog_token', '__return_true' );
		Rest_Authentication::init()->reset_saved_auth_state();
		unset( $GLOBALS['wp']->query_vars['rest_route'] );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_permission_is_denied_for_an_administrator_without_a_blog_token_signature() {
		$this->assertTrue( current_user_can( 'manage_woocommerce' ) );

		$this->assertFalse( $this->controller->check_permission() );
	}

	public function test_permission_is_granted_for_a_blog_token_signed_request_without_a_user() {
		// A request signed with the blog token resolves no user.
		wp_set_current_user( 0 );
		add_filter( 'wcpay_webhook_is_signed_with_blog_token', '__return_true' );

		$this->assertTrue( $this->controller->check_permission() );
	}

	public function test_permission_is_denied_for_an_unsigned_anonymous_request() {
		wp_set_current_user( 0 );

		$this->assertFalse( $this->controller->check_permission() );
	}

	public function test_register_routes_answers_the_rest_authentication_check_last() {
		// The route is registered outside rest_api_init here.
		$this->setExpectedIncorrectUsage( 'register_rest_route' );

		$this->controller->register_routes();

		$this->assertSame(
			PHP_INT_MAX,
			has_filter( 'rest_authentication_errors', [ $this->controller, 'authenticate_signed_webhook' ] )
		);
	}

	public function test_a_blog_token_signed_webhook_is_authenticated_despite_another_plugins_error() {
		$this->mock_jetpack_signature( 'blog' );
		$this->mock_requested_route( self::WEBHOOK_ROUTE );

		$this->assertTrue( $this->controller->authenticate_signed_webhook( $this->blocker_error() ) );
	}

	public function test_a_blog_token_signed_webhook_with_a_trailing_slash_is_authenticated() {
		$this->mock_jetpack_signature( 'blog' );
		$this->mock_requested_route( self::WEBHOOK_ROUTE . '/' );

		$this->assertTrue( $this->controller->authenticate_signed_webhook( $this->blocker_error() ) );
	}

	public function test_another_plugins_error_stands_on_other_routes() {
		$this->mock_jetpack_signature( 'blog' );
		$this->mock_requested_route( '/wc/v3/payments/settings' );
		$error = $this->blocker_error();

		$this->assertSame( $error, $this->controller->authenticate_signed_webhook( $error ) );
	}

	public function test_another_plugins_error_stands_for_a_user_token_signed_webhook() {
		$this->mock_jetpack_signature( 'user' );
		$this->mock_requested_route( self::WEBHOOK_ROUTE );
		$error = $this->blocker_error();

		$this->assertSame( $error, $this->controller->authenticate_signed_webhook( $error ) );
	}

	public function test_another_plugins_error_stands_for_an_unsigned_webhook() {
		$this->mock_requested_route( self::WEBHOOK_ROUTE );
		$error = $this->blocker_error();

		$this->assertSame( $error, $this->controller->authenticate_signed_webhook( $error ) );
	}

	public function test_another_plugins_error_stands_when_only_the_filter_reports_a_signature() {
		add_filter( 'wcpay_webhook_is_signed_with_blog_token', '__return_true' );
		$this->mock_requested_route( self::WEBHOOK_ROUTE );
		$error = $this->blocker_error();

		$this->assertSame( $error, $this->controller->authenticate_signed_webhook( $error ) );
	}

	public function test_a_result_that_is_not_an_error_is_left_alone() {
		$this->mock_jetpack_signature( 'blog' );
		$this->mock_requested_route( self::WEBHOOK_ROUTE );

		$this->assertNull( $this->controller->authenticate_signed_webhook( null ) );
	}

	public function test_handle_webhook_returns_success_message() {
		$event = [
			'id'       => 'evt_note_123',
			'type'     => 'wcpay.notification',
			'livemode' => true,
			'data'     => [
				'title'   => 'Store update',
				'content' => 'A new report is available.',
			],
		];
		$body  = wp_json_encode( $event );
		$this->request->set_body( $body );

		$forwarded = null;
		$this->mock_webhook_processing_service
			->expects( $this->once() )
			->method( 'process' )
			->willReturnCallback(
				static function ( array $event ) use ( &$forwarded ): void {
					$forwarded = $event;
				}
			);

		// Run the test.
		$response = $this->controller->handle_webhook( $this->request );

		// Check the response.
		$response_data = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'result' => 'success' ], $response_data );
		$this->assertJsonStringEqualsJsonString( $body, wp_json_encode( $forwarded ) );
	}

	public function test_handle_webhook_with_invalid_data_returns_bad_request_message() {
		$this->mock_webhook_processing_service
			->expects( $this->once() )
			->method( 'process' )
			->willThrowException( new Invalid_Webhook_Data_Exception( 'message' ) );

		// Run the test.
		$response = $this->controller->handle_webhook( $this->request );

		// Check the response.
		$response_data = $response->get_data();

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( [ 'result' => 'bad_request' ], $response_data );
	}

	public function test_handle_webhook_returns_error_message() {
		$this->mock_webhook_processing_service
			->expects( $this->once() )
			->method( 'process' )
			->willThrowException( new Exception( 'message' ) );

		// Run the test.
		$response = $this->controller->handle_webhook( $this->request );

		// Check the response.
		$response_data = $response->get_data();

		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( [ 'result' => 'error' ], $response_data );
	}

	/**
	 * Puts Jetpack in the state it reaches after verifying a request signature.
	 *
	 * @param string $token_type 'blog' or 'user'.
	 */
	private function mock_jetpack_signature( string $token_type ): void {
		$jetpack = Rest_Authentication::init();
		foreach ( [
			'rest_authentication_status' => true,
			'rest_authentication_type'   => $token_type,
		] as $name => $value ) {
			$property = new ReflectionProperty( Rest_Authentication::class, $name );
			$property->setAccessible( true );
			$property->setValue( $jetpack, $value );
		}
	}

	private function mock_requested_route( string $route ): void {
		$GLOBALS['wp']->query_vars['rest_route'] = $route;
	}

	private function blocker_error(): WP_Error {
		return new WP_Error( 'rest_cannot_access', 'Only authenticated users can access the REST API.', [ 'status' => 401 ] );
	}
}
