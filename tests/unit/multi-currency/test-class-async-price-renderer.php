<?php
/**
 * Class WCPay_Multi_Currency_Async_Price_Renderer_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\AsyncPriceRenderer;
use WCPay\MultiCurrency\MultiCurrency;

/**
 * AsyncPriceRenderer unit tests.
 */
class WCPay_Multi_Currency_Async_Price_Renderer_Tests extends WCPAY_UnitTestCase {

	/**
	 * Mock MultiCurrency.
	 *
	 * @var MultiCurrency|PHPUnit\Framework\MockObject\MockObject
	 */
	private $mock_multi_currency;

	/**
	 * The system under test.
	 *
	 * @var AsyncPriceRenderer
	 */
	private $renderer;

	/**
	 * Pre-test setup.
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_multi_currency = $this->createMock( MultiCurrency::class );

		$this->renderer = new AsyncPriceRenderer(
			$this->mock_multi_currency
		);
	}

	/**
	 * Test that wrap_price_with_skeleton produces correct HTML.
	 */
	public function test_wrap_price_with_skeleton_produces_correct_html() {
		$original_price_html = '<span class="woocommerce-Price-amount amount">$10.00</span>';
		$result              = $this->renderer->wrap_price_with_skeleton(
			$original_price_html,
			10.00,
			[],
			10.00,
			10.00
		);

		$this->assertStringContainsString( 'woocommerce-Price-amount', $result );
		$this->assertStringContainsString( 'wcpay-async-price', $result );
		$this->assertStringContainsString( 'data-wcpay-price="10"', $result );
		$this->assertStringContainsString( 'data-wcpay-price-type="product"', $result );
		// Skeleton is a <bdi> to match wc_price() structure.
		$this->assertStringContainsString( '<bdi class="wcpay-price-skeleton"></bdi>', $result );
		// Screen-reader placeholder for crawlers and a11y before JS loads.
		$this->assertStringContainsString( 'wcpay-price-placeholder', $result );
		$this->assertStringContainsString( 'screen-reader-text', $result );
		$this->assertStringContainsString( '$10.00', $result );
	}

	/**
	 * Test that init_hooks registers hooks when cache-optimized mode is active and no session exists.
	 */
	public function test_init_hooks_registers_hooks_when_conditions_met() {
		$this->mock_multi_currency
			->method( 'is_cache_optimized_mode' )
			->willReturn( true );
		$this->mock_multi_currency
			->method( 'has_active_session' )
			->willReturn( false );

		$this->renderer->init_hooks();

		$this->assertSame(
			999,
			has_filter( 'wc_price', [ $this->renderer, 'wrap_price_with_skeleton' ] )
		);
		$this->assertNotFalse(
			has_action( 'wp_enqueue_scripts', [ $this->renderer, 'enqueue_async_renderer' ] )
		);
	}

	/**
	 * Test that init_hooks does not hook when cache-optimized mode is not active.
	 */
	public function test_init_hooks_returns_early_when_not_cache_optimized() {
		$this->mock_multi_currency
			->method( 'is_cache_optimized_mode' )
			->willReturn( false );

		$this->renderer->init_hooks();

		$this->assertFalse(
			has_filter( 'wc_price', [ $this->renderer, 'wrap_price_with_skeleton' ] )
		);
	}

	/**
	 * Test that init_hooks does not hook when there is an active session.
	 */
	public function test_init_hooks_returns_early_with_active_session() {
		$this->mock_multi_currency
			->method( 'is_cache_optimized_mode' )
			->willReturn( true );
		$this->mock_multi_currency
			->method( 'has_active_session' )
			->willReturn( true );

		$this->renderer->init_hooks();

		$this->assertFalse(
			has_filter( 'wc_price', [ $this->renderer, 'wrap_price_with_skeleton' ] )
		);
	}

	/**
	 * Test that the price data attribute uses the unformatted price, not the
	 * locale-formatted $price parameter (which can contain commas).
	 */
	public function test_wrap_price_with_skeleton_uses_unformatted_price() {
		$result = $this->renderer->wrap_price_with_skeleton(
			'<span>25,99 €</span>',
			'25,99',  // Locale-formatted (European comma decimal).
			[],
			25.99,    // Unformatted float — this is what should appear in the attribute.
			25.99
		);

		$this->assertStringContainsString( 'data-wcpay-price="25.99"', $result );
		$this->assertStringNotContainsString( 'data-wcpay-price="25,99"', $result );
	}

