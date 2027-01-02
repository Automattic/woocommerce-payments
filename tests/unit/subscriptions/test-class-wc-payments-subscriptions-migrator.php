<?php
/**
 * Class WC_Payments_Subscriptions_Migrator Test
 *
 * @package WooCommerce\Payments\Tests
 */

/**
 * WC_Payments_Subscriptions_Migrator unit tests.
 */
class WC_Payments_Subscriptions_Migrator_Test extends WCPAY_UnitTestCase {

	/**
	 * Mock WC_Payments_API_Client.
	 *
	 * @var WC_Payments_API_Client|MockObject
	 */
	private $mock_api_client;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_api_client = $this->createMock( WC_Payments_API_Client::class );
	}

	public function test_the_file_loads_without_woocommerce_subscriptions() {
		// The test suite always has the parent class, so load the file in a process without it.
		$result = PHPUnit_Utils::run_in_fresh_process(
			'define( "ABSPATH", "/" ); require $argv[1]; echo "loaded";',
			( new ReflectionClass( WC_Payments_Subscriptions_Migrator::class ) )->getFileName()
		);

		$this->assertSame( 'loaded', $result );
	}

	/**
	 * Migration cancels every Stripe subscription that can still bill, so only the store renews it afterwards. An
	 * incomplete one counts: it starts billing as soon as its first invoice is marked paid.
	 *
	 * @dataProvider provider_stripe_subscription_statuses
	 *
	 * @param string $status        The status of the Stripe subscription.
	 * @param int    $cancellations How many times it is cancelled.
	 */
	public function test_payments_subscriptions_migrate_simple( string $status, int $cancellations ) {
		$mock_subscription          = new WC_Subscription();
		$mock_wcpay_subscription_id = 'wcpay_subscription_id_12345';

		$mock_subscription->set_content( 'Subscription to migrate' );
		$mock_subscription->update_meta_data( '_wcpay_subscription_id', $mock_wcpay_subscription_id );
		$mock_subscription->save();

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $_unused_id ) use ( $mock_subscription ) {
				return $mock_subscription;
			}
		);

		$this->mock_api_client->expects( $this->once() )
			->method( 'get_subscription' )
			->with( 'wcpay_subscription_id_12345' )
			->willReturn(
				[
					'id'     => $mock_wcpay_subscription_id,
					'status' => $status,
				]
			);

		$this->mock_api_client->expects( $this->exactly( $cancellations ) )
			->method( 'cancel_subscription' )
			->with( 'wcpay_subscription_id_12345' )
			->willReturn(
				[
					'id' => $mock_wcpay_subscription_id,
				]
			);

		$this->assertEmpty( $mock_subscription->get_meta( '_migrated_wcpay_subscription_id' ) );

		$migrator = new WC_Payments_Subscriptions_Migrator( $this->mock_api_client );

		// The migration log handler tests cover writing these diagnostics.
		$discard_migration_log = static function ( $message, $level, $context ) {
			return WC_Log_Levels::DEBUG === $level && WC_Payments_Subscription_Migration_Log_Handler::HANDLE === ( $context['source'] ?? null ) ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_migration_log, PHP_INT_MAX, 3 );
		try {
			$migrator->migrate_wcpay_subscription( $mock_subscription->get_id() );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $discard_migration_log, PHP_INT_MAX );
		}

		$migrated_subscription = new WC_Subscription( $mock_subscription->get_id() );
		$this->assertSame( 'wcpay_subscription_id_12345', $migrated_subscription->get_meta( '_migrated_wcpay_subscription_id' ) );
	}

	/**
	 * A store that activates WooCommerce Subscriptions keeps the built-in subscriptions option on, and must still
	 * find the migration tool.
	 */
	public function test_migration_tool_is_offered_while_the_built_in_subscriptions_option_is_on() {
		update_option( '_wcpay_feature_subscriptions', '1' );
		$migrator = $this->getMockBuilder( WC_Payments_Subscriptions_Migrator::class )
			->setConstructorArgs( [ $this->mock_api_client ] )
			->onlyMethods( [ 'get_stripe_billing_subscription_count', 'is_migrating' ] )
			->getMock();
		$migrator->method( 'get_stripe_billing_subscription_count' )->willReturn( 1 );
		$migrator->method( 'is_migrating' )->willReturn( false );

		$tools = $migrator->add_manual_migration_tool( [] );
		delete_option( '_wcpay_feature_subscriptions' );

		$this->assertArrayHasKey( 'migrate_wcpay_subscriptions', $tools );
	}

	public function test_migration_tool_is_not_offered_without_stripe_billing_subscriptions() {
		$migrator = $this->getMockBuilder( WC_Payments_Subscriptions_Migrator::class )
			->setConstructorArgs( [ $this->mock_api_client ] )
			->onlyMethods( [ 'get_stripe_billing_subscription_count' ] )
			->getMock();
		$migrator->method( 'get_stripe_billing_subscription_count' )->willReturn( 0 );

		$this->assertSame( [], $migrator->add_manual_migration_tool( [] ) );
	}

	/**
	 * Stripe subscription statuses, and whether migration cancels the subscription.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public function provider_stripe_subscription_statuses(): array {
		return [
			'active'             => [ 'active', 1 ],
			'incomplete'         => [ 'incomplete', 1 ],
			'incomplete_expired' => [ 'incomplete_expired', 0 ],
			'canceled'           => [ 'canceled', 0 ],
		];
	}
}
