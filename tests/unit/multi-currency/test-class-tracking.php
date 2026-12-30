<?php
/**
 * Class WCPay_Multi_Currency_Tracking_Tests
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;
use WCPay\MultiCurrency\Currency;

/**
 * WCPay\MultiCurrency\Tracking unit tests.
 */
class WCPay_Multi_Currency_Tracking_Tests extends WCPAY_UnitTestCase {
	private const DEFAULT_TRACKER_VALUE  = 'default-priority payload';
	private const EXISTING_TRACKER_VALUE = 'existing tracker data';
	private const POSTED_EXCHANGE_RATE   = 2;

	/**
	 * WCPay\MultiCurrency\Tracking instance.
	 *
	 * @var WCPay\MultiCurrency\Tracking
	 */
	private $tracking;

	/**
	 * Mock currencies.
	 *
	 * @var array
	 */
	private $mock_currencies = [
		// Default currency.
		'USD' => [
			'rate' => 1,
		],
		// Zero decimal currency with non-default settings.
		'BIF' => [
			'rate'           => 1985.96,
			'rate_type'      => 'manual',
			'price_rounding' => '50',
			'price_charm'    => '-1',
		],
		// Currency with non-default settings.
		'CAD' => [
			'rate'           => 1.27,
			'rate_type'      => 'manual',
			'price_rounding' => '0.50',
			'price_charm'    => '-0.01',
		],
		// Zero decimal currency with default settings.
		'CLP' => [
			'rate'           => 786.60,
			'rate_type'      => 'automatic',
			'price_rounding' => '100',
			'price_charm'    => '0.00',
		],
		// Currency with default settings.
		'EUR' => [
			'rate'           => 0.84,
			'rate_type'      => 'automatic',
			'price_rounding' => '1.00',
			'price_charm'    => '0.00',
		],
		// Zero decimal currency with no settings. Mimics currency added, but not modified.
		'JPY' => [
			'rate' => 109.86,
		],
		// Currency with no settings. Mimics currency added, but not modified.
		'GBP' => [
			'rate' => 0.72,
		],
	];

	/**
	 * Mock enabled currencies.
	 *
	 * @var Currency[]
	 */
	private $mock_enabled_currencies = [];

	/**
	 * Mock default currency.
	 *
	 * @var Currency
	 */
	private $mock_default_currency;

	/**
	 * Mock orders.
	 *
	 * @var Array of order ids.
	 */
	private $mock_orders = [];

	/**
	 * Mock WCPay\MultiCurrency\MultiCurrency.
	 *
	 * @var WCPay\MultiCurrency\MultiCurrency|PHPUnit_Framework_MockObject_MockObject
	 */
	private $mock_multi_currency;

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

		$this->set_up_mock_enabled_currencies();
		$this->mock_default_currency = new WCPay\MultiCurrency\Currency( $this->localization_service, get_woocommerce_currency(), 1 );

		$this->mock_multi_currency = $this->createMock( WCPay\MultiCurrency\MultiCurrency::class );
		$this->mock_multi_currency
			->method( 'get_enabled_currencies' )
			->willReturn( $this->mock_enabled_currencies );
		$this->mock_multi_currency
			->method( 'get_default_currency' )
			->willReturn( $this->mock_default_currency );