	/**
	 * Test that enqueue_async_renderer registers the script and localizes the config.
	 */
	public function test_enqueue_async_renderer_localizes_config_data() {
		update_option( 'woocommerce_price_num_decimals', '3' );
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		update_option( 'woocommerce_currency_pos', 'right_space' );
		$force_chf = static function () {
			return Currency_Code::SWISS_FRANC;
		};
		$translate = static function ( $translated, $text, $domain ) {
			if ( 'woocommerce' !== $domain ) {
				return $translated;
			}

			return [
				'Original price was: %s.'        => 'Original amount: %1$s.',
				'Current price is: %s.'          => 'Current amount: %s.',
				'Price range: %1$s through %2$s' => 'Up to %2$s from %1$s',
			][ $text ] ?? $translated;
		};

		add_filter( 'woocommerce_currency', $force_chf, 901 );
		add_filter( 'gettext', $translate, 10, 3 );
		try {
			[ $config, $script_enqueued, $style_enqueued ] = $this->enqueue_renderer_assets();
		} finally {
			remove_filter( 'gettext', $translate, 10 );
			remove_filter( 'woocommerce_currency', $force_chf, 901 );
		}

		$this->assertSame( rest_url( 'wc/v3/payments/multi-currency/public/config' ), $config['apiUrl'] );
		$this->assertJsonStringEqualsJsonString(
			wp_json_encode(
				[
					'symbol'       => 'CHF',
					'decimals'     => 3,
					'decimal_sep'  => ',',
					'thousand_sep' => '.',
					'symbol_pos'   => 'right_space',
				]
			),
			wp_json_encode( $config['defaultCurrency'] )
		);
		$sr_text = $config['srText'];
		foreach ( [
			'sale_original' => 'CHF 40.50',
			'sale_current'  => 'CHF 19.00',
		] as $kind => $price ) {
			$sr_text[ $kind ] = preg_replace( '/%(?:1\$)?s/', $price, $sr_text[ $kind ], -1, $markers );
			$this->assertSame( 1, $markers );
		}
		$this->assertStringContainsString( '%1$s', $sr_text['range'] );
		$this->assertStringContainsString( '%2$s', $sr_text['range'] );
		$sr_text['range'] = strtr(
			$sr_text['range'],
			[
				'%1$s' => 'CHF 10.00',
				'%2$s' => 'CHF 55.00',
			]
		);
		$this->assertJsonStringEqualsJsonString(
			'{"sale_original":"Original amount: CHF 40.50.","sale_current":"Current amount: CHF 19.00.","range":"Up to CHF 55.00 from CHF 10.00"}',
			wp_json_encode( $sr_text )
		);
		$this->assertTrue( $script_enqueued );
		$this->assertTrue( $style_enqueued );
	}

	/**
	 * Test that enqueue_async_renderer decodes HTML entities in the currency symbol.
	 *
	 * get_woocommerce_currency_symbol() returns HTML entities (e.g. &euro; for EUR).
	 * The localized data must contain the decoded character, not the raw entity.
	 */
	public function test_enqueue_async_renderer_decodes_currency_symbol_entities() {
		$force_eur = static function () {
			return Currency_Code::EURO;
		};
		add_filter( 'woocommerce_currency', $force_eur, 901 );

		try {
			[ $config ] = $this->enqueue_renderer_assets();
		} finally {
			remove_filter( 'woocommerce_currency', $force_eur, 901 );
		}

		$this->assertSame( '€', $config['defaultCurrency']['symbol'] );
		$this->assertStringNotContainsString( '&#', wp_json_encode( $config ) );
	}

	/**
	 * Test that enqueue_async_renderer localizes the store currency code.
	 *
	 * wcpayAsyncCurrency.getCurrency() falls back to defaultCurrency before the
	 * config loads, so it needs the code as well as the formatting fields.
	 */
	public function test_enqueue_async_renderer_localizes_currency_code() {
		$force_eur = function () {
			return 'EUR';
		};
		add_filter( 'woocommerce_currency', $force_eur, 901 );

		wp_register_script( 'wcpay-multi-currency-async-renderer', false, [], '1.0', true );

		$this->mock_multi_currency
			->method( 'register_script_with_dependencies' )
			->willReturn( null );
		$this->mock_multi_currency
			->method( 'get_file_version' )
			->willReturn( '1.0' );

		$this->renderer->enqueue_async_renderer();

		$data = wp_scripts()->get_data( 'wcpay-multi-currency-async-renderer', 'data' );

		$this->assertStringContainsString( '"defaultCurrency":{"code":"EUR"', $data );

		remove_filter( 'woocommerce_currency', $force_eur, 901 );
	}

	/**
	 * Test that annotate_sale_price_sr_text adds data attributes to both screen-reader-text spans.
	 */
	public function test_annotate_sale_price_sr_text_adds_data_attributes() {
		$html = '<del aria-hidden="true"><span class="woocommerce-Price-amount amount"><bdi>$50.00</bdi></span></del>'
			. ' <span class="screen-reader-text">Original price was: $50.00.</span>'
			. ' <ins aria-hidden="true"><span class="woocommerce-Price-amount amount"><bdi>$35.00</bdi></span></ins>'
			. ' <span class="screen-reader-text">Current price is: $35.00.</span>';

		$result = $this->renderer->annotate_sale_price_sr_text( $html, '50', '35' );

		$this->assertStringContainsString( 'data-wcpay-sr-type="sale_original"', $result );
		$this->assertStringContainsString( 'data-wcpay-sr-price="50"', $result );
		$this->assertStringContainsString( 'data-wcpay-sr-type="sale_current"', $result );
		$this->assertStringContainsString( 'data-wcpay-sr-price="35"', $result );
	}

