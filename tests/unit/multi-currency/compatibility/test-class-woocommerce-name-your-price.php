<?php
/**
 * Class WCPay_Multi_Currency_WooCommerceNameYourPrice_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\Compatibility\WooCommerceNameYourPrice;
use WCPay\MultiCurrency\MultiCurrency;
use WCPay\MultiCurrency\Utils;
use WCPay\MultiCurrency\Currency;

/**
 * WCPay\MultiCurrency\Compatibility\WooCommerceNameYourPrice unit tests.
 */
class WCPay_Multi_Currency_WooCommerceNameYourPrice_Tests extends WCPAY_UnitTestCase {

	const NYP_CURRENCY = '_wcpay_multi_currency_nyp_currency';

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
	 * WCPay\MultiCurrency\Compatibility\WooCommerceNameYourPrice instance.
	 *
	 * @var WCPay\MultiCurrency\Compatibility\WooCommerceNameYourPrice
	 */
	private $woocommerce_nyp;

	/**
	 * WC_Payments_Localization_Service.
	 *
	 * @var WC_Payments_Localization_Service
	 */
	private $localization_service;

	/**
	 * Pre-test setup
	 */
	public function setUp(): void {
		parent::setUp();

		// Create the class instances needed for testing.
		$this->mock_multi_currency  = $this->createMock( MultiCurrency::class );
		$this->mock_utils           = $this->createMock( Utils::class );
		$this->woocommerce_nyp      = new WooCommerceNameYourPrice( $this->mock_multi_currency, $this->mock_utils );
		$this->localization_service = WC_Payments::get_localization_service();

		// Set is_nyp to return false by default.
		$this->set_is_nyp( false );
	}

	public function tearDown(): void {
		wc_clear_notices();
		parent::tearDown();
	}

	public function test_init_registers_removal_and_conversion_with_two_enabled_currencies() {
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn(
			[
				'USD' => 1,
				'EUR' => 1,
			]
		);

		$nyp = new WooCommerceNameYourPrice( $this->mock_multi_currency, $this->mock_utils );

		$this->assertSame( 10, has_filter( 'woocommerce_pre_remove_cart_item_from_session', [ $nyp, 'maybe_remove_cart_item' ] ) );
		$this->assertSame( 20, has_filter( 'woocommerce_get_cart_item_from_session', [ $nyp, 'convert_cart_currency' ] ) );
		$this->assertSame( 10, has_filter( 'wc_nyp_get_initial_price', [ $nyp, 'get_initial_price' ] ) );
	}

	public function test_init_registers_only_cart_item_filters_with_one_enabled_currency() {
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn( [ 'USD' => 1 ] );

		$nyp = new WooCommerceNameYourPrice( $this->mock_multi_currency, $this->mock_utils );

		$this->assertSame( 10, has_filter( 'woocommerce_pre_remove_cart_item_from_session', [ $nyp, 'maybe_remove_cart_item' ] ) );
		$this->assertSame( 20, has_filter( 'woocommerce_get_cart_item_from_session', [ $nyp, 'convert_cart_currency' ] ) );
		$this->assertSame( 50, has_filter( 'wcpay_multi_currency_should_convert_product_price', [ $nyp, 'should_convert_product_price' ] ) );
		$this->assertFalse( has_filter( 'woocommerce_add_cart_item_data', [ $nyp, 'add_initial_currency' ] ) );
		$this->assertFalse( has_filter( 'wc_nyp_get_initial_price', [ $nyp, 'get_initial_price' ] ) );
	}

	// Tests the return values for get_nyp_prices.
	public function test_get_nyp_prices() {
		// Arrange: Set the expected price and set up the mock method.
		$price = 12.34;
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_price' )
			->with( $price )
			->willReturn( $price * 2 );

		// Assert: Check that null is returned if null is passed.
		$this->assertEquals( null, $this->woocommerce_nyp->get_nyp_prices( null ) );

		// Assert: Check that the expected value is returned based on the price.
		$this->assertEquals( $price * 2, $this->woocommerce_nyp->get_nyp_prices( $price ) );
	}

	// Unmodified cart item should be returned if `is_nyp` returns false.
	public function test_add_initial_currency_returns_unmodified_cart_item_is_nyp_false() {
		// Arrange: Set up the cart item, set is_nyp to return false.
		$cart_item = [
			'nyp' => 'test',
		];
		$this->set_is_nyp( false );

		// Assert: Confirm the cart_item has been returned unmodified.
		$this->assertSame( $cart_item, $this->woocommerce_nyp->add_initial_currency( $cart_item, 42, null ) );
	}