		$this->tracking = new WCPay\MultiCurrency\Tracking( $this->mock_multi_currency );
		$this->tracking->init_hooks();
	}

	public function tear_down() {
		$this->delete_mock_orders();

		parent::tear_down();
	}

	/**
	 * @dataProvider woocommerce_filter_provider
	 */
	public function test_registers_woocommerce_filters_properly( $filter ) {
		// A default-priority callback can populate the same key before WooPayments supplies its data.
		$default_tracker = static function ( array $data ): array {
			$data['wcpay_multi_currency'] = self::DEFAULT_TRACKER_VALUE;
			return $data;
		};
		add_filter( $filter, $default_tracker );

		try {
			/** This filter is documented in WooCommerce. */
			$actual = apply_filters( $filter, [ 'core_data' => self::EXISTING_TRACKER_VALUE ] );
		} finally {
			remove_filter( $filter, $default_tracker );
		}

		$this->assertIsArray( $actual['wcpay_multi_currency'] ?? null );
		$this->assertSame( 'existing tracker data', $actual['core_data'] ?? null );
	}

	public function woocommerce_filter_provider() {
		return [
			[ 'woocommerce_tracker_data' ],
		];
	}

	public function test_add_tracker_data_returns_correctly() {
		$this->add_mock_orders_with_meta();

		$expected = [
			'wcpay_multi_currency' => [
				'enabled_currencies' => [
					'BIF' => [
						'code'            => 'BIF',
						'name'            => 'Burundian franc',
						'is_zero_decimal' => true,
						'rate_type'       => 'manual',
						'price_rounding'  => '50',
						'price_charm'     => '-1',
					],
					'CAD' => [
						'code'            => 'CAD',
						'name'            => 'Canadian dollar',
						'is_zero_decimal' => false,
						'rate_type'       => 'manual',
						'price_rounding'  => '0.50',
						'price_charm'     => '-0.01',
					],
					'CLP' => [
						'code'            => 'CLP',
						'name'            => 'Chilean peso',
						'is_zero_decimal' => true,
						'rate_type'       => 'automatic (default)',
						'price_rounding'  => '100 (default)',
						'price_charm'     => '0.00 (default)',
					],
					'EUR' => [
						'code'            => 'EUR',
						'name'            => 'Euro',
						'is_zero_decimal' => false,
						'rate_type'       => 'automatic (default)',
						'price_rounding'  => '1.00 (default)',
						'price_charm'     => '0.00 (default)',
					],
					'JPY' => [
						'code'            => 'JPY',
						'name'            => 'Japanese yen',
						'is_zero_decimal' => true,
						'rate_type'       => 'automatic (default)',
						'price_rounding'  => '100 (default)',
						'price_charm'     => '0.00 (default)',
					],
					'GBP' => [
						'code'            => 'GBP',
						'name'            => 'Pound sterling',
						'is_zero_decimal' => false,
						'rate_type'       => 'automatic (default)',
						'price_rounding'  => '1.00 (default)',
						'price_charm'     => '0.00 (default)',
					],
				],
				'default_currency'   => [
					'code' => 'USD',
					'name' => 'United States (US) dollar',
				],
				'order_counts'       => [
					'counts'     => 18,
					'currencies' => [
						'BIF' => [
							'counts'   => 9,
							'totals'   => 74070,
							'gateways' => [
								'unknown'              => [
									'counts' => 3,
									'totals' => 0,
								],
								'stripe'               => [
									'counts' => 3,
									'totals' => 37035,
								],
								'woocommerce_payments' => [
									'counts' => 3,
									'totals' => 37035,
								],
							],
						],
						'CAD' => [
							'counts'   => 9,
							'totals'   => 740.7,
							'gateways' => [
								'unknown'              => [
									'counts' => 3,
									'totals' => 0,
								],
								'stripe'               => [
									'counts' => 3,
									'totals' => 370.35,
								],
								'woocommerce_payments' => [
									'counts' => 3,
									'totals' => 370.35,
								],
							],
						],
					],
				],
			],
		];

		$this->assertEquals( $expected, $this->tracking->add_tracker_data( [] ) );

		/** This filter is documented in WooCommerce. */
		$filtered = apply_filters( 'woocommerce_tracker_data', [] );
		$this->assertEquals( $expected['wcpay_multi_currency'], $filtered['wcpay_multi_currency'] ?? null );
	}

	private function set_up_mock_enabled_currencies() {
		foreach ( $this->mock_currencies as $code => $settings ) {
			$currency = new WCPay\MultiCurrency\Currency( $this->localization_service, $code, $settings['rate'] );

			if ( isset( $settings['rate_type'] ) ) {
				update_option( 'wcpay_multi_currency_exchange_rate_' . $currency->get_id(), $settings['rate_type'] );
			}

			// Set the rounding as MultiCurrency->get_enabled_currencies() does.
			$default_rounding = $currency->get_is_zero_decimal() ? '100' : '1.00';
			$price_rounding   = isset( $settings['price_rounding'] ) ? $settings['price_rounding'] : $default_rounding;
			$currency->set_rounding( $price_rounding );

			// Set the charm as MultiCurrency->get_enabled_currencies() does.
			$price_charm = isset( $settings['price_charm'] ) ? $settings['price_charm'] : 0.00;
			$currency->set_charm( $price_charm );

			$this->mock_enabled_currencies[ $currency->get_code() ] = $currency;
		}
	}

	/**
	 * Seed rated and unrated orders across the eligible statuses and an unknown status.
	 */
	private function add_mock_orders_with_meta() {
		// save_order() writes posts, so that an order can lack a payment method.
		$this->set_order_storage( false );
		$groups = [
			[ Currency_Code::BURUNDIAN_FRANC, 'woocommerce_payments', 12345, self::POSTED_EXCHANGE_RATE ],
			[ Currency_Code::BURUNDIAN_FRANC, 'stripe', 12345, self::POSTED_EXCHANGE_RATE ],
			[ Currency_Code::BURUNDIAN_FRANC, null, 0, self::POSTED_EXCHANGE_RATE ],
			[ Currency_Code::CANADIAN_DOLLAR, 'woocommerce_payments', 123.45, self::POSTED_EXCHANGE_RATE ],
			[ Currency_Code::CANADIAN_DOLLAR, 'stripe', 123.45, self::POSTED_EXCHANGE_RATE ],
			[ Currency_Code::CANADIAN_DOLLAR, null, 0, self::POSTED_EXCHANGE_RATE ],
			[ Currency_Code::UNITED_STATES_DOLLAR, 'woocommerce_payments', 123.45, null ],
			[ Currency_Code::UNITED_STATES_DOLLAR, 'stripe', 123.45, null ],
			[ Currency_Code::UNITED_STATES_DOLLAR, null, 0, null ],
		];

		foreach ( $groups as [ $currency, $gateway, $total, $rate ] ) {
			foreach ( [ 'wc-processing', 'wc-completed', 'wc-refunded', 'invalid-status' ] as $status ) {
				$this->save_order( $status, $currency, $gateway, $total, $rate );
			}
		}

		$this->save_order( 'wc-pending', Currency_Code::CANADIAN_DOLLAR, 'stripe', 123.45, self::POSTED_EXCHANGE_RATE );
	}

	private function save_order( $status, $currency, $gateway, $total, $rate ) {
		$meta = [
			'_order_currency' => $currency,
			'_order_total'    => $total,
		];
		if ( null !== $gateway ) {
			$meta['_payment_method'] = $gateway;
		}
		if ( null !== $rate ) {
			$meta['_wcpay_multi_currency_order_exchange_rate'] = $rate;
		}

		$this->mock_orders[] = wp_insert_post(
			[
				'post_type'   => 'shop_order',
				'post_status' => $status,
				'meta_input'  => $meta,
			]
		);
	}

	private function delete_mock_orders() {
		foreach ( $this->mock_orders as $order_id ) {
			wp_delete_post( $order_id, true );
		}
	}
}
