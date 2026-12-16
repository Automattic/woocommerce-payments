<?php
/**
 * Class Repair_Amazon_Pay_Zero_Transaction_Fees_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use PHPUnit\Framework\MockObject\MockObject;
use WCPay\Constants\Order_Mode;
use WCPay\Core\Server\Request\Get_Charge;
use WCPay\Core\Server\Request\List_Transactions_Without_Order_Info;
use WCPay\Exceptions\API_Exception;
use WCPay\Migrations\Repair_Amazon_Pay_Zero_Transaction_Fees;

/**
 * Repair_Amazon_Pay_Zero_Transaction_Fees unit tests.
 */
class Repair_Amazon_Pay_Zero_Transaction_Fees_Test extends WCPAY_UnitTestCase {

	/**
	 * Amazon Pay gateway ID stored on orders.
	 */
	const AMAZON_PAY = 'woocommerce_payments_amazon_pay';

	/**
	 * System under test.
	 *
	 * @var Repair_Amazon_Pay_Zero_Transaction_Fees
	 */
	private $repair;

	/**
	 * Mock account service.
	 *
	 * @var WC_Payments_Account&MockObject
	 */
	private $mock_account;

	/**
	 * Set up test.
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_account = $this->createMock( WC_Payments_Account::class );
		$this->mock_account->method( 'try_is_stripe_connected' )->willReturn( true );
		$this->mock_account->method( 'get_cached_account_data' )->willReturn( [ 'capabilities' => [ 'amazon_pay_payments' => 'active' ] ] );
		$this->repair = new Repair_Amazon_Pay_Zero_Transaction_Fees( $this->mock_account );

		delete_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION );
		delete_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION );
		as_unschedule_all_actions( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK );
	}

	/**
	 * Tear down test.
	 */
	public function tear_down() {
		delete_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION );
		delete_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION );
		as_unschedule_all_actions( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK );

		parent::tear_down();
	}

	/**
	 * Previous plugin versions that should, or should not, schedule the repair.
	 *
	 * @return array
	 */
	public function provider_previous_versions(): array {
		return [
			'upgrade from 11.3.0'   => [ '11.3.0', true ],
			'missing version'       => [ null, true ],
			'already on 11.4.0'     => [ '11.4.0', false ],
			'downgraded from later' => [ '11.5.0', false ],
		];
	}

	/**
	 * @dataProvider provider_previous_versions
	 *
	 * @param string|null $previous_version Stored plugin version.
	 * @param bool        $expected         Whether a batch is scheduled.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provider_previous_versions' )]
	public function test_maybe_migrate_schedules_only_when_upgrading_from_an_earlier_version( $previous_version, bool $expected ) {
		if ( null === $previous_version ) {
			delete_option( 'woocommerce_woocommerce_payments_version' );
		} else {
			update_option( 'woocommerce_woocommerce_payments_version', $previous_version );
		}

		$this->repair->maybe_migrate();

		$this->assertSame( $expected, as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_maybe_migrate_does_not_queue_a_second_batch() {
		update_option( 'woocommerce_woocommerce_payments_version', '11.3.0' );

		$this->repair->maybe_migrate();
		$this->repair->maybe_migrate();

		$pending = as_get_scheduled_actions(
			[
				'hook'   => Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK,
				'status' => ActionScheduler_Store::STATUS_PENDING,
			]
		);
		$this->assertCount( 1, $pending );
	}

	/**
	 * Site times of the upgrade, and when the first batch's window opens.
	 *
	 * @return array
	 */
	public function provider_upgrade_times(): array {
		return [
			'afternoon'           => [ '2026-12-16 15:00:00', '2026-12-17 01:00:00' ],
			'just after midnight' => [ '2026-12-16 00:30:00', '2026-12-16 01:00:00' ],
			'during the window'   => [ '2026-12-16 02:00:00', '2026-12-17 01:00:00' ],
		];
	}

	/**
	 * @dataProvider provider_upgrade_times
	 *
	 * @param string $upgraded_at   Site time of the upgrade.
	 * @param string $window_opens  Site time the first batch's window opens.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provider_upgrade_times' )]
	public function test_maybe_migrate_schedules_the_first_batch_in_the_coming_night( string $upgraded_at, string $window_opens ) {
		update_option( 'woocommerce_woocommerce_payments_version', '11.3.0' );
		update_option( 'timezone_string', 'Europe/Madrid' );
		$timezone = new DateTimeZone( 'Europe/Madrid' );
		$now      = ( new DateTimeImmutable( $upgraded_at, $timezone ) )->getTimestamp();
		$opens    = ( new DateTimeImmutable( $window_opens, $timezone ) )->getTimestamp();
		$repair   = new class( $this->mock_account, $now ) extends Repair_Amazon_Pay_Zero_Transaction_Fees {
			/**
			 * Fixed current time.
			 *
			 * @var int
			 */
			private $fixed_now;

			/**
			 * Constructor.
			 *
			 * @param WC_Payments_Account $account   Account service.
			 * @param int                 $fixed_now Fixed current time.
			 */
			public function __construct( WC_Payments_Account $account, int $fixed_now ) {
				parent::__construct( $account );
				$this->fixed_now = $fixed_now;
			}

			/**
			 * Fixed current time.
			 *
			 * @return int
			 */
			protected function now(): int {
				return $this->fixed_now;
			}
		};

		$repair->maybe_migrate();

		update_option( 'timezone_string', '' );
		$scheduled = as_next_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK );
		$this->assertGreaterThanOrEqual( $opens, $scheduled );
		$this->assertLessThan( $opens + 4 * HOUR_IN_SECONDS, $scheduled );
	}

	public function test_repair_order_writes_fee_and_net_at_capture_and_adds_a_note() {
		$order = $this->create_order();
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->assertSame( 'repaired', $this->repair->repair_order( $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertEquals( 0.65, $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertEquals( 11.35, $order->get_meta( '_wcpay_net' ) );
		$this->assertSame( 'USD', $order->get_meta( '_wcpay_transaction_fee_currency' ) );
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'corrected the transaction fee', $notes[0]->content );
		$this->assertStringContainsString( '0.65', $notes[0]->content );
		$this->assertStringContainsString( '11.35', $notes[0]->content );
	}

	/**
	 * Charges whose state moved on since capture, with the fee and net expected at capture.
	 *
	 * @return array
	 */
	public function provider_charges_changed_since_capture(): array {
		return [
			'refunded since capture' => [ $this->charge( 1200, 1135, [ 'net' => 0 ] ), 0.65, 11.35 ],
			'disputed since capture' => [ $this->charge( 1200, 1135, [ 'fee' => 1565 ] ), 0.65, 11.35 ],
			'partially captured'     => [ $this->charge( 1200, 941, [ 'amount_captured' => 1000 ] ), 0.59, 9.41 ],
			'cross-currency charge'  => [ $this->charge( 1200, 1040, [ 'fx_to_amount' => 1100 ] ), 0.60, 10.40 ],
			'cross-currency partial capture without a rate' => [
				$this->charge(
					1300,
					1235,
					[
						'amount_captured' => 1000,
						'charge_currency' => 'eur',
					]
				),
				0.65,
				12.35,
			],
			'tax on the fee'         => [ $this->charge( 1600, 1466, [ 'tax' => 22 ] ), 1.12, 14.66 ],
			'zero-decimal currency'  => [ $this->charge( 1200, 1135, [ 'currency' => 'jpy' ] ), 65.0, 1135.0 ],
		];
	}

	/**
	 * @dataProvider provider_charges_changed_since_capture
	 *
	 * @param array $charge       Charge from the platform.
	 * @param float $expected_fee Fee expected on the order.
	 * @param float $expected_net Net expected on the order.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provider_charges_changed_since_capture' )]
	public function test_repair_order_stores_values_at_capture( array $charge, float $expected_fee, float $expected_net ) {
		$order = $this->create_order();
		$this->mock_charge( $charge );

		$this->repair->repair_order( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertEqualsWithDelta( $expected_fee, (float) $order->get_meta( '_wcpay_transaction_fee' ), 0.0001 );
		$this->assertEqualsWithDelta( $expected_net, (float) $order->get_meta( '_wcpay_net' ), 0.0001 );
	}

	public function test_repair_order_stores_the_settlement_currency_for_a_cross_currency_charge() {
		$order = $this->create_order();
		$this->mock_charge(
			$this->charge(
				1200,
				1040,
				[
					'charge_currency' => 'eur',
					'fx_to_amount'    => 1100,
				]
			)
		);

		$this->repair->repair_order( $order );

		$this->assertSame( 'USD', wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee_currency' ) );
	}

	public function test_repair_order_leaves_an_order_whose_fee_is_no_longer_zero() {
		$order = $this->create_order( [ 'fee' => '0.65' ] );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->assertSame( 'unchanged', $this->repair->repair_order( $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '0.65', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertCount( 0, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	public function test_repair_order_leaves_an_order_without_a_stored_fee() {
		$order = $this->create_order();
		$order->delete_meta_data( '_wcpay_transaction_fee' );
		$order->save();
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->assertSame( 'unchanged', $this->repair->repair_order( wc_get_order( $order->get_id() ) ) );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
	}

	public function test_repair_order_leaves_a_genuine_zero_fee_alone() {
		$order = $this->create_order();
		$this->mock_charge( $this->charge( 1200, 1200 ) );

		$this->assertSame( 'unchanged', $this->repair->repair_order( $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '0', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '12', $order->get_meta( '_wcpay_net' ) );
		$this->assertCount( 0, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	public function test_repair_order_skips_a_charge_without_a_fee_breakdown() {
		$order = $this->create_order();
		$this->mock_charge(
			[
				'id'              => 'ch_123',
				'amount'          => 1200,
				'amount_captured' => 1200,
			]
		);

		$this->assertSame( 'skipped', $this->repair->repair_order( $order ) );
		$this->assertSame( '0', wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
	}

	public function test_repair_order_skips_an_order_paid_in_the_other_mode_without_reading_the_charge() {
		$other_mode = WC_Payments::mode()->is_test() ? Order_Mode::PRODUCTION : Order_Mode::TEST;
		$order      = $this->create_order( [ 'mode' => $other_mode ] );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->assertSame( 'skipped', $this->repair->repair_order( $order ) );
	}

	public function test_repair_order_leaves_the_order_untouched_when_the_charge_read_fails() {
		$order = $this->create_order();
		$this->mock_failed_charge();

		$this->assertSame( 'error', $this->repair->repair_order( $order ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '0', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '12', $order->get_meta( '_wcpay_net' ) );
	}

	public function test_process_batch_repairs_the_orders_of_listed_transactions() {
		$broken  = $this->create_order();
		$correct = $this->create_order( [ 'fee' => '0.65' ] );
		$card    = $this->create_order( [ 'method' => 'woocommerce_payments' ] );
		$this->mock_amazon_pay_transactions( [ $this->transaction( $broken ), $this->transaction( $correct ) ] );
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->repair->process_batch();

		$this->assertEquals( 0.65, wc_get_order( $broken->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '0.65', wc_get_order( $correct->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '0', wc_get_order( $card->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 2, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertTrue( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	/**
	 * Listed transactions whose order the batch must not touch.
	 *
	 * @return array
	 */
	public function provider_transactions_without_their_order(): array {
		return [
			'no order ID'                => [ [ 'order_id' => null ] ],
			'no charge ID'               => [ [ 'charge_id' => null ] ],
			'order holds another charge' => [ [ 'charge_id' => 'ch_other' ] ],
			'order deleted'              => [ [ 'order_id' => 999999 ] ],
		];
	}

	/**
	 * @dataProvider provider_transactions_without_their_order
	 *
	 * @param array $overrides Fields to override on the listed transaction.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provider_transactions_without_their_order' )]
	public function test_process_batch_skips_a_transaction_without_its_order( array $overrides ) {
		$order = $this->create_order();
		$this->mock_amazon_pay_transactions( [ array_merge( $this->transaction( $order ), $overrides ) ] );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->repair->process_batch();

		$this->assertSame( '0', wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 1, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
	}

	public function test_process_batch_requests_the_page_after_the_transactions_already_processed() {
		$order = $this->create_order();
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 40 );
		$this->mock_amazon_pay_transactions( [ $this->transaction( $order ) ], 3 );
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->repair->process_batch();

		$this->assertEquals( 0.65, wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 41, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
	}

	public function test_process_batch_skips_the_rows_of_its_page_already_processed() {
		$done = $this->create_order( [ 'charge_id' => 'ch_done' ] );
		$next = $this->create_order();
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 21 );
		$this->mock_amazon_pay_transactions( [ $this->transaction( $done ), $this->transaction( $next ) ], 2 );
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->repair->process_batch();

		$this->assertSame( '0', wc_get_order( $done->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertEquals( 0.65, wc_get_order( $next->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 22, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
	}

	public function test_process_batch_carries_on_after_a_failed_read_and_schedules_the_next_batch() {
		$failing  = $this->create_order();
		$repaired = $this->create_order();
		$this->mock_amazon_pay_transactions( [ $this->transaction( $failing ), $this->transaction( $repaired ) ] );
		$this->mock_failed_charge();
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->repair->process_batch();

		$this->assertSame( '0', wc_get_order( $failing->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertEquals( 0.65, wc_get_order( $repaired->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 2, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertTrue( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_finishes_when_the_list_has_no_more_transactions() {
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 20 );
		$this->mock_amazon_pay_transactions( [], 2 );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->repair->process_batch();

		$this->assertFalse( get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertFalse( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_retries_later_when_the_connection_check_fails() {
		$account = $this->createMock( WC_Payments_Account::class );
		$account->method( 'try_is_stripe_connected' )->willThrowException( new Exception( 'Failed to detect connection status' ) );
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 5 );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		( new Repair_Amazon_Pay_Zero_Transaction_Fees( $account ) )->process_batch();

		$this->assertSame( 5, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertSame( 1, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION ) );
		$this->assertTrue( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_gives_up_after_the_last_retry() {
		$account = $this->createMock( WC_Payments_Account::class );
		$account->method( 'try_is_stripe_connected' )->willThrowException( new Exception( 'Failed to detect connection status' ) );
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 5 );
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION, Repair_Amazon_Pay_Zero_Transaction_Fees::MAX_RETRIES );

		( new Repair_Amazon_Pay_Zero_Transaction_Fees( $account ) )->process_batch();

		$this->assertFalse( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
		$this->assertFalse( get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertFalse( get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION ) );
	}

	public function test_process_batch_resets_the_retry_count_once_the_list_request_succeeds() {
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION, 3 );
		$order = $this->create_order();
		$this->mock_amazon_pay_transactions( [ $this->transaction( $order ) ] );
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->repair->process_batch();

		$this->assertFalse( get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION ) );
	}

	/**
	 * Account data, and whether the batch lists transactions for it.
	 *
	 * @return array
	 */
	public function provider_amazon_pay_capability(): array {
		return [
			'never requested'      => [ [ 'capabilities' => [ 'card_payments' => 'active' ] ], false ],
			'unrequested'          => [ [ 'capabilities' => [ 'amazon_pay_payments' => 'unrequested' ] ], false ],
			'no capabilities'      => [ [ 'id' => 'acct_123' ], false ],
			'active'               => [ [ 'capabilities' => [ 'amazon_pay_payments' => 'active' ] ], true ],
			'turned off by seller' => [ [ 'capabilities' => [ 'amazon_pay_payments' => 'disabled' ] ], true ],
			'pending verification' => [ [ 'capabilities' => [ 'amazon_pay_payments' => 'pending_verification' ] ], true ],
		];
	}

	/**
	 * @dataProvider provider_amazon_pay_capability
	 *
	 * @param array $account_data Cached account data.
	 * @param bool  $runs         Whether the batch lists transactions and repairs orders.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provider_amazon_pay_capability' )]
	public function test_process_batch_lists_transactions_only_when_the_account_requested_amazon_pay( array $account_data, bool $runs ) {
		$account = $this->createMock( WC_Payments_Account::class );
		$account->method( 'try_is_stripe_connected' )->willReturn( true );
		$account->method( 'get_cached_account_data' )->willReturn( $account_data );
		$order = $this->create_order();
		if ( $runs ) {
			$this->mock_amazon_pay_transactions( [ $this->transaction( $order ) ] );
			$this->mock_charge( $this->charge( 1200, 1135 ) );
		} else {
			$this->mock_wcpay_request( List_Transactions_Without_Order_Info::class, 0 );
			$this->mock_wcpay_request( Get_Charge::class, 0 );
		}

		( new Repair_Amazon_Pay_Zero_Transaction_Fees( $account ) )->process_batch();

		$this->assertEquals( $runs ? 0.65 : 0, wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( $runs, as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_finishes_when_the_account_took_no_amazon_pay_payments() {
		$order = $this->create_order();
		$this->mock_amazon_pay_transactions( [] );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->repair->process_batch();

		$this->assertSame( '0', wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertFalse( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	/**
	 * Failures of the transactions request.
	 *
	 * @return array
	 */
	public function provider_transactions_failures(): array {
		return [
			'API error'             => [ new API_Exception( 'Server error', 'server_error', 500 ) ],
			'unexpected body shape' => [ new TypeError( 'Cannot access offset of type string on string' ) ],
		];
	}

	/**
	 * @dataProvider provider_transactions_failures
	 *
	 * @param Throwable $failure What the request throws.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provider_transactions_failures' )]
	public function test_process_batch_keeps_its_place_and_retries_in_an_hour_when_the_transactions_request_fails( Throwable $failure ) {
		$order = $this->create_order();
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 5 );
		$request = $this->mock_wcpay_request( List_Transactions_Without_Order_Info::class );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( $failure );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		$this->repair->process_batch();

		$this->assertSame( '0', wc_get_order( $order->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 5, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertSame( 1, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION ) );
		$this->assertGreaterThanOrEqual( time() + HOUR_IN_SECONDS - 60, as_next_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_carries_on_after_an_error_in_one_order() {
		$failing  = $this->create_order();
		$repaired = $this->create_order();
		$this->mock_amazon_pay_transactions( [ $this->transaction( $failing ), $this->transaction( $repaired ) ] );
		$request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_123' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new Error( 'Unexpected failure' ) );
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$this->repair->process_batch();

		$this->assertSame( '0', wc_get_order( $failing->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertEquals( 0.65, wc_get_order( $repaired->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertTrue( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_stops_early_when_out_of_time_and_counts_only_the_transactions_done() {
		$first  = $this->create_order();
		$second = $this->create_order();
		$repair = new class( $this->mock_account ) extends Repair_Amazon_Pay_Zero_Transaction_Fees {
			/**
			 * Out of time once the first order is done.
			 *
			 * @return bool
			 */
			protected function has_time_left(): bool {
				return false;
			}
		};
		$this->mock_amazon_pay_transactions( [ $this->transaction( $first ), $this->transaction( $second ) ] );
		$this->mock_charge( $this->charge( 1200, 1135 ) );

		$repair->process_batch();

		$this->assertEquals( 0.65, wc_get_order( $first->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '0', wc_get_order( $second->get_id() )->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( 1, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertTrue( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_process_batch_stops_without_moving_the_cursor_when_disconnected() {
		$account = $this->createMock( WC_Payments_Account::class );
		$account->method( 'try_is_stripe_connected' )->willReturn( false );
		$this->create_order();
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION, 5 );
		update_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION, 3 );
		$this->mock_wcpay_request( Get_Charge::class, 0 );

		( new Repair_Amazon_Pay_Zero_Transaction_Fees( $account ) )->process_batch();

		$this->assertSame( 5, (int) get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::PROCESSED_OPTION ) );
		$this->assertFalse( get_option( Repair_Amazon_Pay_Zero_Transaction_Fees::RETRIES_OPTION ) );
		$this->assertFalse( as_has_scheduled_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK ) );
	}

	public function test_init_registers_the_batch_handler() {
		$this->repair->init();

		$this->assertNotFalse( has_action( Repair_Amazon_Pay_Zero_Transaction_Fees::ACTION_HOOK, [ $this->repair, 'process_batch' ] ) );
	}

	/**
	 * Create an order; the defaults describe a broken Amazon Pay order.
	 *
	 * @param array $args Overrides: method, fee, charge_id, date, mode.
	 * @return WC_Order
	 */
	private function create_order( array $args = [] ): WC_Order {
		$args = array_merge(
			[
				'method'    => self::AMAZON_PAY,
				'fee'       => '0',
				'charge_id' => 'ch_123',
				'date'      => '2026-07-01 12:00:00',
				'mode'      => WC_Payments::mode()->is_test() ? Order_Mode::TEST : Order_Mode::PRODUCTION,
			],
			$args
		);

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $args['method'] );
		$order->set_date_created( $args['date'] );
		$order->update_meta_data( '_wcpay_transaction_fee', $args['fee'] );
		$order->update_meta_data( '_wcpay_net', '12' );
		$order->update_meta_data( '_charge_id', $args['charge_id'] );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, $args['mode'] );
		$order->save();

		return $order;
	}

	/**
	 * Build a charge as `/charges/{id}` returns it.
	 *
	 * @param int   $gross       `totals.gross`, the authorized amount.
	 * @param int   $capture_net `totals.capture_net`.
	 * @param array $overrides   amount_captured, fee, tax, net, fx_to_amount, currency, charge_currency.
	 * @return array
	 */
	private function charge( int $gross, int $capture_net, array $overrides = [] ): array {
		$currency  = $overrides['currency'] ?? 'usd';
		$breakdown = [
			'totals' => [
				'fee'         => [
					'amount'   => $overrides['fee'] ?? ( $gross - $capture_net - ( $overrides['tax'] ?? 0 ) ),
					'currency' => $currency,
				],
				'tax'         => [
					'amount'   => $overrides['tax'] ?? 0,
					'currency' => $currency,
				],
				'net'         => [
					'amount'   => $overrides['net'] ?? $capture_net,
					'currency' => $currency,
				],
				'capture_net' => [
					'amount'   => $capture_net,
					'currency' => $currency,
				],
				'gross'       => [
					'amount'   => $gross,
					'currency' => $currency,
				],
			],
		];
		if ( isset( $overrides['fx_to_amount'] ) ) {
			$breakdown['fx'] = [ 'to_amount' => $overrides['fx_to_amount'] ];
		}

		return [
			'id'               => 'ch_123',
			'currency'         => $overrides['charge_currency'] ?? $currency,
			'amount'           => $gross,
			'amount_captured'  => $overrides['amount_captured'] ?? $gross,
			'fee_breakdown_v1' => $breakdown,
		];
	}

	/**
	 * Expect one charge read that returns the given charge.
	 *
	 * @param array $charge The charge.
	 */
	private function mock_charge( array $charge ): void {
		$request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_123' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $charge );
	}

	/**
	 * A transaction as the platform lists it for the order.
	 *
	 * @param WC_Order $order The order.
	 * @return array
	 */
	private function transaction( WC_Order $order ): array {
		return [
			'transaction_id' => 'txn_' . $order->get_id(),
			'charge_id'      => $order->get_meta( '_charge_id' ),
			'order_id'       => $order->get_id(),
		];
	}

	/**
	 * Expect one request for a page of Amazon Pay transactions since the cutoff.
	 *
	 * @param array[] $transactions Transactions on the page.
	 * @param int     $page         Page number expected.
	 */
	private function mock_amazon_pay_transactions( array $transactions, int $page = 1 ): void {
		$request = $this->mock_wcpay_request( List_Transactions_Without_Order_Info::class, 1, null, [ 'data' => $transactions ] );
		$request->expects( $this->once() )->method( 'set_page' )->with( $page );
		$request->expects( $this->once() )->method( 'set_page_size' )->with( 20 );
		$request->expects( $this->once() )->method( 'set_sort_by' )->with( 'date' );
		$request->expects( $this->once() )->method( 'set_sort_direction' )->with( 'asc' );
		$request->expects( $this->once() )
			->method( 'set_filters' )
			->with(
				[
					'source_is'  => 'amazon_pay',
					'type_is_in' => [ 'charge', 'payment' ],
					'date_after' => '2026-05-04 00:00:00',
				]
			);
	}

	/**
	 * Expect one charge read that fails.
	 */
	private function mock_failed_charge(): void {
		$request = $this->mock_wcpay_request( Get_Charge::class, 1, 'ch_123' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willThrowException( new API_Exception( 'Server error', 'server_error', 500 ) );
	}
}
