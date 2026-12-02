<?php
/**
 * Class WooPay_Adapted_Extensions_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Blocks\Integrations\IntegrationRegistry;
use WCPay\Constants\Currency_Code;
use WCPay\WooPay\WooPay_Adapted_Extensions;
use WCPay\WooPay\WooPay_Scheduler;

require_once __DIR__ . '/../helpers/class-wc-helper-points-and-rewards.php';
require_once __DIR__ . '/../helpers/class-wc-helper-gift-cards.php';

/**
 * WooPay_Adapted_Extensions unit tests.
 */
class WooPay_Adapted_Extensions_Test extends WCPAY_UnitTestCase {
	const BASE_POINTS_AND_REWARDS_SCRIPT_DATA = [
		'woocommerce-points-and-rewards-blocks' => 'active',
		'points_available'                      => 0,
		'minimum_points_amount'                 => 0,
		'partial_redemption_enabled'            => true,
		'points_label_singular'                 => 'Point',
		'points_label_plural'                   => 'Points',
	];

	/**
	 * @var WP_User
	 */
	private $test_user = null;

	/**
	 * @var WooPay_Adapted_Extensions
	 */
	private $woopay_adapted_extensions = null;

	public function setUp(): void {
		parent::setUp();

		add_action(
			'woocommerce_blocks_checkout_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new WC_Points_Rewards_Integration() );
			}
		);

		add_action(
			'woocommerce_blocks_checkout_block_registration',
			function ( $integration_registry ) {
				$integration_registry->register( new WC_GC_Checkout_Blocks_Integration() );
			}
		);

		update_option( 'wc_points_rewards_redeem_points_ratio', '100:1' );

