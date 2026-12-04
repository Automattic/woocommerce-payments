<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetAuthorizations.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetAuthorizations;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetAuthorizations
 */
class GetAuthorizationsTest extends WCPAY_UnitTestCase {

	public function test_registration_args_uses_paginated_input_and_envelope_output(): void {
		$args = GetAuthorizations::get_registration_args();

		// Pagination input properties from the base class.
		$this->assertSame( 'integer', $args['input_schema']['properties']['page']['type'] );
		$this->assertSame( 'integer', $args['input_schema']['properties']['per_page']['type'] );
		$this->assertSame( 25, $args['input_schema']['properties']['per_page']['default'] );
		$this->assertSame( 100, $args['input_schema']['properties']['per_page']['maximum'] );
		$this->assertSame( 1, $args['input_schema']['properties']['page']['default'] );

		// Paginated output envelope.
		$this->assertSame( 'object', $args['output_schema']['type'] );
		$this->assertArrayHasKey( 'authorizations', $args['output_schema']['properties'] );
		$this->assertSame( 'array', $args['output_schema']['properties']['authorizations']['type'] );
		$this->assertSame( 'integer', $args['output_schema']['properties']['total_pages']['type'] );
		$this->assertSame( 'integer', $args['output_schema']['properties']['page']['type'] );
		$this->assertSame( 'integer', $args['output_schema']['properties']['per_page']['type'] );
		$this->assertFalse( $args['output_schema']['additionalProperties'] );
	}

	public function test_registration_args_includes_sort_properties(): void {
		$args       = GetAuthorizations::get_registration_args();
		$properties = $args['input_schema']['properties'];

		// Authorizations uses pagination only — no domain-specific filter properties.
		// Sort properties are still present.
		$this->assertSame( 'string', $properties['orderby']['type'] );
		$this->assertSame( 'string', $properties['order']['type'] );
		$directions = $properties['order']['enum'];
		sort( $directions, SORT_STRING );
		$this->assertSame( [ 'asc', 'desc' ], $directions );
	}

	public function test_execute_defaults_page_and_per_page_when_input_is_empty(): void {
		$fixture = [
			'data'        => [ [ 'id' => 'auth_1' ], [ 'id' => 'auth_2' ] ],
			'total_count' => 53,
		];
		$filter  = function ( $result, $server, $request ) use ( $fixture ) {
			if ( $request->get_route() === '/wc/v3/payments/authorizations' ) {
				$this->assertSame( 'GET', $request->get_method() );
				$query = $request->get_query_params();
				$this->assertSame( 1, $query['page'] ?? null );
				$this->assertSame( 25, $query['pagesize'] ?? null );
				$this->assertArrayNotHasKey( 'per_page', $query );
				return new \WP_REST_Response( $fixture, 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetAuthorizations::execute( [] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'authorizations', $result );
		$this->assertSame( [ [ 'id' => 'auth_1' ], [ 'id' => 'auth_2' ] ], $result['authorizations'] );
		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 25, $result['per_page'] );
		// total_pages = ceil(53 / 25) = 3.
		$this->assertSame( 3, $result['total_pages'] );
	}

	public function test_execute_uses_provided_pagination(): void {
		$fixture = [
			'data'        => [ [ 'id' => 'auth_x' ] ],
			'total_count' => 100,
		];
		$filter  = function ( $result, $server, $request ) use ( $fixture ) {
			if ( $request->get_route() === '/wc/v3/payments/authorizations' ) {
				$this->assertSame( 'GET', $request->get_method() );
				$query = $request->get_query_params();
				$this->assertSame( 4, $query['page'] ?? null );
				$this->assertSame( 10, $query['pagesize'] ?? null );
				$this->assertArrayNotHasKey( 'per_page', $query );
				return new \WP_REST_Response( $fixture, 200 );
			}
			return $result;
		};
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetAuthorizations::execute(
				[
					'page'     => 4,
					'per_page' => 10,
				]
			);
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertIsArray( $result );
		$this->assertSame( [ [ 'id' => 'auth_x' ] ], $result['authorizations'] );
		$this->assertSame( 4, $result['page'] );
		$this->assertSame( 10, $result['per_page'] );
		// total_pages = ceil(100 / 10) = 10.
		$this->assertSame( 10, $result['total_pages'] );
	}

	public function test_execute_propagates_wp_error(): void {
		$filter = function ( $result, $server, $request ) {
			if ( $request->get_route() === '/wc/v3/payments/authorizations' ) {
				return new \WP_REST_Response(
					[
						'code'    => 'wcpay_test_error',
						'message' => 'Intentional test failure',
						'data'    => [ 'status' => 500 ],
					],
					500
				);
			}
			return $result;
		};
		// This fixture owns the diagnostic from the synthetic abilities error.
		$discard_ability_log = static function ( $message, $level, $context ) {
			$fixture_message = 'AbilitiesRegistrar delegation failed [GET /wc/v3/payments/authorizations]: Intentional test failure (wcpay_test_error)';
			return 'woopayments-abilities' === ( $context['source'] ?? null ) && $fixture_message === $message ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_ability_log, 10, 3 );
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetAuthorizations::execute( [] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
			remove_filter( 'woocommerce_logger_log_message', $discard_ability_log );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_test_error', $result->get_error_code() );
	}
}
