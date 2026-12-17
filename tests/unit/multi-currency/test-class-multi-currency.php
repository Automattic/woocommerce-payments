<?php
/**
 * Class WCPay_Multi_Currency_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Country_Code;
use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\FrontendCurrencies;
use WCPay\MultiCurrency\FrontendPrices;
use WCPay\MultiCurrency\Geolocation;
use WCPay\MultiCurrency\Utils;
use WCPay\MultiCurrency\CachingEnvironment;
use WCPay\MultiCurrency\Exceptions\InvalidCurrencyException;
use WCPay\MultiCurrency\Exceptions\InvalidCurrencyRateException;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyAccountInterface;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyApiClientInterface;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyCacheInterface;
use WCPay\MultiCurrency\Interfaces\MultiCurrencySettingsInterface;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\MultiCurrency\Settings;
use WCPay\MultiCurrency\SettingsOnboardCta;

/**
 * WCPay\MultiCurrency\MultiCurrency unit tests.
 */
class WCPay_Multi_Currency_Tests extends WCPAY_UnitTestCase {
	const LOGGED_IN_USER_ID             = 1;
	const ENABLED_CURRENCIES_OPTION     = 'wcpay_multi_currency_enabled_currencies';
	const CART_PRODUCT_PRICE            = 100;
	const STORE_CURRENCY_CART_TOTAL     = '100.00';
	const POST_SAVE_TOTAL_ADJUSTMENT    = 1;
	const POST_SAVE_ADJUSTMENT_PRIORITY = 5000;
	const OTHER_CART_SAVE_PRIORITY      = 1500;
	const CACHED_SHIPPING_RATES_KEY     = 'shipping_for_package_0';
	const CACHED_SHIPPING_RATES         = [ 'package_hash' => 'wc_ship_cached' ];
	const REBUILT_SHIPPING_RATES        = [ 'package_hash' => 'wc_ship_rebuilt' ];
	const FAILING_FEE_MESSAGE           = 'Fee service unavailable';
	const STORE_API_CART_ROUTE          = '/wc/store/v1/cart';
	const STOREFRONT_REQUEST_URI        = '/shop/';
	const STORE_API_CHECKOUT_URI        = '/wp-json/wc/store/v1/checkout';
	const OTHER_CURRENCY_ORDER_TOTAL    = '10.55';
	const PAYMENT_WC_AJAX_ACTION        = 'ppc-create-order';
	const FRAGMENTS_WC_AJAX_ACTION      = 'get_refreshed_fragments';
	const FRAGMENTS_RECALCULATED_KEY    = 'wcpay_stale_totals_fragments_recalculated';
	const RENEWAL_SUBSCRIPTION_ID       = 404;

	/**
	 * Mock enabled currencies.
	 *
	 * @var array
	 */
	private $mock_enabled_currencies = [ 'USD', 'CAD', 'GBP', 'BIF' ];

	/**
	 * @var int
	 */
	private $timestamp_for_testing;

	/**
	 * Mock available currencies with their rates.
	 *
	 * @var array
	 */
	private $mock_available_currencies = [
		'USD' => 1,
		'CAD' => 1.206823,
		'GBP' => 0.708099,
		'EUR' => 0.826381,
		'CDF' => 2000,
		'BIF' => 1974, // Zero decimal currency.
		'CLP' => 706.8, // Zero decimal currency.
	];

	/**
	 * Mock cached currencies return array
	 *
	 * @var array
	 */
	private $mock_cached_currencies;

	/**
	 * MultiCurrency instance.
	 *
	 * @var MultiCurrency
	 */
	private $multi_currency;

	/**
	 * Mock of the API client.
	 *
	 * @var MultiCurrencyApiClientInterface
	 */
	private $mock_api_client;

	/**
	 * Mock of the MultiCurrencyAccountInterface.
	 *
	 * @var MultiCurrencyAccountInterface&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $mock_account;

	/**
	 * Mock of the WC_Payments_Localization_Service.
	 *
	 * @var WC_Payments_Localization_Service
	 */
	private $localization_service;

	/**
	 * Mock of MultiCurrencyCacheInterface.
	 *
	 * @var MultiCurrencyCacheInterface;
	 */
	private $mock_cache;

	/**
	 * Mock of MultiCurrencySettingsInterface.
	 *
	 * @var MultiCurrencySettingsInterface;
	 */
	private $mock_settings;

	/**
	 * Mock of Utils.
	 *
	 * @var Utils;
	 */
	private $mock_utils;

	/**
	 * Server and request parameters before the test sets its request context.
	 *
	 * @var array|null
	 */
	private $original_request_context;

	/**
	 * The incoming session while a cart fixture uses its own session data.
	 *
	 * @var WC_Session|null
	 */
	private $original_cart_session;

	public function set_up() {
		parent::set_up();

		$this->original_request_context = [ $_SERVER, $_GET, $_POST, $_REQUEST ];

		// Isolate the cache-mode auto-detection state per test. Other suites (e.g. the WC_Payments
		// upgrade test) fire woocommerce_woocommerce_payments_updated, which runs the cache
		// auto-detect migration and can leave wcpay_multi_currency_cache_autodetect_done set.
		delete_option( 'wcpay_multi_currency_rendering_mode' );
		delete_option( 'wcpay_multi_currency_cache_autodetect_done' );
		delete_option( 'wcpay_multi_currency_cache_recommendation_dismissed' );

		$this->localization_service = WC_Payments::get_localization_service();

		$this->mock_currency_settings(
			'GBP',
			[
				'price_charm'    => '-0.1',
				'price_rounding' => '0.50',
			]
		);

		$this->timestamp_for_testing = strtotime( 'today midnight' );

		$this->mock_cached_currencies = [
			'currencies' => $this->mock_available_currencies,
			'updated'    => $this->timestamp_for_testing,
			'expires'    => $this->timestamp_for_testing + DAY_IN_SECONDS,
		];

		update_option( self::ENABLED_CURRENCIES_OPTION, $this->mock_enabled_currencies );

		$this->init_multi_currency();
	}

