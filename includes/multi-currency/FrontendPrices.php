<?php
/**
 * WooCommerce Payments Multi-Currency Frontend Prices
 *
 * @package WooCommerce\Payments
 */

namespace WCPay\MultiCurrency;

use WC_Order;
use WC_Shipping_Method;
use WC_Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Class that applies Multi-Currency prices on the frontend.
 */
class FrontendPrices {
	/**
	 * Holds the WooCommerce version get_store_price_range() last logged a failure for, so it logs once per version.
	 */
	private const PRICE_RANGE_ERROR_LOGGED_TRANSIENT = 'wcpay_mc_price_range_error_logged';

	/**
	 * Compatibility instance.
	 *
	 * @var Compatibility
	 */
	protected $compatibility;

	/**
	 * Multi-Currency instance.
	 *
	 * @var MultiCurrency
	 */
	protected $multi_currency;

	/**
	 * The shipping method whose last cost formula we converted to the store currency, so that only its
	 * fees round to the store currency's decimals rather than the selected one's. Null when the last
	 * formula through our filter was left in the selected currency.
	 *
	 * @var WC_Shipping_Method|null
	 */
	private $shipping_method_with_converted_cost = null;

	/**
	 * The shipping method whose `[fee]` shortcode is rendering, or null outside one. The store-currency
	 * decimals and decimal separator apply only inside it, where WC_Shipping_Flat_Rate::fee() rounds and
	 * parses the fee.
	 *
	 * @var WC_Shipping_Method|null
	 */
	private $shipping_method_rendering_fee = null;

	/**
	 * The coupon WooCommerce is re-applying to an existing order, if any.
	 *
	 * @var \WC_Coupon|false|null
	 */
	protected $order_coupon;

	/**
	 * The currency of the order that coupon is being re-applied to.
	 *
	 * @var Currency|null
	 */
	protected $order_coupon_currency;

	/**
	 * Whether the coupon being re-applied holds a store-currency amount that still needs converting.
	 *
	 * @var bool
	 */
	protected $order_coupon_needs_conversion = false;

	/**
	 * Whether convert_price_filter_range() is asking WooCommerce for the range, whose lookup runs
	 * the same filter again.
	 *
	 * @var bool
	 */
	private $converting_price_range = false;

	/**
	 * The raw `$_GET` price params while swap_price_filter_get_params() has replaced them with store
	 * amounts, or null when no swap is active.
	 *
	 * @var array|null
	 */
	private $original_price_filter_get_params = null;

	/**
	 * The query swap_price_filter_get_params() swapped `$_GET` for, so only its own restore puts it back, or
	 * null when no swap is active.
	 *
	 * @var \WP_Query|null
	 */
	private $price_filter_get_params_query = null;

	/**
	 * What get_highest_added_tax_factor() found, kept for the rest of the request, or null before its first call.
	 *
	 * @var float|null
	 */
	private $highest_added_tax_factor = null;

	/**
	 * The classic price filter widget's lowest end, as WooCommerce gave it (`store`) and as converted
	 * (`converted`), from the minimum filter until the maximum filter that follows it reads it; null otherwise.
	 *
	 * @var array|null
	 */
	private $price_filter_widget_min = null;

	/**
	 * Constructor.
	 *
	 * @param MultiCurrency $multi_currency The MultiCurrency instance.
	 * @param Compatibility $compatibility The Compatibility instance.
	 */
	public function __construct( MultiCurrency $multi_currency, Compatibility $compatibility ) {
		$this->multi_currency = $multi_currency;
		$this->compatibility  = $compatibility;
	}

	/**
	 * Initializes this class' WP hooks.
	 *
	 * @return void
	 */
	public function init_hooks() {
		if ( defined( 'DOING_CRON' ) || Utils::is_admin_request() || Utils::is_admin_api_request() ) {
			return;
		}

		// Simple product price hooks.
		add_filter( 'woocommerce_product_get_price', [ $this, 'get_product_price_string' ], 99, 2 );
		add_filter( 'woocommerce_product_get_regular_price', [ $this, 'get_product_price_string' ], 99, 2 );
		add_filter( 'woocommerce_product_get_sale_price', [ $this, 'get_product_price_string' ], 99, 2 );

		// Variation price hooks.
		add_filter( 'woocommerce_product_variation_get_price', [ $this, 'get_product_price_string' ], 99, 2 );
		add_filter( 'woocommerce_product_variation_get_regular_price', [ $this, 'get_product_price_string' ], 99, 2 );
		add_filter( 'woocommerce_product_variation_get_sale_price', [ $this, 'get_product_price_string' ], 99, 2 );

		// Variation price range hooks.
		add_filter( 'woocommerce_variation_prices', [ $this, 'get_variation_price_range' ], 99 );
		add_filter( 'woocommerce_get_variation_prices_hash', [ $this, 'add_exchange_rate_to_variation_prices_hash' ], 99 );

		// Shipping methods hooks.
		add_filter( 'woocommerce_shipping_zone_shipping_methods', [ $this, 'convert_free_shipping_method_min_amount' ], 99 );
		add_filter( 'woocommerce_evaluate_shipping_cost_args', [ $this, 'convert_shipping_cost_args_to_store_currency' ], 99, 3 );
		add_filter( 'wc_get_price_decimals', [ $this, 'use_store_currency_decimals_during_shipping_fee' ], 990 );
		add_filter( 'wc_get_price_decimal_separator', [ $this, 'use_store_decimal_separator_during_shipping_fee' ], 990 );
		add_filter( 'shortcode_atts_fee', [ $this, 'start_shipping_fee_rendering' ] );
		add_filter( 'do_shortcode_tag', [ $this, 'end_shipping_fee_rendering' ], PHP_INT_MIN, 2 );
		// PHP_INT_MIN so it runs before plugins that set item prices on the same action.
		add_action( 'woocommerce_before_calculate_totals', [ $this, 'reset_shipping_fee_rendering' ], PHP_INT_MIN );
		add_filter( 'woocommerce_shipping_method_add_rate_args', [ $this, 'convert_shipping_method_rate_cost' ], 99, 2 );
		// PHP_INT_MAX so the marker is stamped last and survives a plugin that rebuilds the packages array on this filter.
		add_filter( 'woocommerce_cart_shipping_packages', [ $this, 'add_currency_to_shipping_packages' ], PHP_INT_MAX );

		// Coupon hooks.
		add_filter( 'woocommerce_coupon_get_amount', [ $this, 'get_coupon_amount' ], 99, 2 );
		add_filter( 'woocommerce_coupon_get_minimum_amount', [ $this, 'get_coupon_min_max_amount' ], 99, 2 );
		add_filter( 'woocommerce_coupon_get_maximum_amount', [ $this, 'get_coupon_min_max_amount' ], 99, 2 );
		add_filter( 'woocommerce_order_recalculate_coupons_coupon_object', [ $this, 'set_order_coupon' ], 99, 4 );

		// Order hooks.
		add_filter( 'woocommerce_new_order', [ $this, 'add_order_meta' ], 99, 2 );

		// Price Filter Hooks.
		add_filter( 'rest_post_dispatch', [ $this, 'maybe_modify_price_ranges_rest_response' ], 10, 3 );
		add_action( 'pre_get_posts', [ $this, 'convert_main_query_price_filter_vars' ] );
		// 20 so WooCommerce has copied the collection's own price params into the query at 10.
		add_filter( 'query_loop_block_query_vars', [ $this, 'convert_collection_price_filter_query_vars' ], 20, 3 );
		// WC_Query adds the shop page's price clause from $_GET at 10; 9 and 11 bracket it.
		add_filter( 'posts_clauses', [ $this, 'swap_price_filter_get_params' ], 9, 2 );
		add_filter( 'posts_clauses', [ $this, 'restore_price_filter_get_params' ], 11, 2 );
		// 1000 so a plugin that answers the range itself, such as a search service, has answered first.
		add_filter( 'woocommerce_pre_product_filter_data', [ $this, 'convert_price_filter_range' ], 1000, 4 );
		add_filter( 'woocommerce_price_filter_widget_min_amount', [ $this, 'convert_price_filter_widget_min_amount' ] );
		add_filter( 'woocommerce_price_filter_widget_max_amount', [ $this, 'convert_price_filter_widget_max_amount' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'localize_price_filter_widget_currency' ] );
	}

