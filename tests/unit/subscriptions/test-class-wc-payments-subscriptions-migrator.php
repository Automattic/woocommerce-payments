<?php
/**
 * Class WC_Payments_Subscriptions_Migrator Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Exceptions\API_Exception;
use WCPay\Internal\Service\BundledSubscriptionsStateService;

/**
 * WC_Payments_Subscriptions_Migrator unit tests.
 */
class WC_Payments_Subscriptions_Migrator_Test extends WCPAY_UnitTestCase {

	const WCPAY_SUBSCRIPTION_ID = 'sub_overdue';
	const INVOICE_ID            = 'in_overdue';
	// Fixed in the past and the future, so the renewal is overdue and Stripe's current period runs on.
	const PERIOD_START = 1700000000;
	const PERIOD_END   = 4102444800;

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
		$this->capture_option_cache( BundledSubscriptionsStateService::SNAPSHOT_OPTION, WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME );
		parent::set_up();
		$this->restore_captured_option_cache_on_tear_down();

		$this->mock_api_client = $this->createMock( WC_Payments_API_Client::class );
	}

	public function test_payments_subscriptions_migrate_simple() {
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
					'status' => 'active',
				]
			);

		$this->mock_api_client->expects( $this->once() )
			->method( 'cancel_subscription' )
			->with( 'wcpay_subscription_id_12345' )
			->willReturn(
				[
					'id' => $mock_wcpay_subscription_id,
				]
			);

		$this->assertEmpty( $mock_subscription->get_meta( '_migrated_wcpay_subscription_id' ) );
		update_option( BundledSubscriptionsStateService::SNAPSHOT_OPTION, [ 'checked_at' => time() ], false );

		$this->migrate( $mock_subscription );

		$migrated_subscription = new WC_Subscription( $mock_subscription->get_id() );
		$this->assertSame( 'wcpay_subscription_id_12345', $migrated_subscription->get_meta( '_migrated_wcpay_subscription_id' ) );
		// The stored count of subscriptions linked to Stripe Billing is out of date, so it is forgotten.
		$this->assertFalse( get_option( 'wcpay_bundled_subscriptions_snapshot' ) );
	}

	public function provide_uncollected_renewals(): array {
		return [
			'invoice not finalized yet' => [ $this->cycle_invoice( 'draft' ) ],
			// Also where collection failed: the invoice stays open while Stripe retries.
			'invoice not collected yet' => [ $this->cycle_invoice( 'open' ) ],
			'invoice cannot be fetched' => [ null ],
		];
	}

	/**
	 * Cancelling the Stripe subscription before it collects the renewal it just started would leave that period unbilled.
	 *
	 * @dataProvider provide_uncollected_renewals
	 */
	public function test_defers_a_due_renewal_stripe_has_not_collected( ?array $invoice ) {
		$subscription = $this->create_subscription_with_due_renewal( $invoice );
		$this->mock_api_client->expects( $this->never() )->method( 'cancel_subscription' );

		$this->migrate( $subscription );

		$this->assertSame( self::PERIOD_START, $subscription->get_time( 'next_payment' ) );
		$this->assertSame( '', $subscription->get_meta( '_migrated_wcpay_subscription_id' ) );
		$this->assertIsInt(
			as_next_scheduled_action(
				'wcpay_migrate_subscription_retry',
				[
					'migrate_subscription' => $subscription->get_id(),
					'attempt'              => 1,
				]
			)
		);
	}

	public function provide_collected_renewals(): array {
		return [
			'collected'                             => [ $this->cycle_invoice( 'paid' ) ],
			'latest invoice is from another period' => [ $this->cycle_invoice( 'open', self::PERIOD_START - MONTH_IN_SECONDS ) ],
			'latest invoice is not a renewal'       => [ [ 'billing_reason' => 'subscription_update' ] + $this->cycle_invoice( 'open' ) ],
		];
	}

	/**
	 * @dataProvider provide_collected_renewals
	 */
	public function test_migrates_a_due_renewal_stripe_collected_and_bills_from_the_end_of_its_period( array $invoice ) {
		$subscription = $this->create_subscription_with_due_renewal( $invoice );
		$this->mock_api_client->expects( $this->once() )
			->method( 'cancel_subscription' )
			->with( 'sub_overdue' )
			->willReturn( [ 'id' => self::WCPAY_SUBSCRIPTION_ID ] );

		$this->migrate( $subscription );

		$this->assertSame( 4102444800, $subscription->get_time( 'next_payment' ) );
		$this->assertSame( 'sub_overdue', $subscription->get_meta( '_migrated_wcpay_subscription_id' ) );
	}

	/**
	 * The invoice Stripe created when it started a period.
	 *
	 * @param string $status       Invoice status.
	 * @param int    $period_start Start of the period it bills; it is the end of the period the invoice covers.
	 *
	 * @return array
	 */
	private function cycle_invoice( string $status, int $period_start = self::PERIOD_START ): array {
		return [
			'billing_reason' => 'subscription_cycle',
			'period_end'     => $period_start,
			'status'         => $status,
		];
	}

	/**
	 * An active WooPayments subscription whose renewal fell due when Stripe started its current period.
	 *
	 * @param array|null $invoice Stripe's latest invoice, or null when it cannot be fetched.
	 *
	 * @return WC_Subscription
	 */
	private function create_subscription_with_due_renewal( ?array $invoice ): WC_Subscription {
		$subscription = new WC_Subscription();
		$subscription->set_content( 'Subscription with a due renewal' );
		$subscription->set_payment_method( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$subscription->update_status( 'active' );
		$subscription->update_dates( [ 'next_payment' => gmdate( 'Y-m-d H:i:s', self::PERIOD_START ) ] );
		$subscription->update_meta_data( '_wcpay_subscription_id', self::WCPAY_SUBSCRIPTION_ID );
		$subscription->save();
		WC_Subscriptions::set_wcs_get_subscription(
			function () use ( $subscription ) {
				return $subscription;
			}
		);

		$this->mock_api_client->method( 'get_subscription' )->willReturn(
			[
				'id'                   => self::WCPAY_SUBSCRIPTION_ID,
				'status'               => 'active',
				'current_period_start' => self::PERIOD_START,
				'current_period_end'   => self::PERIOD_END,
				'latest_invoice'       => self::INVOICE_ID,
			]
		);
		$get_invoice = $this->mock_api_client->method( 'get_invoice' )->with( 'in_overdue' );
		if ( null === $invoice ) {
			$get_invoice->willThrowException( new API_Exception( 'Stripe is unavailable', 'api_connection_error', 500 ) );
		} else {
			$get_invoice->willReturn( $invoice );
		}

		return $subscription;
	}

	/**
	 * Runs one migration with the migration log's diagnostics discarded.
	 *
	 * @param WC_Subscription $subscription The subscription to migrate.
	 */
	private function migrate( WC_Subscription $subscription ) {
		$discard_migration_log = static function ( $message, $level, $context ) {
			return WC_Log_Levels::DEBUG === $level && WC_Payments_Subscription_Migration_Log_Handler::HANDLE === ( $context['source'] ?? null ) ? null : $message;
		};
		add_filter( 'woocommerce_logger_log_message', $discard_migration_log, PHP_INT_MAX, 3 );
		try {
			( new WC_Payments_Subscriptions_Migrator( $this->mock_api_client ) )->migrate_wcpay_subscription( $subscription->get_id() );
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $discard_migration_log, PHP_INT_MAX );
		}
	}

	public function provide_migration_tool_visibility(): array {
		return [
			// A store that activates WooCommerce Subscriptions keeps the built-in subscriptions option on.
			'linked subscriptions, built-in subscriptions option on' => [ '1', 1, [ 'migrate_wcpay_subscriptions' ] ],
			'no linked subscriptions' => [ '0', 0, [] ],
		];
	}

	/**
	 * @dataProvider provide_migration_tool_visibility
	 */
	public function test_offers_the_migration_tool_only_for_subscriptions_linked_to_stripe_billing( string $built_in_option, int $linked_count, array $expected_tools ) {
		update_option( WC_Payments_Features::WCPAY_SUBSCRIPTIONS_FLAG_NAME, $built_in_option );
		$migrator = $this->getMockBuilder( WC_Payments_Subscriptions_Migrator::class )
			->setConstructorArgs( [ $this->mock_api_client ] )
			->onlyMethods( [ 'get_stripe_billing_subscription_count', 'is_migrating' ] )
			->getMock();
		$migrator->method( 'get_stripe_billing_subscription_count' )->willReturn( $linked_count );
		$migrator->method( 'is_migrating' )->willReturn( false );

		$this->assertSame( $expected_tools, array_keys( $migrator->add_manual_migration_tool( [] ) ) );
	}
}