	// Unmodified cart item should be returned if `nyp` is not in the cart item.
	public function test_add_initial_currency_returns_unmodified_cart_item_if_nyp_not_in_cart_item() {
		// Arrange: Set up the cart item, set is_nyp to return true.
		$cart_item = [];
		$this->set_is_nyp( true );

		// Assert: Confirm the cart_item has been returned unmodified.
		$this->assertSame( $cart_item, $this->woocommerce_nyp->add_initial_currency( $cart_item, 42, null ) );
	}

	// Check to make sure the proper elements are added to the cart_item array.
	public function test_add_initial_currency_returns_modified_cart_item() {
		// Arrange: Set up the currency used for the test.
		$currency = new Currency( $this->localization_service, 'EUR', 2.0 );

		// Arrange: Set up the cart_item and expected cart_item, set is_nyp to return true.
		$nyp_value          = 12.34;
		$cart_item          = [
			'nyp' => $nyp_value,
		];
		$expected_cart_item = [
			'nyp'          => $nyp_value,
			'nyp_currency' => $currency->get_code(),
			'nyp_original' => $nyp_value,
		];
		$this->set_is_nyp( true );

		// Arrange: Set up the get_selected_currency method mock.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $currency );

		// Assert: Check that the expected cart_item is returned.
		$this->assertSame( $expected_cart_item, $this->woocommerce_nyp->add_initial_currency( $cart_item, 42, null ) );
	}

	// Check to see that an unmodified cart item is returned if checks do not return true.
	public function test_convert_cart_currency_returns_unmodified_cart_item() {
		// Arrange: Set up the cart_item.
		$cart_item = [];
		// Assert: Confirm the cart_item is returned unmodified.
		$this->assertSame( $cart_item, $this->woocommerce_nyp->convert_cart_currency( $cart_item, null ) );

		// Arrange: Set up the cart_item.
		$cart_item = [
			'nyp_original' => 12.34,
		];
		// Assert: Confirm the cart_item is returned unmodified.
		$this->assertSame( $cart_item, $this->woocommerce_nyp->convert_cart_currency( $cart_item, null ) );

		// Arrange: Set up the cart_item.
		$cart_item = [
			'nyp_currency' => 'EUR',
		];
		// Assert: Confirm the cart_item is returned unmodified.
		$this->assertSame( $cart_item, $this->woocommerce_nyp->convert_cart_currency( $cart_item, null ) );
	}

	// If the selected currency matches the currency of the item, then it should just return the item.
	public function test_convert_cart_currency_returns_cart_item_with_original_value() {
		// Arrange: Set up the currency used for the test.
		$currency = new Currency( $this->localization_service, 'EUR', 2.0 );

		// Arrange: Set up the cart_item.
		$nyp_value = 12.34;
		$cart_item = [
			'nyp'          => $nyp_value * 2,
			'nyp_currency' => $currency->get_code(),
			'nyp_original' => $nyp_value,
			'data'         => WC_Helper_Product::create_simple_product(),
		];

		// Arrange: Set up the get_selected_currency method mock.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $currency );

		// Act: Attempt to convert the cart item amount.
		$cart_item = $this->woocommerce_nyp->convert_cart_currency( $cart_item, null );

		// Assert: Confirm the cart item currency meta matches the selected currency.
		$this->assertSame( $cart_item['data']->get_meta( WooCommerceNameYourPrice::NYP_CURRENCY ), $currency->get_code() );

		// Assert: Confirm the cart value is unmodified.
		$this->assertEquals( $nyp_value, $cart_item['nyp'] );
	}

	// Convert the amount of the item to the selected currency.
	public function test_convert_cart_currency_returns_cart_item_with_converted_value() {
		// Arrange: Set up the currencies used for the test.
		$item_currency     = new Currency( $this->localization_service, 'EUR', 2.0 );
		$selected_currency = new Currency( $this->localization_service, 'GBP', 0.5 );

		// Arrange: Set up the cart_item.
		$nyp_value = 12.34;
		$cart_item = [
			'nyp'          => $nyp_value * 2,
			'nyp_currency' => $item_currency->get_code(),
			'nyp_original' => $nyp_value,
			'data'         => WC_Helper_Product::create_simple_product(),
		];

		// Arrange: Calculated the expected_value.
		$expected_value = ( $nyp_value / $item_currency->get_rate() ) * $selected_currency->get_rate();

		// Arrange: Set up the mock_multi_currency method mocks.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );

		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_raw_conversion' )
			->with( $nyp_value, $selected_currency->get_code(), $item_currency->get_code() )
			->willReturn( $expected_value );

		// Act: Attempt to convert the cart item amount.
		$cart_item = $this->woocommerce_nyp->convert_cart_currency( $cart_item, null );

		// Assert: Confirm the cart_item nyp_currency value is unmodified.
		$this->assertSame( $cart_item['data']->get_meta( WooCommerceNameYourPrice::NYP_CURRENCY ), $item_currency->get_code() );

		// Assert: Confirm the cart_item value matches the expected value.
		$this->assertEquals( $expected_value, $cart_item['nyp'] );
	}