	/**
	 * Modifies the price range query parameters when the selected currency is not the same as the store currency.
	 *
	 * This method converts the '_price' parameters based on the selected currency.
	 *
	 * @deprecated 11.4.0 No longer hooked: the main query's price filter vars are converted once, by
	 *             convert_main_query_price_filter_vars(). Hooking this as well would convert them twice.
	 *
	 * @param array     $query The current query variables.
	 * @param \WP_Block $_unused_block The current block instance.
	 * @param int       $_unused_page  The current page number.
	 *
	 * @return array The modified query variables.
	 */
	public function maybe_modify_price_ranges_query_var( $query, $_unused_block, $_unused_page ) {
		wc_deprecated_function( __METHOD__, '11.4.0', 'FrontendPrices::convert_main_query_price_filter_vars' );

		if ( 'product' !== $query['post_type'] ) {
			return $query;
		}

		if ( empty( $query['meta_query'] ) || ! is_array( $query['meta_query'] ) ) {
			return $query;
		}

		$store_currency    = $this->multi_currency->get_default_currency()->get_code();
		$selected_currency = $this->multi_currency->get_selected_currency()->get_code();

		// If currencies are the same, no need to convert prices in the query.
		if ( $store_currency === $selected_currency ) {
			return $query;
		}

		// Traverse and modify the meta_query array.
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query['meta_query'] = $this->convert_meta_query_price_filters( $query['meta_query'], $store_currency, $selected_currency );

		return $query;
	}

	/**
	 * Recursively traverses and modifies the meta_query array to adjust '_price' values
	 * from the 'from_currency' to the 'target_currency'.
	 *
	 * @param array  $meta_query       The meta_query array to traverse.
	 * @param string $from_currency   The from currency code.
	 * @param string $target_currency The target currency code.
	 * @param int    $depth           The current depth of the recursion.
	 *
	 * @return array The modified meta_query array.
	 */
	private function convert_meta_query_price_filters( $meta_query, $from_currency, $target_currency, $depth = 0 ) {
		// Prevent infinite recursion in a malformed meta_query.
		if ( $depth > 4 ) {
			return $meta_query;
		}

		foreach ( $meta_query as &$mq ) {
			// If the current element is a nested meta_query with a relation.
			if ( isset( $mq['relation'] ) && is_array( $mq ) ) {
				// Recursively modify the nested meta_query.
				if ( isset( $mq['relation'] ) ) {
					// Extract the relation and the nested queries.
					$relation = $mq['relation'];

					$modified_nested = $this->convert_meta_query_price_filters( $mq, $from_currency, $target_currency, $depth + 1 );

					// Reconstruct the meta_query with the modified nested queries.
					$mq = array_merge( [ 'relation' => $relation ], $modified_nested );
				}
			} elseif ( isset( $mq['key'] ) && '_price' === $mq['key'] && isset( $mq['value'] ) && is_numeric( $mq['value'] ) ) {
				$converted_price = $this->multi_currency->get_raw_conversion( $mq['value'], $from_currency, $target_currency );

				if ( is_numeric( $converted_price ) ) {
					// Apply floor or ceil based on the 'compare' operator.
					if ( isset( $mq['compare'] ) ) {
						if ( '<=' === $mq['compare'] ) {
							$mq['value'] = (string) ceil( $converted_price ); // max_price.
						} elseif ( '>=' === $mq['compare'] ) {
							$mq['value'] = (string) floor( $converted_price ); // min_price.
						}
					}
				}
			}
		}
		unset( $mq );

		return $meta_query;
	}

