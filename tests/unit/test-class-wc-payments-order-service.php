<?php
/**
 * Class WC_Payments_Order_Service_Test
 *
 * @package WooCommerce\Payments\Tests
 */

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;
use WCPay\Constants\Currency_Code;
use WCPay\Constants\Fraud_Meta_Box_Type;
use WCPay\Constants\Order_Status;
use WCPay\Constants\Intent_Status;
use WCPay\Constants\Order_Mode;
use WCPay\Constants\Payment_Method;
use WCPay\Fraud_Prevention\Fraud_Risk_Tools;
use WCPay\Fraud_Prevention\Models\Rule;
use WCPay\Constants\Refund_Status;
use WCPay\Constants\Refund_Failure_Reason;
use WCPay\Core\Server\Request\Cancel_Intention;
use WCPay\Exceptions\API_Exception;
use WCPay\Core\Server\Request\Get_Intention;
use WCPay\Core\Server\Request\Capture_Intention;
use WCPay\Internal\Service\Level3Service;

/**
 * WC_Payments_Order_Service unit tests.
 */
class WC_Payments_Order_Service_Test extends WCPAY_UnitTestCase {

	/**
	 * Customer ID stored on orders in the payment details tests.
	 */
	const PAYMENT_DETAILS_CUSTOMER_ID = 'cus_test_payment_details';

	/**
	 * Payment method ID stored on orders in the payment details tests.
	 */
	const PAYMENT_DETAILS_PAYMENT_METHOD_ID = 'pm_test_payment_details';

	/**
	 * Intent ID stored on orders in the payment details tests.
	 */
	const PAYMENT_DETAILS_INTENT_ID = 'pi_test_payment_details';

	/**
	 * Setup intent ID a zero-amount WooPayments attempt stores as the order's intent.
	 */
	const PAYMENT_DETAILS_SETUP_INTENT_ID = 'seti_test_payment_details';

	/**
	 * Intent ID of a WooPayments payment started after another gateway took the order over.
	 */
	const LATER_PAYMENT_INTENT_ID = 'pi_test_later_payment';

	/**
	 * Intent ID of a WooPayments attempt from before the takeover that the order no longer named by then.
	 */
	const OLDER_ATTEMPT_INTENT_ID = 'pi_test_older_attempt';

	/**
	 * Intent ID of a WooPayments attempt started after the takeover that a further retry replaced on the order.
	 */
	const REPLACED_ATTEMPT_INTENT_ID = 'pi_test_replaced_attempt';

	/**
	 * Intent ID of a card reader payment captured on the order while the pay-for-order page was paying it.
	 */
	const CARD_READER_INTENT_ID = 'pi_test_card_reader';

	/**
	 * Intent ID of a WooPayments attempt another request started on the order while the pay-for-order page
	 * was paying it, as a retry in another tab does.
	 */
	const RETRY_ATTEMPT_INTENT_ID = 'pi_test_retry_attempt';

	/**
	 * The status an in-person payment stores on the order when it is attached, before its capture.
	 */
	const IN_PERSON_INTENT_STATUS = 'requires_capture';

	/**
	 * Mode a WooPayments attempt records with the payment details.
	 */
	const PAYMENT_DETAILS_MODE = 'test';

	/**
	 * Gateway ID of WooCommerce Stripe, which stores `_stripe_customer_id` on its own orders.
	 */
	const OTHER_STRIPE_GATEWAY_ID = 'stripe';

	/**
	 * Intent of a payment that completes after the order was paid with another WooPayments payment.
	 */
	const LATE_PAYMENT_INTENT_ID = 'pi_test_late_payment';

	/**
	 * A stored intent status that is not terminal and is not what a cancelled order ends up with.
	 */
	const STORED_STATUS_BEFORE_THE_CANCEL = 'requires_confirmation';

	/**
	 * Fee stored with an authorization.
	 */
	const AUTHORIZATION_FEE = '0.74';

	/**
	 * Currency of the fee stored with an authorization.
	 */
	const AUTHORIZATION_FEE_CURRENCY = 'USD';

	/**
	 * A gateway other than WooPayments, such as one that takes over an order from an earlier attempt.
	 */
	const OTHER_GATEWAY_ID = 'cod';

	/**
	 * An error notice that stops the pay-for-order page before it calls a gateway.
	 */
	const PAY_ACTION_ERROR_NOTICE = 'The form check failed.';

	/**
	 * A notice that is not an error, which the pay-for-order page pays through.
	 */
	const PAY_ACTION_SUCCESS_NOTICE = 'Your address was updated.';

	/**
	 * Customer ID another gateway stores under `_stripe_customer_id`.
	 */
	const OTHER_GATEWAY_CUSTOMER_ID = 'cus_test_other_gateway';

	/**
	 * The status a WooPayments attempt stored on the order before another gateway took it over.
	 */
	const EARLIER_ATTEMPT_INTENT_STATUS = 'requires_action';

	/**
	 * The charge whose payment method details that attempt stored.
	 */
	const EARLIER_ATTEMPT_CHARGE_ID = 'ch_test_earlier_attempt';

	/**
	 * The status a WooPayments attempt stores when its 3DS step failed.
	 */
	const FAILED_ATTEMPT_INTENT_STATUS = 'requires_payment_method';

	/**
	 * Transaction ID another gateway sets on the order.
	 */
	const OTHER_GATEWAY_TRANSACTION_ID = 'txn_test_other_gateway';

	/**
	 * When an earlier takeover happened, as stored in the mark.
	 */
	const EARLIER_TAKEOVER_AT = '1700000000';

	/**
	 * Gateway ID of WooCommerce's direct bank transfer.
	 */
	const BANK_TRANSFER_GATEWAY_ID = 'bacs';

	/**
	 * Intent ID of a payment that completed an order the merchant then closed.
	 */
	const REPEATED_INTENT_ID = 'pi_test_repeated';

	/**
	 * Intent ID of a later payment for an order an earlier payment completed.
	 */
	const NEW_PAYMENT_INTENT_ID = 'pi_test_new_payment';

	/**
	 * English text of the payment success note, as passed to `__()`.
	 */
	const PAYMENT_SUCCESS_NOTE_TEXT = 'A payment of %1$s was <strong>successfully charged</strong> using %2$s (<a>%3$s</a>).';

	/**
	 * Stand-in German translation of the payment success note.
	 */
	const PAYMENT_SUCCESS_NOTE_GERMAN = 'Eine Zahlung von %1$s wurde mit %2$s <strong>erfolgreich belastet</strong> (<a>%3$s</a>).';

	/**
	 * Intent ID of a WooPayments authorization that hasn't been captured yet.
	 */
	const OPEN_AUTHORIZATION_INTENT_ID = 'pi_test_open_authorization';

	/**
	 * Charge ID of a WooPayments authorization that hasn't been captured yet.
	 */
	const OPEN_AUTHORIZATION_CHARGE_ID = 'ch_test_open_authorization';

	/**
	 * Amount, in cents, of an authorization taken before the merchant edited the order.
	 */
	const AUTHORIZED_AMOUNT = 1200;

	/**
	 * Order total after the merchant removed an item from an authorized order.
	 */
	const REDUCED_ORDER_TOTAL = 10.00;

	/**
	 * Order total equal to AUTHORIZED_AMOUNT.
	 */
	const AUTHORIZED_ORDER_TOTAL = 12.00;

	/**
	 * Order total after the merchant added an item to an order while its payment was being authorized.
	 */
	const RAISED_ORDER_TOTAL = 15.00;

	/**
	 * Level 3 data built from the order when it is captured.
	 */
	const ORDER_LEVEL3_DATA = [ 'line_items' => [ [ 'product_description' => 'Edited order line' ] ] ];

	/**
	 * Gateway ID of Amazon Pay orders.
	 */
	const AMAZON_PAY_GATEWAY_ID = WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . Payment_Method::AMAZON_PAY;

	/**
	 * Intent ID of the payment the Fee details note tests write a note for.
	 */
	const FEE_NOTE_INTENT_ID = 'pi_test_fee_note';

	/**
	 * Intent ID of a later payment on the same order.
	 */
	const FEE_NOTE_OTHER_INTENT_ID = 'pi_test_fee_note_other';

	/**
	 * Intent ID of a $0 order completed from a SetupIntent.
	 */
	const FEE_NOTE_SETUP_INTENT_ID = 'seti_test_fee_note';

	/**
	 * Payment method details of a card-funded Amazon Pay charge, whose fee the platform never refunds.
	 */
	const CARD_FUNDED_AMAZON_PAY_DETAILS = [
		'type'       => 'amazon_pay',
		'amazon_pay' => [ 'funding' => [ 'type' => 'card' ] ],
	];

	/**
	 * Payment method details of a Link charge.
	 */
	const LINK_PAYMENT_METHOD_DETAILS = [
		'type' => 'link',
		'link' => [ 'country' => 'US' ],
	];

	/**
	 * Intent of a Link authorization that later expired.
	 */
	const LINK_ATTEMPT_INTENT_ID = 'pi_test_link_attempt';

	/**
	 * Intent of a card retry on the same order.
	 */
	const CARD_RETRY_INTENT_ID = 'pi_test_card_retry';

	/**
	 * A timeline captured event, as the platform reports it once WooPayments has refunded its fee.
	 */
	const FEE_NOTE_CAPTURED_EVENT = [
		'type'                => 'captured',
		'amount'              => 1500,
		'amount_captured'     => 1500,
		'fee'                 => 74,
		'fee_rates'           => [
			'percentage'     => 0.029,
			'fixed'          => 30,
			'fixed_currency' => 'USD',
			'history'        => [
				[
					'type'            => 'base',
					'percentage_rate' => 0.029,
					'fixed_rate'      => 30,
					'currency'        => 'usd',
				],
			],
		],
		'currency'            => 'USD',
		'datetime'            => 1651997740,
		'deposit'             => null,
		'transaction_id'      => 'txn_test_fee_note',
		'transaction_details' => [
			'customer_currency'        => 'USD',
			'customer_amount'          => 1500,
			'customer_amount_captured' => 1500,
			'customer_fee'             => 74,
			'store_currency'           => 'USD',
			'store_amount'             => 1500,
			'store_amount_captured'    => 1500,
			'store_fee'                => 74,
		],
	];

	/**
	 * System under test.
	 *
	 * @var WC_Payments_Order_Service
	 */
	private $order_service;

	/**
	 * WC_Order.
	 *
	 * @var WC_Order
	 */
	private $order;

	/**
	 * Tax rate ID and previous tax options from `create_taxed_order()`, restored in tear_down.
	 *
	 * @var array|null
	 */
	private $taxed_order_state;

	/**
	 * The locale switcher a test replaced to make more languages available, restored after the test.
	 *
	 * @var WP_Locale_Switcher|null
	 */
	private $original_locale_switcher;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		$this->order_service = new WC_Payments_Order_Service( $this->createMock( WC_Payments_API_Client::class ) );
		$this->order         = new WC_Order();
		$this->order->set_status( Order_Status::PENDING );
		$this->order->set_customer_id( 1 );
		$this->order->set_currency( get_woocommerce_currency() );
		$this->order->set_total( '50' );
		$this->order->set_created_via( 'checkout' );
		$this->order->set_cart_hash( 'test_cart_hash' );

