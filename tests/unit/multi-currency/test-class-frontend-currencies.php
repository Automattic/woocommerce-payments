<?php
/**
 * Class WCPay_Multi_Currency_Frontend_Currencies_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Order_Status;
use WCPay\MultiCurrency\Currency;
use WCPay\MultiCurrency\Compatibility;
use WCPay\MultiCurrency\FrontendCurrencies;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\MultiCurrency\Utils;

/**
 * FrontendCurrencies unit tests.
 *
 * @group frontend-tests
 */
class WCPay_Multi_Currency_Frontend_Currencies_Tests extends WCPAY_UnitTestCase {
	/**
	 * WC_Payments_Localization_Service.
	 *
	 * @var WC_Payments_Localization_Service
	 */
	private $localization_service;

	/**
	 * Mock Compatibility.
	 *
	 * @var Compatibility|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_compatibility;

	/**
	 * Mock MultiCurrency.
	 *
	 * @var MultiCurrency|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_multi_currency;

	/**
	 * Mock Utils.
	 *
	 * @var Utils|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_utils;

	/**
	 * WC_Order object.
	 *
	 * @var WC_Order
	 */
	private $mock_order;

	/**
	 * FrontendCurrencies instance.
	 *
	 * @var FrontendCurrencies
	 */
	private $frontend_currencies;

	/**
	 * The global query vars before each test, restored in tear_down().
	 *
	 * @var array
	 */
	private $original_query_vars;

	/**
	 * The filter use_hpos_or_skip() adds to turn on HPOS, removed in tear_down().
	 *
	 * @var callable|null
	 */
	private $use_hpos;

	/**
	 * The shopper's selected currency in tests built with reinit_for_unlisted_currency_reads().
	 *
	 * @var string
	 */
	private $selected_currency;

	public function set_up() {
		parent::set_up();

		global $wp;
		$this->original_query_vars = $wp->query_vars;

		$this->localization_service = WC_Payments::get_localization_service();
		$this->mock_compatibility   = $this->createMock( Compatibility::class );
		$this->mock_multi_currency  = $this->createMock( MultiCurrency::class );
		$this->mock_utils           = $this->createMock( Utils::class );

		$this->mock_order = new WC_Order();
		$this->mock_order->set_status( Order_Status::PENDING );
		$this->mock_order->set_currency( get_woocommerce_currency() );
		$this->mock_order->set_total( '50.00' );
		$this->mock_order->save();

		$this->mock_multi_currency
			->method( 'get_default_currency' )
			->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->frontend_currencies = new FrontendCurrencies( $this->mock_multi_currency, $this->localization_service, $this->mock_utils, $this->mock_compatibility );
		$this->frontend_currencies->init_hooks();
	}

	public function tear_down() {
		remove_all_filters( 'wcpay_multi_currency_currency_settings' );
		remove_filter( 'pre_option_woocommerce_price_num_decimals', '__return_zero' );

		if ( null !== $this->use_hpos ) {
			remove_filter( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $this->use_hpos );
			$this->use_hpos = null;
		}

		global $wp;
		$wp->query_vars = $this->original_query_vars;

		parent::tear_down();
	}

	/**
	 * @dataProvider woocommerce_filter_provider
	 */
	public function test_registers_woocommerce_filter( $filter, $function_name ) {
		$this->assertGreaterThan(
			500,
			has_filter( $filter, [ $this->frontend_currencies, $function_name ] ),
			"Filter '$filter' was not registered with '$function_name' with a priority higher than the default"
		);
	}

	/**
	 * @dataProvider cart_action_provider
	 */
	public function test_discards_the_cached_currency_on_cart_actions( $action ) {
		$this->assertSame(
			0,
			has_action( $action, [ $this->frontend_currencies, 'selected_currency_changed' ] ),
			"Action '$action' does not discard the cached currency before other callbacks run"
		);
	}

	public function cart_action_provider() {
		return [
			[ 'woocommerce_cart_loaded_from_session' ],
			[ 'woocommerce_cart_updated' ],
		];
	}

	public function test_get_woocommerce_currency_re_resolves_after_the_cart_is_updated() {
		$this->mock_multi_currency
			->expects( $this->exactly( 2 ) )
			->method( 'get_explicit_selected_currency' )
			->willReturnOnConsecutiveCalls( new Currency( $this->localization_service, Currency_Code::JAPANESE_YEN ), null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'JPY', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );

		do_action( 'woocommerce_cart_updated' ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment

		$this->assertSame( 'USD', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );
	}

	public function woocommerce_filter_provider() {
		return [
			[ 'woocommerce_currency', 'get_woocommerce_currency' ],
			[ 'wc_get_price_decimals', 'get_price_decimals' ],
			[ 'wc_get_price_decimal_separator', 'get_price_decimal_separator' ],
			[ 'wc_get_price_thousand_separator', 'get_price_thousand_separator' ],
			[ 'woocommerce_price_format', 'get_woocommerce_price_format' ],
			[ 'woocommerce_cart_hash', 'add_currency_to_cart_hash' ],
			[ 'woocommerce_shipping_method_add_rate_args', 'fix_price_decimals_for_shipping_rates' ],
		];
	}

	public function test_get_woocommerce_currency_returns_selected_currency() {
		$this->mock_multi_currency->method( 'get_explicit_selected_currency' )->willReturn( new Currency( $this->localization_service, Currency_Code::EURO ) );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'EUR', $this->frontend_currencies->get_woocommerce_currency() );
	}

	public function test_get_woocommerce_currency_returns_store_currency() {
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( true );

		$this->assertSame( 'USD', $this->frontend_currencies->get_woocommerce_currency( 'GBP' ) );
	}

	public function test_get_woocommerce_currency_passes_through_filtered_currency_when_not_switching() {
		$this->mock_multi_currency->method( 'get_explicit_selected_currency' )->willReturn( null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'GBP', $this->frontend_currencies->get_woocommerce_currency( 'GBP' ) );
	}

	public function test_get_woocommerce_currency_returns_store_currency_when_not_switching_and_nothing_was_filtered() {
		$this->mock_multi_currency->method( 'get_explicit_selected_currency' )->willReturn( null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'USD', $this->frontend_currencies->get_woocommerce_currency() );
	}