	// Convert the amount of the item into the default (selected) currency.
	public function test_convert_cart_currency_returns_cart_item_with_converted_value_with_default_currency() {
		// Arrange: Set up the currencies used for the test.
		$item_currency     = new Currency( $this->localization_service, 'EUR', 2.0 );
		$selected_currency = new Currency( $this->localization_service, 'USD', 1 );

		// Arrange: Set up the cart_item.
		$nyp_value = 12.34;
		$cart_item = [
			'nyp'          => $nyp_value * 2,
			'nyp_currency' => $item_currency->get_code(),
			'nyp_original' => $nyp_value,
			'data'         => WC_Helper_Product::create_simple_product(),
		];

		// Arrange: Calculated the expected_value.
		$expected_value = ( $nyp_value / $item_currency->get_rate() ) * $selected_currency->get_rate();

		// Arrange: Set up the mock_multi_currency method mocks.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );

		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_raw_conversion' )
			->with( $nyp_value, $selected_currency->get_code(), $item_currency->get_code() )
			->willReturn( $expected_value );

		// Act: Attempt to convert the cart item amount.
		$cart_item = $this->woocommerce_nyp->convert_cart_currency( $cart_item, null );

		// Assert: Confirm the cart_item nyp_currency value is unmodified.
		$this->assertSame( $cart_item['data']->get_meta( WooCommerceNameYourPrice::NYP_CURRENCY ), $item_currency->get_code() );

		// Assert: Confirm the cart_item value matches the expected value.
		$this->assertEquals( $expected_value, $cart_item['nyp'] );
	}

	public function test_maybe_remove_cart_item_removes_item_whose_currency_is_not_enabled() {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_name( 'Donation' );
		$this->set_enabled_and_selected_currencies( [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::JAPANESE_YEN ], Currency_Code::UNITED_STATES_DOLLAR );
		$cart_item = [
			'nyp_currency' => Currency_Code::EURO,
			'nyp_original' => 25.0,
		];

		$remove = $this->woocommerce_nyp->maybe_remove_cart_item( false, 'key', $cart_item, $product );

		$this->assertTrue( $remove );
		$this->assertStringStartsWith( 'Donation was removed from your cart', wc_get_notices( 'notice' )[0]['notice'] );
	}

	/**
	 * @dataProvider provider_maybe_remove_cart_item_keeps_item
	 */
	public function test_maybe_remove_cart_item_keeps_item( $cart_item ) {
		$this->set_enabled_and_selected_currencies( [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::EURO ], Currency_Code::UNITED_STATES_DOLLAR );

		$remove = $this->woocommerce_nyp->maybe_remove_cart_item( false, 'key', $cart_item, WC_Helper_Product::create_simple_product() );

		$this->assertFalse( $remove );
		$this->assertSame( 0, wc_notice_count() );
	}

	public function provider_maybe_remove_cart_item_keeps_item() {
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

	public function test_maybe_remove_cart_item_keeps_item_in_selected_currency_that_is_not_enabled() {
		$selected_currency = new Currency( $this->localization_service, Currency_Code::EURO, 1 );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $selected_currency );
		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn( [] );
		$cart_item = [
			'nyp_currency' => Currency_Code::EURO,
			'nyp_original' => 25.0,
		];

		$this->assertFalse( $this->woocommerce_nyp->maybe_remove_cart_item( false, 'key', $cart_item, WC_Helper_Product::create_simple_product() ) );
	}

	public function test_maybe_remove_cart_item_keeps_an_earlier_removal() {
		$this->set_enabled_and_selected_currencies( [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::EURO ], Currency_Code::UNITED_STATES_DOLLAR );
		$cart_item = [
			'nyp_currency' => Currency_Code::EURO,
			'nyp_original' => 25.0,
		];

		$this->assertTrue( $this->woocommerce_nyp->maybe_remove_cart_item( true, 'key', $cart_item, WC_Helper_Product::create_simple_product() ) );
		$this->assertSame( 0, wc_notice_count() );
	}