	/**
	 * Modify the products/collection-data REST API response to include converted price ranges.
	 *
	 * @param \WP_REST_Response $response The original REST response.
	 * @param \WP_REST_Server   $server   The REST server instance.
	 * @param \WP_REST_Request  $request  The REST request instance.
	 *
	 * @return \WP_REST_Response The modified REST response.
	 */
	public function maybe_modify_price_ranges_rest_response( $response, $server, $request ) {
		if ( '/wc/store/v1/products/collection-data' !== $request->get_route() ) {
			return $response;
		}

		$data = $response->get_data();

		if ( empty( $data['price_range'] ) || ! is_object( $data['price_range'] ) ) {
			return $response;
		}

		$store_currency    = $this->multi_currency->get_default_currency()->get_code();
		$selected_currency = $this->multi_currency->get_selected_currency()->get_code();

		if ( $store_currency === $selected_currency ) {
			return $response;
		}

		$price_fields = [ 'min_price', 'max_price' ];

		foreach ( $price_fields as $field ) {
			if ( property_exists( $data['price_range'], $field ) && is_numeric( $data['price_range']->$field ) ) {
				$converted_price = $this->multi_currency->get_price( $data['price_range']->$field, 'product' );

				if ( is_numeric( $converted_price ) ) {
					$data['price_range']->$field = (string) $converted_price;
				}
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Converts the main query's `min_price` and `max_price` vars from the selected currency to the store currency.
	 *
	 * Hooked to `pre_get_posts`. Price filter URLs hold the amounts the shopper typed, in the selected currency,
	 * while WooCommerce compares them with store-currency prices. Converting the main query's vars, once, covers
	 * every WooCommerce reader of them: Product Collection and Products (Beta) through get_query_var() on any
	 * version, the inherited Product Collection on a block theme's shop, and the Product Filters clauses.
	 *
	 * WordPress's own copy (`$wp->query_vars`, and `$wp->query_string` built from it) and `$_GET` keep the
	 * shopper's amounts, because WooCommerce copies them into URLs, such as the geolocation redirect.
	 *
	 * Converts from the query's original arguments, which WordPress never changes, and only while the query var
	 * still holds them. Another `get_posts()` on the same query then leaves the converted amounts alone rather than
	 * converting them twice.
	 *
	 * @param \WP_Query $query The query about to run.
	 *
	 * @return void
	 */
	public function convert_main_query_price_filter_vars( $query ) {
		if ( ! $query->is_main_query() ) {
			return;
		}

		$bounds = array_intersect_key(
			(array) $query->query,
			[
				'min_price' => true,
				'max_price' => true,
			]
		);
		foreach ( $this->convert_price_filter_query_vars( $bounds ) as $key => $value ) {
			// Only a bound the query still holds as the shopper typed it is converted, so a callback that changed or
			// removed it before this one keeps its change, in every currency.
			if ( $value !== $bounds[ $key ] && $query->get( $key ) === $bounds[ $key ] ) {
				$query->set( $key, $value );
			}
		}
	}

	/**
	 * Converts the `min_price` and `max_price` entries of a query vars array from the selected currency to the
	 * store currency. Other entries pass through.
	 *
	 * @param array $query_vars Query vars, or a copy of the price filter params.
	 *
	 * @return array The query vars, with the price bounds that are present in the store currency.
	 */
	public function convert_price_filter_query_vars( $query_vars ) {
		foreach ( [ 'min_price', 'max_price' ] as $key ) {
			if ( isset( $query_vars[ $key ] ) ) {
				$query_vars[ $key ] = $this->convert_price_filter_bound( $query_vars[ $key ], 'max_price' === $key );
			}
		}

		return $query_vars;
	}

	/**
	 * Converts a Product Collection's own price filter params from the selected currency to the store currency.
	 *
	 * Hooked to `query_loop_block_query_vars`. From WooCommerce 11.4, a collection that does not inherit the
	 * main query reads its price filter from its own `wcp-{id}-min_price` and `wcp-{id}-max_price` URL params,
	 * which the main query never holds. An inherited collection, and every collection on earlier versions,
	 * takes the amounts from the main query vars convert_main_query_price_filter_vars() already converted.
	 *
	 * @param array     $query The query vars WooCommerce built for the block.
	 * @param \WP_Block $block The block being rendered.
	 * @param int       $_unused_page The current page number.
	 *
	 * @return array The query vars, with the price bounds that are present in the store currency.
	 */
	public function convert_collection_price_filter_query_vars( $query, $block, $_unused_page ) {
		$collection_query = $block->context['query'] ?? [];

		if ( empty( $collection_query['isProductCollectionBlock'] ) || ! empty( $collection_query['inherit'] ) || ! $this->collection_reads_local_filter_params() ) {
			return $query;
		}

		return $this->convert_price_filter_query_vars( $query );
	}

	/**
	 * Puts store-currency price params in `$_GET` while WooCommerce builds the shop page's price clause.
	 *
	 * Hooked to `posts_clauses` at 9. WC_Query reads `min_price` and `max_price` straight from `$_GET` for the
	 * main product query, on the classic shop and product archives. The swap lasts only until
	 * restore_price_filter_get_params() at 11, because layered-nav links and the price filter widget copy
	 * `$_GET` into URLs, which must keep the shopper's amounts.
	 *
	 * @param array     $clauses  The query clauses, returned unchanged.
	 * @param \WP_Query $wp_query The query being built.
	 *
	 * @return array
	 */
	public function swap_price_filter_get_params( $clauses, $wp_query ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter values, as WooCommerce reads them.
		if ( null !== $this->original_price_filter_get_params || ! $wp_query->is_main_query() || 'product_query' !== $wp_query->get( 'wc_query' ) ) {
			return $clauses;
		}

		$original = array_intersect_key(
			$_GET,
			[
				'min_price' => true,
				'max_price' => true,
			]
		);
		if ( empty( $original ) ) {
			return $clauses;
		}

		$unslashed = wp_unslash( $original );
		$converted = $this->convert_price_filter_query_vars( $unslashed );
		if ( $converted === $unslashed ) {
			return $clauses;
		}

		$this->original_price_filter_get_params = $original;
		$this->price_filter_get_params_query    = $wp_query;
		foreach ( $converted as $key => $value ) {
			if ( $value !== $unslashed[ $key ] ) {
				$_GET[ $key ] = $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return $clauses;
	}

	/**
	 * Puts back the shopper's `$_GET` price params once WooCommerce has built its price clause.
	 *
	 * Hooked to `posts_clauses` at 11. Only the query that was swapped restores, so a query started from a
	 * `posts_clauses` callback at 10, before WooCommerce's, cannot put the shopper's amounts back early.
	 *
	 * @param array     $clauses  The query clauses, returned unchanged.
	 * @param \WP_Query $wp_query The query being built.
	 *
	 * @return array
	 */
	public function restore_price_filter_get_params( $clauses, $wp_query ) {
		if ( $wp_query !== $this->price_filter_get_params_query ) {
			return $clauses;
		}

		foreach ( $this->original_price_filter_get_params as $key => $value ) {
			$_GET[ $key ] = $value;
		}
		$this->original_price_filter_get_params = null;
		$this->price_filter_get_params_query    = null;

		return $clauses;
	}

	/**
	 * Whether a non-inherited Product Collection reads its own `wcp-{id}-` filter params, through
	 * WooCommerce's internal Params::get_filter_params() (WooCommerce 11.4+).
	 *
	 * Checks the version rather than the internal method, so a later rename in WooCommerce cannot turn the
	 * conversion off. 11.4.0-dev nightlies from before woocommerce/woocommerce#69888 (October 19–22, 2026)
	 * pass this check without reading these params, so they convert a collection's price filter twice; only
	 * those development builds are affected.
	 *
	 * @return bool
	 */
	protected function collection_reads_local_filter_params(): bool {
		// -dev so 11.4 pre-releases, which already read these params, count too.
		return defined( 'WC_VERSION' ) && version_compare( WC_VERSION, '11.4.0-dev', '>=' );
	}

	/**
	 * Converts one price filter bound from the selected currency to the store currency.
	 *
	 * Rounds to whole store-currency units, down for the minimum and up for the maximum, after widening each
	 * bound by how far a shown price can sit from its raw conversion (see MultiCurrency::get_adjusted_price()):
	 *
	 * - With a rounding step, shown prices are rounded up to it, so a product shown at the minimum can cost up
	 *   to one step less. Without one, they are rounded to the nearest minor unit, either way.
	 * - Charm pricing is added after rounding. A negative charm lowers shown prices, so a product shown at the
	 *   maximum can cost up to |charm| more; a positive one raises them, which widens the minimum instead.
	 * - When prices are entered without tax and shown with it, WooCommerce adds tax to the rounded price, so both
	 *   gaps grow by the tax rate, plus the tax's own rounding to the minor unit.
	 *
	 * The filter then keeps every product shown inside the shopper's range, and may include a few shown just
	 * outside it. One exception: with three or more tax rates, each rounded to the minor unit, a shown price can sit
	 * more than one minor unit from its raw value, so a product shown exactly at a bound can drop out. WooCommerce
	 * drops it in the store currency too.
	 *
	 * @param mixed $value  The bound, in the selected currency.
	 * @param bool  $is_max Whether the bound is the maximum.
	 *
	 * @return mixed The bound in the store currency as a string, or `$value` unchanged when it is not a
	 *               finite, non-negative number, the currencies match, or the conversion fails or overflows.
	 */
	private function convert_price_filter_bound( $value, bool $is_max ) {
		if ( ! is_numeric( $value ) || (float) $value < 0 || ! is_finite( (float) $value ) ) {
			return $value;
		}

		$store_currency    = $this->multi_currency->get_default_currency()->get_code();
		$selected          = $this->multi_currency->get_selected_currency();
		$selected_currency = $selected->get_code();

		if ( $store_currency === $selected_currency ) {
			return $value;
		}

		$rounding   = (float) $selected->get_rounding();
		$charm      = $selected->get_charm();
		$minor_unit = $selected->get_is_zero_decimal() ? 1.0 : 0.01;
		$tax_factor = $this->get_highest_added_tax_factor();
		// The tax WooCommerce adds is rounded to the minor unit too.
		$tax_rounding = $tax_factor > 1.0 ? $minor_unit : 0.0;
		$amount       = $is_max
			? (float) $value + ( ( $rounding > 0 ? 0.0 : $minor_unit ) + max( 0.0, -$charm ) ) * $tax_factor + $tax_rounding
			: max( 0.0, (float) $value - ( ( $rounding > 0 ? $rounding : $minor_unit ) + max( 0.0, $charm ) ) * $tax_factor - $tax_rounding );

		try {
			$converted = $this->multi_currency->get_raw_conversion( $amount, $store_currency, $selected_currency );
		} catch ( \Exception $e ) {
			return $value;
		}

		// A huge bound can overflow, and WooCommerce would read INF as 0.
		if ( ! is_finite( $converted ) ) {
			return $value;
		}

		// Not (string), which gives `1.0E+14` from 1e14 on, and WooCommerce reads that as 1.014.
		return sprintf( '%.0f', $is_max ? ceil( $converted ) : floor( $converted ) );
	}

	/**
	 * The most that adding tax multiplies a shown price by, when prices are entered without tax and shown with it.
	 *
	 * WooCommerce takes tax off a price filter bound at a rate that depends on the reader: the shop page uses the
	 * standard class at the customer's location, and the Product Filters clauses use each product's own class, at
	 * the store's base by default. So this is the highest rate of any tax class, at either location.
	 *
	 * Worked out once per request: every bound of every price filter needs it, and the tax settings and the
	 * customer's location do not change while a page builds its product queries.
	 *
	 * @return float The factor, or 1 when shown prices do not add tax.
	 */
	private function get_highest_added_tax_factor(): float {
		if ( null !== $this->highest_added_tax_factor ) {
			return $this->highest_added_tax_factor;
		}

		$factor = 1.0;
		if ( wc_tax_enabled() && ! wc_prices_include_tax() && 'incl' === get_option( 'woocommerce_tax_display_shop' ) ) {
			foreach ( array_merge( [ '' ], WC_Tax::get_tax_class_slugs() ) as $tax_class ) {
				foreach ( [ WC_Tax::get_rates( $tax_class ), WC_Tax::get_base_tax_rates( $tax_class ) ] as $rates ) {
					$factor = max( $factor, 1.0 + array_sum( WC_Tax::calc_tax( 1.0, $rates ) ) );
				}
			}
		}

		$this->highest_added_tax_factor = $factor;

		return $factor;
	}

	/**
	 * Converts the price range shown by the Product Filters price block to the selected currency.
	 *
	 * Hooked to `woocommerce_pre_product_filter_data` (WooCommerce 9.9+). WooCommerce caches the range
	 * without the currency in its key, so it is computed here, ahead of that cache, and only the copy
	 * returned to the block is converted; the cache keeps the store-currency range.
	 *
	 * Computing it runs this filter again, so callbacks below priority 1000 that declined (returned null) run
	 * a second time; one that answered is not asked again. Hooking earlier would let a later callback replace
	 * the converted range, and WooCommerce's `woocommerce_product_filter_data` runs before its cache is written
	 * and is skipped when the cache answers, so neither avoids the second run.
	 *
	 * @param array|null $pre         The range another callback answered, or null.
	 * @param string     $filter_type The filter type: price, stock, rating or attribute.
	 * @param array      $query_vars  The query the range is computed for.
	 * @param array      $_unused_extra Extra arguments for other filter types.
	 *
	 * @return array|null The range in the selected currency, or `$pre` unchanged.
	 */
	public function convert_price_filter_range( $pre, $filter_type, $query_vars, $_unused_extra ) {
		if ( 'price' !== $filter_type || $this->converting_price_range ) {
			return $pre;
		}

		if ( $this->multi_currency->get_default_currency()->get_code() === $this->multi_currency->get_selected_currency()->get_code() ) {
			return $pre;
		}

		$range = is_array( $pre ) ? $pre : $this->get_store_price_range( $query_vars );
		if ( ! is_array( $range ) ) {
			return $pre;
		}

		foreach ( [ 'min_price', 'max_price' ] as $key ) {
			if ( isset( $range[ $key ] ) && is_numeric( $range[ $key ] ) ) {
				$range[ $key ] = $this->multi_currency->get_price( $range[ $key ], 'product' );
			}
		}

		return $range;
	}

	/**
	 * Asks WooCommerce for the store-currency price range of a query, through its Product Filters data,
	 * which also fills WooCommerce's cache.
	 *
	 * @param array $query_vars The query the range is computed for.
	 *
	 * @return array|null The range, or null when WooCommerce could not provide it.
	 */
	private function get_store_price_range( $query_vars ) {
		// WooCommerce 9.9+. These classes are internal to WooCommerce and may change or go away.
		if ( ! class_exists( \Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider::class ) || ! class_exists( \Automattic\WooCommerce\Internal\ProductFilters\QueryClauses::class ) ) {
			return null;
		}

		$this->converting_price_range = true;
		try {
			$container = wc_get_container();
			return $container->get( \Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider::class )
				->with( $container->get( \Automattic\WooCommerce\Internal\ProductFilters\QueryClauses::class ) )
				->get_filtered_price( $query_vars );
		} catch ( \Throwable $e ) {
			// Most likely a changed internal API: leave the range to WooCommerce, unconverted. Every page with the
			// price block would fail the same way, so it is logged once per WooCommerce version. Another plugin's
			// filter callback runs inside this call too, so the log says where the error came from.
			$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : '';
			if ( get_transient( self::PRICE_RANGE_ERROR_LOGGED_TRANSIENT ) !== $wc_version ) {
				Logger::error(
					sprintf(
						'Could not get the Product Filters price range from WooCommerce %s, so it was not converted. %s in %s:%d: %s',
						$wc_version,
						get_class( $e ),
						$e->getFile(),
						$e->getLine(),
						$e->getMessage()
					)
				);
				set_transient( self::PRICE_RANGE_ERROR_LOGGED_TRANSIENT, $wc_version, WEEK_IN_SECONDS );
			}
			return null;
		} finally {
			$this->converting_price_range = false;
		}
	}

	/**
	 * Converts the lowest end of the classic "Filter Products by Price" widget's slider to the selected currency.
	 *
	 * Hooked to `woocommerce_price_filter_widget_min_amount`. The widget submits both slider ends, even one the
	 * shopper did not move, and the shop page reads them in the selected currency, so its range must be in that
	 * currency too.
	 *
	 * @param mixed $amount The store-currency minimum, already on the widget's step grid.
	 *
	 * @return mixed The minimum in the selected currency, floored to the step grid, or `$amount` unchanged.
	 */
	public function convert_price_filter_widget_min_amount( $amount ) {
		$converted                     = $this->convert_price_filter_widget_amount( $amount, false );
		$this->price_filter_widget_min = [
			'store'     => $amount,
			'converted' => $converted,
		];

		return $converted;
	}

	/**
	 * Converts the highest end of the classic "Filter Products by Price" widget's slider to the selected currency.
	 *
	 * Hooked to `woocommerce_price_filter_widget_max_amount`. See convert_price_filter_widget_min_amount().
	 *
	 * The widget hides itself when its two ends are identical. Snapped outwards separately, equal ends would come
	 * apart ($10 is £7.50 at 0.75, which snaps to 0 and 10), so the maximum then returns the converted minimum.
	 *
	 * @param mixed $amount The store-currency maximum, already on the widget's step grid.
	 *
	 * @return mixed The maximum in the selected currency, ceiled to the step grid, the converted minimum when the
	 *               store-currency ends were equal, or `$amount` unchanged.
	 */
	public function convert_price_filter_widget_max_amount( $amount ) {
		$min                           = $this->price_filter_widget_min;
		$this->price_filter_widget_min = null;

		if ( null !== $min && is_numeric( $amount ) && is_numeric( $min['store'] ) && (float) $amount === (float) $min['store'] ) {
			return $min['converted'];
		}

		return $this->convert_price_filter_widget_amount( $amount, true );
	}

	/**
	 * Gives the classic price filter widget's slider the selected currency's symbol and format.
	 *
	 * Hooked to `wp_enqueue_scripts`. The widget localizes `woocommerce_price_slider_params` when it is
	 * registered, on `widgets_init`, before Multi-Currency selects the shopper's currency, so the slider would
	 * label converted amounts with the store currency's symbol.
	 *
	 * Only the currency's keys are replaced, merged into the object by an inline script that WordPress prints after
	 * every localization of the handle. Localizing the object again would declare it anew, dropping keys a theme
	 * localized, such as the number of decimals.
	 *
	 * @return void
	 */
	public function localize_price_filter_widget_currency() {
		if ( ! wp_script_is( 'wc-price-slider', 'registered' ) || $this->multi_currency->get_default_currency()->get_code() === $this->multi_currency->get_selected_currency()->get_code() ) {
			return;
		}

		// The currency's values WC_Widget_Price_Filter::__construct() localizes, read now and decoded as
		// wp_localize_script() decodes them.
		$params = array_map(
			static fn( $value ) => html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' ),
			[
				'currency_format_symbol'       => get_woocommerce_currency_symbol(),
				'currency_format_decimal_sep'  => wc_get_price_decimal_separator(),
				'currency_format_thousand_sep' => wc_get_price_thousand_separator(),
				'currency_format'              => str_replace( [ '%1$s', '%2$s' ], [ '%s', '%v' ], get_woocommerce_price_format() ),
			]
		);

		wp_add_inline_script(
			'wc-price-slider',
			'window.woocommerce_price_slider_params = Object.assign( window.woocommerce_price_slider_params || {}, ' . wp_json_encode( $params ) . ' );',
			'before'
		);
	}

	/**
	 * Converts one end of the classic price filter widget's slider and puts it back on the widget's step grid.
	 *
	 * Converts as shown prices are, so the ends hold the cheapest and dearest displayed prices, then rounds
	 * outwards to the step: converting breaks the grid the widget snapped to ($70 is £52.50 at 0.75).
	 *
	 * When prices are entered without tax and shown with it, the widget has already added tax to its ends, but a
	 * shown price is converted and rounded first and taxed after, which can make it higher. So the tax comes off
	 * first and goes back on after converting, at the rates the widget used.
	 *
	 * @param mixed $amount The store-currency end.
	 * @param bool  $is_max Whether it is the highest end.
	 *
	 * @return mixed The end in the selected currency, or `$amount` unchanged when it is not a number or the
	 *               currencies match.
	 */
	private function convert_price_filter_widget_amount( $amount, bool $is_max ) {
		if ( ! is_numeric( $amount ) || $this->multi_currency->get_default_currency()->get_code() === $this->multi_currency->get_selected_currency()->get_code() ) {
			return $amount;
		}

		/** This filter is documented in WooCommerce's WC_Widget_Price_Filter::widget(). */
		$step      = max( (float) apply_filters( 'woocommerce_price_filter_widget_step', 10 ), 1 ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment
		$tax_rates = $this->get_price_filter_widget_tax_rates();
		if ( $tax_rates ) {
			$amount = (float) $amount - WC_Tax::get_tax_total( WC_Tax::calc_inclusive_tax( (float) $amount, $tax_rates ) );
		}
		$converted = $this->multi_currency->get_price( $amount, 'product' );
		if ( $tax_rates ) {
			$converted += WC_Tax::get_tax_total( WC_Tax::calc_exclusive_tax( (float) $converted, $tax_rates ) );
		}

		return $is_max ? ceil( $converted / $step ) * $step : floor( $converted / $step ) * $step;
	}

	/**
	 * The tax rates the classic price filter widget added to its ends: those of the standard class, or the one the
	 * `woocommerce_price_filter_widget_tax_class` filter picks, when prices are entered without tax and shown with it.
	 *
	 * @return array The rates, or an empty array when the widget added no tax.
	 */
	private function get_price_filter_widget_tax_rates(): array {
		if ( ! wc_tax_enabled() || wc_prices_include_tax() || 'incl' !== get_option( 'woocommerce_tax_display_shop' ) ) {
			return [];
		}

		/** This filter is documented in WooCommerce's WC_Widget_Price_Filter::widget(). */
		$tax_class = apply_filters( 'woocommerce_price_filter_widget_tax_class', '' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingSinceComment

		return WC_Tax::get_rates( $tax_class );
	}

	/**
	 * Returns the price for a product.
	 *
	 * @param mixed $price The product's price.
	 * @param mixed $product WC_Product or null.
	 *
	 * @return mixed The converted product's price.
	 */
	public function get_product_price( $price, $product = null ) {
		if ( ! $price || ! $this->compatibility->should_convert_product_price( $product ) ) {
			return $price;
		}

		return $this->multi_currency->get_price( $price, 'product' );
	}

	/**
	 * Returns the stringified price for a product.
	 *
	 * @param mixed $price The product's price.
	 * @param mixed $product WC_Product or null.
	 *
	 * @return string The converted product's price.
	 */
	public function get_product_price_string( $price, $product = null ): string {
		return (string) $this->get_product_price( $price, $product );
	}

	/**
	 * Returns the price range for a variation.
	 *
	 * @param array|mixed $variation_prices The variation's prices.
	 *
	 * @return array|mixed The converted variation's prices.
	 */
	public function get_variation_price_range( $variation_prices ) {
		if ( ! is_array( $variation_prices ) ) {
			return $variation_prices;
		}

		foreach ( $variation_prices as $price_type => $prices ) {
			if ( ! is_array( $prices ) ) {
				continue;
			}
			foreach ( $prices as $variation_id => $price ) {
				$variation_prices[ $price_type ][ $variation_id ] = $this->get_product_price_string( $price );
			}
		}

		return $variation_prices;
	}

	/**
	 * Add the exchange rate into account for the variation prices hash.
	 * This is used to recalculate the variation price range when the exchange
	 * rate changes, otherwise the old prices will be cached.
	 *
	 * @param array $prices_hash The variation prices hash.
	 *
	 * @return array The variation prices hash with the current exchange rate.
	 */
	public function add_exchange_rate_to_variation_prices_hash( $prices_hash ) {
		$prices_hash[] = $this->get_product_price( 1 );
		return $prices_hash;
	}

	/**
	 * Converts a flat-rate formula's `cost` back to the store currency before evaluation, so the
	 * cart-derived part (already in the selected currency) is not converted twice.
	 *
	 * @param array                   $args        The `qty`/`cost` the formula is evaluated with.
	 * @param string                  $_unused_sum The formula.
	 * @param WC_Shipping_Method|null $method      The shipping method evaluating the formula.
	 *
	 * @return array
	 */
	public function convert_shipping_cost_args_to_store_currency( $args, $_unused_sum, $method = null ) {
		$this->shipping_method_with_converted_cost = null;

		if ( empty( $args['cost'] ) ) {
			return $args;
		}

		if ( ! $this->compatibility->should_convert_shipping_amount( $method ) ) {
			return $args;
		}

		$selected_currency = $this->multi_currency->get_selected_currency();

		if ( $this->multi_currency->get_default_currency()->get_code() === $selected_currency->get_code() ) {
			return $args;
		}

		$selected_rate = $selected_currency->get_rate();

		if ( 0 >= $selected_rate ) {
			return $args;
		}

		// Reverses get_price(), which later converts the evaluated rate by multiplying it by the selected rate.
		$args['cost'] = (float) $args['cost'] / $selected_rate;

		// The formula now runs in the store currency, so its fees must round to the store currency's decimals.
		$this->shipping_method_with_converted_cost = $method;

		return $args;
	}

	/**
	 * Rounds a converted formula's fees to the store currency's decimals. WC_Shipping_Flat_Rate::fee()
	 * rounds to wc_get_price_decimals(), which we otherwise filter to the selected currency and would
	 * truncate the store-currency fee.
	 *
	 * @param int $decimals The decimals WooCommerce would use.
	 *
	 * @return int
	 */
	public function use_store_currency_decimals_during_shipping_fee( $decimals ): int {
		if ( null === $this->shipping_method_rendering_fee ) {
			return $decimals;
		}

		// A method that renders [fee] without our cost filter, such as one overriding evaluate_cost(), kept its cost in the selected currency.
		if ( $this->shipping_method_rendering_fee !== $this->shipping_method_with_converted_cost ) {
			return $decimals;
		}

		return absint( get_option( 'woocommerce_price_num_decimals', 2 ) );
	}

	/**
	 * Reads a `[fee]` shortcode's `percent`, `min_fee` and `max_fee` with the store's decimal separator.
	 * The merchant types them in the store's number format, and WC_Shipping_Flat_Rate::fee() (WC 11.3+)
	 * parses them with wc_get_price_decimal_separator(), which we otherwise switch to the selected currency.
	 *
	 * @param string $separator The decimal separator WooCommerce would use.
	 *
	 * @return string
	 */
	public function use_store_decimal_separator_during_shipping_fee( $separator ) {
		if ( null === $this->shipping_method_rendering_fee ) {
			return $separator;
		}

		if ( $this->multi_currency->get_default_currency()->get_code() === $this->multi_currency->get_selected_currency()->get_code() ) {
			return $separator;
		}

		// wc_get_price_decimal_separator() falls back to a dot when the option is empty.
		return (string) get_option( 'woocommerce_price_decimal_sep' );
	}

	/**
	 * Marks the start of a shipping method's `[fee]` shortcode. WC_Shipping_Flat_Rate::fee() reads its
	 * attributes with shortcode_atts() first, so this runs only once the fee is actually being worked out,
	 * never for a shortcode that another callback short-circuits.
	 *
	 * A fee() override that does not call shortcode_atts( ..., 'fee' ) keeps the selected currency's
	 * format. One that throws keeps the store's format on until another `[fee]` shortcode finishes or the
	 * next cart calculation starts (see reset_shipping_fee_rendering()).
	 *
	 * @param array $atts The `[fee]` attributes, returned unchanged.
	 *
	 * @return array
	 */
	public function start_shipping_fee_rendering( $atts ) {
		global $shortcode_tags;

		$callback = $shortcode_tags['fee'] ?? null;

		if ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof WC_Shipping_Method ) {
			$this->shipping_method_rendering_fee = $callback[0];
		}

		return $atts;
	}

	/**
	 * Marks the end of a shipping method's `[fee]` shortcode.
	 *
	 * @param string $output The shortcode output, returned unchanged.
	 * @param string $tag    The shortcode tag.
	 *
	 * @return string
	 */
	public function end_shipping_fee_rendering( $output, $tag ) {
		if ( 'fee' === $tag ) {
			$this->shipping_method_rendering_fee = null;
		}

		return $output;
	}

	/**
	 * Clears the `[fee]` state before a cart calculation. A fee() override that throws skips the end of its
	 * shortcode, and if its caller catches the exception, the store currency's decimals would otherwise stay
	 * on while the item totals are taken.
	 *
	 * @return void
	 */
	public function reset_shipping_fee_rendering() {
		$this->shipping_method_rendering_fee       = null;
		$this->shipping_method_with_converted_cost = null;
	}

	/**
	 * Returns the shipping add rate args with cost converted.
	 *
	 * @param array              $args   Shipping rate args.
	 * @param WC_Shipping_Method $method The shipping method adding the rate.
	 *
	 * @return array Shipping rate args with converted cost.
	 */
	public function convert_shipping_method_rate_cost( $args, $method ) {
		if ( isset( $args['cost'] ) && $this->compatibility->should_convert_shipping_amount( $method ) ) {
			/**
			 * We need to keep the `cost` structure intact when applying
			 * multi-currency conversions, because downstream it is important
			 * for WooCommerce to keep the taxes flow consistent.
			 */
			if ( is_array( $args['cost'] ) ) {
				$args['cost'] = array_map(
					function ( $cost ) {
						return $this->multi_currency->get_price( $cost, 'shipping' );
					},
					$args['cost']
				);
			} else {
				$args['cost'] = $this->multi_currency->get_price( $args['cost'], 'shipping' );
			}
		}

		return $args;
	}

	/**
	 * Returns the amount for a coupon.
	 *
	 * @param mixed  $amount The coupon's amount.
	 * @param object $coupon The coupon object.
	 *
	 * @return mixed The converted coupon's amount.
	 */
	public function get_coupon_amount( $amount, $coupon ) {
		$percent_coupon_types = [ 'percent' ];

		if ( ! $amount
			|| $coupon->is_type( $percent_coupon_types )
			|| ! $this->compatibility->should_convert_coupon_amount( $coupon ) ) {
			return $amount;
		}

		// A coupon re-applied to an existing order is converted to the order's currency,
		// no matter which currency the shopper has selected since the order was placed.
		if ( $coupon === $this->order_coupon ) {
			// set_order_coupon() works out whether the amount is still in the store currency.
			return $this->order_coupon_needs_conversion
				? $this->multi_currency->get_price( $amount, 'coupon', $this->order_coupon_currency )
				: $amount;
		}

		return $this->multi_currency->get_price( $amount, 'coupon' );
	}

	/**
	 * Remembers the coupon WC_Abstract_Order::recalculate_coupons() is about to re-apply to an order,
	 * so that its amount is converted to the currency of the order instead of the selected currency.
	 *
	 * @param \WC_Coupon|false      $coupon       The coupon about to be re-applied.
	 * @param string                $_unused_code The coupon code.
	 * @param \WC_Order_Item_Coupon $coupon_item  The order's coupon line item.
	 * @param WC_Order              $order        The order the coupon is re-applied to.
	 *
	 * @return \WC_Coupon|false The unmodified coupon.
	 */
	public function set_order_coupon( $coupon, $_unused_code, $coupon_item, $order ) {
		// Runs on any frontend request except standard REST order writes, which already force the store currency:
		// the Store API pay-for-order route, and frontend calls such as `$order->apply_coupon()`.
		if ( WC()->is_rest_api_request() && ! Utils::is_store_api_request() && ! Utils::is_store_batch_request() ) {
			$this->order_coupon = null;
			return $coupon;
		}

		$this->order_coupon = $coupon;
		// The enabled currency carries the merchant's manual rate, as at checkout. The available one, which
		// only has the automatic rate, covers a currency the merchant disabled since checkout.
		$order_currency              = $order->get_currency();
		$this->order_coupon_currency = $this->multi_currency->get_enabled_currencies()[ $order_currency ]
			?? $this->multi_currency->get_available_currencies()[ $order_currency ]
			?? $this->multi_currency->get_default_currency();

		// Decide whether the amount read back for this coupon is in the store currency and so needs
		// converting. A live coupon's amount is the store-currency value. A deleted coupon is rebuilt by
		// recalculate_coupons() from the order line: `coupon_info` (WC >= 8.7) holds the amount already
		// converted at checkout, while legacy `coupon_data` holds the raw store-currency amount, which must
		// still be converted. A coupon rebuilt with no stored amount takes its value from the order line,
		// already in the order's currency, so it is left as is.
		// Known gap: WooCommerce's coupon data conversion tool (WC >= 8.7) rebuilt `coupon_info` from
		// `coupon_data` without Multi-Currency, so on those orders a deleted coupon's amount is still in the
		// store currency but is treated as converted.
		// Cast like WC_Abstract_Order::get_temporary_coupon(), which also accepts object-valued meta.
		$legacy_data                         = (array) $coupon_item->get_meta( 'coupon_data', true );
		$legacy_amount                       = (float) ( $legacy_data['amount'] ?? 0 );
		$has_coupon_info                     = (bool) $coupon_item->get_meta( 'coupon_info', true );
		$this->order_coupon_needs_conversion = $coupon instanceof \WC_Coupon && (
			! $coupon->get_virtual()
			|| ( ! $has_coupon_info && $legacy_amount > 0 )
		);

		return $coupon;
	}

	/**
	 * Returns the min or max amount for a coupon.
	 *
	 * @param mixed  $amount The coupon's min or max amount.
	 * @param object $coupon The coupon object.
	 *
	 * @return mixed The converted coupon's min or max amount.
	 */
	public function get_coupon_min_max_amount( $amount, $coupon = null ) {
		if ( ! $amount || ! $this->compatibility->should_convert_coupon_min_max_amount( $coupon ) ) {
			return $amount;
		}

		// Coupon mix/max prices are treated as products to avoid inconsistencies with charm pricing
		// making a coupon invalid when the coupon min/max amount is the same as the product's price.
		return $this->multi_currency->get_price( $amount, 'product' );
	}

	/**
	 * Adds the selected currency to each shipping package so WooCommerce's package hash changes on a
	 * currency switch and cached shipping rates are rebuilt. WC's hash omits the currency, and the rate
	 * is converted once at build time, so without this the stale rate is reused.
	 *
	 * @param mixed $packages The shipping packages (may be a non-array if a prior filter misbehaved).
	 *
	 * @return mixed The packages, with the selected currency marker added to each non-empty array package unless the
	 *               store currency is selected.
	 */
	public function add_currency_to_shipping_packages( $packages ) {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}

		$currency = $this->multi_currency->get_selected_currency();

		// Store-currency packages stay unmarked so they hash the same as where this filter doesn't run, and the two don't
		// invalidate each other's cached rates.
		if ( $currency->get_code() === $this->multi_currency->get_default_currency()->get_code() ) {
			return $packages;
		}

		$marker = implode(
			':',
			[
				$currency->get_code(),
				$currency->get_rate(),
				$currency->get_rounding(),
				$currency->get_charm(),
				$this->multi_currency->get_apply_charm_only_to_products() ? '1' : '0',
			]
		);

		foreach ( array_keys( $packages ) as $key ) {
			if ( is_array( $packages[ $key ] ) && ! empty( $packages[ $key ] ) ) {
				$packages[ $key ]['wcpay_multi_currency'] = $marker;
			}
		}

		return $packages;
	}

	/**
	 * Converts the min_amount of free shipping methods.
	 *
	 * @param array $methods The shipping methods.
	 */
	public function convert_free_shipping_method_min_amount( $methods ) {
		foreach ( $methods as $method ) {
			// Free shipping min amount is treated as products to avoid inconsistencies with charm pricing
			// making a method invalid when its min amount is the same as the product's price.
			if ( 'free_shipping' === $method->id && ! empty( $method->min_amount ) ) {
				$method->min_amount = $this->multi_currency->get_price( $method->min_amount, 'product' );
			}
		}

		return $methods;
	}

	/**
	 * Adds the exchange rate and default currency to the order's meta if prices have been converted.
	 *
	 * @param int      $order_id The order ID.
	 * @param WC_Order $order    The order object.
	 */
	public function add_order_meta( $order_id, $order ) {
		$default_currency = $this->multi_currency->get_default_currency();

		// Do not add exchange rate if order was made in the store's default currency.
		if ( $default_currency->get_code() === $order->get_currency() ) {
			return;
		}

		// A third-party currency switcher sets the order currency through the `woocommerce_currency`
		// filter, without the shopper selecting it in Multi-Currency. Multi-Currency did not convert
		// that order, and a rate recorded for it would make Analytics convert the order on top of the
		// switcher's own conversion. Orders given an explicit currency, such as through the REST API,
		// are left as they were.
		$order_currency = $order->get_currency();
		if (
			$this->multi_currency->get_selected_currency()->get_code() !== $order_currency
			&& get_woocommerce_currency() === $order_currency
		) {
			return;
		}

		$exchange_rate = $this->multi_currency->get_price( 1, 'exchange_rate' );

		$order->update_meta_data( '_wcpay_multi_currency_order_exchange_rate', $exchange_rate );
		$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', $default_currency->get_code() );
		$order->save_meta_data();
	}
}
