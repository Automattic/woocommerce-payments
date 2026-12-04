<?php
/**
 * Class WC_REST_Payments_PM_Promotions_Controller_Integration_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Connection\Manager;
use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Payment_Method;
use WCPay\Core\Server\Request\Activate_PM_Promotion;
use WCPay\Database_Cache;

/**
 * Tests the REST API endpoints for payment method promotions.
 */
class WC_REST_Payments_PM_Promotions_Controller_Integration_Test extends WCPAY_UnitTestCase {

	private const ROUTE = '/wc/v3/payments/pm-promotions';

	/**
	 * User who was active before the fixture took over.
	 *
	 * @var int
	 */
	private $prior_user_id;

	public function set_up() {
		$this->prior_user_id = get_current_user_id();
		$option_keys         = [
			WC_Payments_PM_Promotions_Service::PROMOTION_DISMISSALS_OPTION,
			'_transient_' . WC_Payments_PM_Promotions_Service::PROMOTIONS_CACHE_KEY,
			'_transient_timeout_' . WC_Payments_PM_Promotions_Service::PROMOTIONS_CACHE_KEY,
			Database_Cache::ACCOUNT_KEY,
			WC_Payments::get_gateway()->get_option_key(),
		];
		$klarna              = WC_Payments::get_payment_gateway_by_id( Payment_Method::KLARNA );
		if ( $klarna ) {
			$option_keys[] = $klarna->get_option_key();
		}
		$this->capture_option_cache( ...$option_keys );
		parent::set_up();
		wp_set_current_user( 1 );
	}

	public function tear_down() {
		try {
			parent::tear_down();
		} finally {
			wp_set_current_user( $this->prior_user_id );
		}
	}

