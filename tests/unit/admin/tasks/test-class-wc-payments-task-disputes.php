<?php
/**
 * Class WC_Payments_Task_Disputes_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Country_Code;
use WooCommerce\Payments\Tasks\WC_Payments_Task_Disputes;

require_once WCPAY_ABSPATH . 'includes/admin/tasks/class-wc-payments-task-disputes.php';
/**
 * WC_Payments_Task_Disputes unit tests.
 */
class WC_Payments_Task_Disputes_Test extends WCPAY_UnitTestCase {
	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		// Mock the main class's cache service.
		$this->_cache     = WC_Payments::get_database_cache();
		$this->mock_cache = $this->createMock( WCPay\Database_Cache::class );
		WC_Payments::set_database_cache( $this->mock_cache );
	}

	public function tear_down() {
		// Restore the cache service in the main class.
		WC_Payments::set_database_cache( $this->_cache );

		parent::tear_down();
	}

	public function test_disputes_task_with_single_dispute_outside_7days() {
		$disputes_task        = new WC_Payments_Task_Disputes();
		$mock_active_disputes = [
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 2000,
				'currency'                => 'eur',
				'reason'                  => 'product_not_received',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+9 days' ) ),
			],
		];
		$this->mock_cache->method( 'get_or_add' )->willReturn(
			$mock_active_disputes
		);

		$this->assertEquals( false, $disputes_task->can_view() );
	}

	public function test_disputes_task_with_single_dispute_within_7days() {
		$deadline             = new DateTimeImmutable( '+5 days +12 hours', new DateTimeZone( 'UTC' ) );
		$mock_active_disputes = [
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 2000,
				'currency'                => 'eur',
				'reason'                  => 'product_not_received',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => $deadline->format( 'Y-m-d H:i:s' ),
			],
		];
		$this->mock_cache->method( 'get_or_add' )->willReturn(
			$mock_active_disputes
		);
		$disputes_task = new WC_Payments_Task_Disputes();

		$this->assertEquals( 'Respond to a dispute for 20,00 €', $disputes_task->get_title() );
		$deadline_local = $deadline->setTimezone( new DateTimeZone( 'Asia/Kolkata' ) )->format( 'F j, Y' );
		$this->assertSame( 'By ' . $deadline_local . ' – 5 days left to respond', $this->get_additional_info_with_site_format( $disputes_task, 'date_format', 'F j, Y' ) );
		$this->assertEquals( true, $disputes_task->can_view() );
	}

	public function test_disputes_task_with_single_dispute_within_24h() {
		$deadline             = new DateTimeImmutable( '+18 hours', new DateTimeZone( 'UTC' ) );
		$mock_active_disputes = [
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 2000,
				'currency'                => 'eur',
				'reason'                  => 'product_not_received',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => $deadline->format( 'Y-m-d H:i:s' ),
			],
		];
		$this->mock_cache->method( 'get_or_add' )->willReturn(
			$mock_active_disputes
		);
		$disputes_task = new WC_Payments_Task_Disputes();

		$this->assertEquals( 'Respond to a dispute for 20,00 € – Last day', $disputes_task->get_title() );
		$deadline_local = $deadline->setTimezone( new DateTimeZone( 'Asia/Kolkata' ) )->format( 'g:i A' );
		$this->assertSame( 'Respond today by ' . $deadline_local, $this->get_additional_info_with_site_format( $disputes_task, 'time_format', 'g:i A' ) );
		$this->assertEquals( true, $disputes_task->can_view() );
	}

	public function test_disputes_task_with_multiple_disputes_within_7days() {
		$mock_active_disputes = [
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 2000,
				'currency'                => 'eur',
				'reason'                  => 'product_not_received',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+6 days' ) ),
			],
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 1234,
				'currency'                => 'eur',
				'reason'                  => 'fraudulent',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'warning_needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+3 days' ) ),
			],
		];
		$this->mock_cache->method( 'get_or_add' )->willReturn(
			$mock_active_disputes
		);
		$disputes_task = new WC_Payments_Task_Disputes();

		$this->assertEquals( 'Respond to 2 active disputes for a total of 32,34 €', $disputes_task->get_title() );
		$this->assertEquals( 'Last week to respond to 2 of the disputes', $disputes_task->get_additional_info() );
		$this->assertEquals( true, $disputes_task->can_view() );
	}

	public function test_disputes_task_with_multiple_disputes_within_24h() {
		$mock_active_disputes = [
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 2000,
				'currency'                => 'eur',
				'reason'                  => 'product_not_received',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+23 hours' ) ),
			],
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 1234,
				'currency'                => 'usd',
				'reason'                  => 'fraudulent',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'warning_needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+23 hours' ) ),
			],
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 1000,
				'currency'                => 'usd',
				'reason'                  => 'fraudulent',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'warning_needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+9 days' ) ),
			],
		];
		$this->mock_cache->method( 'get_or_add' )->willReturn(
			$mock_active_disputes
		);
		$disputes_task = new WC_Payments_Task_Disputes();

		$this->assertEquals( 'Respond to 3 active disputes', $disputes_task->get_title() );
		$this->assertEquals( 'Final day to respond to 2 of the disputes', $disputes_task->get_additional_info() );
		$this->assertEquals( true, $disputes_task->can_view() );
	}

	/**
	 * Read the task's deadline using explicit store presentation settings.
	 *
	 * @param WC_Payments_Task_Disputes $task The task.
	 * @param string                   $option The site's date or time format option.
	 * @param string                   $format The display format.
	 */
	private function get_additional_info_with_site_format( WC_Payments_Task_Disputes $task, string $option, string $format ): string {
		$timezone = static fn () => 'Asia/Kolkata';
		$display  = static fn () => $format;
		add_filter( 'pre_option_timezone_string', $timezone );
		add_filter( 'pre_option_' . $option, $display );

		try {
			return $task->get_additional_info();
		} finally {
			remove_filter( 'pre_option_timezone_string', $timezone );
			remove_filter( 'pre_option_' . $option, $display );
		}
	}

	public function test_disputes_task_not_visible_when_cache_returns_null() {
		$this->mock_cache->method( 'get_or_add' )->willReturn( null );
		$disputes_task = new WC_Payments_Task_Disputes();

		$this->assertFalse( $disputes_task->can_view() );
		$this->assertSame( '', $disputes_task->get_title() );
	}

	public function test_disputes_task_with_multiple_disputes_within_7days_multicurrency() {
		$mock_active_disputes = [
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 2000,
				'currency'                => 'eur',
				'reason'                  => 'product_not_received',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+6 days' ) ),
			],
			[
				'wcpay_disputes_cache_id' => 21,
				'stripe_account_id'       => 'acct_abc',
				'dispute_id'              => 'dp_2',
				'charge_id'               => 'ch_2',
				'amount'                  => 1234,
				'currency'                => 'usd',
				'reason'                  => 'fraudulent',
				'source'                  => 'visa',
				'order_number'            => 14,
				'customer_name'           => 'customer',
				'customer_email'          => 'email@email.com',
				'customer_country'        => Country_Code::UNITED_STATES,
				'status'                  => 'warning_needs_response',
				'created'                 => gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) ),
				'due_by'                  => gmdate( 'Y-m-d H:i:s', strtotime( '+3 days' ) ),
			],
		];
		$this->mock_cache->method( 'get_or_add' )->willReturn(
			$mock_active_disputes
		);
		$disputes_task = new WC_Payments_Task_Disputes();

		$this->assertEquals( 'Respond to 2 active disputes', $disputes_task->get_title() );
		$this->assertEquals( 'Last week to respond to 2 of the disputes', $disputes_task->get_additional_info() );
		$this->assertEquals( true, $disputes_task->can_view() );
	}
}
