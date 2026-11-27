<?php
/**
 * Class WC_Payments_Features_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Database_Cache;

/**
 * WC_Payments_Features unit tests.
 */
class WC_Payments_Features_Test extends WCPAY_UnitTestCase {

	/**
	 * @var Database_Cache|MockObject
	 */
	protected $mock_cache;

	/**
	 * Mock WC_Payments_Account.
	 *
	 * @var WC_Payments_Account|MockObject
	 */
	private $mock_wcpay_account;

	const FLAG_OPTION_NAME_TO_FRONTEND_KEY_MAPPING = [
		'_wcpay_feature_customer_multi_currency' => 'multiCurrency',
	];

	public function set_up() {
		parent::set_up();
		$this->preserve_gateway_settings( WC_Payments::get_gateway() );

		// Mock the main class's cache service.
		$this->_cache     = WC_Payments::get_database_cache();
		$this->mock_cache = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );

		// Mock the WCPay Account class to make sure the account is not restricted by default.
		$this->mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_wcpay_account
			->method( 'is_account_rejected' )
			->willReturn( false );
		$this->mock_wcpay_account
			->method( 'is_account_under_review' )
			->willReturn( false );

		WC_Payments::set_account_service( $this->mock_wcpay_account );
	}

	public function tear_down() {
		$reflection   = new ReflectionClass( WC_Payments_Features::class );
		$constants    = $reflection->getConstants();
		$option_array = array_filter(
			$constants,
			function ( $value ) {
				return is_string( $value ) && strpos( $value, '_wcpay_feature_' ) === 0;
			}
		);

		$this->clear_feature_flag_options( $option_array );
		$this->clear_feature_flag_options( array_keys( self::FLAG_OPTION_NAME_TO_FRONTEND_KEY_MAPPING ) );

		// Restore the cache service in the main class.
		WC_Payments::set_database_cache( $this->_cache );

		parent::tear_down();
	}

	/**
	 * @dataProvider enabled_flags_provider
	 */
	public function test_it_returns_expected_to_array_result( array $enabled_flags ) {
		$this->setup_enabled_flags( $enabled_flags );

		// Explicitly disable flags that default to ON so they don't appear
		// in to_array() output unless included in $enabled_flags above.
		$this->set_feature_flag_option( WC_Payments_Features::DISPUTE_ADDITIONAL_EVIDENCE_TYPES, '0' );
		$this->set_feature_flag_option( WC_Payments_Features::DISPUTE_OUTCOME_VIEW, '0' );
		$this->set_feature_flag_option( WC_Payments_Features::DISPUTE_READINESS_OVERVIEW, '0' );

		$expected = [];
		foreach ( $enabled_flags as $flag ) {
			$frontend_key              = self::FLAG_OPTION_NAME_TO_FRONTEND_KEY_MAPPING[ $flag ];
			$expected[ $frontend_key ] = true;
		}

		$this->assertEquals( $expected, WC_Payments_Features::to_array() );
	}

	public function enabled_flags_provider() {
		return [
			'no flags'  => [ [] ],
			'all flags' => [ array_keys( self::FLAG_OPTION_NAME_TO_FRONTEND_KEY_MAPPING ) ],
		];
	}

	public function test_customer_multi_currency_is_enabled_by_default() {
		$this->assertTrue( WC_Payments_Features::is_customer_multi_currency_enabled() );
	}

	public function test_customer_multi_currency_can_be_disabled() {
		$this->set_feature_flag_option( '_wcpay_feature_customer_multi_currency', '0' );
		$this->assertFalse( WC_Payments_Features::is_customer_multi_currency_enabled() );
	}

	public function test_is_mc_cache_optimized_enabled_by_default() {
		$this->assertTrue( WC_Payments_Features::is_mc_cache_optimized_enabled() );
	}

	public function test_is_mc_cache_optimized_can_be_disabled() {
		$this->set_feature_flag_option( WC_Payments_Features::MC_CACHE_OPTIMIZED_FLAG_NAME, '0' );
		$this->assertFalse( WC_Payments_Features::is_mc_cache_optimized_enabled() );
	}

	public function test_is_dispute_additional_evidence_types_enabled_by_default() {
		$this->assertTrue( WC_Payments_Features::is_dispute_additional_evidence_types_enabled() );
	}

	public function test_is_dispute_additional_evidence_types_can_be_disabled() {
		$this->set_feature_flag_option( WC_Payments_Features::DISPUTE_ADDITIONAL_EVIDENCE_TYPES, '0' );
		$this->assertFalse( WC_Payments_Features::is_dispute_additional_evidence_types_enabled() );
	}

	public function test_is_dispute_outcome_view_enabled_by_default() {
		$this->assertTrue( WC_Payments_Features::is_dispute_outcome_view_enabled() );
	}

	public function test_is_dispute_outcome_view_can_be_disabled() {
		$this->set_feature_flag_option( WC_Payments_Features::DISPUTE_OUTCOME_VIEW, '0' );
		$this->assertFalse( WC_Payments_Features::is_dispute_outcome_view_enabled() );
	}

	public function test_is_stripe_js_dahlia_disabled_by_default() {
		$this->assertFalse( WC_Payments_Features::is_stripe_js_dahlia_enabled() );
	}

	public function test_is_stripe_js_dahlia_can_be_enabled() {
		$this->set_feature_flag_option( WC_Payments_Features::STRIPE_JS_DAHLIA_FLAG_NAME, '1' );
		$this->assertTrue( WC_Payments_Features::is_stripe_js_dahlia_enabled() );
	}

	public function test_is_woopay_eligible_returns_true() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->assertTrue( WC_Payments_Features::is_woopay_eligible() );
	}

	public function test_is_woopay_eligible_returns_false() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => false ] );
		$this->assertFalse( WC_Payments_Features::is_woopay_eligible() );
	}

	public function test_is_woopay_eligible_when_account_is_suspended_returns_false() {
		$mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$mock_wcpay_account
			->method( 'is_account_under_review' )
			->willReturn( true );

		WC_Payments::set_account_service( $mock_wcpay_account );

		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );

		$this->assertFalse( WC_Payments_Features::is_woopay_eligible() );
	}

	public function test_is_woopay_eligible_when_account_is_rejected_returns_false() {
		$mock_wcpay_account = $this->createMock( WC_Payments_Account::class );
		$mock_wcpay_account
			->method( 'is_account_rejected' )
			->willReturn( true );

		WC_Payments::set_account_service( $mock_wcpay_account );

		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );

		$this->assertFalse( WC_Payments_Features::is_woopay_eligible() );
	}

	public function test_is_documents_section_enabled_returns_true_when_flag_is_true() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'is_documents_enabled' => true ] );
		$this->assertTrue( WC_Payments_Features::is_documents_section_enabled() );
		$this->assertTrue( WC_Payments_Features::to_array()['documents'] );
	}

	public function test_is_documents_section_enabled_returns_false_when_flag_is_false() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'is_documents_enabled' => false ] );
		$this->assertFalse( WC_Payments_Features::is_documents_section_enabled() );
		$this->assertArrayNotHasKey( 'documents', WC_Payments_Features::to_array() );
	}

	public function test_is_documents_section_enabled_returns_false_when_flag_is_not_set() {
		$this->mock_cache->method( 'get' )->willReturn( [] );
		$this->assertFalse( WC_Payments_Features::is_documents_section_enabled() );
		$this->assertArrayNotHasKey( 'documents', WC_Payments_Features::to_array() );
	}

	public function test_is_documents_section_enabled_returns_false_when_cache_is_not_set() {
		$this->mock_cache->method( 'get' )->willReturn( null );
		$this->assertFalse( WC_Payments_Features::is_documents_section_enabled() );
		$this->assertArrayNotHasKey( 'documents', WC_Payments_Features::to_array() );
	}

	public function test_are_payments_enabled_returns_true_when_payments_enabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'payments_enabled' => true ] );
		$this->assertTrue( WC_Payments_Features::are_payments_enabled() );
	}

	public function test_are_payments_enabled_returns_false_when_payments_disabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'payments_enabled' => false ] );
		$this->assertFalse( WC_Payments_Features::are_payments_enabled() );
	}

	public function test_are_payments_enabled_returns_false_when_cache_is_not_set() {
		$this->mock_cache->method( 'get' )->willReturn( null );
		$this->assertFalse( WC_Payments_Features::are_payments_enabled() );
	}

	public function test_are_payments_enabled_returns_false_when_flag_not_set() {
		$this->mock_cache->method( 'get' )->willReturn( [] );
		$this->assertFalse( WC_Payments_Features::are_payments_enabled() );
	}

	public function test_is_woopay_enabled_returns_true() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->assertTrue( WC_Payments_Features::is_woopay_enabled() );
	}

	public function test_is_woopay_enabled_returns_false_when_express_checkout_flag_is_false() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '0' );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->assertFalse( WC_Payments_Features::is_woopay_enabled() );
	}

	public function test_is_woopay_enabled_returns_false_when_platform_checkout_flag_is_false() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'no' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->assertFalse( WC_Payments_Features::is_woopay_enabled() );
	}

	public function test_is_woopay_enabled_returns_false_when_ineligible() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'yes' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => false ] );
		$this->assertFalse( WC_Payments_Features::is_woopay_enabled() );
	}

	public function test_is_woopay_express_checkout_enabled_returns_true() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->assertTrue( WC_Payments_Features::is_woopay_express_checkout_enabled() );
	}

	public function test_is_woopay_express_checkout_enabled_returns_false_when_flag_is_false() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '0' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => true ] );
		$this->assertFalse( WC_Payments_Features::is_woopay_express_checkout_enabled() );
	}

	public function test_is_woopay_express_checkout_enabled_returns_false_when_woopay_eligible_is_false() {
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => false ] );
		$this->assertFalse( WC_Payments_Features::is_woopay_express_checkout_enabled() );
	}

	public function test_is_woopay_direct_checkout_enabled_returns_true_when_woopayments_gateway_enabled() {
		WC_Payments::get_gateway()->settings['platform_checkout'] = 'yes';
		update_option( 'woocommerce_woocommerce_payments_settings', [ 'enabled' => 'yes' ] );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_DIRECT_CHECKOUT_FLAG_NAME, '1' );
		$this->mock_cache->method( 'get' )->willReturn(
			[
				'platform_checkout_eligible'        => true,
				'platform_direct_checkout_eligible' => true,
			]
		);
		$this->assertTrue( WC_Payments_Features::is_woopay_direct_checkout_enabled() );
	}

	public function test_is_woopay_direct_checkout_enabled_returns_false_when_woopayments_gateway_disabled() {
		WC_Payments::get_gateway()->settings['platform_checkout'] = 'yes';
		update_option( 'woocommerce_woocommerce_payments_settings', [ 'enabled' => 'no' ] );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_DIRECT_CHECKOUT_FLAG_NAME, '1' );
		$this->mock_cache->method( 'get' )->willReturn(
			[
				'platform_checkout_eligible'        => true,
				'platform_direct_checkout_eligible' => true,
			]
		);
		$this->assertFalse( WC_Payments_Features::is_woopay_direct_checkout_enabled() );
	}

	public function test_is_woopay_direct_checkout_enabled_returns_false_when_flag_is_false() {
		WC_Payments::get_gateway()->settings['platform_checkout'] = 'yes';
		update_option( 'woocommerce_woocommerce_payments_settings', [ 'enabled' => 'yes' ] );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_DIRECT_CHECKOUT_FLAG_NAME, '0' );
		$this->mock_cache->method( 'get' )->willReturn(
			[
				'platform_checkout_eligible'        => true,
				'platform_direct_checkout_eligible' => true,
			]
		);
		$this->assertFalse( WC_Payments_Features::is_woopay_direct_checkout_enabled() );
	}

	public function test_is_woopay_direct_checkout_enabled_returns_false_when_woopay_eligible_is_false() {
		WC_Payments::get_gateway()->settings['platform_checkout'] = 'yes';
		update_option( 'woocommerce_woocommerce_payments_settings', [ 'enabled' => 'yes' ] );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_DIRECT_CHECKOUT_FLAG_NAME, '1' );
		$this->mock_cache->method( 'get' )->willReturn(
			[
				'platform_checkout_eligible'        => false,
				'platform_direct_checkout_eligible' => true,
			]
		);
		$this->assertFalse( WC_Payments_Features::is_woopay_direct_checkout_enabled() );
	}

	public function test_is_woopay_direct_checkout_enabled_returns_true_when_first_party_auth_is_disabled() {
		WC_Payments::get_gateway()->settings['platform_checkout'] = 'yes';
		update_option( 'woocommerce_woocommerce_payments_settings', [ 'enabled' => 'yes' ] );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_EXPRESS_CHECKOUT_FLAG_NAME, '1' );
		$this->set_feature_flag_option( WC_Payments_Features::WOOPAY_DIRECT_CHECKOUT_FLAG_NAME, '1' );
		$this->mock_cache->method( 'get' )->willReturn(
			[
				'platform_checkout_eligible'        => true,
				'platform_direct_checkout_eligible' => true,
			]
		);
		$this->assertTrue( WC_Payments_Features::is_woopay_direct_checkout_enabled() );
	}

	public function test_is_wcpay_frt_review_feature_active_returns_true() {
		$this->set_feature_flag_option( 'wcpay_frt_review_feature_active', '1' );
		$this->assertTrue( WC_Payments_Features::is_frt_review_feature_active() );
		$this->clear_feature_flag_options( [ 'wcpay_frt_review_feature_active' ] );
	}

	public function test_is_frt_review_feature_active_returns_false_when_flag_is_not_set() {
		$this->assertFalse( WC_Payments_Features::is_frt_review_feature_active() );
	}

	public function test_is_reports_area_enabled_returns_true_when_server_enables_it() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'reports_area_enabled' => true ] );

		$this->assertTrue( WC_Payments_Features::is_reports_area_enabled() );
	}

	public function test_is_reports_area_enabled_returns_false_when_server_disables_it_despite_local_flag() {
		// The per-account kill switch must beat the merchant's own opt-in.
		$this->mock_cache->method( 'get' )->willReturn( [ 'reports_area_enabled' => false ] );
		$this->set_feature_flag_option( WC_Payments_Features::REPORTS_AREA_FLAG_NAME, '1' );

		$this->assertFalse( WC_Payments_Features::is_reports_area_enabled() );

		$this->clear_feature_flag_options( [ WC_Payments_Features::REPORTS_AREA_FLAG_NAME ] );
	}

	public function test_is_reports_area_enabled_falls_back_to_local_flag_when_server_has_no_opinion() {
		// Server sends null - the documented snippet / WP CLI opt-in must still work.
		$this->mock_cache->method( 'get' )->willReturn( [ 'reports_area_enabled' => null ] );
		$this->set_feature_flag_option( WC_Payments_Features::REPORTS_AREA_FLAG_NAME, '1' );

		$this->assertTrue( WC_Payments_Features::is_reports_area_enabled() );

		$this->clear_feature_flag_options( [ WC_Payments_Features::REPORTS_AREA_FLAG_NAME ] );
	}

	public function test_is_reports_area_enabled_falls_back_to_local_flag_when_key_is_missing() {
		// Older server / account payload without the key - behaves exactly as it does today.
		$this->mock_cache->method( 'get' )->willReturn( [] );
		$this->set_feature_flag_option( WC_Payments_Features::REPORTS_AREA_FLAG_NAME, '1' );

		$this->assertTrue( WC_Payments_Features::is_reports_area_enabled() );

		$this->clear_feature_flag_options( [ WC_Payments_Features::REPORTS_AREA_FLAG_NAME ] );
	}

	public function test_is_reports_area_enabled_returns_false_by_default() {
		$this->mock_cache->method( 'get' )->willReturn( [] );

		$this->assertFalse( WC_Payments_Features::is_reports_area_enabled() );
	}

	public function test_is_reports_area_enabled_returns_false_when_account_cache_is_not_set() {
		$this->mock_cache->method( 'get' )->willReturn( null );

		$this->assertFalse( WC_Payments_Features::is_reports_area_enabled() );
	}

	private function setup_enabled_flags( array $enabled_flags ) {
		foreach ( array_keys( self::FLAG_OPTION_NAME_TO_FRONTEND_KEY_MAPPING ) as $flag ) {
			add_filter(
				'pre_option_' . $flag,
				function () use ( $flag, $enabled_flags ) {
					return in_array( $flag, $enabled_flags, true ) ? '1' : '0';
				}
			);
		}
	}

	private function set_feature_flag_option( string $option, string $value ) {
		add_filter(
			'pre_option_' . $option,
			function () use ( $value ) {
				return $value;
			}
		);
	}

	private function clear_feature_flag_options( array $option_array ) {
		foreach ( $option_array as $option ) {
			remove_all_filters( 'pre_option_' . $option );
		}
	}

	public function test_is_dynamic_checkout_place_order_button_enabled_returns_true_when_enabled_in_dev_mode() {
		$this->set_feature_flag_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '1' );
		// Dev mode bypasses WC version requirements.
		WC_Payments::mode()->dev();

		$this->assertTrue( WC_Payments_Features::is_dynamic_checkout_place_order_button_enabled() );

		WC_Payments::mode()->live();
		$this->clear_feature_flag_options( [ WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME ] );
	}

	public function test_is_dynamic_checkout_place_order_button_enabled_returns_false_when_option_disabled() {
		$this->set_feature_flag_option( WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME, '0' );

		$this->assertFalse( WC_Payments_Features::is_dynamic_checkout_place_order_button_enabled() );

		$this->clear_feature_flag_options( [ WC_Payments_Features::WCPAY_DYNAMIC_CHECKOUT_PLACE_ORDER_BUTTON_FLAG_NAME ] );
	}

	public function test_is_dynamic_checkout_place_order_button_enabled_returns_false_by_default() {
		// Don't set any option, should default to false.
		$this->assertFalse( WC_Payments_Features::is_dynamic_checkout_place_order_button_enabled() );
	}

	public function test_is_dynamic_checkout_place_order_button_enabled_returns_false_in_dev_mode_without_flag() {
		// Dev mode without the flag enabled should still return false.
		WC_Payments::mode()->dev();

		$this->assertFalse( WC_Payments_Features::is_dynamic_checkout_place_order_button_enabled() );

		WC_Payments::mode()->live();
	}

	public function test_is_ece_confirmation_tokens_enabled_returns_true_when_enabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => false ] );
		$this->assertTrue( WC_Payments_Features::is_ece_confirmation_tokens_enabled() );
	}

	public function test_is_ece_confirmation_tokens_enabled_returns_false_when_disabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => true ] );
		$this->assertFalse( WC_Payments_Features::is_ece_confirmation_tokens_enabled() );
	}

	public function test_is_ece_confirmation_tokens_enabled_returns_true_when_field_missing() {
		$this->mock_cache->method( 'get' )->willReturn( [] );
		$this->assertTrue( WC_Payments_Features::is_ece_confirmation_tokens_enabled() );
	}

	public function test_is_ece_confirmation_tokens_enabled_returns_false_when_cache_not_set() {
		$this->mock_cache->method( 'get' )->willReturn( null );
		$this->assertFalse( WC_Payments_Features::is_ece_confirmation_tokens_enabled() );
	}

	public function test_is_amazon_pay_enabled_returns_false_when_disabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => false ] );
		$this->set_feature_flag_option( WC_Payments_Features::AMAZON_PAY_FLAG_NAME, '0' );

		$result = WC_Payments_Features::is_amazon_pay_enabled();

		$this->assertFalse( $result );
		$this->clear_feature_flag_options( [ WC_Payments_Features::AMAZON_PAY_FLAG_NAME ] );
	}

	public function test_is_amazon_pay_enabled_returns_true_when_enabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => false ] );
		$this->set_feature_flag_option( WC_Payments_Features::AMAZON_PAY_FLAG_NAME, '1' );

		$result = WC_Payments_Features::is_amazon_pay_enabled();

		$this->assertTrue( $result );
		$this->clear_feature_flag_options( [ WC_Payments_Features::AMAZON_PAY_FLAG_NAME ] );
	}

	public function test_is_amazon_pay_enabled_returns_false_when_server_side_disabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => true ] );
		$this->set_feature_flag_option( WC_Payments_Features::AMAZON_PAY_FLAG_NAME, '1' );

		$result = WC_Payments_Features::is_amazon_pay_enabled();

		$this->assertFalse( $result );
		$this->clear_feature_flag_options( [ WC_Payments_Features::AMAZON_PAY_FLAG_NAME ] );
	}

	public function test_is_amazon_pay_enabled_returns_true_by_default_when_confirmation_tokens_enabled() {
		$this->mock_cache->method( 'get' )->willReturn( [ 'ece_confirmation_tokens_disabled' => false ] );
		$result = WC_Payments_Features::is_amazon_pay_enabled();

		$this->assertTrue( $result );
	}
}
