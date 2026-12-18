<?php
/**
 * Tests for WCPay\Internal\Abilities\Domain\GetTransactions.
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\Internal\Abilities\Domain;

use WCPAY_UnitTestCase;
use WCPay\Internal\Abilities\Domain\GetTransactions;

/**
 * @coversDefaultClass \WCPay\Internal\Abilities\Domain\GetTransactions
 */
class GetTransactionsTest extends WCPAY_UnitTestCase {

	public function test_registration_args_uses_paginated_input_and_envelope_output(): void {
		$args = GetTransactions::get_registration_args();

		// Pagination input properties from the base class.
		$this->assertSame( 'integer', $args['input_schema']['properties']['page']['type'] );
		$this->assertSame( 'integer', $args['input_schema']['properties']['per_page']['type'] );
		$this->assertSame( 25, $args['input_schema']['properties']['per_page']['default'] );
		$this->assertSame( 100, $args['input_schema']['properties']['per_page']['maximum'] );
		$this->assertSame( 1, $args['input_schema']['properties']['page']['default'] );

		// Paginated output envelope.
		$this->assertSame( 'object', $args['output_schema']['type'] );
		$this->assertArrayHasKey( 'transactions', $args['output_schema']['properties'] );
		$this->assertSame( 'array', $args['output_schema']['properties']['transactions']['type'] );
		$this->assertSame( 'integer', $args['output_schema']['properties']['total_pages']['type'] );
		$this->assertSame( 'integer', $args['output_schema']['properties']['page']['type'] );
		$this->assertSame( 'integer', $args['output_schema']['properties']['per_page']['type'] );
		$this->assertFalse( $args['output_schema']['additionalProperties'] );
	}

	public function test_registration_args_includes_filter_properties(): void {
		$args       = GetTransactions::get_registration_args();
		$properties = $args['input_schema']['properties'];

		$this->assertArrayHasKey( 'match', $properties );
		$this->assertArrayHasKey( 'date_before', $properties );
		$this->assertArrayHasKey( 'date_after', $properties );
		$this->assertSame( 'array', $properties['date_between']['type'] );
		$this->assertSame( 'string', $properties['date_between']['items']['type'] );
		$this->assertArrayHasKey( 'type_is', $properties );
		$this->assertArrayHasKey( 'source_device_is', $properties );
		$this->assertArrayHasKey( 'channel_is', $properties );
		$this->assertArrayHasKey( 'customer_country_is', $properties );
		$this->assertArrayHasKey( 'risk_level_is', $properties );
		$this->assertArrayHasKey( 'store_currency_is', $properties );
		$this->assertArrayHasKey( 'customer_currency_is', $properties );
		$this->assertSame( 'array', $properties['search']['type'] );
		$this->assertSame( 'string', $properties['search']['items']['type'] );
		$this->assertSame( 'string', $properties['orderby']['type'] );
		$this->assertSame( 'string', $properties['order']['type'] );
		$directions = $properties['order']['enum'];
		sort( $directions, SORT_STRING );
		$this->assertSame( [ 'asc', 'desc' ], $directions );
		$this->assertArrayHasKey( 'deposit_id', $properties );
	}

	public function test_execute_defaults_page_and_per_page_when_input_is_empty(): void {
		$fixture = [
			'data'        => [ [ 'id' => 'txn_1' ], [ 'id' => 'txn_2' ] ],
			'total_count' => 53,
		];
		$filter  = function ( $result, $server, $request ) use ( $fixture ) {
			if ( $request->get_route() === '/wc/v3/payments/transactions' ) {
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
			$result = GetTransactions::execute( [] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertIsArray( $result );
		$this->assertArrayHasKey( 'transactions', $result );
		$this->assertSame( [ [ 'id' => 'txn_1' ], [ 'id' => 'txn_2' ] ], $result['transactions'] );
		$this->assertSame( 1, $result['page'] );
		$this->assertSame( 25, $result['per_page'] );
		// total_pages = ceil(53 / 25) = 3.
		$this->assertSame( 3, $result['total_pages'] );
	}

	public function test_execute_uses_provided_pagination(): void {
		$fixture = [
			'data'        => [ [ 'id' => 'txn_x' ] ],
			'total_count' => 100,
		];
		$filter  = function ( $result, $server, $request ) use ( $fixture ) {
			if ( $request->get_route() === '/wc/v3/payments/transactions' ) {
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
			$result = GetTransactions::execute(
				[
					'page'     => 4,
					'per_page' => 10,
				]
			);
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
		}

		$this->assertIsArray( $result );
		$this->assertSame( [ [ 'id' => 'txn_x' ] ], $result['transactions'] );
		$this->assertSame( 4, $result['page'] );
		$this->assertSame( 10, $result['per_page'] );
		// total_pages = ceil(100 / 10) = 10.
		$this->assertSame( 10, $result['total_pages'] );
	}

	public function test_execute_propagates_wp_error(): void {
		$filter = function ( $result, $server, $request ) {
			if ( $request->get_route() === '/wc/v3/payments/transactions' ) {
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
			$fixture_message = 'AbilitiesRegistrar delegation failed [GET /wc/v3/payments/transactions]: Intentional test failure (wcpay_test_error)';
			return 'woopayments-abilities' === ( $context['source'] ?? null ) && $fixture_message === $message ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_ability_log, 10, 3 );
		add_filter( 'rest_pre_dispatch', $filter, 10, 3 );

		try {
			$result = GetTransactions::execute( [] );
		} finally {
			remove_filter( 'rest_pre_dispatch', $filter, 10 );
			remove_filter( 'woocommerce_logger_log_message', $discard_ability_log );
		}

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'wcpay_test_error', $result->get_error_code() );
	}
}
