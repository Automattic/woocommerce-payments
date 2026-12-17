<?php
/**
 * Class WCPay\Tests\PaymentMethods\Configs\Utils\PaymentMethodUtilsTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\PaymentMethods\Configs\Utils;

use WCPay\Constants\Currency_Code;
use WCPay\PaymentMethods\Configs\Utils\PaymentMethodUtils;
use WCPay\PaymentMethods\Configs\Constants\PaymentMethodCapability;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;
use WCPay\Tests\PaymentMethods\Configs\MockPaymentMethodDefinition;
use WCPay\Tests\PaymentMethods\Configs\SecondMockPaymentMethodDefinition;
use WCPAY_UnitTestCase;
use ReflectionClass;

/**
 * PaymentMethodUtils unit tests.
 */
class PaymentMethodUtilsTest extends WCPAY_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->reset_payment_method_registry();
	}

	/**
	 * Helper method to create a mock payment method definition with given capabilities.
	 *
	 * @param array $capabilities Array of capabilities.
	 * @return string The class name of the created definition.
	 */
	private function create_mock_definition( array $capabilities ): string {
		$definition = new class( $capabilities ) {
			/**
			 * @var array The capabilities (injected) for the mocked payment definition.
			 */
			private static $static_capabilities;

			public function __construct( array $capabilities ) {
				self::$static_capabilities = $capabilities;
			}

			public static function get_capabilities(): array {
				return self::$static_capabilities ?? [];
			}
		};

		return get_class( $definition );
	}

	/**
	 * Test that get_stripe_id() correctly appends '_payments'.
	 */
	public function test_get_stripe_id() {
		$this->assertEquals( 'test_payments', PaymentMethodUtils::get_stripe_id( 'test' ) );
	}

	/**
	 * Test that is_available_for() works correctly with supported currency and country.
	 */
	public function test_is_available_for_with_supported_currency_and_country() {
		$supported_currencies = [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::CANADIAN_DOLLAR ];
		$supported_countries  = [ 'US', 'CA' ];

		// Test with supported currency and country.
		$this->assertTrue(
			PaymentMethodUtils::is_available_for( $supported_currencies, $supported_countries, 'USD', 'US' ),
			'Should be available for USD in US'
		);

		$this->assertTrue(
			PaymentMethodUtils::is_available_for( $supported_currencies, $supported_countries, 'CAD', 'CA' ),
			'Should be available for CAD in CA'
		);
	}

	/**
	 * Test that is_available_for() works correctly with unsupported currency.
	 */
	public function test_is_available_for_with_unsupported_currency() {
		$supported_currencies = [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::CANADIAN_DOLLAR ];
		$supported_countries  = [ 'US', 'CA' ];

		$this->assertFalse(
			PaymentMethodUtils::is_available_for( $supported_currencies, $supported_countries, 'EUR', 'US' ),
			'Should not be available for EUR in US'
		);
	}

	/**
	 * Test that is_available_for() works correctly with unsupported country.
	 */
	public function test_is_available_for_with_unsupported_country() {
		$supported_currencies = [ Currency_Code::UNITED_STATES_DOLLAR, Currency_Code::CANADIAN_DOLLAR ];
		$supported_countries  = [ 'US', 'CA' ];

		$this->assertFalse(
			PaymentMethodUtils::is_available_for( $supported_currencies, $supported_countries, 'USD', 'GB' ),
			'Should not be available for USD in GB'
		);
	}

	/**
	 * Test that is_available_for() works correctly with empty support arrays.
	 */
	public function test_is_available_for_with_empty_support_arrays() {
		// Empty arrays should allow all currencies and countries.
		$this->assertTrue(
			PaymentMethodUtils::is_available_for( [], [], 'USD', 'US' ),
			'Empty arrays should allow all currencies and countries'
		);

		$this->assertTrue(
			PaymentMethodUtils::is_available_for( [], [], 'EUR', 'GB' ),
			'Empty arrays should allow all currencies and countries'
		);
	}

	/**
	 * Data provider for test_is_bnpl.
	 *
	 * @return array
	 */
	public function is_bnpl_provider(): array {
		return [
			'with BNPL capability'    => [
				[ PaymentMethodCapability::BUY_NOW_PAY_LATER ],
				true,
				'Should identify BNPL capability',
			],
			'without BNPL capability' => [
				[ PaymentMethodCapability::TOKENIZATION ],
				false,
				'Should not identify non-BNPL capability as BNPL',
			],
			'with empty capabilities' => [
				[],
				false,
				'Empty capabilities should not be identified as BNPL',
			],
		];
	}

	/**
	 * Test that is_bnpl() correctly identifies BNPL methods.
	 *
	 * @dataProvider is_bnpl_provider
	 *
	 * @param array  $capabilities Array of capabilities.
	 * @param bool   $expected Expected result.
	 * @param string $message Assertion message.
	 */
	public function test_is_bnpl( array $capabilities, bool $expected, string $message ) {
		$definition_class = $this->create_mock_definition( $capabilities );
		$this->assertEquals( $expected, PaymentMethodUtils::is_bnpl( $definition_class ), $message );
	}

	/**
	 * Data provider for test_is_reusable.
	 *
	 * @return array
	 */
	public function is_reusable_provider(): array {
		return [
			'with tokenization capability'    => [
				[ PaymentMethodCapability::TOKENIZATION ],
				true,
				'Should identify tokenizable capability',
			],
			'without tokenization capability' => [
				[ PaymentMethodCapability::BUY_NOW_PAY_LATER ],
				false,
				'Should not identify non-tokenizable capability as reusable',
			],
			'with empty capabilities'         => [
				[],
				false,
				'Empty capabilities should not be identified as reusable',
			],
		];
	}

	/**
	 * Test that is_reusable() identifies tokenizable methods.
	 *
	 * @dataProvider is_reusable_provider
	 *
	 * @param array  $capabilities Array of capabilities.
	 * @param bool   $expected Expected result.
	 * @param string $message Assertion message.
	 */
	public function test_is_reusable( array $capabilities, bool $expected, string $message ) {
		$definition_class = $this->create_mock_definition( $capabilities );
		$this->assertEquals( $expected, PaymentMethodUtils::is_reusable( $definition_class ), $message );
	}

	/**
	 * Data provider for test_accepts_only_domestic_payments.
	 *
	 * @return array
	 */
	public function accepts_only_domestic_payments_provider(): array {
		return [
			'with domestic-only capability'    => [
				[ PaymentMethodCapability::DOMESTIC_TRANSACTIONS_ONLY ],
				true,
				'Should identify domestic-only capability',
			],
			'without domestic-only capability' => [
				[ PaymentMethodCapability::TOKENIZATION ],
				false,
				'Should not identify non-domestic-only capability as domestic-only',
			],
			'with empty capabilities'          => [
				[],
				false,
				'Empty capabilities should not be identified as domestic-only',
			],
		];
	}

	/**
	 * Test that accepts_only_domestic_payments() identifies domestic-only methods.
	 *
	 * @dataProvider accepts_only_domestic_payments_provider
	 *
	 * @param array  $capabilities Array of capabilities.
	 * @param bool   $expected Expected result.
	 * @param string $message Assertion message.
	 */
	public function test_accepts_only_domestic_payments( array $capabilities, bool $expected, string $message ) {
		$definition_class = $this->create_mock_definition( $capabilities );
		$this->assertEquals( $expected, PaymentMethodUtils::accepts_only_domestic_payments( $definition_class ), $message );
	}

	/**
	 * Data provider for test_allows_manual_capture.
	 *
	 * @return array
	 */
	public function allows_manual_capture_provider(): array {
		return [
			'with manual capture capability'    => [
				[ PaymentMethodCapability::CAPTURE_LATER ],
				true,
				'Should identify manual capture capability',
			],
			'without manual capture capability' => [
				[ PaymentMethodCapability::TOKENIZATION ],
				false,
				'Should not identify non-manual-capture capability as supporting manual capture',
			],
			'with empty capabilities'           => [
				[],
				false,
				'Empty capabilities should not be identified as supporting manual capture',
			],
		];
	}

	/**
	 * Test that allows_manual_capture() identifies manual capture support.
	 *
	 * @dataProvider allows_manual_capture_provider
	 *
	 * @param array  $capabilities Array of capabilities.
	 * @param bool   $expected Expected result.
	 * @param string $message Assertion message.
	 */
	public function test_allows_manual_capture( array $capabilities, bool $expected, string $message ) {
		$definition_class = $this->create_mock_definition( $capabilities );
		$this->assertEquals( $expected, PaymentMethodUtils::allows_manual_capture( $definition_class ), $message );
	}

	/**
	 * Data provider for test_is_express_checkout.
	 *
	 * @return array
	 */
	public function is_express_checkout_provider(): array {
		return [
			'with express checkout capability'    => [
				[ PaymentMethodCapability::EXPRESS_CHECKOUT ],
				true,
				'Should identify express checkout capability',
			],
			'without express checkout capability' => [
				[ PaymentMethodCapability::TOKENIZATION ],
				false,
				'Should not identify non-express-checkout capability as express checkout',
			],
			'with empty capabilities'             => [
				[],
				false,
				'Empty capabilities should not be identified as express checkout',
			],
		];
	}

	/**
	 * Test that is_express_checkout() identifies express checkout methods.
	 *
	 * @dataProvider is_express_checkout_provider
	 *
	 * @param array  $capabilities Array of capabilities.
	 * @param bool   $expected Expected result.
	 * @param string $message Assertion message.
	 */
	public function test_is_express_checkout( array $capabilities, bool $expected, string $message ) {
		$definition_class = $this->create_mock_definition( $capabilities );
		$this->assertEquals( $expected, PaymentMethodUtils::is_express_checkout( $definition_class ), $message );
	}

	/**
	 * Test that is_domestic_currency_for_country() works with valid combinations.
	 */
	public function test_is_domestic_currency_for_country_with_valid_combinations() {
		// Test some known valid combinations.
		$this->assertTrue(
			PaymentMethodUtils::is_domestic_currency_for_country( 'USD', 'US' ),
			'USD should be domestic for US'
		);

		$this->assertTrue(
			PaymentMethodUtils::is_domestic_currency_for_country( 'EUR', 'DE' ),
			'EUR should be domestic for DE'
		);

		$this->assertTrue(
			PaymentMethodUtils::is_domestic_currency_for_country( 'GBP', 'GB' ),
			'GBP should be domestic for GB'
		);
	}

	/**
	 * Test that is_domestic_currency_for_country() works with invalid combinations.
	 */
	public function test_is_domestic_currency_for_country_with_invalid_combinations() {
		$this->assertFalse(
			PaymentMethodUtils::is_domestic_currency_for_country( 'EUR', 'US' ),
			'EUR should not be domestic for US'
		);

		$this->assertFalse(
			PaymentMethodUtils::is_domestic_currency_for_country( 'USD', 'GB' ),
			'USD should not be domestic for GB'
		);

		// Test with invalid country code.
		$this->assertFalse(
			PaymentMethodUtils::is_domestic_currency_for_country( 'USD', 'XX' ),
			'Should return false for invalid country code'
		);
	}

	/**
	 * Test that get_stripe_payment_method_type() returns correct values for express checkout definitions.
	 */
	public function test_get_stripe_payment_method_type_for_express_checkout_definitions() {
		$this->assertSame( 'card', \WCPay\PaymentMethods\Configs\Definitions\GooglePayDefinition::get_stripe_payment_method_type() );
		$this->assertSame( 'card', \WCPay\PaymentMethods\Configs\Definitions\ApplePayDefinition::get_stripe_payment_method_type() );
		$this->assertSame( 'amazon_pay', \WCPay\PaymentMethods\Configs\Definitions\AmazonPayDefinition::get_stripe_payment_method_type() );
	}

	/**
	 * Test that get_stripe_payment_method_type() matches get_id() for non-wallet definitions.
	 */
	public function test_get_stripe_payment_method_type_matches_id_for_standard_definitions() {
		$this->assertSame( 'card', \WCPay\PaymentMethods\Configs\Definitions\CardDefinition::get_stripe_payment_method_type() );
		$this->assertSame( 'klarna', \WCPay\PaymentMethods\Configs\Definitions\KlarnaDefinition::get_stripe_payment_method_type() );
		$this->assertSame( 'link', \WCPay\PaymentMethods\Configs\Definitions\LinkDefinition::get_stripe_payment_method_type() );
		$this->assertSame( 'sepa_debit', \WCPay\PaymentMethods\Configs\Definitions\SepaDefinition::get_stripe_payment_method_type() );
		$this->assertSame( 'afterpay_clearpay', \WCPay\PaymentMethods\Configs\Definitions\AfterpayDefinition::get_stripe_payment_method_type() );
	}

	/**
	 * Test that the JSON preserves the available definition fields and order.
	 */
	public function test_get_payment_method_definitions_json_returns_valid_json() {
		$shipped = json_decode( PaymentMethodUtils::get_payment_method_definitions_json(), true );

		$this->assertTrue( $shipped['card']['allows_manual_capture'] );
		$this->assertTrue( $shipped['klarna']['allows_manual_capture'] );
		$this->assertTrue( $shipped['afterpay_clearpay']['allows_pay_later'] );
		$this->assertTrue( $shipped['afterpay_clearpay']['accepts_only_domestic_payment'] );

		$this->set_available_definitions( [ MockPaymentMethodDefinition::class, SecondMockPaymentMethodDefinition::class ] );

		$json = PaymentMethodUtils::get_payment_method_definitions_json();

		$expected = [
			'mock_method'        => [
				'id'                            => 'mock_method',
				'stripe_key'                    => 'mock_method_payments',
				'title'                         => 'Mock Method',
				'description'                   => 'Mock payment method for testing',
				'settings_icon_url'             => 'https://example.com/settings-icon.png',
				'currencies'                    => [ 'USD', 'CAD' ],
				'allows_manual_capture'         => false,
				'allows_pay_later'              => false,
				'accepts_only_domestic_payment' => false,
			],
			'second_mock_method' => [
				'id'                            => 'second_mock_method',
				'stripe_key'                    => 'second_mock_method_payments',
				'title'                         => 'Second Mock Method',
				'description'                   => 'Second mock payment method for testing',
				'settings_icon_url'             => 'https://example.com/settings-icon.png',
				'currencies'                    => [ 'USD', 'EUR' ],
				'allows_manual_capture'         => false,
				'allows_pay_later'              => false,
				'accepts_only_domestic_payment' => false,
			],
		];

		$decoded = json_decode( $json );
		$this->assertInstanceOf( \stdClass::class, $decoded );
		$this->assertSame( array_keys( $expected ), array_keys( get_object_vars( $decoded ) ) );

		foreach ( $expected as $id => $fields ) {
			$actual = get_object_vars( $decoded->$id );
			ksort( $fields );
			ksort( $actual );
			$this->assertSame( $fields, $actual );
		}
	}

	/**
	 * Test that a registry with no available definitions encodes as an empty JSON array.
	 */
	public function test_get_payment_method_definitions_json_empty_registry() {
		$this->set_available_definitions( [] );

		$this->assertSame( [], json_decode( PaymentMethodUtils::get_payment_method_definitions_json() ) );
	}

	/**
	 * Isolate the serializer from the shipped catalog.
	 *
	 * @param array $definitions Definitions to serialize.
	 */
	private function set_available_definitions( array $definitions ): void {
		$property = ( new ReflectionClass( PaymentMethodDefinitionRegistry::class ) )->getProperty( 'available_definitions' );
		$property->setAccessible( true );
		$property->setValue( PaymentMethodDefinitionRegistry::instance(), $definitions );
	}
}
