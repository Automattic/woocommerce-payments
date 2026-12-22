<?php
/**
 * Class WCPay_Multi_Currency_Compatibility_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\Compatibility;
use WCPay\MultiCurrency\Compatibility\WooCommerceBookings;
use WCPay\MultiCurrency\Compatibility\WooCommerceDeposits;
use WCPay\MultiCurrency\Compatibility\WooCommerceFedEx;
use WCPay\MultiCurrency\Compatibility\WooCommerceNameYourPrice;
use WCPay\MultiCurrency\Compatibility\WooCommercePointsAndRewards;
use WCPay\MultiCurrency\Compatibility\WooCommercePreOrders;
use WCPay\MultiCurrency\Compatibility\WooCommerceProductAddOns;
use WCPay\MultiCurrency\Compatibility\WooCommerceSubscriptions;
use WCPay\MultiCurrency\Compatibility\WooCommerceUPS;
use WCPay\MultiCurrency\Currency;
use WCPay\MultiCurrency\Interfaces\MultiCurrencyLocalizationInterface;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\MultiCurrency\Utils;

/**
 * WCPay\MultiCurrency\Compatibility unit tests.
 */
class WCPay_Multi_Currency_Compatibility_Tests extends WCPAY_UnitTestCase {
	/**
	 * WCPay\MultiCurrency\Compatibility instance.
	 *
	 * @var WCPay\MultiCurrency\Compatibility
	 */
	private $compatibility;

	/**
	 * Mock WCPay\MultiCurrency\MultiCurrency.
	 *
	 * @var WCPay\MultiCurrency\MultiCurrency|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_multi_currency;

	/**
	 * Mock WCPay\MultiCurrency\Utils.
	 *
	 * @var WCPay\MultiCurrency\Utils|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_utils;

	/**
	 * MultiCurrencyLocalizationInterface.
	 *
	 * @var MultiCurrencyLocalizationInterface
	 */
	private $mock_localization_service;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_multi_currency       = $this->createMock( MultiCurrency::class );
		$this->mock_utils                = $this->createMock( Utils::class );
		$this->mock_localization_service = $this->createMock( MultiCurrencyLocalizationInterface::class );
		$this->mock_localization_service
			->method( 'get_currency_format' )
			->with( 'USD' )
			->willReturn( [ 'num_decimals' => 2 ] );