	public function test_get_promotions_returns_200_response() {
		$service = $this->mock_promotions_service();

		$service->method( 'get_visible_promotions' )
			->willReturn( [ $this->spotlight() ] );

		$response = $this->controller( $service )->get_promotions();

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_get_promotions_returns_array_of_promotions() {
		$service = $this->mock_promotions_service();

		$promotions = [
			array_replace( $this->spotlight(), [ 'id' => 'promo1__spotlight' ] ),
			array_replace(
				$this->spotlight(),
				[
					'id'   => 'promo2__badge',
					'type' => 'badge',
				]
			),
		];

		$service->method( 'get_visible_promotions' )
			->willReturn( $promotions );

		$response = $this->controller( $service )->get_promotions();

		$data = $response->get_data();
		$this->assertIsArray( $data );
		$this->assertCount( 2, $data );
	}

	public function test_get_promotions_returns_empty_array_when_no_promotions() {
		$service = $this->prepare_promotions( [] );

		$response = $this->controller( $service )->get_promotions();

		$this->assertSame( [], $response->get_data() );
	}

	public function test_get_promotions_returns_promotion_with_all_fields() {
		$service = $this->mock_promotions_service();

		$promotion = array_replace(
			$this->spotlight(),
			[
				'footnote' => 'Test footnote',
				'image'    => 'https://example.com/image.png',
			]
		);

		$service->method( 'get_visible_promotions' )
			->willReturn( [ $promotion ] );

		$response = $this->controller( $service )->get_promotions();

		$data = $response->get_data();
		$this->assertArrayHasKey( 'id', $data[0] );
		$this->assertArrayHasKey( 'promo_id', $data[0] );
		$this->assertArrayHasKey( 'payment_method', $data[0] );
		$this->assertArrayHasKey( 'payment_method_title', $data[0] );
		$this->assertArrayHasKey( 'type', $data[0] );
		$this->assertArrayHasKey( 'title', $data[0] );
		$this->assertArrayHasKey( 'description', $data[0] );
		$this->assertArrayHasKey( 'cta_label', $data[0] );
		$this->assertArrayHasKey( 'tc_url', $data[0] );
		$this->assertArrayHasKey( 'tc_label', $data[0] );
		$this->assertArrayHasKey( 'footnote', $data[0] );
		$this->assertArrayHasKey( 'image', $data[0] );
	}

	public function test_activate_promotion_calls_service_with_id() {
		$service = $this->mock_promotions_service();

		$id = 'test-promo';

		$service->expects( $this->once() )
			->method( 'activate_promotion' )
			->with( 'test-promo' )
			->willReturn( true );

		$request = new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/activate' );
		$request->set_param( 'id', $id );

		$response = $this->controller( $service )->activate_promotion( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_activate_promotion_returns_success_response() {
		$service = $this->mock_promotions_service();

		$id = 'test-promo';

		$service->method( 'activate_promotion' )
			->willReturn( true );

		$request = new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/activate' );
		$request->set_param( 'id', $id );

		$response = $this->controller( $service )->activate_promotion( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['success'] );
	}

	public function test_activate_promotion_returns_401_for_unauthenticated_user() {
		wp_set_current_user( 0 );

		$response = $this->dispatch_as_guest( new WP_REST_Request( 'POST', self::ROUTE . '/march-klarna__spotlight/activate' ) );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_dismiss_promotion_calls_service_with_id() {
		$service = $this->mock_promotions_service();

		$id = 'test-promo__spotlight';

		$service->expects( $this->once() )
			->method( 'dismiss_promotion' )
			->with( 'test-promo__spotlight' )
			->willReturn( true );

		$request = new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/dismiss' );
		$request->set_param( 'id', $id );

		$response = $this->controller( $service )->dismiss_promotion( $request );

		$this->assertSame( 200, $response->get_status() );
	}

	public function test_dismiss_promotion_returns_success_true_when_dismissed() {
		$service = $this->mock_promotions_service();

		$id = 'test-promo__spotlight';

		$service->method( 'dismiss_promotion' )
			->willReturn( true );

		$request = new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/dismiss' );
		$request->set_param( 'id', $id );

		$response = $this->controller( $service )->dismiss_promotion( $request );
		$data     = $response->get_data();

		$this->assertTrue( $data['success'] );
	}

	public function test_dismiss_promotion_returns_success_false_when_already_dismissed() {
		$service = $this->prepare_promotions( [ $this->spotlight() ], [ 'march-klarna__spotlight' => 1 ] );
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/march-klarna__spotlight/dismiss' );
		$request->set_url_params( [ 'id' => 'march-klarna__spotlight' ] );

		$response = $this->controller( $service )->dismiss_promotion( $request );

		$this->assertSame( [ 'success' => false ], $response->get_data() );
		$this->assertSame( [ 'march-klarna__spotlight' => 1 ], $service->get_promotion_dismissals() );
	}

	public function test_dismiss_promotion_returns_401_for_unauthenticated_user() {
		wp_set_current_user( 0 );

		$response = $this->dispatch_as_guest( new WP_REST_Request( 'POST', self::ROUTE . '/march-klarna__spotlight/dismiss' ) );

		$this->assertSame( 401, $response->get_status() );
	}

	public function test_dismiss_promotion_integration_stores_dismissal() {
		$id      = 'march-klarna__spotlight';
		$service = $this->prepare_promotions( [ $this->spotlight() ] );
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/dismiss' );
		$request->set_url_params( [ 'id' => $id ] );

		$this->controller( $service )->dismiss_promotion( $request );

		$this->assertTrue( $service->is_promotion_dismissed( 'march-klarna__spotlight' ) );
	}

	public function test_register_routes_creates_get_endpoint() {
		// Use one full WordPress bootstrap to detect conflicting registrations for all three routes.
		$this->assert_registered_routes(
			[
				'/wc/v3/payments/pm-promotions' => [ 'GET', 'get_promotions' ],
				'/wc/v3/payments/pm-promotions/(?P<id>[a-zA-Z0-9_-]+)/activate' => [ 'POST', 'activate_promotion' ],
				'/wc/v3/payments/pm-promotions/(?P<id>[a-zA-Z0-9_-]+)/dismiss' => [ 'POST', 'dismiss_promotion' ],
			]
		);
	}

	public function test_register_routes_creates_activate_endpoint() {
		$this->assert_registered_routes(
			[ '/wc/v3/payments/pm-promotions/(?P<id>[a-zA-Z0-9_-]+)/activate' => [ 'POST', 'activate_promotion' ] ],
			$this->controller()
		);
	}

	public function test_register_routes_creates_dismiss_endpoint() {
		$this->assert_registered_routes(
			[ '/wc/v3/payments/pm-promotions/(?P<id>[a-zA-Z0-9_-]+)/dismiss' => [ 'POST', 'dismiss_promotion' ] ],
			$this->controller()
		);
	}

	/**
	 * @dataProvider promotion_role_provider
	 */
	public function test_role_controls_promotion_access( string $role, int $status, ?array $visible_ids ) {
		if ( 'administrator' !== $role ) {
			wp_set_current_user( 'guest' === $role ? 0 : self::factory()->user->create( [ 'role' => $role ] ) );
		}
		$service = $this->prepare_promotions( [ $this->spotlight() ] );
		$visible = $service->get_visible_promotions();
		$this->assertSame( $visible_ids, null === $visible ? null : array_column( $visible, 'id' ) );

		$response = $this->with_rest_server(
			static function ( WP_REST_Server $server ) {
				return $server->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
			},
			$this->controller( $service )
		);
		$this->assertSame( $status, $response->get_status() );
	}

	public function promotion_role_provider(): array {
		return [
			'administrator' => [ 'administrator', 200, [ 'march-klarna__spotlight' ] ],
			'shop manager'  => [ 'shop_manager', 200, [ 'march-klarna__spotlight' ] ],
			'subscriber'    => [ 'subscriber', 403, null ],
			'guest'         => [ 'guest', 401, null ],
		];
	}

	public function test_full_workflow_get_dismiss_verify() {
		$promotions = [
			$this->spotlight(),
			[
				'id'                   => 'march-klarna__badge',
				'promo_id'             => 'march-klarna',
				'payment_method'       => Payment_Method::KLARNA,
				'payment_method_title' => 'Klarna',
				'type'                 => 'badge',
				'title'                => 'Klarna offer',
				'description'          => 'Offer details',
				'cta_label'            => 'View offer',
				'tc_url'               => 'https://example.org/badge-terms',
				'tc_label'             => 'Badge terms',
				'badge_type'           => 'primary',
			],
		];
		$service    = $this->prepare_promotions( $promotions );

		$this->with_rest_server(
			function ( WP_REST_Server $server ) use ( $service, $promotions ) {
				$response = $server->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
				$this->assertSame( 200, $response->get_status() );
				$promotions_data = $response->get_data();
				$this->assertIsArray( $promotions_data );
				// Pin the public promotion payload independently of the gateway IDs used in setup.
				$this->assertSame(
					[
						[
							'badge_type'           => 'success',
							'cta_label'            => 'Enable Klarna',
							'description'          => 'Offer installment payments.',
							'footnote'             => '<strong>Subject to approval</strong>',
							'id'                   => 'march-klarna__spotlight',
							'image'                => 'https://example.org/klarna.png',
							'payment_method'       => 'klarna',
							'payment_method_title' => 'Klarna',
							'promo_id'             => 'march-klarna',
							'tc_label'             => 'See terms',
							'tc_url'               => 'https://example.org/terms',
							'title'                => 'Pay over time',
							'type'                 => 'spotlight',
						],
						[
							'badge_type'           => 'primary',
							'cta_label'            => 'View offer',
							'description'          => 'Offer details',
							'id'                   => 'march-klarna__badge',
							'payment_method'       => 'klarna',
							'payment_method_title' => 'Klarna',
							'promo_id'             => 'march-klarna',
							'tc_label'             => 'Badge terms',
							'tc_url'               => 'https://example.org/badge-terms',
							'title'                => 'Klarna offer',
							'type'                 => 'badge',
						],
					],
					array_map(
						static function ( array $promotion ): array {
							ksort( $promotion );
							return $promotion;
						},
						$promotions_data
					)
				);

				$id       = $response->get_data()[0]['id'];
				$response = $server->dispatch( new WP_REST_Request( 'POST', self::ROUTE . '/' . $id . '/dismiss' ) );
				$this->assertSame( 200, $response->get_status() );
				$this->assertSame( [ 'success' => true ], $response->get_data() );
				$this->assertSame( [ 'march-klarna__spotlight' ], array_keys( $service->get_promotion_dismissals() ) );
				$this->assertTrue( $service->is_promotion_dismissed( 'march-klarna__spotlight' ) );

				// The server may still return the dismissed offer. Only the badge should remain visible.
				$this->set_promotions_cache( $promotions, $service->get_promotion_dismissals() );
				$response = $server->dispatch( new WP_REST_Request( 'GET', self::ROUTE ) );
				$this->assertSame( 200, $response->get_status() );
				$this->assertSame( [ 'march-klarna__badge' ], array_column( $response->get_data(), 'id' ) );
			},
			$this->controller( $service )
		);
	}

	public function test_full_workflow_activate_returns_success() {
		// Activation clears the account cache. Use a separate instance for that request.
		$plugin_api_client = WC_Payments::get_payments_api_client();
		$cache             = new Database_Cache();
		$account           = new WC_Payments_Account(
			$plugin_api_client,
			$cache,
			WC_Payments::get_action_scheduler_service(),
			new WC_Payments_Onboarding_Service( $plugin_api_client, $cache, WC_Payments::get_session_service() ),
			new WC_Payments_Redirect_Service( $plugin_api_client )
		);
		$service           = $this->prepare_promotions( [ $this->spotlight() ], [], $account );
		$card              = WC_Payments::get_gateway();
		$klarna            = WC_Payments::get_payment_gateway_by_id( Payment_Method::KLARNA );
		$this->assertInstanceOf( WC_Payment_Gateway_WCPay::class, $klarna );
		$this->preserve_gateway_settings( $card, $klarna );

		$card->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );
		$klarna->update_option( 'upe_enabled_payment_method_ids', [ Payment_Method::CARD ] );
		$klarna->disable();
		$this->assertSame( 'no', get_option( $klarna->get_option_key() )['enabled'] );

		/** @var WC_Payments_API_Client&MockObject $api_client */
		$api_client = $this->createMock( WC_Payments_API_Client::class );
		$api_client->expects( $this->once() )
			->method( 'send_request' )
			->with(
				$this->callback(
					static function ( Activate_PM_Promotion $request ): bool {
						return 'payment_method_promotions/march-klarna__spotlight/activate' === $request->get_api();
					}
				)
			)
			->willReturn( [] );
		$http = new WC_Payments_Http( new Manager( 'woocommerce-payments' ) );

		$create_request = static function ( $existing, $class_name, $id ) use ( $api_client, $http ) {
			return Activate_PM_Promotion::class === $class_name ? new Activate_PM_Promotion( $api_client, $http, $id ) : $existing;
		};
		$gateway_map    = $this->get_payment_gateway_map();
		add_filter( 'wcpay_create_request', $create_request, 10, 3 );
		try {
			$this->set_payment_gateway_map(
				[
					Payment_Method::CARD   => $card,
					Payment_Method::KLARNA => $klarna,
				]
			);
			$response = $this->with_rest_server(
				static function ( WP_REST_Server $server ) {
					return $server->dispatch( new WP_REST_Request( 'POST', self::ROUTE . '/march-klarna__spotlight/activate' ) );
				},
				$this->controller( $service )
			);
		} finally {
			$this->set_payment_gateway_map( $gateway_map );
			remove_filter( 'wcpay_create_request', $create_request, 10 );
		}

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( [ 'success' => true ], $response->get_data() );
		$this->assertSame( 'yes', get_option( $klarna->get_option_key() )['enabled'] );
		$this->assertSame( [ 'card', 'klarna' ], get_option( $card->get_option_key() )['upe_enabled_payment_method_ids'] );
		$this->assertTrue( $service->is_promotion_dismissed( 'march-klarna__spotlight' ) );
	}

	public function test_full_workflow_activate_returns_false_for_invalid_id() {
		$service = $this->prepare_promotions( [ $this->spotlight() ] );
		$request = new WP_REST_Request( 'POST', self::ROUTE . '/unknown-promo/activate' );
		$request->set_url_params( [ 'id' => 'unknown-promo' ] );

		$response = $this->controller( $service )->activate_promotion( $request );

		$this->assertSame( [ 'success' => false ], $response->get_data() );
		$this->assertSame( [], $service->get_promotion_dismissals() );
	}

	/**
	 * Verifies each expected route has exactly one registered handler.
	 *
	 * @param array<string, array{string, string}>          $expected   Expected route patterns and their HTTP and controller methods.
	 * @param WC_REST_Payments_PM_Promotions_Controller|null $controller Controller to register in an otherwise empty registry.
	 */
	private function assert_registered_routes( array $expected, ?WC_REST_Payments_PM_Promotions_Controller $controller = null ): void {
		$this->with_rest_server(
			function ( WP_REST_Server $server ) use ( $expected ) {
				$routes = $server->get_routes( 'wc/v3' );
				foreach ( $expected as $route => [ $verb, $callback ] ) {
					$this->assertArrayHasKey( $route, $routes );
					$this->assertCount( 1, $routes[ $route ], "Expected one handler for $route." );
					$this->assertArrayHasKey( $verb, $routes[ $route ][0]['methods'] );
					$this->assertInstanceOf( WC_REST_Payments_PM_Promotions_Controller::class, $routes[ $route ][0]['callback'][0] );
					$this->assertSame( $callback, $routes[ $route ][0]['callback'][1] );
				}
			},
			$controller
		);
	}

	/**
	 * Returns the service double for the direct controller handoff cases.
	 *
	 * @return WC_Payments_PM_Promotions_Service&MockObject
	 */
	private function mock_promotions_service(): WC_Payments_PM_Promotions_Service {
		/** @var WC_Payments_PM_Promotions_Service&MockObject $service */
		$service = $this->createMock( WC_Payments_PM_Promotions_Service::class );
		return $service;
	}

	/**
	 * Makes a direct controller fixture without registering routes.
	 *
	 * @param WC_Payments_PM_Promotions_Service|null $service Promotions service for the request.
	 * @return WC_REST_Payments_PM_Promotions_Controller
	 */
	private function controller( ?WC_Payments_PM_Promotions_Service $service = null ): WC_REST_Payments_PM_Promotions_Controller {
		return new WC_REST_Payments_PM_Promotions_Controller(
			WC_Payments::get_payments_api_client(),
			$service ?? new WC_Payments_PM_Promotions_Service()
		);
	}

	/**
	 * Dispatches a single guest request through the registered production controller.
	 *
	 * @param WP_REST_Request $request Request to dispatch.
	 * @return WP_REST_Response
	 */
	private function dispatch_as_guest( WP_REST_Request $request ): WP_REST_Response {
		return $this->with_rest_server(
			static function ( WP_REST_Server $server ) use ( $request ) {
				return $server->dispatch( $request );
			},
			$this->controller()
		);
	}

	/**
	 * Runs the scenario in a fresh registry. Registration checks use the full WordPress bootstrap.
	 *
	 * @template T
	 * @param callable(WP_REST_Server): T                    $run        Scenario to run with the REST server.
	 * @param WC_REST_Payments_PM_Promotions_Controller|null $controller Controller for dispatching a specific workflow.
	 * @return T
	 */
	private function with_rest_server( callable $run, ?WC_REST_Payments_PM_Promotions_Controller $controller = null ) {
		$keys = [ 'wp_rest_server', 'wp_current_filter', 'wp_actions', 'wp_filters' ];
		if ( null === $controller ) {
			$keys[] = 'wp_filter';
			$keys[] = 'wp_rest_additional_fields';
		}
		$original = [];
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$original[ $key ] = $GLOBALS[ $key ];
			}
		}
		$hooks = &$GLOBALS['wp_filter'];
		try {
			$GLOBALS['wp_rest_server'] = null;
			if ( null === $controller ) {
				// Bootstrap can mutate hooks. Retain all callbacks and leave the caller's objects intact.
				$hooks  = array_map(
					static function ( WP_Hook $hook ): WP_Hook {
						return clone $hook;
					},
					$hooks
				);
				$server = rest_get_server();
			} else {
				$registration           = $hooks['rest_api_init'] ?? null;
				$hooks['rest_api_init'] = new WP_Hook();
				add_action( 'rest_api_init', [ $controller, 'register_routes' ] );
				try {
					$server = rest_get_server();
				} finally {
					if ( null === $registration ) {
						unset( $hooks['rest_api_init'] );
					} else {
						$hooks['rest_api_init'] = $registration;
					}
				}
			}

			return $run( $server );
		} finally {
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $original ) ) {
					$GLOBALS[ $key ] = $original[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	/**
	 * Makes a real promotions service and primes its persisted cache.
	 *
	 * @param array                    $promotions Promotions available in the account.
	 * @param array                    $dismissals Promotions already dismissed by the merchant.
	 * @param WC_Payments_Account|null $account    Account for tests that exercise cache clearing.
	 * @return WC_Payments_PM_Promotions_Service
	 */
	private function prepare_promotions( array $promotions, array $dismissals = [], ?WC_Payments_Account $account = null ): WC_Payments_PM_Promotions_Service {
		$this->restore_captured_option_cache_on_tear_down();
		update_option( WC_Payments_PM_Promotions_Service::PROMOTION_DISMISSALS_OPTION, $dismissals, false );
		$this->set_promotions_cache( $promotions, $dismissals );

		$gateway = $this->createMock( WC_Payment_Gateway_WCPay::class );
		$gateway->method( 'get_upe_available_payment_methods' )->willReturn( [ Payment_Method::CARD, Payment_Method::KLARNA ] );
		$gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn( [ Payment_Method::CARD ] );

		return new WC_Payments_PM_Promotions_Service( $gateway, $account );
	}

	/**
	 * Sets the promotions the service sees for the given merchant context.
	 *
	 * @param array $promotions Promotions available in the account.
	 * @param array $dismissals Promotions already dismissed by the merchant.
	 */
	private function set_promotions_cache( array $promotions, array $dismissals ): void {
		set_transient(
			WC_Payments_PM_Promotions_Service::PROMOTIONS_CACHE_KEY,
			[
				'promotions'   => $promotions,
				'context_hash' => md5(
					wp_json_encode(
						[
							'dismissals' => $dismissals,
							'locale'     => get_locale(),
						]
					)
				),
				'timestamp'    => time(),
			],
			DAY_IN_SECONDS
		);
	}

	/**
	 * Synthetic Klarna offer returned by the payments server.
	 *
	 * @return array
	 */
	private function spotlight(): array {
		return [
			'id'                   => 'march-klarna__spotlight',
			'promo_id'             => 'march-klarna',
			'payment_method'       => Payment_Method::KLARNA,
			'payment_method_title' => 'Klarna',
			'type'                 => 'spotlight',
			'title'                => 'Pay over time',
			'description'          => 'Offer installment payments.',
			'cta_label'            => 'Enable Klarna',
			'tc_url'               => 'https://example.org/terms',
			'tc_label'             => 'See terms',
			'footnote'             => '<strong>Subject to approval</strong>',
			'image'                => 'https://example.org/klarna.png',
		];
	}
}
