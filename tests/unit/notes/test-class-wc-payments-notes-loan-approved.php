<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName
/**
 * Class WC_Payments_Notes_Loan_Approved_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use WCPay\Constants\Currency_Code;

require_once WCPAY_ABSPATH . 'includes/notes/class-wc-payments-notes-loan-approved.php';

/**
 * Class WC_Payments_Notes_Loan_Approved_Test
 */
class WC_Payments_Notes_Loan_Approved_Test extends WCPAY_UnitTestCase {

	public function set_up() {
		parent::set_up();

		if ( ! version_compare( WC_VERSION, '4.4.0', '>=' ) ) {
			$this->markTestSkipped( 'The used WC components are not backward compatible' );
		}
	}

	public function test_get_note_generates_content_with_formatted_price() {
		$loan_info = new ReflectionProperty( WC_Payments_Notes_Loan_Approved::class, 'loan_info' );
		$loan_info->setAccessible( true );
		$previous_loan_info = $loan_info->getValue();

		try {
			WC_Payments_Notes_Loan_Approved::set_loan_details(
				[
					'details' => [
						'advance_amount'      => 1234567,
						'advance_paid_out_at' => 1700000000,
						'currency'            => Currency_Code::UNITED_STATES_DOLLAR,
					],
				]
			);

			$note = WC_Payments_Notes_Loan_Approved::get_note();
		} finally {
			$loan_info->setValue( null, $previous_loan_info );
		}

		$this->assertInstanceOf( \Automattic\WooCommerce\Admin\Notes\Note::class, $note );
		$this->assertStringContainsString( 'capital loan has been approved', $note->get_content() );
		$this->assertSame( 'wc-payments-notes-loan-approved', $note->get_name() );
	}
}