	public function test_get_woocommerce_currency_overrides_filtered_currency_when_switching() {
		$this->mock_multi_currency->method( 'get_explicit_selected_currency' )->willReturn( new Currency( $this->localization_service, Currency_Code::EURO ) );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'EUR', $this->frontend_currencies->get_woocommerce_currency( 'GBP' ) );
	}

	public function test_woocommerce_currency_filter_keeps_value_from_earlier_filters_when_not_switching() {
		$this->mock_multi_currency->method( 'get_explicit_selected_currency' )->willReturn( null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		// A third-party currency switcher hooked below Multi-Currency's priority.
		add_filter( 'woocommerce_currency', fn() => 'GBP', 5 );

		// Run the filter chain as WooCommerce does, starting from the store currency.
		$this->assertSame( 'GBP', apply_filters( 'woocommerce_currency', 'USD' ) ); // phpcs:ignore WooCommerce.Commenting.CommentHooks.HookCommentWrongStyle
	}

	public function test_get_woocommerce_currency_passes_through_a_second_filtered_currency_when_idle() {
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_explicit_selected_currency' )
			->willReturn( null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'GBP', $this->frontend_currencies->get_woocommerce_currency( 'GBP' ) );
		$this->assertSame( 'CAD', $this->frontend_currencies->get_woocommerce_currency( 'CAD' ) );
	}

	public function test_get_woocommerce_currency_reuses_an_explicit_selection_on_a_second_call() {
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_explicit_selected_currency' )
			->willReturn( new Currency( $this->localization_service, Currency_Code::EURO ) );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'EUR', $this->frontend_currencies->get_woocommerce_currency( 'GBP' ) );
		$this->assertSame( 'EUR', $this->frontend_currencies->get_woocommerce_currency( 'CAD' ) );
	}

	public function test_get_woocommerce_currency_re_resolves_after_selected_currency_changed() {
		$this->mock_multi_currency
			->expects( $this->exactly( 2 ) )
			->method( 'get_explicit_selected_currency' )
			->willReturnOnConsecutiveCalls(
				new Currency( $this->localization_service, Currency_Code::EURO ),
				new Currency( $this->localization_service, Currency_Code::POUND_STERLING )
			);
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'EUR', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );

		$this->frontend_currencies->selected_currency_changed();

		$this->assertSame( 'GBP', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );
	}

	public function test_get_woocommerce_currency_re_resolves_after_the_current_user_is_replaced() {
		$this->mock_multi_currency
			->expects( $this->exactly( 2 ) )
			->method( 'get_explicit_selected_currency' )
			->willReturnOnConsecutiveCalls( new Currency( $this->localization_service, Currency_Code::JAPANESE_YEN ), null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 'JPY', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );

		wp_set_current_user( 0 );
		$this->assertSame( 'USD', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );
	}

	public function test_get_woocommerce_currency_re_resolves_after_the_session_is_replaced() {
		$this->mock_multi_currency
			->expects( $this->exactly( 2 ) )
			->method( 'get_explicit_selected_currency' )
			->willReturnOnConsecutiveCalls( new Currency( $this->localization_service, Currency_Code::JAPANESE_YEN ), null );
		$this->mock_compatibility->method( 'should_return_store_currency' )->willReturn( false );

		$this->assertSame( 'JPY', $this->frontend_currencies->get_woocommerce_currency( 'USD' ) );

		$original_session = WC()->session;
		WC()->session     = clone $original_session;
		$currency         = $this->frontend_currencies->get_woocommerce_currency( 'USD' );
		WC()->session     = $original_session;

		$this->assertSame( 'USD', $currency );
	}

	public function test_get_price_decimals_re_resolves_after_the_current_user_is_replaced() {
		$this->mock_multi_currency
			->expects( $this->exactly( 2 ) )
			->method( 'get_selected_currency' )
			->willReturnOnConsecutiveCalls(
				new Currency( $this->localization_service, Currency_Code::JAPANESE_YEN ),
				new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR )
			);

		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 0, $this->frontend_currencies->get_price_decimals( 2 ) );

		wp_set_current_user( 0 );
		$this->assertSame( 2, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	public function test_get_price_decimals_returns_num_decimals() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'BHD' ) );

		// We expect 3 decimal points here because BHD uses 3 decimal points, see
		// i18n/locale-info.php (or plugins/woocommerce/i18n/locale-info.php in WC Core).
		$this->assertEquals( 3, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	public function test_get_price_decimals_returns_num_decimals_for_order_currency() {
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->mock_order->set_currency( 'BHD' );
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		// We expect 3 decimal points here because BHD uses 3 decimal points, see
		// i18n/locale-info.php (or plugins/woocommerce/i18n/locale-info.php in WC Core).
		$this->assertEquals( 3, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * Block-based order confirmation pages render the order total without the shortcode classes, so
	 * the order currency is still used there. Loading the order from the data store is covered
	 * separately (see the load tests below). See WOOPMNT-3978.
	 */
	public function test_single_order_pages_use_order_currency_while_rendering_blocks() {
		global $wp;
		$wp->query_vars['order-received'] = $this->mock_order->get_id();

		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				$this->callback(
					function ( $calls ) {
						return in_array( 'Automattic\WooCommerce\Blocks\BlockTypes\OrderConfirmation\AbstractOrderConfirmationBlock->render', $calls, true )
							&& in_array( 'WC_Shortcode_Checkout::order_received', $calls, true )
							&& ! in_array( 'WC_Order_Factory::get_order', $calls, true );
					}
				)
			)
			->willReturn( true );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'ISK' ) );

		$this->mock_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		// USD has 2 decimals; the selected ISK has none.
		$this->assertEquals( 2, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * The WooCommerce methods above are matched by name in the backtrace, so a WooCommerce change to
	 * them would silently stop the match. This fails instead.
	 */
	public function test_matched_woocommerce_methods_keep_their_backtrace_names() {
		// Static, so PHP reports it as WC_Order_Factory::get_order in the backtrace however it's called.
		$this->assertTrue( ( new ReflectionMethod( 'WC_Order_Factory', 'get_order' ) )->isStatic() );
		$this->assertTrue( ( new ReflectionMethod( 'WC_Order_Factory', 'get_orders' ) )->isStatic() );

		// calculate_totals is inherited from WC_Abstract_Order, so PHP reports it as
		// WC_Abstract_Order->calculate_totals in the backtrace for any order type.
		$this->assertSame( 'WC_Abstract_Order', ( new ReflectionMethod( 'WC_Order', 'calculate_totals' ) )->getDeclaringClass()->getName() );

		// The CI matrix still runs WooCommerce 7.6, which predates the order confirmation blocks.
		if ( version_compare( WC_VERSION, '9.0.0', '<' ) ) {
			$this->markTestSkipped( 'The order confirmation blocks are not in this WooCommerce version.' );
		}

		$this->assertTrue( method_exists( 'Automattic\WooCommerce\Blocks\BlockTypes\OrderConfirmation\AbstractOrderConfirmationBlock', 'render' ) );
	}

	/**
	 * Prices on a single-order page that are not the order's, like the mini-cart, keep the
	 * selected currency. See WOOPMNT-3978.
	 */
	public function test_other_prices_on_single_order_pages_keep_the_selected_currency() {
		global $wp;
		$wp->query_vars['view-order'] = $this->mock_order->get_id();

		$this->mock_utils
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_utils
			->method( 'is_call_in_backtrace' )
			->willReturn( false );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'ISK' ) );

		$this->mock_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		$this->assertEquals( 0, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * The orders list has no single order, so loading an order there must not switch to an order
	 * currency.
	 */
	public function test_orders_list_page_does_not_use_order_currency_while_loading_orders() {
		global $wp;
		$wp->query_vars['orders'] = 1;

		$this->mock_utils
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				$this->callback(
					function ( $calls ) {
						return ! in_array( 'WC_Order_Factory::get_order', $calls, true );
					}
				)
			)
			->willReturn( false );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'ISK' ) );

		$this->assertEquals( 0, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * While an order is read from the data store its own currency is not available here, so the
	 * decimals must not fall below any enabled currency. A selected zero-decimal currency must not
	 * reduce the precision a USD order needs.
	 */
	public function test_get_price_decimals_uses_max_enabled_decimals_while_loading_an_order() {
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn(
				[
					'USD' => new Currency( $this->localization_service, 'USD' ),
					'JPY' => new Currency( $this->localization_service, 'JPY' ),
				]
			);
		$this->mock_utils
			->method( 'is_call_in_backtrace' )
			->with( [ 'WC_Order_Factory::get_order', 'WC_Order_Factory::get_orders' ] )
			->willReturn( true );

		// WC_Order_Factory flags a load right before it reads the order.
		$this->assertSame( 'WC_Order', $this->frontend_currencies->flag_order_loading( 'WC_Order' ) );

		// The selected JPY would give 0; the load keeps the 2 that USD needs.
		$this->assertEquals( 2, $this->frontend_currencies->get_price_decimals( 0 ) );
	}

	/**
	 * A single-order page names the order through the URL, so a historical order in a currency with
	 * more decimals than any enabled currency keeps its own precision while loading instead of being
	 * rounded to the enabled maximum (for example after that currency is disabled).
	 */
	public function test_loading_a_single_order_page_keeps_the_order_currency_precision() {
		global $wp;
		$this->mock_order->set_currency( 'BHD' );
		$this->mock_order->save();
		$wp->query_vars['order-pay'] = $this->mock_order->get_id();

		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn(
				[
					'USD' => new Currency( $this->localization_service, 'USD' ),
					'JPY' => new Currency( $this->localization_service, 'JPY' ),
				]
			);
		$this->mock_utils
			->method( 'is_call_in_backtrace' )
			->willReturn( true );

		// WC_Order_Factory flags a load right before it reads the order.
		$this->frontend_currencies->flag_order_loading( 'WC_Order' );

		// BHD has 3 decimals; the enabled USD/JPY top out at 2. The order's own currency must win, so a
		// stored 10.499 is not rounded to 10.50 on load.
		$this->assertEquals( 3, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * The load flag is cleared once the factory is no longer loading, so later prices on the same
	 * request use the selected currency again.
	 */
	public function test_is_loading_order_only_applies_while_the_factory_is_loading() {
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn( [ 'USD' => new Currency( $this->localization_service, 'USD' ) ] );
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new Currency( $this->localization_service, 'JPY' ) );
		$this->mock_utils
			->method( 'is_page_with_vars' )
			->willReturn( false );

		// Drive the backtrace result by state, not by call count, so the test does not depend on how
		// many times get_price_decimals() consults the backtrace.
		$factory_in_backtrace = true;
		$this->mock_utils
			->method( 'is_call_in_backtrace' )
			->willReturnCallback(
				function () use ( &$factory_in_backtrace ) {
					return $factory_in_backtrace;
				}
			);

		$this->frontend_currencies->flag_order_loading( 'WC_Order' );

		// During the load the USD store keeps 2 even though JPY is selected.
		$this->assertEquals( 2, $this->frontend_currencies->get_price_decimals( 2 ) );

		// Once the factory is no longer loading, the selected JPY applies again, so 0.
		$factory_in_backtrace = false;
		$this->assertEquals( 0, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * While an existing order recalculates its totals, amounts follow the order's own currency, not
	 * the shopper's selected currency.
	 */
	public function test_get_price_decimals_uses_order_currency_during_calculate_totals_and_releases_on_clear() {
		$this->mock_utils
			->method( 'is_call_in_backtrace' )
			->willReturn( true );
		$this->mock_utils
			->method( 'get_backtrace_call_count' )
			->willReturn( 1 );
		$this->mock_utils
			->method( 'is_page_with_vars' )
			->willReturn( false );
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new Currency( $this->localization_service, 'JPY' ) );

		$this->mock_order->set_currency( 'BHD' );
		$this->frontend_currencies->init_calculated_order_currency( true, $this->mock_order );

		// During calculate_totals the order's BHD (3 decimals) applies, not the selected JPY.
		$this->assertEquals( 3, $this->frontend_currencies->get_price_decimals( 2 ) );

		// The after-calculate hook releases it, so the selected JPY (0 decimals) applies again.
		$this->frontend_currencies->clear_calculated_order_currency();
		$this->assertEquals( 0, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * If recalculation ends without the after hook running (for example it threw), the recorded order
	 * currency is dropped on the next lookup instead of leaking into later prices on the request.
	 */
	public function test_calculated_order_currency_is_dropped_once_calculate_totals_is_not_running() {
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new Currency( $this->localization_service, 'JPY' ) );
		$this->mock_utils
			->method( 'is_page_with_vars' )
			->willReturn( false );
		$this->mock_utils
			->method( 'is_call_in_backtrace' )
			->willReturn( false );
		$this->mock_utils
			->method( 'get_backtrace_call_count' )
			->willReturn( 0 );

		$this->mock_order->set_currency( 'BHD' );
		$this->frontend_currencies->init_calculated_order_currency( true, $this->mock_order );

		// calculate_totals is no longer on the stack, so the BHD pin is dropped and the selected JPY applies.
		$this->assertEquals( 0, $this->frontend_currencies->get_price_decimals( 2 ) );
		// And it stays dropped.
		$this->assertEquals( 0, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * Replaces the set_up instance's currency hooks with a FrontendCurrencies built on a real Utils, so
	 * is_call_in_backtrace() inspects the genuine call stack rather than a mock. Returns the instance.
	 *
	 * @param array $enabled_currencies Codes to report as enabled. Pass a set that leaves an order's
	 *                                  currency out to exercise the unlisted-currency path.
	 */
	private function reinit_with_real_utils( array $enabled_currencies = [ 'USD', 'JPY' ] ): FrontendCurrencies {
		$hooks = [
			'woocommerce_currency',
			'wc_get_price_decimals',
			'wc_get_price_decimal_separator',
			'wc_get_price_thousand_separator',
			'woocommerce_price_format',
			'option_woocommerce_currency_pos',
			'woocommerce_order_get_total',
			'woocommerce_get_formatted_order_total',
			'woocommerce_order_class',
			'woocommerce_order_before_calculate_totals',
			'woocommerce_order_after_calculate_totals',
		];
		foreach ( $hooks as $hook ) {
			remove_all_filters( $hook );
		}

		$enabled = [];
		foreach ( $enabled_currencies as $code ) {
			$enabled[ $code ] = new Currency( $this->localization_service, $code );
		}

		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn( $enabled );

		$frontend_currencies = new FrontendCurrencies( $this->mock_multi_currency, $this->localization_service, new Utils(), $this->mock_compatibility );
		$frontend_currencies->init_hooks();
		return $frontend_currencies;
	}

	/**
	 * Turns on HPOS for the current test and skips the test when WooCommerce does not use it, so a test that
	 * relies on it does not pass without exercising anything. Older WooCommerce (e.g. 7.6) uses HPOS, and so
	 * the order cache, only once the feature is visible.
	 */
	private function use_hpos_or_skip() {
		$this->use_hpos = function () {
			return 'yes';
		};
		add_filter( 'pre_option_' . CustomOrdersTableController::CUSTOM_ORDERS_TABLE_USAGE_ENABLED_OPTION, $this->use_hpos );

		if ( ! OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$this->markTestSkipped( 'WooCommerce is not using HPOS.' );
		}
	}

	/**
	 * Builds the currency hooks on a real Utils with only JPY enabled, and a shopper selection that starts
	 * on USD, so orders written in the test keep their two-decimal totals. Move the shopper and the store
	 * with switch_to_jpy_on_a_zero_decimal_store().
	 */
	private function reinit_for_unlisted_currency_reads(): FrontendCurrencies {
		$this->selected_currency = Currency_Code::UNITED_STATES_DOLLAR;
		$frontend_currencies     = $this->reinit_with_real_utils( [ Currency_Code::JAPANESE_YEN ] );
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () {
					return new Currency( $this->localization_service, $this->selected_currency );
				}
			);
		return $frontend_currencies;
	}

	/**
	 * Creates and saves an order in the given currency with the given total.
	 *
	 * @param string $currency Currency code.
	 * @param string $total    Order total.
	 */
	private function create_order_in( string $currency, string $total ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( $currency );
		$order->set_total( $total );
		$order->save();
		return $order;
	}

	/**
	 * Moves the shopper to JPY and the store to zero decimals, so an order in USD is reachable from neither
	 * the store currency nor the enabled set.
	 *
	 * @param FrontendCurrencies $frontend_currencies The instance from reinit_for_unlisted_currency_reads().
	 */
	private function switch_to_jpy_on_a_zero_decimal_store( FrontendCurrencies $frontend_currencies ) {
		$this->selected_currency = Currency_Code::JAPANESE_YEN;
		$frontend_currencies->selected_currency_changed();
		$this->use_zero_decimal_store();
	}

	/**
	 * Sets the store to zero decimals for the rest of the test; tear_down() removes the filter.
	 */
	private function use_zero_decimal_store() {
		add_filter( 'pre_option_woocommerce_price_num_decimals', '__return_zero' );
	}

	public function test_loading_a_real_order_keeps_its_currency_decimals() {
		$frontend_currencies = $this->reinit_with_real_utils();

		$selected = 'USD';
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () use ( &$selected ) {
					return new Currency( $this->localization_service, $selected );
				}
			);

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '10.49' );
		$order->save();
		$order_id = $order->get_id();

		// Switch to a zero-decimal currency the way MultiCurrency does (it clears the cached selection).
		$selected = 'JPY';
		$frontend_currencies->selected_currency_changed();

		// Hydrating the order must keep its own 2 decimals, not round to the selected JPY's 0.
		wp_cache_flush();
		$this->assertSame( '10.49', wc_get_order( $order_id )->get_total() );
	}

	/**
	 * A persistent object cache serializes the order object and re-reads it from the data store when it
	 * is unserialized (WC_Data::__wakeup() calls the constructor, which reads). That re-read does not go
	 * through WC_Order_Factory, so it must still keep the order's own decimals rather than round the
	 * total to the selected zero-decimal currency. Regression test for the cached pay-for-order display.
	 */
	public function test_waking_a_persisted_order_keeps_its_currency_decimals() {
		$frontend_currencies = $this->reinit_with_real_utils();

		$selected = 'USD';
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () use ( &$selected ) {
					return new Currency( $this->localization_service, $selected );
				}
			);

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '10.49' );
		$order->save();
		$order_id = $order->get_id();

		$selected = 'JPY';
		$frontend_currencies->selected_currency_changed();

		// serialize()/unserialize() reproduces what a persistent object cache does on a hit: WC_Data only
		// stores the id and re-reads on wakeup. The re-read total must keep its 2 decimals, not round to 0.
		wp_cache_flush();
		$woken = unserialize( serialize( wc_get_order( $order_id ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		$this->assertSame( '10.49', $woken->get_total() );
	}

	public function test_loading_with_an_unresolvable_order_pay_var_keeps_the_order_decimals() {
		$frontend_currencies = $this->reinit_with_real_utils();

		$selected = 'USD';
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () use ( &$selected ) {
					return new Currency( $this->localization_service, $selected );
				}
			);

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '10.49' );
		$order->save();
		$order_id = $order->get_id();

		$selected = 'JPY';
		$frontend_currencies->selected_currency_changed();

		global $wp;
		$wp->query_vars['order-pay'] = 'x';

		wp_cache_flush();
		$this->assertSame( '10.49', wc_get_order( $order_id )->get_total() );
	}

	/**
	 * A single-order query var pointing at a different order's id (order-received=<another order's id>)
	 * must not pull that order's currency into the load, even with the store currency selected.
	 */
	public function test_loading_with_an_order_received_var_for_another_order_keeps_the_order_decimals() {
		// Registers the currency hooks on a real Utils; the selection stays the store currency here, so the
		// returned instance needs no further setup.
		$this->reinit_with_real_utils();

		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$other_order = WC_Helper_Order::create_order();
		$other_order->set_currency( Currency_Code::JAPANESE_YEN );
		$other_order->save();

		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '10.49' );
		$order->save();
		$order_id = $order->get_id();

		global $wp;
		$wp->query_vars['order-received'] = $other_order->get_id();

		wp_cache_flush();
		$this->assertSame( '10.49', wc_get_order( $order_id )->get_total() );
	}

	/**
	 * With HPOS, WC_Order_Factory caches every order it reads. While one order loads, the order named by a
	 * single-order query var is read to learn its currency; that read must keep the named order's precision,
	 * or the cached copy hands a rounded total to every later wc_get_order() call in the request. The store
	 * is set to zero decimals, so a read at the store's decimals would turn 10.49 into 10.
	 */
	public function test_reading_the_query_var_order_while_another_order_loads_caches_it_at_full_precision() {
		$this->use_hpos_or_skip();
		$this->reinit_with_real_utils();
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR ) );

		// Created at the default 2 decimals, before the store switches to zero decimals below.
		$named_order  = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '10.49' );
		$loaded_order = WC_Helper_Order::create_order();

		$this->use_zero_decimal_store();

		global $wp;
		$wp->query_vars['order-received'] = $named_order->get_id();

		wp_cache_flush();
		wc_get_order( $loaded_order->get_id() );

		$this->assertSame( '10.49', wc_get_order( $named_order->get_id() )->get_total() );
	}

	/**
	 * An order in a currency that is neither the store currency nor an enabled currency keeps its own
	 * precision while loading. The store is at zero decimals, so the enabled-currency floor alone would
	 * round 13.19 to 13. See WOOPMNT-6763.
	 */
	public function test_loading_an_order_in_an_unlisted_currency_keeps_its_currency_decimals() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$order               = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		$this->assertSame( '13.19', wc_get_order( $order->get_id() )->get_total() );
	}

	/**
	 * A persistent object cache returns a serialized order, and unserializing it re-reads the order
	 * through the constructor rather than WC_Order_Factory, so no order id is announced. The order's
	 * currency still has to win, or the reported bug comes back on every warm page view.
	 * See WOOPMNT-6763.
	 */
	public function test_waking_a_persisted_order_in_an_unlisted_currency_keeps_its_currency_decimals() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$order               = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		// serialize()/unserialize() reproduces what a persistent object cache does on a hit: WC_Data
		// stores only the id and re-reads on wakeup.
		$woken = unserialize( serialize( wc_get_order( $order->get_id() ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		$this->assertSame( '13.19', $woken->get_total() );
	}

	/**
	 * A list page reads several orders in one batch. The currencies are learned together, so the batch's
	 * highest precision applies and neither order is rounded.
	 */
	public function test_loading_a_mixed_currency_batch_keeps_the_highest_precision() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$usd                 = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$jpy                 = $this->create_order_in( Currency_Code::JAPANESE_YEN, '3000' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		$orders = WC_Order_Factory::get_orders( [ $usd->get_id(), $jpy->get_id() ] );
		$totals = [];
		foreach ( $orders as $order ) {
			$totals[ $order->get_currency() ] = $order->get_total();
		}

		$this->assertSame( '13.19', $totals['USD'] );
		$this->assertSame( 3000.0, (float) $totals['JPY'] );
	}

	/**
	 * A loop of single reads never gives the factory a chance to go off the stack, so each read starts
	 * inside the previous one's window. Every order in the loop must still keep its own precision.
	 */
	public function test_a_loop_of_single_reads_keeps_each_order_precision() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$created             = [];
		for ( $i = 0; $i < 3; $i++ ) {
			$created[] = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' )->get_id();
		}
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		foreach ( $created as $id ) {
			$this->assertSame( '13.19', wc_get_order( $id )->get_total(), "Order {$id} lost its decimals." );
		}
	}

	/**
	 * The tax total is rounded on read too (set_total_tax()), so it needs the order's precision as well.
	 */
	public function test_loading_an_order_in_an_unlisted_currency_keeps_its_tax_decimals() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$order               = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_cart_tax( '1.19' );
		$order->set_shipping_tax( '0.19' );
		$order->set_total( '13.19' );
		$order->save();
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		$this->assertSame( '1.38', wc_get_order( $order->get_id() )->get_total_tax() );
	}

	/**
	 * A persistent object cache can wake an order while the factory is still reading a lower-precision
	 * one, for example from a listener on the factory read. The woken order is rounded in its own
	 * setter, so it keeps its own precision rather than the order the factory is reading.
	 */
	public function test_waking_an_order_inside_another_order_read_keeps_its_own_precision() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$usd                 = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$jpy                 = $this->create_order_in( Currency_Code::JAPANESE_YEN, '3000' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		// serialize()/unserialize() reproduces what a persistent object cache does on a hit: WC_Data
		// stores only the id and re-reads on wakeup.
		$serialized_usd = serialize( wc_get_order( $usd->get_id() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		wp_cache_flush();

		$woken_total = null;
		$wake_usd    = function ( $classname ) use ( $serialized_usd, &$woken_total ) {
			if ( null === $woken_total ) {
				$woken_total = unserialize( $serialized_usd )->get_total(); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
			}
			return $classname;
		};
		// After flag_order_loading() at 900, so the JPY read has already started.
		add_filter( 'woocommerce_order_class', $wake_usd, 1000 );

		try {
			wc_get_order( $jpy->get_id() );
		} finally {
			remove_filter( 'woocommerce_order_class', $wake_usd, 1000 );
		}

		$this->assertSame( '13.19', $woken_total );
	}

	/**
	 * The precision of the order whose setter is rounding is added to the loading floor.
	 */
	public function test_loading_takes_the_precision_of_the_order_being_rounded() {
		$this->mock_utils->method( 'is_call_in_backtrace' )->willReturn( true );
		$order = new WC_Order();
		$order->set_currency( 'KWD' );
		$this->mock_utils->method( 'get_object_from_backtrace_within' )->willReturn( $order );
		$this->frontend_currencies->flag_order_loading( 'WC_Order' );

		$this->assertSame( 3, $this->frontend_currencies->get_price_decimals( 0 ) );
	}

	/**
	 * A data store that sets the total before the currency leaves the order without a currency when it
	 * is rounded. That must fall back to the existing floor rather than error or lower it.
	 */
	public function test_loading_an_order_without_a_currency_yet_keeps_the_existing_floor() {
		$this->mock_utils->method( 'is_call_in_backtrace' )->willReturn( true );
		$this->mock_utils->method( 'get_object_from_backtrace_within' )->willReturn( new WC_Order() );
		$this->frontend_currencies->flag_order_loading( 'WC_Order' );

		// No enabled currencies and no order in the URL, so the floor is the value passed in.
		$this->assertSame( 0, $this->frontend_currencies->get_price_decimals( 0 ) );
		$this->assertSame( 2, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	/**
	 * Once no order is loading, the selected currency governs again and a previously loaded order's
	 * precision does not linger, neither for other prices nor for the next order read.
	 */
	public function test_loading_an_order_does_not_change_later_prices_on_the_request() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$usd                 = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$jpy                 = $this->create_order_in( Currency_Code::JAPANESE_YEN, '3000' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		$this->assertSame( '13.19', wc_get_order( $usd->get_id() )->get_total() );

		// No order is loading now, so the selected JPY governs again and the USD order's 2 decimals
		// must not linger.
		$this->assertSame( 0, $frontend_currencies->get_price_decimals( 2 ) );

		// Nor may they carry over to the next order read: the JPY order is stored as 3000.00, and is
		// read back at its own zero decimals.
		$this->assertSame( '3000', wc_get_order( $jpy->get_id() )->get_total() );
	}

	/**
	 * Each object-cache wakeup reads one order on its own, outside any factory read, so the precision
	 * an earlier wakeup needed must not carry over to the next woken order.
	 */
	public function test_waking_an_order_does_not_inherit_an_earlier_wakeup_precision() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$usd                 = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$jpy                 = $this->create_order_in( Currency_Code::JAPANESE_YEN, '3000' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		// serialize()/unserialize() reproduces what a persistent object cache does on a hit: WC_Data
		// stores only the id and re-reads on wakeup. Both are serialized first so the two wakeups run
		// back to back, with no factory read in between to reset the precision.
		$serialized_usd = serialize( wc_get_order( $usd->get_id() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$serialized_jpy = serialize( wc_get_order( $jpy->get_id() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

		$this->assertSame( '13.19', unserialize( $serialized_usd )->get_total() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		// The JPY order is stored as 3000.00 and must be read back at its own zero decimals.
		$this->assertSame( '3000', unserialize( $serialized_jpy )->get_total() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	}

	/**
	 * On a single-order page whose order currency is not resolved yet, the first price lookup reads the
	 * page's order. That nested read must not leave the woken order at the page order's precision.
	 */
	public function test_waking_an_order_keeps_its_precision_when_the_page_order_is_read_mid_wakeup() {
		global $wp;
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();

		// The taxes give the read lookups to make: only the first one reads the page's order, and later
		// lookups in the same wakeup record the woken order again.
		$usd = WC_Helper_Order::create_order();
		$usd->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$usd->set_discount_total( '1.19' );
		$usd->set_discount_tax( '0.19' );
		$usd->set_shipping_total( '10.19' );
		$usd->set_shipping_tax( '0.19' );
		$usd->set_cart_tax( '0.19' );
		$usd->set_total( '13.19' );
		$usd->save();
		$page_order = $this->create_order_in( Currency_Code::JAPANESE_YEN, '3000' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		// serialize()/unserialize() reproduces a persistent object cache hit: the order is re-read on
		// wakeup, outside WC_Order_Factory. The page's order is named only after serializing, so the
		// first lookup during the wakeup is what reads it.
		$serialized_usd               = serialize( wc_get_order( $usd->get_id() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$wp->query_vars['view-order'] = $page_order->get_id();
		wp_cache_flush();

		// Record what each lookup made for the woken order returns. The page order's read happens inside
		// WC_Order_Factory and is left out.
		$utils         = new Utils();
		$wakeup_floors = [];
		add_filter(
			'wc_get_price_decimals',
			function ( $decimals ) use ( $utils, &$wakeup_floors ) {
				if ( ! $utils->is_call_in_backtrace( [ 'WC_Order_Factory::get_order' ] ) ) {
					$wakeup_floors[] = $decimals;
				}
				return $decimals;
			},
			1000
		);

		$woken = unserialize( $serialized_usd ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		$this->assertSame( '13.19', $woken->get_total() );
		$this->assertNotEmpty( $wakeup_floors );
		$this->assertSame( [ 2 ], array_values( array_unique( $wakeup_floors ) ) );
	}

	/**
	 * A refund woken from a persistent object cache is constructed the same way as an order, so it needs
	 * its own currency's precision too, or its total is rounded on every cached page view.
	 */
	public function test_waking_a_refund_keeps_its_own_precision() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();

		$order  = WC_Helper_Order::create_order();
		$refund = new WC_Order_Refund();
		$refund->set_parent_id( $order->get_id() );
		$refund->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$refund->set_amount( '1.19' );
		$refund->set_total( '-1.19' );
		$refund->save();

		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		// serialize()/unserialize() reproduces a persistent object cache hit: the refund is re-read on
		// wakeup, outside WC_Order_Factory.
		$serialized_refund = serialize( wc_get_order( $refund->get_id() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		wp_cache_flush();

		$this->assertSame( '-1.19', unserialize( $serialized_refund )->get_total() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	}

	/**
	 * A factory read that follows an object-cache wakeup starts its own window, so the precision the
	 * woken order needed must not carry over to the order read next.
	 */
	public function test_reading_an_order_after_a_wakeup_does_not_inherit_its_precision() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$usd                 = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' );
		$jpy                 = $this->create_order_in( Currency_Code::JAPANESE_YEN, '3000' );
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		// serialize()/unserialize() reproduces what a persistent object cache does on a hit: WC_Data
		// stores only the id and re-reads on wakeup, outside WC_Order_Factory.
		$serialized_usd = serialize( wc_get_order( $usd->get_id() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertSame( '13.19', unserialize( $serialized_usd )->get_total() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize

		// The JPY order is stored as 3000.00 and must be read back at its own zero decimals.
		wp_cache_flush();
		$this->assertSame( '3000', wc_get_order( $jpy->get_id() )->get_total() );
	}

	/**
	 * A currency code no locale knows must not break the read. WC_Order::set_currency() rejects it, so
	 * the order loads without a currency and the existing floor applies, as on develop.
	 */
	public function test_loading_an_order_in_an_unknown_currency_does_not_break_the_read() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$order_id            = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' )->get_id();

		// Write a currency code no locale knows, bypassing WC_Order's own validation.
		update_post_meta( $order_id, '_order_currency', 'ZZZ' );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test fixture.
			$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'currency' => 'ZZZ' ], [ 'id' => $order_id ] );
		}

		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		wp_cache_flush();
		$order = wc_get_order( $order_id );

		$this->assertInstanceOf( WC_Order::class, $order );
		$this->assertSame( '', $order->get_currency( 'edit' ) );
	}

	/**
	 * An order read before its currency changes must not hold the request at the old currency's
	 * precision, or a zero-decimal total renders with decimals.
	 */
	public function test_changing_an_order_currency_does_not_round_a_later_read() {
		$frontend_currencies = $this->reinit_for_unlisted_currency_reads();
		$order_id            = $this->create_order_in( Currency_Code::UNITED_STATES_DOLLAR, '13.19' )->get_id();
		$this->switch_to_jpy_on_a_zero_decimal_store( $frontend_currencies );

		// Read the order once while it is still USD.
		wp_cache_flush();
		$this->assertSame( '13.19', wc_get_order( $order_id )->get_total() );

		$order = wc_get_order( $order_id );
		$order->set_currency( Currency_Code::JAPANESE_YEN );
		$order->set_total( '3000' );
		$order->save();

		// The order is JPY now, so its stored 3000 reads back without decimals.
		wp_cache_flush();
		$this->assertSame( '3000', wc_get_order( $order_id )->get_total() );
	}

	/**
	 * init_order_currency() removes the formatting filters for its order read and must put them back even
	 * when the read throws, or every later price on the page loses the currency's formatting.
	 */
	public function test_init_order_currency_restores_its_filters_when_the_order_read_throws() {
		$throw_on_read = function () {
			throw new Exception( 'Order read failed.' );
		};
		add_filter( 'woocommerce_order_class', $throw_on_read, 1 );

		try {
			$this->frontend_currencies->init_order_currency( $this->mock_order->get_id() );
			$this->fail( 'The order read was expected to throw.' );
		} catch ( Exception $e ) {
			$this->assertSame( 'Order read failed.', $e->getMessage() );
		} finally {
			remove_filter( 'woocommerce_order_class', $throw_on_read, 1 );
		}

		$this->assertSame( 900, has_filter( 'wc_get_price_decimal_separator', [ $this->frontend_currencies, 'get_price_decimal_separator' ] ) );
		$this->assertSame( 900, has_filter( 'wc_get_price_thousand_separator', [ $this->frontend_currencies, 'get_price_thousand_separator' ] ) );
		$this->assertSame( 900, has_filter( 'woocommerce_price_format', [ $this->frontend_currencies, 'get_woocommerce_price_format' ] ) );

		// The nested-read guard is released too, so the next call reads the order and records its currency.
		$this->mock_order->set_currency( Currency_Code::EURO );
		$this->mock_order->save();
		$this->frontend_currencies->init_order_currency( $this->mock_order->get_id() );
		$this->assertSame( 'EUR', $this->frontend_currencies->get_order_currency() );
	}

	public function test_calculate_totals_on_a_real_order_keeps_its_currency_decimals() {
		$frontend_currencies = $this->reinit_with_real_utils();

		$selected = 'USD';
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () use ( &$selected ) {
					return new Currency( $this->localization_service, $selected );
				}
			);

		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		foreach ( [ '1.49', '1.49', '1.45' ] as $price ) {
			$product = new WC_Product_Simple();
			$product->set_regular_price( $price );
			$product->set_price( $price );
			$product->save();
			$order->add_product( $product, 1 );
		}
		$order->calculate_totals();
		$order->save();
		$this->assertSame( '4.43', $order->get_total() );

		// Recalculate with a zero-decimal currency selected; the total must stay at the order's precision.
		$selected = 'JPY';
		$frontend_currencies->selected_currency_changed();
		$order->calculate_totals();
		$this->assertSame( '4.43', $order->get_total() );
	}

	/**
	 * A nested calculate_totals() whose inner order throws before its after hook must not leave the inner
	 * currency applied to the outer order's own recalculation. Drives the real before/after hooks and a
	 * genuine inner failure through the live call stack.
	 */
	public function test_nested_calculate_totals_releases_the_inner_currency_after_an_inner_exception() {
		$frontend_currencies = $this->reinit_with_real_utils();

		$selected = 'JPY';
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () use ( &$selected ) {
					return new Currency( $this->localization_service, $selected );
				}
			);
		$frontend_currencies->selected_currency_changed();

		// A zero-decimal inner order whose recalculation throws after our before hook pushed its currency
		// but before its after hook pops it, as an exception inside calculate_totals() would.
		$inner_order = new WC_Order();
		$inner_order->set_currency( Currency_Code::JAPANESE_YEN );

		// Keep the callback in a variable and remove it in finally, so it does not survive into later tests
		// (tear_down() does not strip arbitrary woocommerce_order_before_calculate_totals callbacks).
		$throw_on_inner = function ( $_and_taxes, $order ) use ( $inner_order ) {
			if ( 'JPY' === $order->get_currency() ) {
				throw new \Exception( 'inner calculation failed' );
			}
			// Outer order: nest the inner recalculation and swallow its failure, as a plugin might.
			try {
				$inner_order->calculate_totals();
			} catch ( \Exception $e ) {
				unset( $e );
			}
		};
		add_action( 'woocommerce_order_before_calculate_totals', $throw_on_inner, 20, 2 );

		try {
			// Outer order in the store currency (2 decimals), three lines summing to 4.43.
			$outer_order = new WC_Order();
			$outer_order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
			foreach ( [ '1.49', '1.49', '1.45' ] as $price ) {
				$product = new WC_Product_Simple();
				$product->set_regular_price( $price );
				$product->set_price( $price );
				$product->save();
				$outer_order->add_product( $product, 1 );
			}

			$outer_order->calculate_totals();

			// After the inner JPY failure the outer USD order must keep its own 2 decimals, so its total
			// stays 4.43 rather than being rounded to the stale inner JPY precision.
			$this->assertSame( '4.43', $outer_order->get_total() );
		} finally {
			remove_action( 'woocommerce_order_before_calculate_totals', $throw_on_inner, 20 );
		}
	}

	/**
	 * A calculate_totals() that throws and unwinds leaves its order's currency on the stack. A later,
	 * unrelated recalculation must still use its own order's currency, not the stale one left at the
	 * bottom of the stack. Drives the real before/after hooks and a genuine failure, so the
	 * stale-at-bottom case is caught where the read-time reconciliation (which slices from the front)
	 * would keep the stale entry.
	 */
	public function test_calculate_totals_after_an_unrelated_failed_calculation_uses_the_new_order_currency() {
		$frontend_currencies = $this->reinit_with_real_utils();

		$selected = 'USD';
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturnCallback(
				function () use ( &$selected ) {
					return new Currency( $this->localization_service, $selected );
				}
			);

		// Build the USD order (2 decimals, three lines summing to 4.43) while USD is selected, so its line
		// totals are not pre-rounded.
		$order = new WC_Order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		foreach ( [ '1.49', '1.49', '1.45' ] as $price ) {
			$product = new WC_Product_Simple();
			$product->set_regular_price( $price );
			$product->set_price( $price );
			$product->save();
			$order->add_product( $product, 1 );
		}

		// Switch to a zero-decimal currency the way MultiCurrency does.
		$selected = 'JPY';
		$frontend_currencies->selected_currency_changed();

		// A recalculation that throws after our before hook pushed its currency (JPY) but before its after
		// hook pops it, leaving a stale JPY entry at the bottom of the stack.
		$fail_on_jpy = function ( $_and_taxes, $failing_order ) {
			if ( 'JPY' === $failing_order->get_currency() ) {
				throw new \Exception( 'calculation failed' );
			}
		};
		add_action( 'woocommerce_order_before_calculate_totals', $fail_on_jpy, 20, 2 );

		try {
			$failed_order = new WC_Order();
			$failed_order->set_currency( Currency_Code::JAPANESE_YEN );
			try {
				$failed_order->calculate_totals();
			} catch ( \Exception $e ) {
				unset( $e );
			}

			// Recalculated back to back, with nothing reading the decimals in between to clear the stale
			// entry: the USD order's own 2 decimals must keep its total at 4.43, not round to JPY's 0 (4).
			$order->calculate_totals();
			$this->assertSame( '4.43', $order->get_total() );
		} finally {
			remove_action( 'woocommerce_order_before_calculate_totals', $fail_on_jpy, 20 );
		}
	}

	public function test_order_pay_query_var_resolves_the_order_currency() {
		global $wp;
		$this->mock_order->set_currency( 'EUR' );
		$this->mock_order->save();
		$wp->query_vars['order-pay'] = $this->mock_order->get_id() . 'x';
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'JPY' ) );

		$this->frontend_currencies->init_order_currency_from_query_vars();

		$this->assertSame( 'EUR', $this->frontend_currencies->get_order_currency() );
	}

	public function test_registers_order_load_and_calculate_hooks() {
		// The order currency is pushed before calculate_totals() reads the decimals (priority 10) and
		// cleared after everything else has read them (priority 900); the design relies on this ordering.
		$this->assertSame( 900, has_filter( 'woocommerce_order_class', [ $this->frontend_currencies, 'flag_order_loading' ] ) );
		$this->assertSame( 10, has_action( 'woocommerce_order_before_calculate_totals', [ $this->frontend_currencies, 'init_calculated_order_currency' ] ) );
		$this->assertSame( 900, has_action( 'woocommerce_order_after_calculate_totals', [ $this->frontend_currencies, 'clear_calculated_order_currency' ] ) );
	}

	public function test_get_price_decimals_returns_original_when_the_currency_is_same() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->assertEquals( 2, $this->frontend_currencies->get_price_decimals( 2 ) );
	}

	public function test_get_price_decimal_separator_returns_decimal_sep() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'EUR' ) );

		// We expect a comma as the decimal separator here because that's the default EUR formatting, see
		// i18n/currency-info.php (or plugins/woocommerce/i18n/currency-info.php in WC Core).
		$this->assertEquals( ',', $this->frontend_currencies->get_price_decimal_separator( '.' ) );
	}

	public function test_get_price_decimal_separator_returns_decimal_sep_for_order_currency() {
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->mock_order->set_currency( 'EUR' );
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		// We expect a comma as the decimal separator here because that's the default EUR formatting, see
		// i18n/currency-info.php (or plugins/woocommerce/i18n/currency-info.php in WC Core).
		$this->assertEquals( ',', $this->frontend_currencies->get_price_decimal_separator( '.' ) );
	}

	public function test_get_price_decimal_separator_returns_original_decimal_sep_when_the_currency_is_same() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->assertEquals( ',', $this->frontend_currencies->get_price_decimal_separator( ',' ) );
	}

	public function test_get_price_thousand_separator_returns_thousand_sep() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'EUR' ) );

		// We expect a period as the thousand separator here because that's the default EUR formatting, see
		// i18n/currency-info.php (or plugins/woocommerce/i18n/currency-info.php in WC Core).
		$this->assertEquals( '.', $this->frontend_currencies->get_price_thousand_separator( ',' ) );
	}

	public function test_get_price_thousand_separator_returns_thousand_sep_for_order_currency() {
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->mock_order->set_currency( 'EUR' );
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		// We expect a period as the thousand separator here because that's the default EUR formatting, see
		// i18n/currency-info.php (or plugins/woocommerce/i18n/currency-info.php in WC Core).
		$this->assertEquals( '.', $this->frontend_currencies->get_price_thousand_separator( ',' ) );
	}

	public function test_get_price_thousand_separator_returns_original_thousand_sep_when_the_currency_is_same() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->assertEquals( '.', $this->frontend_currencies->get_price_thousand_separator( '.' ) );
	}

	public function test_get_woocommerce_price_format_returns_format_for_currency_pos() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'EUR' ) );

		// We expect right_space formatting here because that's the default EUR formatting, see
		// i18n/currency-info.php (or plugins/woocommerce/i18n/currency-info.php in WC Core).
		$this->assertEquals( '%2$s&nbsp;%1$s', $this->frontend_currencies->get_woocommerce_price_format( '%2$s%1$s' ) );
	}

	public function test_get_woocommerce_price_format_returns_format_for_order_currency_pos() {
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->mock_order->set_currency( 'EUR' );
		$this->frontend_currencies->selected_currency_changed();
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		// We expect right_space formatting here because that's the default EUR formatting, see
		// i18n/currency-info.php (or plugins/woocommerce/i18n/currency-info.php in WC Core).
		$this->assertEquals( '%2$s&nbsp;%1$s', $this->frontend_currencies->get_woocommerce_price_format( '%2$s%1$s' ) );
	}

	public function test_get_woocommerce_price_format_returns_original_format_for_currency_pos_when_the_currency_is_same() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->assertEquals( '%2$s%1$s', $this->frontend_currencies->get_woocommerce_price_format( '%2$s%1$s' ) );
	}

	public function test_get_woocommerce_currency_pos_returns_currency_pos_for_selected_currency() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'EUR' ) );

		// The Cart and Checkout Blocks read the `woocommerce_currency_pos` option (via the Store API
		// CurrencyFormatter) rather than the `woocommerce_price_format` filter the shortcode uses, so
		// WCPay must also override the option to keep both paths aligned. EUR's default position is
		// right_space (see i18n/currency-info.php), not the store's setting.
		$this->assertEquals( 'right_space', $this->frontend_currencies->get_woocommerce_currency_pos( 'left' ) );
	}

	public function test_get_woocommerce_currency_pos_returns_original_pos_when_the_currency_is_same() {
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $this->localization_service, 'USD' ) );

		$this->assertEquals( 'left', $this->frontend_currencies->get_woocommerce_currency_pos( 'left' ) );
	}

	/**
	 * @dataProvider currency_format_provider
	 */
	public function test_get_woocommerce_price_format_outputs_right_format( $currency_pos, $expected_format ) {
		/** @var WC_Payments_Localization_Service $mock_localization_service */
		$mock_localization_service = $this->createMock( WC_Payments_Localization_Service::class );
		$mock_localization_service
			->method( 'get_currency_format' )
			->with( 'EUR' )
			->willReturn(
				[
					'currency_pos' => $currency_pos,
					'num_decimals' => 2,
				]
			);

		// We don't use the main object here because we need this test to use the mocked localization service, whereas
		// other tests can use the real localization service.
		$frontend_currencies = new FrontendCurrencies( $this->mock_multi_currency, $mock_localization_service, $this->mock_utils, $this->mock_compatibility );
		$frontend_currencies->init_hooks();

		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( new Currency( $mock_localization_service, 'EUR' ) );

		$this->assertEquals( $expected_format, $frontend_currencies->get_woocommerce_price_format( $currency_pos ) );
	}

	public function currency_format_provider() {
		return [
			[ '', '%1$s%2$s' ],
			[ 'random_value', '%1$s%2$s' ],
			[ 'left', '%1$s%2$s' ],
			[ 'right', '%2$s%1$s' ],
			[ 'left_space', '%1$s&nbsp;%2$s' ],
			[ 'right_space', '%2$s&nbsp;%1$s' ],
		];
	}

	public function test_add_currency_to_cart_hash_adds_currency_and_rate() {
		$current_currency = new Currency( $this->localization_service, 'GBP', 0.71 );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $current_currency );

		$this->assertSame(
			md5( 'cart_hashGBP0.71' ),
			$this->frontend_currencies->add_currency_to_cart_hash( 'cart_hash' )
		);
	}

	public function test_fix_price_decimals_for_shipping_rates() {
		$this->assertSame(
			[ 'price_decimals' => 2 ],
			$this->frontend_currencies->fix_price_decimals_for_shipping_rates( [ 'price_decimals' => 42 ], null )
		);
	}

	public function test_init_order_currency_returns_order_if_order_currency_not_null() {
		// Set the currency and then init the order_currency.
		$currency = 'EUR';
		$this->mock_order->set_currency( $currency );
		$this->frontend_currencies->init_order_currency( $this->mock_order );

		// Since the order_currency is already set, this should return what's passed, the full order.
		$this->assertSame( $this->mock_order, $this->frontend_currencies->init_order_currency( $this->mock_order ) );
	}

	/**
	 * @dataProvider empty_order_number_provider
	 */
	public function test_init_order_currency_returns_empty_order_numbers( $order_id ) {
		$this->assertSame( $order_id, $this->frontend_currencies->init_order_currency( $order_id ) );
	}

	public function empty_order_number_provider() {
		return [
			[ '' ],
			[ '0' ],
			[ false ],
			[ '2020' ],
		];
	}

	public function test_init_order_currency_returns_order_id() {
		$this->assertSame( $this->mock_order->get_id(), $this->frontend_currencies->init_order_currency( $this->mock_order ) );
	}

	/**
	 * @dataProvider provider_maybe_init_order_currency_from_order_total_prop
	 */
	public function test_maybe_init_order_currency_from_order_total_prop( $vars, $backtrace, $expected ) {
		// Arrange: Set the expected calls and/or returns for is_page_with_vars and is_call_in_backtrace within should_use_order_currency.
		$this->mock_utils
			->expects( $this->once() )
			->method( 'is_page_with_vars' )
			->willReturn( $vars );
		if ( $vars ) {
			$this->mock_utils
				->expects( $this->once() )
				->method( 'is_call_in_backtrace' )
				->willReturn( $backtrace );
		} else {
			$this->mock_utils
				->expects( $this->never() )
				->method( 'is_call_in_backtrace' );
		}

		// Arrange: Set the currency for the mock order.
		$this->mock_order->set_currency( 'EUR' );

		// Act: Call our method we're testing.
		$return = $this->frontend_currencies->maybe_init_order_currency_from_order_total_prop( 10.00, $this->mock_order );

		// Assert: Confirm the return value has not changed and that the expected order_currency is set.
		$this->assertEquals( 10.00, $return );
		$this->assertEquals( $expected, $this->frontend_currencies->get_order_currency() );
	}

	public function provider_maybe_init_order_currency_from_order_total_prop() {
		return [
			'return EUR'                        => [ true, true, 'EUR' ],
			'return null fail first backtrace'  => [ false, true, null ],
			'return null fail second backtrace' => [ true, false, null ],
		];
	}

	public function test_maybe_clear_order_currency_after_formatted_order_total_takes_no_action() {
		// Arrange: Set the expected calls and/or returns for is_page_with_vars and is_call_in_backtrace within should_use_order_currency.
		$this->mock_utils
			->expects( $this->never() )
			->method( 'is_page_with_vars' );
		$this->mock_utils
			->expects( $this->never() )
			->method( 'is_call_in_backtrace' );

		// Act: Call our method we're testing.
		$return = $this->frontend_currencies->maybe_clear_order_currency_after_formatted_order_total( 10.00, $this->mock_order, '', false );

		// Assert: Confirm the return value has not changed and that the expected order_currency is set.
		$this->assertEquals( 10.00, $return );
		$this->assertEquals( null, $this->frontend_currencies->get_order_currency() );
	}

	public function rest_api_ensure_filter_vals_provider() {
		return [
			// phpcs:ignore Squiz.PHP.CommentedOutCode.Found
			// [ $request_uri, $store_currency_args, $product_price_args ]
			[ '', [ false ], [ true ] ],
			[ '/wp-json/wc/v2/products/1', [ true ], [ false ] ],
		];
	}

	/**
	 * @dataProvider rest_api_ensure_filter_vals_provider
	 */
	public function test_rest_api_ensure_should_return_store_currency_and_should_convert_product_price_vals( $request_uri, $store_currency_args, $product_price_args ) {
		$original_server = $_SERVER;
		$fn_pass_param   = static function ( $value ) {
			return $value;
		};

		$spy_return_store_currency    = PHPUnit_Utils::function_spy();
		$should_return_store_currency = ( $spy_return_store_currency->computed_fn )( $fn_pass_param );
		$spy_convert_product_price    = PHPUnit_Utils::function_spy();
		$should_convert_product_price = ( $spy_convert_product_price->computed_fn )( $fn_pass_param );

		$_SERVER['REQUEST_URI'] = $request_uri;

		try {
			$mccy = new MultiCurrency(
				WC_Payments::get_settings_service(),
				WC_Payments::get_payments_api_client(),
				WC_Payments::get_account_service(),
				WC_Payments::get_localization_service(),
				WC_Payments::get_database_cache()
			);
			$mccy->init_hooks();

			$price        = 10.0;
			$mock_product = new WC_Product();
			$mock_product->set_price( $price );
			$mock_product->save();

			add_filter( 'wcpay_multi_currency_should_return_store_currency', $should_return_store_currency, 999 );
			add_filter( 'wcpay_multi_currency_should_convert_product_price', $should_convert_product_price, 999 );

			$mock_product->get_price_html();

			$this->assertEquals( $store_currency_args, ( $spy_return_store_currency->received_args )() );
			$this->assertEquals( $product_price_args, ( $spy_convert_product_price->received_args )() );
		} finally {
			remove_filter( 'wcpay_multi_currency_should_return_store_currency', $should_return_store_currency, 999 );
			remove_filter( 'wcpay_multi_currency_should_convert_product_price', $should_convert_product_price, 999 );
			$_SERVER = $original_server;
		}
	}

	public function test_maybe_clear_order_currrency_after_formatted_order_total() {
		// Arrange: Set the expected calls and/or returns for is_page_with_vars and is_call_in_backtrace within should_use_order_currency.
		// Noting that the count is set to 2 due to maybe_init_order_currency_from_order_total_prop is called to set the order_currency.
		$this->mock_utils
			->expects( $this->exactly( 2 ) )
			->method( 'is_page_with_vars' )
			->willReturn( true );
		$this->mock_utils
			->expects( $this->exactly( 2 ) )
			->method( 'is_call_in_backtrace' )
			->willReturn( true );

		// Arrange: Set the currency for the mock order.
		$this->mock_order->set_currency( 'EUR' );

		// Arrange: We call this to set order_currency since there is not a setter method for the property.
		$this->frontend_currencies->maybe_init_order_currency_from_order_total_prop( 10.00, $this->mock_order );

		// Assert: We want to make sure the order_currency is EUR before acting again.
		$this->assertEquals( 'EUR', $this->frontend_currencies->get_order_currency() );

		// Act: Call our method we're testing.
		$return = $this->frontend_currencies->maybe_clear_order_currency_after_formatted_order_total( 10.00, $this->mock_order, '', false );

		// Assert: Confirm the return value has not changed and that the order_currency is now null.
		$this->assertEquals( 10.00, $return );
		$this->assertEquals( null, $this->frontend_currencies->get_order_currency() );
	}

	/**
	 * REST clients (e.g. the WC Store API) must not be redirected when the currency
	 * is switched; a 302 would strip filter bounds from the URL and break the response.
	 *
	 * Sets `$_SERVER['REQUEST_URI']` to a Store API path so `WC()->is_rest_api_request()`
	 * detects the REST context the same way it would in production at `init:11`. The
	 * earlier version of this test defined `REST_REQUEST` manually, which simulated a
	 * state that never exists when the bug actually fires (the constant isn't defined
	 * until `parse_request`, several hooks later).
	 */
	public function test_clear_url_price_params_is_noop_on_rest_request() {
		$this->clear_url_price_params_for_request(
			'/wp-json/wc/store/v1/products?currency=EUR&min_price=10&max_price=50',
			static function ( $location ) {
				throw new Exception( 'Unexpected redirect during REST request to: ' . $location );
			}
		);
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The `?rest_route=` URL shape is used by WordPress when pretty permalinks are
	 * disabled. The guard must also recognize `$_GET['rest_route']` on older
	 * WooCommerce versions, where `WC()->is_rest_api_request()` only matches `wp-json/`.
	 */
	public function test_clear_url_price_params_is_noop_on_rest_route_query_request() {
		$is_rest_request = static function () {
			return false;
		};
		add_filter( 'woocommerce_is_rest_api_request', $is_rest_request, PHP_INT_MAX );
		try {
			$this->clear_url_price_params_for_request(
				'/?rest_route=/wc/store/v1/products&currency=EUR&min_price=10&max_price=50',
				static function ( $location ) {
					throw new Exception( 'Unexpected redirect during ?rest_route= REST request to: ' . $location );
				},
				[ 'rest_route' => '/wc/store/v1/products' ]
			);
		} finally {
			remove_filter( 'woocommerce_is_rest_api_request', $is_rest_request, PHP_INT_MAX );
		}
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Browser navigation (non-REST request) MUST still redirect to strip stale
	 * `min_price`/`max_price` query params after a currency switch. Captures the
	 * intended Location header via the `wp_redirect` filter, then throws to escape
	 * the `exit;` that follows `wp_safe_redirect()` in `clear_url_price_params()`.
	 */
	public function test_clear_url_price_params_redirects_on_browser_request() {
		$shop_path    = '/shop/';
		$captured_url = null;
		$shop_url     = '';
		$redirect     = new RuntimeException( 'Redirect captured.' );

		try {
			$this->clear_url_price_params_for_request(
				$shop_path . '?currency=EUR&min_price=10&max_price=50&s=shirt',
				static function ( $location ) use ( &$captured_url, &$shop_url, $shop_path, $redirect ) {
					$captured_url = $location;
					$shop_url     = WP_Http::make_absolute_url( $shop_path, home_url() );
					throw $redirect;
				},
				[ 's' => 'shirt' ]
			);
		} catch ( RuntimeException $e ) {
			$this->assertSame( $redirect, $e, 'Unexpected exception thrown.' );
		}

		$this->assertIsString( $captured_url, 'Expected a redirect URL to be captured.' );
		$destination = wp_parse_url( WP_Http::make_absolute_url( $captured_url, $shop_url ) );
		$this->assertIsArray( $destination, 'Expected a valid redirect URL.' );
		parse_str( $destination['query'] ?? '', $query );
		unset( $destination['query'] );
		ksort( $query );

		$shop                = wp_parse_url( $shop_url );
		$default_port        = 'https' === $shop['scheme'] ? 443 : 80;
		$shop['host']        = strtolower( $shop['host'] );
		$shop['port']        = $shop['port'] ?? $default_port;
		$destination['host'] = strtolower( $destination['host'] ?? '' );
		$destination['port'] = $destination['port'] ?? $default_port;
		ksort( $shop );
		ksort( $destination );

		$this->assertSame( $shop, $destination, 'The redirect should return to the shop.' );
		$this->assertSame(
			[
				'currency' => 'EUR',
				's'        => 'shirt',
			],
			$query,
			'The redirect should keep only the currency and search.'
		);
	}

	/**
	 * Runs a price-filter request and intercepts the real redirect before it exits PHPUnit.
	 *
	 * @param string   $request_uri The request URI, including the price filters.
	 * @param callable $on_redirect The filter that throws if a redirect is attempted.
	 * @param array    $query Additional query arguments for the request.
	 */
	private function clear_url_price_params_for_request( string $request_uri, callable $on_redirect, array $query = [] ): void {
		global $wp_filter, $wp_current_filter;

		$scoped_hooks           = [ 'all', 'wp_safe_redirect_fallback', 'wp_redirect' ];
		$original_server        = $_SERVER;
		$original_query         = $_GET;
		$original_hooks         = array_intersect_key( $wp_filter, array_flip( $scoped_hooks ) );
		$original_hook_stack    = $wp_current_filter;
		$original_filter_counts = $GLOBALS['wp_filters'] ?? null;

		try {
			$_SERVER['REQUEST_URI'] = $request_uri;
			$_GET                   = $query + [
				'currency'  => Currency_Code::EURO,
				'min_price' => '10',
				'max_price' => '50',
			];

			// WordPress leaves a throwing hook mid-dispatch. Use disposable hooks for these callbacks.
			foreach ( $scoped_hooks as $name ) {
				if ( 'wp_redirect' === $name ) {
					$wp_filter[ $name ] = new WP_Hook(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} elseif ( isset( $original_hooks[ $name ] ) ) {
					$wp_filter[ $name ] = clone $original_hooks[ $name ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				}
			}
			add_filter( 'wp_redirect', $on_redirect, PHP_INT_MIN );
			$this->frontend_currencies->clear_url_price_params();
		} finally {
			$_SERVER           = $original_server;
			$_GET              = $original_query;
			$wp_current_filter = $original_hook_stack; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			if ( null !== $original_filter_counts ) {
				$GLOBALS['wp_filters'] = $original_filter_counts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
			foreach ( $scoped_hooks as $name ) {
				if ( array_key_exists( $name, $original_hooks ) ) {
					$wp_filter[ $name ] = $original_hooks[ $name ]; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				} else {
					unset( $wp_filter[ $name ] );
				}
			}
		}
	}
}
