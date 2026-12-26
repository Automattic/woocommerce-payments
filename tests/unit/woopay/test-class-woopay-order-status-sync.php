<?php
/**
 * Class WooPay_Order_Status_Sync_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Order_Status;
use WCPay\WooPay\WooPay_Order_Status_Sync;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * WooPay_Utilities unit tests.
 */
class WooPay_Order_Status_Sync_Test extends WP_UnitTestCase {

	// WordPress installs and preserves this administrator for the test suite.
	private const BOOTSTRAP_ADMIN_ID = 1;

	/**
	 * @var WC_Payments_Account|MockObject
	 */
	private $account_mock;

	/**
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $api_client_mock;

	/**
	 * @var WooPay_Order_Status_Sync|MockObject
	 */
	private $webhook_sync_mock;

	/**
	 * @var WCPay\Database_Cache
	 */
	private $cache;

	/**
	 * @var WCPay\Database_Cache|MockObject
	 */
	private $mock_cache;

	/**
	 * @var array
	 */
	private $original_gateway_settings;

	public function set_up() {
		parent::set_up();

		$this->account_mock      = $this->createMock( WC_Payments_Account::class );
		$this->api_client_mock   = $this->createMock( WC_Payments_API_Client::class );
		$this->webhook_sync_mock = new WCPay\WooPay\WooPay_Order_Status_Sync( $this->api_client_mock, $this->account_mock );
		$this->webhook_sync_mock->init_hooks();

		// Mock the main class's cache service.
		$this->cache      = WC_Payments::get_database_cache();
		$this->mock_cache = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );

		// Enable woopay.
		$this->set_is_woopay_eligible( true );
		$gateway                         = WC_Payments::get_gateway();
		$this->original_gateway_settings = $gateway->settings;
		$gateway->update_option( 'platform_checkout', 'yes' );
	}

	public function tear_down() {
		// Restore the cache service in the main class.
		WC_Payments::set_database_cache( $this->cache );
		WC_Payments::get_gateway()->settings = $this->original_gateway_settings;
		parent::tear_down();
	}

	/**
	 * Tests that WooPay-specific webhooks are modified as expected.
	 * @group webhook
	 */
	public function test_woopay_specific_webhook_payload_is_updated() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$this->account_mock->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->account_mock->method( 'is_account_under_review' )->willReturn( false );
		$this->account_mock->method( 'is_account_rejected' )->willReturn( false );
		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();
		$webhook_id       = current( WooPay_Order_Status_Sync::get_webhook() );
		$original_blog_id = Jetpack_Options::get_option( 'id' );
		Jetpack_Options::update_option( 'id', 638 );

		try {
			$payload = $this->webhook_sync_mock->create_payload(
				[
					'status' => Order_Status::PROCESSING,
					'total'  => '12.34',
				],
				'order',
				417,
				$webhook_id
			);
		} finally {
			if ( false === $original_blog_id ) {
				Jetpack_Options::delete_option( 'id' );
			} else {
				Jetpack_Options::update_option( 'id', $original_blog_id );
			}
		}

		ksort( $payload );
		$this->assertSame(
			[
				'blog_id'      => 638,
				'order_id'     => 417,
				// Pin the status sent to WooPay independently of the order fixture.
				'order_status' => 'processing',
			],
			$payload
		);
	}

	/**
	 * Tests that non WooPay webhooks (e.g. Product Updated, Order created) are filtered out and eventually not modified.
	 */
	public function test_non_woopay_specific_webhook_payload_remains_unaffected() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$pre_processing_payload = [
			'status'             => 'publish',
			'average_rating'     => '0.00',
			'catalog_visibility' => 'visible',
			'categories'         => [
				[
					'id'   => 9,
					'name' => 'Clothing',
					'slug' => 'clothing',
				],
			],
		];

		$webhook_id = $this->create_non_woopay_specific_webhook();

		$post_processing_payload = $this->webhook_sync_mock->create_payload( $pre_processing_payload, 'product', 1, $webhook_id );
		$this->assertEquals( $pre_processing_payload, $post_processing_payload );

		$this->webhook_sync_mock->remove_webhook();
		$this->assertEmpty( WooPay_Order_Status_Sync::get_webhook() );
	}

	/**
	 * Tests that the webhook is created successfully if the logged-in user has the capability manage_woocommerce
	 * and the account is in good working order.
	 */
	public function test_webhook_is_created() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$this->account_mock->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->account_mock->method( 'is_account_under_review' )->willReturn( false );
		$this->account_mock->method( 'is_account_rejected' )->willReturn( false );

		$updates = [];
		$this->api_client_mock->method( 'update_woopay' )->willReturnCallback(
			static function ( array $data ) use ( &$updates ) {
				$updates[] = $data;
			}
		);

		$existing_webhooks = WooPay_Order_Status_Sync::get_webhook();
		$this->assertEmpty( $existing_webhooks );

		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();

		$webhooks = WooPay_Order_Status_Sync::get_webhook();
		$this->assertNotEmpty( $webhooks );

		$webhook = new WC_Webhook( $webhooks[0] );
		$this->assertSame( 'order.status_changed', $webhook->get_topic() );
		$host = defined( 'PLATFORM_CHECKOUT_HOST' ) ? PLATFORM_CHECKOUT_HOST : 'https://pay.woo.com';
		$this->assertSame( $host . '/wp-json/platform-checkout/v1/merchant-notification', $webhook->get_delivery_url() );
		$this->assertNotSame( '', $webhook->get_secret() );
		$this->assertSame( [ [ 'webhook_secret' => $webhook->get_secret() ] ], $updates );
	}

	/**
	 * WooPay only accepts the newest webhook's secret, so one left from an earlier name or language must not be reused.
	 */
	public function test_webhook_with_another_name_is_not_reused_and_is_removed() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$this->account_mock->method( 'is_stripe_account_valid' )->willReturn( true );
		$translate = static function ( $translation, $text ) {
			return 'WooPay order status updates' === $text ? 'Actualizaciones de pedidos de WooPay' : $translation;
		};

		$other_webhook_id = $this->create_non_woopay_specific_webhook();
		$old_webhook_id   = $this->create_webhook( 'WooPayments woopay order status sync', 'https://old-host.example/wp-json/platform-checkout/v1/merchant-notification' );

		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();
		$webhook_id = WooPay_Order_Status_Sync::get_webhook()[0];
		$this->assertNotSame( $old_webhook_id, $webhook_id );

		add_filter( 'gettext_woocommerce-payments', $translate, 10, 2 );
		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();
		$data_store = new WC_Webhook_Data_Store();
		$this->assertSame( [ $webhook_id, $old_webhook_id, $other_webhook_id ], $data_store->get_webhooks_ids() );

		WooPay_Order_Status_Sync::remove_webhook();
		$this->assertSame( [ $other_webhook_id ], $data_store->get_webhooks_ids() );
	}

	/**
	 * A webhook whose secret WooPay refuses must not be taken for a working one.
	 *
	 * @dataProvider provider_deliveries
	 */
	public function test_webhook_is_deleted_when_woopay_refuses_it( string $delivery_url, int $code, string $created, int $remaining ) {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$webhook_id = $this->create_webhook( 'WooPay order status updates', $delivery_url, $created );

		// phpcs:ignore WooCommerce.Commenting.CommentHooks.MissingHookComment -- Fires WooCommerce's documented action.
		do_action( 'woocommerce_webhook_delivery', [], [ 'response' => [ 'code' => $code ] ], 0.1, 417, $webhook_id );

		$this->assertCount( $remaining, WooPay_Order_Status_Sync::get_webhook() );
	}

	public function provider_deliveries(): array {
		$woopay_url = 'https://pay.woo.com/wp-json/platform-checkout/v1/merchant-notification';

		return [
			'refused'                    => [ $woopay_url, 401, '-1 day', 0 ],
			'refused, just registered'   => [ $woopay_url, 401, '-1 minute', 1 ],
			'order not found on WooPay'  => [ $woopay_url, 400, '-1 day', 1 ],
			'refused by another service' => [ 'https://example.com/merchant-notification', 401, '-1 day', 1 ],
		];
	}

	/**
	 * Tests that the webhook is not created for under review WCPay accounts.
	 */
	public function test_webhook_is_not_created_for_under_review() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$this->account_mock->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->account_mock->method( 'is_account_under_review' )->willReturn( true );
		$this->account_mock->method( 'is_account_rejected' )->willReturn( false );

		$this->assertEmpty( WooPay_Order_Status_Sync::get_webhook() );

		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();

		$this->assertEmpty( WooPay_Order_Status_Sync::get_webhook() );
	}

	/**
	 * Tests that the webhook is not created for rejected WCPay accounts.
	 */
	public function test_webhook_is_not_created_for_rejected() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$this->account_mock->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->account_mock->method( 'is_account_under_review' )->willReturn( false );
		$this->account_mock->method( 'is_account_rejected' )->willReturn( true );

		$this->assertEmpty( WooPay_Order_Status_Sync::get_webhook() );

		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();

		$this->assertEmpty( WooPay_Order_Status_Sync::get_webhook() );
	}

	/**
	 * Tests that the webhook is deleted successfully.
	 */
	public function test_webhook_removal() {
		wp_set_current_user( self::BOOTSTRAP_ADMIN_ID );
		$this->account_mock->method( 'is_stripe_account_valid' )->willReturn( true );
		$this->account_mock->method( 'is_account_under_review' )->willReturn( false );
		$this->account_mock->method( 'is_account_rejected' )->willReturn( false );

		$data_store = new WC_Webhook_Data_Store();
		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();
		$active_webhooks = WooPay_Order_Status_Sync::get_webhook();
		$this->assertNotEmpty( $active_webhooks );
		$active_webhook_id = $active_webhooks[0];

		$this->webhook_sync_mock->remove_webhook();
		$remaining_webhooks = WooPay_Order_Status_Sync::get_webhook();
		$this->assertEmpty( $remaining_webhooks, 'The saved webhook can be removed while WooPay is enabled.' );
		$this->assertSame( [], $data_store->search_webhooks( [ 'include' => [ $active_webhook_id ] ] ) );

		$this->webhook_sync_mock->maybe_create_woopay_order_webhook();
		$replacement_webhooks = WooPay_Order_Status_Sync::get_webhook();
		$this->assertNotEmpty( $replacement_webhooks );
		$replacement_webhook_id = $replacement_webhooks[0];

		$this->set_is_woopay_eligible( false );
		WC_Payments::get_gateway()->update_option( 'platform_checkout', 'no' );

		$this->webhook_sync_mock->remove_webhook();
		$this->assertEmpty( WooPay_Order_Status_Sync::get_webhook() );
		$this->assertSame( [], $data_store->search_webhooks( [ 'include' => [ $replacement_webhook_id ] ] ) );
	}

	/**
	 * Cache account details.
	 *
	 * @param $account
	 */
	private function set_is_woopay_eligible( $is_woopay_eligible ) {
		$this->mock_cache->method( 'get' )->willReturn( [ 'platform_checkout_eligible' => $is_woopay_eligible ] );
	}

	private function create_non_woopay_specific_webhook() {
		return $this->create_webhook( 'WCPay woopay order status sync', 'some-woocommerce-core-webhook-delivery-url' );
	}

	private function create_webhook( string $name, string $delivery_url, string $created = 'now' ) {
		$webhook = new \WC_Webhook();
		$webhook->set_name( $name );
		$webhook->set_user_id( get_current_user_id() );
		$webhook->set_topic( 'order.status_changed' );
		$webhook->set_secret( wp_generate_password( 50, false ) );
		$webhook->set_delivery_url( $delivery_url );
		$webhook->set_date_created( strtotime( $created ) );
		$webhook->set_status( 'active' );
		$webhook->save();

		return $webhook->get_id();
	}
}