		$this->test_user                 = self::factory()->user->create_and_get();
		$this->woopay_adapted_extensions = new WooPay_Adapted_Extensions();
		$this->woopay_adapted_extensions->init();
	}

	public function test_get_adapted_extensions_data_without_enable_adapted_extensions() {
		update_option( WooPay_Scheduler::ENABLED_ADAPTED_EXTENSIONS_OPTION_NAME, [] );

		$this->assertEquals( $this->woopay_adapted_extensions->get_adapted_extensions_data( 'test@example.com' ), [] );
	}

	public function test_get_points_and_rewards_data_while_logged_out() {
		$expected = array_merge(
			self::BASE_POINTS_AND_REWARDS_SCRIPT_DATA,
			[
				'points_ratio'        => [
					'points'         => 100.0,
					'monetary_value' => 1,
				],
				'points_available'    => $this->test_user->ID,
				'should_verify_email' => true,
			]
		);

		$this->assertEquals( $this->woopay_adapted_extensions->get_points_and_rewards_data( $this->test_user ), $expected );
	}

	public function test_get_points_and_rewards_data_while_logged_in() {
		wp_set_current_user( $this->test_user->ID );

		$expected = array_merge(
			self::BASE_POINTS_AND_REWARDS_SCRIPT_DATA,
			[
				'points_ratio'        => [
					'points'         => 100.0,
					'monetary_value' => 1,
				],
				'points_available'    => $this->test_user->ID,
				'should_verify_email' => false,
			]
		);

		$this->assertEquals( $this->woopay_adapted_extensions->get_points_and_rewards_data( $this->test_user ), $expected );
	}

	public function test_get_points_and_rewards_data_with_zero_points() {
		$expected            = array_merge(
			self::BASE_POINTS_AND_REWARDS_SCRIPT_DATA,
			[
				'points_ratio'     => [
					'points'         => 100.0,
					'monetary_value' => 1,
				],
				'points_available' => 0,
			]
		);
		$this->test_user->ID = 0;

		$this->assertEquals( $this->woopay_adapted_extensions->get_points_and_rewards_data( $this->test_user ), $expected );
	}

	public function test_get_gift_cards_data() {
		wp_set_current_user( $this->test_user->ID );

		$expected = [
			'account_orders_link' => add_query_arg( [ 'wc_gc_show_pending_orders' => 'yes' ], wc_get_account_endpoint_url( 'orders' ) ),
			'should_verify_email' => false,
		];

		$this->assertEquals( $this->woopay_adapted_extensions->get_gift_cards_data( $this->test_user ), $expected );
	}

	public function test_get_gift_cards_data_while_logged_out() {
		$expected = [
			'account_orders_link' => add_query_arg( [ 'wc_gc_show_pending_orders' => 'yes' ], wc_get_account_endpoint_url( 'orders' ) ),
			'should_verify_email' => true,
		];

		$this->assertEquals( $this->woopay_adapted_extensions->get_gift_cards_data( $this->test_user ), $expected );
	}

	public function test_get_gift_cards_data_while_logged_out_with_zero_balance() {
		$expected            = [
			'account_orders_link' => add_query_arg( [ 'wc_gc_show_pending_orders' => 'yes' ], wc_get_account_endpoint_url( 'orders' ) ),
			'should_verify_email' => false,
		];
		$this->test_user->ID = 0;

		$this->assertEquals( $this->woopay_adapted_extensions->get_gift_cards_data( $this->test_user ), $expected );
	}

	public function test_get_extension_data_with_no_data() {
		$this->assertEquals( $this->woopay_adapted_extensions->get_extension_data(), [] );
	}

	public function test_get_extension_data() {
		// Isolate the extension's permanent constant without reinstalling WordPress in the test database.
		$result = WC_Subscriptions::run_in_fresh_process(
			<<<'PHP'
			define( 'ABSPATH', $argv[1] );
			define( 'WPINC', $argv[2] );
			define( 'WC_ABSPATH', $argv[3] );
			require ABSPATH . WPINC . '/load.php';
			require ABSPATH . WPINC . '/plugin.php';
			require ABSPATH . WPINC . '/functions.php';
			require ABSPATH . WPINC . '/cache.php';
			require ABSPATH . WPINC . '/shortcodes.php';
			require ABSPATH . WPINC . '/class-wp-embed.php';
			require ABSPATH . WPINC . '/class-wp-widget.php';

			// WooCommerce registers its product description filters when its functions load.
			$GLOBALS['wp_embed'] = new WP_Embed();
			require WC_ABSPATH . 'includes/wc-core-functions.php';
			require $argv[4];
			require $argv[5];

			define( 'WOOCOMMERCE_MULTICURRENCY_VERSION', '0.0.0' );
			$store_currency   = $argv[6];
			$shopper_currency = $argv[7];

			// Prime the WordPress option cache so the currency lookup needs no database.
			wp_cache_init();
			wp_cache_add( 'alloptions', [ 'woocommerce_currency' => $store_currency ], 'options' );

			$extensions = new \WCPay\WooPay\WooPay_Adapted_Extensions();
			$store_data = $extensions->get_extension_data();

			add_filter( 'woocommerce_currency', static fn( $currency ) => $store_currency === $currency ? $shopper_currency : $currency );
			$shopper_data = $extensions->get_extension_data();

			// Compare the PHP values here so transport preserves the array contract.
			$expected = [
				[ 'woocommerce-multicurrency' => [ 'currency' => 'USD' ] ],
				[ 'woocommerce-multicurrency' => [ 'currency' => 'EUR' ] ],
			];
			$actual = [ $store_data, $shopper_data ];

			if ( $expected === $actual ) {
				echo 'Checkout currency payloads match.';
				return;
			}

			echo 'Expected PHP payloads:', PHP_EOL, var_export( $expected, true ), PHP_EOL;
			echo 'Actual PHP payloads:', PHP_EOL, var_export( $actual, true ), PHP_EOL;
			PHP,
			ABSPATH,
			WPINC,
			WC_ABSPATH,
			( new ReflectionClass( IntegrationRegistry::class ) )->getFileName(),
			( new ReflectionClass( WooPay_Adapted_Extensions::class ) )->getFileName(),
			Currency_Code::UNITED_STATES_DOLLAR,
			Currency_Code::EURO
		);

		$this->assertSame( 'Checkout currency payloads match.', $result );
	}
}
