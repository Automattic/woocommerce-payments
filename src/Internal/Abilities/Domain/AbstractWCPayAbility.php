<?php
/**
 * Abstract base class for WooPayments ability definitions.
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\Internal\Abilities\Domain;

use WCPay\Core\Server\Request\Request_Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Shared helpers for WooPayments ability definitions.
 *
 * @internal Plugin-internal base for classes in this Domain namespace.
 */
abstract class AbstractWCPayAbility {

	/**
	 * Whether the dates that the ability filters by are calendar days in UTC, as those of payouts, and not times in the life of the store.
	 */
	protected const HAS_CALENDAR_DAYS = false;

	/**
	 * Build a paginated collection-output schema.
	 *
	 * @param string $collection_key Property key naming the array of items
	 *                               (e.g. `transactions`, `disputes`, `authorizations`).
	 * @param array  $item_schema    JSON schema describing a single item in
	 *                               the collection.
	 * @return array
	 */
	protected static function get_collection_output_schema( string $collection_key, array $item_schema ): array {
		return [
			'type'                 => 'object',
			'properties'           => [
				$collection_key => [
					'type'        => 'array',
					'description' => sprintf(
						/* translators: %s: Collection key, such as transactions or disputes. */
						__( 'Returned %s for the current page.', 'woocommerce-payments' ),
						$collection_key
					),
					'items'       => $item_schema,
				],
				'total_pages'   => [
					'type'        => 'integer',
					'description' => __( 'Total number of result pages available for the current query.', 'woocommerce-payments' ),
				],
				'page'          => [
					'type'        => 'integer',
					'description' => __( 'Current result page.', 'woocommerce-payments' ),
				],
				'per_page'      => [
					'type'        => 'integer',
					'description' => __( 'Maximum number of items requested per page.', 'woocommerce-payments' ),
				],
			],
			'additionalProperties' => false,
		];
	}

	/**
	 * Build the standard pagination input properties for inclusion in an
	 * ability's `input_schema['properties']` array.
	 *
	 * @param int $default_per_page Default page size when caller omits `per_page`.
	 * @param int $max_per_page     Hard cap on page size.
	 * @return array
	 */
	protected static function get_pagination_input_properties( int $default_per_page = 25, int $max_per_page = 100 ): array {
		return [
			'page'     => [
				'type'        => 'integer',
				'minimum'     => 1,
				'default'     => 1,
				'description' => __( 'Page number to return (1-indexed).', 'woocommerce-payments' ),
			],
			'per_page' => [
				'type'        => 'integer',
				'minimum'     => 1,
				'maximum'     => $max_per_page,
				'default'     => $default_per_page,
				'description' => __( 'Maximum number of items per page.', 'woocommerce-payments' ),
			],
		];
	}

	/**
	 * Build the date filter input properties for inclusion in an ability's
	 * `input_schema['properties']` array. `read_date_filters()` reads them.
	 *
	 * @return array
	 */
	protected static function get_date_filter_properties(): array {
		$day     = static::HAS_CALENDAR_DAYS
			? __( 'A day (YYYY-MM-DD) counts whole and is a calendar day in UTC, as the date of a payout is.', 'woocommerce-payments' )
			: __( 'A day (YYYY-MM-DD) counts whole and is a day in the store\'s timezone.', 'woocommerce-payments' );
		$formats = ' ' . $day . ' ' . __( 'A date with a time (YYYY-MM-DD HH:MM:SS, or ISO 8601 with seconds, such as 2026-12-27T10:00:00+02:00) is in UTC unless it names an offset.', 'woocommerce-payments' );

		return [
			'date_before'  => [
				'type'        => 'string',
				'description' => __( 'Upper bound, included.', 'woocommerce-payments' ) . $formats,
			],
			'date_after'   => [
				'type'        => 'string',
				'description' => __( 'Lower bound, included.', 'woocommerce-payments' ) . $formats,
			],
			'date_between' => [
				'type'        => 'array',
				'items'       => [ 'type' => 'string' ],
				'description' => __( 'Two-element range [start, end], both included.', 'woocommerce-payments' ) . $formats,
			],
		];
	}

