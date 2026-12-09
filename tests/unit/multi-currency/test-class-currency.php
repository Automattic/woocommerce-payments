<?php
/**
 * Class WCPay_Multi_Currency_Currency_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\Currency;

/**
 * WCPay\MultiCurrency\Currency unit tests.
 */
class WCPay_Multi_Currency_Currency_Tests extends WCPAY_UnitTestCase {
	const SUPPLIED_TIMESTAMP = 1609459200;

	/**
	 * WC_Payments_Localization_Service.
	 *
	 * @var WC_Payments_Localization_Service
	 */
	private $localization_service;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->localization_service = WC_Payments::get_localization_service();
	}

	public function test_should_include_all_data_when_serialized() {
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
		$json = wp_json_encode( new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR, 1.0, self::SUPPLIED_TIMESTAMP ) );

		$this->assertJsonStringEqualsJsonString(
			'{"code":"USD","rate":1,"name":"United States (US) dollar","id":"usd","is_default":true,"flag":"\ud83c\uddfa\ud83c\uddf8","symbol":"$","symbol_position":"left","is_zero_decimal":false,"last_updated":1609459200}',
			$json
		);

		update_option( 'woocommerce_currency', Currency_Code::SAMOAN_TALA );
		$json = wp_json_encode( new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR, 1.0, self::SUPPLIED_TIMESTAMP ) );

		$this->assertJsonStringEqualsJsonString(
			'{"code":"USD","rate":1,"name":"United States (US) dollar","id":"usd","is_default":false,"flag":"\ud83c\uddfa\ud83c\uddf8","symbol":"$","symbol_position":"left","is_zero_decimal":false,"last_updated":1609459200}',
			$json
		);
	}

	public function test_should_decode_entities_when_serialized() {
		update_option( 'woocommerce_currency', Currency_Code::UNITED_STATES_DOLLAR );
		$json = wp_json_encode( new Currency( $this->localization_service, Currency_Code::SAMOAN_TALA ) );

		$this->assertJsonStringEqualsJsonString(
			'{"code":"WST","rate":1,"name":"Samoan t\u0101l\u0101","id":"wst","is_default":false,"flag":"\ud83c\uddfc\ud83c\uddf8","symbol":"T","symbol_position":"left","is_zero_decimal":false,"last_updated":null}',
			$json
		);

		update_option( 'woocommerce_currency', Currency_Code::SAMOAN_TALA );
		$json = wp_json_encode( new Currency( $this->localization_service, Currency_Code::SAMOAN_TALA ) );

		$this->assertTrue( json_decode( $json, true )['is_default'] );
	}

	public function test_should_decode_quotes_in_currency_data_when_serialized() {
		$currency = $this->getMockBuilder( Currency::class )
			->setConstructorArgs( [ $this->localization_service, 'USD' ] )
			->onlyMethods( [ 'get_name', 'get_symbol' ] )
			->getMock();
		$currency->method( 'get_name' )->willReturn( 'Dollar &#039;single&#039; &quot;double&quot; &amp; cents' );
		$currency->method( 'get_symbol' )->willReturn( '&#039;&quot;&amp;' );

		$data = json_decode( wp_json_encode( $currency ), true );
		$this->assertSame( 'Dollar \'single\' "double" & cents', $data['name'] );
		$this->assertSame( '\'"&', $data['symbol'] );
	}

	public function test_is_zero_decimal_returns_right_value() {
		$decimal_currency      = new Currency( $this->localization_service, 'USD' );
		$zero_decimal_currency = new Currency( $this->localization_service, 'BIF' );

		$this->assertFalse( $decimal_currency->get_is_zero_decimal() );
		$this->assertTrue( $zero_decimal_currency->get_is_zero_decimal() );
	}

	public function test_get_name_returns_currency_code_when_currency_not_in_woocommerce_list() {
		$currency = new Currency( $this->localization_service, 'CUSTOM' );
		$this->assertSame( 'CUSTOM', $currency->get_name() );
	}

	public function test_get_name_returns_currency_name_for_valid_currency() {
		$currency = new Currency( $this->localization_service, Currency_Code::UNITED_STATES_DOLLAR );
		$this->assertSame( 'United States (US) dollar', $currency->get_name() );
	}
}
