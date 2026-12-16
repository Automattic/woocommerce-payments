<?php
/**
 * Class WCPay_Multi_Currency_Frontend_Prices_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;

/**
 * WCPay\MultiCurrency\FrontendPrices unit tests.
 */
class WCPay_Multi_Currency_Frontend_Prices_Tests extends WCPAY_UnitTestCase {
	/**
	 * Mock WCPay\MultiCurrency\Compatibility.
	 *
	 * @var WCPay\MultiCurrency\Compatibility|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_compatibility;

	/**
	 * Mock WCPay\MultiCurrency\MultiCurrency.
	 *
	 * @var WCPay\MultiCurrency\MultiCurrency|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_multi_currency;

	/**
	 * WCPay\MultiCurrency\FrontendPrices instance.
	 *
	 * @var WCPay\MultiCurrency\FrontendPrices
	 */
	private $frontend_prices;

	/**
	 * WC_Payments_Localization_Service.
	 *
	 * @var WC_Payments_Localization_Service
	 */
	private $localization_service;

	/**
	 * A `woocommerce_currency` filter standing in for the currency WooCommerce reports.
	 *
	 * @var callable|null
	 */
	private $reported_currency_filter;

	/**
	 * $_GET as it was before the test.
	 *
	 * @var array
	 */
	private $original_get;

	/**
	 * The main query as it was before the test.
	 *
	 * @var WP_Query|null
	 */
	private $original_main_query;

	/**
	 * Slugs of the tax classes a test created.
	 *
	 * @var string[]
	 */
	private $created_tax_classes = [];

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->original_get        = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->original_main_query = $GLOBALS['wp_the_query'] ?? null;

		$this->mock_compatibility   = $this->createMock( WCPay\MultiCurrency\Compatibility::class );
		$this->mock_multi_currency  = $this->createMock( WCPay\MultiCurrency\MultiCurrency::class );
		$this->localization_service = WC_Payments::get_localization_service();