		$this->compatibility = new Compatibility( $this->mock_multi_currency, $this->mock_utils );
	}

	public function tear_down() {
		wc_clear_notices();
		WC_Name_Your_Price::$mock_version = null;
		parent::tear_down();
	}

	public function test_init_compatibility_classes_adds_only_the_subscriptions_class_if_one_enabled_currency() {
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn( [ 'USD' ] );

		$this->compatibility->init_compatibility_classes();
		$classes = $this->compatibility->get_compatibility_classes();

		$this->assertCount( 1, $classes );
		$this->assertInstanceOf( 'WCPay\MultiCurrency\Compatibility\WooCommerceSubscriptions', $classes[0] );
	}

	public function test_init_compatibility_classes_adds_classes_if_enabled_currencies() {
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn( [ 'USD', 'EUR' ] );

		$this->compatibility->init_compatibility_classes();
		$classes = array_map( 'get_class', $this->compatibility->get_compatibility_classes() );

		$this->assertEqualsCanonicalizing(
			[
				WooCommerceBookings::class,
				WooCommerceDeposits::class,
				WooCommerceFedEx::class,
				WooCommerceNameYourPrice::class,
				WooCommercePointsAndRewards::class,
				WooCommercePreOrders::class,
				WooCommerceProductAddOns::class,
				WooCommerceSubscriptions::class,
				WooCommerceUPS::class,
			],
			$classes
		);
	}

	public function test_should_convert_coupon_amount_return_true_on_null_coupon() {
		$this->assertTrue( $this->compatibility->should_convert_coupon_amount( null ) );
	}

	public function test_should_convert_coupon_min_max_amount_return_true_on_null_coupon() {
		$this->assertTrue( $this->compatibility->should_convert_coupon_min_max_amount( null ) );
	}

	public function test_should_convert_coupon_min_max_amount_passes_coupon_to_filter() {
		$coupon          = new WC_Coupon();
		$filtered_coupon = null;
		$skip_conversion = function ( $_unused_should_convert, $coupon_arg ) use ( &$filtered_coupon ) {
			$filtered_coupon = $coupon_arg;
			return false;
		};

		// Without a callback, the amounts are converted.
		$this->assertTrue( $this->compatibility->should_convert_coupon_min_max_amount( $coupon ) );

		// A callback receives the coupon and can skip the conversion.
		add_filter( 'wcpay_multi_currency_should_convert_coupon_min_max_amount', $skip_conversion, 10, 2 );
		$should_convert = $this->compatibility->should_convert_coupon_min_max_amount( $coupon );
		remove_filter( 'wcpay_multi_currency_should_convert_coupon_min_max_amount', $skip_conversion, 10 );

		$this->assertFalse( $should_convert );
		$this->assertSame( $coupon, $filtered_coupon );
	}

	public function test_should_convert_product_price_return_true_on_null_product() {
		$this->assertTrue( $this->compatibility->should_convert_product_price( null ) );
	}

	public function test_should_convert_shipping_amount_return_true_on_null_method() {
		$this->assertTrue( $this->compatibility->should_convert_shipping_amount( null ) );
	}

	public function test_filter_woocommerce_order_query_with_call_not_in_backtrace() {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_currency( 'GBP' );

		$this->mock_utils->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				[
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::sum_sales_for_date',
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::possibly_add_note',
				]
			)->willReturn( false );

		$this->assertEquals( [ $order ], $this->compatibility->convert_order_prices( [ $order ], [] ) );
	}

	public function test_filter_woocommerce_order_query_with_order_in_default_currency() {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_currency( 'USD' );

		// Even if these keys are set, the order currency matches the store currency.
		$order->update_meta_data( '_wcpay_multi_currency_order_exchange_rate', 1.0 );
		$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', 'GBP' );

		$this->mock_multi_currency->expects( $this->once() )
			->method( 'get_default_currency' )
			->willReturn( new Currency( $this->mock_localization_service, 'USD', 1.0 ) );

		$this->mock_utils->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				[
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::sum_sales_for_date',
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::possibly_add_note',
				]
			)->willReturn( true );

		$this->assertEquals( [ $order ], $this->compatibility->convert_order_prices( [ $order ], [] ) );
	}

	public function test_filter_woocommerce_order_query_with_order_with_no_exchange_rate_meta() {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_currency( 'GBP' );

		// If the exchange rate meta isn't set, nothing should be done.
		$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', 'USD' );

		$this->mock_multi_currency->expects( $this->once() )
			->method( 'get_default_currency' )
			->willReturn( new Currency( $this->mock_localization_service, 'USD', 1.0 ) );

		$this->mock_utils->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				[
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::sum_sales_for_date',
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::possibly_add_note',
				]
			)->willReturn( true );

		$this->assertEquals( [ $order ], $this->compatibility->convert_order_prices( [ $order ], [] ) );
	}

	public function test_filter_woocommerce_order_query_with_no_meta() {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_currency( 'USD' );

		$this->mock_multi_currency->expects( $this->once() )
			->method( 'get_default_currency' )
			->willReturn( new Currency( $this->mock_localization_service, 'USD', 1.0 ) );

		$this->mock_utils->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				[
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::sum_sales_for_date',
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::possibly_add_note',
				]
			)->willReturn( true );

		$this->assertEquals( [ $order ], $this->compatibility->convert_order_prices( [ $order ], [] ) );
	}

	public function test_filter_woocommerce_order_query() {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_currency( 'GBP' );
		$order->update_meta_data( '_wcpay_multi_currency_order_exchange_rate', 0.5 );
		$order->update_meta_data( '_wcpay_multi_currency_order_default_currency', 'USD' );
		$order->save();

		$this->mock_multi_currency->expects( $this->once() )
			->method( 'get_default_currency' )
			->willReturn( new Currency( $this->mock_localization_service, 'USD', 1.0 ) );

		$this->mock_utils->expects( $this->once() )
			->method( 'is_call_in_backtrace' )
			->with(
				[
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::sum_sales_for_date',
					'Automattic\WooCommerce\Admin\Notes\NewSalesRecord::possibly_add_note',
				]
			)->willReturn( true );

		/**
		 * @var WC_Order $result
		 */
		$result = $this->compatibility->convert_order_prices( [ $order ], [] )[0];
		$this->assertEquals( 2000, $result->get_total() );

		// Assert the actual order wasn't changed (only modified for returning from the filter).
		$order = wc_get_order( $result->get_id() );
		$this->assertEquals( 1000, $order->get_total() );
	}

	public function test_filter_woocommerce_order_query_with_object_not_array() {
		$order = wc_create_order();
		$order->set_total( 1000 );
		$order->set_currency( 'GBP' );

		// Turn the order array into an object to confirm the object is returned as is.
		$expected = (object) [ $order ];

		$this->assertEquals( $expected, $this->compatibility->convert_order_prices( $expected, [] ) );
	}

	// The should_disable_currency_switching should return false by default.
	public function test_should_disable_currency_switching_return_false_by_default() {
		// Act/Assert: Confirm false is returned by default.
		$this->assertFalse( $this->compatibility->should_disable_currency_switching() );
	}

	// If on the pay_for_order page, then should_disable_currency_switching should return true.
	public function test_should_disable_currency_switching_return_true_on_pay_for_order() {
		// Arrange: Blatantly hack mock request params for the test.
		$_GET['pay_for_order'] = true;

		// Act/Assert: Confirm true is returned if on the pay_for_order page.
		$this->assertTrue( $this->compatibility->should_disable_currency_switching() );
	}

	// If filtered to true, then should_disable_currency_switching should return true.
	public function test_should_disable_currency_switching_return_true_on_filtered_true() {
		// Arrange: Add filter to return true.
		add_filter( MultiCurrency::FILTER_PREFIX . 'should_disable_currency_switching', '__return_true' );

		// Act/Assert: Confirm true is returned if filtered to true.
		$this->assertTrue( $this->compatibility->should_disable_currency_switching() );

		// Arrange: Remove our filter.
		remove_all_filters( MultiCurrency::FILTER_PREFIX . 'should_disable_currency_switching' );
	}

	/**
	 * @dataProvider provider_name_your_price_removal_filter
	 */
	public function test_init_compatibility_classes_hooks_name_your_price_removal_only_when_items_are_converted( $version, $enabled_currencies, $expected_priority ) {
		WC_Name_Your_Price::$mock_version = $version;
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn( $enabled_currencies );

		$this->compatibility->init_compatibility_classes();

		$this->assertSame( $expected_priority, has_filter( 'woocommerce_pre_remove_cart_item_from_session', [ $this->compatibility, 'maybe_remove_name_your_price_cart_item' ] ) );
	}

	public function provider_name_your_price_removal_filter() {
		return [
			'before 4.0, two currencies'          => [ '3.8.3', [ 'USD', 'EUR' ], 10 ],
			'before 4.0, only the store currency' => [ '3.8.3', [ 'USD' ], false ],
			'from 4.0, two currencies'            => [ '4.0.0', [ 'USD', 'EUR' ], 10 ],
			'from 4.0, only the store currency'   => [ '4.0.0', [ 'USD' ], 10 ],
			'from 4.0, Multi-Currency off'        => [ '4.0.0', [], false ],
		];
	}

	public function test_maybe_remove_name_your_price_cart_item_removes_item_whose_currency_is_not_enabled() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Donation' );
		$this->set_enabled_and_selected_currencies( [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::JAPANESE_YEN ], Currency_Code::UNITED_STATES_DOLLAR );
		$cart_item = [
			'nyp_currency' => Currency_Code::EURO,
			'nyp_original' => 25.0,
		];

		$remove = $this->compatibility->maybe_remove_name_your_price_cart_item( false, 'key', $cart_item, $product );

		$this->assertTrue( $remove );
		$this->assertStringStartsWith( 'Donation was removed from your cart', wc_get_notices( 'notice' )[0]['notice'] );
	}

	/**
	 * @dataProvider provider_maybe_remove_name_your_price_cart_item_keeps_item
	 */
	public function test_maybe_remove_name_your_price_cart_item_keeps_item( $cart_item ) {
		$this->set_enabled_and_selected_currencies( [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::EURO ], Currency_Code::UNITED_STATES_DOLLAR );

		$remove = $this->compatibility->maybe_remove_name_your_price_cart_item( false, 'key', $cart_item, WC_Helper_Product::create_simple_product() );

		$this->assertFalse( $remove );
		$this->assertSame( 0, wc_notice_count() );
	}

	public function provider_maybe_remove_name_your_price_cart_item_keeps_item() {
		return [
			'not a Name Your Price item'     => [ [] ],
			'item currency enabled'          => [
				[
					'nyp_currency' => Currency_Code::EURO,
					'nyp_original' => 25.0,
				],
			],
			'item currency is the selection' => [
				[
					'nyp_currency' => Currency_Code::UNITED_STATES_DOLLAR,
					'nyp_original' => 25.0,
				],
			],
		];
	}

	public function test_maybe_remove_name_your_price_cart_item_keeps_item_in_selected_currency_that_is_not_enabled() {
		$selected_currency = new Currency( WC_Payments::get_localization_service(), Currency_Code::EURO, 1 );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $selected_currency );
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn( [] );
		$cart_item = [
			'nyp_currency' => Currency_Code::EURO,
			'nyp_original' => 25.0,
		];

		$this->assertFalse( $this->compatibility->maybe_remove_name_your_price_cart_item( false, 'key', $cart_item, WC_Helper_Product::create_simple_product() ) );
	}

	public function test_maybe_remove_name_your_price_cart_item_keeps_an_earlier_removal() {
		$this->set_enabled_and_selected_currencies( [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::EURO ], Currency_Code::UNITED_STATES_DOLLAR );
		$cart_item = [
			'nyp_currency' => Currency_Code::EURO,
			'nyp_original' => 25.0,
		];

		$this->assertTrue( $this->compatibility->maybe_remove_name_your_price_cart_item( true, 'key', $cart_item, WC_Helper_Product::create_simple_product() ) );
		$this->assertSame( 0, wc_notice_count() );
	}

	/**
	 * Sets the currencies the Multi-Currency mock reports as enabled and selected.
	 *
	 * @param string[] $enabled_codes Enabled currency codes.
	 * @param string   $selected_code Selected currency code.
	 */
	private function set_enabled_and_selected_currencies( array $enabled_codes, string $selected_code ) {
		$enabled = [];
		foreach ( $enabled_codes as $code ) {
			$enabled[ $code ] = new Currency( WC_Payments::get_localization_service(), $code, 1 );
		}

		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn( $enabled );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $enabled[ $selected_code ] );
	}
}
