<?php
/**
 * Class WC_REST_Payments_Connection_Tokens_Controller_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\RestApi\Server as WooCommerceRestServer;

/**
 * Integration coverage for terminal connection-token issuance.
 */
class WC_REST_Payments_Connection_Tokens_Controller_Test extends WCPAY_UnitTestCase {

	public function test_shop_manager_creates_terminal_connection_token(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );
		WC_Payments::mode()->test();

		$sent    = [];
		$request = new WP_REST_Request( WP_REST_Server::CREATABLE, '/wc/v3/payments/connection_tokens' );
		$request->set_body_params(
			[
				'secret'    => 'client-placeholder',
				'test_mode' => false,
			]
		);
		$response = $this->dispatch_with_transport(
			$request,
			static function ( $args, $body, $site_specific ) use ( &$sent ): array {
				$sent[] = [
					'url'           => $args['url'],
					'method'        => $args['method'],
					'site_specific' => $site_specific,
					'test_mode'     => json_decode( $body ?? '', true )['test_mode'] ?? null,
				];
				return [
					'response' => [ 'code' => WP_Http::OK ],
					'body'     => wp_json_encode( [ 'secret' => 'terminal-fixture-secret' ] ),
				];
			}
		);
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'terminal-fixture-secret', $data['secret'] ?? null );
		$this->assertSame( true, $data['test_mode'] ?? null );
		$this->assertSame(
			[
				[
					'url'           => 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/terminal/connection_tokens',
					'method'        => 'POST',
					'site_specific' => true,
					'test_mode'     => true,
				],
			],
			$sent
		);
	}

	/**
	 * Use the plugin's normal registration with a fresh server and a test transport.
	 *
	 * @param WP_REST_Request $request Merchant request.
	 * @param callable        $remote_request Outgoing transport callback.
	 * @return WP_REST_Response
	 */
	private function dispatch_with_transport( WP_REST_Request $request, callable $remote_request ): WP_REST_Response {
		$keys     = [
			'wp',
			'wp_rest_server',
			'wp_filter',
			'wp_actions',
			'wp_filters',
			'wp_current_filter',
			'wp_rest_additional_fields',
			'wp_registered_settings',
			'new_allowed_options',
			'new_whitelist_options',
		];
		$original = [];
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$original[ $key ] = &$GLOBALS[ $key ];
			}
		}

		$client   = WC_Payments::get_payments_api_client();
		$property = new ReflectionProperty( WC_Payments_API_Client::class, 'http_client' );
		$property->setAccessible( true );
		$transport = $property->getValue( $client );
		$http      = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback( $remote_request );

		// WooCommerce registers routes on the new server but stores its controllers on a shared catalog.
		$catalog     = WooCommerceRestServer::instance();
		$controllers = new ReflectionProperty( WooCommerceRestServer::class, 'controllers' );
		$controllers->setAccessible( true );
		$original_controllers = $controllers->getValue( $catalog );

		try {
			// Keep the caller's references, including the alias for its legacy settings list.
			foreach ( $original as $key => $value ) {
				unset( $GLOBALS[ $key ] );
				$GLOBALS[ $key ] = $value;
			}
			// A thrown callback can leave the hook objects mid-iteration.
			$hooks                     = &$GLOBALS['wp_filter'];
			$hooks                     = array_map( static fn( WP_Hook $hook ): WP_Hook => clone $hook, $hooks );
			$GLOBALS['wp_rest_server'] = null;

			// Give WooCommerce the request path it uses to load REST namespaces on demand.
			$wp = &$GLOBALS['wp'];
			$wp = clone $wp;
			$wp->set_query_var( 'rest_route', $request->get_route() );

			// Registering WooCommerce admin settings here would initialize a mailer whose hooks are discarded below.
			foreach ( $hooks['rest_api_init']->callbacks ?? [] as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( ! is_array( $function ) ) {
						continue;
					}
					[ $owner, $method ] = $function;
					if ( 'register_wp_admin_settings' === $method && ( $owner instanceof WooCommerce || is_a( $owner, 'WC_API' ) ) ) {
						remove_action( 'rest_api_init', $function, $priority );
					}
				}
			}
			$property->setValue( $client, $http );
			return rest_do_request( $request );
		} finally {
			$property->setValue( $client, $transport );
			$controllers->setValue( $catalog, $original_controllers );
			foreach ( $keys as $key ) {
				unset( $GLOBALS[ $key ] );
				if ( array_key_exists( $key, $original ) ) {
					$GLOBALS[ $key ] = &$original[ $key ];
				}
			}
		}
	}
}
