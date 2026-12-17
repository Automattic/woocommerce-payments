<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\SubmitDisputeEvidence.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use PHPUnit\Framework\MockObject\MockObject;
use WC_Payments;
use WC_Payments_API_Client;
use WC_Payments_DB;
use WC_Payments_Http;
use WCPAY_UnitTestCase;
use WCPay\Container;
use WCPay\Database_Cache;
use WCPay\Internal\Abilities\Domain\SubmitDisputeEvidence;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\SubmitDisputeEvidence
 */
class SubmitDisputeEvidenceTest extends WCPAY_UnitTestCase {

	public function test_registration_args_does_not_submit_by_default(): void {
		$args = SubmitDisputeEvidence::get_registration_args();

		$this->assertFalse( $args['input_schema']['properties']['submit']['default'] );
	}

	public function test_execute_returns_error_when_dispute_id_missing(): void {
		$result = SubmitDisputeEvidence::execute( [] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_missing_dispute_id', $result->get_error_code() );
	}

	public function test_execute_returns_error_when_dispute_id_not_a_string(): void {
		$result = SubmitDisputeEvidence::execute( [ 'dispute_id' => 123 ] );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_missing_dispute_id', $result->get_error_code() );
	}

	public function test_execute_returns_error_when_metadata_key_too_long(): void {
		$result = SubmitDisputeEvidence::execute(
			[
				'dispute_id' => 'du_1',
				'metadata'   => [ str_repeat( 'k', 41 ) => 'value' ],
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_invalid_metadata_key', $result->get_error_code() );
	}

	public function test_execute_returns_error_when_metadata_value_too_long(): void {
		$result = SubmitDisputeEvidence::execute(
			[
				'dispute_id' => 'du_1',
				'metadata'   => [ 'key' => str_repeat( 'v', 501 ) ],
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_invalid_metadata_value', $result->get_error_code() );
	}

	public function test_execute_returns_error_when_too_many_metadata_keys(): void {
		$metadata = [];
		for ( $i = 0; $i < 11; $i++ ) {
			$metadata[ 'key' . $i ] = 'value';
		}
		$result = SubmitDisputeEvidence::execute(
			[
				'dispute_id' => 'du_1',
				'metadata'   => $metadata,
			]
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_too_many_metadata_keys', $result->get_error_code() );
	}

	/**
	 * @dataProvider dispute_evidence_submission_provider
	 */
	public function test_execute_saves_dispute_evidence( array $submission, array $expected_evidence, bool $expected_submit, string $expected_status ): void {
		$dispute_id = 'dp_ability_evidence';
		$metadata   = [ 'k' => 'v' ];
		$requests   = [];
		$posted     = [];

		/** @var WC_Payments_Http&MockObject $http */
		$http = $this->createMock( WC_Payments_Http::class );
		$http->method( 'remote_request' )->willReturnCallback(
			static function ( $request, $body ) use ( $dispute_id, $expected_status, &$requests, &$posted ): array {
				$requests[] = [ $request['method'], explode( '?', $request['url'], 2 )[0] ];
				$dispute    = [
					'id'       => $dispute_id,
					'charge'   => 'ch_ability_evidence',
					'reason'   => 'fraudulent',
					'status'   => 'needs_response',
					'evidence' => [ 'product_description' => 'Annual service subscription' ],
				];
				if ( 'POST' === $request['method'] ) {
					$posted              = json_decode( $body, true );
					$dispute['status']   = $expected_status;
					$dispute['evidence'] = array_merge( $dispute['evidence'], $posted['evidence'] ?? [] );
				}
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( $dispute ),
				];
			}
		);

		// Use a fresh container and cache so the caller's services and in-memory cache entries survive.
		$original_globals = array_intersect_key( $GLOBALS, array_flip( [ 'wcpay_container', 'wcpay_test_container' ] ) );
		$original_cache   = WC_Payments::get_database_cache();
		try {
			$GLOBALS['wcpay_container']      = new Container();
			$GLOBALS['wcpay_test_container'] = null;
			wcpay_get_test_container()->replace( WC_Payments_API_Client::class, new WC_Payments_API_Client( 'test', $http, new WC_Payments_DB() ) );
			WC_Payments::set_database_cache( new Database_Cache() );

			$result = SubmitDisputeEvidence::execute(
				$submission + [
					'dispute_id' => $dispute_id,
					'metadata'   => $metadata,
				]
			);
		} finally {
			WC_Payments::set_database_cache( $original_cache );
			unset( $GLOBALS['wcpay_container'], $GLOBALS['wcpay_test_container'] );
			foreach ( $original_globals as $key => $value ) {
				$GLOBALS[ $key ] = $value;
			}
		}

		$endpoint = 'https://public-api.wordpress.com/wpcom/v2/sites/%s/wcpay/disputes/dp_ability_evidence';
		$this->assertSame( [ [ 'GET', $endpoint ], [ 'POST', $endpoint ] ], $requests );
		$this->assertSame( $expected_evidence, $posted['evidence'] ?? null );
		$this->assertSame( $expected_submit, $posted['submit'] ?? null );
		$this->assertSame( [ 'k' => 'v' ], $posted['metadata'] ?? null );
		$this->assertIsArray( $result );
		$this->assertSame( 'dp_ability_evidence', $result['id'] ?? null );
		$this->assertSame( $expected_status, $result['status'] ?? null );
		$this->assertSame(
			[ 'product_description' => 'Annual service subscription' ] + $expected_evidence,
			$result['evidence'] ?? null
		);
	}

	public function dispute_evidence_submission_provider(): array {
		return [
			'draft when submit is omitted' => [
				[ 'evidence' => [ 'receipt' => 'file_receipt' ] ],
				[ 'receipt' => 'file_receipt' ],
				false,
				'needs_response',
			],
			'explicit submission'          => [
				[
					'evidence' => [ 'customer_communication' => 'file_1' ],
					'submit'   => true,
				],
				[ 'customer_communication' => 'file_1' ],
				true,
				'warning_under_review',
			],
		];
	}
}
