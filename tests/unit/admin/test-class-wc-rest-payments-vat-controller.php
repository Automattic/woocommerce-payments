<?php
/**
 * Tests for the registered merchant VAT endpoints.
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\Jetpack\Connection\Manager;
use WCPay\Constants\Country_Code;
use WCPay\Database_Cache;

/**
 * Merchant VAT workflow tests.
 */
class WC_REST_Payments_VAT_Controller_Test extends WCPAY_UnitTestCase {

	private const ROUTE            = '/wc/v3/payments/vat';
	private const SITE_ID          = 731;
	private const VAT_NUMBER       = '123456789';
	private const SAVED_VAT_NUMBER = 'DE 123456789';
	private const LOOKUP_NAME      = 'Registry Example GmbH';
	private const LOOKUP_ADDRESS   = '12 Registry Lane';
	private const INVOICE_NAME     = 'Invoice Example GmbH';
	private const SAVED_NAME       = 'Invoice Example Gesellschaft mbH';
	private const SAVED_ADDRESS    = '27 Invoice Street, Berlin';
	private const INVOICE_ADDRESS  = "27 Invoice Street\nBerlin";

	public function test_merchant_validates_and_saves_vat_invoice_details(): void {
		$merchant_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		$account     = WC_Payments::get_account_service();
		$cache       = WC_Payments::get_database_cache();
		$initial     = [
			'is_live'                => true,
			'is_documents_enabled'   => true,
			'has_submitted_vat_data' => false,
			'status'                 => 'complete',
			'payments_enabled'       => true,
			'country'                => Country_Code::GERMANY,
		];

		$server_globals = array_intersect_key( $GLOBALS, array_flip( [ 'wp_rest_server', 'wp_rest_additional_fields' ] ) );
		$prior_user_id  = get_current_user_id();

		// The parent rolls back database writes. Restore request-local values on both cache consumers.
		$account_cache_property = new ReflectionProperty( WC_Payments_Account::class, 'database_cache' );
		$account_cache_property->setAccessible( true );
		$account_cache = $account_cache_property->getValue( $account );
		$caches        = $cache === $account_cache ? [ $cache ] : [ $cache, $account_cache ];
		$cache_state   = [];
		foreach ( [ 'in_memory_cache', 'resolved_values' ] as $name ) {
			$property = new ReflectionProperty( Database_Cache::class, $name );
			$property->setAccessible( true );
			foreach ( $caches as $instance ) {
				$cache_state[] = [ $property, $instance, $property->getValue( $instance ) ];
			}
		}

		$jetpack_options = [
			'id'                           => self::SITE_ID,
			'blog_token'                   => 'vat-test.blog-secret',
			'master_user'                  => $merchant_id,
			'user_tokens'                  => [ $merchant_id => 'vat-test.user-secret.' . $merchant_id ],
			'token_lock'                   => false,
			'fallback_no_verify_ssl_certs' => 0,
		];
		$connection      = static function ( $value, $name ) use ( $jetpack_options ) {
			return $jetpack_options[ $name ] ?? $value;
		};
		$manager         = new Manager( 'woocommerce-payments' );
		$api             = 'public-api.wordpress.com/wpcom/v2/sites/' . self::SITE_ID . '/wcpay';
		$save_request    = 'POST ' . $api . '/vat';
		$account_request = 'GET ' . $api . '/accounts';
		$responses       = [
			'GET ' . $api . '/vat/' . self::VAT_NUMBER => [
				'valid'        => true,
				'name'         => self::LOOKUP_NAME,
				'address'      => self::LOOKUP_ADDRESS,
				'country_code' => Country_Code::GERMANY,
				'vat_number'   => self::VAT_NUMBER,
			],
			$save_request                              => [
				'vat_number'   => self::SAVED_VAT_NUMBER,
				'name'         => self::SAVED_NAME,
				'address'      => self::SAVED_ADDRESS,
				'local_tax_id' => null,
			],
		];
		$sent            = [];
		$vat_submitted   = false;
		$http            = static function ( $preempt, $args, $url ) use ( &$sent, &$vat_submitted, $responses, $save_request, $account_request, $initial ) {
			$path = rtrim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
			if ( ! preg_match( '~/wcpay/(?:vat(?:/.*)?|accounts)$~', $path ) ) {
				return $preempt;
			}

			$destination = $args['method'] . ' ' . strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . $path;
			$sent[]      = [
				'destination' => $destination,
				'body'        => is_string( $args['body'] ) ? json_decode( $args['body'], true ) : [],
			];
			if ( $save_request === $destination ) {
				$vat_submitted = true;
			}
			$reply = $account_request === $destination
				? array_replace( $initial, [ 'has_submitted_vat_data' => $vat_submitted ] )
				: ( $responses[ $destination ] ?? null );
			return [
				'response' => [ 'code' => null === $reply ? 404 : 200 ],
				'body'     => wp_json_encode(
					$reply ?? [
						'code'    => 'unexpected_vat_request',
						'message' => 'Unexpected VAT request.',
					]
				),
			];
		};

		try {
			wp_set_current_user( $merchant_id );
			if ( $cache !== $account_cache ) {
				// A separate service cache can start cold even when the documents account has been seeded.
				$account_cache->delete( Database_Cache::ACCOUNT_KEY );
				$account_cache->get( Database_Cache::ACCOUNT_KEY, true );
			}
			$cache->add( Database_Cache::ACCOUNT_KEY, $initial );
			add_filter( 'jetpack_options', $connection, 10, 2 );
			add_filter( 'pre_http_request', $http, 10, 3 );
			$manager->reset_connection_status();

			// Register the documents and VAT routes with the merchant already connected.
			$GLOBALS['wp_rest_server'] = null;
			rest_get_server();

			$this->assertFalse( $account->get_account_status_data()['hasSubmittedVatData'] ?? null );
			$this->assertSame(
				[],
				preg_grep( '~^POST .*/wcpay/vat$~', array_column( $sent, 'destination' ) ),
				'REST setup must not submit VAT details.'
			);
			$setup_requests = count( $sent );
			$lookup         = rest_do_request( new WP_REST_Request( 'GET', self::ROUTE . '/' . self::VAT_NUMBER ) );
			$this->assertSame( 200, $lookup->get_status() );
			$this->assertSame( 'Registry Example GmbH', $lookup->get_data()['name'] ?? null );
			$this->assertSame( '12 Registry Lane', $lookup->get_data()['address'] ?? null );

			$save = new WP_REST_Request( 'POST', self::ROUTE );
			$save->set_header( 'Content-Type', 'application/json' );
			$save->set_body(
				wp_json_encode(
					[
						'vat_number' => self::VAT_NUMBER,
						'name'       => self::INVOICE_NAME,
						'address'    => self::INVOICE_ADDRESS,
					]
				)
			);
			$saved = rest_do_request( $save );
			$this->assertSame( 200, $saved->get_status() );
			$this->assertSame( 'DE 123456789', $saved->get_data()['vat_number'] ?? null );
			$this->assertSame( 'Invoice Example Gesellschaft mbH', $saved->get_data()['name'] ?? null );
			$this->assertSame( '27 Invoice Street, Berlin', $saved->get_data()['address'] ?? null );
			$journey = array_slice( $sent, $setup_requests );
			$this->assertSame(
				[
					'GET public-api.wordpress.com/wpcom/v2/sites/731/wcpay/vat/123456789',
					'POST public-api.wordpress.com/wpcom/v2/sites/731/wcpay/vat',
					'GET public-api.wordpress.com/wpcom/v2/sites/731/wcpay/accounts',
				],
				array_column( $journey, 'destination' )
			);
			$this->assertSame( '123456789', $journey[1]['body']['vat_number'] ?? null );
			$this->assertSame( 'Invoice Example GmbH', $journey[1]['body']['name'] ?? null );
			$this->assertSame( "27 Invoice Street\nBerlin", $journey[1]['body']['address'] ?? null );
			$this->assertTrue( $account->get_account_status_data()['hasSubmittedVatData'] );
			$this->assertCount( 3, array_slice( $sent, $setup_requests ), 'Reading the refreshed status must use the account cache.' );
		} finally {
			remove_filter( 'pre_http_request', $http, 10 );
			remove_filter( 'jetpack_options', $connection, 10 );
			$manager->reset_connection_status();
			foreach ( $cache_state as [ $property, $instance, $value ] ) {
				$property->setValue( $instance, $value );
			}
			foreach ( [ 'wp_rest_server', 'wp_rest_additional_fields' ] as $key ) {
				if ( array_key_exists( $key, $server_globals ) ) {
					$GLOBALS[ $key ] = $server_globals[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
			wp_set_current_user( $prior_user_id );
		}
	}
}