	/**
	 * Write the date filters as the REST routes take them, `Y-m-d H:i:s` in UTC.
	 *
	 * Without this, a day is refused or counts as its midnight, which leaves out the last day.
	 *
	 * @param mixed $input Input of the ability.
	 * @return array
	 */
	protected static function read_date_filters( $input ): array {
		$input = is_array( $input ) ? $input : [];

		if ( isset( $input['date_after'] ) ) {
			$input['date_after'] = self::read_date( $input['date_after'], false );
		}

		if ( isset( $input['date_before'] ) ) {
			$input['date_before'] = self::read_date( $input['date_before'], true );
		}

		if ( isset( $input['date_between'] ) && is_array( $input['date_between'] ) && 2 === count( $input['date_between'] ) ) {
			[ $start, $end ] = array_values( $input['date_between'] );
			$range           = [ self::read_date( $start, false ), self::read_date( $end, true ) ];

			// The server takes a range the wrong way round, but its days have to be completed in their order.
			$input['date_between'] = $range[0] <= $range[1] ? $range : [ self::read_date( $end, false ), self::read_date( $start, true ) ];
		}

		return $input;
	}

	/**
	 * Write a bound of a date filter as `Y-m-d H:i:s` in UTC. What has none of the documented forms is returned unchanged.
	 *
	 * @param mixed $date           Date as the caller wrote it.
	 * @param bool  $is_upper_bound Whether a day counts to its last second, and not from its first.
	 * @return mixed
	 */
	private static function read_date( $date, bool $is_upper_bound ) {
		if (
			! is_string( $date )
			|| ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})(.+)?\z/', $date, $parts )
			|| ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
		) {
			return $date;
		}

		if ( isset( $parts[4] ) ) {
			return rest_get_date_with_gmt( $date, true )[1] ?? $date;
		}

		$bound = $date . ( $is_upper_bound ? ' 23:59:59' : ' 00:00:00' );
		if ( static::HAS_CALENDAR_DAYS ) {
			return $bound;
		}

		try {
			return Request_Utils::format_transaction_date_by_timezone( $bound, 'UTC', $is_upper_bound );
		} catch ( \Exception $e ) {
			// December 31, 9999, the end of an open range, has no next day to reckon with.
			return $bound;
		}
	}

	/**
	 * Compute total_pages from a total count + per_page.
	 *
	 * @param int $total    Total result count.
	 * @param int $per_page Page size in effect.
	 * @return int
	 */
	protected static function compute_total_pages( int $total, int $per_page ): int {
		if ( $total <= 0 || $per_page <= 0 ) {
			return 0;
		}
		return (int) ceil( $total / $per_page );
	}

	/**
	 * Set `total_count` to the length of the whole list, from which `wrap_paginated_response()` takes the number of pages.
	 *
	 * Most list routes send no total, and the one for payouts counts only the rows of the page. A page that is not full
	 * shows where the list ends. Only the others cost a second request.
	 *
	 * @param array|\WP_Error $response      Response of the list route.
	 * @param string          $summary_route Route that counts the same list.
	 * @param array           $input         Input of the ability, with `page` and `per_page`.
	 * @return array|\WP_Error The response with its total, or the error of either route.
	 */
	protected static function add_total_count( $response, string $summary_route, array $input ) {
		if ( is_wp_error( $response ) || ! is_array( $response['data'] ?? null ) ) {
			return $response;
		}

		$rows = count( $response['data'] );
		$seen = $rows > 0 ? ( $input['page'] - 1 ) * $input['per_page'] + $rows : 0;
		if ( $rows < $input['per_page'] && ( $rows > 0 || 1 === $input['page'] ) ) {
			$response['total_count'] = $seen;
			return $response;
		}

		$summary = \WCPay\Internal\Abilities\AbilitiesRegistrar::delegate_to_rest_controller( 'GET', $summary_route, $input );
		if ( is_wp_error( $summary ) ) {
			return $summary;
		}
		if ( ! isset( $summary['count'] ) ) {
			return new \WP_Error( 'wcpay_missing_total', __( 'The number of pages is not known. Try again.', 'woocommerce-payments' ) );
		}

		// A row can leave the list between the two requests.
		$response['total_count'] = max( $seen, (int) $summary['count'] );
		return $response;
	}

	/**
	 * Make the totals of a summary belong to the currency beside them, or null when there are several currencies.
	 *
	 * The server names one currency, also when the rows are in another one or in several. `totals_by_currency` has the
	 * totals of the currencies that the rows are in.
	 *
	 * @param array|\WP_Error $summary Response of a summary route.
	 * @return array|\WP_Error
	 */
	protected static function match_totals_to_currency( $summary ) {
		if ( is_wp_error( $summary ) || empty( $summary['totals_by_currency'] ) ) {
			return $summary;
		}

		$by_currency = $summary['totals_by_currency'];
		$totals      = reset( $by_currency );
		if ( 1 === count( $by_currency ) ) {
			return array_merge( $summary, $totals, [ 'currency' => key( $by_currency ) ] );
		}

		// Only the number of rows can be added up over currencies.
		return array_merge(
			$summary,
			array_fill_keys( array_keys( $totals ), null ),
			[
				'count'    => $summary['count'],
				'currency' => null,
				'note'     => __( 'There is no single total because the amounts are in several currencies. The totals of each currency are in totals_by_currency.', 'woocommerce-payments' ),
			]
		);
	}

	/**
	 * Wrap a controller's raw list response in the WC 10.9 paginated envelope.
	 *
	 * The WCPay REST controllers return either:
	 *  (a) a flat list `[ item, item, ... ]` (older controllers), or
	 *  (b) `{ data: [ item, ... ], total_count: N }` (modern controllers
	 *      using the `Paginated` request class, whose total comes from
	 *      `add_total_count()`).
	 *
	 * This helper normalizes both shapes into:
	 *   `{ <collection_key>: [...], total_pages, page, per_page }`.
	 *
	 * If the response is a `WP_Error`, return it unchanged so callers can
	 * propagate the failure.
	 *
	 * @param mixed  $response       Controller response (array, list, or WP_Error).
	 * @param string $collection_key Key to use for the items array in the envelope.
	 * @param int    $page           Page number in effect for this request.
	 * @param int    $per_page       Page size in effect for this request.
	 * @return array|\WP_Error
	 */
	protected static function wrap_paginated_response( $response, string $collection_key, int $page, int $per_page ) {
		if ( $response instanceof \WP_Error ) {
			return $response;
		}

		if ( ! is_array( $response ) ) {
			return [
				$collection_key => [],
				'total_pages'   => 0,
				'page'          => $page,
				'per_page'      => $per_page,
			];
		}

		// Modern shape: `{ data: [...], total_count: N }`.
		if ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
			$items = $response['data'];
			$total = isset( $response['total_count'] ) ? (int) $response['total_count'] : count( $items );
		} elseif ( self::is_flat_list( $response ) ) {
			// Flat list shape.
			$items = $response;
			$total = count( $items );
		} else {
			// Associative payload — leave the body in the envelope under the
			// collection key (the caller's controller response shape didn't
			// match either expected pattern).
			$items = [ $response ];
			$total = 1;
		}

		return [
			$collection_key => $items,
			'total_pages'   => self::compute_total_pages( $total, $per_page ),
			'page'          => $page,
			'per_page'      => $per_page,
		];
	}

	/**
	 * PHP 7.4-compatible check for a numerically-indexed (list-shaped) array.
	 *
	 * @param array $value Array to check.
	 * @return bool
	 */
	private static function is_flat_list( array $value ): bool {
		if ( [] === $value ) {
			return true;
		}
		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}
}
