<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetPaymentIntent.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetPaymentIntent;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetPaymentIntent
 */
class GetPaymentIntentTest extends WCPAY_UnitTestCase {

	public function test_registration_args_payment_intent_id_is_a_string(): void {
		$args = GetPaymentIntent::get_registration_args();

		$this->assertSame( 'string', $args['input_schema']['properties']['payment_intent_id']['type'] );
	}

	public function test_execute_rejects_missing_id(): void {
		$result = GetPaymentIntent::execute( [] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_missing_payment_intent_id', $result->get_error_code() );
	}

	public function test_execute_rejects_non_string_id(): void {
		$result = GetPaymentIntent::execute( [ 'payment_intent_id' => 123 ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_missing_payment_intent_id', $result->get_error_code() );
	}

	public function test_execute_rejects_empty_string_id(): void {
		$result = GetPaymentIntent::execute( [ 'payment_intent_id' => '' ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_missing_payment_intent_id', $result->get_error_code() );
	}

	/**
	 * The route answers with an object. Only the server's answer is made up here, so the route and the client are the real ones.
	 */
	public function test_execute_returns_the_payment_with_its_charge(): void {
		wp_set_current_user( 1 );
		// WooCommerce can ask a route of its own while the server is built. That one needs the real transport.
		rest_get_server();

		$http = $this->createMock( \WC_Payments_Http::class );
		$http->method( 'remote_request' )
			->with(
				$this->callback(
					static function ( $args ) {
						return false !== strpos( $args['url'], '/intentions/pi_abc?' );
					}
				)
			)
			->willReturn(
				[
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( \WC_Helper_Intention::payment_intent_response( [ 'id' => 'pi_abc' ] ) ),
				]
			);
		$client   = \WC_Payments::get_payments_api_client();
		$property = new \ReflectionProperty( \WC_Payments_API_Client::class, 'http_client' );
		$property->setAccessible( true );
		$transport = $property->getValue( $client );

		try {
			$property->setValue( $client, $http );
			$result = GetPaymentIntent::execute( [ 'payment_intent_id' => 'pi_abc' ] );
		} finally {
			$property->setValue( $client, $transport );
		}

		$this->assertIsArray( $result );
		$this->assertSame( 'pi_abc', $result['id'] ?? null );
		$this->assertSame( 'ch_mock', $result['charge']['id'] );
	}
}