	// If the method is passed false it should return false.
	public function test_should_convert_product_price_returns_false_when_passed_false() {
		// Assert: Confirm false is returned if false is passed.
		$this->assertFalse( $this->woocommerce_nyp->should_convert_product_price( false, null ) );
	}

	// If the meta value is already set on the product, the method should return false.
	public function test_should_convert_product_price_returns_false_when_product_is_already_converted() {
		// Arrange: Set up the currency used for the test.
		$selected_currency = new Currency( $this->localization_service, 'EUR', 2.0 );

		// Arrange: Set up the product, and add the meta data to it.
		$product = WC_Helper_Product::create_simple_product();
		$product->update_meta_data( WooCommerceNameYourPrice::NYP_CURRENCY, $selected_currency->get_code() );

		// Arrange: Set up the mock_multi_currency method mock.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );

		// Arrange: Set is_nyp to return false.
		$this->set_is_nyp( false );

		// Assert: Confirm false is returned.
		$this->assertFalse( $this->woocommerce_nyp->should_convert_product_price( true, $product ) );
	}

	// If the product is tagged a a nyp product, false should be returned.
	public function test_should_convert_product_price_returns_false_when_product_is_a_nyp_product() {
		// Arrange: Set up the currency and product used for the test.
		$selected_currency = new Currency( $this->localization_service, 'EUR', 2.0 );
		$product           = WC_Helper_Product::create_simple_product();

		// Arrange: Set up the mock_multi_currency method mock.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );

		// Arrange: Set is_nyp to return true.
		$this->set_is_nyp( true );

		// Assert: Confirm false is returned.
		$this->assertFalse( $this->woocommerce_nyp->should_convert_product_price( true, $product ) );
	}

	// If no tests return true, method should return true.
	public function test_should_convert_product_price_returns_true_when_no_matches() {
		// Arrange: Set up the currency and product used for the test.
		$selected_currency = new Currency( $this->localization_service, 'EUR', 2.0 );
		$product           = WC_Helper_Product::create_simple_product();

		// Arrange: Set up the mock_multi_currency method mock.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );

		// Arrange: Set is_nyp to return false.
		$this->set_is_nyp( false );

		// Assert: Confirm true is returned.
		$this->assertTrue( $this->woocommerce_nyp->should_convert_product_price( true, $product ) );
	}

	public function test_edit_in_cart_args() {
		// Arrange: Set up the currency  used for the test.
		$selected_currency = new Currency( $this->localization_service, 'EUR', 2.0 );

		// Arrange: Set up the mock_multi_currency method mock.
		$this->mock_multi_currency
			->expects( $this->once() )
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );

		// Act: Edit the in cart args.
		$result = $this->woocommerce_nyp->edit_in_cart_args( [], [] );

