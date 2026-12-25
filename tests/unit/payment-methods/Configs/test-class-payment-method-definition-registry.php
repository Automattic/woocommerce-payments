<?php
/**
 * Class WCPay\Tests\PaymentMethods\Configs\PaymentMethodDefinitionRegistryTest
 *
 * @package WooCommerce\Payments\Tests
 */

namespace WCPay\Tests\PaymentMethods\Configs;

use WCPay\Constants\Currency_Code;
use WCPay\PaymentMethods\Configs\Definitions;
use WCPay\PaymentMethods\Configs\Registry\PaymentMethodDefinitionRegistry;
use WCPay\PaymentMethods\Configs\Interfaces\PaymentMethodDefinitionInterface;
use WCPAY_UnitTestCase;
use WC_Payments_Features;

/**
 * PaymentMethodDefinitionRegistry unit tests.
 */
class PaymentMethodDefinitionRegistryTest extends WCPAY_UnitTestCase {

	public function set_up() {
		parent::set_up();
		$this->reset_payment_method_registry();
	}

	public function test_instance_is_shared() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		$this->assertSame( $registry, PaymentMethodDefinitionRegistry::instance() );
	}

	/**
	 * Test that valid payment method definitions can be registered.
	 */
	public function test_valid_payment_method_registration() {
		$registry = PaymentMethodDefinitionRegistry::instance();
		$registry->register_payment_method( MockPaymentMethodDefinition::class );

		$methods = $registry->get_all_payment_method_definitions();
		$this->assertArrayHasKey( 'mock_method', $methods );
		$this->assertEquals( MockPaymentMethodDefinition::class, $methods['mock_method'] );
	}

	/**
	 * Test that a non-existent payment method class throws an exception.
	 */
	public function test_invalid_payment_method_registration() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Payment method definition class "NonExistentClass" does not exist.' );
		$registry->register_payment_method( 'NonExistentClass' );
	}

	/**
	 * Test that a class that doesn't implement the definition interface throws an exception.
	 */
	public function test_payment_method_registration_without_interface() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Payment method definition class "' . InvalidMockPaymentMethod::class . '" must implement ' . PaymentMethodDefinitionInterface::class );
		$registry->register_payment_method( InvalidMockPaymentMethod::class );
	}

	/**
	 * Test that the same payment method cannot be registered twice.
	 */
	public function test_duplicate_payment_method_registration() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		// Register the payment method first time.
		$registry->register_payment_method( MockPaymentMethodDefinition::class );

		// Attempt to register the same payment method again.
		$registry->register_payment_method( MockPaymentMethodDefinition::class );

		// Verify that the payment method is only registered once.
		$methods = $registry->get_all_payment_method_definitions();
		$count   = array_filter(
			$methods,
			function ( $method ) {
				return MockPaymentMethodDefinition::class === $method;
			}
		);
		$this->assertCount( 1, $count );
	}

	/**
	 * Test that get_all_payment_method_definitions() returns the correct list.
	 */
	public function test_get_all_payment_method_definitions() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		// Register multiple payment methods.
		$registry->register_payment_method( MockPaymentMethodDefinition::class );
		$registry->register_payment_method( SecondMockPaymentMethodDefinition::class );

		// Get all registered methods.
		$methods = $registry->get_all_payment_method_definitions();

		// Verify that both methods are in the list.
		$this->assertCount( 2, $methods );
		$this->assertArrayHasKey( 'mock_method', $methods );
		$this->assertArrayHasKey( 'second_mock_method', $methods );
		$this->assertEquals( MockPaymentMethodDefinition::class, $methods['mock_method'] );
		$this->assertEquals( SecondMockPaymentMethodDefinition::class, $methods['second_mock_method'] );
	}

	/**
	 * Test that an empty registry returns an empty array.
	 */
	public function test_empty_registry_returns_empty_array() {
		$registry = PaymentMethodDefinitionRegistry::instance();
		$methods  = $registry->get_all_payment_method_definitions();

		$this->assertIsArray( $methods );
		$this->assertEmpty( $methods );
	}

	public function test_init_registers_all_available_definitions() {
		update_option( WC_Payments_Features::AMAZON_PAY_FLAG_NAME, '0' );
		$registry = PaymentMethodDefinitionRegistry::instance();
		$registry->register_payment_method( MockPaymentMethodDefinition::class );
		$expected = [ 'mock_method' => MockPaymentMethodDefinition::class ];
		$this->assertSame( $expected, $registry->get_all_payment_method_definitions() );

		$available = $registry->get_available_definitions();
		$this->assertNotEmpty( $available );
		foreach ( $available as $definition ) {
			$expected[ $definition::get_id() ] = $definition;
		}

		$registry->init();

		$registered = $registry->get_all_payment_method_definitions();
		ksort( $expected );
		ksort( $registered );
		$this->assertSame( $expected, $registered );
	}

	public function test_available_definitions_match_expected_list() {
		$definitions = PaymentMethodDefinitionRegistry::instance()->get_available_definitions();
		$catalog     = [];
		foreach ( $definitions as $definition ) {
			$this->assertTrue( is_subclass_of( $definition, PaymentMethodDefinitionInterface::class ), "$definition must implement the payment method definition interface." );
			$catalog[ $definition::get_id() ] = $definition;
		}

		$this->assertCount( count( $definitions ), $catalog, 'Each available definition needs its own payment method ID.' );
		ksort( $catalog );
		$this->assertSame(
			[
				'affirm'            => Definitions\AffirmDefinition::class,
				'afterpay_clearpay' => Definitions\AfterpayDefinition::class,
				'alipay'            => Definitions\AlipayDefinition::class,
				'apple_pay'         => Definitions\ApplePayDefinition::class,
				'au_becs_debit'     => Definitions\BecsDefinition::class,
				'bancontact'        => Definitions\BancontactDefinition::class,
				'card'              => Definitions\CardDefinition::class,
				'eps'               => Definitions\EpsDefinition::class,
				'google_pay'        => Definitions\GooglePayDefinition::class,
				'grabpay'           => Definitions\GrabPayDefinition::class,
				'ideal'             => Definitions\IdealDefinition::class,
				'klarna'            => Definitions\KlarnaDefinition::class,
				'link'              => Definitions\LinkDefinition::class,
				'multibanco'        => Definitions\MultibancoDefinition::class,
				'p24'               => Definitions\P24Definition::class,
				'sepa_debit'        => Definitions\SepaDefinition::class,
				'wechat_pay'        => Definitions\WechatPayDefinition::class,
			],
			$catalog
		);
	}

	/**
	 * Test that get_available_payment_method_definitions() filters by currency and country.
	 */
	public function test_get_available_payment_method_definitions_filters_correctly() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		// Register our test payment methods.
		$registry->register_payment_method( MockPaymentMethodDefinition::class );
		$registry->register_payment_method( SecondMockPaymentMethodDefinition::class );

		// Test filtering by currency.
		$methods = $registry->get_available_payment_method_definitions( 'US', Currency_Code::UNITED_STATES_DOLLAR );
		$this->assertCount( 2, $methods, 'Both methods should be available for USD in US.' );
		$this->assertArrayHasKey( 'mock_method', $methods );
		$this->assertArrayHasKey( 'second_mock_method', $methods );

		// Test filtering by unsupported currency.
		$methods = $registry->get_available_payment_method_definitions( 'US', Currency_Code::EURO );
		$this->assertCount( 1, $methods, 'Only one method should support EUR.' );
		$this->assertArrayHasKey( 'second_mock_method', $methods );
		$this->assertArrayNotHasKey( 'mock_method', $methods );

		// Test filtering by country.
		$methods = $registry->get_available_payment_method_definitions( 'CA', Currency_Code::UNITED_STATES_DOLLAR );
		$this->assertCount( 1, $methods, 'Only one method should be available in Canada.' );
		$this->assertArrayHasKey( 'mock_method', $methods );
		$this->assertArrayNotHasKey( 'second_mock_method', $methods );
	}

	/**
	 * Test that get_available_payment_method_definitions() returns empty array when no methods match.
	 */
	public function test_get_available_payment_method_definitions_empty_when_no_matches() {
		$registry = PaymentMethodDefinitionRegistry::instance();

		// Register our test payment methods.
		$registry->register_payment_method( MockPaymentMethodDefinition::class );
		$registry->register_payment_method( SecondMockPaymentMethodDefinition::class );

		// Test with unsupported currency and country combination.
		$methods = $registry->get_available_payment_method_definitions( 'GB', Currency_Code::EURO );
		$this->assertIsArray( $methods );
		$this->assertEmpty( $methods );
	}
}