		$this->frontend_prices = new WCPay\MultiCurrency\FrontendPrices( $this->mock_multi_currency, $this->mock_compatibility );
		$this->frontend_prices->init_hooks();
	}

	public function tear_down() {
		remove_all_filters( 'wc_tax_enabled' );
		remove_all_filters( 'woocommerce_find_rates' );
		remove_all_filters( 'woocommerce_get_tax_location' );
		foreach ( $this->created_tax_classes as $tax_class ) {
			WC_Tax::delete_tax_class_by( 'slug', $tax_class );
		}
		if ( $this->reported_currency_filter ) {
			remove_filter( 'woocommerce_currency', $this->reported_currency_filter, 5 );
		}
		WC()->session->cleanup_sessions();
		$_GET = $this->original_get;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the main query a test replaced.
		$GLOBALS['wp_the_query'] = $this->original_main_query;

		parent::tear_down();
	}

	/**
	 * @dataProvider woocommerce_filter_provider
	 */
	public function test_registers_woocommerce_filter( $filter, $function_name ) {
		$this->assertGreaterThan(
			98,
			has_filter( $filter, [ $this->frontend_prices, $function_name ] ),
			"Filter '$filter' was not registered with '$function_name' with a priority higher than 98"
		);
	}

	public function woocommerce_filter_provider() {
		return [
			[ 'woocommerce_product_get_price', 'get_product_price_string' ],
			[ 'woocommerce_product_get_regular_price', 'get_product_price_string' ],
			[ 'woocommerce_product_get_sale_price', 'get_product_price_string' ],
			[ 'woocommerce_product_variation_get_price', 'get_product_price_string' ],
			[ 'woocommerce_product_variation_get_regular_price', 'get_product_price_string' ],
			[ 'woocommerce_product_variation_get_sale_price', 'get_product_price_string' ],
			[ 'woocommerce_variation_prices', 'get_variation_price_range' ],
			[ 'woocommerce_get_variation_prices_hash', 'add_exchange_rate_to_variation_prices_hash' ],
			[ 'woocommerce_shipping_method_add_rate_args', 'convert_shipping_method_rate_cost' ],
			[ 'woocommerce_evaluate_shipping_cost_args', 'convert_shipping_cost_args_to_store_currency' ],
			[ 'wc_get_price_decimals', 'use_store_currency_decimals_during_shipping_fee' ],
			[ 'wc_get_price_decimal_separator', 'use_store_decimal_separator_during_shipping_fee' ],
			[ 'woocommerce_shipping_zone_shipping_methods', 'convert_free_shipping_method_min_amount' ],
			[ 'woocommerce_coupon_get_amount', 'get_coupon_amount' ],
			[ 'woocommerce_coupon_get_minimum_amount', 'get_coupon_min_max_amount' ],
			[ 'woocommerce_coupon_get_maximum_amount', 'get_coupon_min_max_amount' ],
			[ 'woocommerce_order_recalculate_coupons_coupon_object', 'set_order_coupon' ],
			[ 'woocommerce_new_order', 'add_order_meta' ],
		];
	}

	/**
	 * The fee window opens once fee() reads its attributes, closes before other callbacks see the shortcode
	 * output, and is cleared before each cart calculation.
	 */
	public function test_registers_shipping_fee_rendering_filters() {
		$this->assertSame( 10, has_filter( 'shortcode_atts_fee', [ $this->frontend_prices, 'start_shipping_fee_rendering' ] ) );
		$this->assertSame( PHP_INT_MIN, has_filter( 'do_shortcode_tag', [ $this->frontend_prices, 'end_shipping_fee_rendering' ] ) );
		$this->assertSame( PHP_INT_MIN, has_action( 'woocommerce_before_calculate_totals', [ $this->frontend_prices, 'reset_shipping_fee_rendering' ] ) );
	}

	/**
	 * @dataProvider charm_only_to_products_provider
	 */
	public function test_add_currency_to_shipping_packages_adds_marker_to_each_package( $charm_only_to_products, $expected_marker ) {
		$currency = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::EURO, 0.9 );
		$currency->set_rounding( '0.25' );
		$currency->set_charm( -0.01 );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $currency );
		$this->mock_multi_currency->method( 'get_apply_charm_only_to_products' )->willReturn( $charm_only_to_products );

		$packages = [
			0 => [ 'contents' => [ 'a' ] ],
			1 => [ 'contents' => [ 'b' ] ],
		];

		$result = $this->frontend_prices->add_currency_to_shipping_packages( $packages );

		// Marker is a ':'-delimited signature: code, rate, rounding, charm, charm-only flag.
		$this->assertSame( $expected_marker, $result[0]['wcpay_multi_currency'] );
		$this->assertSame( $expected_marker, $result[1]['wcpay_multi_currency'] );
		// Existing package data is preserved.
		$this->assertSame( [ 'a' ], $result[0]['contents'] );
	}

	public function charm_only_to_products_provider() {
		return [
			'charm applies to products only' => [ true, 'EUR:0.9:0.25:-0.01:1' ],
			'charm applies to shipping too'  => [ false, 'EUR:0.9:0.25:-0.01:0' ],
		];
	}

	public function test_add_currency_to_shipping_packages_skips_non_array_and_empty_packages() {
		$currency = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::EURO, 0.9 );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $currency );
		$this->mock_multi_currency->method( 'get_apply_charm_only_to_products' )->willReturn( true );

		// A non-array passed on by an earlier filter is returned untouched.
		$this->assertSame( 'not-an-array', $this->frontend_prices->add_currency_to_shipping_packages( 'not-an-array' ) );

		// A non-array package entry is skipped; array entries still get the marker.
		$result = $this->frontend_prices->add_currency_to_shipping_packages(
			[
				0 => [ 'contents' => [ 'a' ] ],
				1 => 'skip-me',
			]
		);
		$this->assertArrayHasKey( 'wcpay_multi_currency', $result[0] );
		$this->assertSame( 'skip-me', $result[1] );

		// An empty package stays empty, so WooCommerce still discards it instead of rating it.
		$this->assertSame( [ [] ], $this->frontend_prices->add_currency_to_shipping_packages( [ [] ] ) );
	}

	/**
	 * In the store currency the packages must hash the same as where Multi-Currency doesn't filter them. Otherwise each
	 * switch between those contexts throws away the cached shipping rates and asks a live-rate carrier again.
	 */
	public function test_add_currency_to_shipping_packages_leaves_store_currency_packages_unchanged() {
		$usd = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $usd );
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $usd );
		$packages = [ 0 => [ 'contents' => [ 'a' ] ] ];

		$this->assertSame( [ 0 => [ 'contents' => [ 'a' ] ] ], $this->frontend_prices->add_currency_to_shipping_packages( $packages ) );
	}

	public function test_add_currency_to_shipping_packages_runs_last() {
		$this->assertSame(
			PHP_INT_MAX,
			has_filter( 'woocommerce_cart_shipping_packages', [ $this->frontend_prices, 'add_currency_to_shipping_packages' ] )
		);
	}

	public function test_convert_free_shipping_method_min_amount() {
		// Add multiple shipping methods to the default zone.
		$default_zone = \WC_Shipping_Zones::get_zone( 0 );
		$default_zone->add_shipping_method( 'flat_rate' );
		$free_shipping_id     = $default_zone->add_shipping_method( 'free_shipping' );
		$free_shipping_method = \WC_Shipping_Zones::get_shipping_method( $free_shipping_id );
		$this->assertNotNull( $free_shipping_method );

		// Set a min_amount to be converted.
		$free_shipping_method->instance_settings['min_amount'] = 10.0;
		update_option(
			$free_shipping_method->get_instance_option_key(),
			$free_shipping_method->instance_settings,
			'yes'
		);

		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_price' )
			->with( 10.0, 'product' )
			->willReturn( 25.0 );

		// The filter should be registered when the zone's shipping methods are retrieved.
		$methods = $default_zone->get_shipping_methods();

		$this->assertCount( 2, $methods );

		$test_gateway = $methods[ $free_shipping_id ];
		$this->assertInstanceOf( \WC_Shipping_Free_Shipping::class, $test_gateway );
		$this->assertEquals( 25.0, $test_gateway->min_amount );

		// Make sure it doesn't change the gateway's settings directly.
		$this->assertEquals( 10.0, $test_gateway->instance_settings['min_amount'] );
	}

	public function test_get_product_price_returns_empty_price() {
		$this->assertSame( '', $this->frontend_prices->get_product_price( '' ) );
	}

	public function test_get_product_price_converts_prices() {
		$mock_product = new WC_Product( 0 );
		$this->mock_compatibility
			->method( 'should_convert_product_price' )
			->with( $mock_product )
			->willReturn( true );
		$this->mock_multi_currency->method( 'get_price' )->with( 10.0, 'product' )->willReturn( 25.0 );
		$this->assertSame( 25.0, $this->frontend_prices->get_product_price( 10.0, $mock_product ) );
	}

	public function test_get_product_price_skips_conversion_on_compatibility() {
		$mock_product = new WC_Product( 0 );
		$this->mock_compatibility
			->method( 'should_convert_product_price' )
			->with( $mock_product )
			->willReturn( false );
		$this->assertSame( 10.0, $this->frontend_prices->get_product_price( 10.0, $mock_product ) );
	}

	public function test_get_variation_price_range_converts_non_empty_prices() {
		$this->mock_compatibility->method( 'should_convert_product_price' )->willReturn( true );
		$this->mock_multi_currency
			->method( 'get_price' )
			->withConsecutive( [ 10.0, 'product' ], [ 12.0, 'product' ], [ 6.0, 'product' ], [ 8.0, 'product' ] )
			->willReturnOnConsecutiveCalls( 25.0, 30.0, 15.0, 20.0 );

		$base_variation_prices = [
			'price'      => [
				1 => '10.0',
				2 => '12.0',
			],
			'sale_price' => [
				1 => '6.0',
				2 => '8.0',
			],
		];

		$this->assertSame(
			[
				'price'      => [
					1 => '25',
					2 => '30',
				],
				'sale_price' => [
					1 => '15',
					2 => '20',
				],
			],
			$this->frontend_prices->get_variation_price_range( $base_variation_prices )
		);
	}

	public function test_get_variation_price_range_skips_empty_prices() {
		$base_variation_prices = [
			'sale_price' => [
				1 => '',
				2 => '',
			],
		];

		$this->assertSame(
			[
				'sale_price' => [
					1 => '',
					2 => '',
				],
			],
			$this->frontend_prices->get_variation_price_range( $base_variation_prices )
		);
	}

	public function test_exchange_rate_is_added_to_prices_hash() {
		$this->mock_compatibility->method( 'should_convert_product_price' )->willReturn( true );
		$this->mock_multi_currency->method( 'get_price' )->with( 1.0, 'product' )->willReturn( 2.5 );

		$this->assertSame(
			[ 'existing_item', 2.5 ],
			$this->frontend_prices->add_exchange_rate_to_variation_prices_hash( [ 'existing_item' ] )
		);
	}

	public function test_convert_shipping_method_rate_cost_for_string_cost() {
		$this->mock_compatibility->method( 'should_convert_shipping_amount' )->willReturn( true );
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_price' )
			->with( '10' )
			->willReturn( 25.0 );

		add_filter( 'wc_tax_enabled', '__return_true' );
		add_filter(
			'woocommerce_find_rates',
			function () {
				return [
					1 =>
					[
						'rate'     => 10.0,
						'label'    => 'Tax',
						'shipping' => 'yes',
						'compound' => 'no',
					],
				];
			},
			50,
			2
		);

		WC()->session->init();
		WC()->customer->set_location( 'US', 'CA' );

		$shipping_method             = new \WC_Shipping_Flat_Rate();
		$shipping_method->tax_status = 'taxable';
		$shipping_method->add_rate(
			[
				'cost'  => '10',
				'id'    => 1,
				'label' => 'label',
			]
		);
		$shipping_rate = $shipping_method->rates[1];

		// Cost gets converted and taxes properly calculated based on it.
		$this->assertSame( '25.00', $shipping_rate->cost );
		$this->assertSame( 2.5, $shipping_rate->taxes[1] );
	}

	public function test_convert_shipping_method_rate_cost_for_array_cost() {
		$this->mock_compatibility->method( 'should_convert_shipping_amount' )->willReturn( true );
		$matcher = $this->exactly( 2 );
		$this->mock_multi_currency
			->expects( $matcher )
			->method( 'get_price' )
			->willReturnCallback(
				function ( $price ) use ( $matcher ) {
					switch ( $matcher->getInvocationCount() ) {
						case 1:
							$this->assertEquals( 10.0, $price );
							break;
						case 2:
							$this->assertEquals( 1.0, $price );
							break;
					}
					return $price;
				}
			);

		add_filter( 'wc_tax_enabled', '__return_true' );
		add_filter(
			'woocommerce_find_rates',
			function () {
				return [
					1 =>
						[
							'rate'     => 10.0,
							'label'    => 'Tax',
							'shipping' => 'yes',
							'compound' => 'no',
						],
				];
			},
			50,
			2
		);

		WC()->session->init();
		WC()->customer->set_location( 'US', 'CA' );

		$shipping_method             = new \WC_Shipping_Flat_Rate();
		$shipping_method->tax_status = 'taxable';
		$shipping_method->add_rate(
			[
				'cost'  => [ '10', '1' ],
				'id'    => 1,
				'label' => 'label',
			]
		);
		$shipping_rate = $shipping_method->rates[1];

		// Cost gets converted and taxes properly calculated based on it.
		$this->assertSame( '11.00', $shipping_rate->cost );
		$this->assertSame( 1.1, $shipping_rate->taxes[1] );
	}

	public function test_convert_shipping_method_rate_cost_skips_conversion_on_compatibility() {
		$shipping_method = new \WC_Shipping_Flat_Rate();
		$this->mock_compatibility
			->method( 'should_convert_shipping_amount' )
			->with( $shipping_method )
			->willReturn( false );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_price' );

		$args = $this->frontend_prices->convert_shipping_method_rate_cost( [ 'cost' => '10' ], $shipping_method );

		$this->assertSame( '10', $args['cost'] );
	}

	public function test_convert_shipping_cost_args_converts_cost_to_store_currency() {
		$this->mock_compatibility->method( 'should_convert_shipping_amount' )->willReturn( true );
		$this->use_selected_currency( Currency_Code::POUND_STERLING, 0.8 );
		$method = $this->fee_reading_method();

		$args = $this->frontend_prices->convert_shipping_cost_args_to_store_currency( [ 'cost' => '10' ], '[cost]', $method );

		$this->assertSame( 12.5, $args['cost'] );
		$this->assertSame( [ 2 ], $this->decimals_seen_by_shipping_fee_shortcode( '[fee]', $method ) );
		// Outside the shortcode, the selected currency's decimals still apply.
		$this->assertSame( 0, wc_get_price_decimals() );
	}

	public function test_convert_shipping_cost_args_skips_conversion_on_compatibility() {
		$shipping_method = $this->fee_reading_method();
		$this->mock_compatibility
			->method( 'should_convert_shipping_amount' )
			->with( $shipping_method )
			->willReturn( false );
		$this->use_selected_currency( Currency_Code::POUND_STERLING, 0.8 );

		$args = $this->frontend_prices->convert_shipping_cost_args_to_store_currency( [ 'cost' => '10' ], '10', $shipping_method );

		$this->assertSame( '10', $args['cost'] );
		// An opted-out method keeps the selected currency's decimals.
		$this->assertSame( [ 0 ], $this->decimals_seen_by_shipping_fee_shortcode( '[fee]', $shipping_method ) );
	}

	public function test_convert_shipping_cost_args_skips_conversion_in_store_currency() {
		$this->mock_compatibility->method( 'should_convert_shipping_amount' )->willReturn( true );
		$this->use_selected_currency( Currency_Code::UNITED_STATES_DOLLAR, 1.0 );
		$method = $this->fee_reading_method();

		$args = $this->frontend_prices->convert_shipping_cost_args_to_store_currency( [ 'cost' => '10' ], '10', $method );

		$this->assertSame( '10', $args['cost'] );
		$this->assertSame( [ 0 ], $this->decimals_seen_by_shipping_fee_shortcode( '[fee]', $method ) );
	}

	public function test_convert_shipping_cost_args_skips_conversion_for_non_positive_rate() {
		$this->mock_compatibility->method( 'should_convert_shipping_amount' )->willReturn( true );
		$this->use_selected_currency( Currency_Code::POUND_STERLING, 0.0 );
		$method = $this->fee_reading_method();

		$args = $this->frontend_prices->convert_shipping_cost_args_to_store_currency( [ 'cost' => '10' ], '10', $method );

		$this->assertSame( '10', $args['cost'] );
		$this->assertSame( [ 0 ], $this->decimals_seen_by_shipping_fee_shortcode( '[fee]', $method ) );
	}

	public function test_a_later_non_converting_evaluation_resets_store_currency_decimals() {
		$this->mock_compatibility->method( 'should_convert_shipping_amount' )->willReturnOnConsecutiveCalls( true, false );
		$this->use_selected_currency( Currency_Code::POUND_STERLING, 0.8 );
		$method = $this->fee_reading_method();

		$this->frontend_prices->convert_shipping_cost_args_to_store_currency( [ 'cost' => '10' ], '[fee]', $method );
		$this->frontend_prices->convert_shipping_cost_args_to_store_currency( [ 'cost' => '10' ], '[fee]', $method );

		$this->assertSame( [ 0 ], $this->decimals_seen_by_shipping_fee_shortcode( '[fee]', $method ) );
	}

	public function test_fee_shortcode_not_registered_by_a_shipping_method_keeps_selected_currency_format() {
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$this->use_selected_currency( Currency_Code::POUND_STERLING, 0.8 );

		$seen = [];
		add_shortcode(
			'fee',
			function ( $atts ) use ( &$seen ) {
				shortcode_atts( [], $atts, 'fee' );
				$seen[] = wc_get_price_decimal_separator();
				return '';
			}
		);
		do_shortcode( '[fee]' );
		remove_shortcode( 'fee' );

		$this->assertSame( [ '.' ], $seen );
	}

	public function test_fee_shortcode_reads_store_decimal_separator_in_selected_currency() {
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$this->use_selected_currency( Currency_Code::POUND_STERLING, 0.8 );

		// No cost conversion is needed: the merchant types the fee in the store's format either way.
		$this->assertSame( [ ',' ], $this->values_seen_by_shipping_fee_shortcode( '[fee percent="2,5"]', 'wc_get_price_decimal_separator' ) );
		$this->assertSame( '.', wc_get_price_decimal_separator() );
	}

	public function test_fee_shortcode_keeps_decimal_separator_in_store_currency() {
		update_option( 'woocommerce_price_decimal_sep', ',' );
		$this->use_selected_currency( Currency_Code::UNITED_STATES_DOLLAR, 1.0 );

		$this->assertSame( [ '.' ], $this->values_seen_by_shipping_fee_shortcode( '[fee percent="2,5"]', 'wc_get_price_decimal_separator' ) );
	}

	/**
	 * Selects a currency on the mocked MultiCurrency, against a USD store, and stands in for the
	 * selected currency's zero decimals and dot separator that FrontendCurrencies would otherwise report.
	 *
	 * @param string $code The selected currency code.
	 * @param float  $rate Its rate against USD.
	 */
	private function use_selected_currency( string $code, float $rate ) {
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR ) );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new WCPay\MultiCurrency\Currency( $this->localization_service, $code, $rate ) );
		add_filter(
			'wc_get_price_decimals',
			function () {
				return 0;
			},
			900
		);
		add_filter(
			'wc_get_price_decimal_separator',
			function () {
				return '.';
			},
			900
		);
	}

	/**
	 * Renders a formula's `[fee]` shortcodes the way WC_Shipping_Flat_Rate::evaluate_cost() does, and
	 * returns the decimals each shortcode saw.
	 *
	 * @param string                      $formula The formula to render.
	 * @param \WC_Shipping_Flat_Rate|null $method  A method from fee_reading_method(), such as the one whose
	 *                                             cost was converted. A new one when omitted.
	 *
	 * @return int[]
	 */
	private function decimals_seen_by_shipping_fee_shortcode( string $formula, $method = null ): array {
		return $this->values_seen_by_shipping_fee_shortcode( $formula, 'wc_get_price_decimals', $method );
	}

	/**
	 * Renders a formula's `[fee]` shortcodes the way WC_Shipping_Flat_Rate::evaluate_cost() does, and
	 * returns what the given reader returned inside each shortcode.
	 *
	 * @param string                      $formula The formula to render.
	 * @param callable                    $read    Reads the value, such as wc_get_price_decimals.
	 * @param \WC_Shipping_Flat_Rate|null $method  A method from fee_reading_method(). A new one when omitted.
	 *
	 * @return array
	 */
	private function values_seen_by_shipping_fee_shortcode( string $formula, callable $read, $method = null ): array {
		$method       = $method ?? $this->fee_reading_method();
		$method->read = $read;
		$method->seen = [];

		add_shortcode( 'fee', [ $method, 'fee' ] );
		do_shortcode( $formula );
		remove_shortcode( 'fee' );

		return $method->seen;
	}

	/**
	 * A flat rate whose fee() records what its reader returns inside the shortcode.
	 *
	 * @return \WC_Shipping_Flat_Rate
	 */
	private function fee_reading_method() {
		return new class() extends \WC_Shipping_Flat_Rate {
			/**
			 * @var callable
			 */
			public $read = 'wc_get_price_decimals';

			/**
			 * @var array
			 */
			public $seen = [];

			public function fee( $atts ) {
				// Like WC_Shipping_Flat_Rate::fee(), read the attributes before anything else.
				shortcode_atts( [], $atts, 'fee' );
				$this->seen[] = ( $this->read )();
				return '';
			}
		};
	}

	public function test_get_coupon_amount_returns_empty_amount() {
		$this->assertSame( '', $this->frontend_prices->get_coupon_amount( '', null ) );
	}

	public function test_get_coupon_amount_returns_percent_coupon_amount() {
		$percent_coupon = new WC_Coupon();
		$percent_coupon->set_discount_type( 'percent' );

		$this->assertSame( '10', $this->frontend_prices->get_coupon_amount( '10', $percent_coupon ) );
	}

	public function test_get_coupon_amount_skips_conversion_on_compatibility() {
		$coupon = new WC_Coupon();
		$this->mock_compatibility
			->method( 'should_convert_coupon_amount' )
			->with( $coupon )
			->willReturn( false );
		$this->assertSame( '10', $this->frontend_prices->get_coupon_amount( '10', $coupon ) );
	}

	public function test_get_coupon_amount_converts_fixed_cart_amount() {
		$this->mock_multi_currency->method( 'get_price' )->with( 10.0, 'coupon' )->willReturn( 25.0 );

		$fixed_cart_coupon = new WC_Coupon();
		$fixed_cart_coupon->set_discount_type( 'fixed_cart' );

		$this->mock_compatibility
			->method( 'should_convert_coupon_amount' )
			->with( $fixed_cart_coupon )
			->willReturn( true );

		$this->assertSame( 25.0, $this->frontend_prices->get_coupon_amount( '10', $fixed_cart_coupon ) );
	}

	/**
	 * @dataProvider order_coupon_currency_provider
	 */
	public function test_get_coupon_amount_converts_coupon_reapplied_to_order_to_the_order_currency( $order_currency, $expected_currency ) {
		$currencies = [
			'USD' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ),
			'JPY' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'JPY', 150 ),
			'EUR' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'EUR', 0.9 ),
		];
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $currencies['USD'] );
		$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn( $currencies );
		// EUR is supported but disabled, as when the merchant turns a currency off after checkout.
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn(
			[
				'USD' => $currencies['USD'],
				'JPY' => $currencies['JPY'],
			]
		);
		$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );

		$coupon = new WC_Coupon();
		$coupon->set_discount_type( 'fixed_cart' );

		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_price' )
			->with( '10', 'coupon', $this->identicalTo( $currencies[ $expected_currency ] ) )
			->willReturn( 25.0 );

		$this->assertSame( $coupon, $this->frontend_prices->set_order_coupon( $coupon, 'code', new WC_Order_Item_Coupon(), $order ) );
		$this->assertSame( 25.0, $this->frontend_prices->get_coupon_amount( '10', $coupon ) );
	}

	public function order_coupon_currency_provider() {
		return [
			'store currency'       => [ 'USD', 'USD' ],
			'enabled currency'     => [ 'JPY', 'JPY' ],
			'disabled currency'    => [ 'EUR', 'EUR' ],
			'unsupported currency' => [ 'BTC', 'USD' ],
		];
	}

	/**
	 * The enabled currency carries the merchant's manual rate, while the available one only has the
	 * automatic rate. A coupon re-applied to an order must convert at the rate the shopper paid with.
	 */
	public function test_get_coupon_amount_converts_coupon_reapplied_to_order_with_the_manual_rate() {
		$usd            = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$automatic_eur  = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::EURO, 0.88 );
		$manual_eur     = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::EURO, 0.9 );
		$coupon_amount  = '1.37';
		$order_currency = Currency_Code::EURO;

		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $usd );
		$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn(
			[
				'USD' => $usd,
				'EUR' => $automatic_eur,
			]
		);
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn(
			[
				'USD' => $usd,
				'EUR' => $manual_eur,
			]
		);
		$this->mock_multi_currency->method( 'get_price' )->willReturnCallback(
			function ( $price, $type, $currency = null ) {
				return round( (float) $price * $currency->get_rate(), 2 );
			}
		);
		$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );

		$coupon = new WC_Coupon();
		$coupon->set_discount_type( 'fixed_cart' );

		$this->frontend_prices->set_order_coupon( $coupon, 'code', new WC_Order_Item_Coupon(), $order );

		// 1.37 USD at the manual 0.9 is 1.23 EUR; the automatic 0.88 would give 1.21 EUR.
		$this->assertSame( 1.23, $this->frontend_prices->get_coupon_amount( $coupon_amount, $coupon ) );
	}

	public function test_get_coupon_amount_does_not_convert_coupon_rebuilt_from_the_order() {
		$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn( [ 'JPY' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'JPY', 150 ) ] );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_price' );
		$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'JPY' );

		// A coupon that no longer exists is rebuilt from the order's coupon line and flagged as virtual.
		$coupon = new WC_Coupon();
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_virtual( true );

		$this->frontend_prices->set_order_coupon( $coupon, 'code', new WC_Order_Item_Coupon(), $order );

		$this->assertSame( '1500', $this->frontend_prices->get_coupon_amount( '1500', $coupon ) );
	}

	/**
	 * @dataProvider legacy_coupon_data_provider
	 */
	public function test_legacy_virtual_coupon_is_converted_to_the_order_currency( $coupon_data ) {
		$usd = new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' );
		$jpy = new WCPay\MultiCurrency\Currency( $this->localization_service, 'JPY', 150 );

		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $usd );
		$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn(
			[
				'USD' => $usd,
				'JPY' => $jpy,
			]
		);
		$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );
		$this->mock_multi_currency->method( 'get_price' )->willReturnCallback(
			function ( $price ) {
				return (float) $price * 150;
			}
		);

		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'JPY' );

		// A coupon whose post was deleted, rebuilt from the legacy `coupon_data` line meta, whose amount
		// is the raw store-currency value and so must still be converted to the order's currency.
		$coupon = new WC_Coupon();
		$coupon->set_code( 'legacy5' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 5 );
		$coupon->set_virtual( true );

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'legacy5' );
		$coupon_item->add_meta_data( 'coupon_data', $coupon_data );

		$this->frontend_prices->set_order_coupon( $coupon, 'legacy5', $coupon_item, $order );

		// The 5 USD coupon was worth 750 JPY on this order, so the rebuild must convert it.
		$this->assertSame( 750.0, $this->frontend_prices->get_coupon_amount( '5', $coupon ) );
	}

	public function legacy_coupon_data_provider() {
		$coupon_data = [
			'id'            => 0,
			'code'          => 'legacy5',
			'discount_type' => 'fixed_cart',
			'amount'        => 5,
		];

		return [
			'array'  => [ $coupon_data ],
			'object' => [ (object) $coupon_data ],
		];
	}

	public function test_get_coupon_amount_converts_other_coupons_to_the_selected_currency() {
		$usd = new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' );
		$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn( [ 'USD' => $usd ] );
		$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

		$this->frontend_prices->set_order_coupon( new WC_Coupon(), 'code', new WC_Order_Item_Coupon(), WC_Helper_Order::create_order() );

		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_price' )
			->with( '10', 'coupon', null )
			->willReturn( 25.0 );

		$this->assertSame( 25.0, $this->frontend_prices->get_coupon_amount( '10', new WC_Coupon() ) );
	}

	public function test_set_order_coupon_leaves_non_store_api_rest_requests_to_the_selected_currency() {
		$original_uri           = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders';

		try {
			$usd = new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' );
			$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn( [ 'USD' => $usd ] );
			$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

			$coupon = new WC_Coupon();
			$coupon->set_discount_type( 'fixed_cart' );

			// Standard REST order write: keeps the selected-currency path (currency omitted), not the order currency.
			$this->frontend_prices->set_order_coupon( $coupon, 'code', new WC_Order_Item_Coupon(), WC_Helper_Order::create_order() );

			$this->mock_multi_currency
				->expects( $this->once() )
				->method( 'get_price' )
				->with( '10', 'coupon', null )
				->willReturn( 25.0 );

			$this->assertSame( 25.0, $this->frontend_prices->get_coupon_amount( '10', $coupon ) );
		} finally {
			if ( null === $original_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $original_uri;
			}
		}
	}

	public function test_set_order_coupon_still_converts_store_api_requests_to_the_order_currency() {
		$original_uri           = $_SERVER['REQUEST_URI'] ?? null;
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout/1';

		try {
			$currencies = [
				'USD' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ),
				'JPY' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'JPY', 150 ),
			];
			$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $currencies['USD'] );
			$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn( $currencies );
			$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

			$order = WC_Helper_Order::create_order();
			$order->set_currency( 'JPY' );

			$coupon = new WC_Coupon();
			$coupon->set_discount_type( 'fixed_cart' );

			// Store API pay-for-order: still converted to the order's currency.
			$this->mock_multi_currency
				->expects( $this->once() )
				->method( 'get_price' )
				->with( '10', 'coupon', $this->identicalTo( $currencies['JPY'] ) )
				->willReturn( 25.0 );

			$this->assertSame( $coupon, $this->frontend_prices->set_order_coupon( $coupon, 'code', new WC_Order_Item_Coupon(), $order ) );
			$this->assertSame( 25.0, $this->frontend_prices->get_coupon_amount( '10', $coupon ) );
		} finally {
			if ( null === $original_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $original_uri;
			}
		}
	}

	public function test_recalculate_coupons_uses_the_order_currency_instead_of_the_selected_one() {
		$usd = new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' );
		$this->mock_multi_currency->method( 'get_available_currencies' )->willReturn( [ 'USD' => $usd ] );
		$this->mock_compatibility->method( 'should_convert_coupon_amount' )->willReturn( true );

		// JPY is selected, at 150 JPY for 1 USD: the selected-currency path (currency omitted) returns
		// 150x and the order-currency path (USD passed explicitly) returns 1x. Asserting a $5 discount
		// proves the order currency is used; a regression to the selected currency would yield $750. The
		// exact currency object passed to get_price is pinned in
		// test_get_coupon_amount_converts_coupon_reapplied_to_order_to_the_order_currency.
		$this->mock_multi_currency
			->method( 'get_price' )
			->willReturnCallback(
				function ( $price, $type, $currency = null ) use ( $usd ) {
					return (float) $price * ( $usd === $currency ? 1 : 150 );
				}
			);

		$coupon = new WC_Coupon();
		$coupon->set_code( 'take5' );
		$coupon->set_discount_type( 'fixed_cart' );
		$coupon->set_amount( 5 );
		$coupon->save();

		$coupon_item = new WC_Order_Item_Coupon();
		$coupon_item->set_code( 'take5' );

		// A USD order for 4 products at 10 USD, plus 10 USD of shipping.
		$order = WC_Helper_Order::create_order();
		$order->add_item( $coupon_item );
		$order->recalculate_coupons();

		$this->assertSame( 'USD', $order->get_currency() );
		$this->assertEquals( 5, $order->get_discount_total() );
		$this->assertEquals( 45, $order->get_total() );
	}

	public function test_get_coupon_min_max_amount_returns_empty_amount() {
		$this->assertSame( '', $this->frontend_prices->get_coupon_min_max_amount( '' ) );
	}

	public function test_get_coupon_min_max_amount_skips_conversion_on_compatibility() {
		$coupon = new WC_Coupon();
		$this->mock_compatibility
			->method( 'should_convert_coupon_min_max_amount' )
			->with( $coupon )
			->willReturn( false );
		$this->assertSame( '5.0', $this->frontend_prices->get_coupon_min_max_amount( '5.0', $coupon ) );
	}

	public function test_get_coupon_min_max_amount_converts_amount_as_product() {
		$this->mock_multi_currency->method( 'get_price' )->with( 5.0, 'product' )->willReturn( 12.5 );

		$coupon = new WC_Coupon();
		$this->mock_compatibility
			->method( 'should_convert_coupon_min_max_amount' )
			->with( $coupon )
			->willReturn( true );

		$this->assertSame( 12.5, $this->frontend_prices->get_coupon_min_max_amount( '5.0', $coupon ) );
	}

	/**
	 * The coupon getters pass the coupon to the compatibility check through the registered filters.
	 *
	 * @dataProvider coupon_min_max_getter_provider
	 */
	public function test_coupon_min_max_getters_pass_coupon_to_compatibility( $setter, $getter ) {
		$coupon = new WC_Coupon();
		$coupon->$setter( 5 );

		// WC_Coupon reads the prop twice in the view context: once to check for an empty value, once to return it.
		$this->mock_compatibility
			->expects( $this->atLeastOnce() )
			->method( 'should_convert_coupon_min_max_amount' )
			->with( $coupon )
			->willReturn( false );
		$this->mock_multi_currency
			->expects( $this->never() )
			->method( 'get_price' );

		// Depending on the WooCommerce version, the getter returns the amount as a string or a float.
		$this->assertEquals( 5, $coupon->$getter() );
	}

	public function coupon_min_max_getter_provider() {
		return [
			'minimum amount' => [ 'set_minimum_amount', 'get_minimum_amount' ],
			'maximum amount' => [ 'set_maximum_amount', 'get_maximum_amount' ],
		];
	}

	public function test_add_order_meta_skips_default_currency() {
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ) );

		$order = wc_create_order();
		$order->set_currency( 'USD' );

		$this->frontend_prices->add_order_meta( $order->get_id(), $order );

		// Get the order from the database.
		$order = wc_get_order( $order->get_id() );

		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_default_currency' ) );
	}

	public function test_add_order_meta_skips_order_in_third_party_switcher_currency() {
		// An idle Multi-Currency module leaves the selection on the store currency, while a third-party
		// currency switcher filters the WooCommerce currency and the order is created in it.
		$default_currency = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_price' )->with( 1, 'exchange_rate' )->willReturn( 1.0 );
		$this->report_woocommerce_currency( Currency_Code::EURO );

		$order = wc_create_order();
		$order->set_currency( Currency_Code::EURO );

		$this->frontend_prices->add_order_meta( $order->get_id(), $order );

		// Get the order from the database.
		$order = wc_get_order( $order->get_id() );

		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_default_currency' ) );
	}

	public function test_add_order_meta_skips_switcher_order_in_currency_also_enabled_in_multi_currency() {
		// Multi-Currency has the currency enabled, but the shopper never selected it there: the
		// third-party switcher set it, and Multi-Currency did not convert the order.
		$default_currency = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn(
			[
				Currency_Code::UNITED_STATES_DOLLAR => $default_currency,
				Currency_Code::EURO                 => new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::EURO ),
			]
		);
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_price' )->with( 1, 'exchange_rate' )->willReturn( 1.0 );
		$this->report_woocommerce_currency( Currency_Code::EURO );

		$order = wc_create_order();
		$order->set_currency( Currency_Code::EURO );

		$this->frontend_prices->add_order_meta( $order->get_id(), $order );

		// Get the order from the database.
		$order = wc_get_order( $order->get_id() );

		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_default_currency' ) );
	}

	public function test_add_order_meta_skips_switcher_order_overriding_multi_currency_selection() {
		// The shopper selected GBP in Multi-Currency, but a switcher hooked after it reports EUR,
		// which Multi-Currency also has enabled.
		$default_currency  = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$selected_currency = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn(
			[
				Currency_Code::UNITED_STATES_DOLLAR => $default_currency,
				Currency_Code::POUND_STERLING       => $selected_currency,
				Currency_Code::EURO                 => new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::EURO ),
			]
		);
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $selected_currency );
		$this->mock_multi_currency->method( 'get_price' )->with( 1, 'exchange_rate' )->willReturn( 0.71 );
		$this->report_woocommerce_currency( Currency_Code::EURO );

		$order = wc_create_order();
		$order->set_currency( Currency_Code::EURO );

		$this->frontend_prices->add_order_meta( $order->get_id(), $order );

		// Get the order from the database.
		$order = wc_get_order( $order->get_id() );

		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertFalse( $order->meta_exists( '_wcpay_multi_currency_order_default_currency' ) );
	}

	public function test_add_order_meta_keeps_explicit_order_currency() {
		// An order created through the REST API or code with an explicit currency, while WooCommerce
		// itself still reports the store currency.
		$default_currency = new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $default_currency );
		$this->mock_multi_currency->method( 'get_price' )->with( 1, 'exchange_rate' )->willReturn( 1.0 );

		$order = wc_create_order();
		$order->set_currency( Currency_Code::EURO );

		$this->frontend_prices->add_order_meta( $order->get_id(), $order );

		// Get the order from the database.
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( '1', $order->get_meta( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertSame( 'USD', $order->get_meta( '_wcpay_multi_currency_order_default_currency' ) );
	}

	public function test_add_order_meta() {
		// The shopper selected GBP in Multi-Currency, which reports it as the WooCommerce currency.
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ) );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::POUND_STERLING ) );
		$this->mock_multi_currency->method( 'get_price' )->with( 1, 'exchange_rate' )->willReturn( 0.71 );
		$this->report_woocommerce_currency( Currency_Code::POUND_STERLING );

		$order = wc_create_order();
		$order->set_currency( 'GBP' );

		$this->frontend_prices->add_order_meta( $order->get_id(), $order );

		// Get the order from the database.
		$order = wc_get_order( $order->get_id() );

		$this->assertSame( '0.71', $order->get_meta( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertSame( 'USD', $order->get_meta( '_wcpay_multi_currency_order_default_currency' ) );
	}

	/**
	 * A different route keeps its prices even when the shopper selected a foreign currency.
	 */
	public function test_maybe_modify_price_ranges_rest_response_non_target_route() {
		$this->check_store_api_price_range( '/wc/store/v1/cart', Currency_Code::EURO, '10', '100' );
		$this->check_store_api_price_range( '/wc/store/v1/cart', Currency_Code::EURO, '10', '100', 409 );
	}

	/**
	 * Missing and malformed ranges remain intact when the shopper selected a foreign currency.
	 */
	public function test_maybe_modify_price_ranges_rest_response_missing_or_invalid_price_range() {
		$this->mock_store_api_price_conversion( Currency_Code::EURO );

		$server  = new \WP_REST_Server();
		$request = new \WP_REST_Request( 'GET', '/wc/store/v1/products/collection-data' );

		$response = $this->create_store_api_price_response( [ 'some_key' => 123 ] );
		$modified = $this->frontend_prices->maybe_modify_price_ranges_rest_response( $response, $server, $request );
		$this->assertSame( [ 'some_key' => 123 ], $modified->get_data() );
		$this->assert_store_api_price_response_metadata( $server, $modified );

		$response = $this->create_store_api_price_response( [ 'price_range' => [ '10', '100' ] ] );
		$modified = $this->frontend_prices->maybe_modify_price_ranges_rest_response( $response, $server, $request );
		$this->assertSame( [ 'price_range' => [ '10', '100' ] ], $modified->get_data() );
		$this->assert_store_api_price_response_metadata( $server, $modified );
	}

	/**
	 * The collection-data route keeps its prices when the shopper uses the store currency.
	 */
	public function test_maybe_modify_price_ranges_rest_response_same_currency() {
		$this->check_store_api_price_range( '/wc/store/v1/products/collection-data', Currency_Code::UNITED_STATES_DOLLAR, '10', '100' );
	}

	/**
	 * The collection-data route converts both prices for a foreign shopper currency.
	 */
	public function test_maybe_modify_price_ranges_rest_response_converts_price_range() {
		$this->check_store_api_price_range( '/wc/store/v1/products/collection-data', Currency_Code::EURO, '25', '250' );
	}

	/**
	 * Checks the range and surrounding response data for a route and shopper currency.
	 *
	 * @param string $route The requested Store API route.
	 * @param string $selected_currency Shopper currency code.
	 * @param string $minimum Expected minimum price.
	 * @param string $maximum Expected maximum price.
	 * @param int    $status Original HTTP status.
	 */
	private function check_store_api_price_range( string $route, string $selected_currency, string $minimum, string $maximum, int $status = 200 ): void {
		$this->mock_store_api_price_conversion( $selected_currency );

		$server   = new \WP_REST_Server();
		$request  = new \WP_REST_Request( 'GET', $route );
		$response = $this->create_store_api_price_response(
			[
				'price_range'      => (object) [
					'min_price' => '10',
					'max_price' => '100',
				],
				'attribute_counts' => [
					[
						'term'  => 7,
						'count' => 3,
					],
				],
			],
			$status
		);
		$modified = $this->frontend_prices->maybe_modify_price_ranges_rest_response( $response, $server, $request );
		$data     = $modified->get_data();

		// Pin the PHP shape and integer types that a JSON comparison alone can lose.
		$this->assertIsObject( $data['price_range'] ?? null );
		$counts = $data['attribute_counts'] ?? null;
		$this->assertSame( [ 0 ], is_array( $counts ) ? array_keys( $counts ) : [] );
		$term_count = (array) $counts[0];
		$this->assertIsInt( $term_count['term'] ?? null );
		$this->assertIsInt( $term_count['count'] ?? null );

		$expected = [
			'attribute_counts' => [
				[
					'term'  => 7,
					'count' => 3,
				],
			],
			'price_range'      => (object) [
				'min_price' => $minimum,
				'max_price' => $maximum,
			],
		];
		$this->assertJsonStringEqualsJsonString( wp_json_encode( $expected ), wp_json_encode( $data ) );
		$this->assert_store_api_price_response_metadata( $server, $modified, $status );
	}

	/**
	 * Provides distinct amounts if a range reaches conversion.
	 *
	 * @param string $selected_currency Shopper currency code.
	 */
	private function mock_store_api_price_conversion( string $selected_currency ): void {
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn(
			new \WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR )
		);
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn(
			new \WCPay\MultiCurrency\Currency( $this->localization_service, $selected_currency )
		);
		$this->mock_multi_currency->method( 'get_price' )->willReturnCallback( static fn( $value ) => (float) $value * 2.5 );
	}

	/**
	 * Creates a response with metadata WordPress sends to the Store API caller.
	 *
	 * @param array $data The response body before conversion.
	 * @param int   $status Original HTTP status.
	 * @return \WP_REST_Response
	 */
	private function create_store_api_price_response( array $data, int $status = 200 ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		$response->add_link( 'self', '/wp-json/wc/store/v1/products/collection-data' );
		return $response;
	}

	/**
	 * Checks HTTP status, header and the link serialized by WordPress.
	 *
	 * @param \WP_REST_Server   $server The server serializing the response.
	 * @param \WP_REST_Response $response The response after applying the callback.
	 * @param int               $status Expected HTTP status.
	 */
	private function assert_store_api_price_response_metadata( \WP_REST_Server $server, \WP_REST_Response $response, int $status = 200 ): void {
		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( [ 'cache-control' => 'no-store' ], array_change_key_case( $response->get_headers() ) );
		$serialized = $server->response_to_data( $response, false );
		$this->assertSame(
			[ '_links' => [ 'self' => [ [ 'href' => '/wp-json/wc/store/v1/products/collection-data' ] ] ] ],
			array_intersect_key( $serialized, [ '_links' => true ] )
		);
	}

	/**
	 * Test that maybe_modify_price_ranges_query_var() does nothing if post_type != 'product'.
	 */
	public function test_maybe_modify_price_ranges_query_var_not_product() {
		$this->setExpectedDeprecated( 'WCPay\MultiCurrency\FrontendPrices::maybe_modify_price_ranges_query_var' );
		$query = [
			'post_type'  => 'page',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => [
				[
					'key'     => '_price',
					'compare' => '>=',
					'value'   => 10,
				],
			],
		];

		$block = $this->createMock( \WP_Block::class );
		$page  = 1;

		$modified_query = $this->frontend_prices->maybe_modify_price_ranges_query_var( $query, $block, $page );
		$this->assertSame( $query, $modified_query, 'Query should be unchanged when post_type is not product.' );
	}

	/**
	 * Test that maybe_modify_price_ranges_query_var() does nothing if meta_query is missing or not an array.
	 */
	public function test_maybe_modify_price_ranges_query_var_no_meta_query() {
		$this->setExpectedDeprecated( 'WCPay\MultiCurrency\FrontendPrices::maybe_modify_price_ranges_query_var' );
		$query = [ 'post_type' => 'product' ]; // no meta_query at all.
		$block = $this->createMock( \WP_Block::class );
		$page  = 1;

		$modified_query = $this->frontend_prices->maybe_modify_price_ranges_query_var( $query, $block, $page );
		$this->assertSame( $query, $modified_query, 'Query should remain unchanged if meta_query is missing.' );

		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$query['meta_query'] = 'string_value'; // meta_query is not an array.
		$modified_query      = $this->frontend_prices->maybe_modify_price_ranges_query_var( $query, $block, $page );
		$this->assertSame( $query, $modified_query, 'Query should remain unchanged if meta_query is not an array.' );
	}

	/**
	 * Test that maybe_modify_price_ranges_query_var() does nothing if
	 * the store currency equals the selected currency.
	 */
	public function test_maybe_modify_price_ranges_query_var_same_currency() {
		$this->setExpectedDeprecated( 'WCPay\MultiCurrency\FrontendPrices::maybe_modify_price_ranges_query_var' );
		$this->mock_multi_currency
			->method( 'get_default_currency' )
			->willReturn( new \WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ) );
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new \WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ) );

		$query = [
			'post_type'  => 'product',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => [
				[
					'key'     => '_price',
					'compare' => '>=',
					'value'   => 10,
				],
			],
		];

		$block = $this->createMock( \WP_Block::class );
		$page  = 1;

		$modified_query = $this->frontend_prices->maybe_modify_price_ranges_query_var( $query, $block, $page );
		$this->assertSame( $query, $modified_query, 'Expected no changes if the store and selected currencies match.' );
	}

	/**
	 * Test that maybe_modify_price_ranges_query_var() converts _price values
	 * when store and selected currencies differ, applying floor or ceil where needed.
	 */
	public function test_maybe_modify_price_ranges_query_var_converts_price_filters() {
		$this->setExpectedDeprecated( 'WCPay\MultiCurrency\FrontendPrices::maybe_modify_price_ranges_query_var' );
		$this->mock_multi_currency
			->method( 'get_default_currency' )
			->willReturn( new \WCPay\MultiCurrency\Currency( $this->localization_service, 'USD' ) );
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new \WCPay\MultiCurrency\Currency( $this->localization_service, 'EUR' ) );

		// Suppose 1 USD = 0.75 EUR, for test convenience.
		// We'll detect floors or ceilings based on 'compare'.
		$this->mock_multi_currency
			->method( 'get_raw_conversion' )
			->willReturnCallback(
				function ( $price, $_unused_from_currency, $_unused_to_currency ) {
					return (float) $price * 0.75;
				}
			);

		$query = [
			'post_type'  => 'product',
			// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
			'meta_query' => [
				[
					'key'     => '_price',
					'compare' => '>=',
					'value'   => 10,
				],
				[
					'key'     => '_price',
					'compare' => '<=',
					'value'   => 100,
				],
				[
					'key'     => '_price',
					'compare' => '>=',
					'value'   => 99.75, // checking an odd decimal.
				],
			],
		];

		$block = $this->createMock( \WP_Block::class );
		$page  = 1;

		$modified_query = $this->frontend_prices->maybe_modify_price_ranges_query_var( $query, $block, $page );

		// We expect:
		// - ">= 10" becomes >= floor(10*0.75) = >= floor(7.5) = >= 7.
		// - "<= 100" becomes <= ceil(100*0.75) = <= ceil(75) = <= 75.
		// - ">= 99.75" => floor(99.75*0.75) => floor(74.8125) => 74.

		$this->assertSame( '7', $modified_query['meta_query'][0]['value'] );
		$this->assertSame( '75', $modified_query['meta_query'][1]['value'] );
		$this->assertSame( '74', $modified_query['meta_query'][2]['value'] );
	}

	/**
	 * Each conversion runs at the priority its WooCommerce reader needs.
	 *
	 * @dataProvider price_filter_hook_provider
	 *
	 * @param string $hook     The hook.
	 * @param string $method   The FrontendPrices callback.
	 * @param int    $priority The expected priority.
	 */
	public function test_registers_price_filter_hook( string $hook, string $method, int $priority ) {
		$this->assertSame( $priority, has_filter( $hook, [ $this->frontend_prices, $method ] ) );
	}

	public function price_filter_hook_provider() {
		return [
			// After any plugin that answers the range itself.
			'range'             => [ 'woocommerce_pre_product_filter_data', 'convert_price_filter_range', 1000 ],
			'main query vars'   => [ 'pre_get_posts', 'convert_main_query_price_filter_vars', 10 ],
			// After WooCommerce copies a collection's own params into the query at 10.
			'collection params' => [ 'query_loop_block_query_vars', 'convert_collection_price_filter_query_vars', 20 ],
			// Around WC_Query's price clause at 10.
			'$_GET swap'        => [ 'posts_clauses', 'swap_price_filter_get_params', 9 ],
			'$_GET restore'     => [ 'posts_clauses', 'restore_price_filter_get_params', 11 ],
			'widget min'        => [ 'woocommerce_price_filter_widget_min_amount', 'convert_price_filter_widget_min_amount', 10 ],
			'widget max'        => [ 'woocommerce_price_filter_widget_max_amount', 'convert_price_filter_widget_max_amount', 10 ],
			'widget currency'   => [ 'wp_enqueue_scripts', 'localize_price_filter_widget_currency', 10 ],
		];
	}

	public function test_does_not_register_the_deprecated_price_ranges_callback() {
		$this->assertFalse( has_filter( 'query_loop_block_query_vars', [ $this->frontend_prices, 'maybe_modify_price_ranges_query_var' ] ) );
	}

	/**
	 * A range another plugin answered (for example from a search service) is in the store currency too.
	 */
	public function test_convert_price_filter_range_converts_an_offloaded_result() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();

		$result = $this->frontend_prices->convert_price_filter_range(
			[
				'min_price' => '10',
				'max_price' => '500',
			],
			'price',
			[],
			[]
		);

		$this->assertSame(
			[
				'min_price' => 7.5,
				'max_price' => 375.0,
			],
			$result
		);
	}

	/**
	 * With nothing answered yet, WooCommerce's own range is computed, converted, and cached unconverted.
	 */
	public function test_convert_price_filter_range_computes_and_converts_when_nothing_answered() {
		if ( ! class_exists( \Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider::class ) ) {
			$this->markTestSkipped( 'The Product Filters data provider needs WooCommerce 9.9 or later.' );
		}

		$cheap = WC_Helper_Product::create_simple_product( false );
		$cheap->set_regular_price( 10 );
		$cheap->save();
		$dear = WC_Helper_Product::create_simple_product( false );
		$dear->set_regular_price( 500 );
		$dear->save();

		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();

		$query_vars = [
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post__in'    => [ $cheap->get_id(), $dear->get_id() ],
		];

		// WooCommerce skips reading its cache under WP_DEBUG, as in tests, but still writes it: capture the write.
		$cached_ranges   = [];
		$capture_written = static function ( $transient, $value ) use ( &$cached_ranges ) {
			if ( isset( $value['value']['min_price'] ) ) {
				$cached_ranges[] = $value['value'];
			}
		};
		add_action( 'set_transient', $capture_written, 10, 2 );

		/** This filter is documented in WooCommerce's FilterData::get_filtered_price(). */
		$result = apply_filters( 'woocommerce_pre_product_filter_data', null, 'price', $query_vars, [] );
		remove_action( 'set_transient', $capture_written, 10 );

		$this->assertEquals( 7.5, $result['min_price'] );
		$this->assertEquals( 375.0, $result['max_price'] );

		// The cache is shared by every currency, so it must keep the store-currency range.
		$this->assertCount( 1, $cached_ranges );
		$this->assertEquals( 10, $cached_ranges[0]['min_price'] );
		$this->assertEquals( 500, $cached_ranges[0]['max_price'] );
	}

	/**
	 * The range comes from WooCommerce's internal classes, which may change. A failure there must leave the
	 * range to WooCommerce, unconverted, instead of breaking the page.
	 */
	public function test_convert_price_filter_range_leaves_the_range_to_woocommerce_when_its_internals_fail() {
		if ( ! class_exists( \Automattic\WooCommerce\Internal\ProductFilters\FilterDataProvider::class ) ) {
			$this->markTestSkipped( 'The Product Filters data provider needs WooCommerce 9.9 or later.' );
		}

		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_price' );
		add_action(
			'pre_get_posts',
			static function () {
				throw new \Error( 'Call to undefined method FilterData::get_filtered_price()' );
			}
		);
		$query_vars      = [
			'post_type'   => 'product',
			'post_status' => 'publish',
			'post__in'    => [ PHP_INT_MAX ],
		];
		$logged_failures = [];
		$logged_message  = '';
		$logger          = $this->createMock( WC_Logger_Interface::class );
		$logger->method( 'log' )->willReturnCallback(
			static function ( $level, $message ) use ( &$logged_failures, &$logged_message ) {
				if ( false !== strpos( $message, 'Product Filters price range' ) ) {
					$logged_failures[] = $level;
					$logged_message    = $message;
				}
			}
		);
		$use_logger = static fn() => $logger;
		add_filter( 'woocommerce_logging_class', $use_logger );

		$this->assertNull( $this->frontend_prices->convert_price_filter_range( null, 'price', $query_vars, [] ) );
		// Every page with the price block fails the same way, so only the first failure is logged.
		$this->assertNull( $this->frontend_prices->convert_price_filter_range( null, 'price', $query_vars, [] ) );
		remove_filter( 'woocommerce_logging_class', $use_logger );
		$this->assertSame( [ 'error' ], $logged_failures );
		// Another plugin's filter callback can throw here too, so the log says whose code it was.
		$this->assertStringContainsString( 'Error in ' . __FILE__ . ':', $logged_message );
		$this->assertStringContainsString( 'Call to undefined method FilterData::get_filtered_price()', $logged_message );

		// The recursion guard is reset, so the next call reaches WooCommerce again.
		remove_all_actions( 'pre_get_posts' );
		$this->assertSame( [], $this->frontend_prices->convert_price_filter_range( null, 'price', $query_vars, [] ) );
	}

	public function test_convert_price_filter_range_ignores_other_filter_types() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_price' );

		$this->assertNull( $this->frontend_prices->convert_price_filter_range( null, 'attribute', [], [ 'taxonomy' => 'pa_color' ] ) );
	}

	public function test_convert_price_filter_range_same_currency_is_a_no_op() {
		$this->use_price_filter_currencies( Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_price' );

		$this->assertNull( $this->frontend_prices->convert_price_filter_range( null, 'price', [], [] ) );
	}

	/**
	 * The shopper's £30–£40 becomes $39–$54: each bound widens by a penny, then the minimum rounds down and the
	 * maximum rounds up.
	 */
	public function test_convert_price_filter_query_vars_converts_selected_to_store_currency() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();

		$vars = $this->frontend_prices->convert_price_filter_query_vars(
			[
				'post_type' => 'product',
				'min_price' => '30',
				'max_price' => '40',
			]
		);

		$this->assertSame(
			[
				'post_type' => 'product',
				'min_price' => '39',
				'max_price' => '54',
			],
			$vars
		);
	}

	/**
	 * WooCommerce treats a present key as a filter, so a missing bound must stay missing.
	 */
	public function test_convert_price_filter_query_vars_converts_single_bound_without_adding_the_other() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();

		$this->assertSame( [ 'max_price' => '54' ], $this->frontend_prices->convert_price_filter_query_vars( [ 'max_price' => '40' ] ) );
	}

	/**
	 * Shown prices can sit away from their raw conversion, so each bound widens by that much before converting, and
	 * a product shown inside the shopper's range is never left out.
	 *
	 * @dataProvider price_filter_bound_widening_provider
	 *
	 * @param string $currency The selected currency.
	 * @param string $rounding Its rounding step.
	 * @param float  $rate     Its rate.
	 * @param float  $charm    Its charm pricing.
	 * @param string $min      The shopper's minimum.
	 * @param string $max      The shopper's maximum.
	 * @param string $store_min The minimum in the store currency.
	 * @param string $store_max The maximum in the store currency.
	 */
	public function test_convert_price_filter_query_vars_widens_each_bound_by_how_far_shown_prices_can_move( string $currency, string $rounding, float $rate, float $charm, string $min, string $max, string $store_min, string $store_max ) {
		$this->use_price_filter_currencies( $currency, $rounding, $rate, $charm );
		$this->convert_price_filters_at_rate( $rate );

		$vars = $this->frontend_prices->convert_price_filter_query_vars(
			[
				'min_price' => $min,
				'max_price' => $max,
			]
		);

		$this->assertSame( [ $store_min, $store_max ], [ $vars['min_price'], $vars['max_price'] ] );
	}

	public function price_filter_bound_widening_provider() {
		return [
			// Rounded up to the step: a $38.80 product shows as £30.00, so £30 widens to £29.
			'rounding step'                 => [ Currency_Code::POUND_STERLING, '1.00', 0.75, 0.0, '30', '40', '38', '54' ],
			'minimum never below zero'      => [ Currency_Code::POUND_STERLING, '1.00', 0.75, 0.0, '0.5', '40', '0', '54' ],
			// Rounded to the nearest cent: a $99.99 product shows as 50,00 €.
			'no rounding step'              => [ Currency_Code::EURO, '0', 0.5, 0.0, '50', '50', '99', '101' ],
			// Charm lowers shown prices after rounding: a $19.30 product shows as ¥2,850.
			'negative charm widens the max' => [ Currency_Code::JAPANESE_YEN, '100', 150.0, -50.0, '2850', '2850', '18', '20' ],
			// Charm raises shown prices, so a product shown at £31 can cost £0.50 less before rounding.
			'positive charm widens the min' => [ Currency_Code::POUND_STERLING, '1.00', 0.75, 0.5, '31', '40', '39', '54' ],
		];
	}

	/**
	 * With prices entered without tax and shown with it, WooCommerce adds tax after Multi-Currency rounds, so a shown
	 * price can sit (rounding + charm) × (1 + tax) from its raw conversion. WooCommerce then takes tax off the store
	 * bound, at a rate that depends on the reader, so the widening uses the highest rate of any tax class.
	 *
	 * @dataProvider price_filter_bound_tax_widening_provider
	 *
	 * @param string $tax_display How the shop shows prices: incl or excl.
	 * @param array  $tax_rates   Percent rates by tax class slug, '' being the standard class.
	 * @param float  $rate        The selected currency's rate.
	 * @param float  $charm       Its charm pricing.
	 * @param string $min         The shopper's minimum.
	 * @param string $max         The shopper's maximum.
	 * @param string $store_min   The minimum in the store currency.
	 * @param string $store_max   The maximum in the store currency.
	 */
	public function test_convert_price_filter_query_vars_widens_each_bound_by_the_tax_shown_prices_add( string $tax_display, array $tax_rates, float $rate, float $charm, string $min, string $max, string $store_min, string $store_max ) {
		$this->use_price_filter_currencies( Currency_Code::EURO, '1.00', $rate, $charm );
		$this->convert_price_filters_at_rate( $rate );
		$this->use_tax_rates( $tax_rates );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_shop', $tax_display );

		$vars = $this->frontend_prices->convert_price_filter_query_vars(
			[
				'min_price' => $min,
				'max_price' => $max,
			]
		);

		$this->assertSame( [ $store_min, $store_max ], [ $vars['min_price'], $vars['max_price'] ] );
	}

	public function price_filter_bound_tax_widening_provider() {
		return [
			// A $53.30 product shows as €50.00 + 20% = €60.00. $63 less 20% tax is $52.50, so it stays.
			'shown with tax'                     => [ 'incl', [ '' => 20.0 ], 0.92, 0.0, '60', '60', '63', '66' ],
			// The Product Filters block takes off each product's own class rate.
			'highest rate of any tax class'      => [
				'incl',
				[
					''       => 10.0,
					'luxury' => 20.0,
				],
				0.92,
				0.0,
				'60',
				'60',
				'63',
				'66',
			],
			// The max widens by |charm| × 1.2 plus the tax's rounding: 59.45 + 0.61, at 0.5.
			'negative charm widens the max more' => [ 'incl', [ '' => 20.0 ], 0.5, -0.5, '60', '59.45', '117', '121' ],
			// Only the tax's own rounding moves the max: 74.01 at 0.5 is 148.02, so 149 rather than 148.
			'tax rounding widens the max'        => [ 'incl', [ '' => 7.25 ], 0.5, 0.0, '74', '74', '145', '149' ],
		];
	}

	/**
	 * Tax widens the bounds only when shown prices add it: taxes on, prices entered without tax, shown with it.
	 *
	 * @dataProvider price_filter_bound_without_added_tax_provider
	 *
	 * @param string $tax_display        How the shop shows prices: incl or excl.
	 * @param bool   $taxes_enabled      Whether taxes are on.
	 * @param string $prices_include_tax Whether prices are entered with tax: yes or no.
	 */
	public function test_convert_price_filter_query_vars_ignores_tax_shown_prices_do_not_add( string $tax_display, bool $taxes_enabled, string $prices_include_tax ) {
		$this->use_price_filter_currencies( Currency_Code::EURO, '1.00', 0.92 );
		$this->convert_price_filters_at_rate( 0.92 );
		$this->use_tax_rates( [ '' => 20.0 ] );
		if ( ! $taxes_enabled ) {
			add_filter( 'wc_tax_enabled', '__return_false', 20 );
		}
		update_option( 'woocommerce_prices_include_tax', $prices_include_tax );
		update_option( 'woocommerce_tax_display_shop', $tax_display );

		$vars = $this->frontend_prices->convert_price_filter_query_vars(
			[
				'min_price' => '60',
				'max_price' => '60',
			]
		);

		// As without tax: 59 and 60 at 0.92.
		$this->assertSame( [ '64', '66' ], [ $vars['min_price'], $vars['max_price'] ] );
	}

	public function price_filter_bound_without_added_tax_provider() {
		return [
			'shown without tax'       => [ 'excl', true, 'no' ],
			'taxes off'               => [ 'incl', false, 'no' ],
			'prices entered with tax' => [ 'incl', true, 'yes' ],
		];
	}

	/**
	 * The shop page takes tax off at the customer's location and the Product Filters clauses at the store's base, so
	 * the highest rate at either location widens the bounds.
	 *
	 * @dataProvider price_filter_bound_tax_location_provider
	 *
	 * @param float $base_rate     The percent rate at the store's base.
	 * @param float $customer_rate The percent rate at the customer's location.
	 */
	public function test_convert_price_filter_query_vars_widens_by_the_highest_rate_at_either_location( float $base_rate, float $customer_rate ) {
		$this->use_price_filter_currencies( Currency_Code::EURO, '1.00', 0.92 );
		$this->convert_price_filters_at_rate( 0.92 );
		update_option( 'woocommerce_default_country', 'US:CA' );
		add_filter( 'wc_tax_enabled', '__return_true' );
		add_filter( 'woocommerce_get_tax_location', static fn() => [ 'DE', '', '', '' ] );
		add_filter(
			'woocommerce_find_rates',
			static function ( $matched, $args ) use ( $base_rate, $customer_rate ) {
				return [
					1 => [
						'rate'     => 'US' === $args['country'] ? $base_rate : $customer_rate,
						'label'    => 'Tax',
						'shipping' => 'yes',
						'compound' => 'no',
					],
				];
			},
			50,
			2
		);
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_shop', 'incl' );

		$vars = $this->frontend_prices->convert_price_filter_query_vars(
			[
				'min_price' => '60',
				'max_price' => '60',
			]
		);

		// As at 20% everywhere: 60 less 1.20 and 0.01 is 58.79, 63 at 0.92. At 10% it would be 64.
		$this->assertSame( [ '63', '66' ], [ $vars['min_price'], $vars['max_price'] ] );
	}

	public function price_filter_bound_tax_location_provider() {
		return [
			"higher at the customer's location" => [ 10.0, 20.0 ],
			"higher at the store's base"        => [ 20.0, 10.0 ],
		];
	}

	/**
	 * `1e400` is numeric but converts to INF, which WooCommerce would read as 0 and show only free products.
	 */
	public function test_convert_price_filter_query_vars_leaves_non_finite_values() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );

		$input = [
			'min_price' => '-1e400',
			'max_price' => '1e400',
		];
		$this->assertSame( $input, $this->frontend_prices->convert_price_filter_query_vars( $input ) );
	}

	/**
	 * A bound of 1e14 or more must not come back as `1.0E+14`, which WooCommerce reads as 1.014, and one that
	 * overflows to INF must not come back as `INF`, which it reads as 0.
	 */
	public function test_convert_price_filter_query_vars_keeps_large_bounds_readable() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING, '1.00', 0.5 );
		$this->convert_price_filters_at_rate( 0.5 );

		$vars = $this->frontend_prices->convert_price_filter_query_vars(
			[
				'min_price' => '50000000000001',
				'max_price' => '1e308',
			]
		);

		$this->assertSame(
			[
				'min_price' => '100000000000000',
				'max_price' => '1e308',
			],
			$vars
		);
	}

	public function test_convert_main_query_price_filter_vars_converts_the_main_query_once() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();
		$query = $this->main_product_query(
			'product_query',
			[
				'min_price' => '30',
				'max_price' => '40',
			]
		);

		$this->frontend_prices->convert_main_query_price_filter_vars( $query );
		// A second get_posts() on the same query fires pre_get_posts again, with the converted vars.
		$this->frontend_prices->convert_main_query_price_filter_vars( $query );

		$this->assertSame( '39', $query->get( 'min_price' ) );
		$this->assertSame( '54', $query->get( 'max_price' ) );
	}

	/**
	 * A `pre_get_posts` callback that ran first keeps its change in every currency: in the store currency, as on
	 * develop, and in another one, where converting the shopper's amount would replace it.
	 *
	 * @dataProvider earlier_price_filter_change_currency_provider
	 *
	 * @param string $currency The selected currency.
	 */
	public function test_convert_main_query_price_filter_vars_keeps_changes_an_earlier_callback_made( string $currency ) {
		$this->use_price_filter_currencies( $currency );
		$this->convert_price_filters_at_rate();
		$query = $this->main_product_query(
			'product_query',
			[
				'min_price' => '30',
				'max_price' => '40',
			]
		);
		$query->set( 'min_price', '25' );
		unset( $query->query_vars['max_price'] );

		$this->frontend_prices->convert_main_query_price_filter_vars( $query );

		$this->assertSame( '25', $query->get( 'min_price' ) );
		$this->assertArrayNotHasKey( 'max_price', $query->query_vars );
	}

	public function earlier_price_filter_change_currency_provider() {
		return [
			'store currency'   => [ Currency_Code::UNITED_STATES_DOLLAR ],
			'another currency' => [ Currency_Code::POUND_STERLING ],
		];
	}

	/**
	 * Secondary queries build their own vars: a Product Collection's are converted where WooCommerce builds them.
	 */
	public function test_convert_main_query_price_filter_vars_leaves_other_queries() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );
		$secondary = $this->main_product_query( 'product_query', [ 'min_price' => '30' ] );
		// Another query becomes the main one.
		$this->main_product_query();

		$this->frontend_prices->convert_main_query_price_filter_vars( $secondary );

		$this->assertSame( '30', $secondary->get( 'min_price' ) );
	}

	public function test_convert_price_filter_query_vars_leaves_non_numeric_and_empty_values() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );

		$input = [
			'min_price' => 'abc',
			'max_price' => '',
		];
		$this->assertSame( $input, $this->frontend_prices->convert_price_filter_query_vars( $input ) );
		$this->assertSame( [ 'min_price' => '-5' ], $this->frontend_prices->convert_price_filter_query_vars( [ 'min_price' => '-5' ] ) );
	}

	/**
	 * A selected currency the merchant has since disabled still gets the page, filtered unconverted.
	 */
	public function test_convert_price_filter_query_vars_keeps_values_when_conversion_throws() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->method( 'get_raw_conversion' )->willThrowException( new \WCPay\MultiCurrency\Exceptions\InvalidCurrencyException( 'Invalid currency', 500 ) );

		$this->assertSame( [ 'min_price' => '30' ], $this->frontend_prices->convert_price_filter_query_vars( [ 'min_price' => '30' ] ) );
	}

	public function test_convert_price_filter_query_vars_same_currency_is_a_no_op() {
		$this->use_price_filter_currencies( Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );

		$input = [
			'min_price' => '30',
			'max_price' => '40',
		];
		$this->assertSame( $input, $this->frontend_prices->convert_price_filter_query_vars( $input ) );
	}

	/**
	 * On WooCommerce 11.4+ a non-inherited collection reads its own wcp-{id}- params, which the request
	 * filter never sees.
	 */
	public function test_convert_collection_price_filter_query_vars_converts_local_params() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();
		$frontend_prices = $this->frontend_prices_reading_local_filter_params( true );
		$block           = $this->collection_block();
		$query           = [
			'post_type'  => 'product',
			'min_price'  => '30',
			'max_price'  => '40',
			'priceRange' => [
				'min' => 5,
				'max' => 50,
			],
		];

		$this->assertSame(
			[
				'post_type'  => 'product',
				'min_price'  => '39',
				'max_price'  => '54',
				'priceRange' => [
					'min' => 5,
					'max' => 50,
				],
			],
			$frontend_prices->convert_collection_price_filter_query_vars( $query, $block, 1 )
		);
	}

	/**
	 * Each case is already converted by the request filter, or is not a collection's own filter.
	 *
	 * @dataProvider collection_price_filter_skip_provider
	 *
	 * @param bool $inherit               Whether the collection inherits the main query.
	 * @param bool $is_product_collection Whether the block is a Product Collection.
	 * @param bool $reads_local_params    Whether WooCommerce reads wcp-{id}- params (11.4+).
	 */
	public function test_convert_collection_price_filter_query_vars_skips( bool $inherit, bool $is_product_collection, bool $reads_local_params ) {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );
		$frontend_prices = $this->frontend_prices_reading_local_filter_params( $reads_local_params );
		$query           = [
			'post_type' => 'product',
			'min_price' => '30',
			'max_price' => '40',
		];

		$this->assertSame( $query, $frontend_prices->convert_collection_price_filter_query_vars( $query, $this->collection_block( $inherit, $is_product_collection ), 1 ) );
	}

	public function collection_price_filter_skip_provider() {
		return [
			'inherited collection'     => [ true, true, true ],
			'not a product collection' => [ false, false, true ],
			// On 11.3 the top-level vars come from the query var the request filter converted.
			'WooCommerce before 11.4'  => [ false, true, false ],
		];
	}

	public function test_convert_collection_price_filter_query_vars_same_currency_is_a_no_op() {
		$this->use_price_filter_currencies( Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );
		$frontend_prices = $this->frontend_prices_reading_local_filter_params( true );
		$block           = $this->collection_block();
		$query           = [
			'min_price' => '30',
			'max_price' => '40',
		];

		$this->assertSame( $query, $frontend_prices->convert_collection_price_filter_query_vars( $query, $block, 1 ) );
	}

	/**
	 * The shop page's price clause reads $_GET, so it sees store amounts only while WooCommerce builds it.
	 */
	public function test_swap_converts_get_params_for_the_main_product_query_and_restore_puts_them_back() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();
		$query = $this->main_product_query();
		$_GET  = [
			'min_price'    => '30',
			'max_price'    => '40',
			'filter_color' => 'blue',
		];

		$this->assertSame( [ 'where' => 'x' ], $this->frontend_prices->swap_price_filter_get_params( [ 'where' => 'x' ], $query ) );
		$this->assertSame(
			[
				'min_price'    => '39',
				'max_price'    => '54',
				'filter_color' => 'blue',
			],
			$_GET // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);

		$this->assertSame( [ 'where' => 'x' ], $this->frontend_prices->restore_price_filter_get_params( [ 'where' => 'x' ], $query ) );
		$this->assertSame(
			[
				'min_price'    => '30',
				'max_price'    => '40',
				'filter_color' => 'blue',
			],
			$_GET // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	public function test_swap_leaves_get_params_for_other_queries() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );
		$this->main_product_query();
		$_GET = [ 'min_price' => '30' ];

		$secondary = new WP_Query();
		$secondary->set( 'wc_query', 'product_query' );
		$this->frontend_prices->swap_price_filter_get_params( [], $secondary );
		$this->assertSame( [ 'min_price' => '30' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$main_without_products = $this->main_product_query( '' );
		$this->frontend_prices->swap_price_filter_get_params( [], $main_without_products );
		$this->assertSame( [ 'min_price' => '30' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * A second main product query in the same request converts from the shopper's amounts again.
	 */
	public function test_swap_and_restore_twice_in_one_request_converts_from_the_original_values() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->mock_multi_currency
			->expects( $this->exactly( 2 ) )
			->method( 'get_raw_conversion' )
			->with( 29.99 )
			->willReturnCallback( static fn( $amount ) => (float) $amount / 0.75 );
		$query = $this->main_product_query();
		$_GET  = [ 'min_price' => '30' ];

		$this->frontend_prices->swap_price_filter_get_params( [], $query );
		$this->frontend_prices->restore_price_filter_get_params( [], $query );
		$this->frontend_prices->swap_price_filter_get_params( [], $query );
		$this->assertSame( [ 'min_price' => '39' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$this->frontend_prices->restore_price_filter_get_params( [], $query );

		$this->assertSame( [ 'min_price' => '30' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * A restore without a swap before it, or without price params, leaves $_GET alone.
	 */
	public function test_restore_without_a_swap_leaves_get_params() {
		$query = $this->main_product_query();
		$_GET  = [ 'min_price' => '30' ];

		$this->frontend_prices->restore_price_filter_get_params( [], $query );

		$this->assertSame( [ 'min_price' => '30' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	public function test_swap_same_currency_is_a_no_op() {
		$this->use_price_filter_currencies( Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_raw_conversion' );
		$query = $this->main_product_query();
		$_GET  = [
			'min_price' => '30',
			'max_price' => '40',
		];

		$this->frontend_prices->swap_price_filter_get_params( [], $query );

		$this->assertSame(
			[
				'min_price' => '30',
				'max_price' => '40',
			],
			$_GET // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		);
	}

	/**
	 * A query started from a `posts_clauses` callback at 10, before WooCommerce's, reaches our restore at 11 first.
	 * WooCommerce must still read the swapped amounts for the main query afterwards.
	 */
	public function test_restore_for_another_query_keeps_the_main_query_swap() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();
		$query = $this->main_product_query();
		$_GET  = [ 'min_price' => '30' ];

		$this->frontend_prices->swap_price_filter_get_params( [], $query );
		$this->frontend_prices->restore_price_filter_get_params( [], new WP_Query() );
		$this->assertSame( [ 'min_price' => '39' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$this->frontend_prices->restore_price_filter_get_params( [], $query );
		$this->assertSame( [ 'min_price' => '30' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * A second swap before the restore must not convert the already converted amounts, or the restore would put
	 * store amounts back into $_GET.
	 */
	public function test_swap_twice_without_a_restore_converts_once() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();
		$query = $this->main_product_query();
		$_GET  = [ 'min_price' => '30' ];

		$this->frontend_prices->swap_price_filter_get_params( [], $query );
		$this->frontend_prices->swap_price_filter_get_params( [], $query );
		$this->assertSame( [ 'min_price' => '39' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		$this->frontend_prices->restore_price_filter_get_params( [], $query );
		$this->assertSame( [ 'min_price' => '30' ], $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Unmocked, against the WooCommerce the suite runs on: the version check must agree with the method that
	 * reads a collection's own params, which arrived in the same WooCommerce change.
	 */
	public function test_collection_reads_local_filter_params_matches_the_running_woocommerce() {
		$reads_local_params = new ReflectionMethod( WCPay\MultiCurrency\FrontendPrices::class, 'collection_reads_local_filter_params' );
		$reads_local_params->setAccessible( true );

		$this->assertSame(
			method_exists( \Automattic\WooCommerce\Internal\ProductFilters\Params::class, 'get_filter_params' ),
			$reads_local_params->invoke( $this->frontend_prices )
		);
	}

	/**
	 * Converted, the widget's $70–$500 becomes £52.50–£375, which the slider's step grid rounds outwards.
	 *
	 * @dataProvider price_filter_widget_step_provider
	 *
	 * @param int $step         The widget's step.
	 * @param int $expected_min The slider's lowest end.
	 * @param int $expected_max The slider's highest end.
	 */
	public function test_convert_price_filter_widget_amounts_convert_and_snap_outwards_to_the_step( int $step, int $expected_min, int $expected_max ) {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();
		$step_filter = static fn() => $step;
		add_filter( 'woocommerce_price_filter_widget_step', $step_filter );

		$min = $this->frontend_prices->convert_price_filter_widget_min_amount( 70.0 );
		$max = $this->frontend_prices->convert_price_filter_widget_max_amount( 500.0 );
		remove_filter( 'woocommerce_price_filter_widget_step', $step_filter );

		$this->assertEquals( $expected_min, $min );
		$this->assertEquals( $expected_max, $max );
	}

	public function price_filter_widget_step_provider() {
		return [
			'step of 10' => [ 10, 50, 380 ],
			'step of 25' => [ 25, 50, 375 ],
		];
	}

	/**
	 * WooCommerce hides the widget when its two ends are identical, such as for a single $10 product. Snapped outwards
	 * separately, £7.50 would become 0 and 10, and a pointless slider would show.
	 */
	public function test_convert_price_filter_widget_amounts_keep_equal_ends_equal() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->convert_price_filters_at_rate();

		$min = $this->frontend_prices->convert_price_filter_widget_min_amount( 10.0 );
		$max = $this->frontend_prices->convert_price_filter_widget_max_amount( 10.0 );

		$this->assertSame( 0.0, $min );
		$this->assertSame( 0.0, $max );
	}

	/**
	 * With prices entered without tax and shown with it, the widget adds tax to its ends before snapping them, while
	 * a shown price is converted and rounded first and taxed after. A $41.50 product shows as £34 + 20% = £40.80, so
	 * the widget's $50 maximum must not become £40 (50 × 0.8), which would sit below it.
	 */
	public function test_convert_price_filter_widget_max_amount_covers_tax_added_after_rounding() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		// Converts at 0.8 and rounds up to whole pounds, as a rounding step of 1.00 does.
		$this->mock_multi_currency->method( 'get_price' )->willReturnCallback( static fn( $value ) => ceil( round( (float) $value * 0.8, 6 ) ) );
		$this->use_tax_rates( [ '' => 20.0 ] );
		update_option( 'woocommerce_prices_include_tax', 'no' );
		update_option( 'woocommerce_tax_display_shop', 'incl' );

		// $41.50 + 20% is $49.80, which the widget snapped up to $50.
		$max = $this->frontend_prices->convert_price_filter_widget_max_amount( 50.0 );

		// £50 less its tax is £41.67, which converts to £34 and shows as £40.80, snapped up to the step.
		$this->assertEquals( 50, $max );
	}

	public function test_convert_price_filter_widget_amounts_same_currency_is_a_no_op() {
		$this->use_price_filter_currencies( Currency_Code::UNITED_STATES_DOLLAR );
		$this->mock_multi_currency->expects( $this->never() )->method( 'get_price' );

		$this->assertSame( 70.0, $this->frontend_prices->convert_price_filter_widget_min_amount( 70.0 ) );
		$this->assertSame( 500.0, $this->frontend_prices->convert_price_filter_widget_max_amount( 500.0 ) );
	}

	/**
	 * The widget localizes the store currency's symbol on widgets_init, before the shopper's currency is known. Only
	 * the currency's keys are replaced, after every localization, so keys a theme localized, such as the number of
	 * decimals, survive.
	 */
	public function test_localize_price_filter_widget_currency_merges_the_selected_currency_into_the_params() {
		$this->use_price_filter_currencies( Currency_Code::POUND_STERLING );
		$this->report_woocommerce_currency( Currency_Code::POUND_STERLING );
		// Separators and a symbol position that differ from the defaults, so swapping them, or breaking the format's
		// placeholders, changes the result.
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		update_option( 'woocommerce_currency_pos', 'right_space' );
		// WooCommerce's widget registered the script, with the store currency's params, when widgets were set up.
		$original_data   = wp_scripts()->get_data( 'wc-price-slider', 'data' );
		$original_before = wp_scripts()->get_data( 'wc-price-slider', 'before' );

		$this->frontend_prices->localize_price_filter_widget_currency();
		$data   = wp_scripts()->get_data( 'wc-price-slider', 'data' );
		$before = wp_scripts()->get_data( 'wc-price-slider', 'before' );
		wp_scripts()->add_data( 'wc-price-slider', 'data', $original_data );
		wp_scripts()->add_data( 'wc-price-slider', 'before', $original_before );

		// A second declaration of the object would replace a theme's whole localization.
		$this->assertSame( $original_data, $data );
		// WordPress prints `before` scripts after every localization of the handle.
		$merge  = end( $before );
		$prefix = 'window.woocommerce_price_slider_params = Object.assign( window.woocommerce_price_slider_params || {}, ';
		$suffix = ' );';
		$this->assertStringStartsWith( $prefix, $merge );
		$this->assertStringEndsWith( $suffix, $merge );
		// Only the currency's keys, so a theme's number of decimals survives; the format in the slider's %s/%v form.
		$this->assertSame(
			[
				'currency_format_symbol'       => '£',
				'currency_format_decimal_sep'  => ',',
				'currency_format_thousand_sep' => '.',
				'currency_format'              => "%v\u{00A0}%s",
			],
			json_decode( substr( $merge, strlen( $prefix ), -strlen( $suffix ) ), true )
		);
	}

	/**
	 * In the store currency, the params WooCommerce localized already hold the right symbol and format.
	 */
	public function test_localize_price_filter_widget_currency_leaves_the_params_in_the_store_currency() {
		$this->use_price_filter_currencies( Currency_Code::UNITED_STATES_DOLLAR );
		$original_before = wp_scripts()->get_data( 'wc-price-slider', 'before' );

		$this->frontend_prices->localize_price_filter_widget_currency();
		$before = wp_scripts()->get_data( 'wc-price-slider', 'before' );
		wp_scripts()->add_data( 'wc-price-slider', 'before', $original_before );

		$this->assertSame( $original_before, $before );
	}

	/**
	 * Makes a new query the main query, by default a WooCommerce product query. tear_down() restores the globals.
	 *
	 * @param string $wc_query The query's `wc_query` var.
	 * @param array  $args     The arguments the query was given, which WP_Query keeps in `query` and copies to
	 *                         `query_vars`.
	 * @return WP_Query
	 */
	private function main_product_query( string $wc_query = 'product_query', array $args = [] ) {
		$query             = new WP_Query();
		$query->query      = $args;
		$query->query_vars = $args;
		$query->set( 'wc_query', $wc_query );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Making it the main query, as go_to() does.
		$GLOBALS['wp_the_query'] = $query;

		return $query;
	}

	/**
	 * A FrontendPrices whose WooCommerce version check answers as given.
	 *
	 * @param bool $reads_local_params Whether WooCommerce reads wcp-{id}- params.
	 * @return WCPay\MultiCurrency\FrontendPrices
	 */
	private function frontend_prices_reading_local_filter_params( bool $reads_local_params ) {
		$frontend_prices = $this->getMockBuilder( WCPay\MultiCurrency\FrontendPrices::class )
			->setConstructorArgs( [ $this->mock_multi_currency, $this->mock_compatibility ] )
			->onlyMethods( [ 'collection_reads_local_filter_params' ] )
			->getMock();
		$frontend_prices->method( 'collection_reads_local_filter_params' )->willReturn( $reads_local_params );

		return $frontend_prices;
	}

	/**
	 * A Query Loop block whose query context is shaped like a Product Collection's.
	 *
	 * @param bool $inherit               Whether the collection inherits the main query.
	 * @param bool $is_product_collection Whether the block is a Product Collection.
	 * @return \WP_Block
	 */
	private function collection_block( bool $inherit = false, bool $is_product_collection = true ) {
		$block          = $this->createMock( \WP_Block::class );
		$block->context = [
			'query' => array_filter( [ 'isProductCollectionBlock' => $is_product_collection ] ) + [ 'inherit' => $inherit ],
		];

		return $block;
	}

	/**
	 * Sets a USD store and the shopper's selected currency on the mocked MultiCurrency.
	 *
	 * @param string $selected_code The selected currency code.
	 * @param string $rounding      The selected currency's rounding step; '0' rounds to its decimals.
	 * @param float  $rate          The selected currency's rate.
	 * @param float  $charm         The selected currency's charm pricing.
	 */
	private function use_price_filter_currencies( string $selected_code, string $rounding = '0', float $rate = 0.75, float $charm = 0.0 ) {
		$selected = new WCPay\MultiCurrency\Currency( $this->localization_service, $selected_code, $rate );
		$selected->set_rounding( $rounding );
		$selected->set_charm( $charm );
		$this->mock_multi_currency->method( 'get_default_currency' )->willReturn( new WCPay\MultiCurrency\Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR ) );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $selected );
	}

	/**
	 * Converts at 1 USD = $rate of the selected currency, without rounding, in both directions.
	 *
	 * @param float $rate The selected currency's rate.
	 */
	private function convert_price_filters_at_rate( float $rate = 0.75 ) {
		$this->mock_multi_currency->method( 'get_price' )->willReturnCallback( static fn( $value ) => (float) $value * $rate );
		$this->mock_multi_currency->method( 'get_raw_conversion' )->willReturnCallback( static fn( $amount ) => (float) $amount / $rate );
	}

	/**
	 * Turns taxes on, with one rate per tax class at every location. Classes other than the standard one are created,
	 * and tear_down() removes them.
	 *
	 * @param array $rates Percent rates by tax class slug, '' being the standard class.
	 */
	private function use_tax_rates( array $rates ) {
		add_filter( 'wc_tax_enabled', '__return_true' );
		foreach ( array_keys( $rates ) as $tax_class ) {
			if ( '' !== $tax_class ) {
				WC_Tax::create_tax_class( ucfirst( $tax_class ), $tax_class );
				$this->created_tax_classes[] = $tax_class;
			}
		}
		add_filter(
			'woocommerce_find_rates',
			static function ( $matched, $args ) use ( $rates ) {
				return isset( $rates[ $args['tax_class'] ] )
					? [
						1 => [
							'rate'     => $rates[ $args['tax_class'] ],
							'label'    => 'Tax',
							'shipping' => 'yes',
							'compound' => 'no',
						],
					]
					: [];
			},
			50,
			2
		);
	}

	/**
	 * Makes WooCommerce report the given currency, as a currency switcher's filter would.
	 *
	 * @param string $currency_code The currency code to report.
	 */
	private function report_woocommerce_currency( string $currency_code ) {
		$this->reported_currency_filter = static function () use ( $currency_code ) {
			return $currency_code;
		};
		add_filter( 'woocommerce_currency', $this->reported_currency_filter, 5 );
	}
}