		// Assert: Confirm that the currency code was added to the arg array.
		$this->assertSame( $selected_currency->get_code(), $result['nyp_currency'] );
	}

	/**
	 * Runs through all the checks in the method returning the initial price until the last one passes all the checks.
	 *
	 * @dataProvider provider_get_initial_price
	 */
	public function test_get_initial_price( $initial_price, $suffix, $request, $get_selected_currency, $get_raw_conversion ) {
		// Arrange: Set the initial expected price and the currencies that may be used.
		$expected_price    = $initial_price;
		$selected_currency = new Currency( $this->localization_service, 'EUR', 2.0 );
		$store_currency    = new Currency( $this->localization_service, 'USD', 1 );
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn(
				[
					'USD' => $store_currency,
					'EUR' => $selected_currency,
				]
			);

		// Arrange: Set expectations for calls to get_selected_currency method.
		if ( $get_selected_currency ) {
			$this->mock_multi_currency
				->expects( $this->once() )
				->method( 'get_selected_currency' )
				->willReturn( $selected_currency );
		} else {
			$this->mock_multi_currency
				->expects( $this->never() )
				->method( 'get_selected_currency' );
		}

		// Arrange: Set expectations for calls to get_raw_conversion method and update expected price.
		if ( $get_raw_conversion ) {
			$expected_price = $initial_price * ( $selected_currency->get_rate() / $store_currency->get_rate() );

			$this->mock_multi_currency
				->expects( $this->once() )
				->method( 'get_raw_conversion' )
				->with( $initial_price, $selected_currency->get_code(), $store_currency->get_code() )
				->willReturn( $expected_price );
		} else {
			$this->mock_multi_currency
				->expects( $this->never() )
				->method( 'get_raw_conversion' );
		}

		// Arrange: Manually set the request prarameters.
		foreach ( $request as $key => $value ) {
			$_REQUEST[ $key ] = $value;
		}

		// Act: Get the initial price.
		$result = $this->woocommerce_nyp->get_initial_price( $initial_price, '', $suffix );

		// Assert: Confirm the initial price is returned.
		$this->assertSame( $expected_price, $result );
	}

	public function provider_get_initial_price() {
		return [
			'Both requests false - return initial_price'  => [
				'initial_price'         => 10.00,
				'suffix'                => '',
				'request'               => [],
				'get_selected_currency' => false,
				'get_raw_conversion'    => false,
			],
			'First request true - return initial_price'   => [
				'initial_price'         => 10.00,
				'suffix'                => '_suffix',
				'request'               => [
					'nyp_raw_suffix' => 'test',
				],
				'get_selected_currency' => false,
				'get_raw_conversion'    => false,
			],
			'Second request true - return initial_price'  => [
				'initial_price'         => 10.00,
				'suffix'                => '_suffix',
				'request'               => [
					'nyp_currency' => 'test',
				],
				'get_selected_currency' => false,
				'get_raw_conversion'    => false,
			],
			'Both requests true - return initial_price'   => [
				'initial_price'         => 10.00,
				'suffix'                => '_suffix',
				'request'               => [
					'nyp_raw_suffix' => 10.00,
					'nyp_currency'   => 'EUR',
				],
				'get_selected_currency' => true,
				'get_raw_conversion'    => false,
			],
			'Both requests true - return converted price' => [
				'initial_price'         => 10.00,
				'suffix'                => '_suffix',
				'request'               => [
					'nyp_raw_suffix' => 10.00,
					'nyp_currency'   => 'USD',
				],
				'get_selected_currency' => true,
				'get_raw_conversion'    => true,
			],
			'Lowercase currency - return converted price' => [
				'initial_price'         => 10.00,
				'suffix'                => '_suffix',
				'request'               => [
					'nyp_raw_suffix' => 10.00,
					'nyp_currency'   => 'usd',
				],
				'get_selected_currency' => true,
				'get_raw_conversion'    => true,
			],
			'Empty currency - return initial_price'       => [
				'initial_price'         => 10.00,
				'suffix'                => '_suffix',
				'request'               => [
					'nyp_raw_suffix' => 10.00,
					'nyp_currency'   => '',
				],
				'get_selected_currency' => true,
				'get_raw_conversion'    => false,
			],
		];
	}

	public function test_get_initial_price_keeps_initial_price_when_requested_currency_is_not_enabled() {
		$selected_currency = new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR, 1 );
		$initial_price     = 10.0;

		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( $selected_currency );
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn( [ 'USD' => $selected_currency ] );
		$this->mock_multi_currency
			->expects( $this->never() )
			->method( 'get_raw_conversion' );

		$_REQUEST['nyp_raw']      = '10';
		$_REQUEST['nyp_currency'] = 'ZZZ';
		try {
			$result = $this->woocommerce_nyp->get_initial_price( $initial_price, '', '' );
		} finally {
			unset( $_REQUEST['nyp_raw'], $_REQUEST['nyp_currency'] );
		}

		$this->assertSame( 10.0, $result );
	}

	public function test_get_initial_price_ignores_a_requested_currency_that_is_not_a_string() {
		$this->mock_multi_currency
			->method( 'get_selected_currency' )
			->willReturn( new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR, 1 ) );
		$this->mock_multi_currency
			->expects( $this->never() )
			->method( 'get_raw_conversion' );

		$_REQUEST['nyp_raw']      = '10';
		$_REQUEST['nyp_currency'] = [ Currency_Code::EURO ];
		try {
			$result = $this->woocommerce_nyp->get_initial_price( 10.0, '', '' );
		} finally {
			unset( $_REQUEST['nyp_raw'], $_REQUEST['nyp_currency'] );
		}

		$this->assertSame( 10.0, $result );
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
			$enabled[ $code ] = new Currency( $this->localization_service, $code, 1 );
		}

		$this->mock_multi_currency->method( 'get_enabled_currencies' )->willReturn( $enabled );
		$this->mock_multi_currency->method( 'get_selected_currency' )->willReturn( $enabled[ $selected_code ] );
	}

	/**
	 * Sets up `is_nyp` to return true or false for a test.
	 */
	private function set_is_nyp( $value ) {
		WC_Name_Your_Price_Helpers::is_nyp( is_bool( $value ) ? $value : false );
	}
}
