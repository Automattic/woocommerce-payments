<?php
/**
 * Class Compatibility_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Compatibility_Service;

/**
 * Unit tests related to the Compatibility_Service class.
 */
class Compatibility_Service_Test extends WCPAY_UnitTestCase {
	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Compatibility_Service.
	 *
	 * @var Compatibility_Service
	 */
	private $compatibility_service;

	/**
	 * Test theme name.
	 *
	 * @var string
	 */
	private $stylesheet = 'my_theme_name';

	/**
	 * Test active plugins.
	 *
	 * @var array
	 */
	private $active_plugins = [
		'woocommerce/woocommerce.php',
		'woocommerce-payments/woocommerce-payments.php',
	];

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		$this->capture_option_cache(
			'woocommerce_shop_page_id',
			'woocommerce_cart_page_id',
			'woocommerce_checkout_page_id',
			'woocommerce_myaccount_page_id',
			'woocommerce_refund_returns_page_id',
			'active_plugins'
		);
		parent::set_up();

		$this->mock_api_client       = $this->createMock( WC_Payments_API_Client::class );
		$this->compatibility_service = new Compatibility_Service( $this->mock_api_client );
		$this->compatibility_service->init_hooks();

		// The Compatibility_Service goes through the singleton WC_Payments_Action_Scheduler_Service
		// (via WC_Payments::get_action_scheduler_service()), whose in-request dedupe set persists
		// across PHPUnit test methods. Reset it so schedule_job() actually schedules each test.
		WC_Payments::get_action_scheduler_service()->reset_scheduled_in_request();
	}

	/**
	 * Tests to make sure filters are registered correctly.
	 *
	 * @param string $filter            The filter name.
	 * @param string $method            The method being called in the class.
	 *
	 * @dataProvider provider_test_registers_woocommerce_filters_properly
	 *
	 * @return void
	 */
	public function test_registers_woocommerce_filters_properly( string $filter, string $method ) {
		$priority = has_filter( $filter, [ $this->compatibility_service, $method ] );
		$this->assertEquals( 10, $priority );
	}

	public function provider_test_registers_woocommerce_filters_properly(): array {
		return [
			'woocommerce_payments_account_refreshed' => [
				'filter' => 'woocommerce_payments_account_refreshed',
				'method' => 'update_compatibility_data',
			],
			'after_switch_theme'                     => [
				'filter' => 'after_switch_theme',
				'method' => 'update_compatibility_data',
			],
			'wc_payments_get_onboarding_data_args'   => [
				'filter' => 'wc_payments_get_onboarding_data_args',
				'method' => 'add_compatibility_onboarding_data',
			],
		];
	}

	public function test_update_compatibility_data_adds_a_single_scheduled_job() {
		as_unschedule_all_actions( Compatibility_Service::UPDATE_COMPATIBILITY_DATA );
		$query = [
			'hook'   => 'wcpay_update_compatibility_data',
			'status' => ActionScheduler_Store::STATUS_PENDING,
		];

		/** This action is documented in includes/class-wc-payments-account.php. */
		do_action( 'woocommerce_payments_account_refreshed', false );

		$actions = as_get_scheduled_actions( $query );
		$this->assertCount( 1, $actions );
		$action = reset( $actions );
		$this->assertInstanceOf( ActionScheduler_Action::class, $action );
		$this->assertSame( 'woocommerce_payments', $action->get_group() );
		$this->assertSame( [], $action->get_args() );

		/** This action is documented in includes/class-wc-payments-account.php. */
		do_action( 'woocommerce_payments_account_refreshed', false );

		$this->assertSame( array_keys( $actions ), array_keys( as_get_scheduled_actions( $query ) ) );
	}

	public function test_update_compatibility_data_hook_active_plugins_false() {
		$page_ids = $this->prepare_compatibility_payload();

		// Arrange: Create the expected value to be passed to update_compatibility_data.
		$expected = $this->get_mock_compatibility_data(
			$page_ids,
			[
				'active_plugins' => [],
			]
		);

		// Arrange: Purposely break/delete the active_plugins option in WP.
		delete_option( 'active_plugins' );

		// Arrange/Assert: Set the expectations for update_compatibility_data.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'update_compatibility_data' )
			->with( $expected );

		// Act: Call the method we're testing.
		$this->compatibility_service->update_compatibility_data_hook();
	}

	/**
	 * Checks to make sure "Not set" is returned if a page id is not returned.
	 *
	 * @dataProvider provider_update_compatibility_data_permalinks_not_set
	 */
	public function test_update_compatibility_data_hook_permalinks_not_set( $page_name ) {
		$page_ids = $this->prepare_compatibility_payload();

		// Arrange: Create the expected value to be passed to update_compatibility_data.
		$expected = $this->get_mock_compatibility_data(
			$page_ids,
			[
				'woocommerce_' . $page_name => 'Not set',
			]
		);

		// Arrange: Delete the page id reference from the database.
		delete_option( 'woocommerce_' . $page_name . '_page_id' );

		// Arrange/Assert: Set the expectations for update_compatibility_data.
		$this->mock_api_client
			->expects( $this->once() )
			->method( 'update_compatibility_data' )
			->with( $expected );

		// Act: Call the method we're testing.
		$this->compatibility_service->update_compatibility_data_hook();
	}

	public function provider_update_compatibility_data_permalinks_not_set(): array {
		return [
			'shop'     => [ 'shop' ],
			'cart'     => [ 'cart' ],
			'checkout' => [ 'checkout' ],
		];
	}

	public function test_add_compatibility_onboarding_data() {
		$page_ids = $this->prepare_compatibility_payload();

		// Arrange: Create the expected value.
		$expected = [ 'compatibility_data' => $this->get_mock_compatibility_data( $page_ids ) ];

		// Act/Assert: Call the method we're testing and confirm we get the expected value.
		$this->assertSame( $expected, $this->compatibility_service->add_compatibility_onboarding_data( [] ) );
	}

	/**
	 * Returns the mock compatibility data.
	 *
	 * @param array $page_ids WooCommerce pages used by the case.
	 * @param array $args     Overrides for deliberately missing settings.
	 *
	 * @return array
	 */
	private function get_mock_compatibility_data( array $page_ids, array $args = [] ): array {
		return array_merge(
			[
				'woopayments_version'    => WCPAY_VERSION_NUMBER,
				'woocommerce_version'    => WC_VERSION,
				'woocommerce_permalinks' => get_option( 'woocommerce_permalinks', [] ),
				'woocommerce_shop'       => get_permalink( $page_ids['shop'] ),
				'woocommerce_cart'       => get_permalink( $page_ids['cart'] ),
				'woocommerce_checkout'   => get_permalink( $page_ids['checkout'] ),
				'blog_theme'             => $this->stylesheet,
				'active_plugins'         => $this->active_plugins,
				'post_types_count'       => [
					'post'       => 1,
					'page'       => 4,
					'attachment' => 0,
					'product'    => 2,
				],
			],
			$args
		);
	}

	/**
	 * Set up distinct published page, post and product counts for the payload.
	 *
	 * @return array<string, int> WooCommerce pages.
	 */
	private function prepare_compatibility_payload(): array {
		$this->restore_captured_option_cache_on_tear_down();

		add_filter( 'stylesheet', fn() => $this->stylesheet );
		add_filter( 'option_active_plugins', fn() => $this->active_plugins );

		// Reuse existing store pages so the payload counts only one page for each WooCommerce role.
		$page_ids = [
			'shop'     => wc_create_page( 'shop', 'woocommerce_shop_page_id', 'Shop' ),
			'cart'     => wc_create_page( 'cart', 'woocommerce_cart_page_id', 'Cart' ),
			'checkout' => wc_create_page( 'checkout', 'woocommerce_checkout_page_id', 'Checkout' ),
		];
		wc_create_page( 'my-account', 'woocommerce_myaccount_page_id', 'My account' );
		wc_create_page( 'refund_returns', 'woocommerce_refund_returns_page_id', 'Refund and Returns Policy', '', 0, 'draft' );

		self::factory()->post->create( [ 'post_status' => 'publish' ] );
		self::factory()->post->create_many(
			2,
			[
				'post_type'   => 'product',
				'post_status' => 'publish',
			]
		);

		return $page_ids;
	}
}