	/** A getter before session creation must not prevent later price hooks. */
	public function test_early_getter_before_session_preserves_price_hooks() {
		remove_filter( 'woocommerce_product_get_price', [ $this->multi_currency->get_frontend_prices(), 'get_product_price_string' ], 99 );
		$this->mock_currency_settings(
			'CAD',
			[
				'price_rounding' => '0',
				'price_charm'    => '0',
			]
		);
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, 'cache' );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		$this->init_multi_currency( null, true, null, null, null, false );
		$session = WC()->session;
		try {
			WC()->session = null;
			$this->multi_currency->get_default_currency();
			// A direct read before the session exists caches the store currency as unselected.
			$this->assertSame( 'USD', $this->multi_currency->get_frontend_currencies()->get_woocommerce_currency() );
			$this->assertStringContainsString( 'wcpay-async-price', wc_price( 10 ) );
			$this->assertFalse( has_filter( 'woocommerce_product_get_price', [ $this->multi_currency->get_frontend_prices(), 'get_product_price_string' ] ) );
			$active = $this->createMock( WC_Session_Handler::class );
			$active->method( 'has_session' )->willReturn( true );
			$active->method( 'get' )->willReturn( 'CAD' );
			WC()->session = $active;
			$this->multi_currency->init();
			$this->assertStringNotContainsString( 'wcpay-async-price', wc_price( 10 ) );
			$this->assertSame( 99, has_filter( 'woocommerce_product_get_price', [ $this->multi_currency->get_frontend_prices(), 'get_product_price_string' ] ) );
			$product = new WC_Product_Simple();
			$product->set_price( 10 );
			foreach ( [ 1, 2 ] as $repeat ) {
				$this->multi_currency->init();
				$this->assertSame( 'CAD', get_woocommerce_currency(), 'Initialization ' . $repeat );
				$this->assertEquals( 12.07, (float) $product->get_price() );
				$this->assertStringContainsString( '12.07', wc_price( $product->get_price() ) );
				$this->assertStringNotContainsString( 'wcpay-async-price', wc_price( $product->get_price() ) );
			}
		} finally {
			WC()->session = $session;
			$this->remove_currency_settings_mock( 'CAD', [ 'price_rounding', 'price_charm' ] );
		}
	}

	/** Outside cache-optimized mode, a repeated init() must leave the registered hooks alone. */
	public function test_repeated_init_outside_cache_mode_leaves_hooks_alone() {
		$prices = $this->multi_currency->get_frontend_prices();
		remove_filter( 'woocommerce_product_get_price', [ $prices, 'get_product_price_string' ], 99 );
		$this->multi_currency->init();
		$this->assertFalse( has_filter( 'woocommerce_product_get_price', [ $prices, 'get_product_price_string' ] ) );
	}

	/** An early getter followed by scheduled init must not register a second converter. */
	public function test_early_getter_then_init_registers_one_analytics_converter() {
		update_option( '_wcpay_feature_customer_multi_currency', '1' );
		$this->init_multi_currency( null, true, null, null, null, false );
		$count  = static function () {
			global $wp_filter;
			$total = 0;
			foreach ( $wp_filter['woocommerce_analytics_update_order_stats_data']->callbacks ?? [] as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					if ( is_array( $function ) && $function[0] instanceof \WCPay\MultiCurrency\Analytics && 'update_order_stats_data' === $function[1] ) {
						++$total;
					}
				}
			}
			return $total;
		};
		$before = $count();
		$this->multi_currency->get_default_currency();
		$this->assertSame( $before + 1, $count() );
		$this->multi_currency->init();
		$this->assertSame( $before + 1, $count() );
	}

	/** Repeated initialization must preserve the historical amount on import and rebuild. */
	public function test_reinitialized_analytics_import_and_rebuild_convert_once() {
		global $wpdb;
		$currency = get_option( 'woocommerce_currency' );
		$order    = new WC_Order();
		try {
			update_option( 'woocommerce_currency', 'EUR' );
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->get_default_currency();
			$this->multi_currency->init();
			$order->set_currency( 'GBP' );
			$order->set_total( 36 );
			$order->set_status( 'completed' );
			$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', 'EUR' );
			$order->update_meta_data( '_wcpay_multi_currency_order_exchange_rate', '0.85' );
			$order->update_meta_data( '_wcpay_multi_currency_stripe_exchange_rate', '1.16388' );
			$order->save();

			foreach ( [ 'initial import', 'historical rebuild' ] as $phase ) {
				$wpdb->delete( $wpdb->prefix . 'wc_order_stats', [ 'order_id' => $order->get_id() ], [ '%d' ] );
				\Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore::sync_order( $order->get_id() );
				$row = $wpdb->get_row( $wpdb->prepare( "SELECT total_sales, net_total FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $order->get_id() ), ARRAY_A );
				$this->assertNotNull( $row, $phase );
				$this->assertEquals( 41.90, (float) $row['total_sales'], $phase );
				$this->assertEquals( 41.90, (float) $row['net_total'], $phase );
				$persisted = wc_get_order( $order->get_id() );
				$this->assertSame( 'GBP', $persisted->get_currency(), $phase );
				$this->assertEquals( 36, (float) $persisted->get_total(), $phase );
			}
		} finally {
			if ( $order->get_id() ) {
				$order->delete( true );
			}
			update_option( 'woocommerce_currency', $currency );
		}
	}

	/** Initialization reads every enabled currency's charm, rounding and rate type with one query. */
	public function test_init_reads_the_enabled_currency_settings_with_one_query() {
		if ( ! function_exists( 'wp_prime_option_caches' ) ) {
			$this->markTestSkipped( 'Before WordPress 6.4 each setting keeps its own query: wp_prime_option_caches() does not exist.' );
		}

		$this->init_multi_currency( null, true, null, null, null, false );
		wp_cache_flush();
		$single_reads = 0;
		$batch_reads  = 0;
		$record       = static function ( $query ) use ( &$single_reads, &$batch_reads ) {
			if ( preg_match( "/option_name = 'wcpay_multi_currency_(price_charm|price_rounding|exchange_rate)_/", $query ) ) {
				++$single_reads;
			} elseif ( preg_match( "/option_name IN \(.*'wcpay_multi_currency_(price_charm|price_rounding|exchange_rate)_/s", $query ) ) {
				++$batch_reads;
			}
			return $query;
		};

		add_filter( 'query', $record );
		try {
			$this->multi_currency->init();
		} finally {
			remove_filter( 'query', $record );
		}

		$this->assertSame( 0, $single_reads );
		$this->assertSame( 1, $batch_reads );
	}


	public function tear_down() {
		WC()->session->__unset( MultiCurrency::CURRENCY_SESSION_KEY );
		WC()->session->__unset( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );
		WC()->session->__unset( MultiCurrency::CART_TOTALS_CURRENCY_SESSION_KEY );
		WC()->session->__unset( MultiCurrency::CART_TOTALS_HASH_SESSION_KEY );
		WC()->session->__unset( 'cart_totals' );
		WC()->session->__unset( self::FRAGMENTS_RECALCULATED_KEY );
		remove_all_filters( 'wcpay_multi_currency_apply_charm_only_to_products' );
		remove_all_filters( 'wcpay_multi_currency_available_currencies' );
		remove_all_filters( 'wcpay_multi_currency_override_selected_currency' );
		remove_all_filters( 'woocommerce_currency' );
		remove_all_filters( 'woocommerce_geolocate_ip' );
		remove_all_filters( 'stylesheet' );

		delete_user_meta( self::LOGGED_IN_USER_ID, MultiCurrency::CURRENCY_META_KEY );
		wp_set_current_user( 0 );

		$this->remove_currency_settings_mock( 'GBP', [ 'price_charm', 'price_rounding', 'manual_rate', 'exchange_rate' ] );
		delete_option( self::ENABLED_CURRENCIES_OPTION );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'no' );
		delete_option( '_wcpay_feature_mc_cache_optimized' );
		delete_option( 'wcpay_multi_currency_rendering_mode' );
		delete_option( 'wcpay_multi_currency_cache_autodetect_done' );
		delete_option( 'wcpay_multi_currency_cache_recommendation_dismissed' );
		delete_option( '_wcpay_feature_customer_multi_currency' );
		delete_option( 'wcpay_multi_currency_store_currency' );
		Utils::set_matched_store_api_route( false );
		WC()->cart->empty_cart();
		WC_Subscriptions::set_wcs_get_subscription( null );

		if ( null !== $this->original_request_context ) {
			[ $_SERVER, $_GET, $_POST, $_REQUEST ] = $this->original_request_context;
		}

		try {
			parent::tear_down();
		} finally {
			if ( null !== $this->original_cart_session ) {
				WC()->session                = $this->original_cart_session;
				$this->original_cart_session = null;
			}
		}
	}

	public function test_available_currencies_uses_wc_currencies_when_cached_account_is_unavailable() {
		$this->mock_account->method( 'get_cached_account_data' )->willReturn( false );
		$this->mock_account->method( 'get_account_customer_supported_currencies' )->willReturn( [] );
		$this->init_multi_currency( null, true, $this->mock_account );

		$expected_currencies  = array_keys( get_woocommerce_currencies() );
		$available_currencies = array_keys( $this->multi_currency->get_available_currencies() );

		sort( $expected_currencies );
		sort( $available_currencies );
		$this->assertSame( $expected_currencies, $available_currencies );
	}

	public function test_registers_settings_with_account() {
		$this->init_multi_currency( null, true );
		$result = $this->multi_currency->init_settings_pages( [] );

		$this->assertInstanceOf( Settings::class, $result[0] );
	}

	public function test_registers_onboarding_cta_as_settings_when_no_account() {
		$this->init_multi_currency( null, false );
		$result = $this->multi_currency->init_settings_pages( [] );

		$this->assertInstanceOf( SettingsOnboardCta::class, $result[0] );
	}

	public function test_available_currencies_uses_wc_currencies_when_stripe_account_has_no_customer_supported_currencies() {
		$this->mock_account->method( 'get_cached_account_data' )->willReturn( [ 'account_id' => 'acct' ] );
		$this->mock_account->method( 'get_account_customer_supported_currencies' )->willReturn( [] );
		$this->init_multi_currency( null, true, $this->mock_account );

		$expected_currencies  = array_keys( get_woocommerce_currencies() );
		$available_currencies = array_keys( $this->multi_currency->get_available_currencies() );

		sort( $expected_currencies );
		sort( $available_currencies );
		$this->assertSame( $expected_currencies, $available_currencies );
	}

	public function test_available_currencies_uses_only_customer_supported_currencies_when_enabled_in_wc() {
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
		$account = $this->getMockBuilder( WC_Payments_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'is_provider_connected' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn(
			[
				'account_id'          => 'acct',
				'customer_currencies' => [ 'supported' => [ 'cad', 'random', 'brl' ] ],
			]
		);
		$this->init_multi_currency( null, true, $account );

		$available_currencies = array_keys( $this->multi_currency->get_available_currencies() );
		sort( $available_currencies );

		$this->assertSame( [ 'BRL', 'CAD', 'USD' ], $available_currencies );
	}

	public function test_get_available_currencies_adds_store_currency() {
		// Use a real WooCommerce currency that is not in the mock Stripe account currencies.
		update_option( 'woocommerce_currency', 'JPY' );

		$this->init_multi_currency();

		$default_currency = $this->multi_currency->get_available_currencies()['JPY'];

		$this->assertSame( 'JPY', $default_currency->get_code() );
		$this->assertSame( 1.0, $default_currency->get_rate() );
	}

	public function test_get_available_currencies_uses_store_currency_when_woocommerce_currency_is_filtered() {
		update_option( 'woocommerce_currency', 'USD' );
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => 'EUR', 999 );

		$mock_account = $this->createMock( MultiCurrencyAccountInterface::class );
		$mock_account
			->method( 'get_cached_account_data' )
			->willReturn( [ 'id' => 'acct' ] );
		$mock_account
			->method( 'get_account_customer_supported_currencies' )
			->willReturn( [ 'usd', 'cad' ] );

		$this->init_multi_currency( null, true, $mock_account );

		$available_currencies = $this->multi_currency->get_available_currencies();

		$this->assertArrayHasKey( 'USD', $available_currencies );
		$this->assertArrayNotHasKey( 'EUR', $available_currencies );
		$this->assertSame( 'USD', $available_currencies['USD']->get_code() );
		$this->assertSame( 1.0, $available_currencies['USD']->get_rate() );
	}

	public function test_get_default_currency_uses_store_currency_when_woocommerce_currency_is_filtered() {
		update_option( 'woocommerce_currency', 'USD' );
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => 'EUR', 999 );

		$this->init_multi_currency();

		$this->assertSame( 'USD', $this->multi_currency->get_default_currency()->get_code() );
		$this->assertTrue( $this->multi_currency->get_default_currency()->get_is_default() );
	}

	public function test_available_currencies_can_be_filtered() {
		add_filter(
			'wcpay_multi_currency_available_currencies',
			function ( $available_currencies ) {
				// Remove BRL from the list of currencies.
				return array_filter(
					$available_currencies,
					function ( $currency ) {
						return 'BRL' !== $currency;
					}
				);
			}
		);

		$this->assertArrayHasKey( 'BRL', $this->multi_currency->get_available_currencies() );

		$this->init_multi_currency();

		$this->assertArrayNotHasKey( 'BRL', $this->multi_currency->get_available_currencies() );
	}

	public function test_get_enabled_currencies_returns_correctly() {
		$mock_currencies = [
			'USD' => 1,
			'CAD' => 1.206823,
			'GBP' => 0.708099,
			'BIF' => 1974,
		];

		$expected = [];
		foreach ( $mock_currencies as $code => $rate ) {
			$currency = new WCPay\MultiCurrency\Currency( $this->localization_service, $code, $rate );
			$currency->set_charm( 0.00 );
			$currency->set_rounding( '1.00' );
			$currency->set_last_updated( $this->timestamp_for_testing );
			$expected[ $currency->get_code() ] = $currency;
		}

		$expected['GBP']->set_charm( '-0.1' );
		$expected['GBP']->set_rounding( '0.50' );
		// Zero-decimal currencies should default to rounding = 100.
		$expected['BIF']->set_rounding( '100' );

		$this->assertEquals( $expected, $this->multi_currency->get_enabled_currencies() );
	}

	public function test_get_enabled_currencies_returns_sorted_currencies() {
		$expected = [ 'USD', 'BIF', 'CAD', 'GBP' ];
		$this->assertSame( $expected, array_keys( $this->multi_currency->get_enabled_currencies() ) );
	}

	public function test_set_enabled_currencies_properly_saves_currencies() {
		// Arrange: Set the currencies to change to.
		$currencies = [ 'USD', 'EUR', 'GBP', 'CLP' ];

		// Assert: Confirm the currencies are the default currencies.
		$this->assertSame( $this->mock_enabled_currencies, get_option( self::ENABLED_CURRENCIES_OPTION ) );

		// Act: Set the currencies.
		$this->multi_currency->set_enabled_currencies( $currencies );

		// Assert: Confirm the currencies were updated.
		$this->assertSame( $currencies, get_option( self::ENABLED_CURRENCIES_OPTION ) );
	}

	public function test_set_enabled_currencies_exits_if_currencies_not_array() {
		// Arrange: Set the currencies to change to.
		$currencies = 'banana';

		// Act: Set the currencies.
		$this->multi_currency->set_enabled_currencies( $currencies );

		// Assert: Confirm the currencies have not been updated from the default currencies.
		$this->assertSame( $this->mock_enabled_currencies, get_option( self::ENABLED_CURRENCIES_OPTION ) );
	}

	public function test_set_enabled_currencies_exits_if_currencies_array_empty() {
		// Arrange: Set the currencies to change to.
		$currencies = [];

		// Act: Set the currencies.
		$this->multi_currency->set_enabled_currencies( $currencies );

		// Assert: Confirm the currencies have not been updated from the default currencies.
		$this->assertSame( $this->mock_enabled_currencies, get_option( self::ENABLED_CURRENCIES_OPTION ) );
	}

	public function test_set_enabled_currencies_throws_exception_on_unavailable_currency() {
		// Arrange: Set the currencies to change to.
		$currencies = [ 'USD', 'EUR', 'GBP', 'banana' ];

		try {
			// Act: Set the currencies.
			$this->multi_currency->set_enabled_currencies( $currencies );
			$this->fail( 'Expected an InvalidCurrencyException.' );
		} catch ( InvalidCurrencyException $e ) {
			$this->assertSame( 'Invalid currency passed to set_enabled_currencies: banana', $e->getMessage() );
		}

		// Assert: Confirm the currencies have not been updated from the default currencies.
		$this->assertSame( $this->mock_enabled_currencies, get_option( self::ENABLED_CURRENCIES_OPTION ) );
	}

	public function test_set_enabled_currencies_triggers_removing_currency_settings() {
		update_option( 'wcpay_multi_currency_exchange_rate_bif', 'manual' );
		update_option( 'wcpay_multi_currency_manual_rate_bif', '2' );
		update_option( 'wcpay_multi_currency_price_rounding_bif', '10.00' );
		update_option( 'wcpay_multi_currency_price_charm_bif', '-0.05' );
		$currencies = [ 'USD', 'CAD', 'GBP' ];
		$this->multi_currency->set_enabled_currencies( $currencies );
		$this->assertFalse( get_option( 'wcpay_multi_currency_exchange_rate_bif' ) );
		$this->assertFalse( get_option( 'wcpay_multi_currency_manual_rate_bif' ) );
		$this->assertFalse( get_option( 'wcpay_multi_currency_price_rounding_bif' ) );
		$this->assertFalse( get_option( 'wcpay_multi_currency_price_charm_bif' ) );
	}

	public function test_enabled_but_unavailable_currencies_are_skipped() {
		update_option( self::ENABLED_CURRENCIES_OPTION, [ 'RANDOM_CURRENCY', 'USD' ] );

		$this->init_multi_currency();

		$this->assertSame( [ 'USD' ], array_keys( $this->multi_currency->get_enabled_currencies() ) );
	}

	public function test_get_selected_currency_returns_default_currency_for_empty_session_and_user() {
		$this->assertSame( get_woocommerce_currency(), $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_get_explicit_selected_currency_returns_null_for_empty_session_and_user() {
		$this->assertNull( $this->multi_currency->get_explicit_selected_currency() );
	}

	public function test_get_explicit_selected_currency_returns_null_for_invalid_session_currency() {
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, 'UNSUPPORTED_CURRENCY' );

		$this->assertNull( $this->multi_currency->get_explicit_selected_currency() );
	}

	public function test_get_explicit_selected_currency_does_not_replace_a_session_of_another_class() {
		$session = WC()->session;
		$session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		// The Store API filters the session handler class when a Cart-Token is present.
		$other_session_class = get_class( new class() extends WC_Session_Handler {} );
		$filter              = function () use ( $other_session_class ) {
			return $other_session_class;
		};
		add_filter( 'woocommerce_session_handler', $filter );

		try {
			$currency = $this->multi_currency->get_explicit_selected_currency();

			$this->assertSame( $session, WC()->session );
			$this->assertSame( 'GBP', $currency->get_code() );
		} finally {
			remove_filter( 'woocommerce_session_handler', $filter );
			WC()->session = $session;
		}
	}

	public function test_store_api_batch_labels_the_cart_with_the_currency_of_its_amounts() {
		$session = WC()->session;
		$product = WC_Helper_Product::create_simple_product();
		$session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::BURUNDIAN_FRANC );

		// The Store API filters the session handler class when a Cart-Token is present.
		$other_session_class = get_class( new class() extends WC_Session_Handler {} );
		$filter              = function () use ( $other_session_class ) {
			return $other_session_class;
		};
		add_filter( 'woocommerce_session_handler', $filter );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/batch' );
		$nonce   = wp_create_nonce( 'wc_store_api' );
		$request->set_header( 'Nonce', $nonce );
		$request->set_param(
			'requests',
			[
				[
					'path'    => '/wc/store/v1/cart/add-item',
					'headers' => [ 'Nonce' => $nonce ],
					'body'    => [
						'id'       => $product->get_id(),
						'quantity' => 1,
					],
				],
			]
		);

		try {
			$response = $this->with_rest_server(
				static function ( WP_REST_Server $server ) use ( $request ) {
					return $server->dispatch( $request );
				}
			);
			$totals   = $response->get_data()['responses'][0]['body']['totals'];

			$this->assertSame( 'BIF', $totals->currency_code );
			$this->assertSame( '19800', $totals->total_price );
		} finally {
			remove_filter( 'woocommerce_session_handler', $filter );
			WC()->session = $session;
			WC()->cart->empty_cart();
		}
	}

	public function test_get_explicit_selected_currency_ignores_stored_code_when_only_store_currency_is_enabled() {
		// Not connected: only the store currency is enabled, so nothing could have been selected.
		$this->init_multi_currency( null, false );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::UNITED_STATES_DOLLAR );

		$this->assertSame( [ 'USD' ], array_keys( $this->multi_currency->get_enabled_currencies() ) );
		$this->assertNull( $this->multi_currency->get_explicit_selected_currency() );
	}

	public function test_get_explicit_selected_currency_honours_stored_store_currency_with_two_enabled_currencies() {
		update_option( self::ENABLED_CURRENCIES_OPTION, [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::POUND_STERLING ] );
		$this->init_multi_currency();
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::UNITED_STATES_DOLLAR );

		$this->assertSame( [ 'USD', 'GBP' ], array_keys( $this->multi_currency->get_enabled_currencies() ) );
		$this->assertSame( 'USD', $this->multi_currency->get_explicit_selected_currency()->get_code() );
	}

	/**
	 * Only the Subscriptions compatibility's own override keeps a currency the merchant has disabled. A disabled code
	 * from any other source (another plugin, the REST `?currency=` parameter) still counts for nothing.
	 *
	 * @dataProvider provider_disabled_currency_override_sources
	 */
	public function test_get_explicit_selected_currency_keeps_a_disabled_currency_only_for_a_subscription_cart( bool $from_subscription_cart, $expected ) {
		remove_all_filters( 'wcpay_multi_currency_override_selected_currency' );
		$this->assertArrayNotHasKey( 'EUR', $this->multi_currency->get_enabled_currencies() );

		if ( $from_subscription_cart ) {
			$this->put_subscription_renewal_in_cart( Currency_Code::EURO );
		} else {
			$this->multi_currency->get_compatibility()->init_compatibility_classes();
			add_filter( 'wcpay_multi_currency_override_selected_currency', fn() => Currency_Code::EURO );
		}

		$currency = $this->multi_currency->get_explicit_selected_currency();

		$this->assertSame( $expected, $currency ? $currency->get_code() : null );
	}

	public function provider_disabled_currency_override_sources(): array {
		return [
			'subscription cart'       => [ true, 'EUR' ],
			'another override source' => [ false, null ],
		];
	}

	/**
	 * A disabled currency kept for a subscription cart has only its fetched rate, so without one the cart's other
	 * prices would be converted at the 1.0 placeholder. It falls back like a stored selection without a rate.
	 */
	public function test_get_explicit_selected_currency_drops_a_disabled_subscription_currency_without_rate() {
		unset( $this->mock_cached_currencies['currencies'][ Currency_Code::EURO ] );
		$this->init_multi_currency();
		$this->assertArrayNotHasKey( 'EUR', $this->multi_currency->get_enabled_currencies() );
		$this->put_subscription_renewal_in_cart( Currency_Code::EURO );

		$this->assertNull( $this->multi_currency->get_explicit_selected_currency() );
		$this->assertSame( 'USD', $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_get_selected_currency_does_not_trigger_null_offset_deprecation_without_stored_currency() {
		// Regression test for WOOPMNT-6238. With no currency stored for the user or
		// session, the resolved currency code is null. Subscripting the enabled
		// currencies array with that null key is deprecated as of PHP 8.5. This suite
		// does not convert deprecations to exceptions, so assert the absence explicitly.
		$null_offset_deprecations = [];
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Scoped handler asserting the absence of a deprecation; restored in finally below.
		set_error_handler(
			function ( $errno, $errstr ) use ( &$null_offset_deprecations ) {
				if ( false !== strpos( $errstr, 'null as an array offset' ) ) {
					$null_offset_deprecations[] = $errstr;
					return true;
				}
				return false;
			},
			E_DEPRECATED
		);

		try {
			$selected_code = $this->multi_currency->get_selected_currency()->get_code();
		} finally {
			restore_error_handler();
		}

		$this->assertSame( get_woocommerce_currency(), $selected_code );
		$this->assertSame(
			[],
			$null_offset_deprecations,
			'get_selected_currency() must not use null as an array offset when no currency is stored.'
		);
	}

	public function test_get_selected_currency_returns_default_currency_for_invalid_session_currency() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'UNSUPPORTED_CURRENCY' );

		$this->assertSame( get_woocommerce_currency(), $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_get_selected_currency_returns_default_currency_for_invalid_user_currency() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		update_user_meta( self::LOGGED_IN_USER_ID, WCPay\MultiCurrency\MultiCurrency::CURRENCY_META_KEY, 'UNSUPPORTED_CURRENCY' );

		$this->assertSame( get_woocommerce_currency(), $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_get_selected_currency_returns_currency_from_session() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );

		$this->assertSame( 'GBP', $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_get_selected_currency_returns_currency_from_user() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		update_user_meta( self::LOGGED_IN_USER_ID, WCPay\MultiCurrency\MultiCurrency::CURRENCY_META_KEY, 'GBP' );

		$this->assertSame( 'GBP', $this->multi_currency->get_selected_currency()->get_code() );
	}

	/**
	 * @dataProvider provider_selected_currency_while_rates_are_unavailable
	 */
	public function test_get_selected_currency_while_rates_are_unavailable( array $settings, string $expected_code, float $expected_price ) {
		$this->mock_currency_settings( Currency_Code::POUND_STERLING, $settings );
		$this->mock_cached_currencies = null;
		$this->init_multi_currency();
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		$this->assertSame( $expected_code, $this->multi_currency->get_selected_currency()->get_code() );
		$this->assertSame( $expected_price, $this->multi_currency->get_price( 10, 'exchange_rate' ) );
		$this->assertArrayHasKey( 'GBP', $this->multi_currency->get_enabled_currencies() );
	}

	public function provider_selected_currency_while_rates_are_unavailable(): array {
		return [
			'automatic rate, none fetched' => [ [], 'USD', 10.0 ],
			'manual mode, no manual rate'  => [ [ 'exchange_rate' => 'manual' ], 'USD', 10.0 ],
			'manual rate'                  => [
				[
					'exchange_rate' => 'manual',
					'manual_rate'   => '0.8',
				],
				'GBP',
				8.0,
			],
		];
	}

	public function test_get_selected_currency_returns_default_currency_with_no_stripe_account() {
		$this->init_multi_currency( null, false );
		$this->assertSame( get_woocommerce_currency(), $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_update_selected_currency_does_not_set_invalid_session_currency() {
		$this->multi_currency->update_selected_currency( 'UNSUPPORTED_CURRENCY' );

		$this->assertNull( WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_does_not_set_invalid_user_currency() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );

		$this->multi_currency->update_selected_currency( 'UNSUPPORTED_CURRENCY' );

		$this->assertEmpty( get_user_meta( self::LOGGED_IN_USER_ID, WCPay\MultiCurrency\MultiCurrency::CURRENCY_META_KEY, true ) );
	}

	public function test_update_selected_currency_sets_session_currency() {
		$this->multi_currency->update_selected_currency( 'GBP' );

		$this->assertSame( 'GBP', WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_sets_user_currency() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );

		$this->multi_currency->update_selected_currency( 'GBP' );

		$this->assertSame( 'GBP', get_user_meta( self::LOGGED_IN_USER_ID, WCPay\MultiCurrency\MultiCurrency::CURRENCY_META_KEY, true ) );
	}

	public function test_update_selected_currency_recalculates_loaded_cart() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$this->assertEquals( 100, (float) WC()->cart->get_totals()['total'] );

		try {
			$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );

			// 100 USD at 0.708099, rounded up to 0.50 and charmed by -0.1.
			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_totals()['total'], 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Run the given callback while pretending the cart has not been loaded from the
	 * session yet, as on Store API requests where the currency is switched on `init`
	 * and the cart is only loaded after `wp_loaded`. Clears `$wp_actions` for both
	 * actions so `did_action()` returns 0. State is restored after the callback returns,
	 * even if it throws.
	 *
	 * @param callable $callback The callback to run.
	 * @return void
	 */
	private function with_cart_not_loaded( callable $callback ) {
		global $wp_actions;

		$actions          = [ 'wp_loaded', 'woocommerce_cart_loaded_from_session' ];
		$original_actions = array_intersect_key( $wp_actions, array_flip( $actions ) );

		foreach ( $actions as $action ) {
			unset( $wp_actions[ $action ] );
		}

		try {
			$callback();
		} finally {
			foreach ( $original_actions as $action => $count ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restoring the $wp_actions snapshot taken above.
				$wp_actions[ $action ] = $count;
			}
		}
	}

	/**
	 * Simulates the cart being loaded from the session on a new request.
	 *
	 * @return void
	 */
	private function reload_cart_from_session() {
		$session_property = new ReflectionProperty( WC_Cart::class, 'session' );
		$session_property->setAccessible( true );
		$session_property->getValue( WC()->cart )->get_cart_from_session();
	}

	/**
	 * Returns the session data held by this request.
	 *
	 * @return array
	 */
	private function get_session_data(): array {
		$property = new ReflectionProperty( WC()->session, '_data' );
		$property->setAccessible( true );
		return $property->getValue( WC()->session );
	}

	/**
	 * Replaces the session data held by this request, as if it had loaded that session.
	 *
	 * @param array $data Session data, as returned by get_session_data().
	 *
	 * @return void
	 */
	private function replace_session_data( array $data ) {
		$property = new ReflectionProperty( WC()->session, '_data' );
		$property->setAccessible( true );
		$property->setValue( WC()->session, $data );
	}

	/**
	 * Applies the keys a request changed since it loaded the session onto the session stored now, as WooCommerce 11.4's
	 * `SessionDataWriter::merge()` does when another request saved in between.
	 *
	 * @param array $stored  Session data stored by the request that saved first.
	 * @param array $current Session data of the request saving now.
	 * @param array $loaded  Session data as the request saving now loaded it.
	 *
	 * @return array
	 */
	private function apply_changed_session_keys( array $stored, array $current, array $loaded ): array {
		foreach ( array_keys( $current + $loaded ) as $key ) {
			$value = $current[ $key ] ?? null;
			if ( ( $loaded[ $key ] ?? null ) === $value ) {
				continue;
			}
			if ( null === $value ) {
				unset( $stored[ $key ] );
			} else {
				$stored[ $key ] = $value;
			}
		}
		return $stored;
	}

	/**
	 * Returns the currency the cart totals stamp names.
	 *
	 * @return string|null
	 */
	private function get_stamped_currency() {
		$stamp = WC()->session->get( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );
		return is_array( $stamp ) ? ( $stamp['currency'] ?? null ) : null;
	}

	/**
	 * Changes the currency the cart totals stamp names, keeping its totals hash.
	 *
	 * @param string $currency_code The currency code.
	 *
	 * @return void
	 */
	private function set_stamped_currency( string $currency_code ) {
		$stamp             = WC()->session->get( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );
		$stamp             = is_array( $stamp ) ? $stamp : [];
		$stamp['currency'] = $currency_code;
		WC()->session->set( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY, $stamp );
	}

	/**
	 * Runs the callback as a storefront page view, a REST request or one with `rest_route` in the request.
	 *
	 * @param string   $kind     'page', 'rest_route' or 'rest_filter'.
	 * @param callable $callback The callback to run.
	 * @return mixed The callback's return value.
	 */
	private function as_request( string $kind, callable $callback ) {
		$original_server  = $_SERVER;
		$original_request = $_REQUEST;
		$is_rest_request  = static function () {
			return true;
		};

		$_SERVER['REQUEST_URI'] = self::STOREFRONT_REQUEST_URI;
		unset( $_REQUEST['rest_route'] );
		if ( 'rest_route' === $kind ) {
			$_REQUEST['rest_route'] = self::STORE_API_CART_ROUTE;
		} elseif ( 'rest_filter' === $kind ) {
			add_filter( 'woocommerce_is_rest_api_request', $is_rest_request );
		}

		try {
			return $callback();
		} finally {
			remove_filter( 'woocommerce_is_rest_api_request', $is_rest_request );
			$_SERVER  = $original_server;
			$_REQUEST = $original_request;
		}
	}

	/**
	 * Forgets that this instance switched the currency, as a later request would.
	 *
	 * @return void
	 */
	private function start_new_request() {
		$property = new ReflectionProperty( MultiCurrency::class, 'currency_changed_before_cart_load' );
		$property->setAccessible( true );
		$property->setValue( $this->multi_currency, false );
	}

	/**
	 * Runs the callback as a storefront `?wc-ajax=` request for the given action.
	 *
	 * @param string   $action   The wc-ajax action.
	 * @param callable $callback The callback to run.
	 * @return mixed The callback's return value.
	 */
	private function as_wc_ajax_request( string $action, callable $callback ) {
		$original_get = $_GET;
		$is_ajax      = static function () {
			return true;
		};

		$_GET['wc-ajax'] = $action;
		add_filter( 'wp_doing_ajax', $is_ajax );

		try {
			return $this->as_request( 'page', $callback );
		} finally {
			remove_filter( 'wp_doing_ajax', $is_ajax );
			$_GET = $original_get;
		}
	}

	/**
	 * Loads the cart from the session on a wc-ajax request and counts the recalculations it triggers.
	 *
	 * @param string $action The wc-ajax action.
	 * @return int The number of recalculations observed.
	 */
	private function count_recalculations_on_wc_ajax_request( string $action ): int {
		return $this->as_wc_ajax_request(
			$action,
			function () {
				return $this->count_recalculations_during(
					function () {
						$this->reload_cart_from_session();
					}
				);
			}
		);
	}

	/**
	 * Selects the currency on a request that doesn't load the cart, leaving the saved totals stale for the next request.
	 *
	 * @param string $currency_code The currency to select.
	 * @return void
	 */
	private function switch_currency_without_loading_the_cart( string $currency_code ) {
		$this->with_cart_not_loaded(
			function () use ( $currency_code ) {
				$this->multi_currency->update_selected_currency( $currency_code );
			}
		);
		$this->start_new_request();
	}

	/**
	 * Runs the callback with a fee callback that throws in every cart calculation, like a fee service that is down.
	 *
	 * @param callable $callback The callback to run.
	 * @return mixed The callback's return value.
	 */
	private function with_failing_fee( callable $callback ) {
		$failing_fee = function () {
			throw new Exception( self::FAILING_FEE_MESSAGE );
		};
		add_action( 'woocommerce_cart_calculate_fees', $failing_fee );

		try {
			return $callback();
		} finally {
			remove_action( 'woocommerce_cart_calculate_fees', $failing_fee );
		}
	}

	/**
	 * Loads the cart from the session on a wc-ajax request whose recalculation fails, and returns the exception.
	 *
	 * @param string $action The wc-ajax action.
	 * @return Exception|null The exception the cart load threw, if any.
	 */
	private function load_cart_on_wc_ajax_request_with_failing_fee( string $action ) {
		try {
			$this->with_failing_fee(
				function () use ( $action ) {
					$this->as_wc_ajax_request(
						$action,
						function () {
							$this->reload_cart_from_session();
						}
					);
				}
			);
		} catch ( Exception $exception ) {
			return $exception;
		}

		return null;
	}

	/**
	 * Adds a product priced CART_PRODUCT_PRICE in the store currency to an empty cart.
	 *
	 * @return void
	 */
	private function add_product_to_cart() {
		WC()->cart->empty_cart();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( self::CART_PRODUCT_PRICE );
		$product->set_price( self::CART_PRODUCT_PRICE );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
	}

	/**
	 * Registers the cart totals currency hooks the way init_hooks() does.
	 *
	 * @return void
	 */
	private function register_cart_totals_currency_hooks() {
		add_action( 'woocommerce_before_calculate_totals', [ $this->multi_currency, 'start_cart_totals_calculation' ], PHP_INT_MIN );
		add_action( 'woocommerce_cart_updated', [ $this->multi_currency, 'note_cart_totals_saved' ], PHP_INT_MAX );
		add_action( 'woocommerce_after_calculate_totals', [ $this->multi_currency, 'record_cart_totals_currency' ], PHP_INT_MAX );
		add_action( 'woocommerce_cart_emptied', [ $this->multi_currency, 'clear_cart_totals_currency' ] );
		add_action( 'woocommerce_cart_loaded_from_session', [ $this->multi_currency, 'maybe_recalculate_cart_for_currency' ], PHP_INT_MAX );
	}

	/**
	 * Simulates WooCommerce < 10.1, which hooks WC_Cart_Session::set_session() to
	 * `woocommerce_cart_loaded_from_session` and so persists the stale totals before
	 * the recalculation runs.
	 *
	 * @return void
	 */
	private function persist_cart_totals_when_cart_is_loaded() {
		$session_property = new ReflectionProperty( WC_Cart::class, 'session' );
		$session_property->setAccessible( true );
		add_action( 'woocommerce_cart_loaded_from_session', [ $session_property->getValue( WC()->cart ), 'set_session' ] );
	}

	/**
	 * Counts cart recalculations triggered while the callback runs. Every recalculation goes
	 * through WC_Cart::calculate_totals(), which fires `woocommerce_after_calculate_totals` once,
	 * so the number of times that action fires is the number of recalculations.
	 *
	 * @param callable $callback The callback to run.
	 * @return int The number of recalculations observed.
	 */
	private function count_recalculations_during( callable $callback ): int {
		$recalculations = 0;
		$spy            = function () use ( &$recalculations ) {
			++$recalculations;
		};

		add_action( 'woocommerce_after_calculate_totals', $spy );

		try {
			$callback();
		} finally {
			remove_action( 'woocommerce_after_calculate_totals', $spy );
		}

		return $recalculations;
	}

	public function test_init_hooks_registers_cart_totals_currency_hooks() {
		$this->multi_currency->init_hooks();

		$this->assertSame(
			PHP_INT_MAX,
			has_action( 'woocommerce_after_calculate_totals', [ $this->multi_currency, 'record_cart_totals_currency' ] )
		);
		$this->assertNotFalse( has_action( 'woocommerce_cart_emptied', [ $this->multi_currency, 'clear_cart_totals_currency' ] ) );
		$this->assertSame( PHP_INT_MIN, has_action( 'woocommerce_before_calculate_totals', [ $this->multi_currency, 'start_cart_totals_calculation' ] ) );
		$this->assertSame( PHP_INT_MAX, has_action( 'woocommerce_cart_updated', [ $this->multi_currency, 'note_cart_totals_saved' ] ) );
		$this->assertSame(
			PHP_INT_MAX,
			has_action( 'woocommerce_cart_loaded_from_session', [ $this->multi_currency, 'maybe_recalculate_cart_for_currency' ] )
		);
	}

	/**
	 * In admin, cron and admin-API contexts get_woocommerce_currency() returns the store
	 * currency, so recalculating there would persist store-currency totals under the selected
	 * currency. The recalculation must not be registered outside currency-aware contexts.
	 */
	public function test_init_hooks_skips_stale_totals_recalculation_in_admin() {
		$this->with_admin_screen(
			'dashboard',
			function () {
				$this->multi_currency->init_hooks();

				$this->assertFalse( has_action( 'woocommerce_cart_loaded_from_session', [ $this->multi_currency, 'maybe_recalculate_cart_for_currency' ] ) );
				// Only the recalculation is gated out of admin; the stamp hook stays registered everywhere.
				$this->assertNotFalse( has_action( 'woocommerce_after_calculate_totals', [ $this->multi_currency, 'record_cart_totals_currency' ] ) );
			}
		);
	}

	/**
	 * A checkout posted to admin-ajax.php is a storefront checkout: the renewal keeps the subscription's currency, and
	 * other products are priced in it.
	 */
	public function test_a_renewal_checkout_posted_to_admin_ajax_keeps_the_subscription_currency() {
		// Hooks left by the set_up() instance and by other suites would answer for the gates under test.
		remove_all_filters( 'woocommerce_currency' );
		remove_all_filters( 'woocommerce_product_get_price' );
		remove_all_filters( 'wcpay_multi_currency_override_selected_currency' );
		$other_product = WC_Helper_Product::create_simple_product();

		set_current_screen( 'dashboard' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$_REQUEST['action'] = 'woocommerce_checkout';

		try {
			$this->init_multi_currency();
			$this->put_subscription_renewal_in_cart( Currency_Code::CANADIAN_DOLLAR );

			$this->assertSame( 'CAD', get_woocommerce_currency() );
			// 10 USD at 1.206823, ceiled to CAD's default 1.00 rounding.
			$this->assertEquals( 13, wc_get_product( $other_product->get_id() )->get_price() );
		} finally {
			unset( $_REQUEST['action'] );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			set_current_screen( 'front' );
		}
	}

	/**
	 * In wp-admin on a store in cache-optimized mode without a session, where the storefront price hooks
	 * never register, orders on a zero-decimal store load at their own currency's precision: a USD order
	 * keeps its cents, so the amount to capture is the authorized one. An order in the store's own currency
	 * is not raised: on a USD store it reads at the store's decimals.
	 */
	public function test_admin_order_reads_keep_each_order_currency_precision_on_a_zero_decimal_store() {
		update_option( 'woocommerce_currency', Currency_Code::JAPANESE_YEN );
		$usd_order = WC_Helper_Order::create_order();
		$usd_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$usd_order->set_total( '11.22' );
		$usd_order->save();

		update_option( 'woocommerce_price_num_decimals', '0' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, MultiCurrency::RENDERING_MODE_CACHE );
		// set_up() initialised another instance on the storefront, with its own decimals filter.
		remove_all_filters( 'wc_get_price_decimals' );
		set_current_screen( 'edit-post' );

		try {
			$this->init_multi_currency();
			$this->assertFalse( $this->multi_currency->has_active_session(), 'Precondition: no session.' );

			wp_cache_flush();
			$usd_total = wc_get_order( $usd_order->get_id() )->get_total();

			$this->assertSame( '11.22', $usd_total );
			$this->assertSame( 1122, WC_Payments_Utils::prepare_amount( $usd_total, 'USD' ) );

			// On a USD store at 0 decimals the USD order is in the store currency, so it reads at the store's decimals as before.
			update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
			remove_all_filters( 'wc_get_price_decimals' );
			$this->init_multi_currency();
			wp_cache_flush();
			$this->assertSame( '11', wc_get_order( $usd_order->get_id() )->get_total() );
		} finally {
			set_current_screen( 'front' );
		}
	}

	/**
	 * Saving an order's items in wp-admin restages its tax lines (update_taxes()) and recalculates its
	 * totals (calculate_totals( false )), then stores both. On a zero-decimal store a USD order of
	 * 10.20 + 1.02 tax keeps both, rather than being rewritten to a tax of 1 and a total of 11.
	 */
	public function test_saving_order_items_in_admin_keeps_the_order_currency_precision_on_a_zero_decimal_store() {
		if ( ! function_exists( 'wc_save_order_items' ) ) {
			require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		}
		update_option( 'woocommerce_currency', Currency_Code::JAPANESE_YEN );
		$rate_id = $this->insert_tax_rate();
		$order   = $this->create_taxed_usd_order( $rate_id );

		update_option( 'woocommerce_price_num_decimals', '0' );
		// set_up() initialised another instance on the storefront, with its own decimals filter.
		remove_all_filters( 'wc_get_price_decimals' );
		set_current_screen( 'edit-post' );

		try {
			$this->init_multi_currency();

			wc_save_order_items( $order->get_id(), [] );

			wp_cache_flush();
			$saved = wc_get_order( $order->get_id() );
			$this->assertSame( '1.02', $saved->get_cart_tax() );
			$this->assertSame( '1.02', $saved->get_total_tax() );
			$this->assertSame( '11.22', $saved->get_total() );
		} finally {
			set_current_screen( 'front' );
			WC_Tax::_delete_tax_rate( $rate_id );
		}
	}

	/**
	 * A save that throws after its order's currency is recorded never reaches its after hook. A later save of
	 * another order still uses that order's own currency: on a zero-decimal JPY store, a USD order of
	 * 10.20 + 1.02 tax saved after a failed save of a JPY order keeps its cents.
	 */
	public function test_saving_order_items_after_a_failed_save_keeps_the_order_currency_precision() {
		if ( ! function_exists( 'wc_save_order_items' ) ) {
			require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
		}
		update_option( 'woocommerce_currency', Currency_Code::JAPANESE_YEN );
		$rate_id   = $this->insert_tax_rate();
		$usd_order = $this->create_taxed_usd_order( $rate_id );
		$jpy_order = new WC_Order();
		$jpy_order->set_currency( Currency_Code::JAPANESE_YEN );
		$jpy_order->save();

		update_option( 'woocommerce_price_num_decimals', '0' );
		// set_up() initialised another instance on the storefront, with its own decimals filter.
		remove_all_filters( 'wc_get_price_decimals' );
		set_current_screen( 'edit-post' );
		add_action(
			'woocommerce_before_save_order_items',
			function ( $order_id ) use ( $jpy_order ) {
				if ( (int) $order_id === $jpy_order->get_id() ) {
					throw new RuntimeException( 'Saving the order items failed.' );
				}
			},
			11
		);

		try {
			$this->init_multi_currency();
			try {
				wc_save_order_items( $jpy_order->get_id(), [] );
				$this->fail( 'Saving the JPY order items should have thrown.' );
			} catch ( RuntimeException $e ) {
				$this->assertSame( 'Saving the order items failed.', $e->getMessage() );
			}

			wc_save_order_items( $usd_order->get_id(), [] );

			wp_cache_flush();
			$saved = wc_get_order( $usd_order->get_id() );
			$this->assertSame( '1.02', $saved->get_total_tax() );
			$this->assertSame( '11.22', $saved->get_total() );
		} finally {
			set_current_screen( 'front' );
			WC_Tax::_delete_tax_rate( $rate_id );
		}
	}

	/**
	 * An order is read again on the storefront when it is paid (e.g. a subscription renewal through the Store
	 * API checkout), possibly in a currency the merchant has since disabled. On a zero-decimal JPY store with
	 * only JPY enabled, a USD order of 10.55 still reads as 10.55 on a Store API checkout request, so the
	 * amount charged is 1055 cents.
	 */
	public function test_storefront_order_read_keeps_the_precision_of_a_currency_no_longer_enabled() {
		$previous_request_uri = $_SERVER['REQUEST_URI'] ?? null;
		$previous_session     = WC()->session;

		update_option( 'woocommerce_currency', Currency_Code::JAPANESE_YEN );
		update_option( self::ENABLED_CURRENCIES_OPTION, [ Currency_Code::JAPANESE_YEN ] );
		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( self::OTHER_CURRENCY_ORDER_TOTAL );
		$order->save();

		update_option( 'woocommerce_price_num_decimals', '0' );
		// set_up() initialised another instance, with its own decimals filters.
		remove_all_filters( 'wc_get_price_decimals' );
		$_SERVER['REQUEST_URI'] = self::STORE_API_CHECKOUT_URI;

		try {
			// The real Utils, so that an order being read is recognised as such, as it is on a real request.
			$this->init_multi_currency( null, true, null, null, null, true, new Utils() );
			$this->assertTrue( Utils::is_store_api_request(), 'Precondition: Store API request.' );
			$this->assertNotFalse( has_filter( 'wc_get_price_decimals', [ $this->multi_currency->get_frontend_currencies(), 'get_price_decimals' ] ), 'Precondition: storefront hooks.' );
			$this->assertSame( [ 'JPY' ], array_keys( $this->multi_currency->get_enabled_currencies() ), 'Precondition: only JPY enabled.' );

			wp_cache_flush();
			$total = wc_get_order( $order->get_id() )->get_total();

			$this->assertSame( '10.55', $total );
			$this->assertSame( 1055, WC_Payments_Utils::prepare_amount( $total, 'USD' ) );
		} finally {
			if ( null === $previous_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $previous_request_uri;
			}
			// WC()->is_store_api_request() may swap the session handler.
			WC()->session = $previous_session;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * A currency switch on a request that does not load the cart (e.g. a Store API product query) leaves the
	 * store-currency totals behind; the next REST request that loads the cart recalculates them in the selected
	 * currency, even on WooCommerce < 10.1 where the stale totals are persisted before the recalculation.
	 *
	 * @dataProvider provider_rest_request_kinds
	 */
	public function test_stale_cart_totals_are_recalculated_in_the_selected_currency_on_the_next_rest_load( string $kind ) {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$this->persist_cart_totals_when_cart_is_loaded();

		$this->assertEquals( 100, (float) WC()->cart->get_totals()['total'] );

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );

			$this->as_request(
				$kind,
				function () {
					$this->reload_cart_from_session();
				}
			);

			// 100 USD at 0.708099, rounded up to 0.50 and charmed by -0.1.
			$this->assertSame( 'GBP', get_woocommerce_currency() );
			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_totals()['total'], 0.001 );
			$this->assertEqualsWithDelta( 70.90, (float) WC()->session->get( 'cart_totals' )['total'], 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * WooCommerce 11.4 and later save only the session keys a request changed. When a currency switch saves while a cart
	 * change calculated in the old currency is still running, the cart change then writes its own totals and stamp over
	 * the switch's. The stamp must still name the currency of those totals, so the next REST load recalculates them.
	 */
	public function test_stamp_saved_by_an_overlapping_cart_change_still_marks_its_totals_stale_after_a_currency_switch() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$product_id = current( WC()->cart->get_cart() )['product_id'];
		$loaded     = $this->get_session_data();

		try {
			// The cart change adds a second item in the store currency.
			WC()->cart->add_to_cart( $product_id, 1 );
			$cart_change = $this->get_session_data();

			// The currency switch loaded the same session and saves first.
			$this->replace_session_data( $loaded );
			$this->reload_cart_from_session();
			$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
			$switch = $this->get_session_data();

			// The cart change saves last: only the keys it changed are applied over the switch's save.
			$this->replace_session_data( $this->apply_changed_session_keys( $switch, $cart_change, $loaded ) );
			$this->start_new_request();
			$this->as_request(
				'rest_filter',
				function () {
					$this->reload_cart_from_session();
				}
			);

			// Two items of 100 USD, each 70.90 GBP after rounding and charm.
			$this->assertSame( 'GBP', get_woocommerce_currency() );
			$this->assertEqualsWithDelta( 141.80, (float) WC()->cart->get_totals()['total'], 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A session saved by 11.3.0 carries the stamp in two legacy keys. It counts as unstamped: the next REST load
	 * recalculates once and stamps it in the one-key format, dropping the legacy keys, and the load after trusts it.
	 */
	public function test_totals_stamped_in_the_legacy_two_key_format_are_recalculated_once_and_restamped() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			WC()->session->__unset( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );
			WC()->session->set( MultiCurrency::CART_TOTALS_CURRENCY_SESSION_KEY, Currency_Code::UNITED_STATES_DOLLAR );
			WC()->session->set( MultiCurrency::CART_TOTALS_HASH_SESSION_KEY, md5( (string) wp_json_encode( WC()->session->get( 'cart_totals' ) ) ) );

			$load = function () {
				$this->start_new_request();
				return $this->as_request(
					'rest_filter',
					function () {
						return $this->count_recalculations_during(
							function () {
								$this->reload_cart_from_session();
							}
						);
					}
				);
			};

			$this->assertSame( 1, $load() );
			$this->assertSame( 'USD', $this->get_stamped_currency() );
			$this->assertNull( WC()->session->get( MultiCurrency::CART_TOTALS_CURRENCY_SESSION_KEY ) );
			$this->assertNull( WC()->session->get( MultiCurrency::CART_TOTALS_HASH_SESSION_KEY ) );
			$this->assertSame( 0, $load() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	public function provider_rest_request_kinds(): array {
		return [
			'REST API URL'         => [ 'rest_filter' ],
			'rest_route parameter' => [ 'rest_route' ],
		];
	}

	/**
	 * Storefront pages only display the saved totals, and WooCommerce recalculates them on cart and checkout, so a
	 * page view after a switch made elsewhere leaves them alone, as before the stamp existed. Recalculating here
	 * would turn a failing third-party calculation into an error on every page view.
	 */
	public function test_stale_cart_totals_are_not_recalculated_on_a_page_view_that_did_not_switch_the_currency() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );

			$recalculations = $this->as_request(
				'page',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->reload_cart_from_session();
						}
					);
				}
			);

			$this->assertSame( 0, $recalculations );
			$this->assertSame( 'USD', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Payment buttons read the cart over `wc-ajax` without calculating it (for example WooCommerce PayPal Payments'
	 * `ppc-create-order`), so a wc-ajax request recalculates stale totals before its action reads them.
	 */
	public function test_wc_ajax_request_recalculates_stale_cart_totals_in_the_selected_currency() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );

			$recalculations = $this->count_recalculations_on_wc_ajax_request( self::PAYMENT_WC_AJAX_ACTION );

			// 100 USD at 0.708099, rounded up to 0.50 and charmed by -0.1.
			$this->assertSame( 1, $recalculations );
			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_total( 'edit' ), 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A recalculation that failed on an earlier wc-ajax request, such as the mini-cart refresh that classic themes send
	 * first, must not keep a later payment request from recalculating: it would read the stale totals otherwise.
	 *
	 * @dataProvider provider_wc_ajax_actions
	 */
	public function test_wc_ajax_request_recalculates_stale_cart_totals_after_an_earlier_recalculation_failed( string $first_action ) {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );
			$exception = $this->load_cart_on_wc_ajax_request_with_failing_fee( $first_action );
			$this->assertSame( 'Fee service unavailable', $exception ? $exception->getMessage() : null );

			$recalculations = $this->count_recalculations_on_wc_ajax_request( self::PAYMENT_WC_AJAX_ACTION );

			$this->assertSame( 1, $recalculations );
			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_total( 'edit' ), 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
			$this->assertNull( WC()->session->get( self::FRAGMENTS_RECALCULATED_KEY ) );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	public function provider_wc_ajax_actions(): array {
		return [
			'mini-cart refresh' => [ self::FRAGMENTS_WC_AJAX_ACTION ],
			'payment request'   => [ self::PAYMENT_WC_AJAX_ACTION ],
		];
	}

	/**
	 * Classic themes refresh the mini-cart on page views, so a calculation that keeps failing fails that refresh once
	 * per stale state, not on every page.
	 */
	public function test_mini_cart_refresh_recalculates_stale_cart_totals_once_per_stale_state() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );
			$this->load_cart_on_wc_ajax_request_with_failing_fee( self::FRAGMENTS_WC_AJAX_ACTION );

			// The fee throws in every calculation, so no exception means no calculation started.
			$this->assertNull( $this->load_cart_on_wc_ajax_request_with_failing_fee( self::FRAGMENTS_WC_AJAX_ACTION ) );

			// Another switch leaves the totals stale in a new way, so the refresh tries again.
			$this->switch_currency_without_loading_the_cart( Currency_Code::CANADIAN_DOLLAR );
			$recalculations = $this->count_recalculations_on_wc_ajax_request( self::FRAGMENTS_WC_AJAX_ACTION );

			$this->assertSame( 1, $recalculations );
			$this->assertSame( 'CAD', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Page views note the stale state too, when they drop the cached shipping rates; the mini-cart refresh that follows
	 * must still recalculate.
	 */
	public function test_mini_cart_refresh_after_a_page_view_recalculates_stale_cart_totals() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );
			$this->as_request(
				'page',
				function () {
					$this->reload_cart_from_session();
				}
			);

			$recalculations = $this->count_recalculations_on_wc_ajax_request( self::FRAGMENTS_WC_AJAX_ACTION );

			$this->assertSame( 1, $recalculations );
			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_total( 'edit' ), 0.001 );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * The switcher selects the currency on `init`, before the cart loads, so the page view that switched recalculates
	 * the cart when it loads, as WooPayments did before the stamp existed.
	 */
	public function test_page_view_that_switched_the_currency_recalculates_the_cart_on_load() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->with_cart_not_loaded(
				function () {
					$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
				}
			);

			$this->as_request(
				'page',
				function () {
					$this->reload_cart_from_session();
				}
			);

			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_totals()['total'], 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A `?currency=` link naming the selected currency corrects stale totals.
	 */
	public function test_currency_url_naming_the_selected_currency_recalculates_stale_totals_on_load() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );

			$recalculations = $this->load_page_with_currency_url( 'gbp' );

			$this->assertSame( 1, $recalculations );
			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_totals()['total'], 0.001 );
			$this->assertSame( 'GBP', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A `?currency=` link naming a currency that isn't enabled doesn't recalculate stale totals on a page view.
	 */
	public function test_currency_url_naming_a_disabled_currency_does_not_recalculate_stale_totals() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		try {
			$this->switch_currency_without_loading_the_cart( Currency_Code::POUND_STERLING );

			$recalculations = $this->load_page_with_currency_url( 'CLP' );

			$this->assertSame( 0, $recalculations );
			$this->assertSame( 'USD', $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Runs a storefront page view with `?currency=`: selects the currency on `init`, before the cart loads, then
	 * loads the cart.
	 *
	 * @param string $currency The `currency` query parameter.
	 * @return int The number of cart calculations during the page view.
	 */
	private function load_page_with_currency_url( string $currency ): int {
		$original_get     = $_GET;
		$_GET['currency'] = $currency;

		try {
			return $this->as_request(
				'page',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->with_cart_not_loaded(
								function () {
									$this->multi_currency->update_selected_currency_by_url();
								}
							);
							$this->reload_cart_from_session();
						}
					);
				}
			);
		} finally {
			$_GET = $original_get;
		}
	}

	/**
	 * When WooCommerce doesn't save the recalculated totals (e.g. `woocommerce_cart_session_initialize`
	 * returning false skips hooking WC_Cart_Session::set_session()), the session keeps the old totals,
	 * so the stamp must not claim the new currency. It is removed, so the next load recalculates.
	 */
	public function test_record_cart_totals_currency_clears_stamp_for_totals_that_were_not_saved() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$this->assertSame( 'USD', $this->get_stamped_currency() );

		$session_property = new ReflectionProperty( WC_Cart::class, 'session' );
		$session_property->setAccessible( true );
		$cart_session = $session_property->getValue( WC()->cart );
		remove_action( 'woocommerce_after_calculate_totals', [ $cart_session, 'set_session' ], 1000 );

		try {
			$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );

			$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_totals()['total'], 0.001 );
			$this->assertEquals( 100, (float) WC()->session->get( 'cart_totals' )['total'] );
			$this->assertNull( $this->get_stamped_currency() );
		} finally {
			add_action( 'woocommerce_after_calculate_totals', [ $cart_session, 'set_session' ], 1000 );
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A plugin that changes the cart's totals after WooCommerce has saved them (e.g. store credit applied at
	 * a priority after 1000) must not make every later load recalculate the cart: the saved totals were
	 * calculated in the selected currency, so they are stamped, and the next load leaves them alone.
	 */
	public function test_totals_changed_after_the_save_do_not_recalculate_the_cart_on_every_load() {
		$this->register_cart_totals_currency_hooks();
		$adjust_total = function ( $cart ) {
			$cart->set_total( (float) $cart->get_total( 'edit' ) - self::POST_SAVE_TOTAL_ADJUSTMENT );
		};
		add_action( 'woocommerce_after_calculate_totals', $adjust_total, self::POST_SAVE_ADJUSTMENT_PRIORITY );

		try {
			$this->add_product_to_cart();

			$this->assertSame( 'USD', $this->get_stamped_currency() );

			$recalculations = $this->as_request(
				'rest_route',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);

			$this->assertSame( 0, $recalculations );
		} finally {
			remove_action( 'woocommerce_after_calculate_totals', $adjust_total, self::POST_SAVE_ADJUSTMENT_PRIORITY );
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A save outside `woocommerce_after_calculate_totals` (e.g. WooCommerce < 10.1 saving on cart load) doesn't count
	 * as this calculation's save.
	 */
	public function test_record_cart_totals_currency_ignores_saves_outside_the_main_cart_calculation() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		$this->multi_currency->start_cart_totals_calculation( WC()->cart );
		do_action( 'woocommerce_cart_updated' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		WC()->session->set( 'cart_totals', [ 'total' => self::STORE_CURRENCY_CART_TOTAL ] );

		try {
			$this->multi_currency->record_cart_totals_currency( WC()->cart );

			$this->assertNull( $this->get_stamped_currency() );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * `woocommerce_cart_updated` carries no cart, so another cart's session save during the main cart's calculation
	 * (e.g. a plugin saving a snapshot cart) must not count as the main cart's save. Here the main save is skipped,
	 * as on WooPayments' custom-session order-received requests, so the session keeps totals in the old currency.
	 */
	public function test_record_cart_totals_currency_ignores_another_carts_save_when_the_main_save_is_skipped() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();

		$session_property = new ReflectionProperty( WC_Cart::class, 'session' );
		$session_property->setAccessible( true );
		$cart_session = $session_property->getValue( WC()->cart );
		remove_action( 'woocommerce_after_calculate_totals', [ $cart_session, 'set_session' ], 1000 );
		$save_other_cart = $this->save_another_cart_with_old_totals();
		add_action( 'woocommerce_after_calculate_totals', $save_other_cart, self::OTHER_CART_SAVE_PRIORITY );

		try {
			$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );

			$this->assertEquals( 100, (float) WC()->session->get( 'cart_totals' )['total'] );
			$this->assertNull( $this->get_stamped_currency() );
		} finally {
			remove_action( 'woocommerce_after_calculate_totals', $save_other_cart, self::OTHER_CART_SAVE_PRIORITY );
			add_action( 'woocommerce_after_calculate_totals', [ $cart_session, 'set_session' ], 1000 );
			WC()->cart->empty_cart();
		}
	}

	/**
	 * When another cart's session save overwrites the main cart's saved totals later in the same calculation, the
	 * session no longer holds the totals this currency describes, so they must not be stamped.
	 */
	public function test_record_cart_totals_currency_ignores_totals_overwritten_after_the_main_save() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$save_other_cart = $this->save_another_cart_with_old_totals();
		add_action( 'woocommerce_after_calculate_totals', $save_other_cart, self::OTHER_CART_SAVE_PRIORITY );

		try {
			$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );

			$this->assertNull( $this->get_stamped_currency() );
		} finally {
			remove_action( 'woocommerce_after_calculate_totals', $save_other_cart, self::OTHER_CART_SAVE_PRIORITY );
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Returns a callback that saves totals in the store currency to the session the way another cart's
	 * WC_Cart_Session::set_session() would, ending with `woocommerce_cart_updated`.
	 *
	 * @return callable
	 */
	private function save_another_cart_with_old_totals(): callable {
		return function () {
			$totals          = WC()->session->get( 'cart_totals' );
			$totals['total'] = self::STORE_CURRENCY_CART_TOTAL;
			WC()->session->set( 'cart_totals', $totals );
			do_action( 'woocommerce_cart_updated' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
		};
	}

	/**
	 * Totals calculated for a cart other than the session's (e.g. one built by an extension) are not
	 * the saved totals, so they must not stamp the session.
	 */
	public function test_record_cart_totals_currency_skips_other_carts() {
		$this->set_stamped_currency( Currency_Code::EURO );
		$other_cart = $this->createMock( WC_Cart::class );
		$other_cart->method( 'get_totals' )->willReturn( WC()->session->get( 'cart_totals' ) );

		$this->multi_currency->record_cart_totals_currency( $other_cart );

		$this->assertSame( 'EUR', $this->get_stamped_currency() );
	}

	/**
	 * Called without a cart while no session cart exists, the stamp must be left alone rather than
	 * dereferencing a missing cart.
	 */
	public function test_record_cart_totals_currency_skips_missing_cart() {
		$cart = WC()->cart;
		$this->set_stamped_currency( Currency_Code::EURO );
		WC()->cart = null;

		try {
			$this->multi_currency->record_cart_totals_currency();
		} finally {
			WC()->cart = $cart;
		}

		$this->assertSame( 'EUR', $this->get_stamped_currency() );
	}

	/**
	 * Without a session there is nowhere to record the stamp, so the missing session must not be dereferenced.
	 */
	public function test_record_cart_totals_currency_skips_missing_session() {
		$session = WC()->session;
		$this->set_stamped_currency( Currency_Code::EURO );
		WC()->session = null;

		try {
			$this->multi_currency->record_cart_totals_currency( WC()->cart );
		} finally {
			WC()->session = $session;
		}

		$this->assertSame( 'EUR', $this->get_stamped_currency() );
	}

	/**
	 * Removing the last item doesn't fire `woocommerce_cart_emptied`, so the next load of the empty cart drops the stamp.
	 */
	public function test_maybe_recalculate_cart_for_currency_clears_stamp_of_empty_cart() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$this->assertSame( 'USD', $this->get_stamped_currency() );

		try {
			WC()->cart->remove_cart_item( array_key_first( WC()->cart->get_cart() ) );
			$this->assertSame( 'USD', $this->get_stamped_currency() );
			WC()->session->set( self::FRAGMENTS_RECALCULATED_KEY, 'stale state' );

			$this->multi_currency->maybe_recalculate_cart_for_currency();

			$this->assertNull( WC()->session->get( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY ) );
			$this->assertNull( WC()->session->get( self::FRAGMENTS_RECALCULATED_KEY ) );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * WooCommerce calculates the totals right after `woocommerce_cart_loaded_from_session` when the session
	 * has none (a new session or a restored persistent cart), so recalculating here would calculate twice.
	 */
	public function test_maybe_recalculate_cart_for_currency_skips_cart_without_saved_totals() {
		$this->add_product_to_cart();
		WC()->session->__unset( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );
		WC()->session->set( 'cart_totals', null );

		try {
			$recalculations = $this->as_request(
				'rest_route',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);

			$this->assertSame( 0, $recalculations );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	public function test_emptying_the_cart_clears_cart_totals_currency() {
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$this->assertSame( 'USD', $this->get_stamped_currency() );

		WC()->cart->empty_cart();

		$this->assertNull( WC()->session->get( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY ) );
	}

	/**
	 * An empty cart is never stamped, so it must not be recalculated on every load. Counts
	 * `woocommerce_cart_reset`, as calculate_totals() returns before `woocommerce_after_calculate_totals`
	 * for an empty cart.
	 */
	public function test_maybe_recalculate_cart_for_currency_skips_empty_cart() {
		WC()->cart->empty_cart();
		$resets = did_action( 'woocommerce_cart_reset' );

		$this->multi_currency->maybe_recalculate_cart_for_currency();

		$this->assertSame( $resets, did_action( 'woocommerce_cart_reset' ) );
	}

	/**
	 * When the totals were already calculated in the currency now in effect, loading the cart must
	 * not recalculate them again. Guards the stamp-vs-currency comparison in
	 * maybe_recalculate_cart_for_currency(): dropping it would recalculate on every load.
	 */
	public function test_maybe_recalculate_cart_for_currency_leaves_matching_totals_untouched() {
		$this->add_product_to_cart();
		$this->multi_currency->record_cart_totals_currency( WC()->cart );
		$this->assertSame( get_woocommerce_currency(), $this->get_stamped_currency() );

		try {
			$recalculations = $this->as_request(
				'rest_route',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);

			$this->assertSame( 0, $recalculations );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Scopes persisted data and the real handler's request snapshot to this fixture.
	 */
	private function use_persisted_cart_session(): void {
		$this->original_cart_session = WC()->session;
		WC()->session                = clone $this->original_cart_session;
	}

	/**
	 * Shipping rates cached alongside stale totals can be stale too, and WooCommerce's package hash doesn't always tell:
	 * a rate cached in another currency by code without the currency marker (e.g. an older release the store was rolled
	 * back to) matches an unmarked store-currency package when the item amounts are equal. Storefront pages don't
	 * recalculate on load, so the cached rates are dropped instead, without calculating anything.
	 */
	public function test_maybe_recalculate_cart_for_currency_drops_shipping_rates_cached_with_stale_totals() {
		$this->use_persisted_cart_session();
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
		$this->add_product_to_cart();
		$totals          = WC()->session->get( 'cart_totals' );
		$totals['total'] = self::STORE_CURRENCY_CART_TOTAL;
		WC()->session->set( 'cart_totals', $totals );
		WC()->session->set( self::CACHED_SHIPPING_RATES_KEY, self::CACHED_SHIPPING_RATES );
		// Rates cached by earlier requests are in the stored session when the cart loads.
		WC()->session->save_data();

		try {
			$recalculations = $this->as_request(
				'storefront',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);

			$this->assertSame( 0, $recalculations );
			$this->assertNull( WC()->session->get( self::CACHED_SHIPPING_RATES_KEY ) );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * A cart whose stamp stays stale (e.g. a plugin keeps it from being recorded) would otherwise lose its cached
	 * rates on every load and make WooCommerce ask live-rate carriers again on every calculation. The rates are
	 * dropped once per stale state, so rates rebuilt for the same stale totals stay cached.
	 */
	public function test_maybe_recalculate_cart_for_currency_drops_shipping_rates_once_per_stale_state() {
		$this->use_persisted_cart_session();
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
		$this->add_product_to_cart();
		$totals          = WC()->session->get( 'cart_totals' );
		$totals['total'] = self::STORE_CURRENCY_CART_TOTAL;
		WC()->session->set( 'cart_totals', $totals );
		WC()->session->set( self::CACHED_SHIPPING_RATES_KEY, self::CACHED_SHIPPING_RATES );
		WC()->session->save_data();
		$load_storefront = function () {
			$this->as_request(
				'storefront',
				function () {
					$this->multi_currency->maybe_recalculate_cart_for_currency();
				}
			);
		};

		try {
			$load_storefront();
			$this->assertNull( WC()->session->get( self::CACHED_SHIPPING_RATES_KEY ) );

			WC()->session->set( self::CACHED_SHIPPING_RATES_KEY, self::REBUILT_SHIPPING_RATES );
			WC()->session->save_data();
			$load_storefront();

			$this->assertSame( [ 'package_hash' => 'wc_ship_rebuilt' ], WC()->session->get( self::CACHED_SHIPPING_RATES_KEY ) );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Once the cart's totals are stamped again, a later stale state drops the cached rates again.
	 */
	public function test_record_cart_totals_currency_resets_the_dropped_rates_marker() {
		$this->use_persisted_cart_session();
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		$this->set_stamped_currency( Currency_Code::EURO );
		WC()->session->set( self::CACHED_SHIPPING_RATES_KEY, self::CACHED_SHIPPING_RATES );
		WC()->session->save_data();

		try {
			$this->as_request(
				'storefront',
				function () {
					$this->multi_currency->maybe_recalculate_cart_for_currency();
				}
			);
			WC()->cart->calculate_totals();
			$this->assertSame( 'USD', $this->get_stamped_currency() );

			$this->set_stamped_currency( Currency_Code::EURO );
			WC()->session->set( self::CACHED_SHIPPING_RATES_KEY, self::REBUILT_SHIPPING_RATES );
			WC()->session->save_data();
			$this->as_request(
				'storefront',
				function () {
					$this->multi_currency->maybe_recalculate_cart_for_currency();
				}
			);

			$this->assertNull( WC()->session->get( self::CACHED_SHIPPING_RATES_KEY ) );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Rates cached with totals the stamp still describes stay cached, so loading the cart doesn't make WooCommerce
	 * ask live-rate carriers again.
	 */
	public function test_maybe_recalculate_cart_for_currency_keeps_shipping_rates_cached_with_current_totals() {
		$this->use_persisted_cart_session();
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->register_cart_totals_currency_hooks();
		$this->add_product_to_cart();
		WC()->session->set( self::CACHED_SHIPPING_RATES_KEY, self::CACHED_SHIPPING_RATES );
		WC()->session->save_data();

		try {
			$this->as_request(
				'storefront',
				function () {
					$this->multi_currency->maybe_recalculate_cart_for_currency();
				}
			);

			$this->assertSame( [ 'package_hash' => 'wc_ship_cached' ], WC()->session->get( self::CACHED_SHIPPING_RATES_KEY ) );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Requests on which Multi-Currency doesn't run (e.g. while the merchant has it switched off) save the cart
	 * totals in the store currency without touching the stamp. When the module is back on, the stamp still names
	 * the selected currency, so only the totals hash shows the saved totals are not the ones it was recorded for.
	 */
	public function test_maybe_recalculate_cart_for_currency_recalculates_totals_saved_without_multi_currency() {
		$this->register_cart_totals_currency_hooks();
		$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
		$this->add_product_to_cart();
		$this->assertSame( 'GBP', $this->get_stamped_currency() );
		$totals                        = WC()->session->get( 'cart_totals' );
		$totals['subtotal']            = self::STORE_CURRENCY_CART_TOTAL;
		$totals['cart_contents_total'] = self::STORE_CURRENCY_CART_TOTAL;
		$totals['total']               = self::STORE_CURRENCY_CART_TOTAL;
		WC()->session->set( 'cart_totals', $totals );

		try {
			$recalculations = $this->as_request(
				'rest_route',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);

			$this->assertSame( 1, $recalculations );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Totals persisted before this change shipped carry no currency stamp. A non-empty such cart
	 * must still be recalculated into the selected currency on its next load, so the missing stamp
	 * is treated as stale rather than matching.
	 */
	public function test_maybe_recalculate_cart_for_currency_recalculates_unstamped_totals() {
		$this->add_product_to_cart();
		$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
		WC()->session->__unset( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );

		try {
			$recalculations = $this->as_request(
				'rest_route',
				function () {
					return $this->count_recalculations_during(
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);

			$this->assertSame( 1, $recalculations );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * On REST requests the stale totals could be used without being recalculated, so a failing recalculation must fail
	 * the request rather than let it continue with the stale totals.
	 */
	public function test_failing_recalculation_fails_a_rest_request_with_stale_totals() {
		$this->add_product_to_cart();
		$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
		WC()->session->__unset( MultiCurrency::CART_TOTALS_STAMP_SESSION_KEY );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Fee service unavailable' );

		try {
			$this->with_failing_fee(
				function () {
					$this->as_request(
						'rest_route',
						function () {
							$this->multi_currency->maybe_recalculate_cart_for_currency();
						}
					);
				}
			);
		} finally {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Re-selecting the currency already in effect must not recalculate the loaded cart. Guards the
	 * $currency_changed check in update_selected_currency(): dropping it would recalculate on every
	 * call, even when nothing changed.
	 */
	public function test_update_selected_currency_does_not_recalculate_when_currency_is_unchanged() {
		$this->add_product_to_cart();
		$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
		$this->assertEqualsWithDelta( 70.90, (float) WC()->cart->get_totals()['total'], 0.001 );

		try {
			$recalculations = $this->count_recalculations_during(
				function () {
					$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
				}
			);

			$this->assertSame( 0, $recalculations );
		} finally {
			WC()->cart->empty_cart();
		}
	}

	public function test_update_selected_currency_by_url_does_not_set_session_when_parameter_not_set() {
		unset( $_GET['currency'] );
		$this->multi_currency->update_selected_currency_by_url();

		$this->assertNull( WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_by_url_does_not_set_session_when_currency_not_enabled() {
		$_GET['currency'] = 'CLP';

		$this->multi_currency->update_selected_currency_by_url();

		$this->assertNull( WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_by_url_updates_session_when_currency_is_enabled() {
		$_GET['currency'] = 'GBP';

		$this->multi_currency->update_selected_currency_by_url();

		$this->assertSame( 'GBP', WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_by_geolocation_does_not_set_session_when_currency_not_enabled() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );

		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CL';
			}
		);

		$this->multi_currency->update_selected_currency_by_geolocation();

		$this->assertNull( WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_by_geolocation_does_not_set_session_cookie() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$this->mock_utils
			->expects( $this->never() )
			->method( 'set_customer_session_cookie' );

		$this->multi_currency->update_selected_currency_by_geolocation();
	}

	public function test_update_selected_currency_by_geolocation_updates_session_when_currency_is_enabled() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );

		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$this->multi_currency->update_selected_currency_by_geolocation();

		$this->assertSame( 'CAD', WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_by_geolocation_displays_notice() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );

		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$this->multi_currency->update_selected_currency_by_geolocation();

		$this->assertNotFalse( has_filter( 'wp_footer', [ $this->multi_currency, 'display_geolocation_currency_update_notice' ] ) );
	}

	/**
	 * If compatibility->should_disable_currency_switching returns true, then we should not automatically change the customer currency
	 * or add the action that displays the notice that the currency was changed.
	 */
	public function test_update_selected_currency_by_geolocation_does_not_update_if_should_disable_currency_switching() {
		// Arrange: Update the option to enable to auto currency switching.
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );

		// Arrange: Add a filter to return a non US country.
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		// Arrange: Set the expected calls and returns for our mock classes.
		$this->mock_utils
			->expects( $this->never() )
			->method( 'set_customer_session_cookie' );

		// Arrange: Blatantly hack mock request params for the test.
		$_GET['pay_for_order'] = true;

		// Act: Call the tested method.
		$this->multi_currency->update_selected_currency_by_geolocation();

		// Assert: Confirm the session does not have a currency key set, and that the update notice action was not added.
		$this->assertNull( WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
		$this->assertFalse( has_filter( 'wp_footer', [ $this->multi_currency, 'display_geolocation_currency_update_notice' ] ) );
	}

	public function test_update_selected_currency_by_geolocation_skips_persistence_in_cache_mode_without_session() {
		// Enable cache-optimized mode and auto currency switching.
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		$this->init_multi_currency();

		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$this->multi_currency->update_selected_currency_by_geolocation();

		// Without an active session, geolocation should be skipped entirely in cache mode.
		$this->assertNull( WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
	}

	public function test_update_selected_currency_by_geolocation_displays_notice_in_cache_mode_without_session() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		$this->init_multi_currency();

		$this->multi_currency->update_selected_currency_by_geolocation();

		$this->assertNotFalse( has_action( 'wp_footer', [ $this->multi_currency, 'display_geolocation_currency_update_notice' ] ) );
	}

	public function test_update_selected_currency_by_geolocation_persists_in_cache_mode_with_active_session() {
		// Enable cache-optimized mode and auto currency switching.
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		$this->init_multi_currency();

		// Simulate an active session (e.g. after add-to-cart) by setting the session cookie.
		$cookie_name             = apply_filters( 'woocommerce_cookie', 'wp_woocommerce_session_' . COOKIEHASH ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle
		$_COOKIE[ $cookie_name ] = 'test-session-id';

		try {
			add_filter(
				'woocommerce_geolocate_ip',
				function () {
					return 'CA';
				}
			);

			$this->multi_currency->update_selected_currency_by_geolocation();

			// With an active session, geolocation should persist the currency.
			$this->assertSame( 'CAD', WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
		} finally {
			unset( $_COOKIE[ $cookie_name ] );
		}
	}

	public function test_update_selected_currency_by_geolocation_persists_in_cache_mode_for_store_api_request() {
		// Enable cache-optimized mode and auto currency switching.
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		$this->init_multi_currency();

		// Save state — WC()->is_store_api_request() may swap the session handler.
		$original_server  = $_SERVER;
		$original_session = WC()->session;

		try {
			// Simulate a Store API request (no session cookie, but Cart-Token based).
			$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/batch';

			add_filter(
				'woocommerce_geolocate_ip',
				function () {
					return 'CA';
				}
			);

			$this->multi_currency->update_selected_currency_by_geolocation();

			// Store API requests should persist geolocation currency even without a cookie session.
			$this->assertSame( 'CAD', WC()->session->get( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY ) );
		} finally {
			// Restore state to avoid polluting subsequent tests.
			$_SERVER      = $original_server;
			WC()->session = $original_session;
		}
	}

	/**
	 * @dataProvider provider_store_api_route_reached_through_another_url
	 */
	public function test_store_api_route_reached_through_another_url_uses_the_selected_currency( $request_uri, $route, $referer, $rendering_mode ) {
		// Clear the hooks of the instance created during the set up, to only see the ones of the instance below.
		remove_all_filters( 'woocommerce_currency' );
		remove_all_filters( 'woocommerce_product_get_price' );
		remove_all_filters( 'woocommerce_created_customer' );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', $rendering_mode );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		$original_server         = $_SERVER;
		$_SERVER['REQUEST_URI']  = $request_uri;
		$_SERVER['HTTP_REFERER'] = $referer;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			// Going by the URL, this is a merchant's request, and other routes leave it at that.
			$this->match_rest_route( '/wc/v3/products' );
			$this->assertSame( 'USD', get_woocommerce_currency() );
			$this->assertSame( 'USD', $this->multi_currency->get_selected_currency()->get_code() );

			$response = $this->match_rest_route( $route );

			$this->assertNull( $response );
			$this->assertSame( 'GBP', get_woocommerce_currency() );
			$this->assertSame( 'GBP', $this->multi_currency->get_selected_currency()->get_code() );
			$this->assertTrue( $this->multi_currency->get_compatibility()->should_convert_product_price() );
			$this->assertSame( 99, has_filter( 'woocommerce_product_get_price', [ $this->multi_currency->get_frontend_prices(), 'get_product_price_string' ] ) );
			$this->assertSame( 10, has_action( 'woocommerce_created_customer', [ $this->multi_currency, 'set_new_customer_currency_meta' ] ) );
		} finally {
			$_SERVER = $original_server;
		}
	}

	public function provider_store_api_route_reached_through_another_url() {
		$shop  = 'http://example.org/shop/';
		$admin = 'http://example.org/wp-admin/';

		return [
			'mixed-case rest_route parameter'   => [ '/wp-json/', '/wc/Store/v1/cart/update-item', $shop, 'speed' ],
			'rest_route parameter'              => [ '/wp-json/', '/wc/store/v1/cart/update-item', $shop, 'speed' ],
			'from a core batch request'         => [ '/wp-json/batch/v1', '/wc/store/v1/cart/update-item', $shop, 'speed' ],
			'core batch request, admin referer' => [ '/wp-json/batch/v1', '/wc/store/v1/cart/update-item', $admin, 'speed' ],
			'core batch request, cache mode'    => [ '/wp-json/batch/v1', '/wc/store/v1/cart/update-item', $shop, 'cache' ],
		];
	}

	/**
	 * @dataProvider provider_store_api_route_dispatched_through_another_url
	 */
	public function test_dispatched_store_api_route_runs_in_the_selected_currency( $request_uri, $referer, $dispatch ) {
		$original_session  = WC()->session;
		$original_currency = $original_session->get( MultiCurrency::CURRENCY_SESSION_KEY );
		$original_session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		$original_server         = $_SERVER;
		$_SERVER['REQUEST_URI']  = $request_uri;
		$_SERVER['HTTP_REFERER'] = $referer;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$seen = $this->dispatch_stub_routes( $dispatch );

			if ( 'direct' === $dispatch ) {
				$this->assertSame( [ 'store' => 'GBP' ], $seen );
			} else {
				$this->assertSame(
					[
						'merchant_before' => 'USD',
						'store'           => 'GBP',
					],
					$seen
				);
			}
		} finally {
			$_SERVER = $original_server;
			$original_session->set( MultiCurrency::CURRENCY_SESSION_KEY, $original_currency );
			WC()->session = $original_session;
		}
	}

	public function provider_store_api_route_dispatched_through_another_url() {
		$shop  = 'http://example.org/shop/';
		$admin = 'http://example.org/wp-admin/';

		$cases = [
			'mixed-case rest_route parameter'          => [ '/wp-json/', $shop, 'direct' ],
			'mixed-case rest_route, admin referer'     => [ '/wp-json/', $admin, 'direct' ],
			'merchant core batch then Store API batch' => [ '/wp-json/batch/v1', $shop, 'merchant_then_store_batch' ],
			'merchant core batch then Store API batch, admin referer' => [ '/wp-json/batch/v1', $admin, 'merchant_then_store_batch' ],
		];

		// WooCommerce 11.3.1 requires Store API requests to use its own batch endpoint.
		if ( version_compare( WC_VERSION, '11.3.1', '<' ) ) {
			$cases['merchant then Store API in one core batch'] = [ '/wp-json/batch/v1', $shop, 'mixed_core_batch' ];
		}

		return $cases;
	}

	public function test_dispatched_store_api_route_applies_the_geolocated_currency_with_an_admin_referer() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'GB';
			}
		);

		$original_server         = $_SERVER;
		$_SERVER['REQUEST_URI']  = '/wp-json/wc/v3/products';
		$_SERVER['HTTP_REFERER'] = 'http://example.org/wp-admin/';

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			// Nothing has selected a currency yet: going by the URL, `init_hooks()` didn't register the callbacks that do.
			$this->assertNull( WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY ) );

			$seen = $this->dispatch_stub_routes( 'store_batch' );

			$this->assertSame( 'GBP', WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY ) );
			$this->assertSame( 'GBP', $seen['store'] );
		} finally {
			$_SERVER = $original_server;
		}
	}

	/**
	 * When `rest_route` points at the Store API batch endpoint, `Utils::is_store_batch_request()` is true. The restore
	 * hook must still engage on the batched Store API sub-routes, so the cart runs in the shopper's selected currency
	 * rather than the store default.
	 */
	public function test_dispatched_store_batch_route_via_rest_route_body_runs_in_the_selected_currency() {
		// Clear the hooks of the instance created during set up, so only the instance below drives the currency.
		remove_all_filters( 'woocommerce_currency' );
		remove_all_filters( 'woocommerce_product_get_price' );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		$original_server         = $_SERVER;
		$original_request        = $_REQUEST;
		$_SERVER['REQUEST_URI']  = '/wp-json/';
		$_SERVER['HTTP_REFERER'] = 'http://example.org/wp-admin/';
		$_REQUEST['rest_route']  = '/wc/store/v1/batch';

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$seen = $this->dispatch_stub_routes( 'store_batch' );

			// The restore hook engages on the batched Store API sub-routes even though `rest_route` made the request
			// look like a plain batch call, so the cart runs in the shopper's currency rather than the store default.
			$this->assertSame( 'GBP', $seen['store'] );
		} finally {
			$_SERVER  = $original_server;
			$_REQUEST = $original_request;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * In cache-optimized mode, a Store API batch dispatched during a REST request without an admin referer
	 * still selects the session-less shopper's geolocated currency.
	 */
	public function test_dispatched_store_route_applies_geolocation_without_an_admin_referer_in_cache_mode() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'GB';
			}
		);

		$original_server         = $_SERVER;
		$_SERVER['REQUEST_URI']  = '/wp-json/wc/v3/products';
		$_SERVER['HTTP_REFERER'] = 'http://example.org/shop/';

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			// Going by the URL, `init` chose async rendering, so no currency has been selected yet.
			$this->assertNull( WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY ) );

			$seen = $this->dispatch_stub_routes( 'store_batch' );

			$this->assertSame( 'GBP', WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY ) );
			$this->assertSame( 'GBP', $seen['store'] );
		} finally {
			$_SERVER = $original_server;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * The "matched a Store API route" flag must not outlive the request that set it: an internal `rest_do_request()`
	 * to a Store API route (e.g. WooPay building its session) should not leave the surrounding request reclassified.
	 */
	public function test_matched_store_api_route_flag_does_not_outlive_the_request() {
		$original_server        = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-json/'; // Not a Store API URL, so only the flag can make it look like one.

		$seen_during = null;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$this->with_rest_server(
				function () use ( &$seen_during ) {
					register_rest_route(
						'wc/store/v1',
						'/mc-reset-stub',
						[
							'methods'             => 'POST',
							'callback'            => function () use ( &$seen_during ) {
								$seen_during = Utils::is_store_api_request();
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);

					$this->assertFalse( Utils::is_store_api_request() );

					rest_do_request( new WP_REST_Request( 'POST', '/wc/store/v1/mc-reset-stub' ) );

					// The matched route itself ran as a Store API request...
					$this->assertTrue( $seen_during );
					// ...but the flag was reset once its callbacks finished, so the surrounding request is not reclassified.
					$this->assertFalse( Utils::is_store_api_request() );
				}
			);
		} finally {
			$_SERVER = $original_server;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * The inverse of {@see test_matched_store_api_route_flag_does_not_outlive_the_request}: when the matched Store API
	 * route is itself the outer request and its handler makes a nested `rest_do_request()`, that nested request
	 * completing first must not clear the flag while the outer route is still running. Only the request that set the
	 * flag clears it, when it finishes.
	 */
	public function test_matched_store_api_route_flag_survives_a_nested_request() {
		$original_server        = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-json/'; // Not a Store API URL, so only the flag can make it look like one.

		$seen_before_nested = null;
		$seen_after_nested  = null;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$this->with_rest_server(
				function () use ( &$seen_before_nested, &$seen_after_nested ) {
					register_rest_route(
						'wc/store/v1',
						'/mc-nested-inner',
						[
							'methods'             => 'GET',
							'callback'            => function () {
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);
					register_rest_route(
						'wc/store/v1',
						'/mc-nested-outer',
						[
							'methods'             => 'POST',
							'callback'            => function () use ( &$seen_before_nested, &$seen_after_nested ) {
								$seen_before_nested = Utils::is_store_api_request();
								// The nested Store API call doesn't re-arm the match (the flag already classifies the
								// request), so its `rest_request_after_callbacks` would reset the outer route's flag
								// unless the reset is scoped to the request that set it.
								rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/mc-nested-inner' ) );
								$seen_after_nested = Utils::is_store_api_request();
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);

					$this->assertFalse( Utils::is_store_api_request() );

					rest_do_request( new WP_REST_Request( 'POST', '/wc/store/v1/mc-nested-outer' ) );

					// The matched outer route ran as a Store API request...
					$this->assertTrue( $seen_before_nested );
					// ...the nested request completing inside it did not clear the flag...
					$this->assertTrue( $seen_after_nested );
					// ...and the outer route's own completion did.
					$this->assertFalse( Utils::is_store_api_request() );
				}
			);
		} finally {
			$_SERVER = $original_server;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * A Store API route reached through a URL that didn't look like one must select the shopper's currency on the
	 * session that renders the response, which (for a Cart-Token request) loads after the restore handler runs. The
	 * handler arms a deferred selection on `woocommerce_cart_loaded_from_session`; firing that hook selects the
	 * geolocated currency, and `reset_matched_store_api_route()` detaches the callback once the route's callbacks
	 * finish so it does not outlive a route that never loads the cart.
	 */
	public function test_matched_store_api_route_defers_currency_selection_to_cart_load() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'GB';
			}
		);

		$original_server        = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-json/'; // Not a Store API URL, so only a matched route triggers the restore.

		$hook         = 'woocommerce_cart_loaded_from_session';
		$method       = 'select_currency_for_matched_store_api_route';
		$seen_armed   = null;
		$seen_at_load = null;

		// Whether any callback for the selection method is attached, regardless of the Multi-Currency instance that
		// armed it (the test's instance and the globally bootstrapped one both hook the request).
		$is_armed = function () use ( $hook, $method ) {
			if ( empty( $GLOBALS['wp_filter'][ $hook ] ) ) {
				return false;
			}
			foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks as $priority_callbacks ) {
				foreach ( $priority_callbacks as $registered ) {
					if ( is_array( $registered['function'] ) && ( $registered['function'][1] ?? '' ) === $method ) {
						return true;
					}
				}
			}
			return false;
		};

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			// Going by the `/wp-json/` URL, `init_hooks()` didn't register the callbacks that select a currency.
			$this->assertNull( WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY ) );

			$this->with_rest_server(
				function () use ( &$seen_armed, &$seen_at_load, $is_armed ) {
					register_rest_route(
						'wc/store/v1',
						'/mc-defer-stub',
						[
							'methods'             => 'GET',
							'callback'            => function () use ( &$seen_armed, &$seen_at_load, $is_armed ) {
								$seen_armed = $is_armed();
								// The restore handler already selected the geolocated currency inline. Clear it so the
								// value captured below can only come from the deferred callback firing on the cart-load
								// hook, as it would on the Cart-Token session that renders the response.
								WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, null );
								do_action( 'woocommerce_cart_loaded_from_session' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
								$seen_at_load = WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY );
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);

					$this->assertFalse( $is_armed() );

					rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/mc-defer-stub' ) );

					// The restore handler for the matched route armed the deferred selection while its callbacks ran...
					$this->assertTrue( $seen_armed );
					// ...firing the cart-load hook ran it, selecting the geolocated currency on the loaded session...
					$this->assertSame( 'GBP', $seen_at_load );
					// ...and `reset_matched_store_api_route()` detached it once the callbacks finished.
					$this->assertFalse( $is_armed() );
				}
			);
		} finally {
			$_SERVER = $original_server;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * A Cart-Token session loads inside the route callback, after the restore handler has resolved the currency from
	 * the session before it. When that session holds its own currency, the route must report that one.
	 *
	 * @dataProvider provider_route_loading_a_cart_session_with_its_own_currency
	 */
	public function test_matched_store_api_route_uses_the_currency_of_the_session_loaded_with_the_cart( $route ) {
		$pre_dispatch_currency = Currency_Code::POUND_STERLING;
		$cart_token_currency   = Currency_Code::CANADIAN_DOLLAR;

		remove_all_filters( 'woocommerce_currency' );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $pre_dispatch_currency );

		$original_server        = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-json/'; // Not a Store API URL, so only a matched route triggers the restore.

		$seen_before_load = null;
		$seen_after_load  = null;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$this->with_rest_server(
				function () use ( &$seen_before_load, &$seen_after_load, $cart_token_currency, $route ) {
					register_rest_route(
						'wc/store/v1',
						'/mc-session-stub',
						[
							'methods'             => 'GET',
							'callback'            => function () use ( &$seen_before_load, &$seen_after_load, $cart_token_currency ) {
								$seen_before_load = get_woocommerce_currency();
								WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $cart_token_currency );
								do_action( 'woocommerce_cart_loaded_from_session' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
								$seen_after_load = get_woocommerce_currency();
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);
					register_rest_route(
						'mc-test/v1',
						'/session',
						[
							'methods'             => 'GET',
							'callback'            => function () {
								return rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/mc-session-stub' ) );
							},
							'permission_callback' => '__return_true',
						]
					);

					rest_do_request( new WP_REST_Request( 'GET', $route ) );

					$this->assertSame( 'GBP', $seen_before_load );
					$this->assertSame( 'CAD', $seen_after_load );
				}
			);
		} finally {
			$_SERVER = $original_server;
			Utils::set_matched_store_api_route( false );
		}
	}

	/**
	 * `init_hooks()` doesn't register the stale totals check for a Store API route that looks like an admin API
	 * request, so the restore handler has to, or the cart loads its old totals under the new currency.
	 */
	public function test_matched_store_api_route_recalculates_stale_cart_totals_under_an_admin_referer() {
		// The instance loaded with the plugin would otherwise convert the prices and run the check itself.
		remove_all_filters( 'woocommerce_currency' );
		remove_all_filters( 'woocommerce_product_get_price' );
		remove_all_actions( 'woocommerce_cart_loaded_from_session' );

		$original_server = $_SERVER;

		$_SERVER['REQUEST_URI']  = '/wp-json/'; // Not a Store API URL, so only a matched route triggers the restore.
		$_SERVER['HTTP_REFERER'] = admin_url();

		$total_after_load = null;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$this->assertFalse( has_action( 'woocommerce_cart_loaded_from_session', [ $this->multi_currency, 'maybe_recalculate_cart_for_currency' ] ) );

			$this->add_product_to_cart();
			$this->with_cart_not_loaded(
				function () {
					$this->multi_currency->update_selected_currency( Currency_Code::POUND_STERLING );
				}
			);
			$this->assertEquals( 100, (float) WC()->session->get( 'cart_totals' )['total'] );

			$this->with_rest_server(
				function () use ( &$total_after_load ) {
					register_rest_route(
						'wc/store/v1',
						'/mc-stale-totals-stub',
						[
							'methods'             => 'GET',
							'callback'            => function () use ( &$total_after_load ) {
								$this->reload_cart_from_session();
								$total_after_load = (float) WC()->cart->get_totals()['total'];
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);

					rest_do_request( new WP_REST_Request( 'GET', '/wc/store/v1/mc-stale-totals-stub' ) );

					// 100 USD at 0.708099, rounded up to 0.50 and charmed by -0.1.
					$this->assertEqualsWithDelta( 70.90, $total_after_load, 0.001 );
				}
			);
		} finally {
			$_SERVER = $original_server;
			Utils::set_matched_store_api_route( false );
			WC()->cart->empty_cart();
		}
	}

	public function provider_route_loading_a_cart_session_with_its_own_currency() {
		return [
			'matched directly'               => [ '/wc/store/v1/mc-session-stub' ],
			'nested under a non-Store route' => [ '/mc-test/v1/session' ],
		];
	}

	/**
	 * @dataProvider provider_store_api_route_dispatched_on_a_non_rest_url
	 */
	public function test_store_api_route_dispatched_on_a_non_rest_url( $rest_route_in_body, $expected_store_api_request, $expected_currency_after_load ) {
		$pre_dispatch_currency = Currency_Code::POUND_STERLING;
		$cart_token_currency   = Currency_Code::CANADIAN_DOLLAR;

		remove_all_filters( 'woocommerce_currency' );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $pre_dispatch_currency );

		$original_server = $_SERVER;
		$original_post   = $_POST;

		$_SERVER['REQUEST_URI'] = '/';
		$_POST['rest_route']    = $rest_route_in_body;

		$seen_store_api_request = null;
		$seen_after_load        = null;

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$this->with_rest_server(
				function () use ( &$seen_store_api_request, &$seen_after_load, $cart_token_currency, $expected_store_api_request, $expected_currency_after_load ) {
					register_rest_route(
						'wc/store/v1',
						'/mc-non-rest-url-stub',
						[
							'methods'             => 'POST',
							'callback'            => function () use ( &$seen_store_api_request, &$seen_after_load, $cart_token_currency ) {
								$seen_store_api_request = Utils::is_store_api_request();
								get_woocommerce_currency();
								WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $cart_token_currency );
								do_action( 'woocommerce_cart_loaded_from_session' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
								$seen_after_load = get_woocommerce_currency();
								return rest_ensure_response( [ 'ok' => true ] );
							},
							'permission_callback' => '__return_true',
						]
					);

					rest_do_request( new WP_REST_Request( 'POST', '/wc/store/v1/mc-non-rest-url-stub' ) );

					$this->assertSame( $expected_store_api_request, $seen_store_api_request );
					$this->assertSame( $expected_currency_after_load, $seen_after_load );
					$this->assertFalse( Utils::is_store_api_request() );
				}
			);
		} finally {
			$_SERVER = $original_server;
			$_POST   = $original_post;
			Utils::set_matched_store_api_route( false );
		}
	}

	public function provider_store_api_route_dispatched_on_a_non_rest_url() {
		return [
			'rest_route in the request'          => [ '/wc/store/v1/mc-non-rest-url-stub', true, 'CAD' ],
			'internal dispatch on a normal page' => [ '', false, 'USD' ],
		];
	}

	/**
	 * A storefront REST request can carry `?currency=`, which `update_selected_currency_by_url()` persists to the
	 * session at `init:11` before the route is matched. The matched-route restore removes the REST overrides but does
	 * not (and cannot) undo that already-persisted value, so the Store API route runs in the query-param currency
	 * rather than a prior session currency.
	 */
	public function test_store_api_route_reached_through_another_url_keeps_the_query_param_currency() {
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		$original_server        = $_SERVER;
		$original_get           = $_GET;
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products?currency=cad';
		$_GET['currency']       = 'cad';

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();

			// A storefront REST request (non-admin Referer) registers the URL currency handler at `init:11`.
			$this->assertSame( 11, has_action( 'init', [ $this->multi_currency, 'update_selected_currency_by_url' ] ) );

			// Run the callbacks in the order the `init` action would: init() at 10, then the URL handler at 11.
			$this->multi_currency->init();
			$this->multi_currency->update_selected_currency_by_url();
			$this->assertSame( 'CAD', $this->multi_currency->get_selected_currency()->get_code() );

			$this->match_rest_route( '/wc/store/v1/cart/update-item' );

			// The store-currency REST override is gone, but `?currency=cad` was already persisted to the session at
			// init:11, so the Store API route runs in CAD; the restore does not revert to the prior GBP session value.
			$this->assertSame( 'CAD', $this->multi_currency->get_selected_currency()->get_code() );
		} finally {
			$_SERVER = $original_server;
			$_GET    = $original_get;
		}
	}

	public function test_store_api_route_reached_through_another_url_leaves_disabled_module_inert() {
		remove_all_filters( 'woocommerce_currency' );
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		$original_server        = $_SERVER;
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';

		try {
			$this->init_multi_currency( null, true, null, null, null, false );
			$this->multi_currency->init_hooks();
			$this->multi_currency->init();

			$this->match_rest_route( '/wc/store/v1/cart/update-item' );

			$this->assertFalse( has_filter( 'woocommerce_currency' ) );
		} finally {
			$_SERVER = $original_server;
		}
	}

	public function test_display_geolocation_currency_update_notice() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'CAD' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$this->multi_currency->display_geolocation_currency_update_notice();

		$this->expectOutputRegex( '/woocommerce-store-notice.+visiting from Canada.+\?currency=USD.+Use United States \(US\) dollar instead/' );
	}

	public function test_display_geolocation_currency_update_notice_does_not_display_if_using_default_currency() {
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
		$original_currency = WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::UNITED_STATES_DOLLAR );
		$locate_visitor = static function () {
			return Country_Code::UNITED_STATES;
		};
		add_filter( 'woocommerce_geolocate_ip', $locate_visitor );

		try {
			$geolocation = new Geolocation( $this->localization_service );
			$this->assertSame( 'USD', $geolocation->get_currency_by_customer_location() );
			$selected = $this->multi_currency->get_explicit_selected_currency();
			$this->assertSame( 'USD', $selected ? $selected->get_code() : null );
			$this->expectOutputString( '' );
			$this->multi_currency->display_geolocation_currency_update_notice();
		} finally {
			remove_filter( 'woocommerce_geolocate_ip', $locate_visitor );
			WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $original_currency );
		}
	}

	public function test_display_geolocation_currency_update_notice_does_not_display_if_using_other_currency_than_geolocated() {
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
		$original_currency = WC()->session->get( MultiCurrency::CURRENCY_SESSION_KEY );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );
		$locate_visitor = static function () {
			return Country_Code::CANADA;
		};
		add_filter( 'woocommerce_geolocate_ip', $locate_visitor );

		try {
			$geolocation = new Geolocation( $this->localization_service );
			$this->assertSame( 'CAD', $geolocation->get_currency_by_customer_location() );
			$selected = $this->multi_currency->get_explicit_selected_currency();
			$this->assertSame( 'GBP', $selected ? $selected->get_code() : null );
			$this->expectOutputString( '' );
			$this->multi_currency->display_geolocation_currency_update_notice();
		} finally {
			remove_filter( 'woocommerce_geolocate_ip', $locate_visitor );
			WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $original_currency );
		}
	}

	public function test_display_geolocation_currency_update_notice_prints_a_template_in_cache_mode_without_session() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( 'wcpay_multi_currency_rendering_mode', 'cache' );
		$this->init_multi_currency();
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		ob_start();
		$this->multi_currency->display_geolocation_currency_update_notice();
		$template = ob_get_clean();

		$this->assertStringStartsWith( '<template id="wcpay-geolocation-notice"><p class="woocommerce-store-notice', $template );
		$this->assertStringContainsString( 'visiting from <span data-wcpay-notice-country></span>.', $template );
		$this->assertStringContainsString( 'prices to <span data-wcpay-notice-currency></span> for', $template );
		$this->assertStringContainsString( 'href="?currency=USD">Use United States (US) dollar instead.</a>', $template );
		$this->assertStringContainsString( 'data-notice-id=""', $template );
		$this->assertStringNotContainsString( 'Canada', $template );
	}

	public function test_get_public_config_includes_geolocation_notice_with_the_server_rendered_notice_id() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, 'CAD' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		ob_start();
		$this->multi_currency->display_geolocation_currency_update_notice();
		preg_match( '/data-notice-id="([^"]+)"/', ob_get_clean(), $matches );
		$config = $this->multi_currency->get_public_config();

		$this->assertSame( 'CAD', $config['selected_currency'] );
		$this->assertSame(
			[
				'country_name'  => 'Canada',
				'currency_name' => 'Canadian dollar',
				'id'            => $matches[1],
			],
			$config['geolocation_notice']
		);
	}

	public function test_get_public_config_applies_notice_name_filters() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);
		$override_country  = function () {
			return 'Great White North';
		};
		$override_currency = function () {
			return 'loonies';
		};
		add_filter( 'wcpay_multi_currency_override_notice_country', $override_country );
		add_filter( 'wcpay_multi_currency_override_notice_currency_name', $override_currency );

		$config = $this->multi_currency->get_public_config();

		remove_filter( 'wcpay_multi_currency_override_notice_country', $override_country );
		remove_filter( 'wcpay_multi_currency_override_notice_currency_name', $override_currency );

		$this->assertSame( 'Great White North', $config['geolocation_notice']['country_name'] );
		$this->assertSame( 'loonies', $config['geolocation_notice']['currency_name'] );
	}

	public function test_get_public_config_turns_a_null_notice_name_into_an_empty_string() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);
		add_filter( 'wcpay_multi_currency_override_notice_country', '__return_null' );

		try {
			$config = $this->multi_currency->get_public_config();
		} finally {
			remove_filter( 'wcpay_multi_currency_override_notice_country', '__return_null' );
		}

		$this->assertSame( '', $config['geolocation_notice']['country_name'] );
	}

	public function test_get_public_config_decodes_notice_names_without_changing_the_notice_id() {
		update_option( self::ENABLED_CURRENCIES_OPTION, array_merge( $this->mock_enabled_currencies, [ Currency_Code::EURO ] ) );
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		$this->init_multi_currency();
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::EURO );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'BL';
			}
		);
		$override_currency = function () {
			return 'Euro &amp; cents';
		};
		add_filter( 'wcpay_multi_currency_override_notice_currency_name', $override_currency );

		try {
			ob_start();
			$this->multi_currency->display_geolocation_currency_update_notice();
			preg_match( '/data-notice-id="([^"]+)"/', ob_get_clean(), $matches );
			$config = $this->multi_currency->get_public_config();
		} finally {
			remove_filter( 'wcpay_multi_currency_override_notice_currency_name', $override_currency );
		}

		$this->assertSame( 'Saint Barthélemy', $config['geolocation_notice']['country_name'] );
		$this->assertSame( 'Euro & cents', $config['geolocation_notice']['currency_name'] );
		$this->assertSame( $matches[1], $config['geolocation_notice']['id'] );
	}

	public function test_get_public_config_has_no_geolocation_notice_when_auto_switching_is_off() {
		// WooCommerce counts a logged-in user as having a session, so the config reads the stored
		// CAD and only the auto-switching check keeps the notice out.
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, 'CAD' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$config = $this->multi_currency->get_public_config();

		$this->assertNull( $config['geolocation_notice'] );
	}

	public function test_get_public_config_has_no_geolocation_notice_for_the_store_currency() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'US';
			}
		);

		$config = $this->multi_currency->get_public_config();

		$this->assertSame( 'USD', $config['selected_currency'] );
		$this->assertNull( $config['geolocation_notice'] );
	}

	public function test_get_public_config_has_no_geolocation_notice_for_a_currency_other_than_the_geolocated_one() {
		update_option( 'wcpay_multi_currency_enable_auto_currency', 'yes' );
		// WooCommerce counts a logged-in user as having a session, so the config reads the
		// currency the visitor picked instead of the geolocated one.
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter(
			'woocommerce_geolocate_ip',
			function () {
				return 'CA';
			}
		);

		$config = $this->multi_currency->get_public_config();

		$this->assertSame( 'GBP', $config['selected_currency'] );
		$this->assertNull( $config['geolocation_notice'] );
	}

	public function test_get_price_returns_price_in_default_currency() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, get_woocommerce_currency() );

		$this->assertSame( 5.0, $this->multi_currency->get_price( '5.0', 'product' ) );
	}

	public function test_get_price_returns_price_if_unsupported_type() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, get_woocommerce_currency() );

		$this->assertSame( 5.0, $this->multi_currency->get_price( '5.0', 'unsupported_type' ) );
	}

	public function test_get_price_returns_converted_product_price_with_charm() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_true' );

		// 0.708099 * 10 = 7,08099 -> ceiled to 7.5 -> 7.5 - 0.1 = 7.4
		$this->assertSame( 7.4, $this->multi_currency->get_price( '10.0', 'product' ) );
	}

	public function test_get_price_returns_converted_shipping_price_with_charm() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_false' );

		// 0.708099 * 10 = 7,08099 -> ceiled to 7.5 -> 7.5 - 0.1 = 7.4
		$this->assertSame( 7.4, $this->multi_currency->get_price( '10.0', 'shipping' ) );
	}

	public function test_get_price_returns_converted_shipping_price_without_charm() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_true' );

		// 0.708099 * 10 = 7,08099 -> ceiled to 7.5 -> 7.5 + 0.0 = 7.5
		$this->assertSame( 7.5, $this->multi_currency->get_price( '10.0', 'shipping' ) );
	}

	/**
	 * A zero-priced shippable product keeps every cart line total the same in both currencies, so
	 * WooCommerce's shipping-package hash only changes on a switch because of the Multi-Currency marker.
	 */
	public function test_shipping_rate_is_rebuilt_after_currency_switch() {
		$product = WC_Helper_Product::create_simple_product( false );
		$product->set_regular_price( 0 );
		$product->save();
		$product = wc_get_product( $product->get_id() );

		$shipping_instance = new ReflectionProperty( WC_Shipping::class, '_instance' );
		if ( PHP_VERSION_ID < 80100 ) {
			$shipping_instance->setAccessible( true );
		}
		$original_shipping = $shipping_instance->getValue();
		$original_customer = WC()->customer;
		$original_cart     = WC()->cart;

		$this->capture_option_cache(
			'_transient_wc_shipping_method_count',
			'_transient_timeout_wc_shipping_method_count',
			'_transient_wc_shipping_method_count_legacy',
			'_transient_timeout_wc_shipping_method_count_legacy'
		);
		$this->restore_captured_option_cache_on_tear_down();

		$flat_rate        = static function () {
			return [
				'enabled'    => 'yes',
				'title'      => 'Flat rate',
				'tax_status' => 'none',
				'cost'       => '20',
			];
		};
		$cache_version    = static function () {
			return 'wcpay-currency-switch-test';
		};
		$choose_flat_rate = static function ( $chosen_method, $rates ) {
			return isset( $rates['legacy_flat_rate'] ) ? 'legacy_flat_rate' : $chosen_method;
		};

		$this->original_cart_session = WC()->session;
		try {
			$shipping_instance->setValue( null, null );
			WC()->session = new WC_Session_Handler();
			WC()->session->set( 'cart', [] );
			WC()->cart = new WC_Cart();

			add_filter( 'pre_option_woocommerce_flat_rate_settings', $flat_rate );
			add_filter( 'pre_transient_shipping-transient-version', $cache_version );
			// Select the fixture's real quote after any existing store preference.
			add_filter( 'woocommerce_shipping_chosen_method', $choose_flat_rate, PHP_INT_MAX, 2 );
			WC()->shipping()->load_shipping_methods();

			// Legacy flat rates require a real shipping destination, including on WooCommerce 7.6.
			WC()->customer = clone $original_customer;
			WC()->customer->set_shipping_country( Country_Code::UNITED_STATES );

			$cart = WC()->cart;
			$cart->get_cart(); // Load the empty session before seeding the cart.
			$key = $cart->generate_cart_id( $product->get_id() );
			$cart->set_cart_contents(
				[
					$key => [
						'key'          => $key,
						'data'         => $product,
						'product_id'   => $product->get_id(),
						'variation_id' => 0,
						'variation'    => [],
						'quantity'     => 1,
					],
				]
			);

			// Build and cache the rate while USD is selected.
			$cart->calculate_totals();
			$this->assertSame( 20.0, (float) $cart->get_shipping_total() );

			$this->multi_currency->update_selected_currency( Currency_Code::CANADIAN_DOLLAR );
			$cart->calculate_totals();

			// ceil( 20 * 1.206823 ) = 25.
			$this->assertSame( 25.0, (float) $cart->get_shipping_total() );
		} finally {
			remove_filter( 'pre_option_woocommerce_flat_rate_settings', $flat_rate );
			remove_filter( 'pre_transient_shipping-transient-version', $cache_version );
			remove_filter( 'woocommerce_shipping_chosen_method', $choose_flat_rate, PHP_INT_MAX );
			$shipping_instance->setValue( null, $original_shipping );
			WC()->customer = $original_customer;
			WC()->cart     = $original_cart;
		}
	}

	public function test_get_price_returns_converted_coupon_price_without_adjustments() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_false' );

		// 0.708099 * 10 = 7.08099.
		// round( 7.08099, 2 ) = 7.08.
		$this->assertSame( 7.08, $this->multi_currency->get_price( '10.0', 'coupon' ) );
	}

	public function test_get_price_converts_to_the_given_currency_instead_of_the_selected_one() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );

		$this->assertSame( 10.0, $this->multi_currency->get_price( '10.0', 'coupon', $this->multi_currency->get_default_currency() ) );

		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, get_woocommerce_currency() );

		// 0.708099 * 10 = 7.08099.
		// round( 7.08099, 2 ) = 7.08.
		$this->assertSame( 7.08, $this->multi_currency->get_price( '10.0', 'coupon', $this->multi_currency->get_enabled_currencies()['GBP'] ) );
	}

	public function test_get_price_returns_converted_exchange_rate_without_adjustments() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_false' );

		// 0.708099 * 10 = 7.08099.
		// round( 7.08099, 2 ) = 7.08.
		$this->assertSame( 7.08, $this->multi_currency->get_price( '10.0', 'exchange_rate' ) );
	}

	public function test_get_price_returns_converted_tax_price() {
		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_false' );

		// 0.708099 * 10 = 7.08099.
		// round( 7.08099, 2 ) = 7.08.
		$this->assertSame( 7.08, $this->multi_currency->get_price( '10.0', 'tax' ) );
	}

	/**
	 * @dataProvider get_price_provider
	 */
	public function test_get_price_converts_using_ceil_and_precision( $target_price, $precision, $expected ) {
		add_filter( 'wcpay_multi_currency_apply_charm_only_to_products', '__return_true' );
		$this->mock_currency_settings(
			'GBP',
			[
				'price_rounding' => $precision,
				'exchange_rate'  => 'manual',
				'manual_rate'    => $target_price,
			]
		);

		$this->init_multi_currency();

		WC()->session->set( WCPay\MultiCurrency\MultiCurrency::CURRENCY_SESSION_KEY, 'GBP' );

		$this->assertSame( $expected, $this->multi_currency->get_price( 1, 'shipping' ) );
	}

	/**
	 * @dataProvider get_raw_conversion_provider
	 */
	public function test_get_raw_conversion( $amount, $to_currency, $from_currency, $expected ) {
		$converted = $this->multi_currency->get_raw_conversion( $amount, $to_currency, $from_currency );

		$this->assertEqualsWithDelta( $expected, $converted, 1e-12 );
	}

	public function get_raw_conversion_provider() {
		return [
			'CAD'     => [ 10.00, Currency_Code::CANADIAN_DOLLAR, '', 12.06823 ],
			'GBP CAD' => [ 10.00, Currency_Code::POUND_STERLING, Currency_Code::CANADIAN_DOLLAR, 5.867463579994747 ],
			'CAD GBP' => [ 10.00, Currency_Code::CANADIAN_DOLLAR, Currency_Code::POUND_STERLING, 17.043139448015037 ],
		];
	}

	/**
	 * @dataProvider get_raw_conversion_exception_provider
	 */
	public function test_get_raw_conversion_throws_exception_on_unavailable_currency( $amount, $to_currency, $from_currency ) {
		// Arrange/Assert: Set expected exception and message.
		$this->expectException( InvalidCurrencyException::class );
		$this->expectExceptionMessage( 'Invalid currency passed to get_raw_conversion: BANANA' );

		// Act: Attempt to get the conversion.
		$this->multi_currency->get_raw_conversion( $amount, $to_currency, $from_currency );
	}

	public function get_raw_conversion_exception_provider() {
		return [
			'CAD banana' => [ 10.00, 'CAD', 'banana' ],
			'banana CAD' => [ 10.00, 'banana', 'CAD' ],
		];
	}

	/**
	 * @dataProvider provider_selected_disabled_currency_operands
	 */
	public function test_get_raw_conversion_accepts_the_selected_currency_when_it_is_not_enabled( string $to_currency, string $from_currency, float $expected ) {
		$this->put_subscription_renewal_in_cart( Currency_Code::EURO );

		$converted = $this->multi_currency->get_raw_conversion( 10.0, $to_currency, $from_currency );

		$this->assertEqualsWithDelta( $expected, $converted, 0.000001 );
	}

	public function provider_selected_disabled_currency_operands(): array {
		return [
			'to the selected currency'   => [ Currency_Code::EURO, '', 8.26381 ],
			'from the selected currency' => [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::EURO, 12.100956 ],
		];
	}

	public function test_get_raw_conversion_throws_for_a_disabled_currency_that_is_not_selected() {
		$this->put_subscription_renewal_in_cart( Currency_Code::EURO );

		$this->expectException( InvalidCurrencyException::class );
		$this->expectExceptionMessage( 'Invalid currency passed to get_raw_conversion: CLP' );

		$this->multi_currency->get_raw_conversion( 10.0, Currency_Code::CHILEAN_PESO );
	}

	public function test_get_raw_conversion_throws_exception_on_invalid_from_rate() {
		// Arrange: Update a valid currency to be enabled and have a zero conversion rate.
		$this->mock_enabled_currencies[]        = 'BAM';
		$this->mock_available_currencies['BAM'] = 0;

		// Arrange: Add the new available currencies to the cache.
		$this->mock_cached_currencies = [
			'currencies' => $this->mock_available_currencies,
			'updated'    => $this->timestamp_for_testing,
			'expires'    => $this->timestamp_for_testing + DAY_IN_SECONDS,
		];

		// Arrange: Update the enabled currencies in the db and init MC again.
		update_option( self::ENABLED_CURRENCIES_OPTION, $this->mock_enabled_currencies );
		$this->init_multi_currency();

		// Arrange/Assert: Set expected exception and message.
		$this->expectException( InvalidCurrencyRateException::class );
		$this->expectExceptionMessage( 'Invalid rate for from_currency in get_raw_conversion: 0' );

		// Act: Attempt to get the conversion.
		$this->multi_currency->get_raw_conversion( 10, 'CAD', 'BAM' );
	}

	public function test_get_cached_currencies_with_no_server_connection() {
		// Need to create a new instance of MultiCurrency with a different $mock_api_client
		// Because the mock return value of 'is_server_connected' cannot be overridden.
		$mock_api_client = $this->createMock( MultiCurrencyApiClientInterface::class );

		$mock_api_client->method( 'is_server_connected' )->willReturn( false );

		$this->init_multi_currency( $mock_api_client );

		$this->mock_cache->method( 'get' )->willReturn( $this->mock_cached_currencies );

		$this->assertEquals(
			$this->mock_cached_currencies,
			$this->multi_currency->get_cached_currencies()
		);
	}

	public function test_get_cached_currencies_with_account_rejected() {
		$this->mock_cache
			->expects( $this->once() )
			->method( 'get' )
			->willReturn( null );

		$this->mock_account
			->expects( $this->once() )
			->method( 'is_account_rejected' )
			->willReturn( true );

		$this->mock_cache
			->expects( $this->never() )
			->method( 'get_or_add' );

		$this->assertEquals(
			null,
			$this->multi_currency->get_cached_currencies()
		);
	}

	public function test_get_cached_currencies_fetches_from_server() {
		$get_or_add_call_count = 1;
		$mock_cache            = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache
			->expects( $this->exactly( 2 ) )
			->method( 'get_or_add' )
			->with( MultiCurrencyCacheInterface::CURRENCIES_KEY, $this->anything(), $this->anything() )
			->willReturnCallback(
				function ( $key, $generator, $_unused_validator ) use ( &$get_or_add_call_count ) {
					if ( 1 === $get_or_add_call_count ) {
						// Call that happens inside the init function in MultiCurrency, still use cached data.
						$get_or_add_call_count++;
						return $this->mock_cached_currencies;
					} else {
						// Second call from get_cached_currencies below.
						return $generator();
					}
				}
			);

		$this->init_multi_currency( null, true, null, $mock_cache );

		$currency_from = strtolower( get_woocommerce_currency() );
		$currencies_to = get_woocommerce_currencies();
		unset( $currencies_to[ $currency_from ] );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_currency_rates' )
			->with( $currency_from )
			->willReturn( $this->mock_available_currencies );

		$result = $this->multi_currency->get_cached_currencies();

		// Assert that the currencies and the time updated were returned.
		$this->assertArrayHasKey( 'currencies', $result );
		$this->assertArrayHasKey( 'updated', $result );
		$this->assertEquals(
			$this->mock_available_currencies,
			$result['currencies']
		);
	}

	public function test_get_cached_currencies_uses_store_currency_when_woocommerce_currency_is_filtered() {
		$get_or_add_call_count = 1;
		$mock_cache            = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache
			->expects( $this->exactly( 2 ) )
			->method( 'get_or_add' )
			->with( MultiCurrencyCacheInterface::CURRENCIES_KEY, $this->anything(), $this->anything() )
			->willReturnCallback(
				function ( $key, $generator, $_unused_validator ) use ( &$get_or_add_call_count ) {
					if ( 1 === $get_or_add_call_count ) {
						// Call that happens inside the init function in MultiCurrency, still use cached data.
						$get_or_add_call_count++;
						return $this->mock_cached_currencies;
					}

					// Second call from get_cached_currencies below.
					return $generator();
				}
			);

		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'wcpay_multi_currency_store_currency', 'USD' );
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => 'EUR', 999 );

		$this->init_multi_currency( null, true, null, $mock_cache );

		$this->mock_api_client
			->expects( $this->once() )
			->method( 'get_currency_rates' )
			->with( 'usd' )
			->willReturn( $this->mock_available_currencies );

		$this->multi_currency->get_cached_currencies();
	}

	public function test_storefront_integration_init_with_compatible_themes() {
		// Need to create a new instance of MultiCurrency to re-evaluate new theme.
		$this->mock_theme( 'storefront' );

		$this->init_multi_currency();
		$this->assertNotNull( $this->multi_currency->get_storefront_integration() );
	}

	public function test_storefront_integration_does_not_init_with_incompatible_themes() {
		// Need to create a new instance of MultiCurrency to re-evaluate new theme.
		$this->mock_theme( 'not_storefront' );

		$this->init_multi_currency();
		$this->assertNull( $this->multi_currency->get_storefront_integration() );
	}

	public function test_add_order_meta_on_refund_skips_default_currency() {
		$order = wc_create_order();
		$order->set_currency( 'USD' );

		$refund = wc_create_refund( [ 'order_id' => $order->get_id() ] );
		$refund->set_currency( 'USD' );

		$this->multi_currency->add_order_meta_on_refund( $order->get_id(), $refund->get_id() );

		// Get the order from the database.
		$refund = wc_get_order( $refund->get_id() );

		$this->assertFalse( $refund->meta_exists( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertFalse( $refund->meta_exists( '_wcpay_multi_currency_order_default_currency' ) );
	}

	public function test_add_order_meta_on_refund_with_no_stripe_exchange_rate() {
		$order = wc_create_order();
		$order->set_currency( 'GBP' );
		$order->save();

		$order->update_meta_data( '_wcpay_multi_currency_order_exchange_rate', '0.71' );
		$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', 'USD' );
		$order->save_meta_data();

		$refund = wc_create_refund( [ 'order_id' => $order->get_id() ] );
		$refund->set_currency( 'GBP' );
		$refund->save();

		$this->multi_currency->add_order_meta_on_refund( $order->get_id(), $refund->get_id() );

		// Get the order from the database.
		$refund = wc_get_order( $refund->get_id() );

		$this->assertEquals( '0.71', $refund->get_meta( '_wcpay_multi_currency_order_exchange_rate', true ) );
		$this->assertEquals( 'USD', $refund->get_meta( '_wcpay_multi_currency_order_default_currency', true ) );
		$this->assertFalse( $refund->meta_exists( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_add_order_meta_on_refund_skips_order_without_multi_currency_rate() {
		// An order Multi-Currency did not convert, such as one placed through a third-party currency
		// switcher, can still carry the Stripe rate from its charge.
		$order = wc_create_order();
		$order->set_currency( 'EUR' );
		$order->save();

		$order->update_meta_data( '_wcpay_multi_currency_stripe_exchange_rate', '1.11718' );
		$order->save_meta_data();

		$refund = wc_create_refund( [ 'order_id' => $order->get_id() ] );
		$refund->set_currency( 'EUR' );
		$refund->save();

		$this->multi_currency->add_order_meta_on_refund( $order->get_id(), $refund->get_id() );

		// Get the order from the database.
		$refund = wc_get_order( $refund->get_id() );

		$this->assertFalse( $refund->meta_exists( '_wcpay_multi_currency_order_exchange_rate' ) );
		$this->assertFalse( $refund->meta_exists( '_wcpay_multi_currency_order_default_currency' ) );
		$this->assertFalse( $refund->meta_exists( '_wcpay_multi_currency_stripe_exchange_rate' ) );
	}

	public function test_add_order_meta_on_refund() {
		$order = wc_create_order();
		$order->set_currency( 'GBP' );
		$order->save();

		$order->update_meta_data( '_wcpay_multi_currency_order_exchange_rate', '0.71' );
		$order->update_meta_data( '_wcpay_multi_currency_stripe_exchange_rate', '0.724' );
		$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', 'USD' );
		$order->save_meta_data();

		$refund = wc_create_refund( [ 'order_id' => $order->get_id() ] );
		$refund->set_currency( 'GBP' );
		$refund->save();

		$this->multi_currency->add_order_meta_on_refund( $order->get_id(), $refund->get_id() );

		// Get the order from the database.
		$refund = wc_get_order( $refund->get_id() );

		$this->assertEquals( '0.71', $refund->get_meta( '_wcpay_multi_currency_order_exchange_rate', true ) );
		$this->assertEquals( 'USD', $refund->get_meta( '_wcpay_multi_currency_order_default_currency', true ) );
		$this->assertEquals( '0.724', $refund->get_meta( '_wcpay_multi_currency_stripe_exchange_rate', true ) );
	}

	public function test_init_rest_api_registers_routes_when_admin_screen_is_set() {
		$this->with_admin_screen(
			'edit-page',
			function () {
				$this->with_rest_server(
					function ( WP_REST_Server $server ) {
						$routes = $server->get_routes( 'wc/v3' );
						$this->assertArrayHasKey( '/wc/v3/payments/multi-currency/currencies', $routes );
					}
				);
			}
		);
	}

	public function test_enabled_currencies_option_as_string_does_not_fatal() {
		update_option( 'wcpay_multi_currency_enabled_currencies', '' );
		$this->multi_currency->init();
		$this->assertEquals( '', get_option( 'wcpay_multi_currency_enabled_currencies', false ) );
	}

	public function test_get_cached_currencies_with_no_stripe_connection() {
		$this->init_multi_currency( null, false );
		$this->mock_cache->method( 'get' )->willReturn( $this->mock_cached_currencies );
		$this->assertEquals(
			$this->mock_cached_currencies,
			$this->multi_currency->get_cached_currencies()
		);
	}

	public function test_get_available_currencies_returns_store_currency_with_no_stripe_connection() {
		$expected = [
			'USD' => new WCPay\MultiCurrency\Currency( $this->localization_service, 'USD', 1 ),
		];
		$this->init_multi_currency( null, false );
		$this->assertEquals( $expected, $this->multi_currency->get_available_currencies() );
	}

	public function test_get_switcher_widget_markup() {
		$expected = '<div class="widget ">		<form>
						<select
				name="currency"
				class="js-woopayments-currency-switcher"
				aria-label="Select your currency"
				onchange="this.form.submit()"
			>
				<option value="USD" selected>&#36; USD</option><option value="BIF">Fr BIF</option><option value="CAD">&#36; CAD</option><option value="GBP">&pound; GBP</option>			</select>
		</form>
		</div>';

		$this->multi_currency->init_widgets();
		try {
			$this->assertEquals( $expected, $this->multi_currency->get_switcher_widget_markup() );
		} finally {
			unregister_widget( $this->multi_currency->get_currency_switcher_widget() );
		}
	}

	public function test_get_switcher_widget_markup_when_widget_instance_is_null() {
		$mock_multi_currency = $this
			->getMockBuilder( WCPay\MultiCurrency\MultiCurrency::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_currency_switcher_widget' ] )
			->getMock();

		$mock_multi_currency->method( 'get_currency_switcher_widget' )->willReturn( null );

		$this->assertEquals( '', $mock_multi_currency->get_switcher_widget_markup() );
	}

	public function test_validate_currency_code_returns_existing_currency_code() {
		$this->assertEquals( 'CAD', $this->multi_currency->validate_currency_code( 'CAD' ) );
		$this->assertEquals( 'CAD', $this->multi_currency->validate_currency_code( 'cAd' ) );
		$this->assertEquals( 'CAD', $this->multi_currency->validate_currency_code( 'cad' ) );
	}

	public function test_validate_currency_code_returns_false_on_non_matching_currency_code() {
		$this->assertEquals( false, $this->multi_currency->validate_currency_code( 'XXX' ) );
		$this->assertEquals( false, $this->multi_currency->validate_currency_code( 'YYY' ) );
	}

	public function test_is_simulation_enabled() {
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->assertFalse( $this->multi_currency->is_simulation_enabled() );
		$_GET = [
			'is_mc_onboarding_simulation' => true,
			'enable_storefront_switcher'  => true,
		];
		$this->multi_currency->possible_simulation_activation();
		$this->assertTrue( $this->multi_currency->is_simulation_enabled() );
	}

	public function test_get_multi_currency_onboarding_simulation_variables_for_a_shop_manager() {
		$shop_manager_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $shop_manager_id );
		$_GET = [
			'is_mc_onboarding_simulation' => true,
			'enable_storefront_switcher'  => true,
			'enable_auto_currency'        => true,
		];

		$this->assertSame(
			[
				'enable_storefront_switcher' => true,
				'enable_auto_currency'       => true,
			],
			$this->multi_currency->get_multi_currency_onboarding_simulation_variables()
		);
	}

	public function test_get_multi_currency_onboarding_simulation_variables_is_empty_for_a_guest() {
		wp_set_current_user( 0 );
		$_GET = [
			'is_mc_onboarding_simulation' => true,
			'enable_storefront_switcher'  => true,
			'enable_auto_currency'        => true,
		];

		$this->assertSame( [], $this->multi_currency->get_multi_currency_onboarding_simulation_variables() );
	}

	public function test_get_multi_currency_onboarding_simulation_variables_is_empty_for_a_logged_in_non_merchant() {
		$subscriber_id = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber_id );
		$_GET = [
			'is_mc_onboarding_simulation' => true,
			'enable_storefront_switcher'  => true,
		];

		$this->assertSame( [], $this->multi_currency->get_multi_currency_onboarding_simulation_variables() );
	}

	public function test_get_multi_currency_onboarding_simulation_variables() {
		$_GET = [];
		unset( $_SERVER['HTTP_REFERER'] );
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		$this->assertFalse( $this->multi_currency->is_simulation_enabled() );

		$this->assertEquals( [], $this->multi_currency->get_multi_currency_onboarding_simulation_variables() );

		$_GET = [
			'is_mc_onboarding_simulation' => false,
			'enable_storefront_switcher'  => true,
		];

		$this->assertEquals( [], $this->multi_currency->get_multi_currency_onboarding_simulation_variables() );

		$_GET = [
			'is_mc_onboarding_simulation' => true,
		];

		$this->assertEquals(
			[
				'enable_storefront_switcher' => false,
				'enable_auto_currency'       => false,
			],
			$this->multi_currency->get_multi_currency_onboarding_simulation_variables()
		);

		$_GET = [
			'is_mc_onboarding_simulation' => true,
			'enable_storefront_switcher'  => true,
		];

		$this->assertEquals(
			[
				'enable_storefront_switcher' => true,
				'enable_auto_currency'       => false,
			],
			$this->multi_currency->get_multi_currency_onboarding_simulation_variables()
		);

		$_GET                    = [];
		$_SERVER['HTTP_REFERER'] = '?is_mc_onboarding_simulation=true&enable_auto_currency=true&enable_storefront_switcher=true';

		$this->assertEquals(
			[
				'enable_storefront_switcher' => true,
				'enable_auto_currency'       => true,
			],
			$this->multi_currency->get_multi_currency_onboarding_simulation_variables()
		);
	}

	public function test_set_new_customer_currency_meta_updates_user_meta_from_session() {
		$expected = 'GBP';
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, $expected );

		$this->multi_currency->set_new_customer_currency_meta( self::LOGGED_IN_USER_ID, [], '' );
		$this->assertSame( $expected, get_user_meta( self::LOGGED_IN_USER_ID, MultiCurrency::CURRENCY_META_KEY, true ) );
	}

	public function test_set_new_customer_currency_meta_does_not_update_user_meta_if_no_user_passed() {
		$this->multi_currency->set_new_customer_currency_meta( 0, [], '' );
		$this->assertSame( '', get_user_meta( self::LOGGED_IN_USER_ID, MultiCurrency::CURRENCY_META_KEY, true ) );
	}

	public function test_set_new_customer_currency_meta_does_not_update_user_meta_if_no_session_currency() {
		$this->multi_currency->set_new_customer_currency_meta( self::LOGGED_IN_USER_ID, [], '' );
		$this->assertSame( '', get_user_meta( self::LOGGED_IN_USER_ID, MultiCurrency::CURRENCY_META_KEY, true ) );
	}

	public function get_price_provider() {
		return [
			[ '5.2401', '0.00', 5.24 ], // Even though the precision is 0.00 we make sure the amount is rounded to the currency's number of digits.
			[ '5.2499', '0.00', 5.25 ], // Even though the precision is 0.00 we make sure the amount is rounded to the currency's number of digits.
			[ '5.2499', '0.25', 5.25 ],
			[ '5.2500', '0.25', 5.25 ],
			[ '5.2501', '0.25', 5.50 ],
			[ '5.4999', '0.50', 5.50 ],
			[ '5.5000', '0.50', 5.50 ],
			[ '5.5001', '0.50', 6.00 ],
			[ '4.9999', '1.00', 5.00 ],
			[ '5.0000', '1.00', 5.00 ],
			[ '5.0001', '1.00', 6.00 ],
			[ '4.9999', '5.00', 5.00 ],
			[ '5.0000', '5.00', 5.00 ],
			[ '5.0001', '5.00', 10.00 ],
			[ '9.9999', '10.00', 10.00 ],
			[ '10.000', '10.00', 10.00 ],
			[ '10.0001', '10.00', 20.00 ],
		];
	}

	/**
	 * @dataProvider get_has_additional_currencies_enabled_provider
	 */
	public function test_has_additional_currencies_enabled( $currencies, $expected ) {
		update_option( self::ENABLED_CURRENCIES_OPTION, $currencies );
		$this->init_multi_currency();

		$this->assertSame( $expected, $this->multi_currency->has_additional_currencies_enabled() );
	}

	public function get_has_additional_currencies_enabled_provider() {
		return [
			[ [], false ],
			[ [ 'USD' ], false ],
			[ [ 'USD', 'EUR' ], true ],
		];
	}

	public function test_get_all_customer_currencies() {
		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );

		$mock_orders = [];

		$mock_orders[] = $this->add_mock_order_with_currency_meta( 'GBP' );
		$mock_orders[] = $this->add_mock_order_with_currency_meta( 'EUR' );
		$mock_orders[] = $this->add_mock_order_with_currency_meta( 'USD' );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->with( MultiCurrencyCacheInterface::CURRENCIES_KEY, $this->anything(), $this->anything() )
			->willReturn( $this->mock_cached_currencies );

		$this->init_multi_currency( null, true, null, $mock_cache );

		$result = $this->multi_currency->get_all_customer_currencies();

		$this->assertEquals( [ 'EUR', 'GBP', 'USD' ], $result );

		foreach ( $mock_orders as $order_id ) {
			wp_delete_post( $order_id, true );
		}
	}

	public function test_get_all_customer_currencies_with_option_data() {
		$mock_option_data = [ 'GBP', 'EUR', 'USD' ];
		update_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY, $mock_option_data );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->with( MultiCurrencyCacheInterface::CURRENCIES_KEY, $this->anything(), $this->anything() )
			->willReturn( $this->mock_cached_currencies );

		$this->init_multi_currency( null, true, null, $mock_cache );

		$result = $this->multi_currency->get_all_customer_currencies();

		$this->assertEquals( [ 'GBP', 'EUR', 'USD' ], $result );

		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );
	}

	/**
	 * Tests that if the option data is invalid, the currencies are fetched from the database.
	 *
	 * @dataProvider get_all_customer_currencies_with_invalid_option_data_provider
	 */
	public function test_get_all_customer_currencies_with_invalid_option_data( $option_data ) {
		update_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY, $option_data );

		$mock_orders = [];

		$mock_orders[] = $this->add_mock_order_with_currency_meta( 'GBP' );
		$mock_orders[] = $this->add_mock_order_with_currency_meta( 'EUR' );
		$mock_orders[] = $this->add_mock_order_with_currency_meta( 'USD' );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache
			->expects( $this->once() )
			->method( 'get_or_add' )
			->with( MultiCurrencyCacheInterface::CURRENCIES_KEY, $this->anything(), $this->anything() )
			->willReturn( $this->mock_cached_currencies );

		$this->init_multi_currency( null, true, null, $mock_cache );

		$result = $this->multi_currency->get_all_customer_currencies();

		$this->assertEquals( [ 'EUR', 'GBP', 'USD' ], $result );

		foreach ( $mock_orders as $order_id ) {
			wp_delete_post( $order_id, true );
		}

		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );
	}

	public function get_all_customer_currencies_with_invalid_option_data_provider() {
		return [
			'Empty string' => [ '' ],
			'Invalid data' => [ 'invalid-data' ],
			'Empty array'  => [ [] ],
		];
	}

	public function test_get_store_currencies_returns_expected() {
		// Arrange: Get the expected values.
		$expected = [
			'available' => $this->multi_currency->get_available_currencies(),
			'enabled'   => $this->multi_currency->get_enabled_currencies(),
			'default'   => $this->multi_currency->get_default_currency(),
		];

		// Act: Get the store's currencies.
		$store_currencies = $this->multi_currency->get_store_currencies();

		// Assert: Confirm expected equals result.
		$this->assertSame( $expected, $store_currencies );
	}

	/**
	 * @dataProvider get_single_currency_settings_provider
	 */
	public function test_get_single_currency_settings_returns_correctly( $exchange_rate_type, $manual_rate, $price_rounding, $price_charm ) {
		// Arrange: Set the currency code and the values in the database for the currency.
		$currency_code = 'eur';
		if ( ! is_null( $exchange_rate_type ) ) {
			update_option( 'wcpay_multi_currency_exchange_rate_' . $currency_code, $exchange_rate_type );
		} else {
			// If this option isn't set, the default is automatic.
			$exchange_rate_type = 'automatic';
		}
		if ( ! is_null( $manual_rate ) ) {
			update_option( 'wcpay_multi_currency_manual_rate_' . $currency_code, $manual_rate );
		}
		if ( ! is_null( $price_rounding ) ) {
			update_option( 'wcpay_multi_currency_price_rounding_' . $currency_code, $price_rounding );
		}
		if ( ! is_null( $price_charm ) ) {
			update_option( 'wcpay_multi_currency_price_charm_' . $currency_code, $price_charm );
		}

		// Arrange: Set the expected outcome.
		$expected = [
			'exchange_rate_type' => $exchange_rate_type,
			'manual_rate'        => $manual_rate,
			'price_rounding'     => $price_rounding,
			'price_charm'        => $price_charm,
		];

		// Act: Get the currency settings.
		$results = $this->multi_currency->get_single_currency_settings( strtoupper( $currency_code ) );

		// Assert: Confirm the results are correct.
		$this->assertSame( $expected, $results );
	}

	public function get_single_currency_settings_provider() {
		return [
			'manual'      => [
				'exchange_rate_type' => 'manual',
				'manual_rate'        => (float) 2,
				'price_rounding'     => (float) 1,
				'price_charm'        => (float) 0,
			],
			'automatic'   => [
				'exchange_rate_type' => 'automatic',
				'manual_rate'        => (float) 5.1,
				'price_rounding'     => (float) 4.2,
				'price_charm'        => (float) 3.3,
			],
			'null values' => [
				'exchange_rate_type' => null,
				'manual_rate'        => null,
				'price_rounding'     => null,
				'price_charm'        => null,
			],
		];
	}

	public function test_get_single_currency_settings_throws_exception_on_unavailable_currency() {
		// Arrange: Set the currencies to change to.
		$currency_code = 'banana';

		// Arrange/Assert: Set expected exception and message.
		$this->expectException( InvalidCurrencyException::class );
		$this->expectExceptionMessage( 'Invalid currency passed to get_single_currency_settings: banana' );

		// Act: Set the currencies.
		$this->multi_currency->get_single_currency_settings( $currency_code );
	}

	/**
	 * @dataProvider update_single_currency_settings_provider
	 */
	public function test_update_single_currency_settings_updates_settings( $exchange_rate_type, $manual_rate, $price_rounding, $price_charm ) {
		// Arrange: Set the currency code.
		$currency_code = strtolower( Currency_Code::EURO );
		$this->remove_currency_settings_mock( $currency_code, [ 'exchange_rate', 'manual_rate', 'price_rounding', 'price_charm' ] );

		// Act: Update the currency settings.
		$this->multi_currency->update_single_currency_settings( strtoupper( $currency_code ), $exchange_rate_type, $price_rounding, $price_charm, $manual_rate );

		// Arrange: Update tne expected values.
		if ( ! in_array( $exchange_rate_type, [ 'automatic', 'manual' ], true ) ) {
			// Value remains unchanged if it is not in the array.
			$exchange_rate_type = false;
		}
		if ( is_null( $manual_rate ) || 'automatic' === $exchange_rate_type ) {
			// Value remains unchanged if it is null or if the rate type is automatic.
			$manual_rate = false;
		}

		// Assert: Confirm the results are correct.
		$this->assertSame( $exchange_rate_type, get_option( 'wcpay_multi_currency_exchange_rate_' . $currency_code, false ) );
		$stored_manual_rate = get_option( 'wcpay_multi_currency_manual_rate_' . $currency_code, null );
		if ( false === $manual_rate ) {
			$this->assertNull( $stored_manual_rate );
		} else {
			$this->assertSame( (string) $manual_rate, (string) $stored_manual_rate );
		}
		$this->assertSame( (string) $price_rounding, (string) get_option( 'wcpay_multi_currency_price_rounding_' . $currency_code ) );
		$this->assertSame( (string) $price_charm, (string) get_option( 'wcpay_multi_currency_price_charm_' . $currency_code ) );
	}

	public function update_single_currency_settings_provider() {
		return [
			'manual'                     => [
				'exchange_rate_type' => 'manual',
				'manual_rate'        => (float) 2,
				'price_rounding'     => (float) 1,
				'price_charm'        => (float) 0,
			],
			'manual null rate'           => [
				'exchange_rate_type' => 'manual',
				'manual_rate'        => null,
				'price_rounding'     => (float) 1,
				'price_charm'        => (float) 0,
			],
			'automatic'                  => [
				'exchange_rate_type' => 'automatic',
				'manual_rate'        => null,
				'price_rounding'     => (float) 4.2,
				'price_charm'        => (float) 3.3,
			],
			'automatic with manual rate' => [
				'exchange_rate_type' => 'automatic',
				'manual_rate'        => (float) 1.5,
				'price_rounding'     => (float) 2.6,
				'price_charm'        => (float) 3.7,
			],
			'invalid rate type'          => [
				'exchange_rate_type' => 'invalid',
				'manual_rate'        => null,
				'price_rounding'     => (float) 9.2,
				'price_charm'        => (float) 8.3,
			],
		];
	}

	public function test_update_single_currency_settings_throws_exception_on_unavailable_currency() {
		$this->remove_currency_settings_mock( 'banana', [ 'exchange_rate', 'manual_rate', 'price_rounding', 'price_charm' ] );

		$this->expectException( InvalidCurrencyException::class );
		$this->expectExceptionMessage( 'Invalid currency passed to update_single_currency_settings: banana' );

		try {
			$this->multi_currency->update_single_currency_settings( 'banana', 'manual', 1.0, 1.0, 1.0 );
		} finally {
			$this->assertNull( get_option( 'wcpay_multi_currency_exchange_rate_banana', null ) );
			$this->assertNull( get_option( 'wcpay_multi_currency_manual_rate_banana', null ) );
			$this->assertNull( get_option( 'wcpay_multi_currency_price_rounding_banana', null ) );
			$this->assertNull( get_option( 'wcpay_multi_currency_price_charm_banana', null ) );
		}
	}

	/**
	 * @dataProvider update_single_currency_settings_throws_exception_on_invalid_currency_rate_provider
	 */
	public function test_update_single_currency_settings_throws_exception_on_invalid_currency_rate( $manual_rate ) {
		$this->mock_currency_settings(
			Currency_Code::CANADIAN_DOLLAR,
			[
				'exchange_rate'  => 'automatic',
				'manual_rate'    => '1.25',
				'price_rounding' => '0.50',
				'price_charm'    => '-0.10',
			]
		);

		$this->expectException( InvalidCurrencyRateException::class );
		$this->expectExceptionMessage( 'Invalid manual currency rate passed to update_single_currency_settings: ' . $manual_rate );

		try {
			$this->multi_currency->update_single_currency_settings( Currency_Code::CANADIAN_DOLLAR, 'manual', 1.0, 1.0, $manual_rate );
		} finally {
			$this->assertSame( 'automatic', get_option( 'wcpay_multi_currency_exchange_rate_cad' ) );
			$this->assertSame( '1.25', get_option( 'wcpay_multi_currency_manual_rate_cad' ) );
			$this->assertSame( '0.50', get_option( 'wcpay_multi_currency_price_rounding_cad' ) );
			$this->assertSame( '-0.10', get_option( 'wcpay_multi_currency_price_charm_cad' ) );
		}
	}

	public function update_single_currency_settings_throws_exception_on_invalid_currency_rate_provider() {
		return [
			'invalid'  => [
				'rate' => 'invalid',
			],
			'zero'     => [
				'rate' => 0,
			],
			'negative' => [
				'rate' => -1,
			],
		];
	}

	public function test_maybe_update_customer_currencies_option() {
		$customer_currencies = [ 'EUR', 'USD' ];
		update_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY, $customer_currencies );

		$order = wc_create_order();
		$order->set_currency( 'GBP' );
		$order->save();

		$this->multi_currency->maybe_update_customer_currencies_option( $order->get_id() );

		$expected = array_merge( $customer_currencies, [ 'GBP' ] );

		$this->assertEquals( $expected, get_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY ) );

		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );
	}

	public function test_maybe_update_customer_currencies_option_currency_is_already_included() {
		$customer_currencies = [ 'EUR', 'USD' ];
		update_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY, $customer_currencies );

		$order = wc_create_order();
		$order->set_currency( 'USD' );
		$order->save();

		$this->multi_currency->maybe_update_customer_currencies_option( $order->get_id() );

		$this->assertEquals( $customer_currencies, get_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY ) );

		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );
	}

	public function test_maybe_update_customer_currencies_option_invalid() {
		$customer_currencies = 'invalid-data';
		update_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY, $customer_currencies );

		$order = wc_create_order();
		$order->set_currency( 'USD' );
		$order->save();

		$order = wc_create_order();
		$order->set_currency( 'EUR' );
		$order->save();

		$this->multi_currency->maybe_update_customer_currencies_option( $order->get_id() );
		$expected = [ 'EUR', 'USD' ];

		$this->assertEquals( $expected, get_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY ) );

		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );
	}

	public function test_maybe_update_customer_currencies_option_does_not_exist() {
		delete_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY );

		$order = wc_create_order();
		$order->set_currency( 'BRL' );
		$order->save();

		$order = wc_create_order();
		$order->set_currency( 'EUR' );
		$order->save();

		$this->multi_currency->maybe_update_customer_currencies_option( $order->get_id() );
		$expected = [ 'BRL', 'EUR' ];

		$this->assertEquals( $expected, get_option( MultiCurrency::CUSTOMER_CURRENCIES_KEY ) );
	}

	public function test_get_public_config_uses_store_currency_for_selected_currency_without_rate() {
		unset( $this->mock_cached_currencies['currencies'][ Currency_Code::POUND_STERLING ] );
		$this->init_multi_currency();
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::POUND_STERLING );

		$config = $this->multi_currency->get_public_config();

		$this->assertSame( 'USD', $config['selected_currency'] );
		$this->assertArrayNotHasKey( 'GBP', $config['currencies'] );
	}

	public function test_get_public_config_uses_wc_store_settings_for_default_currency() {
		// Snapshot original WC options to restore after the test.
		$original_decimal_sep  = get_option( 'woocommerce_price_decimal_sep' );
		$original_thousand_sep = get_option( 'woocommerce_price_thousand_sep' );
		$original_num_decimals = get_option( 'woocommerce_price_num_decimals' );
		$original_currency_pos = get_option( 'woocommerce_currency_pos' );

		// Custom WC settings that differ from the US locale defaults (. and ,).
		$custom_decimal_sep  = ',';
		$custom_thousand_sep = '.';
		$custom_decimals     = '2';
		$custom_currency_pos = 'right_space';

		update_option( 'woocommerce_price_decimal_sep', $custom_decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $custom_thousand_sep );
		update_option( 'woocommerce_price_num_decimals', $custom_decimals );
		update_option( 'woocommerce_currency_pos', $custom_currency_pos );

		$config   = $this->multi_currency->get_public_config();
		$usd_data = $config['currencies']['USD'];

		// Default currency should use the merchant's WC store settings.
		$this->assertEquals( $custom_decimal_sep, $usd_data['decimal_sep'] );
		$this->assertEquals( $custom_thousand_sep, $usd_data['thousand_sep'] );
		$this->assertEquals( (int) $custom_decimals, $usd_data['decimals'] );
		$this->assertEquals( $custom_currency_pos, $usd_data['symbol_pos'] );

		// Non-default currency should use the localization service format.
		$gbp_data   = $config['currencies']['GBP'];
		$gbp_format = $this->localization_service->get_currency_format( 'GBP' );
		$this->assertEquals( $gbp_format['decimal_sep'], $gbp_data['decimal_sep'] );
		$this->assertEquals( $gbp_format['thousand_sep'], $gbp_data['thousand_sep'] );

		// Restore original WC options.
		update_option( 'woocommerce_price_decimal_sep', $original_decimal_sep );
		update_option( 'woocommerce_price_thousand_sep', $original_thousand_sep );
		update_option( 'woocommerce_price_num_decimals', $original_num_decimals );
		update_option( 'woocommerce_currency_pos', $original_currency_pos );
	}

	public function test_maybe_auto_enable_sets_cache_mode_when_unset_and_caching_detected() {
		delete_option( MultiCurrency::RENDERING_MODE_OPTION );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( true );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$this->multi_currency->maybe_auto_enable_cache_rendering_mode();

		$this->assertSame( 'cache', get_option( 'wcpay_multi_currency_rendering_mode' ) );
		$this->assertSame( 'yes', get_option( 'wcpay_multi_currency_cache_autodetect_done' ) );
	}

	public function test_maybe_auto_enable_leaves_mode_unset_when_no_caching_detected() {
		delete_option( MultiCurrency::RENDERING_MODE_OPTION );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( false );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$this->multi_currency->maybe_auto_enable_cache_rendering_mode();

		$this->assertFalse( get_option( 'wcpay_multi_currency_rendering_mode' ) );
		$this->assertSame( 'yes', get_option( 'wcpay_multi_currency_cache_autodetect_done' ) );
	}

	public function test_maybe_auto_enable_never_overrides_existing_mode() {
		update_option( MultiCurrency::RENDERING_MODE_OPTION, 'speed' );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( true );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$this->multi_currency->maybe_auto_enable_cache_rendering_mode();

		$this->assertSame( 'speed', get_option( 'wcpay_multi_currency_rendering_mode' ) );
		$this->assertSame( 'yes', get_option( 'wcpay_multi_currency_cache_autodetect_done' ) );
	}

	public function test_maybe_auto_enable_is_noop_when_already_run() {
		update_option( MultiCurrency::CACHE_AUTODETECT_DONE_OPTION, 'yes' );
		delete_option( MultiCurrency::RENDERING_MODE_OPTION );
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->expects( $this->never() )->method( 'is_page_caching_active' );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$this->multi_currency->maybe_auto_enable_cache_rendering_mode();

		$this->assertFalse( get_option( 'wcpay_multi_currency_rendering_mode' ) );
	}

	public function test_maybe_auto_enable_is_noop_when_feature_disabled() {
		delete_option( MultiCurrency::RENDERING_MODE_OPTION );
		update_option( '_wcpay_feature_mc_cache_optimized', '0' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->expects( $this->never() )->method( 'is_page_caching_active' );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$this->multi_currency->maybe_auto_enable_cache_rendering_mode();

		$this->assertFalse( get_option( 'wcpay_multi_currency_rendering_mode' ) );
		// Detection is intentionally not marked done so it can run once the feature is enabled later.
		$this->assertFalse( get_option( 'wcpay_multi_currency_cache_autodetect_done' ) );
	}

	public function test_get_settings_recommends_cache_mode_when_on_speed_and_caching_detected() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, 'speed' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( true );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$settings = $this->multi_currency->get_settings();

		$this->assertTrue( $settings['should_recommend_cache_mode'] );
		$this->assertFalse( $settings['cache_recommendation_dismissed'] );
	}

	public function test_get_settings_does_not_recommend_when_dismissed() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, 'speed' );
		update_option( MultiCurrency::CACHE_RECOMMENDATION_DISMISSED_OPTION, 'yes' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( true );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$settings = $this->multi_currency->get_settings();

		$this->assertFalse( $settings['should_recommend_cache_mode'] );
		$this->assertTrue( $settings['cache_recommendation_dismissed'] );
	}

	public function test_get_settings_does_not_recommend_when_already_on_cache_mode() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, 'cache' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( true );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$settings = $this->multi_currency->get_settings();

		$this->assertFalse( $settings['should_recommend_cache_mode'] );
	}

	public function test_get_settings_does_not_recommend_when_no_caching_detected() {
		update_option( '_wcpay_feature_mc_cache_optimized', '1' );
		update_option( MultiCurrency::RENDERING_MODE_OPTION, 'speed' );

		$mock_ce = $this->createMock( CachingEnvironment::class );
		$mock_ce->method( 'is_page_caching_active' )->willReturn( false );
		$this->init_multi_currency( null, true, null, null, $mock_ce );

		$settings = $this->multi_currency->get_settings();

		$this->assertFalse( $settings['should_recommend_cache_mode'] );
	}

	public function test_update_settings_persists_cache_recommendation_dismissed() {
		$this->init_multi_currency();

		$this->multi_currency->update_settings(
			[ MultiCurrency::CACHE_RECOMMENDATION_DISMISSED_OPTION => 'yes' ]
		);

		$this->assertSame( 'yes', get_option( 'wcpay_multi_currency_cache_recommendation_dismissed' ) );
	}

	public function test_update_settings_ignores_invalid_cache_recommendation_dismissed() {
		$this->init_multi_currency();

		$this->multi_currency->update_settings(
			[ MultiCurrency::CACHE_RECOMMENDATION_DISMISSED_OPTION => 'maybe' ]
		);

		$this->assertFalse( get_option( 'wcpay_multi_currency_cache_recommendation_dismissed' ) );
	}

	private function mock_currency_settings( $currency_code, $settings ) {
		foreach ( $settings as $setting => $value ) {
			update_option( 'wcpay_multi_currency_' . $setting . '_' . strtolower( $currency_code ), $value );
		}
	}

	private function remove_currency_settings_mock( $currency_code, $settings ) {
		foreach ( $settings as $setting ) {
			delete_option( 'wcpay_multi_currency_' . $setting . '_' . strtolower( $currency_code ) );
		}
	}

	/**
	 * Loads the compatibility classes and fills the cart with the renewal of a subscription in the given currency,
	 * the way Subscriptions rebuilds the cart from a renewal order.
	 *
	 * @param string $currency_code The subscription's currency.
	 */
	private function put_subscription_renewal_in_cart( string $currency_code ) {
		remove_all_filters( 'wcpay_multi_currency_override_selected_currency' );
		$this->multi_currency->get_compatibility()->init_compatibility_classes();

		$subscription = new WC_Subscription( self::RENEWAL_SUBSCRIPTION_ID );
		$subscription->set_currency( $currency_code );
		WC_Subscriptions::set_wcs_get_subscription(
			function () use ( $subscription ) {
				return $subscription;
			}
		);

		$product = WC_Helper_Product::create_simple_product();
		WC()->cart->set_cart_contents(
			[
				'renewal' => [
					'subscription_renewal' => [ 'subscription_id' => self::RENEWAL_SUBSCRIPTION_ID ],
					'product_id'           => $product->get_id(),
					'key'                  => 'renewal',
					'data'                 => $product,
				],
			]
		);
	}

	private function init_multi_currency( $mock_api_client = null, $wcpay_account_connected = true, $mock_account = null, $mock_cache = null, $mock_caching_environment = null, $run_init = true, $utils = null ) {
		$this->mock_api_client = $this->createMock( MultiCurrencyApiClientInterface::class );

		$this->mock_account = $mock_account ?? $this->createMock( MultiCurrencyAccountInterface::class );
		$this->mock_account->method( 'is_provider_connected' )->willReturn( $wcpay_account_connected );

		$this->mock_api_client->method( 'is_server_connected' )->willReturn( true );

		$this->mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$this->mock_cache->method( 'get_or_add' )->willReturn( $this->mock_cached_currencies );

		$this->mock_utils = $utils ?? $this->createMock( Utils::class );

		$this->mock_settings = $this->createMock( MultiCurrencySettingsInterface::class );

		$this->multi_currency = new MultiCurrency(
			$this->mock_settings,
			$mock_api_client ?? $this->mock_api_client,
			$this->mock_account,
			$this->localization_service,
			$mock_cache ?? $this->mock_cache,
			$this->mock_utils,
			$mock_caching_environment
		);
		if ( $run_init ) {
			$this->multi_currency->init();
		}
	}

	/**
	 * Records the currencies seen by authorized test routes.
	 *
	 * @param string $dispatch Dispatch mode from the provider, or a standalone Store API batch.
	 * @return array The currencies seen by the merchant and shopper routes.
	 */
	private function dispatch_stub_routes( string $dispatch ): array {
		return $this->with_rest_server(
			function () use ( $dispatch ) {
				$seen     = [];
				$recorder = function ( $key ) use ( &$seen ) {
					return function () use ( $key, &$seen ) {
						$seen[ $key ] = get_woocommerce_currency();
						return rest_ensure_response( [ 'ok' => true ] );
					};
				};

				register_rest_route(
					'wc/store/v1',
					'/mc-stub',
					[
						'methods'             => 'POST',
						'callback'            => $recorder( 'store' ),
						'permission_callback' => static function ( WP_REST_Request $request ) {
							return false !== wp_verify_nonce( $request->get_header( 'Nonce' ), 'wc_store_api' );
						},
						'allow_batch'         => [ 'v1' => true ],
					]
				);

				if ( 'mixed_core_batch' === $dispatch ) {
					$this->dispatch_merchant_batch( $recorder( 'merchant_before' ), true );
					return $seen;
				}
				if ( 'merchant_then_store_batch' === $dispatch ) {
					$this->dispatch_merchant_batch( $recorder( 'merchant_before' ) );
				}

				$nonce = wp_create_nonce( 'wc_store_api' );
				if ( 'direct' === $dispatch ) {
					$request = new WP_REST_Request( 'POST', '/wc/Store/v1/mc-stub' );
					$request->set_header( 'Nonce', $nonce );
					$response = rest_do_request( $request );
					$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );

					return $seen;
				}

				$request = new WP_REST_Request( 'POST', '/wc/store/v1/batch' );
				$request->set_header( 'Nonce', $nonce );
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_body(
					wp_json_encode(
						[
							'requests' => [
								[
									'method'  => 'POST',
									'path'    => '/wc/store/v1/mc-stub',
									'headers' => [ 'Nonce' => $nonce ],
								],
							],
						]
					)
				);
				$response = rest_do_request( $request );
				$this->assertSame( 207, $response->get_status(), wp_json_encode( $response->get_data() ) );
				$this->assertSame( [ 200 ], wp_list_pluck( $response->get_data()['responses'], 'status' ), wp_json_encode( $response->get_data() ) );

				return $seen;
			}
		);
	}

	/**
	 * Dispatches an authorized merchant request and any following shopper request in one core batch.
	 *
	 * @param callable $record_currency Records the currency seen by the merchant.
	 * @param bool     $include_store   Whether to include a Store API request in the same batch.
	 */
	private function dispatch_merchant_batch( callable $record_currency, bool $include_store = false ): void {
		register_rest_route(
			'wc/v3',
			'/mc-stub',
			[
				'methods'             => 'POST',
				'callback'            => $record_currency,
				'permission_callback' => static function () {
					return current_user_can( 'manage_woocommerce' );
				},
				'allow_batch'         => [ 'v1' => true ],
			]
		);

		$merchant = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		update_user_meta( $merchant, MultiCurrency::CURRENCY_META_KEY, Currency_Code::POUND_STERLING );

		$original_user    = wp_get_current_user();
		$user_slot        = &$GLOBALS['current_user'];
		$original_session = WC()->session;
		try {
			wp_set_current_user( $merchant );
			$requests = [
				[
					'method' => 'POST',
					'path'   => '/wc/v3/mc-stub',
				],
			];
			if ( $include_store ) {
				$requests[] = [
					'method'  => 'POST',
					'path'    => '/wc/store/v1/mc-stub',
					'headers' => [ 'Nonce' => wp_create_nonce( 'wc_store_api' ) ],
				];
			}

			$request = new WP_REST_Request( 'POST', '/batch/v1' );
			$request->set_param( 'requests', $requests );
			$response = rest_do_request( $request );
			$this->assertSame( 207, $response->get_status(), wp_json_encode( $response->get_data() ) );
			$this->assertSame( $include_store ? [ 200, 200 ] : [ 200 ], wp_list_pluck( $response->get_data()['responses'], 'status' ), wp_json_encode( $response->get_data() ) );
		} finally {
			wp_set_current_user( $original_user->ID );
			$user_slot    = $original_user;
			WC()->session = $original_session;
		}
	}

	/**
	 * Runs a fixture on a separate REST server with its own hook registry.
	 *
	 * @template T
	 * @param callable(WP_REST_Server): T $callback Test logic using the fixture server.
	 * @return T
	 */
	private function with_rest_server( callable $callback ) {
		$keys     = [ 'wp_rest_server', 'wp_filter', 'wp_actions', 'wp_filters', 'wp_current_filter' ];
		$original = [];
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, $GLOBALS ) ) {
				$original[ $key ] = $GLOBALS[ $key ];
			}
		}

		try {
			// REST initialization runs extensible actions that can register callbacks on any hook.
			$hooks                     = &$GLOBALS['wp_filter'];
			$hooks                     = array_map(
				static function ( WP_Hook $hook ): WP_Hook {
					return clone $hook;
				},
				$hooks
			);
			$GLOBALS['wp_rest_server'] = null;

			return $callback( rest_get_server() );
		} finally {
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $original ) ) {
					$GLOBALS[ $key ] = $original[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	/**
	 * Runs a test with a WordPress admin screen and restores the surrounding screen context.
	 *
	 * @param string   $id       Admin screen identifier.
	 * @param callable $callback The test actions that need the screen.
	 * @return void
	 */
	private function with_admin_screen( string $id, callable $callback ): void {
		$keys     = [ 'current_screen', 'typenow', 'taxnow' ];
		$original = array_intersect_key( $GLOBALS, array_fill_keys( $keys, true ) );
		try {
			set_current_screen( $id );
			$callback();
		} finally {
			foreach ( $keys as $key ) {
				if ( array_key_exists( $key, $original ) ) {
					$GLOBALS[ $key ] = $original[ $key ];
				} else {
					unset( $GLOBALS[ $key ] );
				}
			}
		}
	}

	private function match_rest_route( $route ) {
		return apply_filters( 'rest_request_before_callbacks', null, [], new WP_REST_Request( 'POST', $route ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment
	}

	private function add_mock_order_with_currency_meta( $currency ) {
		// Insert a couple of orders into the database to verify the customer currencies get fetched correctly.
		$order_id = wp_insert_post(
			[
				'post_type'   => 'shop_order',
				'post_status' => 'wc-processing',
			]
		);

		update_post_meta( $order_id, '_order_currency', $currency );

		return $order_id;
	}

	public function test_init_invalidates_cache_when_store_currency_changes() {
		// Simulate previously known currency was USD, but store currency is now EUR.
		update_option( 'woocommerce_currency', 'EUR' );
		update_option( 'wcpay_multi_currency_store_currency', 'USD' );

		// Clear filters from prior init (FrontendCurrencies adds one at priority 900).
		remove_all_filters( 'woocommerce_currency' );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache->method( 'get_or_add' )->willReturn( $this->mock_cached_currencies );
		$mock_cache->expects( $this->once() )
			->method( 'delete' )
			->with( MultiCurrencyCacheInterface::CURRENCIES_KEY );

		$this->init_multi_currency( null, true, null, $mock_cache );

		// Verify the stored currency was updated to the new value.
		$this->assertSame( 'EUR', get_option( 'wcpay_multi_currency_store_currency' ) );
	}

	public function test_init_does_not_invalidate_cache_when_woocommerce_currency_is_filtered() {
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'wcpay_multi_currency_store_currency', 'USD' );

		// Simulate another plugin returning a visitor-specific currency.
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => 'EUR', 999 );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache->method( 'get_or_add' )->willReturn( $this->mock_cached_currencies );
		$mock_cache->expects( $this->never() )
			->method( 'delete' );

		$this->init_multi_currency( null, true, null, $mock_cache );

		$this->assertSame( 'USD', get_option( 'wcpay_multi_currency_store_currency' ) );
	}

	public function test_init_does_not_invalidate_cache_when_store_currency_unchanged() {
		// Store currency matches the current WooCommerce currency (both USD).
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'wcpay_multi_currency_store_currency', 'USD' );

		// Clear filters from prior init to ensure configured and filtered currency values match.
		remove_all_filters( 'woocommerce_currency' );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache->method( 'get_or_add' )->willReturn( $this->mock_cached_currencies );
		$mock_cache->expects( $this->never() )
			->method( 'delete' );

		$this->init_multi_currency( null, true, null, $mock_cache );
	}

	public function test_init_does_not_invalidate_cache_on_first_install() {
		// No store_currency option exists yet (first-time install).
		update_option( 'woocommerce_currency', 'USD' );
		delete_option( 'wcpay_multi_currency_store_currency' );

		// Clear filters from prior init to ensure configured and filtered currency values match.
		remove_all_filters( 'woocommerce_currency' );

		$mock_cache = $this->createMock( MultiCurrencyCacheInterface::class );
		$mock_cache->method( 'get_or_add' )->willReturn( $this->mock_cached_currencies );
		$mock_cache->expects( $this->never() )
			->method( 'delete' );

		$this->init_multi_currency( null, true, null, $mock_cache );

		// Verify the option was set for the first time (not treated as a change).
		$this->assertSame( 'USD', get_option( 'wcpay_multi_currency_store_currency' ) );
	}

	public function test_init_returns_early_when_store_currency_not_in_available_wc_currencies() {
		// Remove lingering woocommerce_currency filters from previous init (e.g. FrontendCurrencies at priority 900).
		remove_all_filters( 'woocommerce_currency' );

		// Simulate a removed custom currency by setting the store currency to a non-existent code.
		update_option( 'woocommerce_currency', 'CUSTOM' );

		$this->init_multi_currency();

		// After init with an invalid store currency, enabled currencies should be empty
		// because init() returned early before initializing them.
		$this->assertEmpty( $this->multi_currency->get_enabled_currencies() );

		update_option( 'woocommerce_currency', 'USD' );
	}

	public function test_filtered_woocommerce_currency_survives_when_only_store_currency_is_enabled() {
		remove_all_filters( 'woocommerce_currency' );
		// A third-party currency switcher picks the visitor currency at a low priority.
		add_filter( 'woocommerce_currency', fn() => 'GBP', 5 );

		// Not connected: Multi-Currency has only the store currency available, so it has nothing to switch.
		$this->init_multi_currency( null, false );

		$this->assertSame( [ 'USD' ], array_keys( $this->multi_currency->get_enabled_currencies() ) );
		$this->assertSame( 'GBP', get_woocommerce_currency() );
	}

	public function test_explicit_store_currency_selection_overrides_filtered_currency() {
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => Currency_Code::POUND_STERLING, 5 );
		$this->init_multi_currency();
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::UNITED_STATES_DOLLAR );

		$this->assertSame( 'USD', get_woocommerce_currency() );
	}

	public function test_stored_store_currency_does_not_override_filtered_currency_when_only_store_currency_is_enabled() {
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => Currency_Code::POUND_STERLING, 5 );
		// Not connected: a stored code on a one-currency store is stale state, not a shopper's choice.
		$this->init_multi_currency( null, false );
		WC()->session->set( MultiCurrency::CURRENCY_SESSION_KEY, Currency_Code::UNITED_STATES_DOLLAR );

		$this->assertSame( 'GBP', get_woocommerce_currency() );
	}

	public function test_compatibility_store_currency_override_overrides_filtered_currency() {
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => Currency_Code::POUND_STERLING, 5 );
		add_filter( 'wcpay_multi_currency_override_selected_currency', fn() => Currency_Code::UNITED_STATES_DOLLAR );
		$this->init_multi_currency();

		$this->assertSame( 'USD', get_woocommerce_currency() );
	}

	public function test_filtered_woocommerce_currency_survives_empty_logged_in_user_selection() {
		remove_all_filters( 'woocommerce_currency' );
		add_filter( 'woocommerce_currency', fn() => Currency_Code::POUND_STERLING, 5 );
		wp_set_current_user( self::LOGGED_IN_USER_ID );
		delete_user_meta( self::LOGGED_IN_USER_ID, MultiCurrency::CURRENCY_META_KEY );
		$this->init_multi_currency();

		$this->assertSame( 'GBP', get_woocommerce_currency() );
	}

	public function test_init_does_not_initialize_when_feature_is_disabled() {
		remove_all_filters( 'woocommerce_currency' );
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		$this->init_multi_currency();

		$this->assertSame( [], $this->multi_currency->get_available_currencies() );
		$this->assertSame( [], $this->multi_currency->get_enabled_currencies() );
		$this->assertFalse( has_filter( 'woocommerce_currency' ) );
	}

	public function test_uninitialized_module_still_reports_store_currency_as_default_and_selected() {
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		$this->init_multi_currency();

		$this->assertSame( 'USD', $this->multi_currency->get_default_currency()->get_code() );
		$this->assertSame( 'USD', $this->multi_currency->get_selected_currency()->get_code() );
	}

	public function test_uninitialized_module_still_exposes_frontend_objects_without_their_hooks() {
		remove_all_filters( 'woocommerce_currency' );
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		$this->init_multi_currency();

		$this->assertInstanceOf( FrontendCurrencies::class, $this->multi_currency->get_frontend_currencies() );
		$this->assertInstanceOf( FrontendPrices::class, $this->multi_currency->get_frontend_prices() );
		$this->assertFalse( has_filter( 'woocommerce_currency' ) );
	}

	public function test_get_default_currency_on_disabled_module_does_not_rebuild_frontend_objects() {
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		$this->init_multi_currency();

		$frontend_currencies = $this->multi_currency->get_frontend_currencies();
		$frontend_prices     = $this->multi_currency->get_frontend_prices();

		$this->multi_currency->get_default_currency();
		$this->multi_currency->get_default_currency();

		$this->assertSame( $frontend_currencies, $this->multi_currency->get_frontend_currencies() );
		$this->assertSame( $frontend_prices, $this->multi_currency->get_frontend_prices() );
	}

	public function test_frontend_getters_initialize_a_disabled_module_on_first_use() {
		remove_all_filters( 'woocommerce_currency' );
		update_option( '_wcpay_feature_customer_multi_currency', '0' );

		// Nothing has run init() yet: the getters must not return null into their non-nullable return types.
		$this->init_multi_currency( null, true, null, null, null, false );

		$this->assertInstanceOf( FrontendCurrencies::class, $this->multi_currency->get_frontend_currencies() );
		$this->assertInstanceOf( FrontendPrices::class, $this->multi_currency->get_frontend_prices() );
		$this->assertFalse( has_filter( 'woocommerce_currency' ) );
	}

	public function test_init_initializes_during_setup_for_a_merchant_when_feature_is_disabled() {
		update_option( '_wcpay_feature_customer_multi_currency', '0' );
		$_SERVER['REQUEST_URI']  = '/wp-json/wc/v3/settings';
		$_SERVER['HTTP_REFERER'] = admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Fmulti-currency-setup' );
		// A shop_manager has manage_woocommerce but not manage_options, so this fails if the capability is narrowed.
		$shop_manager_id = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $shop_manager_id );

		$this->init_multi_currency();

		$this->assertNotEmpty( $this->multi_currency->get_enabled_currencies() );
	}

	public function test_init_does_not_initialize_during_setup_for_a_guest_when_feature_is_disabled() {
		remove_all_filters( 'woocommerce_currency' );
		update_option( '_wcpay_feature_customer_multi_currency', '0' );
		$_SERVER['REQUEST_URI']  = '/wp-json/wc/v3/settings';
		$_SERVER['HTTP_REFERER'] = admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Fmulti-currency-setup' );
		wp_set_current_user( 0 );

		$this->init_multi_currency();

		$this->assertSame( [], $this->multi_currency->get_available_currencies() );
		$this->assertSame( [], $this->multi_currency->get_enabled_currencies() );
		$this->assertFalse( has_filter( 'woocommerce_currency' ) );
	}

	public function test_is_enabled_follows_the_customer_multi_currency_feature_flag() {
		update_option( '_wcpay_feature_customer_multi_currency', '0' );
		$this->assertFalse( MultiCurrency::is_enabled() );

		update_option( '_wcpay_feature_customer_multi_currency', '1' );
		$this->assertTrue( MultiCurrency::is_enabled() );
	}

	public function test_is_enabled_is_false_during_setup_for_a_logged_in_non_merchant_when_feature_is_disabled() {
		update_option( '_wcpay_feature_customer_multi_currency', '0' );
		$_SERVER['HTTP_REFERER'] = admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Fmulti-currency-setup' );
		$subscriber_id           = self::factory()->user->create( [ 'role' => 'subscriber' ] );
		wp_set_current_user( $subscriber_id );

		$this->assertFalse( MultiCurrency::is_enabled() );
	}

	public function test_is_enabled_is_true_during_setup_for_a_shop_manager_when_feature_is_disabled() {
		update_option( '_wcpay_feature_customer_multi_currency', '0' );
		$_SERVER['HTTP_REFERER'] = admin_url( 'admin.php?page=wc-admin&path=%2Fpayments%2Fmulti-currency-setup' );
		$shop_manager_id         = self::factory()->user->create( [ 'role' => 'shop_manager' ] );
		wp_set_current_user( $shop_manager_id );

		$this->assertTrue( MultiCurrency::is_enabled() );
	}

	public function test_register_script_with_dependencies_sets_script_translations() {
		$this->multi_currency->register_script_with_dependencies( 'wcpay-test-multi-currency', 'dist/multi-currency' );

		$this->assertSame( 'woocommerce-payments', wp_scripts()->registered['wcpay-test-multi-currency']->textdomain );

		wp_deregister_script( 'wcpay-test-multi-currency' );
	}

	/**
	 * @dataProvider wordpress_versions_and_their_polyfill
	 *
	 * @param string $wp_version   WordPress version.
	 * @param bool   $has_polyfill Whether `wp-polyfill` is expected among the dependencies.
	 */
	public function test_register_script_with_dependencies_adds_wp_polyfill_only_before_wordpress_6_4( $wp_version, $has_polyfill ) {
		$handle              = 'wcpay-test-multi-currency-polyfill';
		$original_wp_version = $GLOBALS['wp_version'];
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restored below.
		$GLOBALS['wp_version'] = $wp_version;

		try {
			$this->multi_currency->register_script_with_dependencies( $handle, 'tests/unit/fixtures/script-assets/no-manifest-script' );

			$this->assertSame( $has_polyfill, in_array( 'wp-polyfill', wp_scripts()->registered[ $handle ]->deps, true ) );
		} finally {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the real version.
			$GLOBALS['wp_version'] = $original_wp_version;
			wp_deregister_script( $handle );
		}
	}

	public function wordpress_versions_and_their_polyfill() {
		return [
			'WordPress 6.3' => [ '6.3', true ],
			'WordPress 6.4' => [ '6.4', false ],
		];
	}

	private function mock_theme( $theme ) {
		add_filter(
			'stylesheet',
			function () use ( $theme ) {
				return $theme;
			}
		);
	}

	/**
	 * Inserts a 10% tax rate that applies everywhere.
	 *
	 * @return int The tax rate id.
	 */
	private function insert_tax_rate(): int {
		return WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'Tax',
				'tax_rate_priority' => 1,
				'tax_rate_compound' => 0,
				'tax_rate_shipping' => 1,
				'tax_rate_order'    => 0,
				'tax_rate_class'    => '',
			]
		);
	}

	/**
	 * Creates a saved USD order of one 10.20 item with 1.02 tax, totals calculated.
	 *
	 * @param int $rate_id The tax rate id.
	 *
	 * @return WC_Order
	 */
	private function create_taxed_usd_order( int $rate_id ): WC_Order {
		$item = new WC_Order_Item_Product();
		$item->set_name( 'Tea' );
		$item->set_quantity( 1 );
		$item->set_subtotal( '10.20' );
		$item->set_total( '10.20' );
		$item->set_taxes(
			[
				'subtotal' => [ $rate_id => '1.02' ],
				'total'    => [ $rate_id => '1.02' ],
			]
		);
		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->add_item( $item );
		$order->save();
		$order->update_taxes();
		$order->calculate_totals( false );

		return $order;
	}
}