		$gateway = WC_Payments::get_gateway();
		$this->order->set_payment_method( $gateway->id );
		$this->order->set_payment_method_title( $gateway->get_title() );
		$this->order->save();
	}

	/**
	 * Give the saved order a product that still requires fulfillment after payment.
	 */
	private function add_physical_product_to_order(): void {
		$this->order->add_product( WC_Helper_Product::create_simple_product(), 4 );
	}

	public function tear_down() {
		if ( null !== $this->taxed_order_state ) {
			WC_Tax::_delete_tax_rate( $this->taxed_order_state['rate_id'] );
			update_option( 'woocommerce_calc_taxes', $this->taxed_order_state['calc_taxes'] );
			update_option( 'woocommerce_tax_round_at_subtotal', $this->taxed_order_state['round_at_subtotal'] );
			$this->taxed_order_state = null;
		}
		if ( null !== $this->original_locale_switcher ) {
			$GLOBALS['wp_locale_switcher'] = $this->original_locale_switcher;
		}
		wcpay_get_test_container()->reset_all_replacements();
		as_unschedule_all_actions( 'wcpay_add_fee_breakdown_to_order_notes' );
		as_unschedule_all_actions( 'wcpay_add_fee_breakdown_to_order_notes_fallback' );
		WC_Payments::get_action_scheduler_service()->reset_scheduled_in_request();
		parent::tear_down();
	}

	/**
	 * Only orders are completed from an intent, never a subscription.
	 */
	public function test_update_order_status_from_intent_skips_subscriptions() {
		// A succeeded intent that would otherwise mark the order paid, on an order reported as a subscription.
		$intent = WC_Helper_Intention::create_intention();
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$order_id       = $this->order->get_id();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $order_id ] );

		WC_Subscriptions::set_wcs_is_subscription(
			function ( $order ) use ( $order_id ) {
				return $order instanceof WC_Order && $order->get_id() === $order_id;
			}
		);

		// Act.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: nothing was completed. No transaction id, no intent status, status and notes unchanged.
		$this->assertSame( '', $this->order->get_transaction_id() );
		$this->assertSame( '', $this->order_service->get_intention_status_for_order( $this->order ) );
		$this->assertSame( Order_Status::ON_HOLD, wc_get_order( $order_id )->get_status() );
		$this->assertEquals( $expected_notes, wc_get_order_notes( [ 'order_id' => $order_id ] ) );

		WC_Subscriptions::set_wcs_is_subscription( null );
	}

	/**
	 * Private method of `order_prepared_for_processing` stops processing if order passed isn't an order.
	 */
	public function test_order_status_not_updated_if_order_is_invalid() {
		// Arrange: Create intent, get expected notes.
		$intent         = WC_Helper_Intention::create_intention();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the payment/order complete. Get updated notes.
		$this->order_service->update_order_status_from_intent( 'fake_order', $intent );

		// Assert: Check to make sure the intent/transaction id and intent_status meta were not set.
		$this->assertEquals( '', $this->order->get_transaction_id() );
		$this->assertEquals( '', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Check that the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );
	}

	/**
	 * Private method of `order_prepared_for_processing` stops processing if order already paid.
	 */
	public function test_order_status_not_updated_if_order_paid() {
		// Arrange: Create intent. Set the order status to processing, default is pending. Get expected notes.
		$intent = WC_Helper_Intention::create_intention();
		$this->order->set_status( Order_Status::PROCESSING );
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the payment/order complete.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent/transaction id and intent_status meta were not set.
		$this->assertEquals( '', $this->order->get_transaction_id() );
		$this->assertEquals( '', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Check that the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );
	}

	/**
	 * Private method of `order_prepared_for_processing` stops processing if order is locked.
	 */
	public function test_order_status_not_updated_if_order_locked() {
		// Arrange: Create intent. Lock the order. Get expected notes.
		$intent         = WC_Helper_Intention::create_intention();
		$transient_name = 'wcpay_processing_intent_' . $this->order->get_id();
		set_transient( $transient_name, $intent->get_id(), 5 * MINUTE_IN_SECONDS );
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the payment/order complete. Get updated notes.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent/transaction id and intent_status meta were not set.
		$this->assertEquals( '', $this->order->get_transaction_id() );
		$this->assertEquals( '', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Check that the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );
	}

	/**
	 * Tests if the order is marked completed correctly.
	 * Public method update_order_status_from_intent calls private method mark_payment_completed.
	 *
	 * @dataProvider mark_payment_completed_provider
	 */
	public function test_mark_payment_completed( $order_status, $intent_args, $expected_note_old, $expected_note_new, $expected_fraud_outcome, $expected_fraud_meta_box ) {
		// Arrange: Create intention with proper outcome status, update order status if needed.
		$this->add_physical_product_to_order();
		$intent = WC_Helper_Intention::create_intention( $intent_args );
		if ( $order_status ) {
			$this->order->set_status( $order_status );
			$this->order->save();
		}

		// Act: Attempt to mark the payment/order complete.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent/transaction id was set, and that intent_status meta was set.
		$this->assertEquals( $intent->get_id(), $this->order->get_transaction_id() );
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and meta box type were set correctly.
		$this->assertEquals( $expected_fraud_outcome, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to a paid status.
		$this->assertTrue( $this->order->has_status( wc_get_is_paid_statuses() ) );

		// Assert: Check that the notes were updated.
		$notes         = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$expected_note = version_compare( constant( 'WC_VERSION' ), '10.4', '>=' ) ? $expected_note_new : $expected_note_old;
		$this->assertStringContainsString( $expected_note, $notes[1]->content );
		$this->assertStringContainsString( 'successfully charged</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
	}

	public function mark_payment_completed_provider() {
		return [
			'mark_complete_no_fraud_outcome_no_pmtype'   => [
				'order_status'            => false,
				'intent_args'             => [],
				'expected_note_old'       => 'Pending payment to Processing',
				'expected_note_new'       => 'Payment via Card (pi_mock)',
				'expected_fraud_outcome'  => false,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::NOT_CARD,
			],
			'mark_complete_no_fraud_outcome_pmtype_card' => [
				'order_status'            => false,
				'intent_args'             => [
					'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
				],
				'expected_note_old'       => 'Pending payment to Processing',
				'expected_note_new'       => 'Payment via Card (pi_mock)',
				'expected_fraud_outcome'  => false,
				'expected_fraud_meta_box' => false,
			],
			'mark_complete_fraud_outcome_allow'          => [
				'order_status'            => false,
				'intent_args'             => [
					'metadata'               => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_ALLOW,
					],
					'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
				],
				'expected_note_old'       => 'Pending payment to Processing',
				'expected_note_new'       => 'Payment via Card (pi_mock)',
				'expected_fraud_outcome'  => Rule::FRAUD_OUTCOME_ALLOW,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::ALLOW,
			],
			'mark_complete_fraud_outcome_review'         => [
				'order_status'            => Order_Status::ON_HOLD,
				'intent_args'             => [
					'metadata'               => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_ALLOW,
					],
					'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
				],
				'expected_note_old'       => 'On hold to Processing',
				'expected_note_new'       => 'Payment via Card (pi_mock)',
				'expected_fraud_outcome'  => Rule::FRAUD_OUTCOME_ALLOW,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::REVIEW_ALLOWED,
			],
		];
	}

	public function test_order_is_held_when_intent_amount_does_not_match_order_total() {
		$this->order->set_total( 25.19 );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount' => 2267,
				'status' => Intent_Status::SUCCEEDED,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		// The payment_intent.succeeded webhook replays the same intent after the checkout request.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertStringContainsString( '22.67', $notes[0]->content );
		$this->assertStringContainsString( '25.19', $notes[0]->content );
		$this->assertCount( count( $notes ), wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );
	}

	public function test_order_is_held_when_intent_currency_does_not_match_order_currency() {
		$this->order->set_currency( 'CAD' );
		$this->order->set_total( 25.19 );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount'   => 2519,
				'currency' => 'usd',
				'status'   => Intent_Status::SUCCEEDED,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes     = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$note_text = wp_strip_all_tags( html_entity_decode( $notes[0]->content ) );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertStringContainsString( 'A payment of $25.19 USD', $note_text );
		$this->assertStringContainsString( 'the order total is $25.19 CAD', $note_text );
	}

	public function test_partial_capture_completes_order_despite_amount_below_order_total() {
		$this->add_physical_product_to_order();
		$this->order->set_total( 25.19 );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount' => 2000,
				'status' => Intent_Status::SUCCEEDED,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertSame( 'processing', $this->order->get_status() );
	}

	public function test_order_is_completed_when_intent_amount_matches_order_total() {
		$this->add_physical_product_to_order();
		$this->order->set_total( 25.19 );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount' => 2519,
				'status' => Intent_Status::SUCCEEDED,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertSame( 'processing', $this->order->get_status() );
	}

	/**
	 * A successful payment processed while the order was in test mode should produce a
	 * persistent order note that flags the test mode and clarifies no funds were collected.
	 */
	public function test_mark_payment_completed_adds_test_mode_note_when_order_in_test_mode() {
		// Arrange: Mark the order as having been paid in test mode (as the gateway does at process time).
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention();

		// Act: Mark the payment/order complete.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: The most recent note flags test mode and that no real funds were collected.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'test mode', $notes[0]->content );
		$this->assertStringContainsString( 'No real funds were collected', $notes[0]->content );
		// Assert: The transaction link is preserved.
		$this->assertStringContainsString( 'pi_mock', $notes[0]->content );
		// Assert: The transaction URL is well-formed — path must contain the real slash-separated
		// path, not the corrupted "0.000000" that sprintf produces when %2F is misread as a
		// printf float specifier (%2F → 0.000000).
		$this->assertStringContainsString( 'path=%2Fpayments%2Ftransactions%2Fdetails', $notes[0]->content );
		$this->assertStringNotContainsString( '0.000000', $notes[0]->content );
		// Assert: It does NOT use the standard "successfully charged" wording.
		$this->assertStringNotContainsString( 'successfully charged', $notes[0]->content );
	}

	/**
	 * A successful payment processed while the order was in production (live) mode should keep
	 * the standard success note unchanged. Guards against "TEST" leaking onto real orders.
	 */
	public function test_mark_payment_completed_keeps_standard_note_in_production_mode() {
		// Arrange: Mark the order as paid in production mode.
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention();

		// Act.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Standard wording, no test-mode flag.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'successfully charged</strong> using WooPayments', $notes[0]->content );
		$this->assertStringNotContainsString( 'test mode', $notes[0]->content );
		$this->assertStringNotContainsString( 'No real funds were collected', $notes[0]->content );
	}

	/**
	 * The email subject filter callback prepends a test-mode marker for orders paid in test mode.
	 */
	public function test_email_subject_gets_test_marker_for_test_mode_order() {
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order->save();

		$subject = $this->order_service->maybe_add_test_mode_to_email_subject( '[Apparel Clothing]: New order #1811', $this->order );

		$this->assertStringContainsString( '[Test]', $subject );
		$this->assertStringContainsString( 'New order #1811', $subject );
	}

	/**
	 * The email subject filter callback leaves production-mode order subjects untouched.
	 */
	public function test_email_subject_unchanged_for_production_order() {
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save();
		$original = '[Apparel Clothing]: New order #1811';

		$this->assertSame( $original, $this->order_service->maybe_add_test_mode_to_email_subject( $original, $this->order ) );
	}

	/**
	 * The email heading filter callback prepends a test-mode marker for orders paid in test mode.
	 */
	public function test_email_heading_gets_test_marker_for_test_mode_order() {
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order->save();

		$heading = $this->order_service->maybe_add_test_mode_to_email_heading( 'New order: #1811', $this->order );

		$this->assertStringContainsString( '[Test]', $heading );
		$this->assertStringContainsString( 'New order: #1811', $heading );
	}

	/**
	 * The email heading filter callback leaves production-mode order headings untouched.
	 */
	public function test_email_heading_unchanged_for_production_order() {
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save();
		$original = 'New order: #1811';

		$this->assertSame( $original, $this->order_service->maybe_add_test_mode_to_email_heading( $original, $this->order ) );
	}

	/**
	 * Orders with no stored mode (legacy or non-WooPayments orders) must not be flagged as test.
	 */
	public function test_email_subject_unchanged_when_mode_meta_absent() {
		$original = '[Apparel Clothing]: New order #1811';

		$this->assertSame( $original, $this->order_service->maybe_add_test_mode_to_email_subject( $original, $this->order ) );
	}

	/**
	 * Orders with no stored mode (legacy or non-WooPayments orders) must not have their heading flagged.
	 */
	public function test_email_heading_unchanged_when_mode_meta_absent() {
		$original = 'New order: #1811';

		$this->assertSame( $original, $this->order_service->maybe_add_test_mode_to_email_heading( $original, $this->order ) );
	}

	/**
	 * The callbacks must be a no-op (no fatal) when the second argument is not a WC_Order.
	 */
	public function test_email_marker_callbacks_ignore_non_order_argument() {
		$this->assertSame( 'subject', $this->order_service->maybe_add_test_mode_to_email_subject( 'subject', null ) );
		$this->assertSame( 'heading', $this->order_service->maybe_add_test_mode_to_email_heading( 'heading', 'not-an-order' ) );
	}

	/**
	 * Nothing of the earlier attempt stays that WooPayments reads as this order's payment: its customer and
	 * payment method, the intent the 3DS callback, redirect return, duplicate payment check and captures start
	 * from, and the mode the test-order tools read.
	 */
	public function test_order_paid_with_other_gateway_loses_the_earlier_attempt() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );
		$this->order_service->store_payment_method_details( $order, self::LINK_PAYMENT_METHOD_DETAILS );
		$order->update_meta_data( '_wcpay_payment_method_details_charge_id', self::EARLIER_ATTEMPT_CHARGE_ID );
		$order->save_meta_data();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details_charge_id' ) );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_mode' ) );
	}

	/**
	 * A payment that went through is not an earlier attempt: a merchant can move a paid order back to pending
	 * and have it paid again through the block order-pay page, which fires the same action.
	 *
	 * @dataProvider provider_intent_statuses_of_a_payment_that_went_through
	 *
	 * @param string $intent_status The status stored on the order.
	 */
	public function test_order_paid_with_other_gateway_keeps_a_payment_that_went_through( string $intent_status ) {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, $intent_status );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cus_test_payment_details', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( 'pm_test_payment_details', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( 'pi_test_payment_details', $order->get_meta( '_intent_id' ) );
		$this->assertSame( $intent_status, $order->get_meta( '_intention_status' ) );
		$this->assertSame( 'test', $order->get_meta( '_wcpay_mode' ) );
		$this->assertSame( '', $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY ) );
	}

	/**
	 * Statuses of a payment that went through: charged, authorized, or settling.
	 *
	 * @return array
	 */
	public function provider_intent_statuses_of_a_payment_that_went_through(): array {
		return [
			'charged'    => [ 'succeeded' ],
			'authorized' => [ 'requires_capture' ],
			'settling'   => [ 'processing' ],
		];
	}

	/**
	 * The merchant can see which attempt the order lost, and why.
	 */
	public function test_order_paid_with_other_gateway_notes_the_removed_attempt() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*removed.*another payment method/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * An attempt that failed before it had an intent, such as one blocked before the charge, still gets a note.
	 */
	public function test_order_paid_with_other_gateway_notes_the_removed_attempt_without_an_intent() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$order->delete_meta_data( '_intent_id' );
		$order->save();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$this->assertSame( 1, preg_match_all( '/^The payment details of an earlier WooPayments attempt were removed/m', $this->order_note_contents( $order ) ) );
	}

	/**
	 * A second takeover with no WooPayments attempt in between finds no mode and changes nothing, so a
	 * customer another gateway stored meanwhile stays and the mark keeps the time of the real takeover.
	 */
	public function test_second_takeover_without_a_new_woopayments_attempt_changes_nothing() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_stripe_customer_id', self::OTHER_GATEWAY_CUSTOMER_ID );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY, self::EARLIER_TAKEOVER_AT );
		$order->save();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cus_test_other_gateway', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( '1700000000', $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY ) );
	}

	/**
	 * Webhooks find the order through the intent's metadata, so the intent's creation time against the
	 * takeover tells an earlier attempt from a payment started later, such as in person.
	 *
	 * @dataProvider provider_intent_creation_times
	 *
	 * @param int  $created_at When the intent was created.
	 * @param bool $superseded Whether it belongs to an attempt from before the takeover.
	 */
	public function test_is_intent_from_superseded_attempt( int $created_at, bool $superseded ) {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY, self::EARLIER_TAKEOVER_AT );
		$order->save();

		$this->assertSame( $superseded, $this->order_service->is_intent_from_superseded_attempt( $order, self::LATER_PAYMENT_INTENT_ID, $created_at ) );
	}

	/**
	 * Creation times around a takeover at 1700000000.
	 *
	 * @return array
	 */
	public function provider_intent_creation_times(): array {
		return [
			'before the takeover'   => [ 1699999940, true ],
			'same second'           => [ 1700000000, false ],
			'after the takeover'    => [ 1700000060, false ],
			'unknown creation time' => [ 0, false ],
		];
	}

	/**
	 * An order no other gateway took over has no earlier attempt to tell apart.
	 */
	public function test_is_intent_from_superseded_attempt_is_false_without_a_takeover() {
		$order = WC_Helper_Order::create_order();

		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID, 1699999940 ) );
	}

	/**
	 * A new attempt's mode vouches for every intent only while the order holds no payment that went through.
	 * Once one is on the order, an older attempt the order no longer named at the takeover is told apart by
	 * its time again, so it can't replace that payment.
	 *
	 * @dataProvider provider_statuses_of_a_payment_that_went_through
	 *
	 * @param string $stored_status The status stored on the order.
	 */
	public function test_is_intent_from_superseded_attempt_checks_the_time_of_another_intent_once_the_order_holds_a_payment( string $stored_status ) {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, self::PAYMENT_DETAILS_MODE );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::LATER_PAYMENT_INTENT_ID );
		$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, $stored_status );
		$order->save();

		$taken_over_at = (int) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );

		$this->assertTrue( $this->order_service->is_intent_from_superseded_attempt( $order, self::OLDER_ATTEMPT_INTENT_ID, $taken_over_at - 60 ) );
		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::OLDER_ATTEMPT_INTENT_ID, $taken_over_at + 60 ) );
		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::LATER_PAYMENT_INTENT_ID, $taken_over_at - 60 ) );
	}

	/**
	 * Stored statuses that say the order's payment went through.
	 *
	 * @return array
	 */
	public function provider_statuses_of_a_payment_that_went_through(): array {
		return [
			'charged'                            => [ 'succeeded' ],
			'authorized and waiting for capture' => [ 'requires_capture' ],
		];
	}

	/**
	 * A store clock ahead of Stripe's puts a new attempt before the takeover. While the order holds no payment
	 * that went through, the mode vouches for it even after a further retry replaced it on the order: a 3DS
	 * step finished late would otherwise leave the shopper charged on an unpaid order. A retry still being
	 * processed, as a bank debit is for days, has not gone through either: it can still fail.
	 *
	 * @dataProvider provider_statuses_of_a_payment_that_has_not_gone_through
	 *
	 * @param string $stored_status The status stored on the order.
	 */
	public function test_is_intent_from_superseded_attempt_trusts_a_new_attempt_a_retry_replaced_on_the_order( string $stored_status ) {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, self::PAYMENT_DETAILS_MODE );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::LATER_PAYMENT_INTENT_ID );
		$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, $stored_status );
		$order->save();

		$taken_over_at = (int) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );
		$this->assertGreaterThan( 60, $taken_over_at );

		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::REPLACED_ATTEMPT_INTENT_ID, $taken_over_at - 60 ) );
	}

	/**
	 * Stored statuses of a payment that has not gone through.
	 *
	 * @return array
	 */
	public function provider_statuses_of_a_payment_that_has_not_gone_through(): array {
		return [
			'waiting for 3DS'       => [ 'requires_action' ],
			'declined'              => [ 'requires_payment_method' ],
			'still being processed' => [ 'processing' ],
		];
	}

	/**
	 * The intent the order names is its current payment whatever the two clocks say, with or without a mode:
	 * the takeover removes the intent it finds, so a named one was attached afterwards.
	 */
	public function test_is_intent_from_superseded_attempt_never_doubts_the_intent_the_order_names() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( WC_Payments_Order_Service::INTENT_ID_META_KEY, self::LATER_PAYMENT_INTENT_ID );
		$order->update_meta_data( WC_Payments_Order_Service::INTENTION_STATUS_META_KEY, self::IN_PERSON_INTENT_STATUS );
		$order->save();

		$taken_over_at = (int) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );

		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::LATER_PAYMENT_INTENT_ID, $taken_over_at - 60 ) );
		$this->assertTrue( $this->order_service->is_intent_from_superseded_attempt( $order, self::OLDER_ATTEMPT_INTENT_ID, $taken_over_at - 60 ) );
	}

	/**
	 * Only an order a superseded payment succeeded on is kept from WooCommerce's unpaid order cancel; any other
	 * order gets WooCommerce's own decision.
	 */
	public function test_keep_order_with_superseded_payment_leaves_other_orders_to_woocommerce() {
		$order = WC_Helper_Order::create_order();

		$this->assertTrue( $this->order_service->keep_order_with_superseded_payment( true, $order ) );
		$this->assertTrue( $this->order_service->keep_order_with_superseded_payment( true, $order->get_id() ) );
	}

	/**
	 * An order a superseded payment succeeded on isn't cancelled as unpaid.
	 */
	public function test_keep_order_with_superseded_payment_keeps_the_order() {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( WC_Payments_Order_Service::SUPERSEDED_PAYMENT_SUCCEEDED_META_KEY, self::LATER_PAYMENT_INTENT_ID );
		$order->save();

		$this->assertFalse( $this->order_service->keep_order_with_superseded_payment( true, $order ) );
	}

	/**
	 * The removed intent is known by name, so it is told apart whatever the two clocks say about its time.
	 */
	public function test_is_intent_from_superseded_attempt_knows_the_removed_intent_whatever_its_time() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );

		$taken_over_at = (int) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );

		$this->assertTrue( $this->order_service->is_intent_from_superseded_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID, $taken_over_at + 60 ) );
		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::LATER_PAYMENT_INTENT_ID, $taken_over_at + 60 ) );
	}

	/**
	 * Once a new WooPayments attempt starts on the order, its intent is trusted over the two clocks: a store
	 * clock ahead of Stripe's would otherwise make a retry seconds after a failed takeover look superseded.
	 * The removed intent is still known by name.
	 */
	public function test_is_intent_from_superseded_attempt_trusts_a_new_attempt_over_the_clocks() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, self::PAYMENT_DETAILS_MODE );
		$order->save();

		$taken_over_at = (int) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );

		$this->assertFalse( $this->order_service->is_intent_from_superseded_attempt( $order, self::LATER_PAYMENT_INTENT_ID, $taken_over_at - 60 ) );
		$this->assertTrue( $this->order_service->is_intent_from_superseded_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID, $taken_over_at - 60 ) );
	}

	/**
	 * The order names the intent of each attempt it lost, across takeovers.
	 */
	public function test_order_taken_over_twice_names_both_removed_intents() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_intent_id', self::LATER_PAYMENT_INTENT_ID );
		$order->update_meta_data( '_wcpay_mode', self::PAYMENT_DETAILS_MODE );
		$order->save();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$this->assertSame( [ 'pi_test_payment_details', 'pi_test_later_payment' ], wc_get_order( $order->get_id() )->get_meta( WC_Payments_Order_Service::SUPERSEDED_INTENT_IDS_META_KEY ) );
	}

	/**
	 * Completing the order no longer captures the earlier attempt: the attempt's intent is gone from the order,
	 * so WooPayments has nothing to look up.
	 */
	public function test_completing_an_order_paid_with_other_gateway_does_not_capture_the_earlier_attempt() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->order_service->capture_authorization_on_order_status_change( $order->get_id() );

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * Storing a customer on the order, as the in-person `create_customer` route and the customer-recreate
	 * retries do, leaves the mark alone: webhooks still need it to tell an earlier attempt from a later payment.
	 */
	public function test_set_customer_id_for_order_keeps_the_takeover_mark() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$removed_at = wc_get_order( $order->get_id() )->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );

		$this->order_service->set_customer_id_for_order( wc_get_order( $order->get_id() ), self::OTHER_GATEWAY_CUSTOMER_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cus_test_other_gateway', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( $removed_at, $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY ) );
	}

	/**
	 * The mark that the details are gone records when another gateway took the order over.
	 */
	public function test_order_paid_with_other_gateway_records_when_the_details_were_removed() {
		$order  = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$before = time();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$removed_at = wc_get_order( $order->get_id() )->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY );
		$this->assertMatchesRegularExpression( '/^\d+$/', (string) $removed_at );
		$this->assertGreaterThanOrEqual( $before, (int) $removed_at );
		$this->assertLessThanOrEqual( time(), (int) $removed_at );
	}

	/**
	 * An earlier attempt still waiting for 3DS is cancelled once the request ends, so it can no longer charge
	 * the card, and the merchant can see that it was.
	 */
	public function test_order_paid_with_other_gateway_cancels_an_earlier_attempt_waiting_for_authentication() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*was cancelled because this order is being paid with another payment method/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * The transaction id is the earlier attempt's intent, which the capture and cancel actions act on, so
	 * the cancel on shutdown clears it to keep neither action pointed at the superseded attempt.
	 */
	public function test_order_paid_with_other_gateway_clears_the_transaction_id_of_the_cancelled_attempt() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$order->set_transaction_id( self::PAYMENT_DETAILS_INTENT_ID );
		$order->save();
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_transaction_id() );
	}

	/**
	 * An attempt that is no longer waiting for 3DS can't charge the card, so it costs no API call. The gateway
	 * may still have left its intent as the transaction id, as after a failed 3DS step, which is cleared.
	 *
	 * @dataProvider provider_intent_statuses_of_an_attempt_not_waiting_for_authentication
	 *
	 * @param string $intent_status The status stored on the order.
	 */
	public function test_order_paid_with_other_gateway_clears_but_does_not_cancel_an_attempt_not_waiting_for_authentication( string $intent_status ) {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$order->set_transaction_id( self::PAYMENT_DETAILS_INTENT_ID );
		$order->save();
		$this->order_service->set_intention_status_for_order( $order, $intent_status );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_transaction_id() );
	}

	/**
	 * Stored statuses of an attempt that no longer waits for 3DS, including none at all after a plain decline.
	 *
	 * @return array
	 */
	public function provider_intent_statuses_of_an_attempt_not_waiting_for_authentication(): array {
		return [
			'no status after a decline' => [ '' ],
			'3DS step failed'           => [ 'requires_payment_method' ],
			'waiting for a confirm'     => [ 'requires_confirmation' ],
			'already cancelled'         => [ 'canceled' ],
		];
	}

	/**
	 * A transaction id that is not the removed intent, such as one another gateway set, stays.
	 */
	public function test_order_paid_with_other_gateway_keeps_a_transaction_id_another_gateway_set() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$order->set_transaction_id( self::OTHER_GATEWAY_TRANSACTION_ID );
		$order->save();
		$this->order_service->set_intention_status_for_order( $order, self::FAILED_ATTEMPT_INTENT_STATUS );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertSame( 'txn_test_other_gateway', wc_get_order( $order->get_id() )->get_transaction_id() );
	}

	/**
	 * An error during the order save on shutdown is caught, where it would otherwise be fatal, and the attempt
	 * is still cancelled. WooCommerce's order save catches exceptions itself, so the test throws an error.
	 */
	public function test_order_paid_with_other_gateway_still_cancels_when_clearing_the_transaction_id_fails() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$order->set_transaction_id( self::PAYMENT_DETAILS_INTENT_ID );
		$order->save();
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->expect_cancel_of_earlier_attempt();
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$fail_the_save = function () {
			throw new Error( 'save failed' );
		};
		add_action( 'woocommerce_before_order_object_save', $fail_the_save );
		try {
			$this->order_service->finish_removing_earlier_attempts();
		} finally {
			remove_action( 'woocommerce_before_order_object_save', $fail_the_save );
		}

		$this->assertSame( 'pi_test_payment_details', wc_get_order( $order->get_id() )->get_transaction_id() );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*was cancelled/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * The cancel waits until the request ends, after the checkout saved the order. A Store API cart update that
	 * lands while the checkout is still running can otherwise save the session's earlier gateway on the order.
	 */
	public function test_order_paid_with_other_gateway_cancels_only_once_the_request_ends() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$this->assertNotFalse( has_action( 'shutdown', [ $this->order_service, 'finish_removing_earlier_attempts' ] ) );
		$this->assertDoesNotMatchRegularExpression( '/was cancelled/', $this->order_note_contents( $order ) );
		remove_action( 'shutdown', [ $this->order_service, 'finish_removing_earlier_attempts' ] );
	}

	/**
	 * Each waiting attempt is cancelled once, however often the cancel runs.
	 */
	public function test_finish_removing_earlier_attempts_sends_each_cancel_once() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertSame( 1, preg_match_all( '/was cancelled/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * When the cancel fails, the details still go and the merchant gets a note naming the intent.
	 */
	public function test_order_paid_with_other_gateway_notes_a_failed_cancel_and_still_removes_the_details() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->expect_cancel_of_earlier_attempt( new API_Exception( 'test exception', 'server_error', 500 ) );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertMatchesRegularExpression( '/pi_test_payment_details.*could not be cancelled while this order is being paid with another payment method/', $this->order_note_contents( $order ) );
	}

	/**
	 * The cancel runs on shutdown, where an uncaught error is fatal and leaves no note. An error from an
	 * unexpected response is noted like an exception.
	 */
	public function test_order_paid_with_other_gateway_notes_a_cancel_that_fails_with_an_error() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		$this->expect_cancel_of_earlier_attempt( new TypeError( 'unexpected response' ) );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertMatchesRegularExpression( '/pi_test_payment_details.*could not be cancell?ed/', $this->order_note_contents( $order ) );
	}

	/**
	 * An error while noting the cancel, such as from another plugin's note callback, is caught on shutdown,
	 * where it would otherwise be fatal. The cancel itself was still sent once.
	 */
	public function test_order_paid_with_other_gateway_survives_an_error_while_noting_the_cancel() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );
		$this->expect_cancel_of_earlier_attempt();
		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$fail_the_note = function () {
			throw new Error( 'note callback failed' );
		};
		add_action( 'woocommerce_order_note_added', $fail_the_note );
		try {
			$this->order_service->finish_removing_earlier_attempts();
		} finally {
			remove_action( 'woocommerce_order_note_added', $fail_the_note );
		}
	}

	/**
	 * A plain decline leaves no intent waiting for 3DS and no transaction id, so nothing is queued for the end of
	 * the request.
	 */
	public function test_order_paid_with_other_gateway_queues_nothing_after_a_plain_decline() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$this->assertFalse( has_action( 'shutdown', [ $this->order_service, 'finish_removing_earlier_attempts' ] ) );
	}

	/**
	 * A zero-amount order stores a setup intent, which cannot charge: it is removed but not sent to the payment
	 * intent cancel endpoint.
	 */
	public function test_order_paid_with_other_gateway_does_not_cancel_a_setup_intent() {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$order->update_meta_data( '_intent_id', self::PAYMENT_DETAILS_SETUP_INTENT_ID );
		$order->save();
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * Orders paid with a WooPayments gateway keep their customer and payment method.
	 *
	 * @dataProvider provider_woopayments_gateway_ids
	 *
	 * @param string $gateway_id The order's payment method.
	 */
	public function test_order_paid_with_woopayments_keeps_customer_and_payment_method( string $gateway_id ) {
		$order = $this->create_order_with_payment_details( $gateway_id );

		$this->order_service->maybe_remove_payment_details_for_other_gateway( $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cus_test_payment_details', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( 'pm_test_payment_details', $order->get_meta( '_payment_method_id' ) );
	}

	/**
	 * WooPayments gateway IDs: the card gateway and a split payment method gateway.
	 *
	 * @return array
	 */
	public function provider_woopayments_gateway_ids(): array {
		return [
			'card gateway'         => [ 'woocommerce_payments' ],
			'split payment method' => [ 'woocommerce_payments_klarna' ],
		];
	}

	/**
	 * Both checkout paths clear the saved details before WooCommerce Subscriptions copies the order.
	 *
	 * @dataProvider provider_checkout_order_processed_actions
	 *
	 * @param string $action The checkout action.
	 */
	public function test_checkout_order_processed_removes_details_for_other_gateway( string $action ) {
		$order             = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$bootstrap_cleanup = [ WC_Payments::get_order_service(), 'maybe_remove_payment_details_for_other_gateway' ];
		$priority          = has_action( $action, $bootstrap_cleanup );
		if ( false !== $priority ) {
			remove_action( $action, $bootstrap_cleanup, $priority );
		}

		$copied_metadata = null;
		// Subscribe before initializing this service so a move to priority 50 also breaks the copy.
		add_action(
			$action,
			static function ( $order_or_id ) use ( &$copied_metadata ) {
				$source          = $order_or_id instanceof WC_Order ? $order_or_id : wc_get_order( $order_or_id );
				$copied_metadata = [ $source->get_meta( '_stripe_customer_id' ), $source->get_meta( '_payment_method_id' ) ];
			},
			50
		);
		$this->order_service->init_hooks();

		$this->fire_checkout_order_processed( $action, $order );

		$this->assertSame( [ '', '' ], $copied_metadata );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
	}

	/**
	 * Another gateway's own customer stays on its order: WooCommerce Stripe stores `_stripe_customer_id` too,
	 * and reuses it when the order is paid again.
	 *
	 * @dataProvider provider_checkout_order_processed_actions
	 *
	 * @param string $action The checkout action.
	 */
	public function test_checkout_order_processed_keeps_customer_stored_by_another_gateway( string $action ) {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( self::OTHER_STRIPE_GATEWAY_ID );
		$order->update_meta_data( '_stripe_customer_id', self::PAYMENT_DETAILS_CUSTOMER_ID );
		$order->save();
		$this->order_service->init_hooks();

		$this->fire_checkout_order_processed( $action, $order );

		$this->assertSame( 'cus_test_payment_details', wc_get_order( $order->get_id() )->get_meta( '_stripe_customer_id' ) );
	}

	/**
	 * Once the WooPayments details are gone, a later retry keeps the customer another gateway stored meanwhile.
	 *
	 * @dataProvider provider_checkout_order_processed_actions
	 *
	 * @param string $action The checkout action.
	 */
	public function test_checkout_order_processed_keeps_customer_another_gateway_stored_after_the_cleanup( string $action ) {
		$order = $this->create_order_with_payment_details( self::OTHER_STRIPE_GATEWAY_ID );
		$this->order_service->init_hooks();
		$this->fire_checkout_order_processed( $action, $order );

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_stripe_customer_id', self::OTHER_GATEWAY_CUSTOMER_ID );
		$order->save();
		$this->fire_checkout_order_processed( $action, $order );

		$this->assertSame( 'cus_test_other_gateway', wc_get_order( $order->get_id() )->get_meta( '_stripe_customer_id' ) );
	}

	/**
	 * A WooPayments attempt after the cleanup stores its details and mode again, and the next checkout with
	 * another gateway removes them again and moves the mark to that takeover.
	 *
	 * @dataProvider provider_checkout_order_processed_actions
	 *
	 * @param string $action The checkout action.
	 */
	public function test_checkout_order_processed_removes_details_from_a_woopayments_attempt_after_the_cleanup( string $action ) {
		$order = $this->create_order_with_payment_details( self::OTHER_GATEWAY_ID );
		$this->order_service->init_hooks();
		$this->fire_checkout_order_processed( $action, $order );

		$order = wc_get_order( $order->get_id() );
		$order->update_meta_data( '_stripe_customer_id', self::PAYMENT_DETAILS_CUSTOMER_ID );
		$order->update_meta_data( '_wcpay_mode', self::PAYMENT_DETAILS_MODE );
		$order->update_meta_data( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY, self::EARLIER_TAKEOVER_AT );
		$order->save();
		$before = time();
		$this->fire_checkout_order_processed( $action, $order );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertGreaterThanOrEqual( $before, (int) $order->get_meta( WC_Payments_Order_Service::PAYMENT_DETAILS_REMOVED_META_KEY ) );
	}

	/**
	 * A new WooPayments payment replaces an attempt left waiting for 3DS: the attempt is cancelled so it can
	 * no longer charge the card, and the order stops naming it, so its 3DS callback has nothing to act on.
	 * What the new payment reuses stays.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_cancels_and_detaches_the_attempt() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt();

		$cancelled = $this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $cancelled );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertSame( 'cus_test_payment_details', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( 'pm_test_payment_details', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( 'test', $order->get_meta( '_wcpay_mode' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_details_removed' ) );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*was cancelled because a new payment was started for this order/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * A transaction ID that is not the cancelled attempt stays.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_keeps_another_transaction_id() {
		$order = $this->create_order_with_unfinished_attempt( self::OTHER_GATEWAY_TRANSACTION_ID );
		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( 'txn_test_other_gateway', wc_get_order( $order->get_id() )->get_transaction_id() );
	}

	/**
	 * Another request that loaded the order before the cancel can still save its own intent on it: the
	 * order's intent is emptied, not deleted, and WooCommerce updates meta by row.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_leaves_the_intent_writable_for_a_request_already_running() {
		$order                  = $this->create_order_with_unfinished_attempt( '' );
		$order_in_other_request = wc_get_order( $order->get_id() );
		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->cancel_attempt_replaced_by_new_payment( wc_get_order( $order->get_id() ), self::PAYMENT_DETAILS_INTENT_ID );
		$order_in_other_request->update_meta_data( '_intent_id', self::LATE_PAYMENT_INTENT_ID );
		$order_in_other_request->update_meta_data( '_intention_status', Intent_Status::SUCCEEDED );
		$order_in_other_request->save_meta_data();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_test_late_payment', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'succeeded', $order->get_meta( '_intention_status' ) );
	}

	/**
	 * When the cancel fails the attempt may have gone through, or be cancelled all the same. The order keeps
	 * the attempt's status and transaction ID and goes on not naming it until the caller has looked at it.
	 * Any failure counts, as the caller is about to start a payment.
	 *
	 * @dataProvider provider_cancel_failures
	 *
	 * @param Throwable $failure What the cancel request throws.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_leaves_the_attempt_for_the_caller_when_the_cancel_fails( Throwable $failure ) {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt( $failure );

		$cancelled = $this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $cancelled );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'requires_action', $order->get_meta( '_intention_status' ) );
		$this->assertSame( 'pi_test_payment_details', $order->get_transaction_id() );
		$this->assertDoesNotMatchRegularExpression( '/was cancelled/', $this->order_note_contents( $order ) );
	}

	/**
	 * Ways the cancel request can fail.
	 *
	 * @return array
	 */
	public function provider_cancel_failures(): array {
		return [
			'the server refuses the cancel' => [ new API_Exception( 'test exception', 'payment_intent_unexpected_state', 400 ) ],
			'an error that is no exception' => [ new Error( 'test error' ) ],
		];
	}

	/**
	 * The order stops naming the attempt before the server is asked to cancel it. A 3DS result reported
	 * while the cancel is out then finds no payment to act on, where a cancelled intent the order still names
	 * would cancel the order.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_stops_naming_the_attempt_before_cancelling_it() {
		$order                   = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$named_during_the_cancel = null;
		$this->mock_wcpay_request( Cancel_Intention::class, 1, self::PAYMENT_DETAILS_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturnCallback(
				function () use ( $order, &$named_during_the_cancel ) {
					$named_during_the_cancel = wc_get_order( $order->get_id() )->get_meta( '_intent_id' );

					return WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] );
				}
			);

		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( '', $named_during_the_cancel );
	}

	/**
	 * A webhook can write the attempt back on the order while the cancel is out, as the authorization webhook
	 * does under manual capture. Once the attempt is cancelled, the order must not be left naming it.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_clears_an_attempt_written_back_while_the_cancel_was_out() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->mock_wcpay_request( Cancel_Intention::class, 1, self::PAYMENT_DETAILS_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturnCallback(
				function () use ( $order ) {
					$order_in_webhook = wc_get_order( $order->get_id() );
					$order_in_webhook->update_meta_data( '_intent_id', self::PAYMENT_DETAILS_INTENT_ID );
					$order_in_webhook->update_meta_data( '_intention_status', Intent_Status::REQUIRES_CAPTURE );
					$order_in_webhook->save();

					return WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] );
				}
			);
		$fired_before = did_action( 'wcpay_order_intent_id_updated' );

		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_transaction_id() );
		// Emptied before the cancel, and again after the webhook wrote it back: both updates are announced.
		$this->assertSame( 2, did_action( 'wcpay_order_intent_id_updated' ) - $fired_before );
	}

	/**
	 * After a failed cancel, an attempt that is not cancelled is named on the order again, with the status
	 * and transaction ID the order kept for it.
	 */
	public function test_reattach_attempt_names_the_attempt_again() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt( new API_Exception( 'test exception', 'server_error', 500 ) );
		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->order_service->reattach_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_test_payment_details', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'requires_action', $order->get_meta( '_intention_status' ) );
		$this->assertSame( 'pi_test_payment_details', $order->get_transaction_id() );
	}

	/**
	 * The cancel fails when the attempt went through, and its webhook can record that while the cancel is
	 * out. A webhook that loaded the order while it still named the attempt only saves what it changes, so
	 * the order is left naming no payment, with the paid status. Naming the attempt again keeps that status.
	 */
	public function test_reattach_attempt_keeps_the_status_a_webhook_recorded_while_the_cancel_was_out() {
		$order            = $this->create_order_with_unfinished_attempt( '' );
		$order_in_webhook = wc_get_order( $order->get_id() );
		$this->mock_wcpay_request( Cancel_Intention::class, 1, self::PAYMENT_DETAILS_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturnCallback(
				function () use ( $order_in_webhook ) {
					$order_in_webhook->update_meta_data( '_intention_status', Intent_Status::SUCCEEDED );
					$order_in_webhook->set_transaction_id( self::PAYMENT_DETAILS_INTENT_ID );
					$order_in_webhook->set_status( Order_Status::PROCESSING );
					$order_in_webhook->save();

					throw new API_Exception( 'test exception', 'payment_intent_unexpected_state', 400 );
				}
			);
		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$order_id = $order->get_id();
		$this->assertSame( '', (string) $this->get_stored_meta( $order_id, '_intent_id' ) );
		$this->assertSame( 'succeeded', $this->get_stored_meta( $order_id, '_intention_status' ) );
		$this->assertSame( 'pi_test_payment_details', wc_get_order( $order_id )->get_transaction_id() );

		$this->order_service->reattach_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( 'pi_test_payment_details', $this->get_stored_meta( $order_id, '_intent_id' ) );
		$this->assertSame( 'succeeded', $this->get_stored_meta( $order_id, '_intention_status' ) );
		$this->assertSame( 'pi_test_payment_details', wc_get_order( $order_id )->get_transaction_id() );
		$this->assertSame( 'processing', $this->get_stored_order_status( $order_id ) );
		$this->assertSame( 'succeeded', $order->get_meta( '_intention_status' ) );
	}

	/**
	 * A payment another request named on the order while the cancel was out stays.
	 */
	public function test_reattach_attempt_leaves_a_payment_another_request_named() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt( new API_Exception( 'test exception', 'server_error', 500 ) );
		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );
		$order_in_other_request = wc_get_order( $order->get_id() );
		$order_in_other_request->update_meta_data( '_intent_id', self::LATE_PAYMENT_INTENT_ID );
		$order_in_other_request->save();

		$this->order_service->reattach_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( 'pi_test_late_payment', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * Once the attempt is cancelled, a note that can't be added must not fail the new payment.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_survives_a_note_that_cannot_be_added() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt();
		add_filter(
			'woocommerce_new_order_note_data',
			function () {
				throw new RuntimeException( 'test exception' );
			}
		);

		$cancelled = $this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertTrue( $cancelled );
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * An attempt found cancelled although the cancel call failed is detached like one this request cancelled.
	 */
	public function test_detach_cancelled_attempt_stops_the_order_naming_the_attempt() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );

		$this->order_service->detach_cancelled_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*was cancelled because a new payment was started for this order/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * Emptying the order's intent is an update of `_intent_id` like any other, so the action fires for it.
	 */
	public function test_detach_cancelled_attempt_fires_the_intent_action_when_it_empties_the_intent() {
		$order        = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$fired_before = did_action( 'wcpay_order_intent_id_updated' );

		$this->order_service->detach_cancelled_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( 1, did_action( 'wcpay_order_intent_id_updated' ) - $fired_before );
	}

	/**
	 * On the usual path the retry has already emptied the intent before the cancel, so the detach has nothing
	 * left to announce.
	 */
	public function test_cancel_attempt_replaced_by_new_payment_fires_the_intent_action_once() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt();
		$fired_before = did_action( 'wcpay_order_intent_id_updated' );

		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( 1, did_action( 'wcpay_order_intent_id_updated' ) - $fired_before );
	}

	/**
	 * Another request may have saved its own intent on the order since this one loaded it. That intent stays.
	 */
	public function test_detach_cancelled_attempt_leaves_an_intent_another_request_saved() {
		$order                  = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$order_in_other_request = wc_get_order( $order->get_id() );
		$order_in_other_request->update_meta_data( '_intent_id', self::LATE_PAYMENT_INTENT_ID );
		$order_in_other_request->save();

		$this->order_service->detach_cancelled_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( 'pi_test_late_payment', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
		$this->assertStringNotContainsString( 'was cancelled', $this->order_note_contents( $order ) );
	}

	/**
	 * Two requests can retire the same attempt: one cancels it, the other finds it cancelled. One note.
	 */
	public function test_detach_cancelled_attempt_does_not_repeat_the_note() {
		$order = $this->create_order_with_unfinished_attempt( self::PAYMENT_DETAILS_INTENT_ID );
		$this->expect_cancel_of_earlier_attempt();
		$this->order_service->cancel_attempt_replaced_by_new_payment( $order, self::PAYMENT_DETAILS_INTENT_ID );
		$order->update_meta_data( '_intent_id', self::PAYMENT_DETAILS_INTENT_ID );
		$order->save();

		$this->order_service->detach_cancelled_attempt( $order, self::PAYMENT_DETAILS_INTENT_ID );

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
		$this->assertSame( 1, substr_count( $this->order_note_contents( $order ), 'was cancelled because a new payment was started' ) );
	}

	/**
	 * Creates a WooPayments order whose payment still waits for the shopper.
	 *
	 * @param string $transaction_id The order's transaction ID.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_unfinished_attempt( string $transaction_id ): WC_Order {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_transaction_id( $transaction_id );
		$order->update_meta_data( '_intention_status', self::EARLIER_ATTEMPT_INTENT_STATUS );
		$order->save();

		return $order;
	}

	/**
	 * Whether an order is settled with a payment other than the one an event is for.
	 *
	 * @dataProvider provider_is_settled_with_another_payment
	 *
	 * @param string $order_status     The order's status.
	 * @param string $order_intent_id  The intent the order names.
	 * @param string $transaction_id   The order's transaction ID.
	 * @param string $intention_status The stored status of the order's intent.
	 * @param string $event_intent_id  The intent to compare.
	 * @param bool   $expected         Whether the order is settled with another payment.
	 */
	public function test_is_settled_with_another_payment( string $order_status, string $order_intent_id, string $transaction_id, string $intention_status, string $event_intent_id, bool $expected ) {
		// Only what the order holds in memory is read, so it is never saved.
		$order = new WC_Order();
		$order->set_status( $order_status );
		$order->set_transaction_id( $transaction_id );
		$order->update_meta_data( '_intent_id', $order_intent_id );
		$order->update_meta_data( '_intention_status', $intention_status );

		$settled = $this->order_service->is_settled_with_another_payment( $order, $event_intent_id );

		$this->assertSame( $expected, $settled );
	}

	/**
	 * Orders and the payment an event is for.
	 *
	 * @return array
	 */
	public function provider_is_settled_with_another_payment(): array {
		$order_payment = self::PAYMENT_DETAILS_INTENT_ID;
		$late_payment  = self::LATE_PAYMENT_INTENT_ID;

		return [
			'a paid order, the event is another payment'  => [ Order_Status::PROCESSING, $order_payment, $order_payment, Intent_Status::SUCCEEDED, $late_payment, true ],
			'a completed order'                           => [ Order_Status::COMPLETED, $order_payment, $order_payment, Intent_Status::SUCCEEDED, $late_payment, true ],
			'an order on hold with an authorized payment' => [ Order_Status::ON_HOLD, $order_payment, $order_payment, Intent_Status::REQUIRES_CAPTURE, $late_payment, true ],
			'an order on hold with a payment still being processed' => [ Order_Status::ON_HOLD, $order_payment, $order_payment, Intent_Status::PROCESSING, $late_payment, false ],
			'a refunded order'                            => [ Order_Status::REFUNDED, $order_payment, $order_payment, Intent_Status::SUCCEEDED, $late_payment, true ],
			'a paid order without a transaction ID'       => [ Order_Status::PROCESSING, $order_payment, '', Intent_Status::SUCCEEDED, $late_payment, true ],
			'the event is the order payment'              => [ Order_Status::PROCESSING, $order_payment, $order_payment, Intent_Status::SUCCEEDED, $order_payment, false ],
			'the event is the order payment, and the order has no transaction ID' => [ Order_Status::ON_HOLD, $order_payment, '', Intent_Status::REQUIRES_CAPTURE, $order_payment, false ],
			'the order payment still waits for the shopper' => [ Order_Status::PROCESSING, $order_payment, $order_payment, Intent_Status::REQUIRES_ACTION, $late_payment, false ],
			'the order payment was declined'              => [ Order_Status::PROCESSING, $order_payment, '', Intent_Status::REQUIRES_PAYMENT_METHOD, $late_payment, false ],
			'the order payment was cancelled'             => [ Order_Status::PROCESSING, $order_payment, $order_payment, Intent_Status::CANCELED, $late_payment, false ],
			'the order names no payment'                  => [ Order_Status::PROCESSING, '', '', '', $late_payment, false ],
			'the order names no payment but stores a paid status' => [ Order_Status::PROCESSING, '', '', Intent_Status::SUCCEEDED, $late_payment, false ],
			'the order was completed with the event payment but names another' => [ Order_Status::PROCESSING, $order_payment, $late_payment, Intent_Status::SUCCEEDED, $late_payment, false ],
			'a pending order that carries a paid status it was not paid with' => [ Order_Status::PENDING, $order_payment, '', Intent_Status::SUCCEEDED, $late_payment, false ],
			'a failed order that carries a paid status it was not paid with' => [ Order_Status::FAILED, $order_payment, '', Intent_Status::SUCCEEDED, $late_payment, false ],
		];
	}

	/**
	 * The classic pay-for-order page fires its action before WooCommerce puts the posted gateway on the
	 * order, which still names WooPayments from the earlier attempt. The attempt goes once WooCommerce sets
	 * the other gateway and saves the order.
	 */
	public function test_pay_action_removes_the_earlier_attempt_once_woocommerce_sets_another_gateway() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( '', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertSame( '', $order->get_meta( '_payment_method_id' ) );
		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_mode' ) );
		$this->assertSame( [ 'pi_test_payment_details' ], $order->get_meta( '_wcpay_superseded_intent_ids' ) );
	}

	/**
	 * An earlier attempt still waiting for 3DS is cancelled once the pay-for-order request ends.
	 */
	public function test_pay_action_cancels_an_earlier_attempt_waiting_for_authentication() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->expect_cancel_of_earlier_attempt();

		$this->fire_before_pay_action( $order );
		$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );
		$queued_for_shutdown = has_action( 'shutdown', [ $this->order_service, 'finish_removing_earlier_attempts' ] );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertNotFalse( $queued_for_shutdown );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*was cancelled/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * A WooPayments payment from the pay-for-order page is a new attempt on the same gateway, not a takeover.
	 *
	 * @dataProvider provider_woopayments_gateway_ids
	 *
	 * @param string $gateway_id The WooPayments gateway WooCommerce sets on the order.
	 */
	public function test_pay_action_keeps_the_earlier_attempt_for_a_woopayments_gateway( string $gateway_id ) {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		$this->set_gateway_as_the_pay_action_does( $order, $gateway_id );

		$this->assertSame( 'pi_test_payment_details', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * WooCommerce leaves the order as it is when it rejects the form before reaching a gateway, as with the
	 * terms unchecked or a gateway that is not available. The earlier attempt stays, and one still waiting
	 * for 3DS is not cancelled.
	 */
	public function test_pay_action_keeps_the_earlier_attempt_until_woocommerce_sets_the_gateway() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->fire_before_pay_action( $order );
		$order->save();
		$this->order_service->finish_removing_earlier_attempts();

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_test_payment_details', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'test', $order->get_meta( '_wcpay_mode' ) );
	}

	/**
	 * WooCommerce does not call the gateway while there are error notices, such as one another plugin adds
	 * when its own check of the pay-for-order form fails.
	 */
	public function test_pay_action_keeps_the_earlier_attempt_when_an_error_notice_stops_the_payment() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		wc_add_notice( self::PAY_ACTION_ERROR_NOTICE, 'error' );
		try {
			$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );
		} finally {
			wc_clear_notices();
		}

		$this->assertSame( 'pi_test_payment_details', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * Only error notices stop WooCommerce from calling the gateway. With any other notice pending, such as
	 * a success notice from earlier in the session, the payment goes ahead and the earlier attempt goes.
	 */
	public function test_pay_action_removes_the_earlier_attempt_when_a_notice_is_not_an_error() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		wc_add_notice( self::PAY_ACTION_SUCCESS_NOTICE, 'success' );
		try {
			$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );
		} finally {
			wc_clear_notices();
		}

		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * Only the order the pay-for-order page is paying is watched: another order saved in the same request
	 * with another gateway keeps its attempt.
	 */
	public function test_pay_action_leaves_other_orders_saved_in_the_request_alone() {
		$order_being_paid = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$other_order      = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order_being_paid );
		$this->set_gateway_as_the_pay_action_does( $other_order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 'pi_test_payment_details', wc_get_order( $other_order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * The action can carry anything another plugin passes, and then no order is watched.
	 */
	public function test_pay_action_ignores_a_value_that_is_not_an_order() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( 'not an order' );
		$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 'pi_test_payment_details', wc_get_order( $order->get_id() )->get_meta( '_intent_id' ) );
	}

	/**
	 * WooCommerce loads the order when the pay-for-order request starts and saves it with the other gateway
	 * later, after the plugins on its pay action have run. A WooPayments payment that goes through in between,
	 * written by another request, is the order's payment, not an earlier attempt: it stays, nothing is
	 * cancelled, and an error notice stops WooCommerce from taking the other gateway's payment. The order goes
	 * back to the gateway it was loaded with.
	 *
	 * @dataProvider provider_payments_that_go_through_during_the_pay_action
	 *
	 * @param string $intent_id_at_load      The intent the order names when the request loads it.
	 * @param string $intent_status_at_load  Its stored status then.
	 * @param string $paid_intent_id         The intent the other request writes, with a status that went through.
	 * @param bool   $hpos_with_data_caching Whether to use HPOS and enable data caching where available.
	 * @param bool   $loaded_again           Whether the request loads the order again before the other request
	 *                                       writes, as a plugin checking the pay form can.
	 * @param string $expected_intent_id     The intent the order names afterwards.
	 */
	public function test_pay_action_keeps_a_payment_that_went_through_and_takes_no_other_payment( string $intent_id_at_load, string $intent_status_at_load, string $paid_intent_id, bool $hpos_with_data_caching, bool $loaded_again, string $expected_intent_id ) {
		$this->use_order_storage_for_race( $hpos_with_data_caching );
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->update_meta_data( '_intent_id', $intent_id_at_load );
		$order->update_meta_data( '_intention_status', $intent_status_at_load );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->fire_before_pay_action( $order );
		if ( $loaded_again ) {
			wc_get_order( $order->get_id() )->read_meta_data();
		}
		$this->write_meta_in_another_request( $order->get_id(), '_intent_id', $paid_intent_id );
		$this->write_meta_in_another_request( $order->get_id(), '_intention_status', Intent_Status::SUCCEEDED );
		$this->set_stored_order_status_without_clearing_caches( $order->get_id(), 'wc-processing' );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );
		$this->order_service->finish_removing_earlier_attempts();

		// WooCommerce goes on with the object it saved, which now holds the order as stored.
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'woocommerce_payments', $order->get_payment_method() );
		$this->assertSame( 'succeeded', $order->get_meta( '_intention_status' ) );
		$this->assertSame( $expected_intent_id, $this->get_stored_meta( $order->get_id(), '_intent_id' ) );
		$this->assertSame( 'succeeded', $this->get_stored_meta( $order->get_id(), '_intention_status' ) );
		$this->assertSame( 'test', $this->get_stored_meta( $order->get_id(), '_wcpay_mode' ) );
		$this->assertNull( $this->get_stored_meta( $order->get_id(), '_wcpay_superseded_intent_ids' ) );
		$this->assertSame( 1, $error_notices );
		$this->assertSame( 'woocommerce_payments', wc_get_order( $order->get_id() )->get_payment_method() );
		$notes = $this->order_note_contents( $order );
		$this->assertStringNotContainsString( 'were removed', $notes );
		$this->assertStringContainsString( 'took no payment with another payment method, because the WooPayments payment', $notes );
	}

	/**
	 * Payments that go through while the pay-for-order page switches the order to another gateway: a 3DS step
	 * finished in another tab, and a card reader capture on an order whose earlier attempt a retry emptied.
	 *
	 * @return array
	 */
	public function provider_payments_that_go_through_during_the_pay_action(): array {
		$attempt     = self::PAYMENT_DETAILS_INTENT_ID;
		$card_reader = self::CARD_READER_INTENT_ID;
		$waiting     = self::EARLIER_ATTEMPT_INTENT_STATUS;
		$hpos        = $this->supports_hpos_data_caching() ? 'HPOS with data caching' : 'HPOS';

		$cases = [
			'3DS finished, posts table'                => [ $attempt, $waiting, $attempt, false, false, 'pi_test_payment_details' ],
			"3DS finished, $hpos"                      => [ $attempt, $waiting, $attempt, true, false, 'pi_test_payment_details' ],
			'3DS finished, posts table, loaded again'  => [ $attempt, $waiting, $attempt, false, true, 'pi_test_payment_details' ],
			"3DS finished, $hpos, loaded again"        => [ $attempt, $waiting, $attempt, true, true, 'pi_test_payment_details' ],
			'card reader capture, posts table'         => [ '', '', $card_reader, false, false, 'pi_test_card_reader' ],
			"card reader capture, $hpos"               => [ '', '', $card_reader, true, false, 'pi_test_card_reader' ],
			'card reader capture, posts table, loaded again' => [ '', '', $card_reader, false, true, 'pi_test_card_reader' ],
			"card reader capture, $hpos, loaded again" => [ '', '', $card_reader, true, true, 'pi_test_card_reader' ],
		];

		// HPOS before WooCommerce 7.9 writes the loaded status even when only the gateway changed.
		if ( version_compare( WC_VERSION, '7.9', '>=' ) ) {
			return $cases;
		}

		return array_filter(
			$cases,
			static function ( array $scenario ): bool {
				return ! $scenario[3];
			}
		);
	}

	/**
	 * A card reader payment can go through on an order no WooPayments attempt touched, loaded with another
	 * gateway. The order goes to WooPayments, which took the payment.
	 */
	public function test_pay_action_puts_woopayments_on_an_order_loaded_with_another_gateway() {
		$order = $this->create_order_loaded_with_another_gateway();
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		$this->write_payment_of_a_card_reader_in_another_request( $order->get_id() );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
		$this->assertSame( 'woocommerce_payments', wc_get_order( $order->get_id() )->get_payment_method() );
	}

	/**
	 * WooCommerce clears the payment mode when it saves the posted gateway on the order. When a WooPayments
	 * payment went through meanwhile and the order goes back to WooPayments, the mode of that payment is recorded
	 * again, so the WC Tracker counts the order as a test order.
	 */
	public function test_pay_action_records_the_payment_mode_again_when_it_keeps_a_payment_that_went_through() {
		$this->skip_without_payment_mode();
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order->set_payment_mode( 'test' );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->fire_before_pay_action( $order );
		$this->write_meta_in_another_request( $order->get_id(), '_intention_status', Intent_Status::SUCCEEDED );
		$this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$stored_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'woocommerce_payments', $stored_order->get_payment_method() );
		$this->assertSame( 'test', $stored_order->get_payment_mode() );
	}

	/**
	 * A plugin checking the pay form can save the order, or read its meta again, on WooCommerce's pay action, at
	 * any priority, registered after WooPayments. Neither stands in for WooCommerce's save with the posted
	 * gateway, and a WooPayments payment that goes through meanwhile still stops the other gateway's payment.
	 *
	 * @dataProvider provider_plugins_on_the_pay_action
	 *
	 * @param int  $priority       The plugin's priority on the action.
	 * @param bool $paid_in_action Whether the payment goes through while the plugin runs, which then reads the
	 *                             order's meta again before saving it.
	 */
	public function test_pay_action_stops_the_other_payment_whatever_a_plugin_does_on_the_action( int $priority, bool $paid_in_action ) {
		$order = $this->create_order_loaded_with_another_gateway();
		$this->hook_only_this_order_service_to_the_pay_action();
		add_action(
			'woocommerce_before_pay_action',
			function ( $order_being_paid ) use ( $paid_in_action ) {
				if ( $paid_in_action ) {
					$this->write_payment_of_a_card_reader_in_another_request( $order_being_paid->get_id() );
					$order_being_paid->read_meta_data( true );
				}
				$order_being_paid->save();
			},
			$priority
		);

		$this->fire_before_pay_action( $order );
		if ( ! $paid_in_action ) {
			$this->write_payment_of_a_card_reader_in_another_request( $order->get_id() );
		}
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
	}

	/**
	 * Between its pay action and its save with the posted gateway, WooCommerce saves the customer and asks which
	 * gateways are available, and code hooked there can save the order from an object of its own. That save
	 * isn't WooCommerce's, and a WooPayments payment that goes through after it still stops the other gateway's
	 * payment.
	 */
	public function test_pay_action_stops_the_other_payment_after_another_object_saved_the_order() {
		$order = $this->create_order_loaded_with_another_gateway();
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		wc_get_order( $order->get_id() )->save();
		$this->write_payment_of_a_card_reader_in_another_request( $order->get_id() );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
	}

	/**
	 * Between its pay action and its save with the posted gateway, WooCommerce checks again that the order needs
	 * payment, handing its own object to the filters there. A filter that saves it saves the gateway the order
	 * was loaded with, and a WooPayments payment that goes through after that save still stops the other
	 * gateway's payment.
	 */
	public function test_pay_action_stops_the_other_payment_after_a_filter_saved_the_order() {
		$order = $this->create_order_waiting_for_authentication();
		$this->hook_only_this_order_service_to_the_pay_action();
		$save_order = function ( $needs_payment, $order_checked ) {
			$order_checked->save();
			return $needs_payment;
		};
		add_filter( 'woocommerce_order_needs_payment', $save_order, 10, 2 );

		$this->fire_before_pay_action( $order );
		$order->needs_payment();
		remove_filter( 'woocommerce_order_needs_payment', $save_order, 10 );
		$this->write_meta_in_another_request( $order->get_id(), '_intention_status', Intent_Status::SUCCEEDED );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
	}

	/**
	 * The same, on an order loaded with another gateway, where the filter's save carries that gateway: a card
	 * reader payment captured after it still stops the other gateway's payment.
	 */
	public function test_pay_action_stops_the_other_payment_after_a_filter_saved_an_order_loaded_with_another_gateway() {
		$order = $this->create_order_loaded_with_another_gateway();
		$this->hook_only_this_order_service_to_the_pay_action();
		$save_order = function ( $needs_payment, $order_checked ) {
			$order_checked->save();
			return $needs_payment;
		};
		add_filter( 'woocommerce_order_needs_payment', $save_order, 10, 2 );

		$this->fire_before_pay_action( $order );
		$order->needs_payment();
		remove_filter( 'woocommerce_order_needs_payment', $save_order, 10 );
		$this->write_payment_of_a_card_reader_in_another_request( $order->get_id() );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
	}

	/**
	 * A payment the order held when WooCommerce loaded it, authorized or still being processed, can go through
	 * while the pay form is submitted, as a capture does. It is then charged, and stops the other gateway's
	 * payment like a new one.
	 *
	 * @dataProvider provider_payments_held_at_load_that_go_through
	 *
	 * @param string $intent_status_at_load The stored status of the order's payment when WooCommerce loads it.
	 */
	public function test_pay_action_stops_the_other_payment_when_the_loaded_payment_goes_through( string $intent_status_at_load ) {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, $intent_status_at_load );
		$order = wc_get_order( $order->get_id() );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		$this->write_meta_in_another_request( $order->get_id(), '_intention_status', Intent_Status::SUCCEEDED );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
		$this->assertSame( 'woocommerce_payments', wc_get_order( $order->get_id() )->get_payment_method() );
	}

	/**
	 * Payments an order can hold when loaded that later go through.
	 *
	 * @return array
	 */
	public function provider_payments_held_at_load_that_go_through(): array {
		return [
			'authorized, then captured'           => [ Intent_Status::REQUIRES_CAPTURE ],
			'still being processed, then charged' => [ Intent_Status::PROCESSING ],
		];
	}

	/**
	 * A long-running process can handle one pay action after another. Each watches its own order.
	 */
	public function test_pay_action_watches_the_order_of_a_later_pay_action() {
		$first_order = WC_Helper_Order::create_order();
		$order       = $this->create_order_loaded_with_another_gateway();
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $first_order );
		$this->fire_before_pay_action( $order );
		$this->write_payment_of_a_card_reader_in_another_request( $order->get_id() );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
	}

	/**
	 * A plugin can fire WooCommerce's pay action again from within it, for the same order once the payment went
	 * through and its meta was read again, or for another order. The order WooCommerce is paying stays watched
	 * as it was loaded, and the other gateway's payment is still stopped.
	 *
	 * @dataProvider provider_nested_pay_actions
	 *
	 * @param bool $for_another_order Whether the nested action is for another order.
	 */
	public function test_pay_action_keeps_watching_the_order_when_the_action_fires_again( bool $for_another_order ) {
		$order       = $this->create_order_loaded_with_another_gateway();
		$other_order = WC_Helper_Order::create_order();
		$this->hook_only_this_order_service_to_the_pay_action();
		$fired_again = false;
		add_action(
			'woocommerce_before_pay_action',
			function ( $order_being_paid ) use ( $for_another_order, $other_order, &$fired_again ) {
				if ( $fired_again ) {
					return;
				}
				$fired_again = true;
				$this->write_payment_of_a_card_reader_in_another_request( $order_being_paid->get_id() );
				$order_being_paid->read_meta_data( true );
				$this->fire_before_pay_action( $for_another_order ? $other_order : $order_being_paid );
			}
		);

		$this->fire_before_pay_action( $order );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, $error_notices );
	}

	/**
	 * What a nested pay action is for.
	 *
	 * @return array
	 */
	public function provider_nested_pay_actions(): array {
		return [
			'the same order' => [ false ],
			'another order'  => [ true ],
		];
	}

	/**
	 * Plugins on WooCommerce's pay action, by priority, and whether the payment goes through while they run.
	 *
	 * @return array
	 */
	public function provider_plugins_on_the_pay_action(): array {
		return [
			'a plugin saves the order'                   => [ 10, false ],
			'a plugin hooked last saves the order'       => [ PHP_INT_MAX, false ],
			'a plugin reads the meta again after the payment' => [ 10, true ],
			'a plugin hooked first reads the meta again' => [ PHP_INT_MIN, true ],
		];
	}

	/**
	 * Writes a captured card reader payment on the order as another request would.
	 *
	 * @param int $order_id The order.
	 */
	private function write_payment_of_a_card_reader_in_another_request( int $order_id ): void {
		$this->write_meta_in_another_request( $order_id, '_intent_id', self::CARD_READER_INTENT_ID );
		$this->write_meta_in_another_request( $order_id, '_intention_status', Intent_Status::SUCCEEDED );
	}

	/**
	 * A merchant can reopen an order whose WooPayments payment went through, and the shopper pay it with another
	 * gateway. The payment was there when WooCommerce loaded the order, so that gateway's payment goes ahead and
	 * the payment details stay, as before.
	 */
	public function test_pay_action_takes_the_other_payment_on_a_reopened_paid_order() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, Intent_Status::SUCCEEDED );
		$order = wc_get_order( $order->get_id() );
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->fire_before_pay_action( $order );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, self::OTHER_GATEWAY_ID );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertSame( 0, $error_notices );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'cod', $order->get_payment_method() );
		$this->assertSame( 'pi_test_payment_details', $order->get_meta( '_intent_id' ) );
	}

	/**
	 * A WooPayments payment from the pay-for-order page goes ahead when another went through meanwhile: the
	 * duplicate payment check settles the order on the payment that went through instead of charging again.
	 */
	public function test_pay_action_lets_a_woopayments_payment_go_ahead_when_another_went_through() {
		$order = $this->create_order_waiting_for_authentication();
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		$this->write_meta_in_another_request( $order->get_id(), '_intention_status', Intent_Status::SUCCEEDED );
		$error_notices = $this->count_error_notices_after_setting_the_gateway( $order, WC_Payment_Gateway_WCPay::GATEWAY_ID );

		$this->assertSame( 0, $error_notices );
		$this->assertSame( 'pi_test_payment_details', $this->get_stored_meta( $order->get_id(), '_intent_id' ) );
	}

	/**
	 * Only WooCommerce's own save, before it calls the other gateway, can stop that gateway's payment. A
	 * WooPayments payment that goes through later, such as while the other gateway saves the order as it takes
	 * its payment, adds no error notice: that payment is already being taken.
	 */
	public function test_pay_action_adds_no_notice_for_a_payment_that_goes_through_after_woocommerce_saved_the_order() {
		$order = $this->create_order_waiting_for_authentication();
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		try {
			$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );
			$order_in_the_other_gateway = wc_get_order( $order->get_id() );
			$this->write_payment_of_a_card_reader_in_another_request( $order->get_id() );
			$order_in_the_other_gateway->set_status( Order_Status::PROCESSING );
			$order_in_the_other_gateway->save();
			$error_notices = wc_notice_count( 'error' );
		} finally {
			wc_clear_notices();
		}

		$this->assertSame( 0, $error_notices );
	}

	/**
	 * WooCommerce goes on with the object it saved, and so do the plugins on its later pay action. Once the
	 * earlier attempt is removed, that object no longer holds its payment details, so a later save of it can't
	 * copy them back.
	 */
	public function test_pay_action_leaves_the_saved_order_without_the_removed_details() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$order = wc_get_order( $order->get_id() );
		$this->hook_only_this_order_service_to_the_pay_action();

		$this->fire_before_pay_action( $order );
		$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( '', $order->get_meta( '_intent_id' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_mode' ) );
	}

	/**
	 * With HPOS, a meta change saves the whole order when the order was last changed in an earlier second, and
	 * that save fires the hook the cleanup runs on. The order loaded then still holds what the cleanup has yet
	 * to remove, and the cleanup must not run on it again.
	 */
	public function test_pay_action_removes_the_earlier_attempt_once_when_its_removal_saves_the_order() {
		$this->store_orders_in_hpos_with_data_caching();
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->fire_before_pay_action( $order );
		// The first meta change saves the order, as when a second ends between WooCommerce's save and it. That
		// save changes the order in the current second, so WooCommerce saves no more.
		$saves_left = 1;
		add_filter(
			'woocommerce_orders_table_datastore_should_save_after_meta_change',
			function ( $should_save ) use ( &$saves_left ) {
				return 0 < $saves_left-- || $should_save;
			}
		);

		$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );

		$this->assertSame( 1, substr_count( $this->order_note_contents( $order ), 'were removed' ) );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_meta( '_wcpay_superseded_intent_ids', false ) );
	}

	/**
	 * Another request can start a new WooPayments attempt on the order while the pay-for-order page pays it, as
	 * a retry in another tab does. The attempt the order names when it is saved is the one removed and
	 * cancelled.
	 *
	 * @dataProvider provider_order_storage
	 *
	 * @param bool $hpos_with_data_caching Whether to use HPOS and enable data caching where available.
	 */
	public function test_pay_action_removes_the_attempt_the_order_names_when_it_is_saved( bool $hpos_with_data_caching ) {
		$this->use_order_storage_for_race( $hpos_with_data_caching );
		$order = $this->create_order_waiting_for_authentication();
		$this->hook_only_this_order_service_to_the_pay_action();
		$this->mock_wcpay_request( Cancel_Intention::class, 1, self::RETRY_ATTEMPT_INTENT_ID );

		$this->fire_before_pay_action( $order );
		$this->write_intent_id_in_another_request( $order->get_id(), self::RETRY_ATTEMPT_INTENT_ID );
		$this->set_gateway_as_the_pay_action_does( $order, self::OTHER_GATEWAY_ID );
		$this->order_service->finish_removing_earlier_attempts();

		$this->assertNull( $this->get_stored_meta( $order->get_id(), '_intent_id' ) );
		$reloaded = wc_get_order( $order->get_id() );
		if ( $hpos_with_data_caching && version_compare( WC_VERSION, '8.1', '<' ) ) {
			// Before WooCommerce 8.1, HPOS metadata writes leave the cached order object stale.
			$reloaded->read_meta_data( true );
		}
		$this->assertSame( [ 'pi_test_retry_attempt' ], $reloaded->get_meta( '_wcpay_superseded_intent_ids' ) );
	}

	/**
	 * Leaves the order service under test as the only one on the pay-for-order action, with no error notice
	 * pending. The plugin's own instance is hooked too, and would otherwise handle the order first.
	 */
	private function hook_only_this_order_service_to_the_pay_action(): void {
		remove_all_actions( 'woocommerce_before_pay_action' );
		remove_all_actions( 'woocommerce_after_order_object_save' );
		$this->order_service->init_hooks();
		// The session outlives a test, and an error notice left by an earlier one would stop the cleanup.
		wc_clear_notices();
	}

	/**
	 * Fires the action the way WooCommerce's pay-for-order form handler does.
	 *
	 * @param mixed $order The order being paid.
	 */
	private function fire_before_pay_action( $order ): void {
		/** This action is documented in WooCommerce's WC_Form_Handler::pay_action(). */
		do_action( 'woocommerce_before_pay_action', $order );
	}

	/**
	 * Puts the posted gateway on the order and saves it, as WooCommerce's pay-for-order form handler does
	 * once it has accepted the form, before it calls the gateway.
	 *
	 * @param WC_Order $order      The order being paid.
	 * @param string   $gateway_id The posted gateway.
	 */
	private function set_gateway_as_the_pay_action_does( WC_Order $order, string $gateway_id ): void {
		$order->set_payment_method( $gateway_id );
		$order->save();
	}

	/**
	 * Puts the posted gateway on the order as WooCommerce does, and counts the error notices that then stop
	 * WooCommerce from calling it. The notices are cleared, since the session outlives the test.
	 *
	 * @param WC_Order $order      The order being paid.
	 * @param string   $gateway_id The posted gateway.
	 *
	 * @return int
	 */
	private function count_error_notices_after_setting_the_gateway( WC_Order $order, string $gateway_id ): int {
		try {
			$this->set_gateway_as_the_pay_action_does( $order, $gateway_id );
			return wc_notice_count( 'error' );
		} finally {
			wc_clear_notices();
		}
	}

	/**
	 * Creates an order no WooPayments attempt touched, with another gateway, loaded as WooCommerce loads it.
	 *
	 * @return WC_Order
	 */
	private function create_order_loaded_with_another_gateway(): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( self::OTHER_STRIPE_GATEWAY_ID );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Creates an order whose WooPayments attempt waits for 3DS, loaded as WooCommerce loads it.
	 *
	 * @return WC_Order
	 */
	private function create_order_waiting_for_authentication(): WC_Order {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::EARLIER_ATTEMPT_INTENT_STATUS );

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Checkout actions that fire once an order is ready for payment.
	 *
	 * @return array
	 */
	public function provider_checkout_order_processed_actions(): array {
		return [
			'classic checkout'   => [ 'woocommerce_checkout_order_processed' ],
			'Store API checkout' => [ 'woocommerce_store_api_checkout_order_processed' ],
		];
	}

	/**
	 * Fires a checkout order processed action the way WooCommerce does.
	 *
	 * @param string   $action The checkout action. Classic checkout passes the order ID first.
	 * @param WC_Order $order  The order.
	 */
	private function fire_checkout_order_processed( string $action, WC_Order $order ): void {
		if ( 'woocommerce_checkout_order_processed' === $action ) {
			/** This action is documented in WooCommerce's WC_Checkout::process_checkout(). */
			do_action( $action, $order->get_id(), [], $order );
		} else {
			/** This action is documented in WooCommerce's Store API Checkout route. */
			do_action( $action, $order );
		}
	}

	/**
	 * Expects the earlier attempt's intent to be cancelled once, and the cancel to succeed or fail.
	 *
	 * @param Throwable|null $failure What the cancel request throws, or null when Stripe cancels the intent.
	 */
	private function expect_cancel_of_earlier_attempt( ?Throwable $failure = null ): void {
		$format_response = $this->mock_wcpay_request( Cancel_Intention::class, 1, self::PAYMENT_DETAILS_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' );
		if ( null !== $failure ) {
			$format_response->willThrowException( $failure );
			return;
		}

		$format_response->willReturn(
			WC_Helper_Intention::create_intention(
				[
					'id'     => self::PAYMENT_DETAILS_INTENT_ID,
					'status' => Intent_Status::CANCELED,
				]
			)
		);
	}

	/**
	 * Creates an order with a payment method and the payment details a WooPayments attempt stores,
	 * including the mode it records with them.
	 *
	 * @param string $gateway_id The order's payment method.
	 *
	 * @return WC_Order
	 */
	private function create_order_with_payment_details( string $gateway_id ): WC_Order {
		$order = new WC_Order();
		$order->set_status( Order_Status::PENDING );
		$order->set_customer_id( 1 );
		$order->set_currency( get_woocommerce_currency() );
		$order->set_total( '50' );
		$order->set_created_via( 'checkout' );
		$order->set_cart_hash( 'test_cart_hash' );

		$gateways = WC()->payment_gateways()->payment_gateways();
		$order->set_payment_method_title( $gateways['bacs']->get_title() );
		$order->set_payment_method( $gateway_id );
		$order->update_meta_data( '_stripe_customer_id', self::PAYMENT_DETAILS_CUSTOMER_ID );
		$order->update_meta_data( '_payment_method_id', self::PAYMENT_DETAILS_PAYMENT_METHOD_ID );
		$order->update_meta_data( '_intent_id', self::PAYMENT_DETAILS_INTENT_ID );
		$order->update_meta_data( '_wcpay_mode', self::PAYMENT_DETAILS_MODE );
		$order->save();

		return $order;
	}

	/**
	 * Merchant and shopper order emails mark both the subject and heading when the order was paid in test mode.
	 */
	public function test_test_mode_marker_applied_through_registered_filters() {
		$email_ids = [
			'new_order',
			'failed_order',
			'cancelled_order',
			'customer_processing_order',
			'customer_completed_order',
			'customer_on_hold_order',
			'customer_invoice',
			'customer_invoice_paid',
		];

		$this->assertEqualsCanonicalizing( $email_ids, WC_Payments_Order_Service::TEST_MODE_INDICATOR_EMAIL_IDS );

		foreach ( $email_ids as $email_id ) {
			remove_filter( "woocommerce_email_subject_{$email_id}", [ WC_Payments::get_order_service(), 'maybe_add_test_mode_to_email_subject' ] );
			remove_filter( "woocommerce_email_heading_{$email_id}", [ WC_Payments::get_order_service(), 'maybe_add_test_mode_to_email_heading' ] );
		}
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order_service->init_hooks();

		foreach ( $email_ids as $email_id ) {
			$subject = apply_filters( "woocommerce_email_subject_{$email_id}", '[Apparel Clothing]: Order #1811', $this->order );
			$heading = apply_filters( "woocommerce_email_heading_{$email_id}", 'Order #1811', $this->order );

			$this->assertSame( '[Test] [Apparel Clothing]: Order #1811', $subject, "Subject for {$email_id}" );
			$this->assertSame( '[Test] Order #1811', $heading, "Heading for {$email_id}" );
		}
	}

	/**
	 * Tests if the order is marked with the capture completed correctly.
	 * Public method update_order_status_from_intent calls private method mark_payment_capture_completed.
	 *
	 * @dataProvider mark_payment_capture_completed_provider
	 */
	public function test_mark_payment_capture_completed( $intent_args, $order_fraud_outcome_meta, $expected_fraud_outcome, $expected_fraud_meta_box ) {
		// Arrange: Create intention with proper outcome status, update order status to On Hold.
		$this->add_physical_product_to_order();
		$intent = WC_Helper_Intention::create_intention( $intent_args );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		if ( $order_fraud_outcome_meta ) {
			$this->order_service->set_fraud_outcome_status_for_order( $this->order, $order_fraud_outcome_meta );
		}

		// Act: Attempt to mark the payment/order complete.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent/transaction id was set, and that intent_status meta was set.
		$this->assertEquals( $intent->get_id(), $this->order->get_transaction_id() );
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and meta box type were set correctly.
		$this->assertEquals( $expected_fraud_outcome, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to a paid status.
		$this->assertTrue( $this->order->has_status( wc_get_is_paid_statuses() ) );

		// Assert: Check that the notes were updated.
		$notes         = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$expected_note = version_compare( constant( 'WC_VERSION' ), '10.4', '>=' )
			? 'Payment via Card (pi_mock).'
			: 'On hold to Processing';
		$this->assertStringContainsString( $expected_note, $notes[1]->content );
		$this->assertStringContainsString( 'successfully captured</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
	}

	public function mark_payment_capture_completed_provider() {
		return [
			'mark_capture_complete_no_fraud_outcome'     => [
				'intent_args'              => [],
				'order_fraud_outcome_meta' => false,
				'expected_fraud_outcome'   => false,
				'expected_fraud_meta_box'  => false,
			],
			'mark_capture_complete_fraud_outcome_allow'  => [
				'intent_args'              => [
					'metadata' => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_ALLOW,
					],
				],
				'order_fraud_outcome_meta' => false,
				'expected_fraud_outcome'   => Rule::FRAUD_OUTCOME_ALLOW,
				'expected_fraud_meta_box'  => Fraud_Meta_Box_Type::ALLOW,
			],
			'mark_capture_complete_fraud_outcome_review' => [
				'intent_args'              => [
					'metadata' => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_ALLOW,
					],
				],
				'order_fraud_outcome_meta' => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_outcome'   => Rule::FRAUD_OUTCOME_ALLOW,
				'expected_fraud_meta_box'  => Fraud_Meta_Box_Type::REVIEW_ALLOWED,
			],
		];
	}

	/**
	 * Tests that the "charged" note is not added when a "captured" note already exists.
	 * This prevents duplicate notes due to race conditions between manual capture and webhooks.
	 *
	 * @see https://github.com/Automattic/woocommerce-payments/issues/XXXXX
	 */
	public function test_mark_payment_completed_skips_when_capture_note_exists() {
		// Arrange: Create a succeeded intent (simulating what webhook receives).
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::SUCCEEDED ] );

		// Simulate the scenario where capture flow already completed:
		// 1. Order status is already "processing" (paid status)
		// 2. A "captured" note already exists
		// 3. _intention_status is already "succeeded".
		$this->order->set_status( Order_Status::PROCESSING );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::SUCCEEDED );

		// Add the capture note that would have been added by process_captured_payment().
		$capture_note = sprintf(
			'A payment of %s was <strong>successfully captured</strong> using WooPayments (<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>).',
			wp_strip_all_tags( html_entity_decode( wc_price( $this->order->get_total(), [ 'currency' => $this->order->get_currency() ] ) ) ),
			WC_Payments_Utils::compose_transaction_url( $intent->get_id(), $intent->get_charge()->get_id() ),
			$intent->get_id()
		);
		$this->order->add_order_note( $capture_note );

		$notes_before = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Simulate webhook calling update_order_status_from_intent with a succeeded intent.
		// Since _intention_status is already "succeeded" (not "requires_capture"),
		// this would normally call mark_payment_completed() and add a "charged" note.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: No new notes should be added because the capture note already exists.
		$notes_after = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes_before ), count( $notes_after ), 'No new notes should be added when capture note exists' );

		// Assert: Verify that no "charged" note was added.
		foreach ( $notes_after as $note ) {
			$this->assertStringNotContainsString( 'successfully charged', $note->content, 'No "charged" note should exist' );
		}
	}

	public function test_repeated_payment_leaves_cancelled_order_cancelled_when_price_format_differs() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->format_prices_as_in_euro_stores();

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_payment_leaves_cancelled_order_cancelled_when_language_differs() {
		$intent              = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$translate_to_german = function ( $translation, $text ) {
			return self::PAYMENT_SUCCESS_NOTE_TEXT === $text ? self::PAYMENT_SUCCESS_NOTE_GERMAN : $translation;
		};
		add_filter( 'gettext', $translate_to_german, 10, 2 );
		$this->complete_then_cancel_order( $intent );
		remove_filter( 'gettext', $translate_to_german, 10 );
		$this->assertSame( 1, count( preg_grep( '/erfolgreich belastet/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ), 'content' ) ) ) );

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_payment_leaves_order_completed_before_the_completed_intent_was_stored_cancelled_when_price_format_differs() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		$this->format_prices_as_in_euro_stores();

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_payment_leaves_order_completed_before_the_completed_intent_was_stored_cancelled_when_language_differs() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		// The repeated request runs in German. The locale switcher's own filters, at priority 10, still win while it renders English notes.
		$in_german = function () {
			return 'de_DE';
		};
		add_filter( 'locale', $in_german, 5 );
		add_filter( 'determine_locale', $in_german, 5 );
		$rendered_in_german = false;
		add_filter(
			'gettext',
			function ( $translation, $text ) use ( &$rendered_in_german ) {
				// Before WP 6.2 the locale switcher filters only get_locale(), not determine_locale().
				if ( self::PAYMENT_SUCCESS_NOTE_TEXT !== $text || 'de_DE' !== get_locale() ) {
					return $translation;
				}
				$rendered_in_german = true;
				return self::PAYMENT_SUCCESS_NOTE_GERMAN;
			},
			10,
			2
		);

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
		$this->assertTrue( $rendered_in_german );
		$this->assertSame( 'de_DE', determine_locale() );
	}

	public function test_repeated_payment_leaves_order_completed_before_the_completed_intent_was_stored_cancelled_when_written_in_customer_language() {
		$this->install_languages( [ 'de_DE' ] );
		$this->order->set_customer_id( self::factory()->user->create( [ 'locale' => 'de_DE' ] ) );
		$this->order->save();
		add_filter(
			'gettext',
			function ( $translation, $text ) {
				return self::PAYMENT_SUCCESS_NOTE_TEXT === $text && 'de_DE' === get_locale() ? self::PAYMENT_SUCCESS_NOTE_GERMAN : $translation;
			},
			10,
			2
		);
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		// The customer paid in their own language, as in a 3DS callback while logged in.
		switch_to_locale( 'de_DE' );
		$this->complete_then_cancel_order( $intent );
		restore_previous_locale();
		$this->forget_completed_intent();
		$this->assertSame( 1, count( preg_grep( '/erfolgreich belastet/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ), 'content' ) ) ) );

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_payment_leaves_order_completed_before_the_completed_intent_was_stored_cancelled_when_written_in_store_manager_language() {
		$this->install_languages( [ 'de_DE' ] );
		self::factory()->user->create(
			[
				'role'   => 'shop_manager',
				'locale' => 'de_DE',
			]
		);
		add_filter(
			'gettext',
			function ( $translation, $text ) {
				return self::PAYMENT_SUCCESS_NOTE_TEXT === $text && 'de_DE' === get_locale() ? self::PAYMENT_SUCCESS_NOTE_GERMAN : $translation;
			},
			10,
			2
		);
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		// The note was written in wp-admin, where notes follow the shop manager's profile language.
		switch_to_locale( 'de_DE' );
		$this->complete_then_cancel_order( $intent );
		restore_previous_locale();
		$this->forget_completed_intent();
		$this->assertSame( 1, count( preg_grep( '/erfolgreich belastet/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ), 'content' ) ) ) );

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_payment_skips_installed_languages_payment_notes_are_not_written_in() {
		$this->install_languages( [ 'fr_FR' ] );
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		$switched_to = [];
		add_action(
			'switch_locale',
			function ( $locale ) use ( &$switched_to ) {
				$switched_to[] = $locale;
			}
		);

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( [], $switched_to );
	}

	public function test_repeated_payment_leaves_order_completed_before_the_rebrand_cancelled() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		global $wpdb;
		// Write the notes as 6.1.x did. wp_update_comment() would run them through kses and change the markup.
		foreach ( wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) as $note ) {
			$wpdb->update( $wpdb->comments, [ 'comment_content' => str_replace( 'using WooPayments', 'using WooCommerce Payments', $note->content ) ], [ 'comment_ID' => $note->id ] );
		}
		clean_comment_cache( wp_list_pluck( wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ), 'id' ) );

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_capture_leaves_cancelled_order_cancelled_when_price_format_differs() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$this->complete_then_cancel_order( $intent );
		$this->assertSame( 'pi_test_repeated', wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_completed_intent_id' ) );
		$this->format_prices_as_in_euro_stores();

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->process_captured_payment( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, preg_grep( '/successfully captured/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) ) );
	}

	public function test_repeated_payment_leaves_cancelled_order_cancelled_when_a_later_payment_completed_it_since() {
		$repeated_intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $repeated_intent );
		$order = wc_get_order( $this->order->get_id() );
		$order->set_status( Order_Status::PENDING );
		$order->save();
		$this->order_service->update_order_status_from_intent( $order, WC_Helper_Intention::create_intention( [ 'id' => self::NEW_PAYMENT_INTENT_ID ] ) );
		$order = wc_get_order( $order->get_id() );
		$order->set_status( Order_Status::CANCELLED );
		$order->save();
		$this->format_prices_as_in_euro_stores();

		$order = wc_get_order( $order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $repeated_intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 2, $this->count_payment_success_notes( $order ) );
	}

	public function test_repeated_test_mode_payment_leaves_order_completed_before_the_completed_intent_was_stored_cancelled() {
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		$this->format_prices_as_in_euro_stores();

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, preg_grep( '/test mode/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) ) );
	}

	public function test_repeated_capture_leaves_order_completed_before_the_completed_intent_was_stored_cancelled() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		$this->format_prices_as_in_euro_stores();

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->process_captured_payment( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertCount( 1, preg_grep( '/successfully captured/', wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) ) );
	}

	public function test_repeated_payment_leaves_order_completed_before_the_completed_intent_was_stored_cancelled_after_the_site_moved() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] );
		$this->complete_then_cancel_order( $intent );
		$this->forget_completed_intent();
		add_filter(
			'admin_url',
			function ( $url ) {
				return str_replace( 'http://', 'https://', $url );
			}
		);

		$order = wc_get_order( $this->order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, $intent );

		$this->assertSame( 'cancelled', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 1, $this->count_payment_success_notes( $order ) );
	}

	public function test_new_payment_completes_order_an_earlier_payment_completed() {
		$this->add_physical_product_to_order();
		$this->complete_then_cancel_order( WC_Helper_Intention::create_intention( [ 'id' => self::REPEATED_INTENT_ID ] ) );
		$order = wc_get_order( $this->order->get_id() );
		$order->set_status( Order_Status::PENDING );
		$order->save();
		// The new payment started with a redirect, so a note already names its intent.
		$this->order_service->update_order_status_from_intent(
			$order,
			WC_Helper_Intention::create_intention(
				[
					'id'     => self::NEW_PAYMENT_INTENT_ID,
					'status' => Intent_Status::REQUIRES_ACTION,
				]
			)
		);

		$order = wc_get_order( $order->get_id() );
		$this->order_service->update_order_status_from_intent( $order, WC_Helper_Intention::create_intention( [ 'id' => self::NEW_PAYMENT_INTENT_ID ] ) );

		$this->assertSame( 'processing', wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 2, $this->count_payment_success_notes( $order ) );
	}

	/**
	 * Completes the test order with the intent, then cancels it as a merchant would.
	 *
	 * @param WC_Payments_API_Payment_Intention $intent The intent that pays the order.
	 */
	private function complete_then_cancel_order( WC_Payments_API_Payment_Intention $intent ): void {
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$this->assertTrue( $this->order->is_paid() );

		$order = wc_get_order( $this->order->get_id() );
		$order->set_status( Order_Status::CANCELLED );
		$order->save();
	}

	/**
	 * Removes the stored completing intent, as on an order completed before 11.4.0.
	 */
	private function forget_completed_intent(): void {
		$order = wc_get_order( $this->order->get_id() );
		$order->delete_meta_data( WC_Payments_Order_Service::COMPLETED_INTENT_ID_META_KEY );
		$order->save();
	}

	/**
	 * Makes the languages available to switch_to_locale(), as if their translations were installed.
	 *
	 * @param string[] $locales The locales.
	 */
	private function install_languages( array $locales ): void {
		add_filter(
			'get_available_languages',
			function ( $languages ) use ( $locales ) {
				return array_merge( $languages, $locales );
			}
		);
		// The switcher reads the available languages once, when it is created.
		$this->original_locale_switcher = $GLOBALS['wp_locale_switcher'];
		$GLOBALS['wp_locale_switcher']  = new WP_Locale_Switcher();
		$GLOBALS['wp_locale_switcher']->init();
	}

	/**
	 * Formats prices as Multi-Currency does for a visitor who picked EUR on a USD store.
	 */
	private function format_prices_as_in_euro_stores(): void {
		add_filter(
			'wc_price_args',
			function ( $args ) {
				return array_merge(
					$args,
					[
						'decimal_separator'  => ',',
						'thousand_separator' => '.',
						'price_format'       => '%2$s&nbsp;%1$s',
					]
				);
			}
		);
	}

	/**
	 * Counts the order's payment success notes, in English or in the stand-in German.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return int
	 */
	private function count_payment_success_notes( WC_Order $order ): int {
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		return count( preg_grep( '/successfully charged|erfolgreich belastet/', $notes ) );
	}

	/**
	 * Tests if the order is marked with the payment authorized correctly.
	 * Public method update_order_status_from_intent calls private method mark_payment_authorized.
	 *
	 * @dataProvider mark_payment_authorized_provider
	 */
	public function test_mark_payment_authorized( $intent_args, $expected_fraud_outcome, $expected_fraud_meta_box ) {
		// Arrange: Create intention with provided args.
		$intent = WC_Helper_Intention::create_intention( $intent_args );

		// Act: Attempt to mark the payment authorized.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and meta box type were set correctly.
		$this->assertEquals( $expected_fraud_outcome, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to on hold.
		$this->assertTrue( $this->order->has_status( Order_Status::ON_HOLD ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to On hold', $notes[1]->content );
		$this->assertStringContainsString( 'authorized</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
	}

	public function mark_payment_authorized_provider() {
		return [
			'mark_authorized_no_fraud_outcome_intent_status_requires_capture' => [
				'intent_args'             => [
					'status' => Intent_Status::REQUIRES_CAPTURE,
				],
				'expected_fraud_outcome'  => false,
				'expected_fraud_meta_box' => false,
			],
			'mark_authorized_no_fraud_outcome_intent_status_processing' => [
				'intent_args'             => [
					'status' => Intent_Status::PROCESSING,
				],
				'expected_fraud_outcome'  => false,
				'expected_fraud_meta_box' => false,
			],
			'mark_authorized_fraud_outcome_allow' => [
				'intent_args'             => [
					'status'   => Intent_Status::REQUIRES_CAPTURE,
					'metadata' => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_ALLOW,
					],
				],
				'expected_fraud_outcome'  => Rule::FRAUD_OUTCOME_ALLOW,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::ALLOW,
			],
		];
	}

	/**
	 * A later payment that succeeds without a fraud outcome, like a scheduled renewal retry,
	 * must not leave the order showing as blocked.
	 *
	 * @dataProvider clears_fraud_block_provider
	 */
	public function test_payment_without_fraud_outcome_clears_fraud_block( $intent_status ) {
		$this->order_service->mark_order_blocked_for_fraud(
			$this->order,
			'pi_blocked',
			Intent_Status::CANCELED,
			[ Fraud_Risk_Tools::RULE_AVS_VERIFICATION => Rule::FRAUD_OUTCOME_BLOCK ]
		);
		$intent = WC_Helper_Intention::create_intention(
			[
				'status'                 => $intent_status,
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertSame( '', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( '', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
		$this->assertSame( [], $this->order_service->get_fraud_ruleset_results_for_order( $this->order ) );
	}

	public function clears_fraud_block_provider() {
		return [
			'payment_completed'  => [ Intent_Status::SUCCEEDED ],
			'payment_authorized' => [ Intent_Status::REQUIRES_CAPTURE ],
		];
	}

	public function test_payment_held_for_amount_mismatch_clears_fraud_block() {
		$this->order_service->mark_order_blocked_for_fraud(
			$this->order,
			'pi_blocked',
			Intent_Status::CANCELED,
			[ Fraud_Risk_Tools::RULE_AVS_VERIFICATION => Rule::FRAUD_OUTCOME_BLOCK ]
		);
		$this->order->set_total( 25.19 );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount'                 => 2267,
				'status'                 => Intent_Status::SUCCEEDED,
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertSame( '', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( '', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
		$this->assertSame( [], $this->order_service->get_fraud_ruleset_results_for_order( $this->order ) );
	}

	public function test_payment_held_for_amount_mismatch_records_fraud_outcome() {
		$this->order->set_total( 25.19 );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount'                 => 2267,
				'status'                 => Intent_Status::SUCCEEDED,
				'metadata'               => [ 'fraud_outcome' => Rule::FRAUD_OUTCOME_ALLOW ],
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertSame( 'allow', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( 'allow', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
	}

	public function test_successful_retry_clears_expired_review_fraud_data() {
		$review_intent = WC_Helper_Intention::create_intention(
			[
				'id'       => 'pi_review',
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'metadata' => [
					'fraud_outcome'         => Rule::FRAUD_OUTCOME_REVIEW,
					'fraud_ruleset_results' => wp_json_encode( [ Fraud_Risk_Tools::RULE_AVS_VERIFICATION => Rule::FRAUD_OUTCOME_REVIEW ] ),
				],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $review_intent );
		$this->order_service->mark_payment_capture_expired( $this->order, 'pi_review', Intent_Status::CANCELED, $review_intent->get_charge()->get_id() );

		$this->assertSame( 'failed', $this->order->get_status() );
		$this->assertSame( 'review_expired', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		$retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'                     => 'pi_retry',
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $retry_intent );

		$this->assertTrue( $this->order->has_status( wc_get_is_paid_statuses() ) );
		$this->assertSame( '', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( '', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
		$this->assertSame( [], $this->order_service->get_fraud_ruleset_results_for_order( $this->order ) );
	}

	public function test_authorized_retry_clears_blocked_review_fraud_data() {
		$review_intent = WC_Helper_Intention::create_intention(
			[
				'id'       => 'pi_review',
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'metadata' => [ 'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $review_intent );

		$cancelled_intent = WC_Helper_Intention::create_intention(
			[
				'id'       => 'pi_review',
				'status'   => Intent_Status::CANCELED,
				'metadata' => [ 'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $cancelled_intent );

		$this->assertSame( 'cancelled', $this->order->get_status() );
		$this->assertSame( 'review_blocked', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
		$this->order->set_status( Order_Status::PENDING );
		$this->order->save();

		$retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'                     => 'pi_retry',
				'status'                 => Intent_Status::REQUIRES_CAPTURE,
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $retry_intent );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertSame( '', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( '', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
	}

	public function test_expired_retry_after_card_error_is_not_shown_as_reviewed() {
		$review_intent = WC_Helper_Intention::create_intention(
			[
				'id'       => 'pi_review',
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'metadata' => [ 'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $review_intent );
		$this->order_service->mark_payment_capture_expired( $this->order, 'pi_review', Intent_Status::CANCELED, $review_intent->get_charge()->get_id() );
		// The gateway sets only the box type when a later card payment fails with `card_error`.
		$this->order_service->set_fraud_meta_box_type_for_order( $this->order, Fraud_Meta_Box_Type::ALLOW );
		$retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'                     => 'pi_retry',
				'status'                 => Intent_Status::REQUIRES_CAPTURE,
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $retry_intent );

		$this->order_service->mark_payment_capture_expired( $this->order, 'pi_retry', Intent_Status::CANCELED, $retry_intent->get_charge()->get_id() );

		$this->assertSame( 'failed', $this->order->get_status() );
		$this->assertSame( '', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( '', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
	}

	public function test_authorized_retry_after_3ds_clears_stale_review_outcome() {
		$review_intent = WC_Helper_Intention::create_intention(
			[
				'id'       => 'pi_review',
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'metadata' => [ 'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $review_intent );
		$this->order_service->mark_payment_capture_expired( $this->order, 'pi_review', Intent_Status::CANCELED, $review_intent->get_charge()->get_id() );
		$this->order->set_status( Order_Status::PENDING );
		$this->order->save();

		$three_ds_intent = WC_Helper_Intention::create_intention(
			[
				'id'                     => 'pi_3ds',
				'status'                 => Intent_Status::REQUIRES_ACTION,
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $three_ds_intent );

		$this->assertSame( 'payment_started', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
		$this->assertSame( 'review', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );

		$retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'                     => 'pi_retry',
				'status'                 => Intent_Status::REQUIRES_CAPTURE,
				'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
			]
		);
		$this->order_service->update_order_status_from_intent( $this->order, $retry_intent );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertSame( '', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertSame( '', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );
	}

	/**
	 * Method `mark_payment_authorized` should exit if the order status is already on-hold.
	 */
	public function test_mark_payment_authorized_exits_on_existing_order_status_on_hold() {
		// Arrange: Create intention, set order status, and get the expected notes.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_CAPTURE ] );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the payment/order on-hold.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check that the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );

		// Assert: Check that the order is not locked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	public function test_payment_authorized_note_warns_when_authorized_amount_is_below_order_total() {
		$this->order->set_total( self::RAISED_ORDER_TOTAL );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount' => self::AUTHORIZED_AMOUNT,
				'status' => Intent_Status::REQUIRES_CAPTURE,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes     = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$note_text = wp_strip_all_tags( html_entity_decode( $notes[0]->content ) );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertStringContainsString( 'A payment of $12.00 was authorized', $note_text );
		$this->assertStringContainsString( 'The order total, $15.00, is higher than the authorized amount', $note_text );
	}

	/**
	 * @dataProvider payment_authorized_without_total_warning_provider
	 */
	public function test_payment_authorized_note_has_no_warning_when_authorized_amount_covers_order_total( $order_total ) {
		$this->order->set_total( $order_total );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount' => self::AUTHORIZED_AMOUNT,
				'status' => Intent_Status::REQUIRES_CAPTURE,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes     = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$note_text = wp_strip_all_tags( html_entity_decode( $notes[0]->content ) );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertStringContainsString( 'A payment of $12.00 was authorized', $note_text );
		$this->assertStringNotContainsString( 'The order total', $note_text );
	}

	public function payment_authorized_without_total_warning_provider() {
		return [
			'authorized amount equals order total' => [ self::AUTHORIZED_ORDER_TOTAL ],
			'authorized amount above order total'  => [ self::REDUCED_ORDER_TOTAL ],
		];
	}

	public function test_payment_authorized_note_has_no_warning_when_intent_is_processing() {
		$this->order->set_total( self::RAISED_ORDER_TOTAL );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount' => self::AUTHORIZED_AMOUNT,
				'status' => Intent_Status::PROCESSING,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes     = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$note_text = wp_strip_all_tags( html_entity_decode( $notes[0]->content ) );

		$this->assertStringContainsString( 'A payment of $12.00 was authorized', $note_text );
		$this->assertStringNotContainsString( 'The order total', $note_text );
	}

	public function test_payment_authorized_note_has_no_warning_when_currencies_differ() {
		$this->order->set_currency( Currency_Code::CANADIAN_DOLLAR );
		$this->order->set_total( self::RAISED_ORDER_TOTAL );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount'   => self::AUTHORIZED_AMOUNT,
				'currency' => 'usd',
				'status'   => Intent_Status::REQUIRES_CAPTURE,
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes     = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$note_text = wp_strip_all_tags( html_entity_decode( $notes[0]->content ) );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertStringContainsString( 'A payment of $12.00 USD was authorized', $note_text );
		$this->assertStringNotContainsString( 'The order total', $note_text );
	}

	public function test_held_for_review_note_warns_when_authorized_amount_is_below_order_total() {
		$this->order->set_total( self::RAISED_ORDER_TOTAL );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'amount'   => self::AUTHORIZED_AMOUNT,
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'metadata' => [
					'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW,
				],
			]
		);

		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes     = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$note_text = wp_strip_all_tags( html_entity_decode( $notes[0]->content ) );

		$this->assertSame( 'on-hold', $this->order->get_status() );
		$this->assertStringContainsString( 'A payment of $12.00 was held for review', $note_text );
		$this->assertStringContainsString( 'The order total, $15.00, is higher than the authorized amount', $note_text );
	}

	/**
	 * Tests if the order is marked with the payment authorized correctly.
	 * Public method update_order_status_from_intent calls private method mark_order_held_for_review_for_fraud.
	 *
	 * @dataProvider mark_order_held_for_review_for_fraud_provider
	 */
	public function test_mark_order_held_for_review_for_fraud( $intent_args ) {
		// Arrange: Create intention with provided args.
		$intent = WC_Helper_Intention::create_intention( $intent_args );

		// Act: Attempt to mark the payment authorized.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and meta box type were set correctly.
		$this->assertEquals( Rule::FRAUD_OUTCOME_REVIEW, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( Fraud_Meta_Box_Type::REVIEW, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to on hold.
		$this->assertTrue( $this->order->has_status( Order_Status::ON_HOLD ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to On hold', $notes[1]->content );
		$this->assertStringContainsString( 'held for review</strong> by one or more risk filters', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock&status_is=review&type_is=order_note" target="_blank" rel="noopener noreferrer">View more details', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
	}

	public function mark_order_held_for_review_for_fraud_provider() {
		return [
			'mark_held_for_review_no_fraud_outcome_intent_status_requires_capture' => [
				'intent_args' => [
					'status'   => Intent_Status::REQUIRES_CAPTURE,
					'metadata' => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW,
					],
				],
			],
			'mark_held_for_review_no_fraud_outcome_intent_status_processing' => [
				'intent_args' => [
					'status'   => Intent_Status::PROCESSING,
					'metadata' => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW,
					],
				],
			],
		];
	}

	/**
	 * Tests if the order is marked with the payment authorized correctly.
	 * Public method update_order_status_from_intent calls private method mark_payment_started.
	 *
	 * @dataProvider mark_payment_started_provider
	 */
	public function test_mark_payment_started( $intent_args, $expected_fraud_meta_box ) {
		// Arrange: Create intention with provided args.
		$intent = WC_Helper_Intention::create_intention( $intent_args );

		// Act: Attempt to mark the payment started.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and fraud meta box type meta were not set/set correctly.
		$this->assertEquals( false, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was not updated.
		$this->assertTrue( $this->order->has_status( Order_Status::PENDING ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'started</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( 'Payments (<code>pi_mock</code>)', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	public function mark_payment_started_provider() {
		return [
			'mark_payment_started_intent_status_requires_action' => [
				'intent_args'             => [
					'status'                 => Intent_Status::REQUIRES_ACTION,
					'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
				],
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::PAYMENT_STARTED,
			],
			'mark_payment_started_intent_status_requires_payment_method' => [
				'intent_args'             => [
					'status'                 => Intent_Status::REQUIRES_PAYMENT_METHOD,
					'payment_method_options' => [ 'card' => [ 'request_three_d_secure' => 'automatic' ] ],
				],
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::PAYMENT_STARTED,
			],
			'mark_payment_started_intent_status_requires_action_without_method_type' => [
				'intent_args'             => [ 'status' => Intent_Status::REQUIRES_ACTION ],
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::NOT_CARD,
			],
			'mark_payment_started_intent_status_requires_action_not_card' => [
				'intent_args'             => [
					'status'                 => Intent_Status::REQUIRES_ACTION,
					'payment_method_types'   => [ Payment_Method::BANCONTACT ],
					'payment_method_options' => [ Payment_Method::BANCONTACT => [] ],
				],
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::NOT_CARD,
			],
		];
	}

	/**
	 * Tests if the order is marked with the payment on hold for offline payments.
	 * Public method update_order_status_from_intent calls private method mark_payment_on_hold.
	 */
	public function test_mark_payment_on_hold() {
		// Arrange: Create intention with provided args.
		$intent = WC_Helper_Intention::create_intention(
			[
				'status'                 => Intent_Status::REQUIRES_ACTION,
				'payment_method_types'   => [ 'offline_test_payment_method' ],
				'payment_method_options' => [ Payment_Method::OFFLINE_PAYMENT_METHODS[0] => [] ],
			]
		);

		// Act: Attempt to mark the payment on hold.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and fraud meta box type meta were not set/set correctly.
		$this->assertEquals( false, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( Fraud_Meta_Box_Type::NOT_CARD, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to on hold.
		$this->assertTrue( $this->order->has_status( Order_Status::ON_HOLD ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'started</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( 'Payments (<code>pi_mock</code>)', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
	}

	/**
	 * Tests if mark_payment_started exits if the order status is not Peding.
	 * Public method update_order_status_from_intent calls private method mark_payment_started.
	 */
	public function test_mark_payment_started_exits_on_existing_order_status_not_pending() {
		// Arrange: Create intention with provided args, update order status.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_ACTION ] );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the payment started.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent_status meta was not set.
		$this->assertEquals( '', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and fraud meta box type meta were not set/set correctly.
		$this->assertEquals( false, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( false, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was not updated.
		$this->assertTrue( $this->order->has_status( Order_Status::ON_HOLD ) );

		// Assert: Check that the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * Tests if the order was marked failed successfully.
	 */
	public function test_mark_payment_failed() {
		// Arrange: Create the intent, get the charge, and set additional failed message.
		$intent  = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_ACTION ] );
		$charge  = $intent->get_charge();
		$message = 'This is the test failed message.';

		// Act: Attempt to mark the payment/order failed.
		$this->order_service->mark_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id(), $message );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( Intent_Status::REQUIRES_ACTION, $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Check that the order status was updated to failed status.
		$this->assertTrue( $this->order->has_status( Order_Status::FAILED ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to Failed', $notes[1]->content );
		$this->assertStringContainsString( 'failed</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );
		$this->assertStringContainsString( 'This is the test failed message.', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id(), $message );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes_2 );
	}

	/**
	 * Tests the content of the payment failure note generated for an order.
	 */
	public function test_get_payment_failure_note() {
		// Arrange: Create the intent, get the charge, and set an additional failed message.
		$intent  = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_ACTION ] );
		$charge  = $intent->get_charge();
		$message = 'This is the test failed message.';

		// Act: Generate the payment failure note.
		$note = $this->order_service->get_payment_failure_note( $this->order, $intent->get_id(), $charge->get_id(), $message );

		// Assert: The note follows the same format as other payment failure notes.
		$this->assertStringContainsString( 'A payment of', $note );
		$this->assertStringContainsString( '50.00', $note );
		$this->assertStringContainsString( 'failed</strong> using WooPayments', $note );
		$this->assertStringContainsString( $intent->get_id(), $note );
		$this->assertStringContainsString( $message, $note );
	}

	/**
	 * Provider decline details include escaped error data and an optional documentation link.
	 */
	public function test_get_provider_decline_message_with_doc_url() {
		$error = [
			'message'      => 'Customer <cancelled> checkout',
			'decline_code' => 'klarna_payment_declined',
			'doc_url'      => 'https://docs.example.com/klarna-decline',
		];

		$message = $this->order_service->get_provider_decline_message( $error );

		$this->assertSame( 'With the following message: <code>Customer &lt;cancelled&gt; checkout</code>. Decline code: <code>klarna_payment_declined</code>. <a href="https://docs.example.com/klarna-decline" target="_blank" rel="noopener noreferrer">More information</a>', $message );
	}

	/**
	 * Decline messages without a documentation URL do not add a link.
	 */
	public function test_get_provider_decline_message_without_doc_url() {
		$error = [
			'message'      => 'Customer cancelled checkout',
			'decline_code' => 'klarna_payment_declined',
		];

		$message = $this->order_service->get_provider_decline_message( $error );

		$this->assertSame( 'With the following message: <code>Customer cancelled checkout</code>. Decline code: <code>klarna_payment_declined</code>.', $message );
	}

	/**
	 * A provider error without a decline code retains the webhook's generic message format.
	 */
	public function test_get_provider_decline_message_without_decline_code() {
		$error = [
			'message' => 'Provider <error>',
		];

		$message = $this->order_service->get_provider_decline_message( $error );

		$this->assertSame( 'With the following message: <code>Provider &lt;error&gt;</code>', $message );
	}

	/**
	 * Method `mark_payment_failed` should exit if the order status is already failed.
	 */
	public function test_mark_payment_failed_exits_on_existing_order_status_failed() {
		// Arrange: Create the intent, get the charge, set additional failed message, and get expected notes.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_ACTION ] );
		$this->order->set_status( Order_Status::FAILED );
		$this->order->save();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the payment/order failed.
		$this->order_service->mark_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), '' );

		// Assert: Check that the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );

		// Assert: Check that the order is not locked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * A payment failure that arrives after the order was cancelled or refunded, for example a webhook
	 * delivered late, leaves the order status alone so WooCommerce sends no failed-order email.
	 *
	 * @dataProvider provider_order_no_longer_awaiting_payment
	 */
	public function test_mark_payment_failed_leaves_order_no_longer_awaiting_payment_unchanged( string $order_status, string $expected_status ) {
		// Arrange: Put the order in a status where its payment is no longer awaited.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$charge = $intent->get_charge();
		$this->order->set_status( $order_status );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::SUCCEEDED );
		$notes_before          = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$failed_actions_before = did_action( 'woocommerce_order_status_failed' );

		// Act: Deliver the payment failure.
		$this->order_service->mark_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id(), 'Your card was declined.' );

		// Assert: The status did not change and no failed-order transition fired.
		$this->assertSame( $expected_status, wc_get_order( $this->order->get_id() )->get_status() );
		$this->assertSame( $failed_actions_before, did_action( 'woocommerce_order_status_failed' ) );

		// Assert: One note says why the status was left alone, with a link to the payment and the failure reason.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( count( $notes_before ) + 1, $notes );
		$this->assertStringContainsString( 'arrived after this order was cancelled or refunded, so the order status was not changed', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );
		$this->assertStringContainsString( 'Your card was declined.', $notes[0]->content );

		// Assert: The intent status already stored on the order is kept, not replaced by the late event's.
		$this->assertSame( 'succeeded', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: The order is not left locked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: The same failure delivered again adds no second note.
		$this->order_service->mark_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id(), 'Your card was declined.' );
		$this->assertCount( count( $notes_before ) + 1, wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );
	}

	public function provider_order_no_longer_awaiting_payment(): array {
		return [
			'cancelled' => [ Order_Status::CANCELLED, 'cancelled' ],
			'refunded'  => [ Order_Status::REFUNDED, 'refunded' ],
		];
	}

	/**
	 * Tests that a declined payment fails the order and records the provider's decline details.
	 */
	public function test_mark_payment_declined() {
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$error  = [
			'message'      => 'The customer has terminated the authorization flow.',
			'decline_code' => 'generic_decline',
		];

		$this->order_service->mark_payment_declined( $this->order, $intent->get_id(), $intent->get_status(), $intent->get_charge()->get_id(), $error );

		$this->assertSame( 'failed', $this->order->get_status() );
		$this->assertEquals( 'requires_payment_method', $this->order_service->get_intention_status_for_order( $this->order ) );
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertStringContainsString( 'failed</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( 'With the following message: <code>The customer has terminated the authorization flow.</code>. Decline code: <code>generic_decline</code>.', $notes[0]->content );
		$this->assertStringContainsString( 'Pending payment to Failed', $notes[1]->content );
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * Tests that a declined payment still fails the order when the same failure note was
	 * already added, e.g. by the BNPL webhook, without duplicating the note.
	 */
	public function test_mark_payment_declined_with_existing_note_fails_order_without_duplicate_note() {
		$intent    = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$charge_id = $intent->get_charge()->get_id();
		$error     = [
			'message'      => 'The customer has terminated the authorization flow.',
			'decline_code' => 'generic_decline',
		];
		$this->order->add_order_note(
			$this->order_service->get_payment_failure_note( $this->order, $intent->get_id(), $charge_id, $this->order_service->get_provider_decline_message( $error ) )
		);

		$this->order_service->mark_payment_declined( $this->order, $intent->get_id(), $intent->get_status(), $charge_id, $error );

		$this->assertSame( 'failed', $this->order->get_status() );
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertStringContainsString( 'Pending payment to Failed', $notes[0]->content );
		$this->assertStringContainsString( 'Decline code: <code>generic_decline</code>', $notes[1]->content );
	}

	/**
	 * Tests that a declined payment does not change an order that another process is updating.
	 */
	public function test_mark_payment_declined_exits_if_order_locked() {
		$intent         = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$transient_name = 'wcpay_processing_intent_' . $this->order->get_id();
		set_transient( $transient_name, $intent->get_id(), 5 * MINUTE_IN_SECONDS );
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		$this->order_service->mark_payment_declined( $this->order, $intent->get_id(), $intent->get_status(), '', [ 'message' => 'Declined.' ] );

		$this->assertSame( 'pending', $this->order->get_status() );
		$this->assertEquals( '', $this->order_service->get_intention_status_for_order( $this->order ) );
		$this->assertEquals( $expected_notes, wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );
		$this->assertSame( $intent->get_id(), get_transient( $transient_name ) );
	}

	/**
	 * Tests that a second request for the same declined payment, which loaded the order before
	 * the first one failed it, does not fail the order again.
	 */
	public function test_mark_payment_declined_does_not_fail_a_stale_order_again() {
		$intent      = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$error       = [
			'message'      => 'The customer has terminated the authorization flow.',
			'decline_code' => 'generic_decline',
		];
		$stale_order = wc_get_order( $this->order->get_id() );
		// Another request fails the order in the database, leaving this request's caches untouched.
		$this->set_stored_order_status_without_clearing_caches( $this->order->get_id(), 'wc-failed' );

		$this->order_service->mark_payment_declined( $stale_order, $intent->get_id(), $intent->get_status(), '', $error );

		$this->assertSame( 'failed', $this->get_stored_order_status( $this->order->get_id() ) );
		$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * Changes an order's status directly in the database, as another request would.
	 *
	 * @param int    $order_id The order ID.
	 * @param string $status   The stored status, including the `wc-` prefix.
	 */
	private function set_stored_order_status_without_clearing_caches( int $order_id, string $status ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, [ 'post_status' => $status ], [ 'ID' => $order_id ] );
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( $this->get_orders_table(), [ 'status' => $status ], [ 'id' => $order_id ] );
		}
	}

	/**
	 * Reads an order's status from the database, bypassing the caches.
	 *
	 * @param int $order_id The order ID.
	 *
	 * @return string The status without the `wc-` prefix.
	 */
	private function get_stored_order_status( int $order_id ): string {
		global $wpdb;

		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$table  = $this->get_orders_table();
			$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$table} WHERE id = %d", $order_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} else {
			$status = $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $order_id ) );
		}

		return str_replace( 'wc-', '', (string) $status );
	}

	/**
	 * Gets the HPOS orders table name.
	 *
	 * @return string The table name.
	 */
	private function get_orders_table(): string {
		global $wpdb;

		// get_table_for_orders() only exists from WooCommerce 7.9, and the plugin supports 7.6.
		return method_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class, 'get_table_for_orders' )
			? \Automattic\WooCommerce\Utilities\OrderUtil::get_table_for_orders()
			: $wpdb->prefix . 'wc_orders';
	}

	/**
	 * Data provider for provider errors without a message.
	 *
	 * @return array[] Test cases with the provider error and the expected decline message.
	 */
	public function provider_errors_without_message_provider(): array {
		return [
			'error code only'         => [
				[ 'code' => 'payment_intent_payment_attempt_failed' ],
				'With the following message: <code>payment_intent_payment_attempt_failed</code>',
			],
			'no message and no code'  => [
				[ 'decline_code' => 'generic_decline' ],
				'With the following message: <code>We&#039;re not able to process this payment. Please try again later.</code>. Decline code: <code>generic_decline</code>.',
			],
			'empty message with code' => [
				[
					'code'    => 'card_declined',
					'message' => '',
				],
				'With the following message: <code>card_declined</code>',
			],
		];
	}

	/**
	 * A payment failure still fails an on-hold order: that is how a bounced bank transfer is recorded.
	 */
	public function test_mark_payment_failed_still_fails_on_hold_order() {
		// Arrange: Put the order on hold, as a pending bank transfer would be.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$charge = $intent->get_charge();
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();

		// Act: Deliver the payment failure.
		$this->order_service->mark_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id(), 'The bank transfer was returned.' );

		// Assert: The order is failed, with the usual failure note.
		$this->assertSame( 'failed', wc_get_order( $this->order->get_id() )->get_status() );
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'failed</strong> using WooPayments', $notes[0]->content );
	}

	/**
	 * Tests that a decline message is never empty when the provider error has no message.
	 *
	 * @dataProvider provider_errors_without_message_provider
	 *
	 * @param array  $error            The payment provider's error.
	 * @param string $expected_message The expected decline message.
	 */
	public function test_get_provider_decline_message_without_provider_message( array $error, string $expected_message ) {
		$this->assertSame( $expected_message, $this->order_service->get_provider_decline_message( $error ) );
	}

	/**
	 * Tests that an overlong provider message is shortened so the failure note can be saved.
	 */
	public function test_get_provider_decline_message_shortens_long_provider_message() {
		$long_message = str_repeat( 'a', 70000 );

		$message = $this->order_service->get_provider_decline_message( [ 'message' => $long_message ] );

		$this->assertSame( 'With the following message: <code>' . str_repeat( 'a', 1000 ) . '…</code>', $message );
	}

	/**
	 * Tests that a provider message at the length limit is kept whole.
	 */
	public function test_get_provider_decline_message_keeps_message_at_length_limit() {
		$message_at_limit = str_repeat( 'a', 1000 );

		$message = $this->order_service->get_provider_decline_message( [ 'message' => $message_at_limit ] );

		$this->assertSame( 'With the following message: <code>' . str_repeat( 'a', 1000 ) . '</code>', $message );
	}

	/**
	 * Tests that a declined payment does not change an order that is already failed.
	 */
	public function test_mark_payment_declined_exits_on_existing_order_status_failed() {
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$this->order->set_status( Order_Status::FAILED );
		$this->order->save();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		$this->order_service->mark_payment_declined( $this->order, $intent->get_id(), $intent->get_status(), '', [ 'message' => 'Declined.' ] );

		$this->assertEquals( $expected_notes, wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * A decline that arrives after the order was cancelled or refunded, for example once WooCommerce's
	 * unpaid-order timeout cancelled it while the shopper was on the payment provider's page, leaves
	 * the order status alone so WooCommerce sends no failed-order email.
	 *
	 * @dataProvider provider_order_no_longer_awaiting_payment
	 */
	public function test_mark_payment_declined_leaves_order_no_longer_awaiting_payment_unchanged( string $order_status, string $expected_status ) {
		// Arrange: Put the order in a status where its payment is no longer awaited.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$error  = [
			'message'      => 'The customer has terminated the authorization flow.',
			'decline_code' => 'generic_decline',
		];
		$this->order->set_status( $order_status );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::CANCELED );
		$notes_before          = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$failed_actions_before = did_action( 'woocommerce_order_status_failed' );

		// Act: Deliver the decline.
		$this->order_service->mark_payment_declined( $this->order, $intent->get_id(), $intent->get_status(), $intent->get_charge()->get_id(), $error );

		// Assert: The status did not change and no failed-order transition fired.
		$this->assertSame( $expected_status, wc_get_order( $this->order->get_id() )->get_status() );
		$this->assertSame( $failed_actions_before, did_action( 'woocommerce_order_status_failed' ) );

		// Assert: One note says why the status was left alone, with the provider's decline details.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( count( $notes_before ) + 1, $notes );
		$this->assertStringContainsString( 'arrived after this order was cancelled or refunded, so the order status was not changed', $notes[0]->content );
		$this->assertStringContainsString( 'Decline code: <code>generic_decline</code>', $notes[0]->content );

		// Assert: The intent status already stored on the order is kept, and the order is not left locked.
		$this->assertSame( 'canceled', $this->order_service->get_intention_status_for_order( $this->order ) );
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * Tests if the payment capture was noted failed.
	 *
	 * @dataProvider mark_payment_capture_failed_provider
	 */
	public function test_mark_payment_capture_failed_with_provider( $fraud_outcome, $expected_fraud_outcome, $expected_fraud_meta_box ) {
		// Arrange: Create the intent and get the charge. Set the fraud outcome status.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_ACTION ] );
		$charge = $intent->get_charge();
		if ( $fraud_outcome ) {
			$this->order_service->set_fraud_outcome_status_for_order( $this->order, $fraud_outcome );
		}

		// Act: Attempt to mark the payment capture failed.
		$this->order_service->mark_payment_capture_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id() );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( Intent_Status::REQUIRES_ACTION, $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status has not been changed, and that the fraud meta box type meta was set correctly.
		$this->assertEquals( $expected_fraud_outcome, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was not updated.
		$this->assertTrue( $this->order->has_status( [ Order_Status::PENDING ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'failed</strong> to complete using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	public function mark_payment_capture_failed_provider() {
		return [
			'fraud_outcome_not_set' => [
				'fraud_outcome'           => false,
				'expected_fraud_outcome'  => '',
				'expected_fraud_meta_box' => '',
			],
			'fraud_outcome_review'  => [
				'fraud_outcome'           => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_outcome'  => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::REVIEW_FAILED,
			],
		];
	}

	/**
	 * Tests if the payment capture was noted failed with a null intent status.
	 */
	public function test_mark_payment_capture_failed_null_intent_status() {
		// Arrange: Create the intent and get the charge.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => null ] );
		$charge = $intent->get_charge();

		// Act: Attempt to mark the payment capture failed.
		$this->order_service->mark_payment_capture_failed( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id() );

		// Assert: Check to make sure the intent_status meta was not set.
		$this->assertEquals( '', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Check that the order status was not updated.
		$this->assertTrue( $this->order->has_status( [ Order_Status::PENDING ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'failed</strong> to complete using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * Tests if the payment capture was marked expired succefully.
	 *
	 * @dataProvider mark_payment_capture_expired_provider
	 */
	public function test_mark_payment_capture_expired_with_provider( $fraud_outcome, $expected_fraud_outcome, $expected_fraud_meta_box ) {
		// Arrange: Create the intent, get the proper order status variations, and get the charge. Set the fraud outcome status.
		$intent            = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] );
		$order_status      = Order_Status::FAILED;
		$wc_order_statuses = wc_get_order_statuses();
		$charge            = $intent->get_charge();
		if ( $fraud_outcome ) {
			$this->order_service->set_fraud_outcome_status_for_order( $this->order, $fraud_outcome );
		}

		// Act: Attempt to mark the payment/order expired/failed.
		$this->order_service->mark_payment_capture_expired( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id() );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( Intent_Status::CANCELED, $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status has not been changed, and that the fraud meta box type meta was set correctly.
		$this->assertEquals( $expected_fraud_outcome, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to cancelled status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to ' . $wc_order_statuses['wc-failed'], $notes[1]->content );
		$this->assertStringContainsString( 'Payment authorization has <strong>expired</strong>', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_capture_expired( $this->order, $intent->get_id(), $intent->get_status(), $charge->get_id() );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes_2 );
	}

	public function mark_payment_capture_expired_provider() {
		return [
			'fraud_outcome_not_set' => [
				'fraud_outcome'           => false,
				'expected_fraud_outcome'  => '',
				'expected_fraud_meta_box' => '',
			],
			'fraud_outcome_review'  => [
				'fraud_outcome'           => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_outcome'  => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::REVIEW_EXPIRED,
			],
		];
	}

	/**
	 * Tests if the order is marked with the payment authorized correctly.
	 * Public method update_order_status_from_intent calls private method mark_payment_cancelled.
	 *
	 * @dataProvider mark_payment_cancelled_provider
	 */
	public function test_mark_payment_capture_cancelled( $intent_args, $order_fraud_outcome, $expected_fraud_outcome, $expected_fraud_meta_box ) {
		// Arrange: Create the intent, get the proper order status variations. Set the fraud outcome status.
		$intent            = WC_Helper_Intention::create_intention( $intent_args ); // Stripe uses single 'l'.
		$order_status      = Order_Status::CANCELLED; // WCPay uses double 'l'.
		$wc_order_statuses = wc_get_order_statuses(); // WooCommerce uses single 'l' for US English.
		if ( $order_fraud_outcome ) {
			$this->order_service->set_fraud_outcome_status_for_order( $this->order, Rule::FRAUD_OUTCOME_REVIEW );
		}

		// Act: Attempt to mark the payment/order cancelled.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( Intent_Status::CANCELED, $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status has not been changed, and that the fraud meta box type meta was set correctly.
		$this->assertEquals( $expected_fraud_outcome, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( $expected_fraud_meta_box, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to cancelled status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to ' . $wc_order_statuses['wc-cancelled'], $notes[0]->content );
		$this->assertStringContainsString( 'Payment authorization was successfully <strong>cancelled</strong>', $notes[1]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes_2 );
	}

	public function mark_payment_cancelled_provider() {
		return [
			'mark_payment_cancelled_no_fraud_outcome' => [
				'intent_args'             => [
					'status' => Intent_Status::CANCELED,
				],
				'order_fraud_outcome'     => false,
				'expected_fraud_outcome'  => '',
				'expected_fraud_meta_box' => '',
			],
			'mark_payment_cancelled_outcome_review_meta_box_blocked' => [
				'intent_args'             => [
					'status'   => Intent_Status::CANCELED,
					'metadata' => [
						'fraud_outcome' => Rule::FRAUD_OUTCOME_REVIEW,
					],
				],
				'order_fraud_outcome'     => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_outcome'  => Rule::FRAUD_OUTCOME_REVIEW,
				'expected_fraud_meta_box' => Fraud_Meta_Box_Type::REVIEW_BLOCKED,
			],
		];
	}

	/**
	 * Tests if the payment was blocked through the fraud rules.
	 */
	public function test_mark_order_blocked_for_fraud() {
		// Act: Attempt to mark the payment/order expired/cancelled.
		$this->order_service->mark_order_blocked_for_fraud( $this->order, 'pi_mock', Intent_Status::CANCELED );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( Intent_Status::CANCELED, $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and fraud meta box type meta were not set.
		$this->assertEquals( Rule::FRAUD_OUTCOME_BLOCK, $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( Fraud_Meta_Box_Type::BLOCK, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was has not been updated.
		$this->assertTrue( $this->order->has_status( Order_Status::PENDING ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'blocked</strong> by one or more risk filters', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock&status_is=block&type_is=order_note" target="_blank" rel="noopener noreferrer">View more details', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_order_blocked_for_fraud( $this->order, 'pi_mock', Intent_Status::CANCELED );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 1, $notes_2 );
	}

	/**
	 * Tests that a rule engine block, which fires before an intent exists, links the note to the order.
	 */
	public function test_mark_order_blocked_for_fraud_without_intent_links_to_order() {
		// Act: Block the order with no intent id, as happens for rule engine blocks.
		$this->order_service->mark_order_blocked_for_fraud( $this->order, '', Intent_Status::CANCELED );

		// Assert: With no intent to link to, the note falls back to the order id.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=' . $this->order->get_id() . '&status_is=block&type_is=order_note" target="_blank" rel="noopener noreferrer">View more details', $notes[0]->content );
	}

	/**
	 * Tests that the blocked note names the risk filters that fired when ruleset results are available.
	 */
	public function test_mark_order_blocked_for_fraud_with_ruleset_results() {
		// Act: Attempt to mark the payment/order blocked, with the rule engine results.
		$this->order_service->mark_order_blocked_for_fraud(
			$this->order,
			'pi_mock',
			Intent_Status::CANCELED,
			[
				'international_ip_address' => 'block',
				'some_unknown_rule'        => 'block',
			]
		);

		// Assert: Check that the note lists the fired risk filters, with a humanized fallback for the unknown rule key.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'blocked</strong> by the following risk filters', $notes[0]->content );
		$this->assertStringContainsString( 'Block if the country resolved from customer IP is not listed in your selling countries', $notes[0]->content );
		$this->assertStringContainsString( 'Some unknown rule', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock&status_is=block&type_is=order_note" target="_blank" rel="noopener noreferrer">View more details', $notes[0]->content );

		// Assert: Check that the ruleset results were persisted on the order.
		$this->assertSame(
			[
				'international_ip_address' => 'block',
				'some_unknown_rule'        => 'block',
			],
			$this->order_service->get_fraud_ruleset_results_for_order( $this->order )
		);

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_order_blocked_for_fraud(
			$this->order,
			'pi_mock',
			Intent_Status::CANCELED,
			[
				'international_ip_address' => 'block',
				'some_unknown_rule'        => 'block',
			]
		);
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 1, $notes_2 );
	}

	/**
	 * Tests that the held for review note names the risk filters that fired when the intent
	 * metadata carries the ruleset results.
	 */
	public function test_mark_order_held_for_review_for_fraud_with_ruleset_results() {
		// Arrange: Create intention with the fraud outcome and ruleset results in the metadata.
		$intent = WC_Helper_Intention::create_intention(
			[
				'status'   => Intent_Status::REQUIRES_CAPTURE,
				'metadata' => [
					'fraud_outcome'         => Rule::FRAUD_OUTCOME_REVIEW,
					'fraud_ruleset_results' => wp_json_encode( [ 'order_items_threshold' => 'review' ] ),
				],
			]
		);

		// Act: Attempt to mark the payment held for review.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		// Assert: Check that the note lists the fired risk filter.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'held for review</strong> by the following risk filters', $notes[0]->content );
		$this->assertStringContainsString( 'Place in review if the items count is not in your defined range', $notes[0]->content );

		// Assert: Check that the ruleset results were persisted on the order.
		$this->assertSame( [ 'order_items_threshold' => 'review' ], $this->order_service->get_fraud_ruleset_results_for_order( $this->order ) );

		// Assert: Confirm that the fraud outcome status and meta box type were set correctly.
		$this->assertEquals( 'review', $this->order_service->get_fraud_outcome_status_for_order( $this->order ) );
		$this->assertEquals( 'review', $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( count( $notes ), count( $notes_2 ) );
	}

	/**
	 * Tests if the payment was updated to show dispute created.
	 */
	public function test_mark_payment_dispute_created() {
		// Arrange: Set the charge_id and reason, and the order status.
		$charge_id    = 'ch_123';
		$amount       = '$123.45';
		$reason       = 'product_not_received';
		$deadline     = 'June 7, 2023';
		$order_status = Order_Status::ON_HOLD;

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline );

		// Assert: Check that the order status was updated to on-hold status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Assert: Check that dispute order note was added with relevant info and link to dispute detail.
		$this->assertStringContainsString( 'Payment has been disputed', $notes[0]->content );
		$this->assertStringContainsString( $amount, $notes[0]->content );
		$this->assertStringContainsString( 'Product not received', $notes[0]->content );
		$this->assertStringContainsString( $deadline, $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" target="_blank" rel="noopener noreferrer">Response due by', $notes[0]->content );

		// Assert: Check that order status change note was added.
		$this->assertStringContainsString( 'Pending payment to On hold', $notes[1]->content );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes_2 );
	}


	/**
	 * A charge can carry several disputes with identical amount, reason and
	 * deadline. The dispute ID keeps their notes distinct so they are not
	 * collapsed into one, while a re-delivered webhook for the same dispute
	 * still de-duplicates.
	 */
	public function test_mark_payment_dispute_created_distinguishes_disputes_by_id() {
		$charge_id = 'ch_123';
		$amount    = '$123.45';
		$reason    = 'product_not_received';
		$deadline  = 'June 7, 2023';

		$dispute_notes = function () {
			$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
			return array_values(
				array_filter(
					$notes,
					function ( $note ) {
						return false !== strpos( $note->content, 'Payment has been disputed' );
					}
				)
			);
		};

		// Act: Two disputes sharing everything but their ID.
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline, '', 'dp_first' );
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline, '', 'dp_second' );

		// Assert: Both disputes produced a note, each carrying its own ID.
		$this->assertCount( 2, $dispute_notes() );
		$contents = implode( "\n", wp_list_pluck( $dispute_notes(), 'content' ) );
		$this->assertStringContainsString( '(Dispute ID: dp_first)', $contents );
		$this->assertStringContainsString( '(Dispute ID: dp_second)', $contents );

		// Assert: Re-delivering the same dispute does not add another note.
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline, '', 'dp_first' );
		$this->assertCount( 2, $dispute_notes() );
	}

	/**
	 * Tests if the payment was updated to show inquiry created.
	 */
	public function test_mark_payment_dispute_created_for_inquiry() {
		// Arrange: Set the charge_id and reason, and the order status.
		$charge_id      = 'ch_123';
		$amount         = '$123.45';
		$reason         = 'product_not_received';
		$deadline       = 'June 7, 2023';
		$order_status   = Order_Status::ON_HOLD;
		$dispute_status = 'warning_needs_response';

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline, $dispute_status );

		// Assert: Check that the order status was updated to on-hold status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Assert: Check that dispute order note was added with relevant info and link to dispute detail.
		$this->assertStringNotContainsString( 'Payment has been disputed', $notes[0]->content );
		$this->assertStringContainsString( 'inquiry', $notes[0]->content );
		$this->assertStringContainsString( $amount, $notes[0]->content );
		$this->assertStringContainsString( 'Product not received', $notes[0]->content );
		$this->assertStringContainsString( $deadline, $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" target="_blank" rel="noopener noreferrer">Response due by', $notes[0]->content );

		// Assert: Check that order status change note was added.
		$this->assertStringContainsString( 'Pending payment to On hold', $notes[1]->content );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_dispute_created( $this->order, $charge_id, $amount, $reason, $deadline, $dispute_status );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes_2 );
	}

	/**
	 * Tests to make sure mark_payment_dispute_created exits if the order is invalid.
	 */
	public function test_mark_payment_dispute_created_exits_if_order_invalid() {
		// Arrange: Set the charge_id and reason, and the order status.
		$charge_id = 'ch_123';
		$amount    = '$123.45';
		$reason    = 'product_not_received';
		$deadline  = 'June 7, 2023';

		$order_status   = $this->order->get_status();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_created( 'fake_order', $charge_id, $amount, $reason, $deadline );

		// Assert: Check that the order status was not updated.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Confirm the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );
	}

	/**
	 * Tests if the payment was updated to show dispute closed with a win.
	 */
	public function test_mark_payment_dispute_closed_with_status_won() {
		// Arrange: Set the charge_id and status, and the order status.
		$charge_id    = 'ch_123';
		$status       = 'won';
		$order_status = Order_Status::COMPLETED;

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, $status );

		// Assert: Check that the order status was updated to completed status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to Completed', $notes[1]->content );
		$this->assertStringContainsString( 'Dispute has been closed with status won', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" target="_blank" rel="noopener noreferrer">dispute overview', $notes[0]->content );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, $status );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes_2 );
	}

	/**
	 * Tests if the payment was updated to show dispute closed with a loss and a refund.
	 */
	public function test_mark_payment_dispute_closed_with_status_lost() {
		// Arrange: Set the charge_id, dispute status, the order status, and update the order status.
		$this->add_physical_product_to_order();
		$charge_id    = 'ch_123';
		$status       = 'lost';
		$order_status = Order_Status::ON_HOLD;
		$this->order->update_status( $order_status ); // When a dispute is created, the order status is changed to On Hold.

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, $status );

		// Assert: Check that the order status was left in on-hold status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'On hold to Refunded', $notes[1]->content );
		$this->assertStringContainsString( 'Dispute has been closed with status lost', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" target="_blank" rel="noopener noreferrer">dispute overview', $notes[0]->content );

		// Assert: Check for created refund, and the amount is correct.
		$refunds = $this->order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( -50.0, (float) $refunds[0]->get_total() );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, $status );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 3, $notes_2 );
	}


	/**
	 * Tests if the order note was added to show inquiry closed.
	 */
	public function test_mark_payment_dispute_closed_with_status_warning_closed() {
		// Arrange: Set the charge_id, dispute status, the order status, and update the order status.
		$charge_id    = 'ch_123';
		$status       = 'warning_closed';
		$order_status = Order_Status::COMPLETED;
		$this->order->update_status( Order_Status::ON_HOLD ); // When a dispute is created, the order status is changed to On Hold.

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, $status );

		// Assert: Check that the order status was left in on-hold status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringNotContainsString( 'Dispute has been closed with status won', $notes[0]->content );
		$this->assertStringContainsString( 'inquiry', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" target="_blank" rel="noopener noreferrer">payment status', $notes[0]->content );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, $status );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 3, $notes_2 );
	}

	/**
	 * Tests that a non-lost close leaves an already fully refunded order refunded instead of
	 * promoting it back to completed. The motivating case is a charge whose sibling dispute was
	 * lost and refunded in full first.
	 */
	public function test_mark_payment_dispute_closed_with_status_won_leaves_fully_refunded_order_unchanged() {
		// Arrange: Put the order on hold as a dispute would, then refund it in full, which WooCommerce core moves to refunded.
		$charge_id = 'ch_123';
		$status    = 'won';
		$this->order->update_status( Order_Status::ON_HOLD );
		wc_create_refund(
			[
				'amount'   => $this->order->get_total(),
				'order_id' => $this->order->get_id(),
			]
		);
		$order = wc_get_order( $this->order->get_id() );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order was left in refunded status.
		$this->assertTrue( $order->has_status( [ 'refunded' ] ) );

		// Assert: Check that both the skipped completion note and the dispute closed note were added.
		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'Dispute has been closed with status won', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because it has already been fully refunded.', $contents );
		$this->assertStringContainsString( 'On hold to Refunded', $contents );
		$this->assertCount( 4, $notes );

		// Assert: Applying the same data multiple times does not cause duplicate actions.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertCount( 4, $notes_2 );
	}

	/**
	 * Tests that an inquiry closing on an already fully refunded order leaves the order refunded.
	 */
	public function test_mark_payment_dispute_closed_with_status_warning_closed_leaves_fully_refunded_order_unchanged() {
		// Arrange: Put the order on hold as an inquiry would, then refund it in full.
		$charge_id = 'ch_123';
		$status    = 'warning_closed';
		$this->order->update_status( Order_Status::ON_HOLD );
		wc_create_refund(
			[
				'amount'   => $this->order->get_total(),
				'order_id' => $this->order->get_id(),
			]
		);
		$order = wc_get_order( $this->order->get_id() );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order was left in refunded status.
		$this->assertTrue( $order->has_status( [ 'refunded' ] ) );

		// Assert: Check that both the skipped completion note and the inquiry closed note were added.
		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'inquiry', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because it has already been fully refunded.', $contents );
		$this->assertCount( 4, $notes );
	}

	/**
	 * Tests the webhook ordering where the refund lands before the dispute: the order is fully
	 * refunded, a dispute then puts it back on hold, and the close has to resolve that hold
	 * rather than leaving the order stranded on hold with no further webhook to move it.
	 */
	public function test_mark_payment_dispute_closed_with_status_won_refunds_fully_refunded_order_on_hold() {
		// Arrange: Refund the order in full, then put it back on hold as a later dispute would.
		$charge_id = 'ch_123';
		$status    = 'won';
		wc_create_refund(
			[
				'amount'   => $this->order->get_total(),
				'order_id' => $this->order->get_id(),
			]
		);
		$order = wc_get_order( $this->order->get_id() );
		$order->update_status( Order_Status::ON_HOLD );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order was moved back to refunded rather than left on hold.
		$this->assertTrue( $order->has_status( [ 'refunded' ] ) );

		// Assert: Check that both the skipped completion note and the dispute closed note were added.
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'Dispute has been closed with status won', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because it has already been fully refunded.', $contents );
		$this->assertStringContainsString( 'On hold to Refunded', $contents );
	}

	/**
	 * Tests that an inquiry closing on a fully refunded order that is on hold also resolves the hold.
	 */
	public function test_mark_payment_dispute_closed_with_status_warning_closed_refunds_fully_refunded_order_on_hold() {
		// Arrange: Refund the order in full, then put it back on hold as a later inquiry would.
		$charge_id = 'ch_123';
		$status    = 'warning_closed';
		wc_create_refund(
			[
				'amount'   => $this->order->get_total(),
				'order_id' => $this->order->get_id(),
			]
		);
		$order = wc_get_order( $this->order->get_id() );
		$order->update_status( Order_Status::ON_HOLD );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order was moved back to refunded rather than left on hold.
		$this->assertTrue( $order->has_status( [ 'refunded' ] ) );

		// Assert: Check that both the skipped completion note and the inquiry closed note were added.
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'inquiry', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because it has already been fully refunded.', $contents );
	}

	/**
	 * Tests that the guard is deliberately limited to full refunds: a partially refunded order
	 * still moves to completed, exactly as it did before.
	 */
	public function test_mark_payment_dispute_closed_with_status_won_completes_partially_refunded_order() {
		// Arrange: Put the order on hold as a dispute would, then refund half of it.
		$charge_id = 'ch_123';
		$status    = 'won';
		$this->order->update_status( Order_Status::ON_HOLD );
		wc_create_refund(
			[
				'amount'   => (float) $this->order->get_total() / 2,
				'order_id' => $this->order->get_id(),
			]
		);
		$order = wc_get_order( $this->order->get_id() );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order status was updated to completed status.
		$this->assertTrue( $order->has_status( [ 'completed' ] ) );

		// Assert: Check that the notes were updated, and no skip note was added.
		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'Dispute has been closed with status won', $contents );
		$this->assertStringContainsString( 'On hold to Completed', $contents );
		$this->assertCount( 3, $notes );
	}

	/**
	 * Tests that a zero total order, whose remaining refund amount is trivially zero, is not
	 * mistaken for a fully refunded one.
	 */
	public function test_mark_payment_dispute_closed_with_status_won_completes_zero_total_order() {
		// Arrange: Create a zero total order and put it on hold as a dispute would.
		$charge_id = 'ch_123';
		$status    = 'won';
		$order     = WC_Helper_Order::create_order( 1, 0 );
		$order->update_status( Order_Status::ON_HOLD );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order status was updated to completed status.
		$this->assertTrue( $order->has_status( [ 'completed' ] ) );

		// Assert: Check that the notes were updated, and no skip note was added.
		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = $this->order_note_contents( $order );
		$this->assertStringContainsString( 'Dispute has been closed with status won', $contents );
		$this->assertStringContainsString( 'On hold to Completed', $contents );
		$this->assertCount( 3, $notes );
	}

	/**
	 * Tests that the zero total clamp does not override an explicitly refunded status: a zero total
	 * order already marked refunded must not be promoted to completed.
	 */
	public function test_mark_payment_dispute_closed_with_status_won_leaves_refunded_zero_total_order_unchanged() {
		// Arrange: Create a zero total order that has already been marked refunded.
		$charge_id = 'ch_123';
		$status    = 'won';
		$order     = WC_Helper_Order::create_order( 1, 0 );
		$order->update_status( Order_Status::REFUNDED );

		// Act: Attempt to mark payment dispute closed.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order was left in refunded status.
		$this->assertTrue( $order->has_status( [ 'refunded' ] ) );

		// Assert: Check that both the skipped completion note and the dispute closed note were added.
		$contents = $this->order_note_contents( $order );
		$this->assertStringContainsString( 'Dispute has been closed with status won', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because it has already been fully refunded.', $contents );
	}

	/**
	 * Tests that closing one of a charge's disputes does not lift the hold that a sibling
	 * dispute still needs. The motivating case is an AmEx or Klarna charge disputed once per
	 * separately shipped item: winning the first must not present the order as settled while
	 * the second is still counting down its evidence deadline.
	 */
	public function test_mark_payment_dispute_closed_leaves_order_on_hold_while_sibling_dispute_open() {
		// Arrange: Two disputes on the same charge, both open, so the order sits on hold.
		$charge_id = 'ch_123';
		$this->create_dispute( $charge_id, 'dp_first' );
		$this->create_dispute( $charge_id, 'dp_second' );

		// Act: Close only the first dispute.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_first' );

		// Assert: Check that the order was left on hold for the dispute that is still open.
		$this->assertTrue( $this->order->has_status( [ 'on-hold' ] ) );

		// Assert: Check that the close was recorded and the reason for staying on hold explained.
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'Dispute has been closed with status won', $contents );
		$this->assertStringContainsString( '(Dispute ID: dp_first)', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because 1 other dispute on this payment is still open.', $contents );
		$this->assertStringNotContainsString( 'On hold to Completed', $contents );
	}

	/**
	 * Tests that the hold is lifted once the charge's last open dispute closes, so the guard
	 * against a sibling dispute does not strand the order on hold.
	 */
	public function test_mark_payment_dispute_closed_completes_order_once_last_dispute_closes() {
		// Arrange: Two disputes on the same charge, the first of which has already closed.
		$charge_id = 'ch_123';
		$this->create_dispute( $charge_id, 'dp_first' );
		$this->create_dispute( $charge_id, 'dp_second' );
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_first' );

		// Act: Close the remaining dispute.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_second' );

		// Assert: Check that the order status was updated to completed status.
		$this->assertTrue( $this->order->has_status( [ 'completed' ] ) );

		// Assert: Check that each dispute produced its own close note rather than being de-duplicated.
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( '(Dispute ID: dp_first)', $contents );
		$this->assertStringContainsString( '(Dispute ID: dp_second)', $contents );
		$this->assertStringContainsString( 'On hold to Completed', $contents );
	}

	/**
	 * Tests the combined failure: the first dispute is lost and refunds the order in full, then
	 * the sibling is won. The order must stay refunded rather than being promoted to completed,
	 * which would have WooCommerce Analytics count the payment as revenue a second time.
	 */
	public function test_mark_payment_dispute_closed_leaves_order_refunded_after_sibling_dispute_lost() {
		// Arrange: Two disputes on the same charge, the first of which was lost and refunded in full.
		$charge_id = 'ch_123';
		$this->create_dispute( $charge_id, 'dp_first' );
		$this->create_dispute( $charge_id, 'dp_second' );
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'lost', [], 'dp_first' );
		$order = wc_get_order( $this->order->get_id() );

		// Act: Close the surviving dispute in the merchant's favour.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, 'won', [], 'dp_second' );

		// Assert: Check that the order was left in refunded status.
		$this->assertTrue( $order->has_status( [ 'refunded' ] ) );

		// Assert: Check that the refund from the lost dispute was not joined by a second one.
		$this->assertCount( 1, $order->get_refunds() );

		// Assert: Check that the reason for skipping completion was recorded.
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'The order was not marked as completed because it has already been fully refunded.', $contents );
		$this->assertStringNotContainsString( 'On hold to Completed', $contents );
	}

	/**
	 * Tests that a charge carrying more than two disputes reports every one that is still open.
	 */
	public function test_mark_payment_dispute_closed_counts_every_open_sibling_dispute() {
		// Arrange: Three disputes on the same charge, all open.
		$charge_id = 'ch_123';
		$this->create_dispute( $charge_id, 'dp_first' );
		$this->create_dispute( $charge_id, 'dp_second' );
		$this->create_dispute( $charge_id, 'dp_third' );

		// Act: Close one of them.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_first' );

		// Assert: Check that the note counted both remaining disputes.
		$this->assertStringContainsString(
			'The order was not marked as completed because 2 other disputes on this payment are still open.',
			$this->order_note_contents()
		);
	}

	/**
	 * Tests that an inquiry closing while a dispute is still open also leaves the hold in place.
	 */
	public function test_mark_payment_dispute_closed_with_status_warning_closed_leaves_order_on_hold_while_sibling_open() {
		// Arrange: An inquiry and a dispute on the same charge, both open.
		$charge_id = 'ch_123';
		$this->create_dispute( $charge_id, 'dp_inquiry', 'warning_needs_response' );
		$this->create_dispute( $charge_id, 'dp_dispute' );

		// Act: Close the inquiry.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'warning_closed', [], 'dp_inquiry' );

		// Assert: Check that the order was left on hold for the dispute that is still open.
		$this->assertTrue( $this->order->has_status( [ 'on-hold' ] ) );

		// Assert: Check that the inquiry close was recorded and the hold explained.
		$contents = $this->order_note_contents();
		$this->assertStringContainsString( 'inquiry', $contents );
		$this->assertStringContainsString( '(Dispute ID: dp_inquiry)', $contents );
		$this->assertStringContainsString( 'The order was not marked as completed because 1 other dispute on this payment is still open.', $contents );
	}

	/**
	 * Tests that a re-delivered close webhook is still de-duplicated now that the note carries a
	 * dispute ID, and that the replay does not resurrect the dispute as open.
	 */
	public function test_mark_payment_dispute_closed_is_idempotent_per_dispute_id() {
		// Arrange: Two disputes on the same charge, both open.
		$charge_id = 'ch_123';
		$this->create_dispute( $charge_id, 'dp_first' );
		$this->create_dispute( $charge_id, 'dp_second' );
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_first' );

		// Assert: The status change, the two dispute notes, the sibling note and the close note.
		$this->assertCount( 5, wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );

		// Act: Replay the same close.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_first' );

		// Assert: Check that the replay added no notes and left the order on hold.
		$this->assertCount( 5, wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] ) );
		$this->assertTrue( $this->order->has_status( [ 'on-hold' ] ) );

		// Assert: Check that closing the sibling still completes the order.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_second' );
		$this->assertTrue( $this->order->has_status( [ 'completed' ] ) );
	}

	/**
	 * Tests that an order whose dispute was recorded before this bookkeeping existed keeps the
	 * behaviour it had: with no open disputes on record, a win completes the order.
	 */
	public function test_mark_payment_dispute_closed_completes_order_without_recorded_disputes() {
		// Arrange: Put the order on hold as a dispute would, without recording the dispute ID.
		$charge_id = 'ch_123';
		$this->order->update_status( Order_Status::ON_HOLD );

		// Act: Close a dispute the order has no record of.
		$this->order_service->mark_payment_dispute_closed( $this->order, $charge_id, 'won', [], 'dp_unknown' );

		// Assert: Check that the order status was updated to completed status.
		$this->assertTrue( $this->order->has_status( [ 'completed' ] ) );

		// Assert: Check that no open sibling was claimed.
		$this->assertStringNotContainsString( 'still open', $this->order_note_contents() );
	}

	/**
	 * Tests to make sure mark_payment_dispute_closed exits if the order is invalid.
	 */
	public function test_mark_payment_dispute_closed_exits_if_order_invalid() {
		// Arrange: Set the charge_id and reason, and the order status.
		$charge_id      = 'ch_123';
		$status         = 'won';
		$order_status   = $this->order->get_status();
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark payment dispute created.
		$this->order_service->mark_payment_dispute_closed( 'fake_order', $charge_id, $status );

		// Assert: Check that the order status was not updated.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Confirm the notes were not updated.
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );
	}

	/**
	 * Tests that an actionable early fraud warning stores meta and adds a note once.
	 */
	public function test_mark_payment_early_fraud_warning_actionable() {
		// Act: Mark the early fraud warning on the order.
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_123', 'issfr_123', true, 'made_with_stolen_card', 1719800000 );

		// Assert: Check that the early fraud warning meta was persisted (read back from the database).
		$this->assertSame(
			[
				'efw_id'         => 'issfr_123',
				'efw_actionable' => true,
				'efw_type'       => 'made_with_stolen_card',
				'created'        => 1719800000,
			],
			wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_early_fraud_warning', true )
		);
		$this->assertSame(
			'1719800000',
			(string) wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_early_fraud_warning_actionable', true )
		);

		// Assert: Check that the note was added with the reason and a link to the payment details.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'Payment has received an early fraud warning with reason', $notes[0]->content );
		$this->assertStringContainsString( 'Made with stolen card', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" class="wcpay-efw-refund-link" target="_blank" rel="noopener noreferrer">Refunding the payment now</a> can prevent a dispute', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=ch_123" target="_blank" rel="noopener noreferrer">payment details', $notes[0]->content );

		// Assert: Applying the same data multiple times does not cause duplicate notes.
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_123', 'issfr_123', true, 'made_with_stolen_card', 1719800000 );
		$notes_2 = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 1, $notes_2 );
	}

	/**
	 * Tests that a resolved early fraud warning overwrites the meta and adds a resolved note.
	 */
	public function test_mark_payment_early_fraud_warning_resolved() {
		// Arrange: Store an actionable early fraud warning first.
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_123', 'issfr_123', true, 'made_with_stolen_card', 1719800000 );

		// Act: Mark the same early fraud warning as no longer actionable.
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_123', 'issfr_123', false, 'made_with_stolen_card', 1719800000 );

		// Assert: Check that the persisted early fraud warning meta was overwritten with the latest state.
		$this->assertSame(
			[
				'efw_id'         => 'issfr_123',
				'efw_actionable' => false,
				'efw_type'       => 'made_with_stolen_card',
				'created'        => 1719800000,
			],
			wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_early_fraud_warning', true )
		);
		$this->assertSame(
			'',
			wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_early_fraud_warning_actionable', true )
		);

		// Assert: Check that a resolved note was added on top of the actionable one.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( 2, $notes );
		$this->assertStringContainsString( 'The early fraud warning received for this payment is no longer actionable', $notes[0]->content );
		$this->assertStringContainsString( 'Payment has received an early fraud warning', $notes[1]->content );
	}

	/**
	 * Tests that an unknown fraud type produces a note without a reason.
	 */
	public function test_mark_payment_early_fraud_warning_with_unknown_fraud_type() {
		// Act: Mark an early fraud warning with a fraud type we have no label for.
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_123', 'issfr_123', true, 'some_future_fraud_type', 1719800000 );

		// Assert: Check that the note was added without the reason clause.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Payment has received an early fraud warning. <a', $notes[0]->content );
		$this->assertStringContainsString( '>Refunding the payment now</a> can prevent a dispute', $notes[0]->content );
		$this->assertStringNotContainsString( 'with reason', $notes[0]->content );
	}

	/**
	 * Tests to make sure mark_payment_early_fraud_warning exits if the order is invalid.
	 */
	public function test_mark_payment_early_fraud_warning_exits_if_order_invalid() {
		// Arrange: Get current notes.
		$expected_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		// Act: Attempt to mark the early fraud warning on an invalid order.
		$this->order_service->mark_payment_early_fraud_warning( 'fake_order', 'ch_123', 'issfr_123', true, 'made_with_stolen_card', 1719800000 );

		// Assert: Confirm no meta was stored and the notes were not updated.
		$this->assertSame( '', $this->order->get_meta( '_wcpay_early_fraud_warning', true ) );
		$updated_notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertEquals( $expected_notes, $updated_notes );
	}

	/**
	 * Tests that only orders with an actionable early fraud warning are returned.
	 */
	public function test_get_actionable_early_fraud_warning_orders_filters_resolved_and_unaffected() {
		// Arrange: One actionable, one resolved, and one unaffected order ($this->order).
		$actionable_order = WC_Helper_Order::create_order();
		$this->order_service->set_charge_id_for_order( $actionable_order, 'ch_actionable' );
		$this->order_service->mark_payment_early_fraud_warning( $actionable_order, 'ch_actionable', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );

		$resolved_order = WC_Helper_Order::create_order();
		$this->order_service->mark_payment_early_fraud_warning( $resolved_order, 'ch_resolved', 'issfr_2', false, 'made_with_stolen_card', 1719800000 );

		// Act: Fetch the orders with an actionable warning.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);

		// Assert: Only the actionable order is returned, with the number merchants see.
		$this->assertSame(
			[
				[
					'order_id'     => $actionable_order->get_id(),
					'order_number' => $actionable_order->get_order_number(),
					'charge_id'    => 'ch_actionable',
					'created'      => 1719800000,
				],
			],
			$result
		);
	}

	/**
	 * Tests that the payload uses the display order number, not the post ID.
	 */
	public function test_get_actionable_early_fraud_warning_orders_includes_display_order_number() {
		// Arrange: An actionable warning on an order whose number is customized.
		$order = WC_Helper_Order::create_order();
		$this->order_service->set_charge_id_for_order( $order, 'ch_numbered' );
		$this->order_service->mark_payment_early_fraud_warning( $order, 'ch_numbered', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );
		$order_number_filter = function ( $order_number, $filtered_order ) use ( $order ) {
			return $filtered_order->get_id() === $order->get_id() ? 'INV-42' : $order_number;
		};
		add_filter( 'woocommerce_order_number', $order_number_filter, 10, 2 );

		// Act.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);

		remove_filter( 'woocommerce_order_number', $order_number_filter );

		// Assert: The customized number is what the Overview task will show.
		$this->assertSame( 'INV-42', $result[0]['order_number'] );
	}

	/**
	 * Tests that the warning query inspects at most $limit warnings, newest first.
	 */
	public function test_get_actionable_early_fraud_warning_orders_respects_limit() {
		// Arrange: Two actionable orders; the older order carries the newer warning.
		$older_order = WC_Helper_Order::create_order();
		$older_order->set_date_created( '2026-07-01 00:00:00' );
		$older_order->save();
		$this->order_service->set_charge_id_for_order( $older_order, 'ch_older' );
		$this->order_service->mark_payment_early_fraud_warning( $older_order, 'ch_older', 'issfr_1', true, 'made_with_stolen_card', 1719900000 );

		$newer_order = WC_Helper_Order::create_order();
		$newer_order->set_date_created( '2026-07-15 00:00:00' );
		$newer_order->save();
		$this->order_service->set_charge_id_for_order( $newer_order, 'ch_newer' );
		$this->order_service->mark_payment_early_fraud_warning( $newer_order, 'ch_newer', 'issfr_2', true, 'made_with_stolen_card', 1719800000 );

		$all_warnings = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);
		$this->assertSame( [ 'ch_older', 'ch_newer' ], array_column( $all_warnings, 'charge_id' ) );

		// Act: Fetch with a limit of one.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders( 1 );
			}
		);

		// Assert: Only the newest warning is inspected, even though its order is older.
		$this->assertSame(
			[
				[
					'order_id'     => $older_order->get_id(),
					'order_number' => $older_order->get_order_number(),
					'charge_id'    => 'ch_older',
					'created'      => 1719900000,
				],
			],
			$result
		);
	}

	/**
	 * The query window is bounded, and the warning meta is never removed once written,
	 * so resolved warnings would otherwise hold window slots forever and hide older
	 * still-actionable ones. A limit of one makes that crowding-out exact.
	 */
	public function test_resolved_warnings_do_not_consume_the_query_window() {
		// Arrange: An older actionable warning, and a newer resolved one.
		$actionable_order = WC_Helper_Order::create_order();
		$actionable_order->set_date_created( '2026-07-01 00:00:00' );
		$actionable_order->save();
		$this->order_service->set_charge_id_for_order( $actionable_order, 'ch_actionable' );
		$this->order_service->mark_payment_early_fraud_warning( $actionable_order, 'ch_actionable', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );

		$resolved_order = WC_Helper_Order::create_order();
		$resolved_order->set_date_created( '2026-07-15 00:00:00' );
		$resolved_order->save();
		$this->order_service->mark_payment_early_fraud_warning( $resolved_order, 'ch_resolved', 'issfr_2', false, 'made_with_stolen_card', 1719900000 );

		// Act: Inspect a single order.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders( 1 );
			}
		);

		// Assert: The newer resolved order did not squeeze out the actionable one.
		$this->assertSame( [ $actionable_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	/**
	 * Resolving a warning must free its slot in the bounded window, not just stop it
	 * being reported. A warning that was actionable and later resolved is the common
	 * case, so the index has to be removed as well as written.
	 */
	public function test_resolving_a_warning_frees_its_slot_in_the_query_window() {
		// Arrange: An older actionable warning, and a newer one that is later resolved.
		$actionable_order = WC_Helper_Order::create_order();
		$actionable_order->set_date_created( '2026-07-01 00:00:00' );
		$actionable_order->save();
		$this->order_service->set_charge_id_for_order( $actionable_order, 'ch_actionable' );
		$this->order_service->mark_payment_early_fraud_warning( $actionable_order, 'ch_actionable', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );

		$later_resolved_order = WC_Helper_Order::create_order();
		$later_resolved_order->set_date_created( '2026-07-15 00:00:00' );
		$later_resolved_order->save();
		$this->order_service->mark_payment_early_fraud_warning( $later_resolved_order, 'ch_resolved', 'issfr_2', true, 'made_with_stolen_card', 1719900000 );

		// Act: Resolve the newer warning, then inspect a single order.
		$this->order_service->mark_payment_early_fraud_warning( $later_resolved_order, 'ch_resolved', 'issfr_2', false, 'made_with_stolen_card', 1719900000 );
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders( 1 );
			}
		);

		// Assert: The slot went back to the still-actionable order.
		$this->assertSame( [ $actionable_order->get_id() ], array_column( $result, 'order_id' ) );
	}

	/**
	 * Tests that warnings stored against the other mode's orders are ignored.
	 */
	public function test_get_actionable_early_fraud_warning_orders_excludes_test_mode_orders_when_live() {
		// Arrange: A live order (no mode meta, as orders predating it are live) and a test-mode order.
		$live_order = WC_Helper_Order::create_order();
		$this->order_service->set_charge_id_for_order( $live_order, 'ch_live' );
		$this->order_service->mark_payment_early_fraud_warning( $live_order, 'ch_live', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );

		$test_order = WC_Helper_Order::create_order();
		$test_order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, 'test' );
		$test_order->save();
		$this->order_service->set_charge_id_for_order( $test_order, 'ch_test' );
		$this->order_service->mark_payment_early_fraud_warning( $test_order, 'ch_test', 'issfr_2', true, 'made_with_stolen_card', 1719900000 );

		// Act: Fetch the warnings while the gateway is live.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);

		// Assert: The test-mode order is left out.
		$this->assertSame( [ 'ch_live' ], array_column( $result, 'charge_id' ) );
	}

	/**
	 * Tests that test mode surfaces the test order rather than the live one.
	 */
	public function test_get_actionable_early_fraud_warning_orders_excludes_live_orders_when_in_test_mode() {
		// Arrange: A live order (no mode meta) and a test-mode order.
		$live_order = WC_Helper_Order::create_order();
		$this->order_service->set_charge_id_for_order( $live_order, 'ch_live' );
		$this->order_service->mark_payment_early_fraud_warning( $live_order, 'ch_live', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );

		$test_order = WC_Helper_Order::create_order();
		$test_order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, 'test' );
		$test_order->save();
		$this->order_service->set_charge_id_for_order( $test_order, 'ch_test' );
		$this->order_service->mark_payment_early_fraud_warning( $test_order, 'ch_test', 'issfr_2', true, 'made_with_stolen_card', 1719900000 );

		// Act: Fetch the warnings while the gateway is in test mode.
		$result = $this->with_payments_mode(
			true,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);

		// Assert: Only the test-mode order surfaces.
		$this->assertSame( [ 'ch_test' ], array_column( $result, 'charge_id' ) );
	}

	/**
	 * Tests that refunding the order resolves the warning without waiting for the webhook.
	 */
	public function test_get_actionable_early_fraud_warning_orders_excludes_fully_refunded_orders() {
		// Arrange: An actionable warning on an order the merchant has since refunded in full.
		$refunded_order = WC_Helper_Order::create_order();
		$this->order_service->set_charge_id_for_order( $refunded_order, 'ch_refunded' );
		$this->order_service->mark_payment_early_fraud_warning( $refunded_order, 'ch_refunded', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );
		wc_create_refund(
			[
				'amount'   => $refunded_order->get_total(),
				'order_id' => $refunded_order->get_id(),
			]
		);

		// Act.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);

		// Assert: The refund resolves the warning.
		$this->assertSame( [], $result );
	}

	/**
	 * Tests that a partial refund leaves the warning actionable.
	 */
	public function test_get_actionable_early_fraud_warning_orders_keeps_partially_refunded_orders() {
		// Arrange: An actionable warning on an order refunded for less than its total.
		$order = WC_Helper_Order::create_order();
		$this->order_service->set_charge_id_for_order( $order, 'ch_partial' );
		$this->order_service->mark_payment_early_fraud_warning( $order, 'ch_partial', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );
		wc_create_refund(
			[
				'amount'   => $order->get_total() / 2,
				'order_id' => $order->get_id(),
			]
		);

		// Act.
		$result = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);

		// Assert: A partial refund does not clear the dispute risk.
		$this->assertSame( [ 'ch_partial' ], array_column( $result, 'charge_id' ) );
	}

	/**
	 * Runs a callback with WooPayments forced into the given mode, restoring it afterwards.
	 *
	 * @param bool     $test_mode Whether to run the callback in test mode.
	 * @param callable $callback  The callback to run.
	 *
	 * @return mixed The callback's return value.
	 */
	private function with_payments_mode( bool $test_mode, callable $callback ) {
		$was_test_mode = WC_Payments::mode()->is_test();

		$test_mode ? WC_Payments::mode()->test() : WC_Payments::mode()->live();

		try {
			return $callback();
		} finally {
			$was_test_mode ? WC_Payments::mode()->test() : WC_Payments::mode()->live();
		}
	}

	/**
	 * Tests if the order was completed successfully.
	 */
	public function test_mark_terminal_payment_completed() {
		// Arrange: Create the intent and set the order status.
		$intent       = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::SUCCEEDED ] );
		$order_status = Order_Status::COMPLETED;

		// Act: Attempt to mark the payment/order complete.
		$this->order_service->mark_terminal_payment_completed( $this->order, $intent->get_id(), $intent->get_status() );

		// Assert: Check to make sure the intent_status meta was set.
		$this->assertEquals( $intent->get_status(), $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: Check the proper fraud meta box was set.
		$this->assertEquals( Fraud_Meta_Box_Type::TERMINAL_PAYMENT, $this->order_service->get_fraud_meta_box_type_for_order( $this->order ) );

		// Assert: Check that the order status was updated to completed status.
		$this->assertTrue( $this->order->has_status( [ $order_status ] ) );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertStringContainsString( 'Pending payment to Completed', $notes[0]->content );

		// Assert: Check that the order was unlocked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	/**
	 * Tests if the order status is set to processing by a filter
	 */
	public function test_mark_terminal_payment_order_completed_status() {
		// Create the intent.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::SUCCEEDED ] );

		// Filter the order status to processing.
		add_filter(
			'wcpay_terminal_payment_completed_order_status',
			function () {
				return Order_Status::PROCESSING;
			}
		);

		// Attempt to mark the payment/order processing.
		$this->order_service->mark_terminal_payment_completed( $this->order, $intent->get_id(), $intent->get_status() );

		// Assert: Check that the order status was updated to processing status.
		$this->assertTrue( $this->order->has_status( [ Order_Status::PROCESSING ] ) );

		remove_all_filters( 'wcpay_terminal_payment_completed_order_status' );
	}

	public function test_mark_terminal_payment_failed_triggers_status_transition_on_first_failure() {
		// Arrange: Create the intent and ensure order is in pending status.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$this->order->set_status( Order_Status::PENDING );
		$this->order->save();

		$action_count_before = did_action( 'woocommerce_order_status_pending_to_failed' );

		// Act: Mark the terminal payment as failed.
		$this->order_service->mark_terminal_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), 'ch_test123', 'Card declined' );

		// Assert: WC core fires the status transition hook (pending → failed), which
		// triggers notifications via WC_Emails when the email system is initialized.
		$this->assertGreaterThan( $action_count_before, did_action( 'woocommerce_order_status_pending_to_failed' ), 'Status transition hook should fire on first failure.' );
	}

	public function test_mark_terminal_payment_failed_fires_notification_manually_on_repeated_failure() {
		// Arrange: Create the intent and set order to already failed.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$this->order->set_status( Order_Status::FAILED );
		$this->order->save();

		$action_count_before = did_action( 'woocommerce_order_status_failed_notification' );

		// Act: Mark the terminal payment as failed again.
		$this->order_service->mark_terminal_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), 'ch_test456', 'Card declined' );

		// Assert: WC core won't fire hooks (status didn't change), so our code manually triggers the notification.
		$this->assertGreaterThan( $action_count_before, did_action( 'woocommerce_order_status_failed_notification' ), 'Notification should fire manually when order was already failed.' );
	}

	/**
	 * A card reader payment failure that arrives after the order was cancelled leaves the order alone
	 * and sends no failed-order notification.
	 */
	public function test_mark_terminal_payment_failed_leaves_cancelled_order_unchanged() {
		// Arrange: Cancel the order.
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::REQUIRES_PAYMENT_METHOD ] );
		$this->order->set_status( Order_Status::CANCELLED );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::CANCELED );
		$notes_before                = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$failed_actions_before       = did_action( 'woocommerce_order_status_failed' );
		$failed_notifications_before = did_action( 'woocommerce_order_status_failed_notification' );

		// Act: Deliver the card reader payment failure.
		$this->order_service->mark_terminal_payment_failed( $this->order, $intent->get_id(), $intent->get_status(), 'ch_test123', 'Card declined' );

		// Assert: The status did not change and no failed-order transition or notification fired.
		$this->assertSame( 'cancelled', wc_get_order( $this->order->get_id() )->get_status() );
		$this->assertSame( $failed_actions_before, did_action( 'woocommerce_order_status_failed' ) );
		$this->assertSame( $failed_notifications_before, did_action( 'woocommerce_order_status_failed_notification' ) );

		// Assert: One note says why the status was left alone, with the failure reason.
		$notes = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( count( $notes_before ) + 1, $notes );
		$this->assertStringContainsString( 'arrived after this order was cancelled or refunded, so the order status was not changed', $notes[0]->content );
		$this->assertStringContainsString( 'Card declined', $notes[0]->content );

		// Assert: The intent status already stored on the order is kept.
		$this->assertSame( 'canceled', $this->order_service->get_intention_status_for_order( $this->order ) );

		// Assert: The order is not left locked.
		$this->assertFalse( get_transient( 'wcpay_processing_intent_' . $this->order->get_id() ) );
	}

	public function test_order_note_exists() {
		$missing = 'check_string';
		$first   = 'first check_string';
		$middle  = 'middle check_string';
		$last    = 'last check_string';

		$this->assertFalse( $this->order_service->order_note_exists( $this->order, $missing ) );

		foreach ( [ $first, $middle, $last ] as $note ) {
			$this->order->add_order_note( $note );
		}

		$this->assertTrue( $this->order_service->order_note_exists( $this->order, $first ) );
		$this->assertTrue( $this->order_service->order_note_exists( $this->order, $middle ) );
		$this->assertTrue( $this->order_service->order_note_exists( $this->order, $last ) );
		$this->assertFalse( $this->order_service->order_note_exists( $this->order, $missing ) );
	}

	/**
	 * Checks that callers holding the object and later requests see the same metadata.
	 *
	 * @param WC_Abstract_Order $order    The order or refund supplied to the writer.
	 * @param string            $key      The historical key.
	 * @param string            $expected The expected metadata.
	 */
	private function assert_order_meta_is_saved( WC_Abstract_Order $order, string $key, string $expected ): void {
		$this->assertSame( $expected, $order->get_meta( $key, true ) );
		$this->assertSame( $expected, $this->get_stored_meta( $order->get_id(), $key ) );
	}

	public function test_set_intent_id_for_order() {
		$intent_id = 'pi_mock_123';
		$this->order_service->set_intent_id_for_order( $this->order, $intent_id );
		$this->assert_order_meta_is_saved( $this->order, '_intent_id', 'pi_mock_123' );
		$this->assertSame( 1, did_action( 'wcpay_order_intent_id_updated' ) );
		$this->assertSame( 0, did_action( 'wcpay_order_payment_method_id_updated' ) );
	}

	/**
	 * Another request can change the order's intent while this one holds the order. That write happens in
	 * another PHP process, so nothing clears this one's caches: with HPOS and its data caching on, even a forced
	 * read of the order's meta answers from the cache. The stored value is read from the table instead.
	 *
	 * @dataProvider provider_order_storage
	 *
	 * @param bool $hpos_with_data_caching Whether to use HPOS and enable data caching where available.
	 */
	public function test_get_stored_intent_id_reads_what_another_request_wrote( bool $hpos_with_data_caching ) {
		$this->use_order_storage_for_race( $hpos_with_data_caching );
		$order = new WC_Order();
		$order->update_meta_data( '_intent_id', self::PAYMENT_DETAILS_INTENT_ID );
		$order->save();
		$order = wc_get_order( $order->get_id() );
		$order->read_meta_data();

		$this->write_intent_id_in_another_request( $order->get_id(), self::LATE_PAYMENT_INTENT_ID );

		$this->assertSame( 'pi_test_payment_details', $order->get_meta( '_intent_id' ) );
		$this->assertSame( 'pi_test_late_payment', $this->order_service->get_stored_intent_id( $order ) );
	}

	/**
	 * An order that names no payment, and one that never did.
	 *
	 * @dataProvider provider_order_storage
	 *
	 * @param bool $hpos_with_data_caching Whether to use HPOS and enable data caching where available.
	 */
	public function test_get_stored_intent_id_is_empty_for_an_order_naming_no_payment( bool $hpos_with_data_caching ) {
		$this->use_order_storage_for_race( $hpos_with_data_caching );
		$order_that_never_named_one = WC_Helper_Order::create_order();
		$order_emptied_by_a_retry   = WC_Helper_Order::create_order();
		$order_emptied_by_a_retry->update_meta_data( '_intent_id', self::PAYMENT_DETAILS_INTENT_ID );
		$order_emptied_by_a_retry->save();
		$this->write_intent_id_in_another_request( $order_emptied_by_a_retry->get_id(), '' );

		$this->assertSame( '', $this->order_service->get_stored_intent_id( $order_that_never_named_one ) );
		$this->assertSame( '', $this->order_service->get_stored_intent_id( $order_emptied_by_a_retry ) );
	}

	/**
	 * Selects the backend before the order is created.
	 *
	 * @param bool $hpos Whether to use HPOS.
	 */
	private function use_order_storage_for_race( bool $hpos ): void {
		$this->set_order_storage( $hpos );
		if ( $hpos && $this->supports_hpos_data_caching() ) {
			$this->store_orders_in_hpos_with_data_caching();
			$this->assertTrue( wc_get_container()->get( CustomOrdersTableController::class )->hpos_data_caching_is_enabled() );
		}
	}

	/**
	 * Whether WooCommerce can exercise HPOS data caching.
	 */
	private function supports_hpos_data_caching(): bool {
		return defined( CustomOrdersTableController::class . '::HPOS_DATASTORE_CACHING_ENABLED_OPTION' );
	}

	/**
	 * Where orders are stored.
	 *
	 * @return array
	 */
	public function provider_order_storage(): array {
		$hpos = $this->supports_hpos_data_caching() ? 'HPOS with data caching on' : 'HPOS';

		return [
			'the posts table' => [ false ],
			$hpos             => [ true ],
		];
	}

	public function test_get_intent_id_for_order() {
		$intent_id = 'pi_mock';
		$this->order->update_meta_data( '_intent_id', $intent_id );
		$this->order->save_meta_data();
		$intent_id_from_service = $this->order_service->get_intent_id_for_order( $this->order->get_id() );
		$this->assertEquals( $intent_id_from_service, $intent_id );
	}

	public function test_get_payment_method_id() {
		$payment_method_id = 'pm_mock_123';
		$this->order->update_meta_data( '_payment_method_id', $payment_method_id );
		$this->order->save_meta_data();
		$payment_method_from_service = $this->order_service->get_payment_method_id_for_order( $this->order->get_id() );
		$this->assertEquals( $payment_method_from_service, $payment_method_id );
	}

	public function test_set_charge_id() {
		$charge_id = 'ch_mock';
		$this->order_service->set_charge_id_for_order( $this->order, $charge_id );
		$this->assert_order_meta_is_saved( $this->order, '_charge_id', 'ch_mock' );
	}

	public function test_get_charge_id() {
		$charge_id = 'ch_mock';
		$this->order->update_meta_data( '_charge_id', $charge_id );
		$this->order->save_meta_data();
		$charge_id_from_service = $this->order_service->get_charge_id_for_order( $this->order->get_id() );
		$this->assertEquals( $charge_id_from_service, $charge_id );
	}

	public function test_set_intention_status() {
		$intention_status = 'mock_status';
		$this->order_service->set_intention_status_for_order( $this->order, $intention_status );
		$this->assert_order_meta_is_saved( $this->order, '_intention_status', 'mock_status' );
	}

	public function test_get_intention_status() {
		$intention_status = 'succeeded';
		$this->order->update_meta_data( '_intention_status', $intention_status );
		$this->order->save_meta_data();
		$intention_status_from_service = $this->order_service->get_intention_status_for_order( $this->order->get_id() );
		$this->assertEquals( $intention_status_from_service, $intention_status );
	}

	public function test_set_customer_id() {
		$customer_id = 'cus_123';
		$this->order_service->set_customer_id_for_order( $this->order, $customer_id );
		$this->assert_order_meta_is_saved( $this->order, '_stripe_customer_id', 'cus_123' );
	}

	/**
	 * The WC Tracker reads WooCommerce's payment mode, which takes `test` or `live`, so `prod` is mapped. An order
	 * without a WooPayments mode gets none, and the Tracker counts it as live.
	 *
	 * @dataProvider provider_set_payment_mode_for_order
	 *
	 * @param string $wcpay_mode    The order's `_wcpay_mode`.
	 * @param string $expected_mode The payment mode WooCommerce stores.
	 */
	public function test_set_payment_mode_for_order( string $wcpay_mode, string $expected_mode ) {
		$this->skip_without_payment_mode();
		$this->order->update_meta_data( '_wcpay_mode', $wcpay_mode );

		$this->order_service->set_payment_mode_for_order( $this->order );
		$this->order->save();

		$this->assertSame( $expected_mode, wc_get_order( $this->order->get_id() )->get_payment_mode() );
	}

	public function provider_set_payment_mode_for_order(): array {
		return [
			'test' => [ Order_Mode::TEST, 'test' ],
			'live' => [ Order_Mode::PRODUCTION, 'live' ],
			'none' => [ '', '' ],
		];
	}

	public function test_get_customer_id() {
		$customer_id = 'cus_mock';
		$this->order->update_meta_data( '_stripe_customer_id', $customer_id );
		$this->order->save_meta_data();
		$customer_id_from_service = $this->order_service->get_customer_id_for_order( $this->order->get_id() );
		$this->assertEquals( $customer_id_from_service, $customer_id );
	}

	public function test_set_wcpay_intent_currency() {
		$wcpay_intent_currency = 'mock_curr';
		$this->order_service->set_wcpay_intent_currency_for_order( $this->order, $wcpay_intent_currency );
		$this->assert_order_meta_is_saved( $this->order, '_wcpay_intent_currency', 'mock_curr' );
	}

	public function test_get_wcpay_intent_currency() {
		$wcpay_intent_currency = 'EUR';
		$this->order->update_meta_data( '_wcpay_intent_currency', $wcpay_intent_currency );
		$this->order->save_meta_data();
		$wcpay_intent_currency_from_service = $this->order_service->get_wcpay_intent_currency_for_order( $this->order->get_id() );
		$this->assertEquals( $wcpay_intent_currency_from_service, $wcpay_intent_currency );
	}

	public function test_set_wcpay_refund_id() {
		$refund = new WC_Order_Refund();
		$refund->set_parent_id( $this->order->get_id() );
		$refund->save();

		$this->order_service->set_wcpay_refund_id_for_refund( $refund, 'ri_mock' );

		$this->assert_order_meta_is_saved( $refund, '_wcpay_refund_id', 'ri_mock' );
	}

	public function test_set_wcpay_refund_transaction_id_for_order() {
		$wcpay_refund_transaction_id = 'txn_mock';
		$refund                      = wc_create_refund(
			[
				'amount'   => $this->order->get_total(),
				'order_id' => $this->order->get_id(),
			]
		);
		$this->order_service->set_wcpay_refund_transaction_id_for_order( $refund, $wcpay_refund_transaction_id );
		$this->assertSame( 'txn_mock', $this->get_stored_meta( $refund->get_id(), '_wcpay_refund_transaction_id' ) );
		$this->assertSame( 'txn_mock', wc_get_order( $refund->get_id() )->get_meta( '_wcpay_refund_transaction_id', true ) );
	}

	public function test_get_wcpay_refund_id() {
		$wcpay_refund_id = 'ri_1234';
		$this->order->update_meta_data( '_wcpay_refund_id', $wcpay_refund_id );
		$this->order->save_meta_data();
		$wcpay_refund_id_from_service = $this->order_service->get_wcpay_refund_id_for_order( $this->order->get_id() );
		$this->assertEquals( $wcpay_refund_id_from_service, $wcpay_refund_id );
	}

	public function test_set_wcpay_refund_status() {
		$wcpay_refund_status = 'failed';
		$this->order_service->set_wcpay_refund_status_for_order( $this->order, $wcpay_refund_status );
		$this->assert_order_meta_is_saved( $this->order, '_wcpay_refund_status', 'failed' );
	}

	public function test_get_wcpay_refund_status() {
		$wcpay_refund_status = 'mock_status';
		$this->order->update_meta_data( '_wcpay_refund_status', $wcpay_refund_status );
		$this->order->save_meta_data();
		$wcpay_refund_status_from_service = $this->order_service->get_wcpay_refund_status_for_order( $this->order->get_id() );
		$this->assertEquals( $wcpay_refund_status_from_service, $wcpay_refund_status );
	}

	public function test_set_fraud_outcome_status() {
		$fraud_outcome_status = Rule::FRAUD_OUTCOME_ALLOW;
		$this->order_service->set_fraud_outcome_status_for_order( $this->order, $fraud_outcome_status );
		$this->assert_order_meta_is_saved( $this->order, '_wcpay_fraud_outcome_status', 'allow' );
	}

	public function test_get_fraud_outcome_status() {
		$fraud_outcome_status = Rule::FRAUD_OUTCOME_ALLOW;
		$this->order->update_meta_data( '_wcpay_fraud_outcome_status', $fraud_outcome_status );
		$this->order->save_meta_data();
		$fraud_outcome_status_from_service = $this->order_service->get_fraud_outcome_status_for_order( $this->order->get_id() );
		$this->assertEquals( $fraud_outcome_status_from_service, $fraud_outcome_status );
	}

	public function test_set_fraud_meta_box_type_status() {
		$fraud_meta_box_type = Fraud_Meta_Box_Type::ALLOW;
		$this->order_service->set_fraud_meta_box_type_for_order( $this->order, $fraud_meta_box_type );
		$this->assert_order_meta_is_saved( $this->order, '_wcpay_fraud_meta_box_type', 'allow' );
	}

	public function test_get_fraud_meta_box_type() {
		$fraud_meta_box_type = Fraud_Meta_Box_Type::ALLOW;
		$this->order->update_meta_data( '_wcpay_fraud_meta_box_type', $fraud_meta_box_type );
		$this->order->save_meta_data();
		$fraud_meta_box_type_from_service = $this->order_service->get_fraud_meta_box_type_for_order( $this->order->get_id() );
		$this->assertEquals( $fraud_meta_box_type_from_service, $fraud_meta_box_type );
	}

	public function test_set_early_fraud_warning_for_order() {
		$early_fraud_warning = [
			'efw_id'         => 'issfr_123',
			'efw_actionable' => true,
			'efw_type'       => 'made_with_stolen_card',
			'created'        => 1719800000,
		];
		$this->order_service->set_early_fraud_warning_for_order( $this->order, $early_fraud_warning );
		$this->assertSame( $early_fraud_warning, $this->order->get_meta( '_wcpay_early_fraud_warning', true ) );
		$stored_warning = $this->get_stored_meta( $this->order->get_id(), '_wcpay_early_fraud_warning' );
		$this->assertSame( $early_fraud_warning, maybe_unserialize( $stored_warning ) );
	}

	public function test_get_early_fraud_warning_for_order() {
		$early_fraud_warning = [
			'efw_id'         => 'issfr_123',
			'efw_actionable' => true,
			'efw_type'       => 'made_with_stolen_card',
			'created'        => 1719800000,
		];
		$this->order->update_meta_data( '_wcpay_early_fraud_warning', $early_fraud_warning );
		$this->order->save_meta_data();
		$early_fraud_warning_from_service = $this->order_service->get_early_fraud_warning_for_order( $this->order->get_id() );
		$this->assertSame( $early_fraud_warning_from_service, $early_fraud_warning );
	}

	public function test_get_early_fraud_warning_for_order_returns_null_when_not_set() {
		$this->assertNull( $this->order_service->get_early_fraud_warning_for_order( $this->order->get_id() ) );
	}

	/**
	 * Refunding a flagged order in full must drop the cached warning list, so the
	 * refunded-order guard in get_actionable_early_fraud_warning_orders() actually
	 * runs instead of being skipped by a warm cache.
	 */
	public function test_full_refund_of_flagged_order_clears_early_fraud_warning_caches() {
		// Arrange: A flagged order, and a warm cache holding it.
		$this->order_service->init_hooks();
		$this->order_service->set_charge_id_for_order( $this->order, 'ch_flagged' );
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_flagged', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );
		$this->warm_early_fraud_warning_caches();

		// Act: Refund the order in full.
		wc_create_refund(
			[
				'order_id' => $this->order->get_id(),
				'amount'   => $this->order->get_total(),
			]
		);

		// Assert: Both cached lists are gone.
		$this->assertFalse( get_option( 'wcpay_early_fraud_warning_orders_cache' ) );
		$this->assertFalse( get_option( 'wcpay_test_early_fraud_warning_orders_cache' ) );
	}

	/**
	 * A store can take many refunds that have nothing to do with a fraud warning.
	 * Those must not drop the cache, or every refund forces the bounded meta query
	 * to run again on the next Overview render.
	 */
	public function test_refund_of_unflagged_order_leaves_early_fraud_warning_caches() {
		// Arrange: A warm cache, and an order carrying no early fraud warning.
		$this->order_service->init_hooks();
		$this->warm_early_fraud_warning_caches();
		$unflagged_order = WC_Helper_Order::create_order();

		// Act: Refund the unflagged order in full.
		wc_create_refund(
			[
				'order_id' => $unflagged_order->get_id(),
				'amount'   => $unflagged_order->get_total(),
			]
		);

		// Assert: The cached lists survive.
		$this->assertNotFalse( get_option( 'wcpay_early_fraud_warning_orders_cache' ) );
		$this->assertNotFalse( get_option( 'wcpay_test_early_fraud_warning_orders_cache' ) );
	}

	/**
	 * The callback deliberately does not decide what counts as resolved: it drops the
	 * cache and lets get_actionable_early_fraud_warning_orders() apply the rule. Moving
	 * a "fully refunded" check into the callback would fail this test.
	 */
	public function test_partial_refund_of_flagged_order_clears_cache_but_keeps_it_actionable() {
		// Arrange: A flagged order and a warm cache.
		$this->order_service->init_hooks();
		$this->order_service->set_charge_id_for_order( $this->order, 'ch_flagged' );
		$this->order_service->mark_payment_early_fraud_warning( $this->order, 'ch_flagged', 'issfr_1', true, 'made_with_stolen_card', 1719800000 );
		$this->warm_early_fraud_warning_caches();

		// Act: Refund a fraction of the order.
		wc_create_refund(
			[
				'order_id' => $this->order->get_id(),
				'amount'   => 1,
			]
		);

		// Assert: The cache was dropped, and the rebuilt list still carries the order.
		$this->assertFalse( get_option( 'wcpay_early_fraud_warning_orders_cache' ) );
		$actionable = $this->with_payments_mode(
			false,
			function () {
				return $this->order_service->get_actionable_early_fraud_warning_orders();
			}
		);
		$this->assertSame( [ $this->order->get_id() ], array_column( $actionable, 'order_id' ) );
	}

	/**
	 * Seeds both early fraud warning cache keys with a non-empty list.
	 */
	private function warm_early_fraud_warning_caches() {
		foreach ( [ 'wcpay_early_fraud_warning_orders_cache', 'wcpay_test_early_fraud_warning_orders_cache' ] as $key ) {
			update_option(
				$key,
				[
					'data'    => [
						[
							'order_id'  => $this->order->get_id(),
							'charge_id' => 'ch_flagged',
							'created'   => 1719800000,
						],
					],
					'fetched' => time(),
					'errored' => false,
				]
			);
		}
	}

	public function test_set_payment_transaction_id_for_order() {
		$transaction_id = 'txn_mock';
		$this->order_service->set_payment_transaction_id_for_order( $this->order, $transaction_id );
		$this->assert_order_meta_is_saved( $this->order, '_wcpay_payment_transaction_id', 'txn_mock' );
	}

	public function test_attach_intent_info_to_order() {
		$intent_id = 'pi_mock';
		$intent    = WC_Helper_Intention::create_intention( [ 'id' => $intent_id ] );
		$this->order_service->attach_intent_info_to_order( $this->order, $intent );

		$this->assert_order_meta_is_saved( $this->order, '_intent_id', 'pi_mock' );
	}

	public function test_attach_intent_order_with_allow_update_on_success() {
		$intent = WC_Helper_Intention::create_intention(
			[
				'id'     => 'pi_mock',
				'status' => Intent_Status::SUCCEEDED,
			]
		);
		$this->order_service->attach_intent_info_to_order( $this->order, $intent );

		$another_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => 'pi_mock_2',
				'status' => Intent_Status::CANCELED,
			]
		);
		$this->order_service->attach_intent_info_to_order( $this->order, $another_intent, true );

		$this->assertSame( 'pi_mock_2', $this->get_stored_meta( $this->order->get_id(), '_intent_id' ) );
		$this->assert_order_meta_is_saved( $this->order, '_intention_status', 'canceled' );
	}

	public function test_attach_intent_info_to_order_after_successful_payment() {
		$intent = WC_Helper_Intention::create_intention(
			[
				'id'     => 'pi_mock',
				'status' => Intent_Status::SUCCEEDED,
			]
		);
		$this->order_service->attach_intent_info_to_order( $this->order, $intent );

		$another_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => 'pi_mock_2',
				'status' => Intent_Status::CANCELED,
			]
		);
		$this->order_service->attach_intent_info_to_order( $this->order, $another_intent );

		$this->assertSame( 'pi_mock', $this->get_stored_meta( $this->order->get_id(), '_intent_id' ) );
		$this->assert_order_meta_is_saved( $this->order, '_intention_status', 'succeeded' );
	}

	/**
	 * A retry with no charge yet, such as a card waiting on 3DS, isn't the payment the stored details describe.
	 */
	public function test_attach_intent_without_charge_from_a_new_attempt_removes_earlier_payment_method_details() {
		$this->attach_link_attempt();
		$this->assertNotNull( $this->order_service->get_payment_method_details( wc_get_order( $this->order->get_id() ) ) );
		$card_retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => self::CARD_RETRY_INTENT_ID,
				'status' => Intent_Status::REQUIRES_ACTION,
			],
			false
		);

		$this->order_service->attach_intent_info_to_order( $this->order, $card_retry_intent );

		$order = wc_get_order( $this->order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details_charge_id' ) );
	}

	public function test_attach_intent_without_charge_removes_payment_method_details_when_no_intent_is_stored() {
		$this->order_service->store_payment_method_details( $this->order, self::LINK_PAYMENT_METHOD_DETAILS );
		$card_retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => self::CARD_RETRY_INTENT_ID,
				'status' => Intent_Status::REQUIRES_ACTION,
			],
			false
		);

		$this->order_service->attach_intent_info_to_order( $this->order, $card_retry_intent );

		$this->assertSame( '', wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_payment_method_details' ) );
	}

	public function test_attach_new_intent_with_charge_replaces_earlier_payment_method_details() {
		$this->attach_link_attempt();
		$card_retry_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => self::CARD_RETRY_INTENT_ID,
				'charge' => [ 'payment_method_details' => [ 'type' => 'card' ] ],
			]
		);

		$this->order_service->attach_intent_info_to_order( $this->order, $card_retry_intent );

		$this->assertSame(
			[ 'type' => 'card' ],
			$this->order_service->get_payment_method_details( wc_get_order( $this->order->get_id() ) )
		);
	}

	public function test_attach_same_intent_without_charge_keeps_its_payment_method_details() {
		$this->attach_link_attempt();
		$link_intent_without_charge = WC_Helper_Intention::create_intention(
			[
				'id'     => self::LINK_ATTEMPT_INTENT_ID,
				'status' => Intent_Status::REQUIRES_CAPTURE,
			],
			false
		);

		$this->order_service->attach_intent_info_to_order( $this->order, $link_intent_without_charge );

		$this->assertSame(
			[
				'type' => 'link',
				'link' => [ 'country' => 'US' ],
			],
			$this->order_service->get_payment_method_details( wc_get_order( $this->order->get_id() ) )
		);
	}

	public function test_attach_intent_with_charge_pairs_its_payment_method_details_with_the_charge() {
		$this->attach_link_attempt();

		$order = wc_get_order( $this->order->get_id() );
		$this->assertSame( 'ch_mock', $order->get_meta( '_wcpay_payment_method_details_charge_id' ) );
		$this->assertSame(
			[
				'type' => 'link',
				'link' => [ 'country' => 'US' ],
			],
			$this->order_service->get_payment_method_details_for_current_charge( $order )
		);
	}

	/**
	 * Details stored without their charge, such as by a payment method lookup, must not read as the current charge's.
	 */
	public function test_store_payment_method_details_unpairs_them_from_the_earlier_charge() {
		$this->attach_link_attempt();

		$this->order_service->store_payment_method_details( $this->order, [ 'type' => 'card' ] );

		$order = wc_get_order( $this->order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpay_payment_method_details_charge_id' ) );
		$this->assertNull( $this->order_service->get_payment_method_details_for_current_charge( $order ) );
	}

	/**
	 * Attaches an authorized Link payment to the order, as the attempt before a retry.
	 */
	private function attach_link_attempt(): void {
		$link_intent = WC_Helper_Intention::create_intention(
			[
				'id'     => self::LINK_ATTEMPT_INTENT_ID,
				'status' => Intent_Status::REQUIRES_CAPTURE,
				'charge' => [ 'payment_method_details' => self::LINK_PAYMENT_METHOD_DETAILS ],
			]
		);
		$this->order_service->attach_intent_info_to_order( $this->order, $link_intent );
	}

	/**
	 * Several methods use the private method get_order to get the order being worked on. If an order is not found
	 * then an exception is thrown. This test attempt to confirm that exception gets thrown.
	 */
	public function test_get_order_throws_exception() {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'The requested order was not found.' );
		$this->order_service->set_intent_id_for_order( 'fake_order', '' );
	}

	public function test_attach_transaction_fee_to_order() {
		$charge = new WC_Payments_API_Charge( 'ch_mock', 1500, new DateTime(), null, null, null, null, 113, [], [], 'usd' );
		$charge->set_captured( true );
		$this->order_service->attach_transaction_fee_to_order( $this->order, $charge );

		$this->assert_transaction_fee( 1.13 );
	}

	public function test_attach_transaction_fee_to_order_zero_fee() {
		$charge = new WC_Payments_API_Charge( 'ch_mock', 1500, new DateTime(), null, null, null, null, 0, [], [], 'eur' );
		$charge->set_captured( true );
		$this->order_service->attach_transaction_fee_to_order( $this->order, $charge );

		$this->assert_transaction_fee( 0.0 );
	}

	public function test_attach_transaction_fee_to_order_zero_decimal_fee() {
		$charge = new WC_Payments_API_Charge( 'ch_mock', 1500, new DateTime(), null, null, null, null, 30000, [], [], 'jpy' );
		$charge->set_captured( true );
		$this->order_service->attach_transaction_fee_to_order( $this->order, $charge );

		$this->assert_transaction_fee( 30000.0 );
	}

	/**
	 * Checks the fee on the caller's order and independently in storage.
	 *
	 * @param float $expected The fee in the currency's major units.
	 */
	private function assert_transaction_fee( float $expected ): void {
		$fee        = $this->order->get_meta( '_wcpay_transaction_fee', true );
		$stored_fee = $this->get_stored_meta( $this->order->get_id(), '_wcpay_transaction_fee' );

		$this->assertTrue( is_numeric( $fee ) );
		$this->assertTrue( is_numeric( $stored_fee ) );
		$this->assertSame( $expected, (float) $fee );
		$this->assertSame( $expected, (float) $stored_fee );
	}

	public function test_attach_transaction_fee_to_order_null_fee() {
		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order
			->expects( $this->never() )
			->method( 'update_meta_data' );
		$charge = new WC_Payments_API_Charge( 'ch_mock', 1500, new DateTime(), null, null, null, null, null, [], [], 'eur' );
		$charge->set_captured( true );
		$this->order_service->attach_transaction_fee_to_order( $mock_order, $charge );
	}

	public function test_attach_transaction_fee_to_order_uncaptured_charge() {
		$mock_order = $this->createMock( 'WC_Order' );
		$mock_order
			->expects( $this->never() )
			->method( 'update_meta_data' );

		$charge = new WC_Payments_API_Charge( 'ch_mock', 1500, new DateTime(), null, null, null, null, 113, [], [], 'usd' );
		$charge->set_captured( false );

		// Fee should not be set for uncaptured charges.
		$this->order_service->attach_transaction_fee_to_order( $mock_order, $charge );
	}

	public function test_attach_transaction_fee_to_order_saves_the_legacy_fee_currency() {
		$order  = WC_Helper_Order::create_order();
		$charge = new WC_Payments_API_Charge( 'ch_mock', 1500, new DateTime(), null, null, null, null, 113, [], [], 'eur' );
		$charge->set_captured( true );

		$this->order_service->attach_transaction_fee_to_order( $order, $charge );

		$this->assertSame( 'EUR', $order->get_meta( '_wcpay_transaction_fee_currency', true ) );
	}

	public function test_attach_transaction_fee_to_order_saves_the_fee_breakdown_currency() {
		$order  = WC_Helper_Order::create_order();
		$charge = new WC_Payments_API_Charge( 'ch_mock', 1700, new DateTime(), null, null, null, null, 119, [], [], 'eur' );
		$charge->set_captured( true );
		$charge->set_fee_breakdown_v1(
			[
				'totals' => [
					'fee' => [
						'amount'   => 130,
						'currency' => 'usd',
					],
					'net' => [
						'amount'   => 1725,
						'currency' => 'usd',
					],
				],
			]
		);

		$this->order_service->attach_transaction_fee_to_order( $order, $charge );

		$this->assertEquals( 1.30, $order->get_meta( '_wcpay_transaction_fee', true ) );
		$this->assertSame( 'USD', $order->get_meta( '_wcpay_transaction_fee_currency', true ) );
	}

	public function test_add_note_and_metadata_for_created_refund_successful_fully_refunded(): void {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$refunded_amount               = 50;
		$refund_id                     = 're_1J2a3B4c5D6e7F8g9H0';
		$refund_reason                 = 'Test refund';
		$refund_balance_transaction_id = 'txn_1J2a3B4c5D6e7F8g9H0';

		$wc_refund = $this->order_service->create_refund_for_order( $order, $refunded_amount, $refund_reason, $order->get_items() );

		$this->order_service->add_note_and_metadata_for_created_refund( $order, $wc_refund, $refund_id, $refund_balance_transaction_id );

		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertNotEmpty( $notes );

		$order_note = $notes[0]->content;
		$this->assertStringContainsString( $refunded_amount, $order_note, 'Order note does not contain expected refund amount' );
		$this->assertStringContainsString( $refund_id, $order_note, 'Order note does not contain expected refund id' );
		$this->assertStringContainsString( $refund_reason, $order_note, 'Order note does not contain expected refund reason' );
		$this->assertStringContainsString( 'was successfully processed', $order_note, 'Order note should indicate successful processing' );

		$this->assertSame( 'successful', $order->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_STATUS_META_KEY, true ) );
		$this->assert_order_meta_is_saved( $wc_refund, '_wcpay_refund_id', 're_1J2a3B4c5D6e7F8g9H0' );
		$this->assertSame( $refund_balance_transaction_id, $order->get_refunds()[0]->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_TRANSACTION_ID_META_KEY, true ) );

		$this->order_service->add_note_and_metadata_for_created_refund( $order, $wc_refund, $refund_id, $refund_balance_transaction_id );
		$this->assertEquals( $notes, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_add_note_and_metadata_for_created_refund_successful_partially_refunded(): void {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$refunded_amount               = 10;
		$refund_id                     = 're_1J2a3B4c5D6e7F8g9H0';
		$refund_reason                 = 'Test refund';
		$refund_balance_transaction_id = 'txn_1J2a3B4c5D6e7F8g9H0';
		$wc_refund                     = $this->order_service->create_refund_for_order( $order, $refunded_amount, $refund_reason, $order->get_items() );

		$this->order_service->add_note_and_metadata_for_created_refund( $order, $wc_refund, $refund_id, $refund_balance_transaction_id );

		$this->assertSame( Order_Status::PENDING, $order->get_status() );

		$order_note = wc_get_order_notes( [ 'order_id' => $order->get_id() ] )[0]->content;
		$this->assertStringContainsString( $refunded_amount, $order_note, 'Order note does not contain expected refund amount' );
		$this->assertStringContainsString( $refund_id, $order_note, 'Order note does not contain expected refund id' );
		$this->assertStringContainsString( $refund_reason, $order_note, 'Order note does not contain expected refund reason' );
		$this->assertStringContainsString( 'was successfully processed', $order_note, 'Order note should indicate successful processing' );

		$this->assertSame( 'successful', $order->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_STATUS_META_KEY, true ) );
		$this->assertSame( $refund_id, $wc_refund->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_ID_META_KEY, true ) );
		$this->assertSame( $refund_balance_transaction_id, $order->get_refunds()[0]->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_TRANSACTION_ID_META_KEY, true ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_add_note_and_metadata_for_created_refund_pending(): void {
		$order = WC_Helper_Order::create_order();
		$order->save();

		$refunded_amount               = 50;
		$refund_id                     = 're_1J2a3B4c5D6e7F8g9H0';
		$refund_reason                 = 'Test refund';
		$refund_balance_transaction_id = 'txn_1J2a3B4c5D6e7F8g9H0';

		$wc_refund = $this->order_service->create_refund_for_order( $order, $refunded_amount, $refund_reason, $order->get_items() );

		$this->order_service->add_note_and_metadata_for_created_refund( $order, $wc_refund, $refund_id, $refund_balance_transaction_id, true );

		$order_note = wc_get_order_notes( [ 'order_id' => $order->get_id() ] )[0]->content;
		$this->assertStringContainsString( $refunded_amount, $order_note, 'Order note does not contain expected refund amount' );
		$this->assertStringContainsString( $refund_id, $order_note, 'Order note does not contain expected refund id' );
		$this->assertStringContainsString( $refund_reason, $order_note, 'Order note does not contain expected refund reason' );
		$this->assertStringContainsString( 'is pending', $order_note, 'Order note should indicate pending status' );
		$this->assertStringContainsString( 'https://woocommerce.com/document/woopayments/managing-money/#pending-refunds', $order_note, 'Order note should contain link to pending refunds documentation' );

		$this->assertSame( Refund_Status::PENDING, $order->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_STATUS_META_KEY, true ) );
		$this->assertSame( $refund_id, $wc_refund->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_ID_META_KEY, true ) );
		$this->assertSame( $refund_balance_transaction_id, $order->get_refunds()[0]->get_meta( WC_Payments_Order_Service::WCPAY_REFUND_TRANSACTION_ID_META_KEY, true ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_process_captured_payment() {
		$order    = $this->order;
		$order_id = $order->get_id();
		$lock_key = 'wcpay_processing_intent_' . $order_id;
		$intent   = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::SUCCEEDED ] );

		$this->order_service->set_intent_id_for_order( $order, $intent->get_id() );
		$this->order_service->set_intention_status_for_order( $order, Intent_Status::REQUIRES_CAPTURE );
		$order->set_status( Order_Status::PROCESSING );
		$order->save();
		set_transient( $lock_key, $intent->get_id(), MINUTE_IN_SECONDS );

		$order = wc_get_order( $order_id );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'requires_capture', $this->order_service->get_intention_status_for_order( $order ) );
		$this->assertSame( 'pi_mock', get_transient( $lock_key ) );

		$this->order_service->process_captured_payment( $order, $intent );

		$order = wc_get_order( $order_id );
		$this->assertSame( 'succeeded', $this->order_service->get_intention_status_for_order( $order ) );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertFalse( get_transient( $lock_key ) );

		$notes = wc_get_order_notes( [ 'order_id' => $order_id ] );
		$this->assertStringContainsString( 'successfully captured</strong> using WooPayments', $notes[0]->content );
		$this->assertStringContainsString( '%2Fpayments%2Ftransactions%2Fdetails&id=pi_mock" target="_blank" rel="noopener noreferrer">pi_mock', $notes[0]->content );

		$this->order_service->update_order_status_from_intent( $order, $intent );
		$this->assertCount( count( $notes ), wc_get_order_notes( [ 'order_id' => $order_id ] ) );
	}

	/**
	 * Tests handling of failed refunds.
	 *
	 * @dataProvider provider_handle_failed_refund
	 */
	public function test_handle_failed_refund( ?float $refund_total, int $event_amount, string $status_before, string $status_after, string $note_amount ): void {
		$order    = $this->order;
		$order_id = $order->get_id();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->set_total( '50' );
		$order->set_status( Order_Status::PROCESSING );
		$order->save();

		$refund = null;
		if ( null !== $refund_total ) {
			$refund = $this->order_service->create_refund_for_order( $order, $refund_total, 'Test refund reason' );
			$refund = wc_get_order( $refund->get_id() );
			$this->assertSame( $order_id, $refund->get_parent_id() );
			$this->assertSame( $refund_total, (float) $refund->get_amount() );
		}

		$order = wc_get_order( $order_id );
		$this->assertSame( $status_before, $order->get_status() );
		$refund_id = $refund ? $refund->get_id() : null;

		$this->order_service->handle_failed_refund( $order, 're_123456789', $event_amount, 'usd', $refund );

		$order = wc_get_order( $order_id );
		$this->assertSame( $status_after, $order->get_status() );
		$this->assertSame( 'failed', $this->order_service->get_wcpay_refund_status_for_order( $order ) );
		$this->assertCount( 0, $order->get_refunds() );

		if ( null !== $refund_id ) {
			$this->assertFalse( wc_get_order( $refund_id ) );
		}

		$notes = array_values(
			array_filter(
				wc_get_order_notes( [ 'order_id' => $order_id ] ),
				static function ( $note ) {
					return false !== strpos( $note->content, 'unsuccessful' );
				}
			)
		);
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( $note_amount, html_entity_decode( wp_strip_all_tags( $notes[0]->content ) ) );
		$this->assertStringContainsString( 're_123456789', $notes[0]->content );
	}

	public function provider_handle_failed_refund(): array {
		return [
			// Both statuses are read back from stored orders, before and after the refund event.
			'Order not refunded - no status change'       => [ null, 1000, 'processing', 'processing', '$10.00' ],
			'Order fully refunded - status changes to failed' => [ 50.00, 5000, 'refunded', 'failed', '$50.00' ],
			'Order partially refunded - no status change' => [ 12.50, 1250, 'processing', 'processing', '$12.50' ],
		];
	}

	/**
	 * Tests that handle_failed_refund doesn't add duplicate notes.
	 */
	public function test_handle_failed_refund_no_duplicate_notes(): void {
		// Arrange: The refund failed before the order left pending.
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->save();

		$refund_id = 're_123456789';
		$amount    = 1000;
		$currency  = 'usd';

		$this->order_service->handle_failed_refund( $order, $refund_id, $amount, $currency );
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( 'unsuccessful', $notes[0]->content );
		$this->assertStringContainsString( '$10.00', html_entity_decode( wp_strip_all_tags( $notes[0]->content ) ) );
		$this->assertStringContainsString( 're_123456789', $notes[0]->content );

		$this->order_service->handle_failed_refund( $order, $refund_id, $amount, $currency );
		$this->assertEquals( $notes, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests that handle_failed_refund adds the correct note for cancelled refunds.
	 */
	public function test_handle_failed_refund_cancelled(): void {
		// Arrange: Create order and handle cancelled refund.
		$order = WC_Helper_Order::create_order();
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$order->save();

		$refund_id = 're_123456789';
		$amount    = 1000;
		$currency  = 'usd';

		// Act: Handle the cancelled refund.
		$this->order_service->handle_failed_refund( $order, $refund_id, $amount, $currency, null, true );

		// Assert: Check order note was added with cancelled status.
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertNotEmpty( $notes );
		$this->assertStringContainsString( 'cancelled', $notes[0]->content );
		$this->assertStringContainsString( 're_123456789', $notes[0]->content );
		$this->assertStringContainsString( '$10.00', html_entity_decode( wp_strip_all_tags( $notes[0]->content ) ) );

		// Assert: Check refund status was set to failed.
		$this->assertSame( Refund_Status::FAILED, $this->order_service->get_wcpay_refund_status_for_order( $order ) );

		$this->order_service->handle_failed_refund( $order, $refund_id, $amount, $currency, null, true );
		$this->assertEquals( $notes, wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests that handle_failed_refund updates order status to failed when fully refunded.
	 */
	public function test_handle_failed_refund_cancelled_updates_order_status(): void {
		// Arrange: Create order and set it to refunded status.
		$order = WC_Helper_Order::create_order();
		$order->set_status( Order_Status::REFUNDED );
		$order->save();

		$refund_id = 're_123456789';
		$amount    = 1000;
		$currency  = 'usd';

		// Act: Handle the cancelled refund.
		$this->order_service->handle_failed_refund( $order, $refund_id, $amount, $currency, null, true );

		// Assert: Order status was updated to failed.
		$this->assertTrue( $order->has_status( Order_Status::FAILED ) );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests the merchant's refund amount and next step when their balance is insufficient.
	 */
	public function test_handle_failed_refund_with_insufficient_funds() {
		$order = $this->order;
		$order->set_currency( Currency_Code::UNITED_STATES_DOLLAR );
		$this->assertSame( 'US', WC_Payments::get_account_service()->get_account_country() );

		$note_query        = [ 'order_id' => $order->get_id() ];
		$existing_note_ids = wp_list_pluck( wc_get_order_notes( $note_query ), 'id' );

		$this->order_service->handle_failed_refund( $order, 're_123456789', 1000, 'usd', null, false, Refund_Failure_Reason::INSUFFICIENT_FUNDS );

		$notes = array_values(
			array_filter(
				wc_get_order_notes( $note_query ),
				static function ( $note ) use ( $existing_note_ids ): bool {
					return ! in_array( $note->id, $existing_note_ids, true ) && false !== strpos( $note->content, 'insufficient funds' );
				}
			)
		);
		$this->assertCount( 1, $notes );
		$this->assertStringContainsString( '$10.00', html_entity_decode( wp_strip_all_tags( $notes[0]->content ) ) );
		$this->assertStringContainsString( 'Future Refunds or Disputes (FROD) balance', $notes[0]->content );
		$this->assertSame( 'failed', $this->order_service->get_wcpay_refund_status_for_order( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * Tests that mark_payment_dispute_closed handles dispute summary data correctly.
	 */
	public function test_mark_payment_dispute_closed_with_dispute_summary(): void {
		// Create a test order and set it to on-hold status (as dispute would).
		$order = WC_Helper_Order::create_order();
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$charge_id = 'ch_123';
		$status    = 'lost';

		// Test dispute summary data.
		$dispute_summary = [
			'disputed_amount' => 5000, // $50.00 in cents
			'currency'        => 'usd',
			'fee'             => 1500, // $15.00 in cents
			'network_cost'    => 500,  // $5.00 in cents
			'exchange_rate'   => 1,
		];

		// Act: Mark payment dispute closed with dispute summary.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status, $dispute_summary );

		// Assert: Check that the order status was left in on-hold status.
		$this->assertTrue( $order->has_status( [ Order_Status::ON_HOLD ] ) );

		// Assert: Check that a refund was created with the correct amount.
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertEquals( -50.00, $refunds[0]->get_total() );

		// Assert: Full dispute (disputed amount == order total) should include line items.
		$this->assertNotEmpty( $refunds[0]->get_items(), 'Full dispute refund should include line items.' );

		// Assert: Check that the notes were updated.
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertStringContainsString( 'Dispute has been closed with status lost', $notes[0]->content );

		// Clean up.
		WC_Helper_Order::delete_order( $order->get_id() );
	}

	public function test_mark_payment_dispute_closed_lost_refunds_each_line_with_tax(): void {
		[ $order, $rate_id, $item_ids ] = $this->create_taxed_order();

		$this->order_service->mark_payment_dispute_closed( $order, 'ch_123', 'lost' );

		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$refund = $refunds[0];
		$this->assertEquals( -60.5, $refund->get_total() );
		$this->assertEquals( -5.5, $refund->get_total_tax() );
		$this->assertEquals( -10.0, (float) $refund->get_shipping_total() );

		$this->assertSame( -2, $order->get_qty_refunded_for_item( $item_ids['product'] ) );
		$this->assertEquals( 40.0, $order->get_total_refunded_for_item( $item_ids['product'] ) );
		$this->assertEquals( 4.0, $order->get_tax_refunded_for_item( $item_ids['product'], $rate_id ) );
		$this->assertEquals( 10.0, $order->get_total_refunded_for_item( $item_ids['shipping'], 'shipping' ) );
		$this->assertEquals( 1.0, $order->get_tax_refunded_for_item( $item_ids['shipping'], $rate_id, 'shipping' ) );
		$this->assertEquals( 5.0, $order->get_total_refunded_for_item( $item_ids['fee'], 'fee' ) );
		$this->assertEquals( 0.5, $order->get_tax_refunded_for_item( $item_ids['fee'], $rate_id, 'fee' ) );
	}

	public function test_mark_payment_dispute_closed_lost_refunds_each_line_when_taxes_round_per_line(): void {
		// 10% of 4.95 is 0.495 on each line, which the order total rounds up to 0.50 per line.
		[ $order, $rate_id, $item_ids ] = $this->create_taxed_order( 4.95, 4.95 );

		$this->order_service->mark_payment_dispute_closed( $order, 'ch_123', 'lost' );

		$refund = $this->get_dispute_lost_refund( $order );
		$this->assertEquals( -16.4, $refund->get_total() );
		$this->assertEquals( -1.5, $refund->get_total_tax() );
		$this->assertSame( -2, $order->get_qty_refunded_for_item( $item_ids['product'] ) );
		$this->assertEquals( 0.5, $order->get_tax_refunded_for_item( $item_ids['product'], $rate_id ) );
	}

	public function test_mark_payment_dispute_closed_lost_refunds_each_line_when_taxes_round_at_subtotal(): void {
		// The lines add up to 30.745, which the order total rounds to 30.75.
		[ $order, , $item_ids ] = $this->create_taxed_order( 12.95, 10, true );

		$this->order_service->mark_payment_dispute_closed( $order, 'ch_123', 'lost' );

		$refund = $this->get_dispute_lost_refund( $order );
		$this->assertEquals( -30.75, $refund->get_total() );
		$this->assertEquals( 10.0, $order->get_total_refunded_for_item( $item_ids['shipping'], 'shipping' ) );
	}

	public function test_mark_payment_dispute_closed_lost_refunds_fractional_quantities(): void {
		// WooCommerce hooks intval here by default; sell-by-weight plugins swap it for floatval.
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );
		try {
			[ $order, , $item_ids ] = $this->create_taxed_order();
			$product                = $order->get_item( $item_ids['product'] );
			$product->set_quantity( 1.5 );
			$product->save();
			$order = wc_get_order( $order->get_id() );

			$this->order_service->mark_payment_dispute_closed( $order, 'ch_123', 'lost' );

			$this->assertEquals( -1.5, $order->get_qty_refunded_for_item( $item_ids['product'] ) );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
		}
	}

	public function test_mark_payment_dispute_closed_lost_after_line_refund_refunds_the_remaining_lines(): void {
		[ $order, $rate_id, $item_ids ] = $this->create_taxed_order();
		wc_create_refund(
			[
				'order_id'   => $order->get_id(),
				'amount'     => 11,
				'line_items' => [
					$item_ids['shipping'] => [
						'refund_total' => 10,
						'refund_tax'   => [ $rate_id => 1 ],
					],
				],
			]
		);

		$this->order_service->mark_payment_dispute_closed( $order, 'ch_123', 'lost' );

		$refund = $this->get_dispute_lost_refund( $order );
		$this->assertEquals( -49.5, $refund->get_total() );
		$this->assertEquals( -4.5, $refund->get_total_tax() );
		$this->assertEquals( 0.0, (float) $refund->get_shipping_total() );
		$this->assertEquals( 10.0, $order->get_total_refunded_for_item( $item_ids['shipping'], 'shipping' ) );
		$this->assertEquals( 40.0, $order->get_total_refunded_for_item( $item_ids['product'] ) );
	}

	public function test_mark_payment_dispute_closed_lost_after_lump_sum_refund_refunds_quantities_only(): void {
		[ $order, $rate_id, $item_ids ] = $this->create_taxed_order();
		wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 20,
			]
		);

		$this->order_service->mark_payment_dispute_closed( $order, 'ch_123', 'lost' );

		$refund = $this->get_dispute_lost_refund( $order );
		$this->assertEquals( -40.5, $refund->get_total() );
		$this->assertSame( -2, $order->get_qty_refunded_for_item( $item_ids['product'] ) );
		$this->assertEquals( 0.0, $order->get_total_refunded_for_item( $item_ids['product'] ) );
		$this->assertEquals( 0.0, $order->get_tax_refunded_for_item( $item_ids['product'], $rate_id ) );
		$this->assertEmpty( $refund->get_items( [ 'shipping', 'fee' ] ) );
	}

	/**
	 * Tests that mark_payment_dispute_closed handles partial refunds correctly.
	 */
	public function test_mark_payment_dispute_closed_with_partial_refund(): void {
		// Create a test order with a total of $100.
		$order = WC_Helper_Order::create_order();
		$order->set_total( 100.00 );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$charge_id = 'ch_123';
		$status    = 'lost';

		// Test dispute summary data with disputed amount less than order total.
		$dispute_summary = [
			'disputed_amount' => 3000, // $30.00 in cents (partial amount)
			'currency'        => 'usd',
			'fee'             => 1500, // $15.00 in cents
			'network_cost'    => 500,  // $5.00 in cents
			'exchange_rate'   => 1,
		];

		// Act: Mark payment dispute closed with dispute summary.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status, $dispute_summary );

		// Assert: Check that a refund was created with the partial amount.
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertEquals( -30.00, $refunds[0]->get_total(), 'Refund is created for the partial amount from the dispute summary.' );

		// Assert: Partial dispute should have empty line items to avoid inconsistency.
		$this->assertEmpty( $refunds[0]->get_items(), 'Partial dispute refund should have empty line items.' );

		// Clean up.
		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Two lost disputes on one charge should each record a refund. The dedup keyed
	 * on charge + status, so the second was skipped — refund and all.
	 */
	public function test_mark_payment_dispute_closed_records_a_refund_per_lost_dispute(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_total( 100.00 );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$charge_id = 'ch_123';
		$status    = 'lost';

		// Act: two lost disputes on the same charge, each disputing part of the order.
		$this->order_service->mark_payment_dispute_closed(
			$order,
			$charge_id,
			$status,
			[
				'disputed_amount' => 3000,
				'currency'        => 'usd',
			],
			'dp_first'
		);
		$this->order_service->mark_payment_dispute_closed(
			$order,
			$charge_id,
			$status,
			[
				'disputed_amount' => 7000,
				'currency'        => 'usd',
			],
			'dp_second'
		);

		// Assert: each lost dispute recorded its own refund.
		$refunds = $order->get_refunds();
		$this->assertCount( 2, $refunds );
		$refund_totals = array_map(
			function ( $refund ) {
				return (float) $refund->get_total();
			},
			$refunds
		);
		$this->assertEqualsCanonicalizing( [ -30.00, -70.00 ], $refund_totals );

		// Assert: each dispute produced its own closed note, distinguished by ID.
		$contents = implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
		$this->assertStringContainsString( '(Dispute ID: dp_first)', $contents );
		$this->assertStringContainsString( '(Dispute ID: dp_second)', $contents );

		// Assert: re-delivering the same dispute's close does not double-refund.
		$this->order_service->mark_payment_dispute_closed(
			$order,
			$charge_id,
			$status,
			[
				'disputed_amount' => 3000,
				'currency'        => 'usd',
			],
			'dp_first'
		);
		$this->assertCount( 2, $order->get_refunds() );

		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests that mark_payment_dispute_closed handles missing amount in refund.
	 */
	public function test_mark_payment_dispute_closed_with_missing_amount_in_summary(): void {
		// Create a test order with a total of $100.
		$order = WC_Helper_Order::create_order();
		$order->set_total( 100.00 );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$charge_id = 'ch_123';
		$status    = 'lost';

		// Test dispute summary data with disputed amount less than order total.
		$dispute_summary = [
			'currency'      => 'usd',
			'fee'           => 1500, // $15.00 in cents
			'network_cost'  => 500,  // $5.00 in cents
			'exchange_rate' => 1,
		];

		// Act: Mark payment dispute closed with dispute summary.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status, $dispute_summary );

		// Assert: Check that a refund was created with the total order amount.
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertEquals( -100.00, $refunds[0]->get_total(), 'Refund is created with order total if dispute summary amount is missing.' );

		// Clean up.
		WC_Helper_Order::delete_order( $order->get_id() );
	}


	/**
	 * Tests that mark_payment_dispute_closed handles disputed amount exceeding order total.
	 */
	public function test_mark_payment_dispute_closed_with_excessive_disputed_amount(): void {
		// Create a test order with a total of $50.
		$order = WC_Helper_Order::create_order();
		$order->set_total( 50.00 );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$charge_id = 'ch_123';
		$status    = 'lost';

		// Test dispute summary data with disputed amount greater than order total.
		$dispute_summary = [
			'disputed_amount' => 6000, // $60.00 in cents (more than order total)
			'currency'        => 'usd',
			'fee'             => 1500, // $15.00 in cents
			'network_cost'    => 500,  // $5.00 in cents
			'exchange_rate'   => 1,
		];

		// Act: Mark payment dispute closed with dispute summary.
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status, $dispute_summary );

		// Assert: Check that a refund was created with the order total amount (not exceeding).
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertEquals( -50.00, $refunds[0]->get_total() );

		// Assert: Disputed amount >= order total means full dispute, so line items should be present.
		$this->assertNotEmpty( $refunds[0]->get_items(), 'Full dispute refund should include line items.' );

		// Clean up.
		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Tests that mark_payment_dispute_closed works without dispute summary (backward compatibility).
	 */
	public function test_mark_payment_dispute_closed_without_dispute_summary(): void {
		// Create a test order and set it to on-hold status.
		$order = WC_Helper_Order::create_order();
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		$charge_id = 'ch_123';
		$status    = 'lost';

		// Act: Mark payment dispute closed without dispute summary (old behavior).
		$this->order_service->mark_payment_dispute_closed( $order, $charge_id, $status );

		// Assert: Check that the order status was left in on-hold status.
		$this->assertTrue( $order->has_status( [ Order_Status::ON_HOLD ] ) );

		// Assert: Check that a refund was created with the full order amount.
		$refunds = $order->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertEquals( -$order->get_total(), $refunds[0]->get_total() );

		// Clean up.
		WC_Helper_Order::delete_order( $order->get_id() );
	}

	/**
	 * Test that add_fee_breakdown_to_order_notes returns early when timeline data is missing.
	 */
	public function test_add_fee_breakdown_returns_early_when_timeline_data_missing() {
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client->expects( $this->once() )
			->method( 'get_timeline' )
			->willReturn( [] ); // No 'data' key.

		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$notes_before = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), 'pi_test_123' );

		$notes_after = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( count( $notes_before ), $notes_after );
		// The payment isn't marked as noted, so the backup job can still write the note.
		$this->assertSame( '', wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_fee_breakdown_note_intent_id' ) );
	}

	/**
	 * Test that add_fee_breakdown_to_order_notes returns early when timeline data is not an array.
	 */
	public function test_add_fee_breakdown_returns_early_when_timeline_data_not_array() {
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client->expects( $this->once() )
			->method( 'get_timeline' )
			->willReturn( [ 'data' => null ] );

		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$notes_before = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), 'pi_test_123' );

		$notes_after = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( count( $notes_before ), $notes_after );
		// The payment isn't marked as noted, so the backup job can still write the note.
		$this->assertSame( '', wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_fee_breakdown_note_intent_id' ) );
	}

	/**
	 * Test that add_fee_breakdown_to_order_notes returns early when no captured event is found.
	 */
	public function test_add_fee_breakdown_returns_early_when_no_captured_event() {
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client->expects( $this->once() )
			->method( 'get_timeline' )
			->willReturn(
				[
					'data' => [
						[ 'type' => 'authorized' ],
					],
				]
			);

		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$notes_before = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), 'pi_test_123' );

		$notes_after = wc_get_order_notes( [ 'order_id' => $this->order->get_id() ] );
		$this->assertCount( count( $notes_before ), $notes_after );
		// The payment isn't marked as noted, so the backup job can still write the note.
		$this->assertSame( '', wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_fee_breakdown_note_intent_id' ) );
	}

	/**
	 * Completing an Amazon Pay payment only schedules the backup: the webhook writes the note, after the fee refund.
	 */
	public function test_completed_amazon_pay_payment_leaves_the_fee_details_note_to_the_webhook() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::FEE_NOTE_INTENT_ID ] );

		$before = time();
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$after = time();

		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes', $this->order ) );
		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $before + 3600, $after + 3600 );
	}

	/**
	 * Other payments keep their Fee details note right after the payment: no fee changes after it.
	 */
	public function test_completed_card_payment_adds_the_fee_details_note_right_away() {
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::FEE_NOTE_INTENT_ID ] );

		$before = time();
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$after = time();

		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes', $before, $after );
		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $this->order ) );
	}

	/**
	 * A card-funded Amazon Pay payment keeps the note right after the payment: its fee is never refunded.
	 */
	public function test_completed_card_funded_amazon_pay_payment_adds_the_fee_details_note_right_away() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention(
			[
				'id'     => self::FEE_NOTE_INTENT_ID,
				'charge' => [ 'payment_method_details' => self::CARD_FUNDED_AMAZON_PAY_DETAILS ],
			]
		);

		$before = time();
		$this->order_service->update_order_status_from_intent( $this->order, $intent );
		$after = time();

		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes', $before, $after );
		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $this->order ) );
	}

	/**
	 * Capturing a card-funded Amazon Pay payment also keeps the note right after the capture.
	 */
	public function test_captured_card_funded_amazon_pay_payment_adds_the_fee_details_note_right_away() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$intent = WC_Helper_Intention::create_intention(
			[
				'id'     => self::FEE_NOTE_INTENT_ID,
				'charge' => [ 'payment_method_details' => self::CARD_FUNDED_AMAZON_PAY_DETAILS ],
			]
		);

		$before = time();
		$this->order_service->process_captured_payment( $this->order, $intent );
		$after = time();

		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes', $before, $after );
		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $this->order ) );
	}

	/**
	 * A capture from the order page waits for the webhook too, as Stripe's event for it triggers the refund.
	 */
	public function test_captured_amazon_pay_payment_leaves_the_fee_details_note_to_the_webhook() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->save();
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$intent = WC_Helper_Intention::create_intention( [ 'id' => self::FEE_NOTE_INTENT_ID ] );

		$before = time();
		$this->order_service->process_captured_payment( $this->order, $intent );
		$after = time();

		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes', $this->order ) );
		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $before + 3600, $after + 3600 );
	}

	/**
	 * The forwarded event comes after the platform's refund, so it writes the Amazon Pay note right away.
	 */
	public function test_amazon_pay_fee_details_note_is_added_from_the_webhook() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->order->save();

		$before = time();
		$this->order_service->enqueue_add_fee_breakdown_to_order_notes_from_webhook( $this->order, self::FEE_NOTE_INTENT_ID );
		$after = time();

		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes', $before, $after );
	}

	/**
	 * Other payments got their note when they completed, so the webhook leaves them alone.
	 */
	public function test_card_fee_details_note_is_not_added_from_the_webhook() {
		$this->order_service->enqueue_add_fee_breakdown_to_order_notes_from_webhook( $this->order, self::FEE_NOTE_INTENT_ID );

		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes', $this->order ) );
	}

	/**
	 * A $0 order (e.g. a WooCommerce Subscriptions resubscribe) completes from a SetupIntent. It has no charge
	 * and no fee, and the timeline endpoint rejects SetupIntent IDs, so no Fee details job is scheduled.
	 */
	public function test_completed_setup_intent_does_not_schedule_the_fee_details_note() {
		$intent = WC_Helper_Intention::create_setup_intention( [ 'id' => self::FEE_NOTE_SETUP_INTENT_ID ] );
		$logged = $this->capture_wcpay_logs();

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$this->assertTrue( wc_get_order( $this->order->get_id() )->is_paid() );
		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes', $this->order, self::FEE_NOTE_SETUP_INTENT_ID ) );
		$log = implode( "\n", $logged->getArrayCopy() );
		$this->assertStringContainsString( 'seti_test_fee_note', $log );
		$this->assertStringContainsString( (string) $this->order->get_id(), $log );
	}

	/**
	 * The webhook only forwards `payment_intent.succeeded`, but it skips a SetupIntent ID like the other paths.
	 */
	public function test_setup_intent_fee_details_note_is_not_added_from_the_webhook() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->order->save();
		$logged = $this->capture_wcpay_logs();

		$this->order_service->enqueue_add_fee_breakdown_to_order_notes_from_webhook( $this->order, self::FEE_NOTE_SETUP_INTENT_ID );

		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes', $this->order, self::FEE_NOTE_SETUP_INTENT_ID ) );
		$this->assertStringContainsString( 'seti_test_fee_note', implode( "\n", $logged->getArrayCopy() ) );
	}

	/**
	 * Only an ID that starts with `pi_` reaches the timeline: the job's argument is untyped, so it can be anything.
	 * Covers jobs already scheduled for a SetupIntent by a version without the guard.
	 *
	 * @dataProvider provider_non_payment_intent_ids
	 *
	 * @param mixed $intent_id The queued intent ID.
	 */
	public function test_add_fee_breakdown_to_order_notes_skips_non_payment_intent_ids( $intent_id ) {
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client->expects( $this->never() )->method( 'get_timeline' );
		$order_service = new WC_Payments_Order_Service( $mock_api_client );
		$logged        = $this->capture_wcpay_logs();

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), $intent_id );

		$this->assertCount( 1, $logged );
		$this->assertStringContainsString( (string) $this->order->get_id(), $logged[0] );
	}

	/**
	 * Intent IDs the Fee details job must skip.
	 *
	 * @return array
	 */
	public function provider_non_payment_intent_ids(): array {
		return [
			'setup intent ID'      => [ 'seti_test_fee_note' ],
			'empty string'         => [ '' ],
			'null'                 => [ null ],
			'charge ID'            => [ 'ch_123' ],
			'pi_ not at the start' => [ 'seti_pi_123' ],
		];
	}

	/**
	 * Both jobs can run, and Stripe can deliver the event again: a payment gets one Fee details note.
	 */
	public function test_add_fee_breakdown_to_order_notes_adds_the_note_once_per_payment() {
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client
			->method( 'get_timeline' )
			->willReturn( [ 'data' => [ self::FEE_NOTE_CAPTURED_EVENT ] ] );
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID );
		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID );

		$this->assertCount( 1, $this->get_fee_notes( $this->order ) );
	}

	/**
	 * The note is kept to one per payment, not one per order: a later payment on the order gets its own.
	 */
	public function test_add_fee_breakdown_to_order_notes_adds_a_note_for_each_payment() {
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client
			->method( 'get_timeline' )
			->willReturn( [ 'data' => [ self::FEE_NOTE_CAPTURED_EVENT ] ] );
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID );
		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_OTHER_INTENT_ID );

		$this->assertCount( 2, $this->get_fee_notes( $this->order ) );
	}

	/**
	 * A job whose timeline read fails leaves the payment unnoted, so the next job for it writes the note.
	 */
	public function test_add_fee_breakdown_to_order_notes_adds_the_note_after_a_failed_run() {
		$timeline_reads  = 0;
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client
			->expects( $this->exactly( 2 ) )
			->method( 'get_timeline' )
			->willReturnCallback(
				function () use ( &$timeline_reads ) {
					++$timeline_reads;
					if ( 1 === $timeline_reads ) {
						throw new API_Exception( 'Timeline unavailable', 'wcpay_get_timeline_error', 500 );
					}
					return [ 'data' => [ self::FEE_NOTE_CAPTURED_EVENT ] ];
				}
			);
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID );
		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID );

		$this->assertCount( 1, $this->get_fee_notes( $this->order ) );
		$this->assertSame( 'pi_test_fee_note', wc_get_order( $this->order->get_id() )->get_meta( '_wcpay_fee_breakdown_note_intent_id' ) );
	}

	/**
	 * A job for an order deleted since it was scheduled does nothing, and reads no timeline.
	 */
	public function test_add_fee_breakdown_to_order_notes_skips_a_missing_order() {
		$missing_order_id = PHP_INT_MAX;
		$this->assertFalse( wc_get_order( $missing_order_id ), 'Precondition: the order id must not exist.' );
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client->expects( $this->never() )->method( 'get_timeline' );
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $missing_order_id, self::FEE_NOTE_INTENT_ID );
	}

	/**
	 * A job scheduled in test mode reads its timeline in test mode, and leaves the jobs after it in the
	 * site's mode: Action Scheduler runs several jobs in one request.
	 */
	public function test_add_fee_breakdown_to_order_notes_runs_in_its_scheduled_mode_and_restores_the_site_mode() {
		WC_Payments::mode()->live();
		$mode_during_job = null;
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client
			->method( 'get_timeline' )
			->willReturnCallback(
				function () use ( &$mode_during_job ) {
					$mode_during_job = WC_Payments::mode()->is_test();
					return [ 'data' => [ self::FEE_NOTE_CAPTURED_EVENT ] ];
				}
			);
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID, true );

		$this->assertTrue( $mode_during_job );
		$this->assertFalse( WC_Payments::mode()->is_test() );
		$this->assertCount( 1, $this->get_fee_notes( $this->order ) );
	}

	/**
	 * A job scheduled in live mode reads its timeline in live mode even when the site is now in test mode.
	 */
	public function test_add_fee_breakdown_to_order_notes_runs_a_live_job_in_live_mode() {
		WC_Payments::mode()->test();
		$mode_during_job = null;
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client
			->method( 'get_timeline' )
			->willReturnCallback(
				function () use ( &$mode_during_job ) {
					$mode_during_job = WC_Payments::mode()->is_test();
					return [ 'data' => [ self::FEE_NOTE_CAPTURED_EVENT ] ];
				}
			);
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID, false );

		$this->assertFalse( $mode_during_job );
		$this->assertTrue( WC_Payments::mode()->is_test() );
	}

	/**
	 * A test mode job whose timeline read fails still leaves the jobs after it in the site's mode.
	 */
	public function test_add_fee_breakdown_to_order_notes_restores_the_site_mode_after_a_failed_run() {
		WC_Payments::mode()->live();
		$mock_api_client = $this->createMock( WC_Payments_API_Client::class );
		$mock_api_client
			->method( 'get_timeline' )
			->willThrowException( new API_Exception( 'Timeline unavailable', 'wcpay_get_timeline_error', 500 ) );
		$order_service = new WC_Payments_Order_Service( $mock_api_client );

		$order_service->add_fee_breakdown_to_order_notes( $this->order->get_id(), self::FEE_NOTE_INTENT_ID, true );

		$this->assertFalse( WC_Payments::mode()->is_test() );
	}

	/**
	 * When the Fee details note job for an order's payment runs next, or false when none is scheduled.
	 *
	 * @param string   $hook      The job's hook.
	 * @param WC_Order $order     The order.
	 * @param string   $intent_id The payment's intent ID.
	 *
	 * @return int|bool
	 */
	private function get_fee_note_job_time( string $hook, WC_Order $order, string $intent_id = self::FEE_NOTE_INTENT_ID ) {
		return as_next_scheduled_action(
			$hook,
			[
				'order_id'     => $order->get_id(),
				'intent_id'    => $intent_id,
				'is_test_mode' => WC_Payments::mode()->is_test(),
			],
			'woocommerce_payments'
		);
	}

	/**
	 * Replaces WooPayments' internal logger with a mock that records each message. tear_down's
	 * reset_all_replacements() puts the real logger back.
	 *
	 * @return ArrayObject The logged messages, filled as the test runs.
	 */
	private function capture_wcpay_logs(): ArrayObject {
		$logged      = new ArrayObject();
		$mock_logger = $this->createMock( \WCPay\Internal\Logger::class );
		$mock_logger
			->method( 'log' )
			->willReturnCallback(
				function ( $message ) use ( $logged ) {
					$logged[] = $message;
				}
			);
		wcpay_get_test_container()->replace( \WCPay\Internal\Logger::class, $mock_logger );

		return $logged;
	}

	/**
	 * Verifies a pending Fee details job has a due time in the act's expected interval.
	 *
	 * @param string $hook      The scheduled hook.
	 * @param int    $earliest  The first valid timestamp.
	 * @param int    $latest    The last valid timestamp.
	 * @param string $intent_id The payment intent ID.
	 */
	private function assert_fee_note_job_due_between( string $hook, int $earliest, int $latest, string $intent_id = self::FEE_NOTE_INTENT_ID ): void {
		$timestamp = $this->get_fee_note_job_time( $hook, $this->order, $intent_id );
		$this->assertIsInt( $timestamp );
		$this->assertGreaterThanOrEqual( $earliest, $timestamp );
		$this->assertLessThanOrEqual( $latest, $timestamp );
	}

	/**
	 * The order's Fee details notes.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return string[]
	 */
	private function get_fee_notes( WC_Order $order ): array {
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		return array_values( preg_grep( '/Fee details:/', $notes ) );
	}

	public function test_maybe_record_first_live_sale_short_circuits_when_option_already_set(): void {
		update_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION, '1', true );
		$writes  = 0;
		$counter = function ( $value ) use ( &$writes ) {
			++$writes;
			return $value;
		};
		add_filter( 'pre_update_option_' . WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION, $counter );

		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save();

		$this->order_service->maybe_record_first_live_sale( $this->order->get_id() );

		remove_filter( 'pre_update_option_' . WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION, $counter );
		$this->assertSame( 0, $writes );

		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );
	}

	public function test_maybe_record_first_live_sale_short_circuits_when_order_id_invalid(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );

		$this->order_service->maybe_record_first_live_sale( 99999999 );

		$this->assertFalse( get_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION ) );
	}

	public function test_maybe_record_first_live_sale_skips_test_mode_order(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );

		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order->save();

		$this->order_service->maybe_record_first_live_sale( $this->order->get_id() );

		$this->assertFalse( get_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION ) );
	}

	public function test_maybe_record_first_live_sale_records_for_production_order(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );

		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save();

		$this->order_service->maybe_record_first_live_sale( $this->order->get_id() );

		$this->assertSame( '1', get_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION ) );

		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );
	}

	// -------------------------------------------------------------------------
	// has_live_sale()
	// -------------------------------------------------------------------------

	public function test_has_live_sale_returns_true_when_option_is_set(): void {
		update_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION, '1', true );

		$this->assertTrue( $this->order_service->has_live_sale() );

		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );
	}

	public function test_has_live_sale_ignores_pending_production_orders(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save_meta_data();

		$this->assertFalse( $this->order_service->has_live_sale() );
		// Use the stored option name so a rename cannot hide existing merchant data.
		$this->assertFalse( get_option( 'wcpay_has_live_sale' ) );
	}

	public function test_has_live_sale_falls_back_to_query_and_writes_option_for_production_order(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );

		$this->order->set_status( Order_Status::COMPLETED );
		$this->order->save();
		// A historical sale had no first-sale hook to set the option.
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save_meta_data();

		$this->assertFalse( get_option( 'wcpay_has_live_sale' ) );
		$this->assertTrue( $this->order_service->has_live_sale() );
		$this->assertSame( '1', get_option( 'wcpay_has_live_sale' ) );
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );
	}

	public function test_has_live_sale_ignores_test_mode_wcpay_orders(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );

		$this->order->set_status( Order_Status::COMPLETED );
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::TEST );
		$this->order->save();

		$this->assertFalse( $this->order_service->has_live_sale() );
		$this->assertFalse( get_option( 'wcpay_has_live_sale' ) );
	}

	public function test_has_live_sale_ignores_non_wcpay_orders(): void {
		delete_option( WC_Payments_Order_Service::HAS_LIVE_SALE_OPTION );

		$this->order->set_payment_method( self::OTHER_GATEWAY_ID );
		$this->order->set_status( Order_Status::COMPLETED );
		$this->order->save();
		$this->order->update_meta_data( WC_Payments_Order_Service::WCPAY_MODE_META_KEY, Order_Mode::PRODUCTION );
		$this->order->save_meta_data();

		$this->assertFalse( get_option( 'wcpay_has_live_sale' ) );
		$this->assertFalse( $this->order_service->has_live_sale() );
		$this->assertFalse( get_option( 'wcpay_has_live_sale' ) );
	}

	/**
	 * A cached intention status of `succeeded` or `canceled` is a terminal Stripe state that can never
	 * transition back to `requires_capture`, so the order is provably not capturable without asking
	 * the server. `capture_authorization_on_order_status_change` should short-circuit on that cached
	 * meta rather than paying for a `Get_Intention` round trip on every order marked completed.
	 *
	 * @dataProvider provider_capture_authorization_skips_terminal_intention_status
	 *
	 * @param string $intention_status The cached, terminal `_intention_status` meta value.
	 */
	public function test_capture_authorization_on_order_status_change_skips_get_intention_for_terminal_status( string $intention_status ) {
		// Arrange: an order whose cached intention status is already terminal and non-capturable.
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, $intention_status );

		$notes_before = $this->order_note_contents();

		// Assert: the intent must never be fetched from the server.
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		// Act.
		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );

		// Assert: nothing about the order changed as a result of the (skipped) attempt.
		$this->assertSame( $intention_status, $this->order_service->get_intention_status_for_order( $this->order->get_id() ) );
		$this->assertSame( $notes_before, $this->order_note_contents() );
	}

	public function provider_capture_authorization_skips_terminal_intention_status(): array {
		return [
			'Succeeded intent' => [ Intent_Status::SUCCEEDED ],
			'Canceled intent'  => [ Intent_Status::CANCELED ],
		];
	}

	/**
	 * A status change for an order that no longer exists is skipped: the order is loaded with
	 * wc_get_order(), which returns false for a missing id where `new WC_Order` throws, and no
	 * server call is made.
	 */
	public function test_capture_authorization_on_order_status_change_skips_a_missing_order() {
		$missing_order_id = PHP_INT_MAX;
		$this->assertFalse( wc_get_order( $missing_order_id ), 'Precondition: the order id must not exist.' );
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		// Throws on a missing order if it is loaded with `new WC_Order`.
		$this->order_service->capture_authorization_on_order_status_change( $missing_order_id );
	}

	/**
	 * Any cached intention status that isn't one of the proven-terminal statuses must fall back to
	 * the regular flow and fetch the live intent - including `requires_capture` itself (the actual
	 * capturable case) and a never-cached/empty status, since neither can be assumed non-capturable.
	 *
	 * @dataProvider provider_capture_authorization_falls_back_to_regular_flow_for_non_terminal_status
	 *
	 * @param string $intention_status The cached, non-terminal `_intention_status` meta value.
	 */
	public function test_capture_authorization_on_order_status_change_falls_back_to_regular_flow_for_non_terminal_status( string $intention_status ) {
		// Arrange: an order whose cached intention status is not one of the proven-terminal statuses.
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, $intention_status );

		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::SUCCEEDED ] );

		// Assert: the regular flow fetches the live intent exactly once.
		$request = $this->mock_wcpay_request( Get_Intention::class, 1, 'pi_mock' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );

		// Act.
		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );

		// Assert: the cached status was refreshed from the live response, proving the fallback ran.
		$this->assertSame( Intent_Status::SUCCEEDED, $this->order_service->get_intention_status_for_order( $this->order->get_id() ) );
	}

	public function provider_capture_authorization_falls_back_to_regular_flow_for_non_terminal_status(): array {
		return [
			'Requires capture (the normal, capturable case)' => [ Intent_Status::REQUIRES_CAPTURE ],
			'Requires payment method' => [ Intent_Status::REQUIRES_PAYMENT_METHOD ],
			'Requires confirmation'   => [ Intent_Status::REQUIRES_CONFIRMATION ],
			'Requires action'         => [ Intent_Status::REQUIRES_ACTION ],
			'Processing'              => [ Intent_Status::PROCESSING ],
			'No cached status yet'    => [ '' ],
		];
	}

	/**
	 * Completing an order whose authorization expired or was canceled captures nothing,
	 * so the merchant gets a note saying the order isn't paid. Completing it again adds no second note.
	 */
	public function test_capture_authorization_on_order_status_change_notes_canceled_authorization_once() {
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$this->mock_wcpay_request( Get_Intention::class, 1, 'pi_mock' )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] ) );

		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );
		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );

		$this->assertSame( 1, substr_count( $this->order_note_contents(), '<strong>No payment was captured.</strong>' ) );
		$this->assertSame( 'canceled', $this->order_service->get_intention_status_for_order( $this->order->get_id() ) );
	}

	/**
	 * An order moved to another payment method may well be paid, so a canceled authorization gets no note.
	 */
	public function test_capture_authorization_on_order_status_change_does_not_note_canceled_authorization_for_other_payment_method() {
		$this->order->set_payment_method( 'bacs' );
		$this->order->save();
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$notes_before = $this->order_note_contents();
		$this->mock_wcpay_request( Get_Intention::class, 1, 'pi_mock' )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] ) );

		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );

		$this->assertSame( $notes_before, $this->order_note_contents() );
	}

	/**
	 * Capturing an open authorization on an order moved to another payment method would charge the shopper twice,
	 * so completing it only tells the merchant. Completing it again adds no second note.
	 *
	 * @dataProvider provider_open_authorization_on_other_payment_method
	 */
	public function test_capture_authorization_on_order_status_change_does_not_capture_for_other_payment_method( string $transaction_id, string $expected_advice ) {
		$this->order->set_payment_method( self::BANK_TRANSFER_GATEWAY_ID );
		$this->order->set_transaction_id( $transaction_id );
		$this->order->save();
		$this->order_service->set_intent_id_for_order( $this->order, self::OPEN_AUTHORIZATION_INTENT_ID );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$open_authorization = WC_Helper_Intention::create_intention(
			[
				'id'     => self::OPEN_AUTHORIZATION_INTENT_ID,
				'status' => Intent_Status::REQUIRES_CAPTURE,
				'charge' => [
					'id'       => self::OPEN_AUTHORIZATION_CHARGE_ID,
					'captured' => false,
				],
			]
		);
		// Each mock serves one request, and the order is completed twice.
		$this->mock_wcpay_request( Get_Intention::class, 1, 'pi_test_open_authorization' )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $open_authorization );
		$this->mock_wcpay_request( Get_Intention::class, 1, 'pi_test_open_authorization' )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $open_authorization );
		$this->mock_wcpay_request( Capture_Intention::class, 0 );

		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );
		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );

		$this->assertSame( 1, substr_count( $this->order_note_contents(), '%2Fpayments%2Ftransactions%2Fdetails&id=pi_test_open_authorization" target="_blank" rel="noopener noreferrer">pi_test_open_authorization</a>) is still open' ) );
		$this->assertStringContainsString( $expected_advice, $this->order_note_contents() );
		$this->assertSame( 'requires_capture', $this->order_service->get_intention_status_for_order( $this->order->get_id() ) );
	}

	/**
	 * Uncaptured captures the order's transaction ID, so the note offers it only while that is the authorization.
	 */
	public function provider_open_authorization_on_other_payment_method(): array {
		return [
			'order still holds the authorization'       => [ self::OPEN_AUTHORIZATION_INTENT_ID, 'Capture it under Payments &gt; Transactions &gt; Uncaptured, or let it expire.' ],
			'other payment method replaced the payment' => [ self::OTHER_GATEWAY_TRANSACTION_ID, 'It can no longer be captured from this order and will expire.' ],
			'payment cleared'                           => [ '', 'It can no longer be captured from this order and will expire.' ],
		];
	}

	/**
	 * A canceled intent the order never had an authorization for, such as an abandoned payment
	 * on an order the merchant completes by hand, gets no note.
	 */
	public function test_capture_authorization_on_order_status_change_does_not_note_canceled_intent_without_authorization() {
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_PAYMENT_METHOD );
		$notes_before = $this->order_note_contents();
		$this->mock_wcpay_request( Get_Intention::class, 1, 'pi_mock' )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] ) );

		$this->order_service->capture_authorization_on_order_status_change( $this->order->get_id() );

		$this->assertSame( $notes_before, $this->order_note_contents() );
	}

	/**
	 * A cached intention status of `succeeded` or `canceled` is a terminal Stripe state that can never
	 * transition back to `requires_capture`, so there is provably no open authorization to cancel.
	 * `cancel_authorizations_on_order_status_change` should short-circuit on that cached meta rather
	 * than paying for a `Get_Intention` round trip on every order marked cancelled.
	 *
	 * @dataProvider provider_cancel_authorizations_skips_terminal_intention_status
	 *
	 * @param string $intention_status The cached, terminal `_intention_status` meta value.
	 */
	public function test_cancel_authorizations_on_order_status_change_skips_get_intention_for_terminal_status( string $intention_status ) {
		// Arrange: an order whose cached intention status is already terminal.
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, $intention_status );

		$notes_before = $this->order_note_contents();

		// Assert: the intent must never be fetched from, nor cancelled on, the server.
		$this->mock_wcpay_request( Get_Intention::class, 0 );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		// Act.
		$this->order_service->cancel_authorizations_on_order_status_change( $this->order->get_id() );

		// Assert: nothing about the order changed as a result of the (skipped) attempt.
		$this->assertSame( $intention_status, $this->order_service->get_intention_status_for_order( $this->order->get_id() ) );
		$this->assertSame( $notes_before, $this->order_note_contents() );
	}

	public function provider_cancel_authorizations_skips_terminal_intention_status(): array {
		return [
			'Succeeded intent' => [ Intent_Status::SUCCEEDED ],
			'Canceled intent'  => [ Intent_Status::CANCELED ],
		];
	}

	/**
	 * Cancelling an order that no longer exists must not throw.
	 */
	public function test_cancel_authorizations_on_order_status_change_ignores_a_missing_order() {
		$missing_order_id = PHP_INT_MAX;
		$this->assertFalse( wc_get_order( $missing_order_id ), 'Precondition: the order id must not exist.' );
		$this->mock_wcpay_request( Get_Intention::class, 0 );

		$this->order_service->cancel_authorizations_on_order_status_change( $missing_order_id );
	}

	/**
	 * Any cached intention status that isn't one of the proven-terminal statuses must fall back to
	 * the regular flow and fetch the live intent - including `requires_capture` itself (the actual
	 * cancellable case) and a never-cached/empty status, since neither can be assumed terminal.
	 *
	 * @dataProvider provider_cancel_authorizations_falls_back_to_regular_flow_for_non_terminal_status
	 *
	 * @param string $intention_status The cached, non-terminal `_intention_status` meta value.
	 */
	public function test_cancel_authorizations_on_order_status_change_falls_back_to_regular_flow_for_non_terminal_status( string $intention_status ) {
		// Arrange: an order whose cached intention status is not one of the proven-terminal statuses.
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, $intention_status );

		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] );

		// Assert: the regular flow fetches the live intent exactly once, and - since the live intent
		// has no open authorization - does not attempt to cancel it.
		$request = $this->mock_wcpay_request( Get_Intention::class, 1, 'pi_mock' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( $intent );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		// Act.
		$this->order_service->cancel_authorizations_on_order_status_change( $this->order->get_id() );

		// Assert: the cached status was refreshed from the live response, proving the fallback ran.
		$this->assertSame( 'canceled', $this->order_service->get_intention_status_for_order( $this->order->get_id() ) );
	}

	public function provider_cancel_authorizations_falls_back_to_regular_flow_for_non_terminal_status(): array {
		return [
			'Requires capture (the normal, cancellable case)' => [ Intent_Status::REQUIRES_CAPTURE ],
			'Requires payment method' => [ Intent_Status::REQUIRES_PAYMENT_METHOD ],
			'Requires confirmation'   => [ Intent_Status::REQUIRES_CONFIRMATION ],
			'Requires action'         => [ Intent_Status::REQUIRES_ACTION ],
			'Processing'              => [ Intent_Status::PROCESSING ],
			'No cached status yet'    => [ '' ],
		];
	}

	public function test_an_expired_authorization_removes_the_fee_currency_with_the_fee() {
		$this->order->update_meta_data( '_wcpay_transaction_fee', self::AUTHORIZATION_FEE );
		$this->order->update_meta_data( '_wcpay_transaction_fee_currency', self::AUTHORIZATION_FEE_CURRENCY );
		$this->order->save();
		$intent = WC_Helper_Intention::create_intention( [ 'status' => Intent_Status::CANCELED ] );

		$this->order_service->update_order_status_from_intent( $this->order, $intent );

		$order = wc_get_order( $this->order->get_id() );
		$this->assertSame( '', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_transaction_fee_currency' ) );
	}

	/**
	 * A payment that is still open could be completed after its order was cancelled, so it is cancelled too.
	 *
	 * @dataProvider provider_open_payments_of_a_cancelled_order
	 *
	 * @param string   $intent_status      The intent's status.
	 * @param callable $metadata_for_order Builds the intent's metadata from the order's ID.
	 */
	public function test_cancelling_an_order_cancels_a_payment_that_is_still_open( string $intent_status, callable $metadata_for_order ) {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::STORED_STATUS_BEFORE_THE_CANCEL );
		$this->mock_intent_of_a_cancelled_order( $intent_status, $metadata_for_order( $order->get_id() ) );
		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->cancel_authorizations_on_order_status_change( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'canceled', $order->get_meta( '_intention_status' ) );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*was still open, and was cancelled because the order was cancelled/', $this->order_note_contents( $order ) ) );
	}

	/**
	 * Open payments of a cancelled order, by status and by how the intent names the order. Stripe returns
	 * metadata values as strings, and an intent WooPay created names the store's order by its number.
	 *
	 * @return array
	 */
	public function provider_open_payments_of_a_cancelled_order(): array {
		$by_order_id = function ( int $order_id ) {
			return [ 'order_id' => (string) $order_id ];
		};

		return [
			'waiting for the shopper, named by the order ID' => [ Intent_Status::REQUIRES_ACTION, $by_order_id ],
			'waiting for the shopper, named by the order number, paid on WooPay' => [
				Intent_Status::REQUIRES_ACTION,
				function ( int $order_id ) {
					return [
						'paid_on_woopay' => 'true',
						'order_number'   => (string) $order_id,
						'order_id'       => (string) ( $order_id + 1 ),
					];
				},
			],
			'declined'           => [ Intent_Status::REQUIRES_PAYMENT_METHOD, $by_order_id ],
			'awaiting a confirm' => [ Intent_Status::REQUIRES_CONFIRMATION, $by_order_id ],
		];
	}

	/**
	 * An open payment created for another order must stay payable, and one being processed can't be
	 * cancelled, so neither costs a cancel request.
	 *
	 * @dataProvider provider_payments_a_cancelled_order_leaves_alone
	 *
	 * @param string   $intent_status      The intent's status.
	 * @param callable $metadata_for_order Builds the intent's metadata from the order's ID.
	 */
	public function test_cancelling_an_order_leaves_a_payment_it_must_not_cancel( string $intent_status, callable $metadata_for_order ) {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::STORED_STATUS_BEFORE_THE_CANCEL );
		$this->mock_intent_of_a_cancelled_order( $intent_status, $metadata_for_order( $order->get_id() ) );
		$this->mock_wcpay_request( Cancel_Intention::class, 0 );

		$this->order_service->cancel_authorizations_on_order_status_change( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $intent_status, $order->get_meta( '_intention_status' ) );
		$this->assertStringNotContainsString( 'was cancelled because the order was cancelled', $this->order_note_contents( $order ) );
	}

	/**
	 * Payments of a cancelled order that are not cancelled: open ones not created for the order, by how
	 * the intent names an order, and one being processed.
	 *
	 * @return array
	 */
	public function provider_payments_a_cancelled_order_leaves_alone(): array {
		return [
			'open, for another order ID'                  => [
				Intent_Status::REQUIRES_ACTION,
				function ( int $order_id ) {
					return [ 'order_id' => (string) ( $order_id + 1 ) ];
				},
			],
			'open, with no metadata'                      => [
				Intent_Status::REQUIRES_ACTION,
				function () {
					return [];
				},
			],
			'open, with an order ID that is not a number' => [
				Intent_Status::REQUIRES_ACTION,
				function () {
					return [ 'order_id' => 'abc' ];
				},
			],
			'open, with an order ID followed by text'     => [
				Intent_Status::REQUIRES_ACTION,
				function ( int $order_id ) {
					return [ 'order_id' => $order_id . 'abc' ];
				},
			],
			'open, with the order number but not paid on WooPay' => [
				Intent_Status::REQUIRES_ACTION,
				function ( int $order_id ) {
					return [
						'order_number' => (string) $order_id,
						'order_id'     => (string) ( $order_id + 1 ),
					];
				},
			],
			'open, paid on WooPay for another order number' => [
				Intent_Status::REQUIRES_ACTION,
				function ( int $order_id ) {
					return [
						'paid_on_woopay' => 'true',
						'order_number'   => (string) ( $order_id + 1 ),
					];
				},
			],
			'being processed, for this order'             => [
				Intent_Status::PROCESSING,
				function ( int $order_id ) {
					return [ 'order_id' => (string) $order_id ];
				},
			],
		];
	}

	/**
	 * When the cancel fails the payment may still be completed, so the merchant is told. Any failure
	 * counts, and the note about a failed authorization cancel is not the one to show.
	 *
	 * @dataProvider provider_cancel_failures_of_an_open_payment
	 *
	 * @param Throwable $failure What the cancel request throws.
	 */
	public function test_cancelling_an_order_notes_an_open_payment_it_could_not_cancel( Throwable $failure ) {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, self::STORED_STATUS_BEFORE_THE_CANCEL );
		$this->mock_intent_of_a_cancelled_order( Intent_Status::REQUIRES_ACTION, [ 'order_id' => (string) $order->get_id() ] );
		$this->expect_cancel_of_earlier_attempt( $failure );

		$this->order_service->cancel_authorizations_on_order_status_change( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'requires_action', $order->get_meta( '_intention_status' ) );
		$this->assertSame( 1, preg_match_all( '/pi_test_payment_details.*could not be cancelled.*If the shopper completes it/', $this->order_note_contents( $order ) ) );
		$this->assertStringNotContainsString( 'Canceling authorization', $this->order_note_contents( $order ) );
	}

	/**
	 * Ways the cancel of an open payment can fail.
	 *
	 * @return array
	 */
	public function provider_cancel_failures_of_an_open_payment(): array {
		return [
			'the server refuses the cancel' => [ new API_Exception( 'test exception', 'server_error', 500 ) ],
			'an error that is no exception' => [ new Error( 'test error' ) ],
		];
	}

	/**
	 * An uncaptured authorization is still voided when its order is cancelled, with one cancel request.
	 */
	public function test_cancelling_an_order_still_voids_an_uncaptured_authorization() {
		$order = $this->create_order_with_payment_details( WC_Payment_Gateway_WCPay::GATEWAY_ID );
		$this->order_service->set_intention_status_for_order( $order, Intent_Status::REQUIRES_CAPTURE );
		$order->update_meta_data( '_wcpay_transaction_fee', self::AUTHORIZATION_FEE );
		$order->update_meta_data( '_wcpay_transaction_fee_currency', self::AUTHORIZATION_FEE_CURRENCY );
		$order->save();
		$this->mock_intent_of_a_cancelled_order( Intent_Status::REQUIRES_CAPTURE, [ 'order_id' => (string) $order->get_id() ], [ 'charge' => [ 'captured' => false ] ] );
		$this->expect_cancel_of_earlier_attempt();

		$this->order_service->cancel_authorizations_on_order_status_change( $order->get_id() );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'canceled', $order->get_meta( '_intention_status' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_transaction_fee' ) );
		$this->assertSame( '', $order->get_meta( '_wcpay_transaction_fee_currency' ) );
		$this->assertStringNotContainsString( 'was still open', $this->order_note_contents( $order ) );
	}

	/**
	 * Mocks the fetch of the intent a cancelled order names.
	 *
	 * @param string $intent_status The intent's status.
	 * @param array  $metadata      The intent's metadata.
	 * @param array  $more_args     Further arguments for the intent, such as its charge.
	 */
	private function mock_intent_of_a_cancelled_order( string $intent_status, array $metadata, array $more_args = [] ): void {
		$this->mock_wcpay_request( Get_Intention::class, 1, self::PAYMENT_DETAILS_INTENT_ID )
			->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					array_merge(
						[
							'id'       => self::PAYMENT_DETAILS_INTENT_ID,
							'status'   => $intent_status,
							'metadata' => $metadata,
						],
						$more_args
					)
				)
			);
	}

	/**
	 * Raises a dispute on the test order the way the charge.dispute.created webhook would.
	 *
	 * @param string $charge_id  The ID of the disputed charge.
	 * @param string $dispute_id The ID of the dispute being raised.
	 * @param string $status     The status the dispute was raised with.
	 *
	 * @return void
	 */
	private function create_dispute( string $charge_id, string $dispute_id, string $status = 'needs_response' ) {
		$this->order_service->mark_payment_dispute_created(
			$this->order,
			$charge_id,
			'$123.45',
			'product_not_received',
			'June 7, 2023',
			$status,
			$dispute_id
		);
	}

	/**
	 * Marking an edited, authorized order completed captures the new total with Level 3 data built from the order,
	 * as the Capture charge action does. Without it, the server compares the capture with the Level 3 data stored
	 * at authorization and refuses it.
	 */
	public function test_capture_authorization_on_order_status_change_sends_level3_data_from_the_order() {
		$this->prepare_order_with_open_authorization( self::REDUCED_ORDER_TOTAL );
		$this->replace_level3_service_with( self::ORDER_LEVEL3_DATA );
		$this->mock_get_intention_with_open_authorization();
		$capture_request = $this->mock_wcpay_request( Capture_Intention::class, 1, 'pi_mock' );
		$capture_request->expects( $this->once() )
			->method( 'set_amount_to_capture' )
			->with( 1000 );
		$capture_request->expects( $this->once() )
			->method( 'set_level3' )
			->with( [ 'line_items' => [ [ 'product_description' => 'Edited order line' ] ] ] );
		$capture_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'amount' => self::AUTHORIZED_AMOUNT ] ) );

		$this->order->update_status( Order_Status::COMPLETED );

		$order = wc_get_order( $this->order->get_id() );

		$this->assertSame( 'completed', $order->get_status() );
		$this->assertSame( 'succeeded', $this->order_service->get_intention_status_for_order( $order ) );
		$this->assertStringContainsString( 'successfully captured', $this->order_note_contents( $order ) );
	}

	/**
	 * Amazon Pay and Klarna captures carry no Level 3 data, as in the Capture charge action.
	 *
	 * @dataProvider non_level3_gateway_provider
	 */
	public function test_capture_authorization_on_order_status_change_skips_level3_data( string $gateway_id, string $payment_method ) {
		$this->order->set_payment_method( $gateway_id );
		$this->prepare_order_with_open_authorization( self::REDUCED_ORDER_TOTAL );
		$this->mock_get_intention_with_open_authorization( $payment_method );
		$capture_request = $this->mock_wcpay_request( Capture_Intention::class, 1, 'pi_mock' );
		$capture_request->expects( $this->once() )->method( 'set_amount_to_capture' )->with( 1000 );
		$capture_request->expects( $this->never() )->method( 'set_level3' );
		$capture_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount' => self::AUTHORIZED_AMOUNT,
						'charge' => [ 'payment_method_details' => [ 'type' => $payment_method ] ],
					]
				)
			);

		$this->order->update_status( Order_Status::COMPLETED );

		$this->assertSame( 'succeeded', $this->order_service->get_intention_status_for_order( wc_get_order( $this->order->get_id() ) ) );
	}

	public function non_level3_gateway_provider(): array {
		return [
			'Amazon Pay'             => [ self::AMAZON_PAY_GATEWAY_ID, Payment_Method::AMAZON_PAY ],
			'Klarna'                 => [ WC_Payment_Gateway_WCPay::GATEWAY_ID . '_' . Payment_Method::KLARNA, Payment_Method::KLARNA ],
			'Klarna changed to card' => [ WC_Payment_Gateway_WCPay::GATEWAY_ID, Payment_Method::KLARNA ],
		];
	}

	/**
	 * Capturing an Amazon Pay order on status change also leaves the note to the webhook.
	 */
	public function test_capture_authorization_on_order_status_change_leaves_the_amazon_pay_fee_details_note_to_the_webhook() {
		$this->order->set_payment_method( self::AMAZON_PAY_GATEWAY_ID );
		$this->prepare_order_with_open_authorization( self::REDUCED_ORDER_TOTAL );
		$this->mock_get_intention_with_open_authorization( Payment_Method::AMAZON_PAY );
		$capture_request = $this->mock_wcpay_request( Capture_Intention::class, 1, 'pi_mock' );
		$capture_request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn( WC_Helper_Intention::create_intention( [ 'amount' => self::AUTHORIZED_AMOUNT ] ) );
		$before = time();
		$this->order->update_status( Order_Status::COMPLETED );
		$after = time();

		$this->assertFalse( $this->get_fee_note_job_time( 'wcpay_add_fee_breakdown_to_order_notes', $this->order, 'pi_mock' ) );
		$this->assert_fee_note_job_due_between( 'wcpay_add_fee_breakdown_to_order_notes_fallback', $before + 3600, $after + 3600, 'pi_mock' );
	}

	/**
	 * Prepare an authorized order before the merchant marks it completed.
	 *
	 * @param float $total The order total after the merchant's edit.
	 */
	private function prepare_order_with_open_authorization( float $total ): void {
		$this->order->set_total( $total );
		$this->order->set_status( Order_Status::ON_HOLD );
		$this->order->set_transaction_id( 'pi_mock' );
		$this->order_service->set_intent_id_for_order( $this->order, 'pi_mock' );
		$this->order_service->set_intention_status_for_order( $this->order, Intent_Status::REQUIRES_CAPTURE );
		$this->order->save();
	}

	/**
	 * Returns the open authorization when the status change fetches the intent.
	 *
	 * @param string $payment_method Authorized payment method.
	 */
	private function mock_get_intention_with_open_authorization( string $payment_method = Payment_Method::CARD ): void {
		$request = $this->mock_wcpay_request( Get_Intention::class, 1, 'pi_mock' );
		$request->expects( $this->once() )
			->method( 'format_response' )
			->willReturn(
				WC_Helper_Intention::create_intention(
					[
						'amount' => self::AUTHORIZED_AMOUNT,
						'status' => Intent_Status::REQUIRES_CAPTURE,
						'charge' => [
							'captured'               => false,
							'payment_method_details' => [ 'type' => $payment_method ],
						],
					]
				)
			);
	}

	public function test_get_payment_method_details_returns_stored_details(): void {
		$this->order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_DETAILS_META_KEY, '{"type":"link"}' );

		$this->assertSame( [ 'type' => 'link' ], $this->order_service->get_payment_method_details( $this->order ) );
	}

	/**
	 * @dataProvider provider_unusable_payment_method_details_meta
	 */
	public function test_get_payment_method_details_returns_null_for_unusable_meta( $meta_value ): void {
		$this->order->update_meta_data( WC_Payments_Order_Service::PAYMENT_METHOD_DETAILS_META_KEY, $meta_value );

		$this->assertNull( $this->order_service->get_payment_method_details( $this->order ) );
	}

	public function provider_unusable_payment_method_details_meta(): array {
		return [
			'empty'        => [ '' ],
			'invalid JSON' => [ '{"type":' ],
			'JSON string'  => [ '"link"' ],
			'JSON number'  => [ '1' ],
			'PHP array'    => [ [ 'type' => 'link' ] ],
		];
	}

	/**
	 * Makes the Level 3 service return the given data for any order.
	 *
	 * @param array $level3_data The Level 3 data to return.
	 */
	private function replace_level3_service_with( array $level3_data ): void {
		$level3_service = $this->createMock( Level3Service::class );
		$level3_service->method( 'get_data_from_order' )->willReturn( $level3_data );
		wcpay_get_test_container()->replace( Level3Service::class, $level3_service );
	}

	/**
	 * Collects every note on an order into one string, so assertions can look for a note
	 * without depending on how many notes the surrounding status changes happened to add.
	 *
	 * @param WC_Order|null $order The order to read. Defaults to the shared test order.
	 *
	 * @return string
	 */
	private function order_note_contents( ?WC_Order $order = null ): string {
		$order = $order ?? $this->order;
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );

		return implode( "\n", wp_list_pluck( $notes, 'content' ) );
	}

	/**
	 * Creates an on-hold order with a product line of quantity 2, shipping and a $5 fee, all with 10% tax.
	 * The defaults total $60.50.
	 *
	 * @param float $product_total     The product line total, before tax.
	 * @param float $shipping_total    The shipping total, before tax.
	 * @param bool  $round_at_subtotal Whether to round tax at subtotal instead of per line.
	 *
	 * @return array The order, the tax rate ID and the item IDs keyed by line type.
	 */
	private function create_taxed_order( float $product_total = 40, float $shipping_total = 10, bool $round_at_subtotal = false ): array {
		$previous_calc_taxes        = get_option( 'woocommerce_calc_taxes' );
		$previous_round_at_subtotal = get_option( 'woocommerce_tax_round_at_subtotal' );
		update_option( 'woocommerce_calc_taxes', 'yes' );
		update_option( 'woocommerce_tax_round_at_subtotal', $round_at_subtotal ? 'yes' : 'no' );
		$rate_id = WC_Tax::_insert_tax_rate(
			[
				'tax_rate_country'  => '',
				'tax_rate_state'    => '',
				'tax_rate'          => '10.0000',
				'tax_rate_name'     => 'TAX',
				'tax_rate_priority' => '1',
				'tax_rate_compound' => '0',
				'tax_rate_shipping' => '1',
				'tax_rate_order'    => '1',
				'tax_rate_class'    => '',
			]
		);

		$this->taxed_order_state = [
			'rate_id'           => $rate_id,
			'calc_taxes'        => $previous_calc_taxes,
			'round_at_subtotal' => $previous_round_at_subtotal,
		];

		$order = new WC_Order();
		$order->set_currency( 'USD' );

		$product = new WC_Order_Item_Product();
		$product->set_props(
			[
				'name'     => 'Taxed product',
				'quantity' => 2,
				'subtotal' => $product_total,
				'total'    => $product_total,
				'taxes'    => [
					'subtotal' => [ $rate_id => $product_total / 10 ],
					'total'    => [ $rate_id => $product_total / 10 ],
				],
			]
		);
		$order->add_item( $product );

		$shipping = new WC_Order_Item_Shipping();
		$shipping->set_props(
			[
				'method_title' => 'Flat rate',
				'method_id'    => 'flat_rate',
				'total'        => $shipping_total,
				'taxes'        => [ 'total' => [ $rate_id => $shipping_total / 10 ] ],
			]
		);
		$order->add_item( $shipping );

		$fee = new WC_Order_Item_Fee();
		$fee->set_props(
			[
				'name'      => 'Handling',
				'total'     => 5,
				'tax_class' => '',
				'taxes'     => [ 'total' => [ $rate_id => 0.5 ] ],
			]
		);
		$order->add_item( $fee );

		$order->update_taxes();
		$order->calculate_totals( false );
		$order->set_status( Order_Status::ON_HOLD );
		$order->save();

		return [
			$order,
			$rate_id,
			[
				'product'  => $product->get_id(),
				'shipping' => $shipping->get_id(),
				'fee'      => $fee->get_id(),
			],
		];
	}

	private function get_dispute_lost_refund( WC_Order $order ): WC_Order_Refund {
		foreach ( $order->get_refunds() as $refund ) {
			if ( 'Dispute lost.' === $refund->get_reason() ) {
				return $refund;
			}
		}
		$this->fail( 'No refund was recorded for the lost dispute.' );
	}
}