	/**
	 * Test that annotate_sale_price_sr_text passes through non-numeric prices.
	 */
	public function test_annotate_sale_price_sr_text_skips_non_numeric() {
		$html = '<span class="screen-reader-text">Original price was: Free.</span>';

		$result = $this->renderer->annotate_sale_price_sr_text( $html, 'Free', '0' );

		$this->assertStringNotContainsString( 'data-wcpay-sr-type', $result );
		$this->assertSame( $html, $result );
	}

	/**
	 * Test that annotate_price_range_sr_text adds data attributes.
	 */
	public function test_annotate_price_range_sr_text_adds_data_attributes() {
		$html = '<span class="woocommerce-Price-amount amount"><bdi>$10.00</bdi></span>'
			. ' &ndash; '
			. '<span class="woocommerce-Price-amount amount"><bdi>$30.00</bdi></span>'
			. ' <span class="screen-reader-text">Price range: $10.00 through $30.00</span>';

		$result = $this->renderer->annotate_price_range_sr_text( $html, '10', '30' );

		$this->assertStringContainsString( 'data-wcpay-sr-type="range"', $result );
		$this->assertStringContainsString( 'data-wcpay-sr-price-from="10"', $result );
		$this->assertStringContainsString( 'data-wcpay-sr-price-to="30"', $result );
	}

	/**
	 * Test that annotate_price_range_sr_text passes through non-numeric prices.
	 */
	public function test_annotate_price_range_sr_text_skips_non_numeric() {
		$html = '<span class="screen-reader-text">Price range: Free through $30.00</span>';

		$result = $this->renderer->annotate_price_range_sr_text( $html, 'Free', '30' );

		$this->assertStringNotContainsString( 'data-wcpay-sr-type', $result );
		$this->assertSame( $html, $result );
	}

	/**
	 * Test that init_hooks registers sale and range filters.
	 */
	public function test_init_hooks_registers_sale_and_range_filters() {
		$this->mock_multi_currency
			->method( 'is_cache_optimized_mode' )
			->willReturn( true );
		$this->mock_multi_currency
			->method( 'has_active_session' )
			->willReturn( false );

		$this->renderer->init_hooks();

		$this->assertSame(
			999,
			has_filter( 'woocommerce_format_sale_price', [ $this->renderer, 'annotate_sale_price_sr_text' ] )
		);
		$this->assertSame(
			999,
			has_filter( 'woocommerce_format_price_range', [ $this->renderer, 'annotate_price_range_sr_text' ] )
		);
	}


	/**
	 * Test that annotate_sale_price_sr_text does not annotate wcpay-price-placeholder spans.
	 */
	public function test_annotate_sale_price_sr_text_ignores_placeholder_spans() {
		$html = '<span class="screen-reader-text wcpay-price-placeholder">$50.00</span>'
			. ' <span class="screen-reader-text">Original price was: $50.00.</span>';

		$result = $this->renderer->annotate_sale_price_sr_text( $html, '50', '35' );

		// The placeholder span should remain unchanged.
		$this->assertStringContainsString( '<span class="screen-reader-text wcpay-price-placeholder">', $result );
		// The real screen-reader-text span should be annotated.
		$this->assertStringContainsString( 'data-wcpay-sr-type="sale_original"', $result );
	}

	/**
	 * Clean up after tests.
	 */
	public function tear_down() {
		delete_option( '_wcpay_feature_mc_cache_optimized' );
		parent::tear_down();
	}

	/**
	 * Capture the localized data and enqueue state without altering the caller's asset registries.
	 *
	 * @return array
	 */
	private function enqueue_renderer_assets(): array {
		$handle     = 'wcpay-multi-currency-async-renderer';
		$registries = [
			'wp_scripts' => 'wp_scripts',
			'wp_styles'  => 'wp_styles',
		];
		$original   = array_intersect_key( $GLOBALS, $registries );
		try {
			foreach ( $registries as $key => $get_registry ) {
				$registry = clone $get_registry();
				$registry->dequeue( $handle );
				$registry->remove( $handle );
				$GLOBALS[ $key ] = $registry;
			}

			$currencies = new MultiCurrency(
				WC_Payments::get_settings_service(),
				WC_Payments::get_payments_api_client(),
				WC_Payments::get_account_service(),
				WC_Payments::get_localization_service(),
				WC_Payments::get_database_cache()
			);
			$renderer   = new AsyncPriceRenderer( $currencies );
			$renderer->enqueue_async_renderer();

			$data = wp_scripts()->get_data( $handle, 'data' );
			$this->assertSame( 1, preg_match( '/^\s*var\s+wcpayAsyncPriceConfig\s*=\s*(.*?);\s*$/s', (string) $data, $match ) );

			return [
				json_decode( $match[1], true ),
				wp_script_is( $handle, 'enqueued' ),
				wp_style_is( $handle, 'enqueued' ),
			];
		} finally {
			foreach ( array_keys( $registries ) as $key ) {
				if ( array_key_exists( $key, $original ) ) {
					$GLOBALS[ $key ] = $original[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}
}
